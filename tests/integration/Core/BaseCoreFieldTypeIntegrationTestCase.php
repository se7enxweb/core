<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Integration\Core;

use Doctrine\DBAL\Connection;
use ErrorException;
use Ibexa\Contracts\Core\Test\Persistence\Fixture\FixtureImporter;
use Ibexa\Contracts\Core\Test\Persistence\Fixture\YamlFixture;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase\ExponentialRowConverter;
use Ibexa\Tests\Integration\Core\Persistence\MongoDb\SetupFactory as MongoDbSetupFactory;
use Ibexa\Tests\Integration\Core\Repository\BaseTestCase as APIBaseTest;

/**
 * Base class for non-API Field Type integration tests (like Gateway w/ DBMS integration).
 */
abstract class BaseCoreFieldTypeIntegrationTestCase extends APIBaseTest
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (!isset($_ENV['setupFactory'])) {
            self::markTestSkipped(
                static::class . ' is an integration test and requires setupFactory env setting. '
                . 'Use phpunit-integration-legacy.xml configuration to run it'
            );
        }
    }

    /**
     * Return the database connection from the service container.
     *
     * @return Connection|object
     */
    protected function getDatabaseConnection(): Connection
    {
        try {
            return $this->getSetupFactory()->getServiceContainer()->get(
                'ibexa.persistence.connection'
            );
        } catch (ErrorException $e) {
            self::fail(
                sprintf(
                    '%s: %s in %s:%d',
                    __METHOD__,
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine()
                )
            );
        }
    }

    /**
     * @return Storage|null null when the database is an SQL one
     */
    protected function getMongoDbStorage(): ?Storage
    {
        if (MongoDbDriver::getUrl($this->getDatabaseConnection()) === null) {
            return null;
        }
        $storage = $this->getSetupFactory()->getServiceContainer()->get(Storage::class);
        self::assertInstanceOf(Storage::class, $storage);

        return $storage;
    }

    protected function importFixture(string $filePath): void
    {
        $factory = $this->getSetupFactory();
        $importer = new FixtureImporter(
            $this->getDatabaseConnection(),
            new ExponentialRowConverter($this->getDatabaseConnection()),
            $factory instanceof MongoDbSetupFactory ? $factory->createImporter(...) : null
        );
        $importer->import(new YamlFixture($filePath));
    }
}
