<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * import-data.yaml has to hold the rows a new installation has after all migrations, in the current schema.
 */
#[CoversNothing]
final class PortableInstallDataTest extends TestCase
{
    private const string SQL_DIRECTORY = __DIR__ . '/../../../../src/bundle/RepositoryInstaller/Migration/sql/';

    /** In the order the migrations run. */
    private const array SQLITE_FILES = [
        'install-schema-sqlite.sql',
        'import-data-sqlite.sql',
        'add-urlalias-ml-link-index-sqlite.sql',
        'remove-state-assign-location-limitations-sqlite.sql',
        'rename-schema-to-5-0-sqlite.sql',
        'fix-legacy-identifiers-sqlite.sql',
        'add-content-version-unique-index-sqlite.sql',
        'add-extra-language-tables-sqlite.sql',
    ];

    public function testEverySqliteMigrationIsPartOfTheComparison(): void
    {
        $files = array_map('basename', glob(self::SQL_DIRECTORY . '*-sqlite.sql') ?: []);

        self::assertEqualsCanonicalizing(self::SQLITE_FILES, $files);
    }

    public function testRowsAreThoseOfTheMigrations(): void
    {
        $database = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (self::SQLITE_FILES as $file) {
            $database->exec((string)file_get_contents(self::SQL_DIRECTORY . $file));
        }

        $expected = [];
        $tables = $database->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
        self::assertNotFalse($tables);
        foreach ($tables->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $result = $database->query(sprintf('SELECT * FROM "%s"', $table));
            self::assertNotFalse($result);
            /** @var list<array<string, scalar|null>> $rows */
            $rows = $result->fetchAll(PDO::FETCH_ASSOC);
            if ($rows !== []) {
                $expected[$table] = $this->normalize($rows);
            }
        }

        /** @var array<string, list<array<string, scalar|null>>> $data */
        $data = Yaml::parseFile(self::SQL_DIRECTORY . 'import-data.yaml');
        $data = array_map($this->normalize(...), $data);
        ksort($expected);
        ksort($data);

        self::assertNotEmpty($expected);
        self::assertSame($expected, $data);
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     *
     * @return list<string> the rows with their types, in an order that does not depend on the database
     */
    private function normalize(array $rows): array
    {
        $normalized = array_map(static function (array $row): string {
            ksort($row);

            return json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }, $rows);
        sort($normalized);

        return $normalized;
    }
}
