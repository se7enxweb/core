<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\RepositoryInstaller\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ibexa\Bundle\Core\Command\ReindexCommand;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckPurpose;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseReadiness;
use Ibexa\Bundle\RepositoryInstaller\Database\ReadinessReport;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialDatabaseCheck;
use Ibexa\Bundle\RepositoryInstaller\Installer\HasFollowUpCommands;
use Ibexa\Bundle\RepositoryInstaller\Installer\Installer;
use Ibexa\Bundle\RepositoryInstaller\Installer\KeepsExistingContent;
use Ibexa\Contracts\Core\Container\ApiLoader\RepositoryConfigurationProviderInterface;
use Ibexa\Contracts\Core\Repository\Exceptions\ContentFieldValidationException;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use LogicException;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionClass;
use Sensio\Bundle\DistributionBundle\Composer\ScriptHandler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

#[AsCommand(
    name: 'exponential:install',
    aliases: ['ibexa:install']
)]
final class InstallPlatformCommand extends Command
{
    /** The installation is complete except for some content items in the search index. */
    public const int EXIT_CONTENT_NOT_INDEXED = ReindexCommand::EXIT_CONTENT_NOT_INDEXED;
    public const int EXIT_GENERAL_DATABASE_ERROR = 4;
    public const int EXIT_PARAMETERS_NOT_FOUND = 5;
    public const int EXIT_UNKNOWN_INSTALL_TYPE = 6;
    public const int EXIT_MISSING_PERMISSIONS = 7;
    public const int EXIT_DATABASE_HAS_CONTENT = 8;
    public const int EXIT_DATABASE_USED_BY_EXPONENTIAL = 9;
    public const int EXIT_DATABASE_NOT_READY = 10;

    private Connection $connection;

    private OutputInterface $output;

    private CacheItemPoolInterface $cachePool;

    private string $environment;

    /** @var ServiceLocator<Installer> */
    private ServiceLocator $installers;

    private RepositoryConfigurationProviderInterface $repositoryConfigurationProvider;

    private DatabaseContentInspector $databaseContentInspector;

    /**
     * @param ServiceLocator<Installer> $installers
     */
    public function __construct(
        Connection $connection,
        ServiceLocator $installers,
        CacheItemPoolInterface $cachePool,
        string $environment,
        RepositoryConfigurationProviderInterface $repositoryConfigurationProvider,
        ?DatabaseContentInspector $databaseContentInspector = null,
        private readonly bool $isUsedByExponential = false,
        private readonly ?DatabaseReadiness $databaseReadiness = null,
        private readonly ?ExtraLanguagesSupport $extraLanguagesSupport = null
    ) {
        $this->connection = $connection;
        $this->installers = $installers;
        $this->cachePool = $cachePool;
        $this->environment = $environment;
        $this->repositoryConfigurationProvider = $repositoryConfigurationProvider;
        $this->databaseContentInspector = $databaseContentInspector ?? new DatabaseContentInspector($connection);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'type',
            InputArgument::OPTIONAL,
            'The type of install. Available options: ' . implode(', ', array_keys($this->installers->getProvidedServices())),
            'ibexa-oss'
        );
        $this->addOption(
            'skip-indexing',
            null,
            InputOption::VALUE_NONE,
            'Skip indexing (exponential:reindex)'
        );
        $this->addOption(
            'delete-existing-content',
            null,
            InputOption::VALUE_NONE,
            'Install even if the database holds content items. "exponential-media" deletes them. "ibexa-oss" and '
            . '"exponential-oss" keep them, run the open migrations and add missing tables.'
        );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $this->output = $output;
        $this->checkPermissions();

        $report = $this->databaseReadiness?->check(CheckPurpose::Installation);
        if ($report !== null && !$this->isReady(new SymfonyStyle($input, $output), $report)) {
            return self::EXIT_DATABASE_NOT_READY;
        }

        $this->checkCreateDatabase($output);
        if ($report?->isDatabaseMissing()) {
            // Most of it can only be asked now that the database exists
            $report = $this->databaseReadiness->check(CheckPurpose::Installation);
            if (!$this->isReady(new SymfonyStyle($input, $output), $report)) {
                return self::EXIT_DATABASE_NOT_READY;
            }
        }

