<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\MalformedDsnException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tools\DsnParser;
use Ibexa\Bundle\DoctrineSchema\Doctrine\SqliteSchemaManagerFactory;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use Ibexa\Bundle\RepositoryInstaller\Adoption\SchemaAdopter;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckPurpose;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckResult;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseDescription;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseReadiness;
use Ibexa\Bundle\RepositoryInstaller\Database\SqlDatabaseCheck;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesInterface;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Contracts\DoctrineSchema\Database\DatabasePlatformName;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\TriggerNumbering;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;
use Ibexa\DoctrineSchema\Database\Oracle\OracleMiddleware;
use Ibexa\DoctrineSchema\Database\SqlServer\SqlServerMiddleware;
use SensitiveParameter;

/**
 * Copies the database of the site into an empty one, which may be another product, and compares both.
 *
 * It never writes to the database of the site, and never changes a setting. What it reads is one state of that
 * database: what is saved later is not in the copy.
 */
final class DatabaseCopier
{
    private const array ENGINES = [
        DatabasePlatformName::MySQL->value => MySqlCopyEngine::class,
        DatabasePlatformName::PostgreSQL->value => PostgreSqlCopyEngine::class,
        DatabasePlatformName::SQLite->value => SqliteCopyEngine::class,
        DatabasePlatformName::SQLServer->value => SqlServerCopyEngine::class,
        DatabasePlatformName::Oracle->value => OracleCopyEngine::class,
    ];

    /** The tests cannot build a database of Exponential on it yet */
    private const array ENGINES_WITHOUT_EXPONENTIAL = [OracleCopyEngine::class];

    /** Rows between two commits */
    private const int COMMITTED_ROWS = 20000;

    /** Values that do not fit, named by a dry run for each table */
    private const int NAMED_PROBLEMS = 10;

    /** Exponential has more than 200 tables with a trigger on Oracle */
    private const int NAMED_TABLES = 20;

