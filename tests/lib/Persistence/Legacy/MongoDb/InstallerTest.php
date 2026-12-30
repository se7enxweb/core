<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Bundle\RepositoryInstaller\Installer\MongoDbInstaller;
use Ibexa\Core\Persistence\Legacy\Content\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway as ExtraLanguageGateway;
use Ibexa\Core\Persistence\Legacy\Content\Section\Gateway as SectionGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\Exception\DuplicateKeyException;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\DoctrineSchema\MongoDb\StructureVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Yaml\Yaml;

#[CoversClass(MongoDbInstaller::class)]
final class InstallerTest extends TestCase
{
    private Storage $storage;

    private CollectionDefinitions $definitions;

    private IdGenerator $idGenerator;

    protected function setUp(): void
    {
        $url = MongoDbDatabase::getUrl();
        if ($url === null) {
            self::markTestSkipped('The environment variable MONGODB_URL names no server');
        }
        // A database of its own, as the other tests keep theirs
        $connection = new Connection(ConnectionSettings::fromUrl($url . '_install'));
        $connection->runOutsideTransaction(['dropDatabase' => 1]);
        $this->definitions = new CollectionDefinitions();
        $this->idGenerator = new IdGenerator($connection);
        $this->storage = new Storage($connection, $this->definitions, $this->idGenerator, new ExponentialNames());
    }

    public function testANewSiteGetsCollectionsAndStartData(): void
    {
        $output = $this->install();

        self::assertStringContainsString(
            'up to about 50,000 content items',
            (string)preg_replace('/\s+/', ' ', $output)
        );
        $connection = $this->storage->getConnection();
        self::assertSame([], array_diff($this->definitions->getNames(), $connection->listCollections()));
        self::assertSame(StructureVersion::CURRENT, (new StructureVersion($connection))->get());
        self::assertNotNull($this->storage->findOne(Gateway::CONTENT_ITEM_TABLE, ['id' => 14]));
        // Exponential looks for its own names
        self::assertNotNull($connection->findOne('ezcontentobject', ['id' => 14]));

        $ids = $this->storage->findColumn(Gateway::CONTENT_ITEM_TABLE, 'id');
        self::assertNotEmpty($ids);
        $highest = max($ids);
        self::assertSame($highest + 1, $this->storage->getNextId(Gateway::CONTENT_ITEM_TABLE));
    }

    public function testEveryRowOfTheStartDataIsStored(): void
    {
        $output = $this->install();
        self::assertStringNotContainsString('Warning', $output);

        $data = Yaml::parseFile(
            dirname(__DIR__, 5) . '/src/bundle/RepositoryInstaller/Migration/sql/import-data.yaml'
        );
        // SQL counts the ids of the addresses in this table, MongoDB has a counter
        $highestAddress = max(array_column($data[UrlAliasGateway::INCR_TABLE], 'id'));
        unset($data[UrlAliasGateway::INCR_TABLE]);
        self::assertGreaterThan($highestAddress, $this->storage->getNextId(UrlAliasGateway::TABLE));
        foreach ($data as $table => $rows) {
            self::assertSame(count($rows), $this->storage->count($table), $table);
        }
        // The collections of the languages beyond the 62nd are there, and empty
        foreach (ExtraLanguageGateway::TABLES as $table) {
            self::assertContains($table, $this->storage->getConnection()->listCollections());
            self::assertSame(0, $this->storage->count($table), $table);
        }
    }

    public function testAFailedAttemptLeavesNoContent(): void
    {
        // The start data has a section with this id, too
        $this->storage->insert(SectionGateway::CONTENT_SECTION_TABLE, ['id' => 1, 'name' => 'In the way']);

        try {
            $this->install();
            self::fail('The second section with this id was accepted');
        } catch (DuplicateKeyException) {
        }

        self::assertSame(0, $this->storage->count(Gateway::CONTENT_ITEM_TABLE));
        self::assertSame(1, $this->storage->count(SectionGateway::CONTENT_SECTION_TABLE));
    }

    public function testStricterIndexesAreShown(): void
    {
        $this->storage->getConnection()->createIndexes('ezcontentobject', [
            ['key' => ['remote_id' => 1], 'name' => 'ezcontentobject_remote_id', 'unique' => true],
        ]);

        $output = $this->install();

        self::assertStringContainsString(
            'The index "ezcontentobject_remote_id" of the collection "ezcontentobject" accepts only one document',
            $output
        );
        // Both ways out
        self::assertStringContainsString('6.0.15-mongodb-corrections', $output);
        self::assertStringContainsString('bin/mongodb/create_indexes.js', $output);
    }

    public function testAServerWithoutReplicaSetIsRefused(): void
    {
        $url = getenv('MONGODB_STANDALONE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('The environment variable MONGODB_STANDALONE_URL names no server');
        }
        $connection = new Connection(ConnectionSettings::fromUrl($url));
        $connection->runOutsideTransaction(['dropDatabase' => 1]);
        $this->idGenerator = new IdGenerator($connection);
        $this->storage = new Storage($connection, $this->definitions, $this->idGenerator, new ExponentialNames());

        try {
            $this->install();
            self::fail('A server without transactions was accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('not part of a replica set', $e->getMessage());
        }

        self::assertSame([], $connection->listCollections());
    }

    public function testExistingContentStaysAsItIs(): void
    {
        $this->storage->insert(Gateway::CONTENT_ITEM_TABLE, ['id' => 5000, 'name' => 'Kept']);
        $output = $this->install();

        self::assertStringContainsString('has content already', $output);
        self::assertSame([5000], $this->storage->findColumn(Gateway::CONTENT_ITEM_TABLE, 'id'));
        self::assertSame('Kept', $this->storage->findOne(Gateway::CONTENT_ITEM_TABLE, ['id' => 5000])['name'] ?? null);
    }

    private function install(): string
    {
        $output = new BufferedOutput();
        $installer = new MongoDbInstaller($this->storage, $this->definitions, $this->idGenerator);
        $installer->setOutput($output);
        $installer->importSchema();
        $installer->importData();
        $installer->importBinaries();

        return $output->fetch();
    }
}
