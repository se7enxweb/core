<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckPurpose;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckResult;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseReadiness;
use Ibexa\Bundle\RepositoryInstaller\Database\MongoDbCheck;
use Ibexa\Bundle\RepositoryInstaller\Database\ReadinessReport;
use Ibexa\Bundle\RepositoryInstaller\Database\SupportLevel;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbConnectionFactory;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use Ibexa\DoctrineSchema\MongoDb\StructureVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MongoDbCheck::class)]
final class DatabaseCheckTest extends TestCase
{
    public function testAnEmptyDatabaseIsReadyForAnInstallationOnly(): void
    {
        $url = $this->getUrl();
        $connection = $this->emptyDatabase($url);

        $report = $this->check($url, CheckPurpose::Installation);
        self::assertTrue($report->isReady(), json_encode($report->toArray(), JSON_THROW_ON_ERROR));
        self::assertSame('MongoDB', $report->database?->product);
        self::assertSame(SupportLevel::TestVersion, $report->database->level);
        self::assertSame(['level'], $this->getNames($report->getWarnings()));

        self::assertSame(['schema'], $this->getNames($this->check($url, CheckPurpose::Use)->getErrors()));
        self::assertSame([], $connection->listCollections(), 'A check only reads');
    }

    public function testMissingCollectionsAndStricterIndexesAreNamed(): void
    {
        $url = $this->getUrl();
        $connection = $this->emptyDatabase($url);
        $connection->createIndexes('ezcontentobject', [
            ['key' => ['remote_id' => 1], 'name' => 'ezcontentobject_remote_id', 'unique' => true],
        ]);
        self::assertSame([], (new SchemaInstaller($connection, new CollectionDefinitions()))->install());

        $report = $this->check($url, CheckPurpose::Use);
        self::assertTrue($report->isReady(), json_encode($report->toArray(), JSON_THROW_ON_ERROR));
        $warning = $report->getWarnings()[1];
        self::assertSame('indexes', $warning->name);
        self::assertStringContainsString('ezcontentobject_remote_id', implode(' ', $warning->details));
        self::assertStringContainsString('6.0.15-mongodb-corrections', (string)$warning->remedy);
        self::assertStringContainsString('bin/mongodb/create_indexes.js', (string)$warning->remedy);

        $connection->runOutsideTransaction(['drop' => 'exp_language']);
        self::assertSame(['exp_language'], $this->check($url, CheckPurpose::Use)->getErrors()[0]->details);
    }

    public function testADatabaseOfANewerReleaseIsRefused(): void
    {
        $url = $this->getUrl();
        $this->emptyDatabase($url)->runOutsideTransaction([
            'insert' => StructureVersion::COLLECTION,
            'documents' => [['_id' => 'platform', 'version' => StructureVersion::CURRENT + 1]],
        ]);

        self::assertSame(['schema'], $this->getNames($this->check($url, CheckPurpose::Installation)->getErrors()));
    }

    public function testAPasswordIsNeverShown(): void
    {
        if (!extension_loaded('mongodb')) {
            self::markTestSkipped('PHP does not have the extension mongodb');
        }

        $report = $this->check(
            'mongodb://editor:secret-word@127.0.0.1:1/site?serverSelectionTimeoutMS=100',
            CheckPurpose::Installation
        );

        self::assertSame(['connection'], $this->getNames($report->getErrors()));
        self::assertStringNotContainsString('secret-word', json_encode($report->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testTheMissingLibraryOfExponentialIsNamed(): void
    {
        if (!extension_loaded('mongodb')) {
            self::markTestSkipped('PHP does not have the extension mongodb');
        }
        $url = 'mongodb://127.0.0.1:1/site?serverSelectionTimeoutMS=100';

        $warnings = $this->check($url, CheckPurpose::Use, true)->getWarnings();
        self::assertSame(['exponential library'], $this->getNames($warnings));
        self::assertStringContainsString('composer require mongodb/mongodb', (string)$warnings[0]->remedy);

        self::assertSame([], $this->check($url, CheckPurpose::Use, false)->getWarnings());
    }

    public function testAnSqlDatabaseIsLeftToAnotherCheck(): void
    {
        $check = new MongoDbCheck(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            new ConnectionProvider(),
            new CollectionDefinitions()
        );

        self::assertFalse($check->supports());
    }

    private function getUrl(): string
    {
        $url = MongoDbDatabase::getUrl();
        if ($url === null) {
            self::markTestSkipped('The environment variable MONGODB_URL names no server');
        }

        // A database of its own, as the other tests keep theirs
        return $url . '_check';
    }

    private function emptyDatabase(string $url): Connection
    {
        $connection = new Connection(ConnectionSettings::fromUrl($url));
        $connection->runOutsideTransaction(['dropDatabase' => 1]);

        return $connection;
    }

    private function check(
        string $url,
        CheckPurpose $purpose,
        ?bool $lacksLibraryOfExponential = null
    ): ReadinessReport {
        return (new DatabaseReadiness([new MongoDbCheck(
            (new MongoDbConnectionFactory(new ConnectionFactory()))->createConnection(['url' => $url]),
            new ConnectionProvider(),
            new CollectionDefinitions(),
            $lacksLibraryOfExponential
        )]))->check($purpose);
    }

    /**
     * @param list<CheckResult> $results
     *
     * @return list<string>
     */
    private function getNames(array $results): array
    {
        return array_map(static fn (CheckResult $result): string => $result->name, $results);
    }
}
