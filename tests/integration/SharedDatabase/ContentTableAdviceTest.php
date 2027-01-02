<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ContentTableAdvice;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The platform is set to use the tables of Exponential, and the content is in its own.
 */
final class ContentTableAdviceTest extends KernelTestCase
{
    private Connection $connection;

    private ExponentialDatabase $database;

    protected function setUp(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('Set EXPONENTIAL_DIR to a checkout of se7enxweb/exponential.');
        }

        self::bootKernel();
        $connection = self::getContainer()->get('ibexa.persistence.connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->database = new ExponentialDatabase($connection, $directory);
        $this->database->drop();
    }

    public function testAdviceLeavesAnOpenTransactionUsable(): void
    {
        if (ConnectionProvider::isMongoDb($this->connection)) {
            self::assertSame([], ContentTableAdvice::get($this->connection));

            return;
        }

        // Without the names of Exponential
        $plain = DriverManager::getConnection($this->connection->getParams());
        $tables = ['ibexa_content'];
        $plain->executeStatement('CREATE TABLE ibexa_content (id INTEGER)');
        try {
            $plain->executeStatement('INSERT INTO ibexa_content VALUES (1)');
            self::assertNotSame([], $this->getAdviceInTransaction());

            $plain->executeStatement('CREATE TABLE ezcontentobject (id INTEGER)');
            $tables[] = 'ezcontentobject';
            self::assertNotSame([], $this->getAdviceInTransaction());

            $plain->executeStatement('INSERT INTO ezcontentobject VALUES (1)');
            self::assertSame([], $this->getAdviceInTransaction());
        } finally {
            foreach ($tables as $table) {
                $plain->executeStatement('DROP TABLE ' . $table);
            }
            $plain->close();
        }
    }

    /**
     * @return string[]
     */
    private function getAdviceInTransaction(): array
    {
        $this->connection->beginTransaction();
        try {
            $advice = ContentTableAdvice::get($this->connection);
            // PostgreSQL refuses every statement after one that failed
            self::assertSame(1, (int)$this->connection->fetchOne($this->connection->getDatabasePlatform()->getDummySelectSQL()));
        } finally {
            $this->connection->rollBack();
        }

        return $advice;
    }
}
