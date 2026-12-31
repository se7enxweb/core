<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Ibexa\Bundle\RepositoryInstaller\Installer\MediaSiteData;
use Ibexa\Bundle\RepositoryInstaller\Installer\MongoDbMediaInstaller;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[CoversClass(MediaSiteData::class)]
#[RequiresPhpExtension('pdo_sqlite')]
final class MediaSiteDataTest extends TestCase
{
    public function testEveryRowOfTheFileIsRead(): void
    {
        preg_match_all('/^INSERT INTO "(\w+)"/m', (string)file_get_contents(MediaSiteData::FILE), $inserts);
        $expected = array_count_values($inserts[1]);
        $rows = array_map(count(...), MediaSiteData::read());
        ksort($expected);
        ksort($rows);

        self::assertGreaterThan(40, count($rows));
        self::assertSame($expected, $rows);
    }

    /**
     * MongoDB gets the layouts from the export, the other databases from the SQL files. Both are the same demo.
     */
    public function testTheExportHasTheLayoutsAndMappingsOfTheDemo(): void
    {
        $data = MediaSiteData::read();

        self::assertSame(
            $this->sort(array_column($data['nglayouts_layout'], 'uuid')),
            $this->sort($this->readIds(MongoDbMediaInstaller::LAYOUTS_FILE, 'layouts'))
        );
        self::assertSame(
            $this->sort(array_column($data['nglayouts_rule'], 'uuid')),
            $this->sort($this->readIds(MongoDbMediaInstaller::RULES_FILE, 'rules'))
        );
    }

    /**
     * @return array<mixed>
     */
    private function readIds(
        string $file,
        string $key
    ): array {
        $export = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

        return array_column($export[$key], 'id');
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private function sort(array $values): array
    {
        sort($values);

        return $values;
    }
}
