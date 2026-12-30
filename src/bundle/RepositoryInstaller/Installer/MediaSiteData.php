<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use PDO;
use RuntimeException;

/**
 * The rows of the media site demo, for a database that cannot run its SQL files.
 *
 * SQLite reads the file, in memory. So every value is what an installation on SQLite gets, without a parser for SQL here.
 *
 * @internal
 */
final class MediaSiteData
{
    public const string FILE = __DIR__ . '/../../../../data/sqlite/media_data.sql';

    /**
     * @return array<string, array<int, array<string, mixed>>> rows by table
     */
    public static function read(string $file = self::FILE): array
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('Reading the demo of the media site needs the PHP extension pdo_sqlite.');
        }
        $sql = is_readable($file) ? (string)file_get_contents($file) : '';
        if ($sql === '') {
            throw new RuntimeException(sprintf('The demo of the media site cannot be read: %s', $file));
        }

        $columns = [];
        preg_match_all('/^INSERT INTO "(\w+)" \(([^)]+)\) VALUES/m', $sql, $inserts, PREG_SET_ORDER);
        foreach ($inserts as [, $table, $names]) {
            $columns[$table] = ($columns[$table] ?? []) + array_flip(explode(', ', $names));
        }

        $database = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        foreach ($columns as $table => $names) {
            $database->exec(sprintf('CREATE TABLE "%s" (%s)', $table, implode(', ', array_keys($names))));
        }
        $database->exec($sql);

        $rows = [];
        foreach (array_keys($columns) as $table) {
            $statement = $database->query(sprintf('SELECT * FROM "%s"', $table));
            $rows[$table] = $statement === false ? [] : $statement->fetchAll();
        }

        return $rows;
    }
}
