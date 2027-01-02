<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Schema\Table;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use Ibexa\Bundle\RepositoryInstaller\Adoption\SchemaAdopter;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopyMarker;
use Ibexa\Contracts\DoctrineSchema\Database\Collation\CollationCheckInterface;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\MissingRightException;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\DoctrineDatabase as SiteData;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;

/**
 * The check for every database Doctrine DBAL has a driver for.
 */
final class SqlDatabaseCheck implements DatabaseCheck
{
    /** Name of the result for a database exponential:database:switch did not finish */
    public const string UNFINISHED_COPY = 'unfinished copy';

    /** Product, class with its questions and public level, by driver of Doctrine */
    private const array DRIVERS = [
        'pdo_mysql' => ['MySQL', MySqlCheck::class, SupportLevel::Supported],
        'mysqli' => ['MySQL', MySqlCheck::class, SupportLevel::Supported],
        'pdo_pgsql' => ['PostgreSQL', PostgreSqlCheck::class, SupportLevel::Supported],
        'pgsql' => ['PostgreSQL', PostgreSqlCheck::class, SupportLevel::Supported],
        'pdo_sqlite' => ['SQLite', SqliteCheck::class, SupportLevel::Supported],
        'sqlite3' => ['SQLite', SqliteCheck::class, SupportLevel::Supported],
        'oci8' => ['Oracle', OracleCheck::class, SupportLevel::TestVersion],
        'sqlsrv' => ['SQL Server', SqlServerCheck::class, SupportLevel::TestVersion],
    ];

    /** The error of MySQL and MariaDB for a database that does not exist */
    private const int MYSQL_UNKNOWN_DATABASE = 1049;

    /** The error of SQL Server for one that does not exist, or that the user must not open */
    private const int SQL_SERVER_CANNOT_OPEN_DATABASE = 4060;

    public function __construct(
        private readonly Connection $connection,
        private readonly DatabaseContentInspector $contentInspector,
        private readonly SchemaAdopter $schemaAdopter,
        private readonly ?CollationCheckInterface $collationCheck = null
    ) {}

    public function supports(): bool
    {
        return ($this->connection->getParams()['driverClass'] ?? null) !== MongoDbDriver::class;
    }

    public function getDatabase(): DatabaseDescription
    {
        [$product, , $level] = $this->getDriver();
        $description = new DatabaseDescription($product, null, $level);
        // The first connection would create the file
        if (!$this->isExtensionLoaded() || $this->isFileMissing()) {
            return $description;
        }

        try {
            return $this->getEngine()?->describe($this->connection)
                ?? new DatabaseDescription($product, $this->connection->getServerVersion(), $level);
        } catch (Exception) {
            return $description;
        }
    }

    public function check(CheckPurpose $purpose): iterable
    {
        yield $this->checkExtension();
        if (!$this->isExtensionLoaded()) {
            return;
        }

        $connected = $this->checkConnection($purpose);
        yield $connected;
        if ($connected->status !== CheckStatus::Ok || $connected->name === CheckResult::MISSING_DATABASE) {
            return;
        }

        $database = $this->getDatabase();
        yield from $this->checkVersion($database);

        $engine = $this->getEngine();
        if ($engine === null) {
            yield CheckResult::warning(
                'rights',
                sprintf('Character set and rights are not looked at on %s.', $database->product),
                'Make sure that the user can create and change tables, and that the database stores Unicode.'
            );
        } else {
            yield from $this->guard('character set', fn (): iterable => $engine->checkCharacterSet($this->connection));
            yield from $this->guard('rights', fn (): iterable => $engine->checkRights($this->connection, $purpose));
        }

        $unfinishedCopy = [...$this->guard(self::UNFINISHED_COPY, $this->checkIsFinished(...))];
        if ($unfinishedCopy !== []) {
            // The indexes that are missing come with the rest of the copy
            yield from $unfinishedCopy;

            return;
        }
        if ($purpose === CheckPurpose::Use) {
            yield from $this->guard('schema', $this->checkContent(...));
        }
    }

    private function checkExtension(): CheckResult
    {
        $driver = $this->getDriverName();
        if ($driver === '') {
            return CheckResult::ok('php extension', 'The connection has a driver of the project.');
        }
        if (!$this->isExtensionLoaded()) {
            return CheckResult::error(
                'php extension',
                sprintf('PHP does not have the extension %s.', $driver),
                sprintf('Install and enable it for the command line and for the web server, both with PHP %s.', PHP_VERSION)
            );
        }
        if (in_array($driver, ['pdo_sqlsrv', 'pdo_oci'], true)) {
            $better = $driver === 'pdo_oci' ? 'oci8' : 'sqlsrv';

            return CheckResult::warning(
                'php extension',
                sprintf('The platform is made for the extension %s, not for %s.', $better, $driver),
                sprintf('Start DATABASE_URL with %s://.', $better)
            );
        }

        return CheckResult::ok('php extension', sprintf('PHP %s has %s %s.', PHP_VERSION, $driver, (string)phpversion($driver)));
    }

