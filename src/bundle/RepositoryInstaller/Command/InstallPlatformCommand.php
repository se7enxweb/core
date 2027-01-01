<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\RepositoryInstaller\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Ibexa\Bundle\Core\Command\ReindexCommand;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialDatabaseCheck;
use Ibexa\Bundle\RepositoryInstaller\Installer\Installer;
use Ibexa\Contracts\Core\Container\ApiLoader\RepositoryConfigurationProviderInterface;
use Ibexa\Contracts\Core\Repository\Exceptions\ContentFieldValidationException;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use LogicException;
use Psr\Cache\CacheItemPoolInterface;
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
    public const int EXIT_GENERAL_DATABASE_ERROR = 4;
    public const int EXIT_PARAMETERS_NOT_FOUND = 5;
    public const int EXIT_UNKNOWN_INSTALL_TYPE = 6;
    public const int EXIT_MISSING_PERMISSIONS = 7;
    public const int EXIT_DATABASE_HAS_CONTENT = 8;
    public const int EXIT_DATABASE_USED_BY_EXPONENTIAL = 9;

    private Connection $connection;

    private OutputInterface $output;

    private CacheItemPoolInterface $cachePool;

    private string $environment;

    /** @var ServiceLocator<Installer> */
    private ServiceLocator $installers;

    private RepositoryConfigurationProviderInterface $repositoryConfigurationProvider;

    /**
     * @param ServiceLocator<Installer> $installers
     */
    public function __construct(
        Connection $connection,
        ServiceLocator $installers,
        CacheItemPoolInterface $cachePool,
        string $environment,
        RepositoryConfigurationProviderInterface $repositoryConfigurationProvider,
        private readonly bool $isUsedByExponential = false,
        private readonly ?ExtraLanguagesSupport $extraLanguagesSupport = null
    ) {
        $this->connection = $connection;
        $this->installers = $installers;
        $this->cachePool = $cachePool;
        $this->environment = $environment;
        $this->repositoryConfigurationProvider = $repositoryConfigurationProvider;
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
            'Install even if the database holds content of Exponential. It is lost.'
        );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $this->output = $output;
        $this->checkPermissions();
        $this->checkCreateDatabase($output);

        $io = new SymfonyStyle($input, $output);
        $reason = ExponentialDatabaseCheck::getReasonToStop($this->connection, $this->isUsedByExponential);
        if ($reason !== null) {
            $io->error($reason);

            return self::EXIT_DATABASE_USED_BY_EXPONENTIAL;
        }

        if (!$input->getOption('delete-existing-content')) {
            $contentItems = ExponentialDatabaseCheck::countContentItemsOfExponential($this->connection);
            if ($contentItems > 0) {
                $io->error([
                    sprintf('The database holds %d content items and the version entry of Exponential. An installation would delete data of this website. Nothing was changed.', $contentItems),
                    'If an Exponential in a directory of its own uses the database, set "ibexa.shared_database.used_by_exponential".',
                    'To delete the content and install again, add --delete-existing-content.',
                ]);

                return self::EXIT_DATABASE_HAS_CONTENT;
            }
        }

        // Also when the project hides the tables from Doctrine with a "schema_filter"
        if (ExponentialDatabase::getTableNames($this->connection) !== []) {
            if (!$io->confirm('Running this command will delete data in all Ibexa generated tables. Continue?')) {
                return self::SUCCESS;
            }
        }

        $type = $input->getArgument('type');
        $siteaccess = $input->getOption('siteaccess');
        $installer = $this->getInstaller($type, $output);

        $installer->setOutput($output);

        $installer->importSchema();
        $installer->importData();
        $installer->importBinaries();
        $obstacle = $this->extraLanguagesSupport !== null && $this->hasTablesOfExtraLanguages()
            ? $this->extraLanguagesSupport->register()
            : null;
        if ($obstacle !== null) {
            $io->note($obstacle);
        }

        if ($input->isInteractive()) {
            $io->warning(
                'For security reasons, you\'re required to change the default admin password. Remember to follow currently set password validation rules.'
            );

            do {
                $exitCode = $this->changeDefaultAdminPassword($input);
            } while ($exitCode !== self::SUCCESS);
        }

        $this->cacheClear();

        if (!$input->getOption('skip-indexing')) {
            $this->indexData($output, $siteaccess);
        }

        return self::SUCCESS;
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
        // SQLite: the .db file is created automatically on first connect; listDatabases()
        // is not supported by SQLite so doctrine:database:create would fail.
        // On Oracle the tables go into the schema of the user, which an administrator creates.
        $platform = $this->connection->getDatabasePlatform();
        if (!DatabaseCapabilitiesResolver::resolve($platform)->supportsCreateDatabase()) {
            $output->writeln(
                $platform instanceof SqlitePlatform
                    ? 'SQLite detected — skipping doctrine:database:create (file will be created automatically).'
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
            $this->output->writeln('Please check DATABASE_URL in .env.local (or .env, or the environment) and the doctrine.dbal settings in config/packages/doctrine.yaml');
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
     */
    private function indexData(
        OutputInterface $output,
        ?string $siteaccess = null
    ): void {
        $output->writeln(
            sprintf('Search engine re-indexing, executing command exponential:reindex')
        );

        $command = 'exponential:reindex';
        if ($siteaccess) {
            $command .= sprintf(' --siteaccess=%s', $siteaccess);
        }

        $exitCode = $this->executeCommand($output, $command, 300, [ReindexCommand::EXIT_CONTENT_NOT_INDEXED]);
        if ($exitCode === ReindexCommand::EXIT_CONTENT_NOT_INDEXED) {
            $output->writeln('<comment>The installation is complete, but the search index lacks the content items named above.</comment>');
        }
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
     */
    private function executeCommand(
        OutputInterface $output,
        $cmd,
        $timeout = 300,
        array $acceptedExitCodes = []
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
            null,
            null,
            $timeout
        );

        $process->run(static function (
            $type,
            $buffer
        ) use ($output) {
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
