<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\LanguageSet;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\DoctrineSchema\MongoDb\Exception\DuplicateKeyException;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use RuntimeException;
use Throwable;

/**
 * @internal
 */
final class MongoDb extends Gateway
{
    private const string SITE_DATA_TABLE = 'ibexa_site_data';

    /** Tags have the code of an extra language, and 0 as its id */
    private const string TAG_TABLE = 'eztags_keyword';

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

    public function insertLanguage(Language $language): int
    {
        if ($this->getSiteData(ExtraLanguagesGuard::STATE_NAME) !== ExtraLanguagesGuard::STATE_ENABLED) {
            throw new RuntimeException(
                'More than 62 languages are not switched on completely yet. Please try again in a few minutes.'
            );
        }

        $lastId = $this->getSiteData(self::LAST_ID_NAME);
        $id = max(LanguageSet::FIRST_EXTRA_ID, max((int)$lastId, $this->getHighestId()) + 2);
        if (!LanguageSet::isExtraId($id)) {
            // The bit of a language, with the one for "always available"
            $id += 2;
        }

        try {
            // Only one of two that read the same last id can change it
            if ($lastId === null) {
                $this->storage->insert(self::SITE_DATA_TABLE, ['name' => self::LAST_ID_NAME, 'value' => (string)$id]);
            } elseif ($this->storage->update(
                self::SITE_DATA_TABLE,
                ['name' => self::LAST_ID_NAME, 'value' => $lastId],
                ['value' => (string)$id]
            ) === 0) {
                throw $this->createConflict();
            }
            $this->storage->insert(self::LANGUAGE_TABLE, ['id' => $id] + $this->getLanguageColumns($language));
        } catch (DuplicateKeyException | TransactionConflictException $e) {
            // While the other transaction is still open, the unique index reports a conflict instead of a duplicate
            throw $this->createConflict($e);
        }

        return $id;
    }

    public function updateLanguage(Language $language): void
    {
        $this->storage->update(
            self::LANGUAGE_TABLE,
            ['id' => $language->id],
            $this->getLanguageColumns($language)
        );
    }

    public function deleteLanguage(int $languageId): void
    {
        $this->storage->delete(self::LANGUAGE_TABLE, ['id' => $languageId]);
    }

    public function isLanguageUsed(int $languageId): bool
    {
        foreach (array_diff(self::TABLES, [self::LANGUAGE_TABLE]) as $table) {
            if ($this->storage->findOne($table, ['language_id' => $languageId]) !== null) {
                return true;
            }
        }

        $language = $this->storage->findOne(self::LANGUAGE_TABLE, ['id' => $languageId]);
        if ($language === null) {
            return false;
        }

        // No row has the language id 0 when the table of the tags does not exist
        $tags = $this->storage->countValues(self::TAG_TABLE, 'language_id', ['locale' => [(string)$language['locale']]]);

        return in_array(0, array_column($tags, 0), true);
    }

    public function replaceContentTranslations(
        int $contentId,
        int $versionNo,
        array $languages
    ): void {
        $this->replace(
            self::CONTENT_TABLE,
            ['contentobject_id' => $contentId, 'version' => $versionNo],
            array_map(static fn (bool $isEdited): array => ['is_edited' => (int)$isEdited], $languages)
        );
    }

    public function deleteContentTranslations(
        int $contentId,
        ?int $versionNo = null,
        ?int $languageId = null
    ): void {
        $key = ['contentobject_id' => $contentId]
            + ($versionNo === null ? [] : ['version' => $versionNo])
            + ($languageId === null ? [] : ['language_id' => $languageId]);
        $this->storage->delete(self::CONTENT_TABLE, $key);
    }

    public function replaceContentTypeTranslations(
        int $contentTypeId,
        int $status,
        array $names
    ): void {
        $this->replace(
            self::CONTENT_TYPE_TABLE,
            ['contentclass_id' => $contentTypeId, 'contentclass_version' => $status],
            array_map(static fn (string $name): array => ['name' => $name], $names)
        );
    }

    public function moveContentTypeTranslations(
        int $contentTypeId,
        int $fromStatus,
        int $toStatus
    ): void {
        $this->storage->delete(
            self::CONTENT_TYPE_TABLE,
            ['contentclass_id' => $contentTypeId, 'contentclass_version' => $toStatus]
        );
        $this->storage->update(
            self::CONTENT_TYPE_TABLE,
            ['contentclass_id' => $contentTypeId, 'contentclass_version' => $fromStatus],
            ['contentclass_version' => $toStatus]
        );
    }

    public function deleteTranslationsWithoutContentType(): void
    {
        // The names first: a content type that is saved in between is then in the second list and keeps its names
        $named = $this->storage->findColumns(self::CONTENT_TYPE_TABLE, ['contentclass_id', 'contentclass_version']);
        $existing = [];
        foreach ($this->storage->findColumns(ContentTypeGateway::CONTENT_TYPE_TABLE, ['id', 'status']) as $type) {
            $existing[$type['id'] . '-' . $type['status']] = true;
        }

        $missing = [];
        foreach ($named as $row) {
            $key = $row['contentclass_id'] . '-' . $row['contentclass_version'];
            if (!isset($existing[$key])) {
                $missing[$key] = $row;
            }
        }
        foreach ($missing as $row) {
            $this->storage->delete(self::CONTENT_TYPE_TABLE, $row);
        }
    }

    public function replaceObjectStateTranslations(
        int $ownerType,
        int $ownerId,
        array $translations
    ): void {
        $this->replace(self::OBJECT_STATE_TABLE, ['owner_type' => $ownerType, 'owner_id' => $ownerId], $translations);
    }

    /**
     * @param array<string, int> $key without the language
     * @param array<int, array<string, int|string>> $rows the other columns by language id
     */
    private function replace(
        string $table,
        array $key,
        array $rows
    ): void {
        $this->storage->delete($table, $key);
        foreach ($rows as $languageId => $row) {
            $this->storage->insert($table, $key + ['language_id' => $languageId] + $row);
        }
    }

    /**
     * The highest id in use. A save at the moment its language is removed can leave rows behind, which must not turn up
     * in the next language.
     */
    private function getHighestId(): int
    {
        $highest = 0;
        foreach (self::TABLES as $table) {
            $column = $table === self::LANGUAGE_TABLE ? 'id' : 'language_id';
            $rows = $this->storage->findColumns($table, [$column], [], [$column => -1], 1);
            $highest = max($highest, (int)($rows[0][$column] ?? 0));
        }

        return $highest;
    }

    private function getSiteData(string $name): ?string
    {
        $row = $this->storage->findOne(self::SITE_DATA_TABLE, ['name' => $name]);

        return isset($row['value']) ? (string)$row['value'] : null;
    }

    /**
     * @return array{locale: string, name: string, disabled: int}
     */
    private function getLanguageColumns(Language $language): array
    {
        return [
            'locale' => $language->languageCode,
            'name' => $language->name,
            'disabled' => (int)!$language->isEnabled,
        ];
    }

    private function createConflict(?Throwable $previous = null): RuntimeException
    {
        return new RuntimeException('Another language was added at the same time. Please try again.', 0, $previous);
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