    private function checkConnection(CheckPurpose $purpose): CheckResult
    {
        if ($this->isFileMissing()) {
            return $this->checkMissingFile($purpose);
        }

        try {
            $this->connection->getServerVersion();
        } catch (Exception $e) {
            if ($this->isUnknownDatabase($e)) {
                $message = sprintf('The server does not have %s.', $this->getAddress());

                return $purpose === CheckPurpose::Installation
                    ? CheckResult::ok(CheckResult::MISSING_DATABASE, $message . ' The installation tries to create it.')
                    : CheckResult::error(
                        CheckResult::MISSING_DATABASE,
                        $message,
                        'Check the name in DATABASE_URL, or run exponential:install for a new site.'
                    );
            }

            return CheckResult::error(
                'connection',
                sprintf('No connection to %s: %s', $this->getAddress(), $this->clean($e->getMessage())),
                'Check DATABASE_URL, and that the server runs and accepts connections from here.'
                    . ($this->getDriver()[1] === OracleCheck::class ? ' An administrator has to create the user first.' : '')
            );
        }

        return CheckResult::ok('connection', sprintf('Connected to %s.', $this->getAddress()));
    }

    private function checkMissingFile(CheckPurpose $purpose): CheckResult
    {
        $path = $this->getPath();
        if ($purpose === CheckPurpose::Use) {
            return CheckResult::error(
                CheckResult::MISSING_DATABASE,
                sprintf('The file %s does not exist.', $path),
                'Check the path in DATABASE_URL, or run exponential:install for a new site.'
            );
        }
        if (!is_writable(dirname($path))) {
            return CheckResult::error(
                'rights',
                sprintf('The file %s does not exist, and this user cannot create it.', $path),
                'Create its directory, and give this user and the one of the web server the right to write to it.'
            );
        }

        return CheckResult::ok(CheckResult::MISSING_DATABASE, sprintf('The file %s is created by the installation.', $path));
    }

    /**
     * @return iterable<CheckResult>
     */
    private function checkVersion(DatabaseDescription $database): iterable
    {
        $name = trim($database->product . ' ' . $database->version);
        yield match ($database->level) {
            SupportLevel::Supported => CheckResult::ok('level', sprintf('%s is supported.', $name)),
            SupportLevel::TestVersion => CheckResult::warning(
                'level',
                sprintf('%s: the platform is a test version on this database.', $name),
                'Do not use it for a public site yet.'
            ),
            SupportLevel::Untested => CheckResult::warning(
                'level',
                sprintf('%s: the platform was not tested on this database.', $name),
                'Try your site on a copy first. The supported databases are MySQL, MariaDB, PostgreSQL and SQLite.'
            ),
        };

        $oldest = $this->getEngine()?->getOldestTestedVersion($database);
        if ($oldest !== null && $database->version !== null && version_compare($database->version, $oldest, '<')) {
            yield CheckResult::warning(
                'version',
                sprintf('%s is older than the oldest version the platform is tested on, which is %s.', $name, $oldest),
                'Update the database server.'
            );
        }

        $params = $this->connection->getParams();
        if (
            in_array($database->product, ['MySQL', 'MariaDB'], true)
            && isset($params['serverVersion'])
            && ($database->product === 'MariaDB') !== $this->connection->getDatabasePlatform() instanceof MariaDBPlatform
        ) {
            yield CheckResult::warning(
                'configured version',
                sprintf('The settings name the version "%s", and the server is %s.', (string)$params['serverVersion'], $name),
                sprintf(
                    'Set serverVersion in DATABASE_URL to %s%s.',
                    (string)$database->version,
                    $database->product === 'MariaDB' ? '-MariaDB' : ''
                )
            );
        }
    }

    /**
     * @return iterable<CheckResult>
     *
     * @throws Exception
     */
    private function checkIsFinished(): iterable
    {
        if (CopyMarker::isIn($this->connection)) {
            yield CheckResult::error(
                self::UNFINISHED_COPY,
                'exponential:database:switch began to copy a site into this database, and did not finish.',
                'Set DATABASE_URL to the old database, and run the command again with --resume.'
            );
        }
    }