    /**
     * @param bool $isUsedByExponential what the project says about its database, which may not show it
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly DatabaseContentInspector $contentInspector,
        private readonly SchemaBuilderInterface $schemaBuilder,
        private readonly bool $isUsedByExponential = false
    ) {}

    /**
     * @param string $address of the new database, as in DATABASE_URL
     *
     * @throws CopyRefusedException
     * @throws Exception
     */
    public function copy(
        #[SensitiveParameter]
        string $address,
        CopyOptions $options,
        CopyProgress $progress
    ): CopyResult {
        // First: a database without SQL cannot answer what checkSource() asks
        $sourceParams = $this->getSourceParams();
        $isShared = $this->checkSource($options);
        $targetParams = $this->parseAddress($address);

        $progress->startStep('Looking at the new database');
        $notes = [];
        $targetDescription = $this->checkTarget($targetParams, $options, $notes);
        $target = $this->connect($this->isFileMissing($targetParams) && $options->isDryRun
            // A connection would create the file
            ? ['driver' => 'pdo_sqlite', 'memory' => true]
            : $targetParams);

        $source = $this->connect($sourceParams);
        $sourceEngine = $this->getEngine($source);
        $targetEngine = $this->getEngine($target);
        if ($isShared && array_intersect([$sourceEngine::class, $targetEngine::class], self::ENGINES_WITHOUT_EXPONENTIAL) !== []) {
            throw new CopyRefusedException(
                'A database that an Exponential installation uses too cannot be copied to or from Oracle yet.'
            );
        }
        $numberedTables = array_keys(TriggerNumbering::find($source));
        if ($numberedTables !== []) {
            throw new CopyRefusedException(sprintf(
                'Triggers with a sequence number the rows of %d tables in the old database, and this command cannot copy '
                . 'that yet: %s. New rows would get no id in the new database. Nothing was copied: the site can stay on '
                . 'Oracle as it is. The command has no option to leave tables out.',
                count($numberedTables),
                implode(', ', array_slice($numberedTables, 0, self::NAMED_TABLES))
                    . (count($numberedTables) > self::NAMED_TABLES ? ', and others' : '')
            ));
        }
        $rowSource = $this->connectReader($sourceEngine, $sourceParams);
        // Refuses a driver that cannot read the new tables for the comparison
        $targetEngine->getSourceParams($targetParams);

        $marker = new CopyMarker($target);
        $sourceId = $this->getId($sourceParams);
        $isResumed = $this->checkIsUsable($target, $marker, $sourceId, $options);

        $sourceEngine->startSnapshot($rowSource);
        try {
            $progress->startStep('Reading the tables of the old database');
            $factory = $this->createTableFactory($source, $target);
            $tables = $this->describeTables($source, $factory, $notes);
            array_push($notes, ...$factory->getNotes(), ...$this->describeUncopied($sourceEngine, $source));
            if ($sourceEngine instanceof SqlServerCopyEngine && !$targetEngine instanceof SqlServerCopyEngine) {
                $notes[] = 'Dates have fractions of a second on SQL Server only. They are cut off.';
            }

            if ($options->isDryRun) {
                $progress->startStep('Reading every row, writing nothing');
                [$rows, $problems] = $this->tryTables($tables, $rowSource, $sourceEngine, $source, $target, $progress);
                $sourceEngine->endSnapshot($rowSource);

                return new CopyResult(
                    $this->describeSource(),
                    $this->describe($targetDescription),
                    $rows,
                    $notes,
                    $problems,
                    [],
                    $isShared
                );
            }

            $targetEngine->prepareTarget($target);
            $progress->startStep('Creating the tables');
            if (!$isResumed) {
                $marker->create($sourceId);
            }
            $this->createTables($target, $tables, $isResumed);

            $progress->startStep('Copying and comparing the rows');
            $rows = [];
            $emptyTexts = 0;
            $targetReader = $this->connectReader($targetEngine, $targetParams);
            foreach ($tables as $table) {
                $rows[$table->name] = $this->copyTable(
                    $table,
                    $rowSource,
                    $sourceEngine,
                    $source,
                    $target,
                    $targetEngine,
                    $targetReader,
                    $marker,
                    $isResumed,
                    $progress,
                    $emptyTexts
                );
            }
            array_push($notes, ...$this->describeEmptyTexts($source, $target, $emptyTexts));

            $progress->startStep('Adding indexes and foreign keys');
            array_push($notes, ...$this->addIndexesAndKeys($target, $tables));

            $progress->startStep('Setting and comparing the counters for new ids');
            $this->copyCounters($source, $sourceEngine, $target, $targetEngine, $tables);
            $sourceEngine->endSnapshot($rowSource);
        } finally {
            // Also gives up the snapshot after an error
            $rowSource->close();
        }

        $progress->startStep('Looking for rows added or deleted meanwhile');
        $changedTables = $this->findChangedTables($source, $rows);
        $marker->drop();

        return new CopyResult(
            $this->describeSource(),
            $this->describe($targetDescription),
            $rows,
            $notes,
            [],
            $changedTables,
            $isShared
        );
    }

    /**
     * @return bool whether an Exponential installation uses the database too
     */
    private function checkSource(CopyOptions $options): bool
    {
        if ($this->contentInspector->isEmpty()) {
            throw new CopyRefusedException('The database of the site is empty: there is nothing to copy.');
        }
        if (CopyMarker::isIn($this->connection)) {
            throw new CopyRefusedException(
                'The site is already set to the new database, and its copy was not finished. '
                . 'Set DATABASE_URL back to the old database, then run the command again with --resume.'
            );
        }

        $isShared = $this->isUsedByExponential
            || $this->contentInspector->hasExponentialContentTable()
            || ExponentialDatabase::isUsedBy($this->connection);
        if ($isShared && !$options->isExponentialIncluded) {
            throw new CopyRefusedException(
                'An Exponential installation uses this database too, and would stay on the old one. '
                . 'To move both, run the command again with --with-exponential: it copies every table, '
                . 'and you set the new database in Exponential as well.'
            );
        }

        return $isShared;
    }

