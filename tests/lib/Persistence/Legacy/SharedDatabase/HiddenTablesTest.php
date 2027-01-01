<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\DriverManager;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\DoctrineDatabase;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A "schema_filter" of the project hides the tables of the platform from Doctrine. The platform still needs them.
 */
final class HiddenTablesTest extends TestCase
{
    public function testStateIsReadAndWritten(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE ibexa_site_data (name TEXT, value TEXT)');
        $filter = static function (): bool {
            return false;
        };
        $connection->getConfiguration()->setSchemaAssetsFilter($filter);

        $siteData = new DoctrineDatabase($connection);
        self::assertNull($siteData->getValue(ExtraLanguagesGuard::STATE_NAME));
        $siteData->setValue(ExtraLanguagesGuard::STATE_NAME, ExtraLanguagesGuard::STATE_ENABLED);

        self::assertSame(ExtraLanguagesGuard::STATE_ENABLED, $siteData->getValue(ExtraLanguagesGuard::STATE_NAME));
        self::assertTrue(ExponentialDatabase::hasTables($connection, ['ibexa_site_data']));
        self::assertFalse(ExponentialDatabase::hasTables($connection, ['ibexa_site_data', 'missing']));
        self::assertSame($filter, $connection->getConfiguration()->getSchemaAssetsFilter());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('This website uses more than 62 languages');
        (new ExtraLanguagesGuard($siteData))->refuseSaving();
    }
}
