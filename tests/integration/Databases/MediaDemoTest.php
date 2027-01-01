<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\UserService;
use Ibexa\Core\Repository\Values\User\UserReference;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The installation type "exponential-media" has the same rows on every database, and can run again.
 *
 * LAYOUTS_CORE_DIR is the path of a checkout of se7enxweb/layouts-core. With DEMO_REPORT, the numbers of rows, the
 * columns with empty texts, the memory and the time are written to that file.
 */
#[CoversClass(ExponentialMediaInstaller::class)]
final class MediaDemoTest extends TestCase
{
    private const string DATA_FILE = __DIR__ . '/../../../data/portable/media_data.jsonl';

    private const string LAYOUTS_TABLES = 'Netgen\\Layouts\\Persistence\\Doctrine\\Schema\\LayoutsTables';

    private const array SEARCH_TABLES = ['ibexa_search_object_word_link', 'ibexa_search_word'];

    private const int ADMINISTRATOR_ID = 14;

    private const int USER_GROUP_ID = 4;

    private const string LAYOUT_UUID = '11111111-2222-4333-8444-555555555555';

    /** @var array<string, int> rows per table on MySQL */
    private static array $expectedCounts = [];

    /** @var array<string, true> "table.column" of the columns that take no NULL on MySQL */
    private static array $requiredColumns = [];

    private string $projectDir = '';

    protected function setUp(): void
    {
        $layoutsDir = (string)getenv('LAYOUTS_CORE_DIR');
        if ($layoutsDir === '') {
            self::markTestSkipped('LAYOUTS_CORE_DIR is the path of a checkout of se7enxweb/layouts-core.');
        }

        $this->projectDir = sys_get_temp_dir() . '/' . uniqid('media-demo-', true);
        (new Filesystem())->symlink($layoutsDir, $this->projectDir . '/vendor/se7enxweb/layouts-core');
        if (!class_exists(self::LAYOUTS_TABLES)) {
            require_once $layoutsDir . '/lib/Persistence/Doctrine/Schema/LayoutsTables.php';
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->projectDir !== '') {
            (new Filesystem())->remove($this->projectDir);
        }
    }

    #[DataProvider('provideEngines')]
    public function testInstallation(string $engine): void
    {
        $this->readMySql();

        $database = $this->createDatabase($engine, 'demo');
        $connection = $this->installDemo($database, 'installation');
        $this->assertDemoIsComplete($database, $connection);
        if ($database->isOracle()) {
            $this->assertEmptyTextsAreRead($connection);
        }
        $this->assertNewContentGetsFreeIds($database);
        $this->assertNewRowsOfOtherPackagesGetFreeIds($database, $connection);

        // What visitors sent in forms is not part of the demo
        $connection->insert('ezinfocollection', ['id' => 7, 'contentobject_id' => 42]);
        $connection->insert('ezinfocollection_attribute', ['id' => 9, 'informationcollection_id' => 7, 'data_text' => 'Answer']);
        $connection = $this->installDemo($database, 'second installation');
        self::assertSame('Answer', $connection->fetchOne('SELECT data_text FROM ezinfocollection_attribute WHERE id = 9'));
        $connection->executeStatement('DELETE FROM ezinfocollection_attribute');
        $connection->executeStatement('DELETE FROM ezinfocollection');
        // The search index still has the words of the content this test made: the installer does not touch the index,
        // exponential:reindex builds it anew
        $this->assertDemoIsComplete($database, $connection, self::SEARCH_TABLES);
    }

    /**
     * Fills the numbers of rows all databases have to have.
     */
    private function readMySql(): void
    {
        if (self::$expectedCounts !== []) {
            return;
        }
        foreach (TestDatabase::getEngines() as $engine) {
            if (!TestDatabase::get($engine, 'demo_mysql')->isMySql()) {
                continue;
            }
            $connection = $this->installDemo($this->createDatabase($engine, 'demo_mysql'), 'installation to compare with');
            self::$expectedCounts = $this->countRows($connection);
            foreach ($connection->fetchAllNumeric(
                "SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND is_nullable = 'NO'"
            ) as [$table, $column]) {
                self::$requiredColumns["$table.$column"] = true;
            }
            $connection->close();

            return;
        }
        self::fail('TEST_DATABASES has no MySQL to compare with.');
    }