        $io = new SymfonyStyle($input, $output);
        $type = $input->getArgument('type');
        $isMongoDb = ConnectionProvider::isMongoDb($this->connection);
        // On MongoDB the installer deletes nothing, so a database Exponential uses as well is no reason to stop
        $reason = $isMongoDb
            ? null
            : ExponentialDatabaseCheck::getReasonToStop($this->connection, $this->isUsedByExponential);
        $keepsContent = false;
        if ($isMongoDb) {
            if ($input->getOption('delete-existing-content')) {
                $io->error('On MongoDB, the installer deletes nothing. Use an empty database for a new installation.');

                return self::INVALID;
            }
            // The content belongs to a site that is in use, for example one of Exponential
            $keepsContent = $this->databaseContentInspector->countContentItems() > 0;
        } elseif (!$input->getOption('delete-existing-content')) {
            $contentItems = $this->databaseContentInspector->countContentItems();
            if ($contentItems > 0) {
                $io->error(array_filter([
                    sprintf(
                        $this->keepsExistingContent($type)
                            ? 'The database holds %d content items. An installation of the type "%s" keeps them, runs the open migrations and adds missing tables. Nothing was changed.'
                            : 'The database holds %d content items, which an installation of the type "%s" would delete. Nothing was changed.',
                        $contentItems,
                        $type
                    ),
                    'To use the database of an existing Exponential installation together with it, run exponential:database:adopt.',
                    $reason === null ? $this->getHintToInstallAnyway($type) : null,
                ]));

                return self::EXIT_DATABASE_HAS_CONTENT;
            }
        }

        // Not even with the option: a separate Exponential would lose more than its content
        if ($reason !== null) {
            $io->error($reason);

            return self::EXIT_DATABASE_USED_BY_EXPONENTIAL;
        }

        // By name only: Doctrine cannot read a column without a type, which Exponential databases on SQLite have
        if (!$isMongoDb && !$this->databaseContentInspector->isEmpty()) {
            $question = $this->keepsExistingContent($type)
                ? 'The database is not empty. This command runs the open migrations on it, adds missing tables and deletes no content. Continue?'
                : 'The database is not empty. This command deletes the content in the tables of the platform. Continue?';
            if (!$io->confirm($question)) {
                return self::SUCCESS;
            }
        }

        $siteaccess = $input->getOption('siteaccess');
        $installer = $this->getInstaller($type, $output);

        $installer->setOutput($output);

        $installer->importSchema();
        $installer->importData();
        $installer->importBinaries();
        $obstacle = $this->extraLanguagesSupport !== null && ($isMongoDb || $this->hasTablesOfExtraLanguages())
            ? $this->extraLanguagesSupport->register()
            : null;
        if ($obstacle !== null) {
            $io->note($obstacle);
        }

        if ($input->isInteractive() && !$keepsContent) {
            $io->warning(
                'For security reasons, you\'re required to change the default admin password. Remember to follow currently set password validation rules.'
            );

            do {
                $exitCode = $this->changeDefaultAdminPassword($input);
            } while ($exitCode !== self::SUCCESS);
        }

        $this->cacheClear();

        $isIndexComplete = true;
        if ($keepsContent) {
            // The built-in search of Exponential uses the same collections
            $io->note('The search index was not changed. Run exponential:reindex to build it for the platform.');
        } elseif (!$input->getOption('skip-indexing')) {
            $isIndexComplete = $this->indexData($output, $siteaccess);
        }

        $exitCode = $installer instanceof HasFollowUpCommands
            ? $this->runFollowUpCommands($installer, $io, $siteaccess)
            : self::SUCCESS;

