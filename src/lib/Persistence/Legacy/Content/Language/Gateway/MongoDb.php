<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Language\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use RuntimeException;

/**
 * @internal Gateway implementation is considered internal. Use Persistence Language Handler instead.
 *
 * @see \Ibexa\Contracts\Core\Persistence\Content\Language\Handler
 */
final class MongoDb extends Gateway
{
    public function __construct(private readonly Storage $storage) {}

    public function insertLanguage(Language $language): int
    {
        $last = $this->storage->findOne(self::CONTENT_LANGUAGE_TABLE, [], ['id' => -1]);
        $lastId = $last['id'] ?? 0;
        // One bit is the sign, a second one the "always available" flag
        if ($lastId === 2 ** (8 * PHP_INT_SIZE - 2)) {
            throw new RuntimeException('Maximum number of languages reached.');
        }

        $nextId = $lastId !== 0 ? $lastId << 1 : 2;
        $this->storage->insert(self::CONTENT_LANGUAGE_TABLE, ['id' => $nextId] + $this->getValues($language));

        return $nextId;
    }

    public function updateLanguage(Language $language): void
    {
        $this->storage->update(
            self::CONTENT_LANGUAGE_TABLE,
            ['id' => $language->id],
            $this->getValues($language)
        );
    }

    public function loadLanguageListData(array $ids): iterable
    {
        return $this->load(['id' => ['in' => $ids]]);
    }

    public function loadLanguageListDataByLanguageCode(array $languageCodes): iterable
    {
        return $this->load(['locale' => ['in' => $languageCodes]]);
    }

    public function loadAllLanguagesData(): array
    {
        return $this->load([]);
    }

    public function deleteLanguage(int $id): void
    {
        // In SQL, a foreign key does this
        $this->storage->delete(ContentTypeGateway::MULTILINGUAL_FIELD_DEFINITION_TABLE, ['language_id' => $id]);
        $this->storage->delete(self::CONTENT_LANGUAGE_TABLE, ['id' => $id]);
    }

    public function canDeleteLanguage(int $id): bool
    {
        foreach (self::MULTILINGUAL_TABLES_COLUMNS as $table => $columns) {
            $filter = [[$columns[0] => ['bits' => $id]]];
            if (isset($columns[1])) {
                $filter[] = [$columns[1] => $id];
            }
            if ($this->storage->findOne($table, ['or' => $filter]) !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function getValues(Language $language): array
    {
        return [
            'locale' => $language->languageCode,
            'name' => $language->name,
            'disabled' => (int)!$language->isEnabled,
        ];
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>>
     */
    private function load(array $filter): array
    {
        return array_map(
            static fn (array $row): array => [
                'id' => $row['id'],
                'locale' => $row['locale'],
                'name' => $row['name'],
                'disabled' => $row['disabled'],
            ],
            $this->storage->find(self::CONTENT_LANGUAGE_TABLE, $filter, ['id' => 1])
        );
    }
}
