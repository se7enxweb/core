<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Sqlite;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;

/**
 * SQLite database files with the kernel's schema, and with contents that are easily changed by accident.
 */
final class TestDatabase
{
    public const TABLES = ['ezcontentclass', 'ezcontentclass_attribute', 'ezcontentobject_attribute'];

    public static function schemaBuilder(): SchemaBuilderInterface
    {
        return new class() implements SchemaBuilderInterface {
            public function buildSchema(): Schema
            {
                return $this->importSchemaFromFile(
                    dirname(__DIR__, 4) . '/src/bundle/Core/Resources/config/storage/legacy/schema.yaml'
                );
            }

            public function importSchemaFromFile(string $schemaFilePath): Schema
            {
                return (new SchemaImporter())->importFromFile($schemaFilePath);
            }
        };
    }

    public static function connect(string $path): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
    }

    /**
     * @param string $state "narrow": with the keys that Doctrine's own platform creates; "mandatory": with the declared
     *                      keys and a mandatory id; "correct"
     */
    public static function create(
        string $path,
        string $state,
        int $rows = 50
    ): Connection {
        $connection = self::connect($path);
        $platform = $state === 'narrow' ? new SqlitePlatform() : new SqliteDbPlatform();
        foreach (self::schemaBuilder()->buildSchema()->toSql($platform) as $sql) {
            if ($state === 'correct') {
                $sql = str_replace('(id INTEGER NOT NULL, version ', '(id INTEGER DEFAULT NULL, version ', $sql);
            }
            $connection->executeStatement($sql);
        }

        $connection->beginTransaction();
        $texts = ['', 'plain', "it's; -- not a comment", "zero\0byte", "line\nbreak", 'Größe 漢字', null, '007', '1.0'];
        for ($i = 1; $i <= $rows; ++$i) {
            $connection->insert('ezcontentobject_attribute', [
                'id' => $i * 3,
                'version' => 1 + $i % 4,
                'contentobject_id' => $i,
                'data_text' => $texts[$i % count($texts)],
                'data_float' => $i / 7,
                'data_int' => $i % 2 ? null : 9007199254740993,
                'language_code' => 'eng-GB',
                'language_id' => 2,
                'sort_key_string' => (string)$texts[($i + 1) % count($texts)],
            ]);
        }
        $connection->insert('ezcontentclass', ['id' => 1, 'version' => 0, 'identifier' => 'folder']);
        $connection->insert('ezcontentclass_attribute', ['id' => 4, 'version' => 0, 'contentclass_id' => 1, 'identifier' => 'name', 'serialized_name_list' => '']);
        $connection->insert('ezcontentobject', ['id' => 1, 'name' => 'Home', 'current_version' => 1]);
        $connection->commit();

        return $connection;
    }

    /**
     * @return array<string, string[]>
     */
    public static function keys(Connection $connection): array
    {
        $keys = [];
        foreach (self::TABLES as $table) {
            $keys[$table] = $connection->fetchFirstColumn("SELECT name FROM pragma_table_info('$table') WHERE pk > 0 ORDER BY pk");
        }

        return $keys;
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function rows(Connection $connection): array
    {
        $rows = [];
        foreach (array_merge(self::TABLES, ['ezcontentobject']) as $table) {
            $rows[$table] = $connection->fetchAllAssociative("SELECT * FROM $table ORDER BY id");
        }

        return $rows;
    }
}
