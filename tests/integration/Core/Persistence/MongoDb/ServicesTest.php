<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\MongoDb;

use Ibexa\Contracts\Core\Persistence\Handler;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Core\Base\Container\Compiler\Storage\Legacy\MongoDbServicesPass;
use Ibexa\Core\Persistence\Legacy\Content;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SqlHandlers;
use Ibexa\Core\Persistence\Legacy\MongoDb\ServiceSwitch;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Tests\Integration\Core\LegacyTestContainerBuilder;
use Ibexa\Tests\Integration\Core\Repository\Filtering\Fixtures\LegacyLocationSortClause;
use Ibexa\Tests\Integration\Core\Repository\Filtering\Fixtures\LegacyLocationSortQueryBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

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

    /**
     * These wrappers refuse to save where Exponential keeps more than 62 languages, on every database.
     */
    #[DataProvider('provideAddresses')]
    public function testTheGatewaysAreUsedThroughTheirWrappers(
        string $address,
        bool $isMongoDb
    ): void {
        $wrappers = [
            'content' => Content\Gateway\ExceptionConversion::class,
            'content_type' => Content\Type\Gateway\ExceptionConversion::class,
            'language' => Content\Language\Gateway\ExceptionConversion::class,
            'object_state' => Content\ObjectState\Gateway\ExceptionConversion::class,
            'url_alias' => Content\UrlAlias\Gateway\ExceptionConversion::class,
        ];
        $container = $this->createContainer($address);
        foreach (array_keys($wrappers) as $name) {
            $container->getAlias('ibexa.persistence.legacy.' . $name . '.gateway')->setPublic(true);
        }
        $container->compile();

        foreach ($wrappers as $name => $wrapper) {
            $gateway = $container->get('ibexa.persistence.legacy.' . $name . '.gateway');
            self::assertInstanceOf($wrapper, $gateway);
            self::assertSame(
                str_replace('ExceptionConversion', $isMongoDb ? 'MongoDb' : 'DoctrineDatabase', $wrapper),
                get_debug_type((new ReflectionProperty($wrapper, 'innerGateway'))->getValue($gateway))
            );
            self::assertInstanceOf(
                ExtraLanguagesGuard::class,
                (new ReflectionProperty($wrapper, 'guard'))->getValue($gateway)
            );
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

    public function testHandlersForSqlOfOtherPackagesAreKnown(): void
    {
        $container = $this->createContainer('mongodb://127.0.0.1:27017/never_asked');
        $container->register(LegacyLocationSortQueryBuilder::class)->addTag('ibexa.filter.sort_clause.query.builder');
        $container->compile();
        $handlers = $container->get(SqlHandlers::class);

        self::assertInstanceOf(SqlHandlers::class, $handlers);
        self::assertSame(
            LegacyLocationSortQueryBuilder::class,
            $handlers->findForSortClause(new LegacyLocationSortClause(Query::SORT_ASC), true)
        );
        self::assertNull($handlers->findForSortClause(new LegacyLocationSortClause(Query::SORT_ASC), false));
        self::assertNull($handlers->findForSortClause(new SortClause\ContentName(), true));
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
