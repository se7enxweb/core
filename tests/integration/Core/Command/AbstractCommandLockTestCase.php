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
use PDO;

/**
 * For commands that must not keep others from saving. The test kernel is one without a transaction around each test,
 * so the schema and the fixtures are imported before each test, and what a test has changed is replaced after the last.
 */
abstract class AbstractCommandLockTestCase extends IbexaKernelTestCase
{
    /** Somebody else, who has a connection of their own and does not wait for a lock. */
    private Connection $other;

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
        $params = $connection->getParams();
        if (($params['driver'] ?? null) === 'pdo_sqlite') {
            $params['driverOptions'] = [PDO::ATTR_TIMEOUT => 0];
        }
        // with the same driver and the same names of the tables
        $this->other = DriverManager::getConnection($params, $connection->getConfiguration());
    }

    protected function tearDown(): void
    {
        $this->other->close();
        self::loadSchema();
        self::loadFixtures();

        parent::tearDown();
    }

    protected static function getRepository(): Repository
    {
        return self::getServiceByClassName(Repository::class);
    }

    /**
     * Fails with "database is locked" on SQLite when the command holds the write lock.
     */
    protected function saveBesideTheCommand(): void
    {
        self::assertFalse(
            self::getDoctrineConnection()->isTransactionActive(),
            'The command has a transaction open.'
        );
        $this->other->executeStatement("UPDATE ibexa_section SET name = 'Saved' WHERE id = 1");
    }

    /**
     * @param string[] $queries
     *
     * @return array<string, list<array<string, mixed>>>
     */
    protected function fetchRows(array $queries): array
    {
        $rows = [];
        foreach ($queries as $query) {
            $rows[$query] = array_values($this->other->fetchAllAssociative($query));
        }

        return $rows;
    }
}
