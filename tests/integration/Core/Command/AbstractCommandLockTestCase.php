<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection as MongoDbConnection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\Tests\Integration\Core\StoredRows;
use PDO;

/**
 * For commands that must not keep others from saving. The test kernel is one without a transaction around each test,
 * so the schema and the fixtures are imported before each test, and what a test has changed is replaced after the last.
 */
abstract class AbstractCommandLockTestCase extends IbexaKernelTestCase
{
    /** Somebody else, who has a connection of their own and does not wait for a lock. */
    private Connection $other;

    private StoredRows $otherRows;

    /** Null when the database is an SQL one. */
    private ?Storage $storage = null;

    protected static function getKernelClass(): string
    {
        return IbexaTestKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();

        self::loadSchema();
        self::loadFixtures();
        self::setAdministratorUser();

        $connection = self::getDoctrineConnection();
        $url = MongoDbDriver::getUrl($connection);
        if ($url !== null) {
            $storage = self::getContainer()->get(Storage::class);
            self::assertInstanceOf(Storage::class, $storage);
            $this->storage = $storage;
            $other = new MongoDbConnection(ConnectionSettings::fromUrl($url));
            $this->otherRows = new StoredRows(
                $connection,
                new Storage($other, new CollectionDefinitions(), new IdGenerator($other), new ExponentialNames())
            );

            return;
        }

        $params = $connection->getParams();
        if (($params['driver'] ?? null) === 'pdo_sqlite') {
            $params['driverOptions'] = [PDO::ATTR_TIMEOUT => 0];
        }
        $this->other = DriverManager::getConnection($params, $connection->getConfiguration());
        $this->otherRows = new StoredRows($this->other, null);
    }

    protected function tearDown(): void
    {
        if ($this->storage === null) {
            $this->other->close();
        }
        self::loadSchema();
        self::loadFixtures();

        parent::tearDown();
    }

    protected static function getRepository(): Repository
    {
        return self::getServiceByClassName(Repository::class);
    }

    protected function getRows(): StoredRows
    {
        return new StoredRows(self::getDoctrineConnection(), $this->storage);
    }

    /**
     * Fails with "database is locked" on SQLite when the command holds the write lock.
     */
    protected function saveBesideTheCommand(): void
    {
        self::assertFalse($this->isTransactionActive(), 'The command has a transaction open.');
        $this->otherRows->update('ibexa_section', ['id' => 1], ['name' => 'Saved']);
        self::assertSame('Saved', $this->otherRows->find('ibexa_section', ['id' => 1])[0]['name']);
    }

    protected function isTransactionActive(): bool
    {
        return $this->storage !== null
            ? $this->storage->getConnection()->isTransactionActive()
            : self::getDoctrineConnection()->isTransactionActive();
    }

    /**
     * @param array<string, array<string, int|string>> $criteria table => column => value
     *
     * @return array<string, list<array<string, mixed>>> in the same order every time
     */
    protected function fetchRows(array $criteria): array
    {
        $rows = [];
        foreach ($criteria as $table => $values) {
            $rows[$table] = $this->otherRows->find($table, $values);
            sort($rows[$table]);
        }

        return $rows;
    }
}