    /**
     * @return iterable<CheckResult>
     *
     * @throws Exception
     */
    private function checkContent(): iterable
    {
        if ($this->contentInspector->isEmpty()) {
            yield CheckResult::error('schema', 'The database is empty.', 'Run exponential:install.');

            return;
        }

        $hasExponentialNames = $this->contentInspector->hasExponentialContentTable();
        if (!$hasExponentialNames && !$this->contentInspector->hasPlatformContentTable()) {
            yield CheckResult::error(
                'schema',
                'The database has tables, but none for content of the platform or of Exponential.',
                'Check DATABASE_URL, or run exponential:install on an empty database.'
            );

            return;
        }

        $usesExponentialNames = $this->contentInspector->usesExponentialNames();
        $hasBothTables = $this->contentInspector->hasBothContentTables();
        $usesEmptyTables = $this->contentInspector->usesEmptyOneOfBothContentTables();
        if ($usesExponentialNames && $usesEmptyTables) {
            yield CheckResult::error(
                'shared',
                'The platform is set to use the tables of Exponential, which have no content. The database has tables of the platform too.',
                'If the content is in those, set "ibexa.shared_database.names: platform" in config/packages/ibexa.yaml, '
                . 'also next to "exponential_root", and clear the cache.'
            );

            return;
        }
        if ($hasBothTables ? $usesEmptyTables : $hasExponentialNames !== $usesExponentialNames) {
            yield $hasExponentialNames
                ? CheckResult::error(
                    'shared',
                    'The tables have the names of Exponential, and the platform is not set to use them.',
                    'Set "ibexa.shared_database.names: exponential" in config/packages/ibexa.yaml, then run exponential:database:adopt.'
                )
                : CheckResult::error(
                    'shared',
                    'The platform is set to use the table names of Exponential, and the tables have those of the platform.',
                    'Set "ibexa.shared_database.names: platform" in config/packages/ibexa.yaml, also next to "exponential_root", '
                    . 'and clear the cache.'
                );

            return;
        }

        yield CheckResult::ok('shared', match (true) {
            ExponentialDatabase::isUsedBy($this->connection) => 'The database belongs to an Exponential installation, which shares it with the platform.',
            $hasBothTables && !$usesExponentialNames => 'The platform uses its own tables. Those of the Exponential kernel are beside them.',
            default => 'The database belongs to the platform alone.',
        });

        yield from $this->checkSiteData();
        yield from $this->checkSchema($usesExponentialNames);
        yield from $this->checkCollations();
    }

    /**
     * Without this right the platform stops, because it cannot know whether the website has more than 62 languages.
     *
     * @return iterable<CheckResult>
     *
     * @throws Exception
     */
    private function checkSiteData(): iterable
    {
        try {
            (new SiteData($this->connection))->getValue(ExtraLanguagesGuard::STATE_NAME);
        } catch (MissingRightException) {
            yield CheckResult::error(
                'right to read ibexa_site_data',
                'The database user is not allowed to read the table ibexa_site_data (ezsite_data on a database of Exponential).',
                'Give the user the right to read it. Without it the platform does not save anything.'
            );
        }
    }

    /**
     * @return iterable<CheckResult>
     *
     * @throws Exception
     */
    private function checkCollations(): iterable
    {
        // No difference is no proof: the check looks at nothing when it does not know the collation of the content
        $differences = $this->collationCheck?->findDifferences($this->connection, $this->schemaAdopter->getTableNames()) ?? [];
        // The database converts texts of another character set, so it can compare them. See "character set of the tables".
        $tables = array_filter(array_map(
            static fn (array $collations): array => array_values(array_filter(
                $collations,
                static fn (string $collation): bool => str_starts_with($collation, 'utf8mb4_')
            )),
            $differences
        ));
        if ($tables !== []) {
            yield CheckResult::warning(
                'collation',
                sprintf(
                    '%d tables have another collation than the content. The database can refuse to compare their texts.',
                    count($tables)
                ),
                'Make a backup, then give each of them the collation of the content. '
                . 'Columns with a collation that ends in "_bin" keep theirs.',
                array_map(
                    static fn (string $table, array $collations): string => $table . ': ' . implode(', ', $collations),
                    array_keys($tables),
                    array_values($tables)
                )
            );
        }
    }

