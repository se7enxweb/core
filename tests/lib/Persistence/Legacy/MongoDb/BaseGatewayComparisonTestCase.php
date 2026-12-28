<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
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

        $connection = new Connection(ConnectionSettings::fromUrl($url));
        $definitions = new CollectionDefinitions();
        if (!self::$isInstalled) {
            $connection->runOutsideTransaction(['dropDatabase' => 1]);
            self::assertSame([], (new SchemaInstaller($connection, $definitions))->install());
            self::$isInstalled = true;
        }
        $this->storage = new Storage($connection, $definitions, new IdGenerator($connection), new ExponentialNames());

        $connection->delete('ezsequence', []);
        // Tables that only the Platform has keep their names
        $ownTables = ['ibexa_setting', 'ibexa_token', 'ibexa_token_type'];
        $tables = (new ExponentialNames())->getTables() + array_combine($ownTables, $ownTables);
        foreach ($tables as $table => $collection) {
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
            return get_class($e);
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
