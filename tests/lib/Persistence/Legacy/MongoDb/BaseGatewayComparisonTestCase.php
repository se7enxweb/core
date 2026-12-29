<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Ibexa\Core\FieldType\FieldTypeAliasRegistry;
use Ibexa\Core\FieldType\FieldTypeAliasResolver;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\Exception\DuplicateKeyException;
use Ibexa\DoctrineSchema\MongoDb\Exception\MissingValueException;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use Ibexa\Tests\Core\Persistence\Legacy\Content\LanguageAwareTestCase;
use Throwable;

/**
 * Asks the SQL gateway and the MongoDB gateway the same on the same data, and compares answers and stored rows.
 *
 * Needs a replica set in the environment variable MONGODB_URL. The database in it is emptied.
 */
abstract class BaseGatewayComparisonTestCase extends LanguageAwareTestCase
{
    /** The same refusal of the database, SQL => MongoDB */
    private const array REFUSALS = [
        NotNullConstraintViolationException::class => MissingValueException::class,
        UniqueConstraintViolationException::class => DuplicateKeyException::class,
    ];

    private static bool $isInstalled = false;

    protected Storage $storage;

    protected function setUp(): void
    {
        $url = getenv('MONGODB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('The environment variable MONGODB_URL names no server');
        }
        parent::setUp();
        $this->insertFixtures();
        $this->useDatabaseOfExponential();

        $connection = new Connection(ConnectionSettings::fromUrl($url));
        $definitions = new CollectionDefinitions();
        if (!self::$isInstalled) {
            $connection->runOutsideTransaction(['dropDatabase' => 1]);
            self::assertSame([], (new SchemaInstaller($connection, $definitions))->install());
            self::$isInstalled = true;
        }
        $this->storage = new Storage($connection, $definitions, new IdGenerator($connection), new ExponentialNames());

        $connection->delete('ezsequence', []);
        foreach ((new ExponentialNames())->getTables() as $table => $collection) {
            if (!$definitions->has($collection)) {
                continue;
            }
            $connection->delete($collection, []);
            $connection->insertMany(
                $collection,
                array_map(fn (array $row): array => $this->storage->toDocument($table, $row), $this->loadSqlRows($table))
            );
        }
    }

    /**
     * Fills the SQL database; MongoDB gets the same rows afterwards.
     */
    protected function insertFixtures(): void
    {
        $this->insertSharedDatabaseFixture();
    }

    /**
     * Gives the SQL database what one of Exponential has and the schema of the Platform has not: the stored names of the
     * field types, and the columns that say who moved something to the trash.
     */
    private function useDatabaseOfExponential(): void
    {
        $connection = $this->getDatabaseConnection();
        foreach ((new ExponentialNames())->getFieldTypes() as $identifier => $storedIdentifier) {
            foreach ([ContentTypeGateway::FIELD_DEFINITION_TABLE, ContentGateway::CONTENT_FIELD_TABLE] as $table) {
                $connection->update(
                    $table,
                    ['data_type_string' => $storedIdentifier],
                    ['data_type_string' => $identifier]
                );
            }
        }
        foreach (['trashed_by INTEGER DEFAULT 0 NOT NULL', "trashed_via VARCHAR(100) DEFAULT '' NOT NULL"] as $column) {
            $connection->executeStatement(sprintf('ALTER TABLE %s ADD %s', LocationGateway::TRASH_TABLE, $column));
        }
    }

    /**
     * Knows the stored names of all field types, as the one of an installation does.
     */
    protected function createFieldTypeAliasResolver(): FieldTypeAliasResolver
    {
        $registry = new FieldTypeAliasRegistry();
        foreach ((new ExponentialNames())->getFieldTypes() as $identifier => $storedIdentifier) {
            $registry->register($storedIdentifier, $identifier);
        }

        return new FieldTypeAliasResolver($registry);
    }

    /**
     * @param callable(): mixed $sql
     * @param callable(): mixed $mongoDb
     * @param string[] $tables tables whose rows have to be the same afterwards
     */
    protected function assertSameBehavior(
        callable $sql,
        callable $mongoDb,
        array $tables = []
    ): void {
        self::assertSame($this->answer($sql), $this->answer($mongoDb), 'The gateways answer differently');

        foreach ($tables as $table) {
            $rows = $this->loadSqlRows($table);
            $columns = $rows === [] ? [] : array_flip(array_keys($rows[0]));
            $stored = array_map(
                static fn (array $row): array => array_intersect_key($row, $columns),
                $this->storage->find($table)
            );
            self::assertSame($this->normalize($rows), $this->normalize($stored), 'Different rows in ' . $table);
        }
    }

    /**
     * @param callable(): mixed $call
     */
    private function answer(callable $call): mixed
    {
        try {
            $result = $call();
        } catch (Throwable $e) {
            return self::REFUSALS[get_class($e)] ?? get_class($e);
        }

        return is_array($result) ? $this->normalize($result) : $result;
    }

    /**
     * Without an ORDER BY, SQL promises no order; tests of sorted lists compare the order themselves.
     *
     * @param array<mixed> $rows
     *
     * @return string[]
     */
    private function normalize(array $rows): array
    {
        $lines = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                // The two gateways are asked one after the other, so the current time can differ by a second
                $row = array_map(
                    static fn (mixed $value): mixed => is_int($value) && abs(time() - $value) < 60 ? 'now' : $value,
                    $row
                );
                array_is_list($row) ? $row = $this->normalize($row) : ksort($row);
            }
            $lines[] = var_export($row, true);
        }
        sort($lines);

        return $lines;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadSqlRows(string $table): array
    {
        return $this->getDatabaseConnection()->fetchAllAssociative('SELECT * FROM ' . $table);
    }
}
