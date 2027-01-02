<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\MongoDb;

use Doctrine\DBAL\Connection;
use Ibexa\Contracts\Core\Test\Persistence\Fixture\YamlFixture;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Ibexa\Tests\Core\Repository\MongoDbImporter;
use LogicException;

/**
 * Gives the kernel of every test the data anew when it stores in MongoDB.
 *
 * In SQL a transaction around each test takes its changes back. MongoDB has no transactions within transactions, so a
 * test could not use its own.
 */
trait TestDataTrait
{
    private static bool $isSchemaImported = false;

    private static bool $isDataKept = false;

    private bool $isDataImported = false;

    /**
     * For a test that goes on with a new kernel, as the next process does: its data stays.
     */
    public static function keepDataOnce(): void
    {
        self::$isDataKept = true;
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->isDataImported) {
            return;
        }
        $this->isDataImported = true;
        if (self::$isDataKept) {
            self::$isDataKept = false;

            return;
        }

        $container = $this->getContainer();
        $connection = $container->get('doctrine.dbal.default_connection');
        if (!$connection instanceof Connection || !ConnectionProvider::isMongoDb($connection)) {
            return;
        }
        $importer = $container->get('test.ibexa.mongodb_importer');
        if (!$importer instanceof MongoDbImporter) {
            throw new LogicException('The service "test.ibexa.mongodb_importer" is missing');
        }
        if (self::$isSchemaImported) {
            $importer->clear();
        } else {
            $importer->importSchema();
            self::$isSchemaImported = true;
        }
        $importer->import(new YamlFixture(dirname(__DIR__, 2) . '/Repository/_fixtures/Legacy/data/test_data.yaml'));
    }
}
