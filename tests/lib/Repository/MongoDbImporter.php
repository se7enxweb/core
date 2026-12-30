<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Repository;

use Ibexa\Contracts\Core\Test\Persistence\AppendOnlyFixture;
use Ibexa\Contracts\Core\Test\Persistence\Fixture;
use Ibexa\Contracts\Core\Test\Persistence\Fixture\FixtureImporterInterface;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use RuntimeException;

/**
 * Gives a MongoDB database the collections and the data that the tests expect in SQL.
 *
 * @internal
 */
final class MongoDbImporter implements FixtureImporterInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly CollectionDefinitions $definitions,
        private readonly Storage $storage,
        private readonly IdGenerator $idGenerator,
        private readonly ExponentialNames $names
    ) {}

    /**
     * Creates what is missing and empties everything, as creating the tables again does in SQL.
     */
    public function importSchema(): void
    {
        $this->endTransaction();
        $messages = (new SchemaInstaller($this->connection, $this->definitions))->install();
        if ($messages !== []) {
            throw new RuntimeException(implode("\n", $messages));
        }
        $this->clear();
    }

    public function clear(): void
    {
        $this->endTransaction();
        // The counters start again from the highest id, as the sequences of SQL do
        foreach ([...$this->definitions->getNames(), 'ezsequence'] as $collection) {
            $this->connection->delete($collection, []);
        }
    }

    public function import(Fixture $fixture): void
    {
        $this->endTransaction();
        $data = $fixture->load();
        // SQL counts the addresses in a table of their own, MongoDB with a counter
        $addressIds = array_column($data[UrlAliasGateway::INCR_TABLE] ?? [], 'id');
        unset($data[UrlAliasGateway::INCR_TABLE]);

        foreach ($data as $table => $rows) {
            $collection = $this->names->getStoredTable($table);
            if (!$this->definitions->has($collection)) {
                if ($rows === []) {
                    continue;
                }

                throw new RuntimeException(sprintf('MongoDB has no collection for the table "%s"', $table));
            }
            if (!$fixture instanceof AppendOnlyFixture) {
                $this->connection->delete($collection, []);
                $this->connection->delete('ezsequence', ['_id' => ['$regex' => '^' . $collection . '(\\.|$)']]);
            }
            $this->connection->insertMany($collection, array_map(
                fn (array $row): array => $this->storage->toDocument($table, $row),
                array_values($rows)
            ));
        }
        if ($addressIds !== []) {
            $this->idGenerator->notice(
                $this->names->getStoredTable(UrlAliasGateway::TABLE),
                'id',
                (int)max($addressIds)
            );
        }
    }

    /**
     * A test that failed can leave its transaction open.
     */
    private function endTransaction(): void
    {
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
    }
}