    private function installDemo(
        TestDatabase $database,
        string $purpose
    ): Connection {
        $this->useDatabase($database->url);
        $installer = self::getContainer()->get(ExponentialMediaInstaller::class);
        self::assertInstanceOf(ExponentialMediaInstaller::class, $installer);
        $installer->setOutput(new BufferedOutput());
        $installer->setProjectDir($this->projectDir);

        $start = microtime(true);
        $installer->importSchema();
        $schemaTime = microtime(true) - $start;
        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $start = microtime(true);
        $installer->importData();
        $this->report(sprintf(
            '%s, %s: tables %.1f s, data %.1f s, %.1f MB more memory for the data',
            $database->engine,
            $purpose,
            $schemaTime,
            microtime(true) - $start,
            (memory_get_peak_usage() - $memory) / 1048576
        ));

        $connection = self::getContainer()->get('ibexa.persistence.connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    /**
     * @param list<string> $tablesNotCounted
     */
    private function assertDemoIsComplete(
        TestDatabase $database,
        Connection $connection,
        array $tablesNotCounted = []
    ): void {
        $counts = $this->countRows($connection);
        foreach ($counts as $table => $count) {
            $this->report(sprintf('%s: %s %d, MySQL %s', $database->engine, $table, $count, self::$expectedCounts[$table] ?? 'none'));
        }
        $tablesNotCounted = array_flip($tablesNotCounted);
        self::assertSame(
            array_diff_key(self::$expectedCounts, $tablesNotCounted),
            array_diff_key($counts, $tablesNotCounted)
        );

        $platform = $connection->getDatabasePlatform();
        $differences = [];
        $longest = 0;
        foreach (self::getData() as $table => ['columns' => $columns, 'rows' => $rows]) {
            $installed = $connection->fetchAllNumeric(sprintf(
                'SELECT %s FROM %s',
                implode(', ', array_map($platform->quoteSingleIdentifier(...), $columns)),
                $platform->quoteSingleIdentifier($table)
            ));
            self::assertCount(count($rows), $installed, $table);
            $expected = self::normalize($rows, $database->isOracle());
            $installed = self::normalize($installed, $database->isOracle());
            foreach ($expected as $index => $row) {
                $longest = max($longest, strlen($row));
                if ($row !== $installed[$index] && count($differences) < 10) {
                    $differences[] = [$table, substr($row, 0, 500), substr($installed[$index], 0, 500)];
                }
            }
        }
        $this->report(sprintf('%s: all rows compared, the longest one has %d bytes', $database->engine, $longest));
        self::assertSame([], $differences);
    }

    /**
     * Oracle stores an empty text as NULL. Every column with one has to take it, and it is an empty text again when it
     * is read.
     */
    private function assertEmptyTextsAreRead(Connection $connection): void
    {
        $nullable = [];
        foreach ($connection->fetchAllNumeric(
            'SELECT TABLE_NAME, COLUMN_NAME, NULLABLE FROM USER_TAB_COLUMNS'
        ) as [$table, $column, $isNullable]) {
            $nullable[strtolower((string)$table . '.' . $column)] = $isNullable === 'Y';
        }

        $found = 0;
        $platform = $connection->getDatabasePlatform();
        foreach (self::getData() as $table => ['columns' => $columns, 'rows' => $rows]) {
            foreach ($columns as $position => $column) {
                $count = count(array_filter($rows, static fn (array $row): bool => $row[$position] === ''));
                if ($count === 0) {
                    continue;
                }
                $name = "$table.$column";
                $isRequired = isset(self::$requiredColumns[$name]);
                $this->report(sprintf(
                    'Oracle: %s has %d empty texts, %s on MySQL, %s on Oracle',
                    $name,
                    $count,
                    $isRequired ? 'NOT NULL' : 'NULL allowed',
                    ($nullable[$name] ?? null) === true ? 'NULL allowed' : 'NOT NULL'
                ));
                self::assertTrue($nullable[$name] ?? null, $name);
                $quotedColumn = $platform->quoteSingleIdentifier($column);
                self::assertSame('', $connection->fetchOne(sprintf(
                    'SELECT %s FROM %s WHERE %s IS NULL',
                    $quotedColumn,
                    $platform->quoteSingleIdentifier($table),
                    $quotedColumn
                )), $name);
                ++$found;
            }
        }
        self::assertGreaterThan(0, $found);
    }

    private function assertNewContentGetsFreeIds(TestDatabase $database): void
    {
        // the services of the installation have the state from before it
        $this->useDatabase($database->url);
        $permissionResolver = self::getContainer()->get(PermissionResolver::class);
        $userService = self::getContainer()->get(UserService::class);
        self::assertInstanceOf(PermissionResolver::class, $permissionResolver);
        self::assertInstanceOf(UserService::class, $userService);
        $permissionResolver->setCurrentUserReference(new UserReference(self::ADMINISTRATOR_ID));

        $struct = $userService->newUserGroupCreateStruct('eng-GB');
        $struct->setField('name', 'After the demo');
        $userGroup = $userService->createUserGroup($struct, $userService->loadUserGroup(self::USER_GROUP_ID));
        $location = $userGroup->getVersionInfo()->getContentInfo()->getMainLocation();

        $data = self::getData();
        self::assertGreaterThan(self::getHighestId($data, 'ibexa_content', 'id'), $userGroup->id);
        self::assertGreaterThan(self::getHighestId($data, 'ibexa_content_version', 'id'), $userGroup->getVersionInfo()->id);
        self::assertNotNull($location);
        self::assertGreaterThan(self::getHighestId($data, 'ibexa_content_tree', 'node_id'), $location->id);
        self::assertSame('After the demo', $userService->loadUserGroup($userGroup->id)->getName('eng-GB'));
        $this->report(sprintf('%s: new content %d, location %d', $database->engine, $userGroup->id, $location->id));
    }

    /**
     * On the databases that get their tables from the portable schema. The SQL files of the others give "eztags" no
     * counter, and Layouts counts by itself on SQLite.
     */
    private function assertNewRowsOfOtherPackagesGetFreeIds(
        TestDatabase $database,
        Connection $connection
    ): void {
        if (!$database->isOracle() && !$database->isSqlServer()) {
            return;
        }

        $connection->insert('nglayouts_layout', [
            'status' => 1,
            'uuid' => self::LAYOUT_UUID,
            'type' => 'layout_1',
            'name' => 'After the demo',
            'description' => '',
            'created' => 1,
            'modified' => 1,
            'shared' => false,
            'main_locale' => 'en',
        ], ['shared' => Types::BOOLEAN]);
        $layoutId = (int)$connection->fetchOne('SELECT id FROM nglayouts_layout WHERE uuid = ?', [self::LAYOUT_UUID]);
        $connection->insert('eztags', ['keyword' => 'After the demo', 'remote_id' => 'after-the-demo']);
        $tagId = (int)$connection->fetchOne("SELECT id FROM eztags WHERE remote_id = 'after-the-demo'");

        $data = self::getData();
        self::assertGreaterThan(self::getHighestId($data, 'nglayouts_layout', 'id'), $layoutId);
        self::assertGreaterThan(self::getHighestId($data, 'eztags', 'id'), $tagId);
        $this->report(sprintf('%s: new layout %d, new tag %d', $database->engine, $layoutId, $tagId));
    }

    /**
     * @return array<string, int>
     */
    private function countRows(Connection $connection): array
    {
        $platform = $connection->getDatabasePlatform();
        $counts = [];
        foreach ($connection->createSchemaManager()->listTableNames() as $name) {
            $table = strtolower(trim($name, '"[]`'));
            $counts[$table] = (int)$connection->fetchOne(
                'SELECT COUNT(*) FROM ' . $platform->quoteSingleIdentifier($table)
            );
        }
        ksort($counts);

        return $counts;
    }

    /**
     * @return array<string, array{columns: list<string>, rows: list<list<int|string|null>>}>
     */
    private static function getData(): array
    {
        $columns = $rows = $data = [];
        $table = '';
        foreach (file(self::DATA_FILE, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $values = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
            if (isset($values['table'])) {
                $table = $values['table'];
                $columns[$table] = $values['columns'];
            } else {
                $rows[$table][] = $values;
            }
        }
        foreach ($rows as $table => $rowsOfTable) {
            $data[$table] = ['columns' => $columns[$table], 'rows' => $rowsOfTable];
        }

        return $data;
    }

    /**
     * @param array<string, array{columns: list<string>, rows: list<list<int|string|null>>}> $data
     */
    private static function getHighestId(
        array $data,
        string $table,
        string $column
    ): int {
        $position = (int)array_search($column, $data[$table]['columns'], true);

        return max(0, ...array_map('intval', array_column($data[$table]['rows'], $position)));
    }

    /**
     * @param array<int, list<mixed>> $rows
     *
     * @return list<string> the rows in an order that does not depend on the database. PostgreSQL returns booleans,
     *                      and drivers return numbers as texts.
     */
    private static function normalize(
        array $rows,
        bool $isEmptyTextNull
    ): array {
        $normalized = array_map(static fn (array $row): string => json_encode(
            array_map(static function (mixed $value) use ($isEmptyTextNull): ?string {
                if (is_resource($value)) {
                    $value = stream_get_contents($value);
                }
                if ($value === null || ($isEmptyTextNull && $value === '')) {
                    return null;
                }
                if (is_bool($value)) {
                    return $value ? '1' : '0';
                }

                return is_float($value) || (is_string($value) && preg_match('/^-?\d*\.\d+$/D', $value) === 1)
                    ? (string)(float)$value
                    : (string)$value;
            }, $row),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ), $rows);
        sort($normalized);

        return $normalized;
    }

    private function report(string $line): void
    {
        $file = (string)getenv('DEMO_REPORT');
        if ($file !== '') {
            file_put_contents($file, $line . PHP_EOL, FILE_APPEND);
        }
    }
}
