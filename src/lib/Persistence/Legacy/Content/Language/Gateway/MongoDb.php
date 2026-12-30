<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Language\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Contracts\Core\Persistence\Content\Language\Handler;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\DoctrineSchema\MongoDb\Exception\DuplicateKeyException;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use RuntimeException;

/**
 * @internal Gateway implementation is considered internal. Use Persistence Language Handler instead.
 *
 * @see Handler
 */
final class MongoDb extends Gateway
{
    /** The conditions of LANGUAGE_USAGE_CONDITIONS, which are written in SQL: table => column => texts */
    public const array CONDITIONS = [
        'ezworkflow_event' => ['workflow_type_string' => ['event_ezapprove', 'event_ezmultiplexer']],
    ];

    public function __construct(private readonly Storage $storage) {}

    public function insertLanguage(Language $language): int
    {
        $nextId = LanguagePlaces::findFree(
            array_column($this->loadAllLanguagesData(), 'id'),
            fn (string $tableName, string $column): array => $this->storage->countValues(
                $tableName,
                $column,
                self::CONDITIONS[$tableName] ?? []
            ),
            $this->storage->hasTable(self::EXPONENTIAL_TABLE)
        );
        try {
            $this->storage->insert(self::CONTENT_LANGUAGE_TABLE, ['id' => $nextId] + $this->getValues($language));
        } catch (DuplicateKeyException | TransactionConflictException $e) {
            // While the other transaction is still open, the unique index reports a conflict instead of a duplicate
            throw new RuntimeException('Another language was added at the same time. Please try again.', 0, $e);
        }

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

    /**
     * @return array<int, array<string, mixed>>
     */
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
