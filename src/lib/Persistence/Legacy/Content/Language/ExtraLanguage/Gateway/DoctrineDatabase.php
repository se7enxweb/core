<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;

/**
 * @internal
 */
final class DoctrineDatabase extends Gateway
{
    /** Oracle allows 1000 values in a list */
    private const int MAX_IDS = 900;

    public function __construct(private readonly Connection $connection) {}

    public function loadLanguages(): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'locale', 'name', 'disabled')
            ->from(self::LANGUAGE_TABLE)
            ->orderBy('id')
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(
            static fn (array $row): array => [
                'id' => (int)$row['id'],
                'locale' => (string)$row['locale'],
                'name' => (string)$row['name'],
                'disabled' => (int)$row['disabled'],
            ],
            $rows
        );
    }

    public function loadContentTranslations(array $contentIds): array
    {
        return array_map(
            static fn (array $row): array => [
                'contentobject_id' => (int)$row['contentobject_id'],
                'version' => (int)$row['version'],
                'language_id' => (int)$row['language_id'],
                'is_edited' => (int)$row['is_edited'],
            ],
            $this->load(self::CONTENT_TABLE, ['contentobject_id', 'version', 'language_id'], ['is_edited'], $contentIds)
        );
    }

    public function loadContentTypeTranslations(array $contentTypeIds): array
    {
        return array_map(
            static fn (array $row): array => [
                'contentclass_id' => (int)$row['contentclass_id'],
                'contentclass_version' => (int)$row['contentclass_version'],
                'language_id' => (int)$row['language_id'],
                'name' => (string)$row['name'],
            ],
            $this->load(
                self::CONTENT_TYPE_TABLE,
                ['contentclass_id', 'contentclass_version', 'language_id'],
                ['name'],
                $contentTypeIds
            )
        );
    }

    public function loadObjectStateTranslations(
        int $ownerType,
        array $ownerIds
    ): array {
        return array_map(
            static fn (array $row): array => [
                'owner_id' => (int)$row['owner_id'],
                'language_id' => (int)$row['language_id'],
                'name' => (string)$row['name'],
                'description' => (string)$row['description'],
            ],
            $this->load(
                self::OBJECT_STATE_TABLE,
                ['owner_id', 'language_id'],
                ['name', 'description'],
                $ownerIds,
                $ownerType
            )
        );
    }

    /**
     * @param non-empty-list<string> $keyColumns the rows are sorted by them; the ids are those of the first one
     * @param list<string> $columns
     * @param int[] $ids
     *
     * @return list<array<string, mixed>>
     */
    private function load(
        string $table,
        array $keyColumns,
        array $columns,
        array $ids,
        ?int $ownerType = null
    ): array {
        // each id once and in order, so that the blocks together are sorted as well
        $ids = array_unique($ids);
        sort($ids);

        $rows = [];
        foreach (array_chunk($ids, self::MAX_IDS) as $block) {
            $query = $this->connection->createQueryBuilder();
            $query
                ->select(...$keyColumns, ...$columns)
                ->from($table)
                ->where($query->expr()->in($keyColumns[0], ':ids'))
                ->setParameter('ids', $block, ArrayParameterType::INTEGER);
            if ($ownerType !== null) {
                $query
                    ->andWhere($query->expr()->eq('owner_type', ':owner_type'))
                    ->setParameter('owner_type', $ownerType, ParameterType::INTEGER);
            }
            foreach ($keyColumns as $column) {
                $query->addOrderBy($column);
            }
            $rows[] = $query->executeQuery()->fetchAllAssociative();
        }

        return array_merge(...$rows);
    }
}
