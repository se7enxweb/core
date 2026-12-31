<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Bundle\RepositoryInstaller\Installer\LayoutsLocationSettings;
use Ibexa\Bundle\RepositoryInstaller\Installer\MediaSiteData;
use Ibexa\Bundle\RepositoryInstaller\Installer\MongoDbInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\MongoDbMediaInstaller;
use Ibexa\Core\Persistence\Legacy\Content\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(MongoDbMediaInstaller::class)]
final class MediaInstallerTest extends TestCase
{
    private Connection $connection;

    private string $projectDir;

    protected function setUp(): void
    {
        $url = MongoDbDatabase::getUrl();
        if ($url === null) {
            self::markTestSkipped('The environment variable MONGODB_URL names no server');
        }
        // A database of its own, as the other tests keep theirs
        $this->connection = new Connection(ConnectionSettings::fromUrl($url . '_media'));
        $this->connection->runOutsideTransaction(['dropDatabase' => 1]);
        $this->projectDir = sys_get_temp_dir() . '/media-on-mongodb-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir([$this->projectDir . '/config', $this->projectDir . '/ezpublish_legacy/settings/override']);
    }

    protected function tearDown(): void
    {
        if (isset($this->projectDir)) {
            (new Filesystem())->remove($this->projectDir);
        }
    }

    public function testAnEmptyDatabaseGetsTheDemo(): void
    {
        $definitions = $this->getDefinitionsOfProject();
        $storage = $this->createStorage($definitions);
        $installer = $this->createInstaller($storage, $definitions);

        $installer->importSchema();
        $installer->importData();

        $data = MediaSiteData::read();
        self::assertCount(290, $data[Gateway::CONTENT_ITEM_TABLE]);
        foreach ($data as $table => $rows) {
            if ($table === UrlAliasGateway::INCR_TABLE || preg_match('/^(nglayouts_|novaseo_)/', $table) === 1) {
                continue;
            }
            self::assertSame(count($rows), $storage->count($table), $table);
        }
        $ids = array_map('intval', array_column($data[Gateway::CONTENT_ITEM_TABLE], 'id'));
        self::assertNotEmpty($ids);
        self::assertSame(max($ids) + 1, $storage->getNextId(Gateway::CONTENT_ITEM_TABLE));

        self::assertStringContainsString('190: 190', $this->read(LayoutsLocationSettings::CONFIG_FILE));
        self::assertStringContainsString('190=190', $this->read(LayoutsLocationSettings::INI_FILE));
        $commands = $installer->getFollowUpCommands();
        self::assertCount(2, $commands);
        self::assertStringContainsString('media_layouts.json', $commands[0]);
        self::assertStringContainsString('media_rules.json', $commands[1]);
    }

    /**
     * There the ids have the meaning which the settings of Exponential Layouts give them.
     */
    public function testASiteWithContentOfExponentialKeepsItsSettingsAndItsContent(): void
    {
        $definitions = $this->getDefinitionsOfProject();
        $storage = $this->createStorage($definitions);
        $storage->insert(Gateway::CONTENT_ITEM_TABLE, ['id' => 744, 'remote_id' => 'media-n-744', 'name' => 'Of Exponential']);
        $collections = $this->connection->listCollections();
        $installer = $this->createInstaller($storage, $definitions);

        foreach ([$installer->importSchema(...), $installer->importData(...)] as $step) {
            try {
                $step();
                self::fail('A database with content was accepted');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('needs an empty MongoDB database', $e->getMessage());
            }
        }

        self::assertSame($collections, $this->connection->listCollections());
        self::assertSame([744], $storage->findColumn(Gateway::CONTENT_ITEM_TABLE, 'id'));
        self::assertSame([], $installer->getFollowUpCommands());
        self::assertFileDoesNotExist($this->projectDir . '/' . LayoutsLocationSettings::CONFIG_FILE);
        self::assertFileDoesNotExist($this->projectDir . '/' . LayoutsLocationSettings::INI_FILE);
    }

    public function testMissingPackagesAreNoticedBeforeAnythingIsWritten(): void
    {
        $definitions = new CollectionDefinitions();
        $installer = $this->createInstaller($this->createStorage($definitions), $definitions);

        try {
            $installer->importSchema();
            self::fail('The demo was accepted without its packages');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('explayouts_layout', $e->getMessage());
            self::assertStringContainsString('eztags_keyword', $e->getMessage());
        }

        self::assertSame([], $this->connection->listCollections());
    }

    /**
     * The collections of the packages for layouts, tags and field types, with the fields the demo has.
     */
    private function getDefinitionsOfProject(): CollectionDefinitions
    {
        $core = new CollectionDefinitions();
        $names = new ExponentialNames();
        $collections = ['explayouts_layout' => [
            'counter' => 'id',
            'fields' => ['id' => [CollectionDefinitions::TYPE_INTEGER, null]],
            'indexes' => [],
        ]];
        foreach (MediaSiteData::read() as $table => $rows) {
            if (preg_match('/^(nglayouts_|novaseo_)/', $table) === 1 || $core->has($names->getStoredTable($table))) {
                continue;
            }
            $collections[$table] = [
                'counter' => null,
                'fields' => array_map(
                    static fn (): array => [CollectionDefinitions::TYPE_TEXT, null],
                    $rows[0] ?? []
                ),
                'indexes' => [],
            ];
        }

        return new CollectionDefinitions($collections);
    }

    private function createStorage(CollectionDefinitions $definitions): Storage
    {
        return new Storage($this->connection, $definitions, new IdGenerator($this->connection), new ExponentialNames());
    }

    private function createInstaller(
        Storage $storage,
        CollectionDefinitions $definitions
    ): MongoDbMediaInstaller {
        $container = new ContainerBuilder(new ParameterBag([LayoutsLocationSettings::PARAMETER => [190 => 'media-n-744']]));
        $installer = new MongoDbMediaInstaller(
            new MongoDbInstaller($storage, $definitions, new IdGenerator($this->connection)),
            $storage,
            $definitions,
            new ContainerBag($container)
        );
        $installer->setProjectDir($this->projectDir);

        return $installer;
    }

    private function read(string $file): string
    {
        return (string)file_get_contents($this->projectDir . '/' . $file);
    }
}
