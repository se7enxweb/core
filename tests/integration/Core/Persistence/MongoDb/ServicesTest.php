<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\MongoDb;

use Ibexa\Contracts\Core\Persistence\Handler;
use Ibexa\Core\Base\Container\Compiler\Storage\Legacy\MongoDbServicesPass;
use Ibexa\Core\Persistence\Legacy\MongoDb\ServiceSwitch;
use Ibexa\Tests\Integration\Core\LegacyTestContainerBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The container is the same for all databases; the address decides which services it gives.
 */
#[CoversClass(MongoDbServicesPass::class)]
#[CoversClass(ServiceSwitch::class)]
final class ServicesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideAddresses(): iterable
    {
        yield 'SQLite' => ['sqlite://:memory:', false];
        yield 'MongoDB' => ['mongodb://127.0.0.1:27017/never_asked', true];
    }

    #[DataProvider('provideAddresses')]
    public function testTheAddressDecides(
        string $address,
        bool $isMongoDb
    ): void {
        $container = $this->createContainer($address);
        $replaced = [];
        foreach ($container->findTaggedServiceIds(MongoDbServicesPass::TAG) as $id => $tags) {
            foreach ($tags as $tag) {
                if ($container->hasDefinition($tag['service'])) {
                    $replaced[$tag['service']] = $id;
                }
            }
        }
        $container->compile();

        self::assertGreaterThan(30, count($replaced));
        foreach ($replaced as $sqlId => $mongoDbId) {
            $expected = $isMongoDb ? $mongoDbId : $sqlId . MongoDbServicesPass::SQL_SUFFIX;
            self::assertSame($container->get($expected), $container->get($sqlId), $sqlId);
        }
    }

    #[DataProvider('provideAddresses')]
    public function testTheStorageEngineCanBeCreated(string $address): void
    {
        $container = $this->createContainer($address);
        $container->setAlias('test.persistence_handler', Handler::class)->setPublic(true);
        $container->compile();

        self::assertInstanceOf(Handler::class, $container->get('test.persistence_handler'));
    }

    private function createContainer(string $address): LegacyTestContainerBuilder
    {
        $container = new LegacyTestContainerBuilder();
        $loader = $container->getCoreLoader();
        $loader->load('search_engines/legacy.yml');
        $loader->load('integration_legacy.yml');
        $loader->load('override.yml');
        $container->setParameter('ibexa.persistence.legacy.dsn', $address);
        $container->setParameter('ibexa.io.dir.root', sys_get_temp_dir());

        return $container;
    }
}