    /**
     * @return iterable<CheckResult>
     *
     * @throws Exception
     */
    private function checkSchema(bool $isShared): iterable
    {
        $untypedColumns = $this->schemaAdopter->findUntypedColumns();
        if ($untypedColumns !== []) {
            yield CheckResult::error(
                'schema',
                'Some columns have no type, and the platform cannot read their tables.',
                'Create each of these tables again with a type for every column, and copy its rows.',
                $untypedColumns
            );

            return;
        }

        $plan = $this->schemaAdopter->plan();
        $remedy = $isShared
            ? 'Run exponential:database:adopt: it shows what is missing, and adds it with --apply.'
            : 'Make a backup, then run ibexa:doctrine:migrations:migrate.';
        $missing = array_map($this->getTableName(...), array_values($plan->getTables()));
        foreach ($plan->getColumns() as ['table' => $table, 'column' => $column]) {
            $missing[] = $this->getTableName($table) . '.' . $column->getObjectName()->toString();
        }
        yield $missing === []
            ? CheckResult::ok('schema', 'The database has every table and column of the platform.')
            : CheckResult::error('schema', sprintf('%d tables or columns are missing.', count($missing)), $remedy, $missing);

        $indexes = [];
        foreach ($plan->getIndexes() as ['table' => $table, 'index' => $index]) {
            $indexes[] = $this->getTableName($table) . '.' . $index->getObjectName()->toString();
        }
        if ($indexes !== []) {
            yield CheckResult::warning(
                'indexes',
                sprintf('%d indexes are missing. Pages of a large site are slow without them.', count($indexes)),
                $remedy,
                $indexes
            );
        }

        $differences = array_map(
            static fn (array $difference): string => sprintf(
                '%s.%s: %s',
                $difference['table'],
                $difference['name'],
                $difference['problem']
            ),
            $plan->getDifferences()
        );
        if ($differences !== []) {
            yield CheckResult::warning(
                'definitions',
                sprintf('%d columns or indexes are defined in another way than in a new installation.', count($differences)),
                'Most of them do no harm. Read the list (-v) before you change anything.',
                array_values($differences)
            );
        }
    }

    /**
     * A question the database does not understand is no reason to stop, and no proof of a fault either.
     *
     * @param callable(): iterable<CheckResult> $check
     *
     * @return iterable<CheckResult>
     */
    private function guard(
        string $name,
        callable $check
    ): iterable {
        try {
            foreach ($check() as $result) {
                yield $result;
            }
        } catch (Exception $e) {
            yield CheckResult::warning($name, 'This could not be looked at: ' . $this->clean($e->getMessage()));
        }
    }

    private function getTableName(Table $table): string
    {
        return $table->getObjectName()->getUnqualifiedName()->getValue();
    }

    private function getDriverName(): string
    {
        $params = $this->connection->getParams();

        return isset($params['driverClass']) ? '' : (string)($params['driver'] ?? '');
    }

    /**
     * @return array{string, class-string<SqlEngineCheck>|null, SupportLevel}
     */
    private function getDriver(): array
    {
        return self::DRIVERS[$this->getDriverName()] ?? ['another database', null, SupportLevel::Untested];
    }

    private function getEngine(): ?SqlEngineCheck
    {
        $class = $this->getDriver()[1];

        return $class === null ? null : new $class();
    }

    private function isExtensionLoaded(): bool
    {
        $driver = $this->getDriverName();

        return $driver === '' || extension_loaded($driver);
    }

    private function getPath(): string
    {
        return (string)($this->connection->getParams()['path'] ?? '');
    }

    private function isFileMissing(): bool
    {
        $path = $this->getPath();

        return $path !== '' && $path !== ':memory:' && !str_starts_with($path, 'file:') && !file_exists($path);
    }

    private function isUnknownDatabase(Exception $e): bool
    {
        return match ($this->getDriver()[1]) {
            MySqlCheck::class => $e->getCode() === self::MYSQL_UNKNOWN_DATABASE,
            // PostgreSQL has a code for it, which PHP does not pass on when a connection fails
            PostgreSqlCheck::class => preg_match('/database "[^"]*" does not exist/', $e->getMessage()) === 1,
            SqlServerCheck::class => $e->getCode() === self::SQL_SERVER_CANNOT_OPEN_DATABASE,
            default => false,
        };
    }

    /**
     * Names the database without user and password.
     */
    private function getAddress(): string
    {
        $params = $this->connection->getParams();
        if ($this->getPath() !== '') {
            return 'the file ' . $this->getPath();
        }

        return sprintf(
            'the database "%s" on %s',
            (string)($params['dbname'] ?? ''),
            (string)($params['host'] ?? $params['unix_socket'] ?? 'this server')
        );
    }

    private function clean(string $message): string
    {
        $password = (string)($this->connection->getParams()['password'] ?? '');

        return $password === '' ? $message : str_replace([$password, rawurlencode($password)], '***', $message);
    }
}
