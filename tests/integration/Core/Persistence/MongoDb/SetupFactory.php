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
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\Tests\Core\Repository\MongoDbImporter;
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

        $this->getService(Connection::class)->runOutsideTransaction(['dropDatabase' => 1]);
        $this->createImporter()->importSchema();
        self::$schemaInitialized = true;
    }

    public function insertData(): void
    {
        $this->cleanupVarDir($this->getInitialVarDir());

        $importer = $this->createImporter();
        // Every table is emptied, also those the test data does not name
        $importer->clear();
        $importer->import($this->getInitialDataFixture());
    }

    public function createImporter(): MongoDbImporter
    {
        return new MongoDbImporter(
            $this->getService(Connection::class),
            $this->getService(CollectionDefinitions::class),
            $this->getService(Storage::class),
            $this->getService(IdGenerator::class),
            $this->getService(ExponentialNames::class, 'ibexa.mongodb.names')
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     * @param string|null $id the class when not given
     *
     * @return T
     */
    private function getService(
        string $class,
        ?string $id = null
    ): object {
        $id ??= $class;
        $service = $this->getServiceContainer()->get($id);
        if (!$service instanceof $class) {
            throw new RuntimeException(sprintf('The service "%s" is no %s', $id, $class));
        }

        return $service;
    }
}
