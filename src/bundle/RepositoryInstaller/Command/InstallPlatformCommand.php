<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\RepositoryInstaller\Command;

use Doctrine\DBAL\Connection;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckPurpose;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseReadiness;
use Ibexa\Bundle\RepositoryInstaller\Database\ReadinessReport;
use Ibexa\Bundle\RepositoryInstaller\Installer\Installer;
use Ibexa\Contracts\Core\Container\ApiLoader\RepositoryConfigurationProviderInterface;
use Ibexa\Contracts\Core\Repository\Exceptions\ContentFieldValidationException;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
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
    public const int EXIT_DATABASE_NOT_READY = 9;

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
        private readonly ?DatabaseReadiness $databaseReadiness = null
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
            'Install even if the database holds content items. They are lost.'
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

        $io = new SymfonyStyle($input, $output);
        if ($report?->isDatabaseMissing()) {
            // Most of it can only be asked now that the database exists
            $report = $this->databaseReadiness?->check(CheckPurpose::Installation);
            if ($report !== null && !$this->isReady($io, $report)) {
                return self::EXIT_DATABASE_NOT_READY;
            }
        }

        $isMongoDb = ConnectionProvider::isMongoDb($this->connection);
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
                $io->error([
                    sprintf('The database holds %d content items, which an installation would delete. Nothing was changed.', $contentItems),
                    'To use the database of an existing Exponential installation together with it, run exponential:database:adopt.',
                    'To delete its content and install again, add --delete-existing-content.',
                ]);

                return self::EXIT_DATABASE_HAS_CONTENT;
            }
        }

        // By name only: Doctrine cannot read a column without a type, which Exponential databases on SQLite have
        if (!$isMongoDb && !$this->databaseContentInspector->isEmpty()) {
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

        if ($input->isInteractive() && !$keepsContent) {
            $io->warning(
                'For security reasons, you\'re required to change the default admin password. Remember to follow currently set password validation rules.'
            );

            do {
                $exitCode = $this->changeDefaultAdminPassword($input);
            } while ($exitCode !== self::SUCCESS);
        }

        $this->cacheClear();

        if ($keepsContent) {
            // The built-in search of Exponential uses the same collections
            $io->note('The search index was not changed. Run exponential:reindex to build it for the platform.');
        } elseif (!$input->getOption('skip-indexing')) {
            $this->indexData($output, $siteaccess);
        }

        return self::SUCCESS;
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
        if (!DatabaseCapabilitiesResolver::resolve($this->connection->getDatabasePlatform())->supportsCreateDatabase()) {
            $output->writeln('SQLite detected, skipping doctrine:database:create (the file is created on the first connection).');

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

        $this->executeCommand($output, $command);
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
     */
    private function executeCommand(
        OutputInterface $output,
        $cmd,
        $timeout = 300
    ): void {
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
        ) use ($output): void {
            $output->write($buffer, false);
        });
        $exitCode = $process->getExitCode() ?? 0;
        if ($exitCode !== self::SUCCESS) {
            throw new \RuntimeException(sprintf('An error occurred when executing the "%s" command.', escapeshellarg($cmd)));
        }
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
