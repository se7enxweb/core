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
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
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
        // Databases that were upgraded over the years have tables with different collations. MySQL and MariaDB refuse to
        // compare their texts, unless the statement names a collation.
        $locale = $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
            ? 'CONVERT(l.locale USING utf8mb4) COLLATE utf8mb4_general_ci'
            : 'l.locale';

        return array_map(
            static fn (array $row): array => [
                'contentobject_id' => (int)$row['contentobject_id'],
                'version' => (int)$row['version'],
                'language_id' => (int)$row['language_id'],
                'is_edited' => (int)$row['is_edited'],
                'locale' => (string)$row['locale'],
                'name' => $row['name'] === null ? null : (string)$row['name'],
            ],
            $this->load(
                self::CONTENT_TABLE,
                ['contentobject_id', 'version', 'language_id'],
                ['t.is_edited', 'n.name'],
                $contentIds,
                static function (QueryBuilder $query) use ($locale): void {
                    $query->leftJoin(
                        't',
                        ContentGateway::CONTENT_NAME_TABLE,
                        'n',
                        'n.contentobject_id = t.contentobject_id AND n.content_version = t.version AND n.content_translation = ' . $locale
                    );
                }
            )
        );
    }

    public function loadContentTypeTranslations(array $contentTypeIds): array
    {
        return array_map(
            static fn (array $row): array => [
                'contentclass_id' => (int)$row['contentclass_id'],
                'contentclass_version' => (int)$row['contentclass_version'],
                'language_id' => (int)$row['language_id'],
                'locale' => (string)$row['locale'],
                'name' => (string)$row['name'],
            ],
            $this->load(
                self::CONTENT_TYPE_TABLE,
                ['contentclass_id', 'contentclass_version', 'language_id'],
                ['t.name'],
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
                'locale' => (string)$row['locale'],
                'name' => (string)$row['name'],
                'description' => (string)$row['description'],
            ],
            $this->load(
                self::OBJECT_STATE_TABLE,
                ['owner_id', 'language_id'],
                ['t.name', 't.description'],
                $ownerIds,
                static function (QueryBuilder $query) use ($ownerType): void {
                    $query
                        ->andWhere('t.owner_type = :owner_type')
                        ->setParameter('owner_type', $ownerType, ParameterType::INTEGER);
                }
            )
        );
    }

    /**
     * Rows of a language that is not in the list of languages are left out.
     *
     * @param non-empty-list<string> $keyColumns the rows are sorted by them; the ids are those of the first one
     * @param list<string> $columns with the alias of their table
     * @param int[] $ids
     * @param (callable(QueryBuilder): void)|null $complete
     *
     * @return list<array<string, mixed>>
     */
    private function load(
        string $table,
        array $keyColumns,
        array $columns,
        array $ids,
        ?callable $complete = null
    ): array {
        // each id once and in order, so that the blocks together are sorted as well
        $ids = array_unique($ids);
        sort($ids);
        $keyColumns = array_map(static fn (string $column): string => 't.' . $column, $keyColumns);

        $rows = [];
        foreach (array_chunk($ids, self::MAX_IDS) as $block) {
            $query = $this->connection->createQueryBuilder();
            $query
                ->select('l.locale', ...$keyColumns, ...$columns)
                ->from($table, 't')
                ->innerJoin('t', self::LANGUAGE_TABLE, 'l', 'l.id = t.language_id')
                ->where($query->expr()->in($keyColumns[0], ':ids'))
                ->setParameter('ids', $block, ArrayParameterType::INTEGER);
            if ($complete !== null) {
                $complete($query);
            }
            foreach ($keyColumns as $column) {
                $query->addOrderBy($column);
            }
            $rows[] = $query->executeQuery()->fetchAllAssociative();
        }

        return array_merge(...$rows);
    }
}
