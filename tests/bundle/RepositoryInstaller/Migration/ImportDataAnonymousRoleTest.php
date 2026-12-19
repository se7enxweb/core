<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Exponential legacy kernel checks user/login for the current siteaccess on every request.
 * A SiteAccess limitation on the Anonymous role's user/login policy (policy 331) sends anonymous
 * visitors of every other siteaccess, legacy_site and legacy_admin included, to the login page.
 */
#[CoversNothing]
final class ImportDataAnonymousRoleTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function providePlatforms(): iterable
    {
        yield 'mysql' => ['mysql'];
        yield 'postgresql' => ['postgresql'];
        yield 'sqlite' => ['sqlite'];
    }

    #[DataProvider('providePlatforms')]
    public function testAnonymousUserLoginHasNoLimitation(string $platform): void
    {
        $limitations = $this->getValues($platform, 'ezpolicy_limitation');

        self::assertNotEmpty($limitations);
        foreach ($limitations as $limitation) {
            self::assertDoesNotMatchRegularExpression('/,\s*331\)$/', $limitation, 'user/login of Anonymous is limited');
        }
        self::assertStringNotContainsString("'1766001124'", implode("\n", $this->getValues($platform, 'ezpolicy_limitation_value')));
    }

    #[DataProvider('providePlatforms')]
    public function testAnonymousRoleHasUserLoginAndShopBuy(string $platform): void
    {
        $policies = $this->getValues($platform, 'ezpolicy');

        self::assertContains("('login',331,'user',0,1)", $policies);
        self::assertContains("('buy',341,'shop',0,1)", $policies);
    }

    /**
     * @return list<string> the value tuples of the multi-row INSERT into $table
     */
    private function getValues(
        string $platform,
        string $table
    ): array {
        $file = dirname(__DIR__, 4) . '/src/bundle/RepositoryInstaller/Migration/sql/import-data-' . $platform . '.sql';
        self::assertFileIsReadable($file);

        $pattern = '/^INSERT INTO [`"]' . $table . '[`"] \([^)]*\)\s*VALUES\s*(.*?);\s*$/ms';
        self::assertSame(1, preg_match($pattern, (string) file_get_contents($file), $match), 'no INSERT INTO ' . $table);

        return array_map(
            static fn (string $row): string => rtrim(trim($row), ','),
            explode("\n", $match[1])
        );
    }
}
