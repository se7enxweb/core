<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\RepositoryInstaller\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Ibexa\Bundle\Core\ApiLoader\RepositoryConfigurationProvider;
use Ibexa\Bundle\Core\Command\BackwardCompatibleCommand;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use Ibexa\Bundle\RepositoryInstaller\Installer\Installer;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use Psr\Cache\CacheItemPoolInterface;
use Sensio\Bundle\DistributionBundle\Composer\ScriptHandler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

final class InstallPlatformCommand extends Command implements BackwardCompatibleCommand
{
    protected static $defaultName = 'exponential:install|ibexa:install|ezplatform:install';

    private Connection $connection;

    private OutputInterface $output;

    private CacheItemPoolInterface $cachePool;

    private string $environment;

    private ServiceLocator $installers;

    private RepositoryConfigurationProvider $repositoryConfigurationProvider;

    /** @var string */
    private $projectDir;

    private DatabaseContentInspector $databaseContentInspector;

    public const EXIT_GENERAL_DATABASE_ERROR = 4;
    public const EXIT_PARAMETERS_NOT_FOUND = 5;
    public const EXIT_UNKNOWN_INSTALL_TYPE = 6;
    public const EXIT_MISSING_PERMISSIONS = 7;
    public const EXIT_DATABASE_HAS_CONTENT = 8;

    private ?ExtraLanguagesSupport $extraLanguagesSupport;

    public function __construct(
        Connection $connection,
        ServiceLocator $installers,
        CacheItemPoolInterface $cachePool,
        string $environment,
        RepositoryConfigurationProvider $repositoryConfigurationProvider,
        string $projectDir = '',
        ?DatabaseContentInspector $databaseContentInspector = null,
        ?ExtraLanguagesSupport $extraLanguagesSupport = null
    ) {
        $this->extraLanguagesSupport = $extraLanguagesSupport;
        $this->connection = $connection;
        $this->installers = $installers;
        $this->cachePool = $cachePool;
        $this->environment = $environment;
        $this->repositoryConfigurationProvider = $repositoryConfigurationProvider;
        $this->projectDir = $projectDir;
        $this->databaseContentInspector = $databaseContentInspector ?? new DatabaseContentInspector($connection);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('exponential:install');
        $this->setAliases($this->getDeprecatedAliases());
        $this->addArgument(
            'type',
            InputArgument::OPTIONAL,
            'The type of install. Available options: ' . implode(', ', array_keys($this->installers->getProvidedServices())),
            'exponential-oss'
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
        $this->checkCreateDatabase($output);

        if (!$input->getOption('delete-existing-content')) {
            $contentItems = $this->databaseContentInspector->countContentItems();
            if ($contentItems > 0) {
                (new SymfonyStyle($input, $output))->error([
                    sprintf('The database holds %d content items, which an installation would delete. Nothing was changed.', $contentItems),
                    'To use the database of an existing Exponential installation together with it, run exponential:database:adopt.',
                    'To delete its content and install again, add --delete-existing-content.',
                ]);

                return self::EXIT_DATABASE_HAS_CONTENT;
            }
        }

        $schemaManager = $this->connection->getSchemaManager();
        // By name only: Doctrine cannot read a column without a type, which Exponential databases on SQLite have
        if (!empty($schemaManager->listTableNames())) {
            $io = new SymfonyStyle($input, $output);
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
        $this->importNgLayoutsSchema($output);
        $installer->importBinaries();
        if ($this->extraLanguagesSupport !== null && $this->hasTablesOfExtraLanguages()) {
            $obstacle = $this->extraLanguagesSupport->register();
            if ($obstacle !== null) {
                $output->writeln('<comment>' . $obstacle . '</comment>');
            }
        }
        $this->cacheClear();

        if (!$input->getOption('skip-indexing')) {
            $this->indexData($output, $siteaccess);
        }

        $output->writeln('Generating GraphQL schema...');
        $this->executeCommand($output, 'ibexa:graphql:generate-schema');

        $output->writeln('Dumping JS translation files...');
        $this->executeCommand($output, 'bazinga:js-translation:dump public/assets --merge-domains');

        return self::SUCCESS;
    }

    /**
     * An installer of a project can have a schema of its own, without these tables.
     */
    private function hasTablesOfExtraLanguages(): bool
    {
        return ExponentialDatabase::hasTables($this->connection, array_merge(['ezsite_data'], Gateway::TABLES));
    }

    private function checkPermissions(): void
    {
        // @todo should take var-dir etc. from composer config or fallback to flex directory scheme
        if (!is_writable('public') && !is_writable('public/var')) {
            $this->output->writeln('[public/ | public/var] is not writable');
            exit(self::EXIT_MISSING_PERMISSIONS);
        }
    }

    private function checkCreateDatabase(OutputInterface $output): void
    {
        // SQLite auto-creates the file on first connection; getListDatabasesSQL is unsupported.
        if ($this->connection->getDatabasePlatform() instanceof SqlitePlatform) {
            $dbFile = $this->connection->getDatabase();
            $output->writeln(sprintf('SQLite: ensuring database file directory exists for <comment>%s</comment>', $dbFile));
            $dir = dirname($dbFile);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }

            return;
        }

        $output->writeln(
            sprintf(
                'Creating database <comment>%s</comment> if it does not exist, using doctrine:database:create --if-not-exists',
                $this->connection->getDatabase()
            )
        );
        try {
            $bufferedOutput = new BufferedOutput();
            $connectionName = $this->repositoryConfigurationProvider->getStorageConnectionName();
            $command = sprintf('doctrine:database:create --if-not-exists --connection=%s', $connectionName);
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
            $this->projectDir ?: null,
            null,
            null,
            $timeout
        );

        $process->run(static function (
            $type,
            $buffer
        ) use ($output) { $output->write($buffer, false); });
        if (!$process->getExitCode() === 1) {
            throw new \RuntimeException(sprintf('An error occurred when executing the "%s" command.', escapeshellarg($cmd)));
        }
    }

    /**
     * Apply Netgen Layouts SQLite schema after main install.
     * Netgen Layouts does not register a SchemaBuilderSubscriber, so its tables
     * are not included in importSchema(). For SQLite we apply them automatically.
     */
    private function importNgLayoutsSchema(OutputInterface $output): void
    {
        if (!$this->connection->getDatabasePlatform() instanceof SqlitePlatform) {
            return;
        }

        $schemaFile = $this->projectDir . '/vendor/netgen/layouts-core/resources/data/schema.sqlite.sql';
        if (!file_exists($schemaFile)) {
            return;
        }

        $sql = file_get_contents($schemaFile);
        $queries = $sql === false ? false : preg_split('(;\\s*$)m', $sql);
        if ($queries === false) {
            throw new \RuntimeException(sprintf('Could not read the statements of %s', $schemaFile));
        }
        $queries = array_filter($queries);
        $output->writeln(sprintf(
            '<info>Executing %d Netgen Layouts queries from <comment>%s</comment></info>',
            count($queries),
            $schemaFile
        ));

        foreach ($queries as $query) {
            $this->connection->exec($query);
        }
    }

    public function getDeprecatedAliases(): array
    {
        return ['ibexa:install', 'ezplatform:install'];
    }
}

class_alias(InstallPlatformCommand::class, 'EzSystems\PlatformInstallerBundle\Command\InstallPlatformCommand');
