<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;

/**
 * Boots the real container: the state in the database reaches the services that save.
 */
final class ExtraLanguagesGuardTest extends RepositoryTestCase
{
    private const TABLE = 'ibexa_site_data';

    public function testNothingIsSaved(): void
    {
        $this->setState(ExtraLanguagesGuard::STATE_ENABLED);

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

        // Reading is safe
        $location = $this->getIbexaTestCore()->getLocationService()->loadLocation(2);
        self::assertSame(2, $location->id);
    }

    public function testSavingWithoutTheState(): void
    {
        $this->setState(null);

        $folder = $this->createFolder(['eng-GB' => 'Saved'], 2);

        self::assertSame('Saved', $folder->getName());
        self::assertFalse(
            $this->getConnection()->fetchOne(
                'SELECT value FROM ' . self::TABLE . ' WHERE name = ?',
                [ExtraLanguagesGuard::PLATFORM_NAME]
            ),
            'This version does not know the languages from the 63rd on and must not say so'
        );
    }

    private function assertRefused(callable $save): void
    {
        try {
            $save();
        } catch (RuntimeException $e) {
            self::assertSame(ExtraLanguagesGuard::MESSAGE, $e->getMessage());

            return;
        }
        self::fail('It was saved');
    }

    private function setState(?string $state): void
    {
        $connection = $this->getConnection();
        $connection->delete(self::TABLE, ['name' => ExtraLanguagesGuard::STATE_NAME]);
        if ($state !== null) {
            $connection->insert(self::TABLE, ['name' => ExtraLanguagesGuard::STATE_NAME, 'value' => $state]);
        }

        // The kernel is new for every test, a cache on disk or in Redis is not
        $cache = self::getContainer()->get('ibexa.cache_pool');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
    }

    private function getConnection(): Connection
    {
        return $this->getIbexaTestCore()->getDoctrineConnection();
    }
}
