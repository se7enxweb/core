<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Bundle\RepositoryInstaller\Installer\MongoDbInstaller;
use Ibexa\Core\Persistence\Legacy\Content\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\DoctrineSchema\MongoDb\StructureVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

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
