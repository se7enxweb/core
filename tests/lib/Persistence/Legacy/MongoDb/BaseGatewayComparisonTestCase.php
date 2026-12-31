<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Ibexa\Core\FieldType\FieldTypeAliasResolver;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\DoctrineSchema\MongoDb\Exception\DuplicateKeyException;
use Ibexa\DoctrineSchema\MongoDb\Exception\MissingValueException;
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

    protected Storage $storage;

    protected function setUp(): void
    {
        if (MongoDbDatabase::getUrl() === null) {
            self::markTestSkipped('The environment variable MONGODB_URL names no server');
        }
        parent::setUp();
        $this->insertFixtures();
        MongoDbDatabase::useSchemaOfExponential($this->getDatabaseConnection());
        $this->storage = MongoDbDatabase::fill($this->getDatabaseConnection());
    }

    /**
     * Fills the SQL database; MongoDB gets the same rows afterwards.
     */
    protected function insertFixtures(): void
    {
        $this->insertSharedDatabaseFixture();
    }

    /**
     * Knows the stored names of all field types, as the one of an installation does.
     */
    protected function createFieldTypeAliasResolver(): FieldTypeAliasResolver
    {
        return MongoDbDatabase::createFieldTypeAliasResolver();
    }

    /**
     * @param callable(): mixed $sql
     * @param callable(): mixed $mongoDb
     * @param string[] $tables tables whose rows have to be the same afterwards
     * @param array<string, string[]> $ignoredColumns columns of a table that may differ
     */
    protected function assertSameBehavior(
        callable $sql,
        callable $mongoDb,
        array $tables = [],
        array $ignoredColumns = []
    ): void {
        self::assertSame($this->answer($sql), $this->answer($mongoDb), 'The gateways answer differently');

        foreach ($tables as $table) {
            $ignored = array_flip($ignoredColumns[$table] ?? []);
            $rows = array_map(
                static fn (array $row): array => array_diff_key($row, $ignored),
                $this->loadSqlRows($table)
            );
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
                // An expiry is set from the current time. How long something is valid does not depend on the clock
                if (is_int($row['created'] ?? null) && is_int($row['expires'] ?? null)) {
                    $row['expires'] -= $row['created'];
                }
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
