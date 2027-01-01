<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository;

use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway as LanguageGateway;
use Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway as ObjectStateGateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as TypeGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\DoctrineDatabase;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionProperty;
use RuntimeException;

/**
 * Boots the real container: the state in the database reaches the services that save.
 */
final class ExtraLanguagesGuardTest extends RepositoryTestCase
{
    private const TABLE = 'ibexa_site_data';

    public function testNothingIsSavedWhileTheStateCannotBeRead(): void
    {
        $this->makeStateUnreadable();

        $this->assertRefused(function (): void {
            $this->createFolder(['eng-GB' => 'Refused'], 2);
        });

        $languageService = $this->getIbexaTestCore()->getLanguageService();
        $struct = $languageService->newLanguageCreateStruct();
        $struct->languageCode = 'gsw-CH';
        $struct->name = 'Swiss German';
        $this->assertRefused(static function () use ($languageService, $struct): void {
            $languageService->createLanguage($struct);
        });
    }

    #[TestWith([null])]
    #[TestWith([ExtraLanguagesGuard::STATE_PENDING])]
    #[TestWith([ExtraLanguagesGuard::STATE_ENABLED])]
    public function testSaving(?string $state): void
    {
        $this->setState($state);

        $folder = $this->createFolder(['eng-GB' => 'Saved'], 2);

        self::assertSame('Saved', $folder->getName());
    }

    /**
     * @param callable(object): mixed $save
     */
    #[DataProvider('provideGateways')]
    public function testEveryGatewayOfTheContainerRefuses(
        string $service,
        string $table,
        callable $save
    ): void {
        $this->makeStateUnreadable();
        $gateway = self::getContainer()->get($service);
        self::assertIsObject($gateway);
        $rows = $this->getStoredRows()->find($table);
        self::assertNotEmpty($rows);

        $this->assertRefused(static function () use ($save, $gateway): void {
            $save($gateway);
        });

        self::assertEquals($rows, $this->getStoredRows()->find($table));
    }

    /**
     * @return iterable<string, array{string, string, callable}>
     */
    public static function provideGateways(): iterable
    {
        yield 'content' => [
            'ibexa.persistence.legacy.content.gateway',
            'ibexa_content',
            static function (ContentGateway $gateway): void {
                $gateway->deleteContent(4);
            },
        ];
        yield 'content type' => [
            'ibexa.persistence.legacy.content_type.gateway',
            'ibexa_content_type',
            static function (TypeGateway $gateway): void {
                $gateway->deleteType(1, 0);
            },
        ];
        yield 'language' => [
            'ibexa.persistence.legacy.language.gateway',
            'ibexa_content_language',
            static function (LanguageGateway $gateway): void {
                $gateway->deleteLanguage(2);
            },
        ];
        yield 'object state' => [
            'ibexa.persistence.legacy.object_state.gateway',
            'ibexa_object_state',
            static function (ObjectStateGateway $gateway): void {
                $gateway->deleteObjectState(1);
            },
        ];
        yield 'URL alias' => [
            'ibexa.persistence.legacy.url_alias.gateway',
            'ibexa_url_alias_ml',
            static function (UrlAliasGateway $gateway): void {
                $gateway->remove('eznode:2');
            },
        ];
    }

    /**
     * A "schema_filter" of the project hides the tables of the platform from Doctrine, on every database.
     */
    public function testTheStateIsReadAndWrittenWhileTheProjectHidesTheTables(): void
    {
        $connection = $this->getRawDatabaseConnection();
        if (ConnectionProvider::isMongoDb($connection)) {
            self::markTestSkipped('There is no schema filter on MongoDB');
        }
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static fn (): bool => false);

        try {
            $siteData = new DoctrineDatabase($connection);
            self::assertNull($siteData->getValue(ExtraLanguagesGuard::STATE_NAME));
            $siteData->setValue(ExtraLanguagesGuard::STATE_NAME, ExtraLanguagesGuard::STATE_ENABLED);

            self::assertSame(
                ExtraLanguagesGuard::STATE_ENABLED,
                $siteData->getValue(ExtraLanguagesGuard::STATE_NAME)
            );
            self::assertTrue(ExponentialDatabase::hasTables($connection, [self::TABLE]));
            self::assertFalse(ExponentialDatabase::hasTables($connection, [self::TABLE, 'missing']));
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }

    private function assertRefused(callable $save): void
    {
        try {
            $save();
        } catch (RuntimeException $e) {
            self::assertSame(ExtraLanguagesGuard::UNREADABLE_MESSAGE, $e->getMessage());

            return;
        }
        self::fail('It was saved');
    }

    /**
     * The same failure for every database, without a change to its tables.
     */
    private function makeStateUnreadable(): void
    {
        $siteData = $this->createMock(SiteData::class);
        $siteData->method('getDatabaseId')->willReturn('unreadable');
        $siteData->method('getValue')->willThrowException(new LogicException('The database is away'));

        // The guard of the container, which all gateways share
        $guard = self::getContainer()->get(ExtraLanguagesGuard::class);
        self::assertInstanceOf(ExtraLanguagesGuard::class, $guard);
        (new ReflectionProperty(ExtraLanguagesGuard::class, 'siteData'))->setValue($guard, $siteData);
        (new ReflectionProperty(ExtraLanguagesGuard::class, 'validUntil'))->setValue($guard, 0);
    }

    private function setState(?string $state): void
    {
        $rows = $this->getStoredRows();
        $rows->delete(self::TABLE, ['name' => ExtraLanguagesGuard::STATE_NAME]);
        if ($state !== null) {
            $rows->insert(self::TABLE, ['name' => ExtraLanguagesGuard::STATE_NAME, 'value' => $state]);
        }

        // The kernel is new for every test, a cache on disk or in Redis is not
        $cache = self::getContainer()->get('ibexa.cache_pool');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
    }
}
