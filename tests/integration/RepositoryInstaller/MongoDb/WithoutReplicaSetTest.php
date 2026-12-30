<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\MongoDb;

use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckPurpose;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckStatus;
use Ibexa\Bundle\RepositoryInstaller\Database\MongoDbCheck;
use Ibexa\Bundle\RepositoryInstaller\Installer\MongoDbInstaller;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbConnectionFactory;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Needs a second server, one that is not part of a replica set.
 */
#[CoversClass(MongoDbInstaller::class)]
#[CoversClass(MongoDbCheck::class)]
final class WithoutReplicaSetTest extends TestCase
{
    public function testNothingIsWritten(): void
    {
        $connection = new Connection(ConnectionSettings::fromUrl($this->getUrl()));
        $connection->runOutsideTransaction(['dropDatabase' => 1]);
        $definitions = new CollectionDefinitions();
        $idGenerator = new IdGenerator($connection);
        $installer = new MongoDbInstaller(
            new Storage($connection, $definitions, $idGenerator, new ExponentialNames()),
            $definitions,
            $idGenerator
        );

        try {
            $installer->importSchema();
            self::fail('A server without transactions was accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('not part of a replica set', $e->getMessage());
        }

        self::assertSame([], $connection->listCollections());
    }

    public function testTheCheckNamesTheMissingReplicaSet(): void
    {
        $check = new MongoDbCheck(
            (new MongoDbConnectionFactory(new ConnectionFactory()))->createConnection(['url' => $this->getUrl()]),
            new ConnectionProvider(),
            new CollectionDefinitions()
        );
        $errors = [];
        foreach ($check->check(CheckPurpose::Installation) as $result) {
            if ($result->status === CheckStatus::Error) {
                $errors[] = $result->name;
            }
        }

        self::assertSame(['transactions'], $errors);
    }

    private function getUrl(): string
    {
        $url = getenv('MONGODB_STANDALONE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('The environment variable MONGODB_STANDALONE_URL names no server');
        }

        return $url;
    }
}
