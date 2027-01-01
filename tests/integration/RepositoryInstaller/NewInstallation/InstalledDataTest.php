<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\NewInstallation;

use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * An empty database has the data of a new installation after the migrations, and new rows get ids of their own.
 *
 * @covers \Ibexa\Bundle\RepositoryInstaller\Migration\ImportDataMigration
 */
final class InstalledDataTest extends RepositoryTestCase
{
    private const string DATA_FILE = __DIR__ . '/../../../../src/bundle/RepositoryInstaller/Migration/sql/import-data.yaml';

    private const int USER_GROUP_ID = 4;

    public function testEveryRowIsThere(): void
    {
        $connection = $this->getRawDatabaseConnection();

        $expected = $installed = [];
        foreach (self::getData() as $table => $rows) {
            $columns = array_keys($rows[0]);
            if ($table === 'ibexa_site_data') {
                // Added by the migration that notes the support of more than 62 languages
                $rows[] = ['name' => ExtraLanguagesGuard::PLATFORM_NAME, 'value' => ExtraLanguagesSupport::getEntry()];
            }
            $expected[$table] = self::normalize($rows);
            $installedRows = $connection->createQueryBuilder()->select(...$columns)->from($table)->fetchAllAssociative();
            if ($table === 'ibexa_role') {
                // the only column of a fixed length: SQL Server and PostgreSQL fill it with blanks
                $installedRows = array_map(
                    static fn (array $row): array => ['value' => rtrim((string)$row['value'], ' ')] + $row,
                    $installedRows
                );
            }
            $installed[$table] = self::normalize($installedRows);
        }

        self::assertNotEmpty($expected);
        self::assertSame($expected, $installed);
    }

    /**
     * On Oracle and SQL Server they come from the current schema, on the other databases from a migration.
     */
    public function testTablesForMoreThan62LanguagesAreThereAndEmpty(): void
    {
        $connection = $this->getRawDatabaseConnection();

        $rows = [];
        foreach (Gateway::TABLES as $table) {
            $rows[$table] = (int)$connection->fetchOne('SELECT COUNT(*) FROM ' . $table);
        }

        self::assertCount(5, $rows);
        self::assertSame([0], array_values(array_unique($rows)));
    }

    public function testNewRowsGetIdsBehindTheImportedOnes(): void
    {
        $data = self::getData();
        $core = $this->getIbexaTestCore();

        // the folder of a new installation needs a field type of another package
        $userService = $core->getUserService();
        $struct = $userService->newUserGroupCreateStruct('eng-GB');
        $struct->setField('name', 'First group');
        $userGroup = $userService->createUserGroup($struct, $userService->loadUserGroup(self::USER_GROUP_ID));
        self::assertGreaterThan(self::getHighestId($data['ibexa_content']), $userGroup->id);
        self::assertSame('First group', $userService->loadUserGroup($userGroup->id)->getName('eng-GB'));

        $contentTypeService = $core->getContentTypeService();
        $group = $contentTypeService->createContentTypeGroup(
            $contentTypeService->newContentTypeGroupCreateStruct('new_group')
        );
        self::assertGreaterThan(self::getHighestId($data['ibexa_content_type_group']), $group->id);

        $roleService = $core->getRoleService();
        $draft = $roleService->createRole($roleService->newRoleCreateStruct('new_role'));
        $roleService->publishRoleDraft($draft);
        self::assertGreaterThan(
            self::getHighestId($data['ibexa_role']),
            $roleService->loadRoleByIdentifier('new_role')->id
        );
    }

    /**
     * @return array<string, non-empty-list<array<string, scalar|null>>>
     */
    private static function getData(): array
    {
        return Yaml::parseFile(self::DATA_FILE);
    }

    /**
     * @param non-empty-list<array<string, scalar|null>> $rows
     */
    private static function getHighestId(array $rows): int
    {
        return max(0, ...array_map('intval', array_column($rows, 'id')));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return list<string> the rows in an order that does not depend on the database. Oracle stores '' as NULL, and
     *                      drivers return numbers as texts, and PostgreSQL returns booleans.
     */
    private static function normalize(array $rows): array
    {
        $normalized = array_map(static function (array $row): string {
            $row = array_change_key_case($row);
            ksort($row);

            return json_encode(
                array_map(static function (mixed $value): ?string {
                    $value = is_resource($value) ? stream_get_contents($value) : $value;
                    if ($value === null || $value === '') {
                        return null;
                    }
                    if (is_bool($value)) {
                        return $value ? '1' : '0';
                    }

                    return is_float($value) || (is_string($value) && preg_match('/^-?\d*\.\d+$/', $value))
                        ? (string)(float)$value
                        : (string)$value;
                }, $row),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
            );
        }, $rows);
        sort($normalized);

        return $normalized;
    }
}
