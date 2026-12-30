<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;

use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final class MongoDb extends Gateway
{
    public function __construct(private readonly Storage $storage) {}

    public function loadLanguages(): array
    {
        $languages = [];
        foreach ($this->storage->find(self::LANGUAGE_TABLE, [], ['id' => 1]) as $row) {
            $languages[] = [
                'id' => (int)$row['id'],
                'locale' => (string)$row['locale'],
                'name' => (string)$row['name'],
                'disabled' => (int)$row['disabled'],
            ];
        }

        return $languages;
    }

    public function loadContentTranslations(array $contentIds): array
    {
        if ($contentIds === []) {
            return [];
        }

        return $this->storage->readAtOnce(function () use ($contentIds): array {
            $ids = $this->getFilter($contentIds);
            $rows = $this->load(
                self::CONTENT_TABLE,
                ['contentobject_id', 'version', 'language_id'],
                ['is_edited'],
                ['contentobject_id' => $ids]
            );
            if ($rows === []) {
                return [];
            }

            $names = [];
            foreach ($this->storage->findColumns(
                ContentGateway::CONTENT_NAME_TABLE,
                ['contentobject_id', 'content_version', 'content_translation', 'name'],
                [
                    'contentobject_id' => $ids,
                    'content_translation' => ['in' => array_values(array_unique(array_column($rows, 'locale')))],
                ]
            ) as $name) {
                $names[$name['contentobject_id']][$name['content_version']][$name['content_translation']] = $name['name'];
            }

            $translations = [];
            foreach ($rows as $row) {
                $name = $names[$row['contentobject_id']][$row['version']][$row['locale']] ?? null;
                $translations[] = [
                    'contentobject_id' => (int)$row['contentobject_id'],
                    'version' => (int)$row['version'],
                    'language_id' => (int)$row['language_id'],
                    'is_edited' => (int)$row['is_edited'],
                    'locale' => (string)$row['locale'],
                    'name' => $name === null ? null : (string)$name,
                ];
            }

            return $translations;
        });
    }

    public function loadContentTypeTranslations(array $contentTypeIds): array
    {
        if ($contentTypeIds === []) {
            return [];
        }

        $translations = [];
        foreach ($this->load(
            self::CONTENT_TYPE_TABLE,
            ['contentclass_id', 'contentclass_version', 'language_id'],
            ['name'],
            ['contentclass_id' => $this->getFilter($contentTypeIds)]
        ) as $row) {
            $translations[] = [
                'contentclass_id' => (int)$row['contentclass_id'],
                'contentclass_version' => (int)$row['contentclass_version'],
                'language_id' => (int)$row['language_id'],
                'locale' => (string)$row['locale'],
                'name' => (string)$row['name'],
            ];
        }

        return $translations;
    }

    public function loadObjectStateTranslations(
        int $ownerType,
        array $ownerIds
    ): array {
        if ($ownerIds === []) {
            return [];
        }

        $translations = [];
        foreach ($this->load(
            self::OBJECT_STATE_TABLE,
            ['owner_id', 'language_id'],
            ['name', 'description'],
            ['owner_type' => $ownerType, 'owner_id' => $this->getFilter($ownerIds)]
        ) as $row) {
            $translations[] = [
                'owner_id' => (int)$row['owner_id'],
                'language_id' => (int)$row['language_id'],
                'locale' => (string)$row['locale'],
                'name' => (string)$row['name'],
                'description' => (string)$row['description'],
            ];
        }

        return $translations;
    }

    /**
     * Rows with the language code added. Those of a language that is not in the list of languages are left out.
     *
     * @param non-empty-list<string> $keyColumns the rows are sorted by them
     * @param list<string> $columns
     * @param array<string, mixed> $filter
     *
     * @return list<array<string, mixed>>
     */
    private function load(
        string $table,
        array $keyColumns,
        array $columns,
        array $filter
    ): array {
        return $this->storage->readAtOnce(function () use ($table, $keyColumns, $columns, $filter): array {
            $found = $this->storage->findColumns(
                $table,
                [...$keyColumns, ...$columns],
                $filter,
                array_fill_keys($keyColumns, 1)
            );
            if ($found === []) {
                return [];
            }

            $locales = array_column(
                $this->storage->findColumns(self::LANGUAGE_TABLE, ['id', 'locale']),
                'locale',
                'id'
            );
            $rows = [];
            foreach ($found as $row) {
                if (isset($locales[$row['language_id']])) {
                    $rows[] = $row + ['locale' => $locales[$row['language_id']]];
                }
            }

            return $rows;
        });
    }

    /**
     * @param int[] $ids
     *
     * @return array{ids: list<int>}
     */
    private function getFilter(array $ids): array
    {
        // MongoDB does not find a number when it is asked for a text
        return ['ids' => array_values(array_unique(array_map(intval(...), $ids)))];
    }
}