    /**
     * @return array<string, mixed>
     */
    private function getSourceParams(): array
    {
        $params = $this->connection->getParams();
        // A copy of the server may be behind
        $params = array_merge($params, $params['primary'] ?? []);
        if (isset($params['driverClass'])) {
            throw new CopyRefusedException('The site uses a database this command cannot read yet.');
        }

        return $this->completeParams($params);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseAddress(
        #[SensitiveParameter]
        string $address
    ): array {
        if (str_starts_with($address, 'mongodb')) {
            throw new CopyRefusedException('This command cannot copy to MongoDB yet.');
        }
        try {
            $params = (new DsnParser(ConnectionFactory::DEFAULT_SCHEME_MAP))->parse($address);
        } catch (MalformedDsnException) {
            throw new CopyRefusedException(
                'The address of the new database cannot be read. Characters like @, / and # in a password have to be '
                . 'URL-encoded, as in DATABASE_URL.'
            );
        }

        return $this->completeParams($params);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function completeParams(array $params): array
    {
        // The version is asked from the server: a wrong one in the settings would lead to wrong types
        unset(
            $params['primary'],
            $params['replica'],
            $params['wrapperClass'],
            $params['serverVersion'],
            $params['url'],
            $params['keepReplica']
        );
        $driver = (string)($params['driver'] ?? '');
        if (str_contains($driver, 'mysql')) {
            $params['charset'] = 'utf8mb4';
        } elseif (str_contains($driver, 'pgsql')) {
            $params['charset'] = 'utf8';
        } elseif (str_contains($driver, 'sqlsrv')) {
            $params['charset'] = 'UTF-8';
        } elseif (str_contains($driver, 'oci')) {
            $params['charset'] = 'utf8';
        }

        return $params;
    }

    /**
     * Without the middlewares of the project: a log of every statement would fill the memory, and the names of tables
     * have to be those in the database.
     *
     * @param array<string, mixed> $params
     */
    private function connect(array $params): Connection
    {
        $configuration = new Configuration();
        $configuration->setSchemaManagerFactory(new SqliteSchemaManagerFactory(new DefaultSchemaManagerFactory()));
        if (($params['driver'] ?? '') === 'sqlsrv') {
            // Makes the tables as the platform does, and writes given ids
            $configuration->setMiddlewares([new SqlServerMiddleware()]);
        } elseif (($params['driver'] ?? '') === 'oci8') {
            $configuration->setMiddlewares([new OracleMiddleware()]);
        }

        return DriverManager::getConnection($params, $configuration);
    }

    /**
     * A connection that only reads rows, with the driver of Doctrine itself: the one of the platform for SQL Server
     * holds every row of a result in memory. The one for Oracle does not, and knows how dates and long texts are read.
     *
     * @param array<string, mixed> $params
     */
    private function connectReader(
        CopyEngine $engine,
        array $params
    ): Connection {
        $params = $engine->getSourceParams($params);

        return $engine instanceof OracleCopyEngine ? $this->connect($params) : DriverManager::getConnection($params);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function isFileMissing(array $params): bool
    {
        return isset($params['path']) && !file_exists((string)$params['path']);
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $notes
     */
    private function checkTarget(
        array $params,
        CopyOptions $options,
        array &$notes
    ): DatabaseDescription {
        if (isset($params['memory'])) {
            throw new CopyRefusedException('The new database would be in memory, and gone when this command ends.');
        }

        $connection = $this->connect($params);
        $check = new SqlDatabaseCheck(
            $connection,
            new DatabaseContentInspector($connection),
            new SchemaAdopter($connection, $this->schemaBuilder)
        );
        $report = (new DatabaseReadiness([$check]))->check(CheckPurpose::Installation);
        $connection->close();

        $describe = static fn (CheckResult $result): string => trim($result->message . ' ' . $result->remedy);
        // Whether an unfinished copy can go on is decided later
        $errors = array_filter(
            $report->getErrors(),
            static fn (CheckResult $result): bool => $result->name !== SqlDatabaseCheck::UNFINISHED_COPY
        );
        if ($errors !== []) {
            throw new CopyRefusedException(
                'The new database cannot be used: ' . implode(' ', array_map($describe, $errors))
            );
        }
        if ($report->isDatabaseMissing() && !isset($params['path'])) {
            throw new CopyRefusedException(
                'The new database does not exist. Create it first, on MySQL and MariaDB with CHARACTER SET utf8mb4 COLLATE '
                . 'utf8mb4_unicode_520_ci, on PostgreSQL with ENCODING \'UTF8\', on SQL Server with READ_COMMITTED_SNAPSHOT ON.'
            );
        }
        array_push($notes, ...array_map($describe, $report->getWarnings()));

        return $report->database ?? $check->getDatabase();
    }

    private function getEngine(Connection $connection): CopyEngine
    {
        $name = DatabaseCapabilitiesResolver::find($connection->getDatabasePlatform())?->getName();
        $class = ($name === null ? null : self::ENGINES[$name->value] ?? null) ?? throw new CopyRefusedException(
            'This command copies between MySQL, MariaDB, PostgreSQL, SQLite, SQL Server and Oracle. It does not know one of the two databases.'
        );

        return new $class();
    }

    private function getCapabilities(Connection $connection): DatabaseCapabilitiesInterface
    {
        return DatabaseCapabilitiesResolver::resolve($connection->getDatabasePlatform());
    }

    /**
     * Tells one database from another, as a number that does not show the address.
     *
     * @param array<string, mixed> $params
     */
    private function getId(array $params): string
    {
        $names = ['driver', 'host', 'port', 'unix_socket', 'dbname', 'path'];
        if (($params['driver'] ?? '') === 'oci8') {
            // Every user has tables of its own there
            array_push($names, 'servicename', 'sid', 'user');
        }

        return hash('xxh128', implode('|', array_map(
            static fn (string $name): string => (string)($params[$name] ?? ''),
            $names
        )));
    }

    /**
     * @return bool whether an interrupted copy goes on
     */
    private function checkIsUsable(
        Connection $target,
        CopyMarker $marker,
        string $sourceId,
        CopyOptions $options
    ): bool {
        $names = $target->createSchemaManager()->introspectTableNames();
        if ($names === []) {
            return false;
        }
        if (!CopyMarker::isIn($target)) {
            throw new CopyRefusedException(sprintf(
                'The new database is not empty: it has %d tables. Name an empty one; this command never deletes anything there.',
                count($names)
            ));
        }
        if ($marker->getSource() !== $sourceId) {
            throw new CopyRefusedException(
                'The new database holds an unfinished copy of another database. Name an empty one.'
            );
        }
        if (!$options->isResumed) {
            throw new CopyRefusedException(
                'The new database holds an unfinished copy of this site. Go on with --resume, or name an empty database.'
            );
        }

        return true;
    }

    private function createTableFactory(
        Connection $source,
        Connection $target
    ): CopiedTableFactory {
        return new CopiedTableFactory(
            $source->getDatabasePlatform(),
            $target->getDatabasePlatform(),
            $this->schemaBuilder->buildSchema(),
            $this->getCapabilities($source)->isEmptyStringNull(),
            $this->contentInspector->hasExponentialContentTable() ? new ExponentialNames() : null
        );
    }

    /**
     * @param list<string> $notes
     *
     * @return list<CopiedTable>
     */
    private function describeTables(
        Connection $source,
        CopiedTableFactory $factory,
        array &$notes
    ): array {
        try {
            $tables = $source->createSchemaManager()->introspectTables();
        } catch (Exception\DriverException $e) {
            throw $e;
        } catch (Exception $e) {
            // For example a type Doctrine does not know; the message names it, and no content
            throw new CopyRefusedException('The tables cannot be described: ' . $e->getMessage(), 0, $e);
        }

        $copiedTables = [];
        foreach ($tables as $table) {
            if ($table->getObjectName()->getQualifier() !== null) {
                $notes[] = sprintf('The table %s is in another schema, and is not copied.', $table->getObjectName()->toString());

                continue;
            }
            $copiedTables[] = $factory->create($table);
        }
        usort($copiedTables, static fn (CopiedTable $a, CopiedTable $b): int => strcmp($a->name, $b->name));

        return $copiedTables;
    }

    /**
     * @return list<string>
     */
    private function describeUncopied(
        CopyEngine $engine,
        Connection $source
    ): array {
        $notes = array_map(static fn (string $name): string => "Not copied: $name.", $engine->findUncopied($source));
        $limits = $engine->describeSnapshotLimits($source);

        return $limits === null ? $notes : [...$notes, $limits];
    }

    /**
     * @param list<CopiedTable> $tables
     *
     * @throws Exception
     */
    private function createTables(
        Connection $target,
        array $tables,
        bool $isResumed
    ): void {
        $platform = $this->getCreatingPlatform($target);
        $existing = [];
        if ($isResumed) {
            $manager = $target->createSchemaManager();
            foreach ($manager->introspectTables() as $table) {
                $name = $table->getObjectName()->getUnqualifiedName()->getValue();
                $existing[strtolower($name)] = true;
                $this->dropForeignKeys($target, $platform, $table);
            }
        }

        foreach ($tables as $table) {
            if (isset($existing[strtolower($table->name)])) {
                continue;
            }
            foreach ($platform->getCreateTableSQL($table->table) as $statement) {
                $target->executeStatement($statement);
            }
        }
    }

    /**
     * Rows that are copied again could not be deleted otherwise. The keys are added again after the rows.
     *
     * @throws Exception
     */
    private function dropForeignKeys(
        Connection $target,
        AbstractPlatform $platform,
        Table $table
    ): void {
        if ($platform instanceof SQLitePlatform) {
            return;
        }

        foreach ($table->getForeignKeys() as $foreignKey) {
            $name = $foreignKey->getObjectName();
            if ($name !== null) {
                $target->executeStatement(
                    $platform->getDropForeignKeySQL($name->toSQL($platform), $table->getObjectName()->toSQL($platform))
                );
            }
        }
    }

    private function getCreatingPlatform(Connection $connection): AbstractPlatform
    {
        $platform = $connection->getDatabasePlatform();

        // As the installer does: no AUTOINCREMENT on composite keys
        return $platform instanceof SQLitePlatform ? new SqliteDbPlatform() : $platform;
    }

    /**
     * @return non-empty-list<ColumnConverter>
     */
    private function createConverters(
        CopiedTable $table,
        Connection $source,
        Connection $target
    ): array {
        $sourceCapabilities = $this->getCapabilities($source);
        $targetCapabilities = $this->getCapabilities($target);

        $keys = array_map(
            static fn (UnqualifiedName $name): string => $name->getIdentifier()->getValue(),
            $table->table->getPrimaryKeyConstraint()?->getColumnNames() ?? []
        );

        /** @var non-empty-list<ColumnConverter> */
        return array_map(
            static fn (Column $column): ColumnConverter => new ColumnConverter(
                $column,
                $sourceCapabilities,
                $targetCapabilities,
                in_array($column->getObjectName()->getIdentifier()->getValue(), $keys, true)
            ),
            array_values($table->table->getColumns())
        );
    }

    /**
     * Rows are read without the middleware that knows the column names of Exponential on SQL Server.
     */
    private function getSelect(
        Connection $connection,
        CopiedTable $table
    ): string {
        $renamed = $this->getCapabilities($connection)->getExponentialColumnNames()[strtolower($table->name)] ?? [];

        return sprintf(
            'SELECT %s FROM %s',
            implode(', ', array_map(
                static fn (string $name): string => $connection->quoteSingleIdentifier($renamed[strtolower($name)] ?? $name),
                $table->getColumnNames()
            )),
            $connection->quoteSingleIdentifier($table->name)
        );
    }

    /**
     * @param list<CopiedTable> $tables
     *
     * @return array{array<string, int>, list<string>} the number of rows by table, and the values that do not fit
     *
     * @throws Exception
     */
    private function tryTables(
        array $tables,
        Connection $rowSource,
        CopyEngine $engine,
        Connection $source,
        Connection $target,
        CopyProgress $progress
    ): array {
        $rows = [];
        $problems = [];
        foreach ($tables as $table) {
            $converters = $this->createConverters($table, $source, $target);
            $rows[$table->name] = 0;
            $count = 0;
            foreach ($engine->readRows($rowSource, $this->getSelect($rowSource, $table)) as $row) {
                ++$rows[$table->name];
                foreach ($converters as $i => $converter) {
                    try {
                        $converter->toTarget($row[$i]);
                    } catch (UnfitValueException $e) {
                        if (++$count <= self::NAMED_PROBLEMS) {
                            $problems[] = $this->describeValue($table, $i, $row, $e);
                        }
                    }
                }
            }
            if ($count > self::NAMED_PROBLEMS) {
                $problems[] = sprintf('%s: %d more values that do not fit.', $table->name, $count - self::NAMED_PROBLEMS);
            }
            $progress->finishTable($table->name, $rows[$table->name], $count === 0 ? 'fits' : "$count values do not fit");
        }

        return [$rows, $problems];
    }

    /**
     * @throws Exception
     */
    private function copyTable(
        CopiedTable $table,
        Connection $rowSource,
        CopyEngine $sourceEngine,
        Connection $source,
        Connection $target,
        CopyEngine $targetEngine,
        Connection $targetReader,
        CopyMarker $marker,
        bool $isResumed,
        CopyProgress $progress,
        int &$emptyTexts
    ): int {
        $converters = $this->createConverters($table, $source, $target);
        $sourceRows = fn (): iterable => $sourceEngine->readRows($rowSource, $this->getSelect($rowSource, $table));

        if ($isResumed) {
            $finishedChecksum = $marker->getChecksum($table->name);
            if ($finishedChecksum !== null) {
                $checksum = $this->addRows(new TableChecksum(), $sourceRows(), $converters, $table);
                if ((string)$checksum === $finishedChecksum) {
                    $progress->finishTable($table->name, $checksum->getRows(), 'copied before, equal');

                    return $checksum->getRows();
                }
                $marker->restartTable($table->name);
            }
            $target->executeStatement('DELETE FROM ' . $target->quoteSingleIdentifier($table->name));
        }

        $checksum = new TableChecksum();
        $writer = new RowWriter(
            $target,
            $table->name,
            $table->getColumnNames(),
            array_map(static fn (ColumnConverter $converter) => $converter->getParameterType(), $converters),
            $targetEngine->getMaximumParameters()
        );
        $target->beginTransaction();
        try {
            foreach ($sourceRows() as $row) {
                $values = [];
                foreach ($converters as $i => $converter) {
                    try {
                        $values[] = $converter->toTarget($row[$i]);
                    } catch (UnfitValueException $e) {
                        throw new CopyRefusedException($this->describeValue($table, $i, $row, $e) . ' Nothing was changed in the old database.');
                    }
                }
                $checksum->add($this->toComparable($row, $converters, $table));
                $writer->add($values);
                if ($checksum->getRows() % self::COMMITTED_ROWS === 0) {
                    $writer->flush();
                    $target->commit();
                    $target->beginTransaction();
                }
            }
            $writer->flush();
            $target->commit();
        } catch (UniqueConstraintViolationException $e) {
            // The message of the server has the value
            throw new CopyRefusedException(sprintf(
                'The new database takes two rows of the table %s for the same, and one of its unique indexes does not allow '
                . 'that. The rows may differ only in upper and lower case, in accents or in blanks at the end%s.',
                $table->name,
                // It takes ('a', NULL) twice for the same, which others do not
                $targetEngine instanceof OracleCopyEngine ? ', or have no value in one of the columns' : ''
            ), 0, $e);
        } catch (Exception\DriverException $e) {
            throw new CopyRefusedException(sprintf(
                'The table %s could not be copied: error %s of the database. Run the command with -v to see its message.',
                $table->name,
                $e->getSQLState() ?? (string)$e->getCode()
            ), 0, $e);
        }

        $targetEngine->startSnapshot($targetReader);
        $copied = $this->addRows(
            new TableChecksum(),
            $targetEngine->readRows($targetReader, $this->getSelect($targetReader, $table)),
            $converters,
            $table
        );
        $targetEngine->endSnapshot($targetReader);
        if ((string)$copied !== (string)$checksum) {
            throw new CopyRefusedException(sprintf(
                'The table %s is not the same in both databases: %d rows in the old one, %d in the new one, or other values. '
                . 'The new database must not be used.',
                $table->name,
                $checksum->getRows(),
                $copied->getRows()
            ));
        }
        $marker->finishTable($table->name, $checksum);
        foreach ($converters as $converter) {
            $emptyTexts += $converter->getEmptyTexts();
        }
        $progress->finishTable($table->name, $checksum->getRows(), 'copied, equal');

        return $checksum->getRows();
    }

    /**
     * @param iterable<list<mixed>> $rows
     * @param non-empty-list<ColumnConverter> $converters
     */
    private function addRows(
        TableChecksum $checksum,
        iterable $rows,
        array $converters,
        CopiedTable $table
    ): TableChecksum {
        foreach ($rows as $row) {
            $checksum->add($this->toComparable($row, $converters, $table));
        }

        return $checksum;
    }

    /**
     * @param list<mixed> $row
     * @param non-empty-list<ColumnConverter> $converters
     *
     * @return list<string|null>
     */
    private function toComparable(
        array $row,
        array $converters,
        CopiedTable $table
    ): array {
        $values = [];
        foreach ($converters as $i => $converter) {
            try {
                $values[] = $converter->toComparable($row[$i]);
            } catch (UnfitValueException $e) {
                throw new CopyRefusedException($this->describeValue($table, $i, $row, $e));
            }
        }

        return $values;
    }

    /**
     * Names the row by its numbers only: another key can be the name or the address of a person.
     *
     * @param list<mixed> $row
     */
    private function describeValue(
        CopiedTable $table,
        int $position,
        array $row,
        UnfitValueException $e
    ): string {
        $columns = $table->getColumnNames();
        $keys = [];
        foreach ($table->table->getPrimaryKeyConstraint()?->getColumnNames() ?? [] as $name) {
            $name = $name->getIdentifier()->getValue();
            $value = $row[(int)array_search($name, $columns, true)];
            if (is_int($value)) {
                $keys[] = "$name $value";
            }
        }

        return sprintf(
            '%s.%s%s: the value %s.',
            $table->name,
            $columns[$position],
            $keys === [] ? '' : ' (' . implode(', ', $keys) . ')',
            $e->getMessage()
        );
    }

    /**
     * @return list<string>
     */
    private function describeEmptyTexts(
        Connection $source,
        Connection $target,
        int $count
    ): array {
        if ($count === 0) {
            return [];
        }

        return $this->getCapabilities($target)->isEmptyStringNull() && !$this->getCapabilities($source)->isEmptyStringNull()
            ? [sprintf(
                '%d empty texts are NULL in the new database, which does not tell the two apart. The comparison took both '
                . 'for the same. The platform reads them as empty texts where a column always has a value.',
                $count
            )]
            : [sprintf(
                '%d texts were NULL in the old database, which does not tell NULL from an empty text. They are still NULL '
                . 'where the new column allows it, and empty texts where it always needs a value.',
                $count
            )];
    }

    /**
     * @param list<CopiedTable> $tables
     *
     * @return list<string> what could not be added
     *
     * @throws Exception
     */
    private function addIndexesAndKeys(
        Connection $target,
        array $tables
    ): array {
        $platform = $this->getCreatingPlatform($target);
        $manager = $target->createSchemaManager();
        $notes = [];
        if ($platform instanceof SQLitePlatform) {
            foreach ($target->fetchFirstColumn('SELECT DISTINCT "table" FROM pragma_foreign_key_check') as $name) {
                $notes[] = sprintf('The table %s has rows that refer to nothing, as in the old database.', (string)$name);
            }
        }
        foreach ($tables as $table) {
            if ($table->indexes === []) {
                continue;
            }
            $existing = $manager->introspectTableByQuotedName($table->name);
            foreach ($table->indexes as $index) {
                $name = $index->getObjectName()->getIdentifier()->getValue();
                if ($existing->hasIndex($name)) {
                    continue;
                }
                try {
                    $target->executeStatement(
                        $platform->getCreateIndexSQL($index, $table->table->getObjectName()->toSQL($platform))
                    );
                } catch (Exception\DriverException $e) {
                    $notes[] = sprintf(
                        'The index %s of the table %s could not be made (error %s). Pages can be slower without it.',
                        $name,
                        $table->name,
                        $e->getSQLState() ?? (string)$e->getCode()
                    );
                }
            }
        }

        foreach ($tables as $table) {
            foreach ($table->foreignKeys as $foreignKey) {
                try {
                    $target->executeStatement(
                        $platform->getCreateForeignKeySQL($foreignKey, $table->table->getObjectName()->toSQL($platform))
                    );
                } catch (Exception\DriverException $e) {
                    $notes[] = sprintf(
                        'The foreign key from %s to %s could not be made (error %s). The old database may hold rows that '
                        . 'refer to nothing. Delete them there and copy again, or add the key later.',
                        $table->name,
                        $foreignKey->getReferencedTableName()->toString(),
                        $e->getSQLState() ?? (string)$e->getCode()
                    );
                }
            }
        }

        return $notes;
    }

    /**
     * The ids of deleted rows are not given out again: the new counter goes on where the old one stood.
     *
     * @param list<CopiedTable> $tables
     *
     * @throws Exception
     */
    private function copyCounters(
        Connection $source,
        CopyEngine $sourceEngine,
        Connection $target,
        CopyEngine $targetEngine,
        array $tables
    ): void {
        $sourceCounters = array_change_key_case($sourceEngine->readCounters($source));
        $wanted = [];
        foreach ($tables as $table) {
            $column = $table->getNumberedColumn();
            if ($column === null) {
                continue;
            }
            $highestId = (int)$target->fetchOne(sprintf(
                'SELECT MAX(%s) FROM %s',
                $target->quoteSingleIdentifier($column),
                $target->quoteSingleIdentifier($table->name)
            ));
            $next = max($highestId + 1, $sourceCounters[strtolower($table->name)] ?? 1);
            if ($next > 1) {
                $targetEngine->setCounter($target, $table->name, $column, $next);
                $wanted[strtolower($table->name)] = $next;
            }
        }

        $counters = array_change_key_case($targetEngine->readCounters($target));
        foreach ($wanted as $table => $next) {
            $counter = $counters[$table] ?? 0;
            // SQL Server may leave out one id, see SqlServerCopyEngine::setCounter()
            if ($counter !== $next && !($targetEngine instanceof SqlServerCopyEngine && $counter === $next + 1)) {
                throw new CopyRefusedException(sprintf(
                    'The next id of the table %s is %d in the new database, and has to be %d. The new database must not be used.',
                    $table,
                    $counter,
                    $next
                ));
            }
        }
    }

    /**
     * @param array<string, int> $rows
     *
     * @return list<string>
     *
     * @throws Exception
     */
    private function findChangedTables(
        Connection $source,
        array $rows
    ): array {
        $changed = [];
        foreach ($rows as $table => $count) {
            if ((int)$source->fetchOne('SELECT COUNT(*) FROM ' . $source->quoteSingleIdentifier($table)) !== $count) {
                $changed[] = $table;
            }
        }

        return $changed;
    }

    private function describeSource(): string
    {
        return $this->describe((new SqlDatabaseCheck(
            $this->connection,
            $this->contentInspector,
            new SchemaAdopter($this->connection, $this->schemaBuilder)
        ))->getDatabase());
    }

    private function describe(DatabaseDescription $database): string
    {
        return trim($database->product . ' ' . $database->version);
    }
}
