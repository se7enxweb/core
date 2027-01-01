<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use PHPUnit\Framework\TestCase;

/**
 * A new installation names the product it belongs to.
 *
 * @coversNothing
 */
final class ProductNameInInstallDataTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../../';

    /**
     * @dataProvider provideInstallData
     */
    public function testInstallDataNamesTheProduct(string $file): void
    {
        $data = (string)file_get_contents(self::ROOT . $file);

        self::assertStringContainsString('Exponential Platform', $data);
        self::assertDoesNotMatchRegularExpression('/ibexa (platform|dxp)/i', $data);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInstallData(): iterable
    {
        $directory = 'src/bundle/RepositoryInstaller/Migration/sql/';
        foreach (['import-data-mysql.sql', 'import-data-postgresql.sql', 'import-data-sqlite.sql', 'import-data.yaml'] as $file) {
            yield $file => [$directory . $file];
        }

        foreach (['mysql', 'postgresql', 'sqlite'] as $database) {
            yield "default installer, $database" => ["data/$database/cleandata.sql"];
        }
    }
}
