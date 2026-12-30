<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Maintenance\Gateway;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use Ibexa\Core\Persistence\Legacy\Maintenance\Gateway;

/**
 * @internal
 */
final class DoctrineDatabase extends Gateway
{
    public function __construct(private readonly Connection $connection) {}

    public function findContentWithManyVersions(
        int $keep,
        ?int $status,
        array $excludedContentTypes
    ): array {
        $query = $this->connection->createQueryBuilder()
            ->select('c.id')
            ->from(ContentGateway::CONTENT_ITEM_TABLE, 'c')
            ->join('c', ContentGateway::CONTENT_VERSION_TABLE, 'v', 'v.contentobject_id = c.id')
            ->join('c', ContentTypeGateway::CONTENT_TYPE_TABLE, 'cl', 'cl.id = c.content_type_id')
            ->groupBy('c.id', 'v.status')
            ->having('count(c.id) > :keep')
            // As text, the number would be larger than every count on SQLite
            ->setParameter('keep', $keep, ParameterType::INTEGER)
            ->where($status !== null ? 'v.status = :status' : 'v.status != :status')
            ->setParameter('status', $status ?? VersionInfo::STATUS_PUBLISHED);

        if ($excludedContentTypes !== []) {
            $query
                ->andWhere($query->expr()->notIn('cl.identifier', ':contentTypes'))
                ->setParameter('contentTypes', $excludedContentTypes, ArrayParameterType::STRING);
        }

        return $query->executeQuery()->fetchFirstColumn();
    }

    public function countDates(
        array $fieldTypes,
        ?int $from,
        ?int $to
    ): int {
        return (int)$this->createQueryForDates($fieldTypes, $from, $to)
            ->select('count(*) as count')
            ->executeQuery()
            ->fetchOne();
    }

    public function findDates(
        array $fieldTypes,
        ?int $from,
        ?int $to,
        int $offset,
        int $limit
    ): array {
        $rows = $this->createQueryForDates($fieldTypes, $from, $to)
            ->select('a.id, a.version, a.data_int')
            // Without an order, a date can be on two pages and another one on none
            ->orderBy('a.id')
            ->addOrderBy('a.version')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(static fn (array $row): array => [
            'id' => (int)$row['id'],
            'version' => (int)$row['version'],
            'data_int' => (int)$row['data_int'],
        ], $rows);
    }

    public function updateDate(
        int $fieldId,
        int $versionNo,
        int $timestamp
    ): void {
        $this->connection->createQueryBuilder()
            ->update(ContentGateway::CONTENT_FIELD_TABLE)
            ->set('data_int', (string)$timestamp)
            ->set('sort_key_int', (string)$timestamp)
            ->where('id = :id')
            ->andWhere('version = :version')
            ->setParameter('id', $fieldId)
            ->setParameter('version', $versionNo)
            ->executeStatement();
    }

    public function findDuplicateFields(int $limit = 0): array
    {
        $query = $this->createQueryForDuplicateFields();
        if ($limit > 0) {
            $query->setMaxResults($limit);
        }

        return $query->executeQuery()->fetchAllAssociative();
    }

    public function countDuplicateFields(): int
    {
        return (int)$this->connection->fetchOne(
            sprintf('SELECT COUNT(*) FROM (%s) duplicates', $this->createQueryForDuplicateFields()->getSQL())
        );
    }

    public function findDuplicateFieldIds(array $field): array
    {
        $ids = $this->connection->createQueryBuilder()
            ->select('id')
            ->from(ContentGateway::CONTENT_FIELD_TABLE)
            ->andWhere('version = :version')
            ->andWhere('content_type_field_definition_id = :content_type_field_definition_id')
            ->andWhere('contentobject_id = :contentobject_id')
            ->andWhere('language_id = :language_id')
            ->andWhere('language_code = :language_code')
            ->orderBy('id', 'ASC')
            ->setFirstResult(1)
            ->setParameters($field)
            ->executeQuery()
            ->fetchFirstColumn();

        return array_map('intval', $ids);
    }

    public function deleteFields(
        array $ids,
        int $versionNo
    ): int {
        $query = $this->connection->createQueryBuilder();

        return (int)$query
            ->delete(ContentGateway::CONTENT_FIELD_TABLE)
            ->andWhere($query->expr()->in('id', array_map('strval', $ids)))
            ->andWhere('version = :version')
            ->setParameter('version', $versionNo, ParameterType::INTEGER)
            ->executeStatement();
    }

    private function createQueryForDuplicateFields(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select('version', 'content_type_field_definition_id', 'contentobject_id', 'language_id', 'language_code')
            ->groupBy('version', 'content_type_field_definition_id', 'contentobject_id', 'language_id', 'language_code')
            ->from(ContentGateway::CONTENT_FIELD_TABLE)
            ->having('COUNT(id) > 1');
    }

    /**
     * @param string[] $fieldTypes
     */
    private function createQueryForDates(
        array $fieldTypes,
        ?int $from,
        ?int $to
    ): QueryBuilder {
        // Not a join: databases of Exponential can have a version twice, which would give its dates twice
        $versions = $this->connection->createQueryBuilder()
            ->select('1')
            ->from(ContentGateway::CONTENT_VERSION_TABLE, 'v')
            ->where('v.contentobject_id = a.contentobject_id')
            ->andWhere('v.version = a.version');
        if ($from !== null) {
            $versions->andWhere('v.modified >= :fromTimestamp');
        }
        if ($to !== null) {
            $versions->andWhere('v.modified <= :toTimestamp');
        }

        $query = $this->connection->createQueryBuilder();
        $query
            ->from(ContentGateway::CONTENT_FIELD_TABLE, 'a')
            ->where($query->expr()->in(
                'a.data_type_string',
                $query->createNamedParameter($fieldTypes, ArrayParameterType::STRING)
            ))
            ->andWhere('a.data_int is not null')
            ->andWhere('a.data_int > 0')
            ->andWhere(sprintf('EXISTS (%s)', $versions->getSQL()));
        if ($from !== null) {
            $query->setParameter('fromTimestamp', $from);
        }
        if ($to !== null) {
            $query->setParameter('toTimestamp', $to);
        }

        return $query;
    }
}