        return $exitCode === self::SUCCESS && !$isIndexComplete ? self::EXIT_CONTENT_NOT_INDEXED : $exitCode;
    }

    /**
     * An installer of a project can have a schema of its own, without these tables.
     */
    private function hasTablesOfExtraLanguages(): bool
    {
        return ExponentialDatabase::hasTables($this->connection, Gateway::TABLES)
            && (
                ExponentialDatabase::hasTables($this->connection, ['ibexa_site_data'])
                || ExponentialDatabase::hasTables($this->connection, ['ezsite_data'])
            );
    }

    private function runFollowUpCommands(
        HasFollowUpCommands $installer,
        SymfonyStyle $io,
        ?string $siteaccess
    ): int {
        $failed = [];
        foreach ($installer->getFollowUpCommands() as $command) {
            if ($siteaccess) {
                $command .= ' --siteaccess=' . escapeshellarg($siteaccess);
            }
            try {
                // With debug, the process notices settings the installation wrote, and leaves the cache of this one alone
                $this->executeCommand($io, $command, 600, [], ['APP_DEBUG' => '1']);
            } catch (\RuntimeException) {
                $failed[] = 'php bin/console ' . $command;
            }
        }
        if ($failed === []) {
            return self::SUCCESS;
        }
        $io->error('The content is installed, but a later step did not finish, see above. Clear the cache and run it again:');
        $io->listing($failed);

        return self::FAILURE;
    }

    /**
     * Shows the warnings, and the errors that make an installation impossible.
     */
    private function isReady(
        SymfonyStyle $io,
        ReadinessReport $report
    ): bool {
        foreach ($report->getWarnings() as $warning) {
            $io->note(array_filter([$warning->message, $warning->remedy]));
        }
        if ($report->isReady()) {
            return true;
        }

        $messages = [];
        foreach ($report->getErrors() as $error) {
            array_push($messages, ...array_filter([$error->message, $error->remedy]));
        }
        $io->error([
            ...$messages,
            'Nothing was installed. See everything with exponential:database:check --for-installation.',
        ]);

        return false;
    }

    private function keepsExistingContent(string $type): bool
    {
        return $this->installers->has($type)
            && (new ReflectionClass($this->installers->get($type)))->getAttributes(KeepsExistingContent::class) !== [];
    }

    private function getHintToInstallAnyway(string $type): string
    {
        if ($this->keepsExistingContent($type)) {
            return 'To update the database, run ibexa:doctrine:migrations:migrate. To install here anyway, add '
                . '--delete-existing-content: this type deletes nothing with it.';
        }

        return 'To delete its content and install again, add --delete-existing-content.';
    }

    private function checkPermissions(): void
    {
        // @todo should take var-dir etc. from composer config or fallback to flex directory scheme
        if (!is_writable('public') && !is_writable('public/var')) {
            $this->output->writeln('[public/ | public/var] is not writable');
            exit(self::EXIT_MISSING_PERMISSIONS);
        }
    }

    private function getConnectionName(): string
    {
        return $this->repositoryConfigurationProvider->getStorageConnectionName();
    }

    private function checkCreateDatabase(OutputInterface $output): void
    {
        if (ConnectionProvider::isMongoDb($this->connection)) {
            $output->writeln('MongoDB creates the database with the first collection.');

            return;
        }

        // SQLite creates the database file on the first connection; it has no
        // CREATE DATABASE, so doctrine:database:create cannot be used for it.
        // On Oracle the tables go into the schema of the user, which an administrator creates.
        $platform = $this->connection->getDatabasePlatform();
        if (!DatabaseCapabilitiesResolver::resolve($platform)->supportsCreateDatabase()) {
            $output->writeln(
                $platform instanceof SQLitePlatform
                    ? 'SQLite detected, skipping doctrine:database:create (the file is created on the first connection).'
                    : 'Skipping doctrine:database:create: on this database, the user of the connection has to exist already.'
            );

            return;
        }

        $output->writeln(
            sprintf(
                'Creating connection <comment>%s</comment> if it does not exist, using doctrine:database:create --if-not-exists',
                $this->getConnectionName()
            )
        );
        try {
            $bufferedOutput = new BufferedOutput();
            $command = sprintf('doctrine:database:create --if-not-exists --connection=%s', $this->getConnectionName());
            $this->executeCommand($bufferedOutput, $command);
            $output->writeln($bufferedOutput->fetch());
        } catch (\RuntimeException $exception) {
            $this->output->writeln(
                sprintf(
                    "<error>The configured database '%s' does not exist or cannot be created (%s).</error>",
                    $this->connection->getDatabase(),
                    $exception->getMessage()
                )
            );
            $this->output->writeln("Please check the database configuration in 'app/config/parameters.yml'");
            exit(self::EXIT_GENERAL_DATABASE_ERROR);
        }
    }

    /**
     * Clear all content related cache (persistence cache).
     */
    private function cacheClear(): void
    {
        $this->cachePool->clear();
    }

    /**
     * Calls indexing commands.
     *
     * @todo This should not be needed once/if the Installer starts using API in the future.
     *       So temporary measure until it is not raw SQL based for the data itself (as opposed to the schema).
     *       This is done after cache clearing to make sure no cached data from before sql import is used.
     *
     * IMPORTANT: This is done using a command because config has change, so container and all services are different.
     *
     * @return bool whether the index has every content item
     */
    private function indexData(
        OutputInterface $output,
        ?string $siteaccess = null
    ): bool {
        $output->writeln(
            sprintf('Search engine re-indexing, executing command exponential:reindex')
        );

        $command = 'exponential:reindex';
        if ($siteaccess) {
            $command .= sprintf(' --siteaccess=%s', $siteaccess);
        }

        $exitCode = $this->executeCommand($output, $command, 300, [ReindexCommand::EXIT_CONTENT_NOT_INDEXED]);
        if ($exitCode !== ReindexCommand::EXIT_CONTENT_NOT_INDEXED) {
            return true;
        }
        $output->writeln('<comment>The installation is complete, but the search index lacks the content items named above.</comment>');

        return false;
    }

    /**
     * @return Installer
     */
    private function getInstaller(
        string $type,
        OutputInterface $output
    ): Installer {
        if (!$this->installers->has($type)) {
            $output->writeln(
                "Unknown install type '$type', available options in currently installed Ibexa package: " .
                implode(', ', array_keys($this->installers->getProvidedServices()))
            );
            exit(self::EXIT_UNKNOWN_INSTALL_TYPE);
        }

        return $this->installers->get($type);
    }

    /**
     * Executes a Symfony command in separate process.
     *
     * Typically useful when configuration has changed, or you are outside of Symfony context (Composer commands).
     *
     * Based on {@see ScriptHandler::executeCommand}.
     *
     * @param OutputInterface $output
     * @param string $cmd Ibexa command to execute, like 'ezplatform:solr_create_index'
     *               Escape any user provided arguments, like: 'assets:install '.escapeshellarg($webDir)
     * @param int $timeout
     * @param int[] $acceptedExitCodes apart from 0
     * @param array<string, string> $environmentVariables added to those of this process
     */
    private function executeCommand(
        OutputInterface $output,
        $cmd,
        $timeout = 300,
        array $acceptedExitCodes = [],
        array $environmentVariables = []
    ): int {
        $phpFinder = new PhpExecutableFinder();
        if (!$phpPath = $phpFinder->find(false)) {
            throw new \RuntimeException('The php executable could not be found. Add it to your PATH environment variable and try again');
        }

        // We don't know which php arguments where used so we gather some to be on the safe side
        $arguments = $phpFinder->findArguments();
        if (false !== ($ini = php_ini_loaded_file())) {
            $arguments[] = '--php-ini=' . $ini;
        }

        // Pass memory_limit in case this was specified as php argument, if not it will most likely be same as $ini.
        if ($memoryLimit = ini_get('memory_limit')) {
            $arguments[] = '-d memory_limit=' . $memoryLimit;
        }

        $phpArgs = implode(' ', array_map('escapeshellarg', $arguments));
        $php = escapeshellarg($phpPath) . ($phpArgs ? ' ' . $phpArgs : '');

        // Make sure to pass along relevant global Symfony options to console command
        $console = escapeshellarg('bin/console');
        if ($output->getVerbosity() > OutputInterface::VERBOSITY_NORMAL) {
            $console .= ' -' . str_repeat('v', $output->getVerbosity() - 1);
        }

        if ($output->isDecorated()) {
            $console .= ' --ansi';
        }

        $console .= ' --env=' . escapeshellarg($this->environment);

        $process = Process::fromShellCommandline(
            implode(' ', [$php, $console, $cmd]),
            null,
            $environmentVariables,
            null,
            $timeout
        );

        $process->run(static function (
            $type,
            $buffer
        ) use ($output): void {
            $output->write($buffer, false);
        });
        $exitCode = $process->getExitCode() ?? 0;
        if ($exitCode !== self::SUCCESS && !in_array($exitCode, $acceptedExitCodes, true)) {
            throw new \RuntimeException(sprintf('An error occurred when executing the "%s" command.', escapeshellarg($cmd)));
        }

        return $exitCode;
    }

    private function changeDefaultAdminPassword(InputInterface $input): int
    {
        $io = new SymfonyStyle($input, $this->output);
        $password = $io->askHidden('Password (your input will be hidden)');

        $commandInput = new ArrayInput([
            'command' => 'ibexa:user:update-user',
            'user' => 'admin',
            '--password' => $password,
        ]);

        $application = $this->getApplication();

        if ($application === null) {
            throw new LogicException('Command application not found');
        }

        try {
            $application->doRun($commandInput, $this->output);
        } catch (ContentFieldValidationException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
