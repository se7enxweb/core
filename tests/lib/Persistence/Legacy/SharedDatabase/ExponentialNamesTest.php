<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * @covers \Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames
 */
final class ExponentialNamesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../../..';

    private const MIGRATION = self::ROOT
        . '/src/bundle/RepositoryInstaller/Migration/sql/rename-schema-to-5-0-postgresql.sql';

    /**
     * The migration to 5.0 is the source of the new names, so the two must not drift apart.
     */
    public function testKnowsEveryTableTheMigrationRenames(): void
    {
        preg_match_all('/ALTER TABLE (\w+)\s+RENAME TO (\w+);/', $this->getMigration(), $matches);
        $expected = array_combine($matches[2], $matches[1]);
        $actual = (new ExponentialNames())->getTables();
        ksort($expected);
        ksort($actual);

        self::assertNotEmpty($expected);
        self::assertSame($expected, $actual);
    }

    public function testKnowsEveryColumnTheMigrationRenames(): void
    {
        $names = new ExponentialNames();
        $count = preg_match_all(
            '/ALTER TABLE (\w+)\s+RENAME COLUMN (\w+) TO (\w+);/',
            $this->getMigration(),
            $matches,
            PREG_SET_ORDER
        );
        self::assertGreaterThan(0, $count);

        $known = 0;
        foreach (array_keys($names->getTables()) as $table) {
            $known += count($names->getRenamedColumns($table));
        }
        self::assertSame($count, $known);

        foreach ($matches as [, $table, $storedColumn, $platformColumn]) {
            self::assertSame($storedColumn, $names->getStoredColumn($table, $platformColumn));
            self::assertSame($platformColumn, $names->getPlatformColumn($table, $storedColumn));
        }
    }

    public function testKnowsTheFieldTypesOfCore(): void
    {
        $names = new ExponentialNames();
        $settings = Yaml::parseFile(
            self::ROOT . '/src/lib/Resources/settings/fieldtypes.yml',
            Yaml::PARSE_CONSTANT | Yaml::PARSE_CUSTOM_TAGS
        );
        $count = 0;
        foreach ($settings['services'] as $service) {
            foreach ($service['tags'] ?? [] as $tag) {
                if (!is_array($tag) || !isset($tag['legacy_alias'])) {
                    continue;
                }
                ++$count;
                self::assertSame($tag['legacy_alias'], $names->getStoredFieldType($tag['alias']));
                self::assertSame($tag['alias'], $names->getPlatformFieldType($tag['legacy_alias']));
            }
        }

        self::assertGreaterThan(20, $count);
    }

    public function testNamesWithoutACounterpartStay(): void
    {
        $names = new ExponentialNames();

        self::assertSame('eztags', $names->getStoredTable('eztags'));
        self::assertSame('ezorder', $names->getPlatformTable('ezorder'));
        self::assertSame('status', $names->getStoredColumn('ibexa_content', 'status'));
        self::assertSame('version', $names->getStoredColumn('ibexa_content_type', 'status'));
        self::assertSame('version', $names->getPlatformColumn('ibexa_content_version', 'version'));
        self::assertSame('ezprice', $names->getPlatformFieldType('ezprice'));
        self::assertSame('ez_lock', $names->getStoredObjectStateGroup('ibexa_lock'));
        self::assertSame('ibexa_lock', $names->getPlatformObjectStateGroup('ez_lock'));
    }

    public function testFieldTypesOfOtherPackages(): void
    {
        $names = new ExponentialNames(['acme_shape' => 'ezshape']);

        self::assertSame('ezshape', $names->getStoredFieldType('acme_shape'));
        self::assertSame('acme_shape', $names->getPlatformFieldType('ezshape'));
        self::assertSame('ezstring', $names->getStoredFieldType('ibexa_string'));
    }

    private function getMigration(): string
    {
        return (string)file_get_contents(self::MIGRATION);
    }
}
