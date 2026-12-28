<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\MongoDb;

use Ibexa\Contracts\Core\Test\Repository\SetupFactory\Legacy;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use RuntimeException;

/**
 * Runs the integration tests of the repository on MongoDB. DATABASE_URL has to be a mongodb:// address.
 */
final class SetupFactory extends Legacy
{
    protected function initializeSchema(): void
    {
        if (self::$schemaInitialized) {
            return;
        }

        $connection = $this->getService(Connection::class);
        $connection->runOutsideTransaction(['dropDatabase' => 1]);
        $messages = (new SchemaInstaller($connection, $this->getService(CollectionDefinitions::class)))->install();
        if ($messages !== []) {
            throw new RuntimeException(implode("\n", $messages));
        }
        self::$schemaInitialized = true;
    }

    public function insertData(): void
    {
        $this->cleanupVarDir($this->getInitialVarDir());

        $connection = $this->getService(Connection::class);
        // A test that failed can leave its transaction open
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        $storage = $this->getService(Storage::class);
        $definitions = $this->getService(CollectionDefinitions::class);
        $names = $this->getService('ibexa.mongodb.names', ExponentialNames::class);

        // The counters start again from the highest id, as the sequences of SQL do
        foreach ($definitions->getNames() as $collection) {
            $connection->delete($collection, []);
        }
        $connection->delete('ezsequence', []);
        foreach ($this->getInitialDataFixture()->load() as $table => $rows) {
            $collection = $names->getStoredTable($table);
            if ($rows !== [] && $definitions->has($collection)) {
                $connection->insertMany($collection, array_map(
                    static fn (array $row): array => $storage->toDocument($table, $row),
                    array_values($rows)
                ));
            }
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T>|string $id
     * @param class-string<T>|null $class
     *
     * @return T
     */
    private function getService(
        string $id,
        ?string $class = null
    ): object {
        $service = $this->getServiceContainer()->get($id);
        $class ??= $id;
        if (!$service instanceof $class) {
            throw new RuntimeException(sprintf('The service "%s" is no %s', $id, $class));
        }

        return $service;
    }
}
