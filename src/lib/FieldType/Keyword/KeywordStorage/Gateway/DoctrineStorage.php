<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Core\FieldType\Keyword\KeywordStorage\Gateway;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Core\FieldType\Keyword\KeywordStorage\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use RuntimeException;

class DoctrineStorage extends Gateway
{
    public const KEYWORD_TABLE = 'ibexa_keyword';
    public const KEYWORD_ATTRIBUTE_LINK_TABLE = 'ibexa_keyword_field_link';
    private const string CONTENT_FIELD_TABLE = 'ibexa_content_field';

    /**
     * Version number of the links written by the Exponential kernel sharing the database: it keeps one list of
     * keywords for all versions of a field and does not store the version.
     */
    private const int ALL_VERSIONS = 0;

    /** @var Connection */
    protected $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Stores the keyword list from $field->value->externalData.
     *
     * @param Field
     * @param int $contentTypeId
     */
    public function storeFieldData(
        Field $field,
        $contentTypeId
    ) {
        if (empty($field->value->externalData) && !empty($field->id)) {
            if ($this->assignSharedKeywordsToOtherVersions((int)$field->id, (int)$field->versionNo)) {
                $this->deleteOldKeywordAssignments($field->id, self::ALL_VERSIONS);
            }
            $this->deleteFieldData($field->id, $field->versionNo);

            return;
        }

        $this->assignSharedKeywordsToOtherVersions((int)$field->id, (int)$field->versionNo);

        $existingKeywordMap = $this->getExistingKeywords(
            $field->value->externalData,
            $contentTypeId
        );

        $this->deleteOldKeywordAssignments($field->id, $field->versionNo);

        $this->assignKeywords(
            $field->id,
            $this->insertKeywords(
                array_diff_key(
                    array_fill_keys($field->value->externalData, true),
                    $existingKeywordMap
                ),
                $contentTypeId
            ) + $existingKeywordMap,
            $field->versionNo
        );

        $this->deleteOrphanedKeywords();
    }

    /**
     * Sets the list of assigned keywords into $field->value->externalData.
     *
     * @param Field $field
     */
    public function getFieldData(Field $field)
    {
        $field->value->externalData = $this->getAssignedKeywords($field->id, $field->versionNo);
    }

    /**
     * Retrieve the ContentType ID for the given $field.
     *
     * @param Field $field
     *
     * @return int
     */
    public function getContentTypeId(Field $field)
    {
        return $this->loadContentTypeId($field->fieldDefinitionId);
    }

    /**
     * Deletes keyword data for the given $fieldId.
     *
     * @param int $fieldId
     * @param int $versionNo
     */
    public function deleteFieldData(
        $fieldId,
        $versionNo
    ) {
        $this->deleteOldKeywordAssignments($fieldId, $versionNo);
        if ($this->getOtherVersions($fieldId, $versionNo) === []) {
            $this->deleteOldKeywordAssignments($fieldId, self::ALL_VERSIONS);
        }
        $this->deleteOrphanedKeywords();
    }

    /**
     * Returns a list of keywords assigned to $fieldId.
     *
     * A version without links of its own has all keywords linked to the field if Exponential linked any of them.
     */
    protected function getAssignedKeywords(
        int $fieldId,
        int $versionNo
    ): array {
        $links = $this->getKeywordLinks($fieldId);
        $ownLinks = array_filter($links, static function (array $link) use ($versionNo): bool {
            return $link['version'] === $versionNo;
        });
        if ($ownLinks === [] && $this->hasSharedLinks($links)) {
            $ownLinks = $links;
        }

        return array_values(array_column($ownLinks, 'keyword', 'id'));
    }

    /**
     * @return list<array{id: int, keyword: string, version: int}>
     */
    private function getKeywordLinks(int $fieldId): array
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select('kwd.id', 'kwd.keyword', 'attr.version')
            ->from(self::KEYWORD_TABLE, 'kwd')
            ->innerJoin(
                'kwd',
                self::KEYWORD_ATTRIBUTE_LINK_TABLE,
                'attr',
                $query->expr()->eq('kwd.id', 'attr.keyword_id')
            )
            ->where($query->expr()->eq('attr.objectattribute_id', ':field_id'))
            ->orderBy('kwd.id')
            ->setParameter('field_id', $fieldId, ParameterType::INTEGER);

        $links = [];
        foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
            $links[] = ['id' => (int)$row['id'], 'keyword' => (string)$row['keyword'], 'version' => (int)$row['version']];
        }

        return $links;
    }

    /**
     * @param list<array{id: int, keyword: string, version: int}> $links
     */
    private function hasSharedLinks(array $links): bool
    {
        return in_array(self::ALL_VERSIONS, array_column($links, 'version'), true);
    }

    /**
     * Gives each version but the given one links of its own to the keywords it has, as long as it has them only from
     * links for all versions. Otherwise it would also show the keywords the given version gets.
     *
     * The links for all versions stay: an Exponential that knows no keywords of single versions needs them for the
     * versions it makes.
     *
     * @return bool whether there are links for all versions
     */
    private function assignSharedKeywordsToOtherVersions(
        int $fieldId,
        int $versionNo
    ): bool {
        $links = $this->connection->quoteSingleIdentifier(self::KEYWORD_ATTRIBUTE_LINK_TABLE);
        $fields = $this->connection->quoteSingleIdentifier(self::CONTENT_FIELD_TABLE);
        $version = $this->connection->quoteSingleIdentifier('version');

        $query = $this->connection->createQueryBuilder();
        $query
            ->select('keyword_id')
            ->from($links)
            ->where($query->expr()->eq('objectattribute_id', ':field_id'))
            ->andWhere($query->expr()->eq($version, ':all_versions'))
            ->setMaxResults(1)
            ->setParameter('field_id', $fieldId, ParameterType::INTEGER)
            ->setParameter('all_versions', self::ALL_VERSIONS, ParameterType::INTEGER);
        if ($query->executeQuery()->fetchOne() === false) {
            return false;
        }

        // One statement, however many versions there are. The order is that of the ids the links get
        $this->connection->executeStatement(
            "INSERT INTO $links (keyword_id, objectattribute_id, $version)"
            . ' SELECT words.keyword_id, others.id, others.version_no'
            . " FROM (SELECT DISTINCT keyword_id FROM $links WHERE objectattribute_id = ?) words"
            . " CROSS JOIN (SELECT DISTINCT f.id, f.$version AS version_no FROM $fields f"
            . " WHERE f.id = ? AND f.$version <> ? AND NOT EXISTS ("
            . "SELECT 1 FROM $links l WHERE l.objectattribute_id = f.id AND l.$version = f.$version)) others"
            . ' ORDER BY others.version_no, words.keyword_id',
            [$fieldId, $fieldId, $versionNo],
            [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER]
        );

        return true;
    }

    /**
     * @return list<int>
     */
    private function getOtherVersions(
        int $fieldId,
        int $versionNo
    ): array {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select('DISTINCT version')
            ->from(self::CONTENT_FIELD_TABLE)
            ->where($query->expr()->eq('id', ':field_id'))
            ->andWhere($query->expr()->neq('version', ':version_no'))
            ->setParameter('field_id', $fieldId, ParameterType::INTEGER)
            ->setParameter('version_no', $versionNo, ParameterType::INTEGER);

        return array_values(array_map('intval', $query->executeQuery()->fetchFirstColumn()));
    }

    /**
     * Retrieves the content type ID for the given $fieldDefinitionId.
     *
     * @param int $fieldDefinitionId
     *
     * @return int
     */
    protected function loadContentTypeId($fieldDefinitionId): int
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select($this->connection->quoteSingleIdentifier('content_type_id'))
            ->from($this->connection->quoteSingleIdentifier(ContentTypeGateway::FIELD_DEFINITION_TABLE))
            ->where(
                $query->expr()->eq('id', ':fieldDefinitionId')
            )
            ->setParameter('fieldDefinitionId', $fieldDefinitionId);

        $statement = $query->executeQuery();

        $row = $statement->fetchAssociative();

        if ($row === false) {
            throw new RuntimeException(
                sprintf(
                    'Content type ID cannot be retrieved based on the Field definition ID "%s"',
                    $fieldDefinitionId
                )
            );
        }

        return (int) $row['content_type_id'];
    }

    /**
     * Returns already existing keywords from $keywordList as a map.
     *
     * The map has the following format:
     * <code>
     *  array(
     *      '<keyword>' => <id>,
     *      // ...
     *  );
     * </code>
     *
     * @param string[] $keywordList
     * @param int $contentTypeId
     *
     * @return int[]
     */
    protected function getExistingKeywords(
        $keywordList,
        $contentTypeId
    ) {
        // Retrieving potentially existing keywords
        $query = $this->connection->createQueryBuilder();
        $query
            ->select(
                $this->connection->quoteSingleIdentifier('id'),
                $this->connection->quoteSingleIdentifier('keyword')
            )
            ->from($this->connection->quoteSingleIdentifier(self::KEYWORD_TABLE))
            ->where(
                $query->expr()->and(
                    $query->expr()->in(
                        $this->connection->quoteSingleIdentifier('keyword'),
                        ':keywordList'
                    ),
                    $query->expr()->eq(
                        $this->connection->quoteSingleIdentifier('class_id'),
                        ':contentTypeId'
                    )
                )
            )
            ->setParameter('keywordList', $keywordList, ArrayParameterType::STRING)
            ->setParameter('contentTypeId', $contentTypeId);

        $statement = $query->executeQuery();

        $existingKeywordMap = [];
        foreach ($statement->fetchAllAssociative() as $row) {
            // filter out keywords that aren't the exact match (e.g. differ by case)
            if (!in_array($row['keyword'], $keywordList)) {
                continue;
            }
            $existingKeywordMap[$row['keyword']] = $row['id'];
        }

        return $existingKeywordMap;
    }

    /**
     * Inserts $keywordsToInsert for $fieldDefinitionId and returns a map of
     * these keywords to their ID.
     *
     * The returned array has the following format:
     * <code>
     *  array(
     *      '<keyword>' => <id>,
     *      // ...
     *  );
     * </code>
     *
     * @param string[] $keywordsToInsert
     * @param int $contentTypeId
     *
     * @return int[]
     */
    protected function insertKeywords(
        array $keywordsToInsert,
        $contentTypeId
    ) {
        $keywordIdMap = [];
        // Inserting keywords not yet registered
        if (!empty($keywordsToInsert)) {
            $insertQuery = $this->connection->createQueryBuilder();
            $insertQuery
                ->insert($this->connection->quoteSingleIdentifier(self::KEYWORD_TABLE))
                ->values(
                    [
                        $this->connection->quoteSingleIdentifier('class_id') => ':contentTypeId',
                        $this->connection->quoteSingleIdentifier('keyword') => ':keyword',
                    ]
                )
                ->setParameter('contentTypeId', $contentTypeId, ParameterType::INTEGER);

            foreach (array_keys($keywordsToInsert) as $keyword) {
                $insertQuery->setParameter('keyword', $keyword);
                $insertQuery->executeStatement();
                $keywordIdMap[$keyword] = (int)$this->connection->lastInsertId();
            }
        }

        return $keywordIdMap;
    }

    protected function deleteOldKeywordAssignments(
        int $fieldId,
        int $versionNo
    ): void {
        $deleteQuery = $this->connection->createQueryBuilder();
        $deleteQuery
            ->delete($this->connection->quoteSingleIdentifier(self::KEYWORD_ATTRIBUTE_LINK_TABLE))
            ->where(
                $deleteQuery->expr()->and(
                    $deleteQuery->expr()->eq(
                        $this->connection->quoteSingleIdentifier('objectattribute_id'),
                        ':fieldId'
                    ),
                    $deleteQuery->expr()->eq(
                        $this->connection->quoteSingleIdentifier('version'),
                        ':versionNo'
                    )
                )
            )
            ->setParameter('fieldId', $fieldId, ParameterType::INTEGER)
            ->setParameter('versionNo', $versionNo, ParameterType::INTEGER);

        $deleteQuery->executeStatement();
    }

    /**
     * Assigns keywords from $keywordMap to the field with $fieldId and specific $versionNo.
     *
     * $keywordMap has the format:
     * <code>
     *  array(
     *      '<keyword>' => <id>,
     *      // ...
     *  );
     * </code>
     */
    protected function assignKeywords(
        int $fieldId,
        array $keywordMap,
        int $versionNo
    ): void {
        $insertQuery = $this->connection->createQueryBuilder();
        $insertQuery
            ->insert($this->connection->quoteSingleIdentifier(self::KEYWORD_ATTRIBUTE_LINK_TABLE))
            ->values(
                [
                    $this->connection->quoteSingleIdentifier('keyword_id') => ':keywordId',
                    $this->connection->quoteSingleIdentifier('objectattribute_id') => ':fieldId',
                    $this->connection->quoteSingleIdentifier('version') => ':versionNo',
                ]
            )
        ;

        foreach ($keywordMap as $keyword => $keywordId) {
            $insertQuery
                ->setParameter('keywordId', $keywordId, ParameterType::INTEGER)
                ->setParameter('fieldId', $fieldId, ParameterType::INTEGER)
                ->setParameter('versionNo', $versionNo, ParameterType::INTEGER);
            $insertQuery->executeStatement();
        }
    }

    /**
     * Deletes all orphaned keywords.
     *
     * Keyword is orphaned if it is not linked to a content attribute through
     * ibexa_keyword_field_link table.
     */
    protected function deleteOrphanedKeywords()
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select('kwd.' . $this->connection->quoteSingleIdentifier('id'))
            ->from($this->connection->quoteSingleIdentifier(self::KEYWORD_TABLE), 'kwd')
            ->leftJoin(
                'kwd',
                $this->connection->quoteSingleIdentifier(self::KEYWORD_ATTRIBUTE_LINK_TABLE),
                'attr',
                $query->expr()->eq(
                    'attr.' . $this->connection->quoteSingleIdentifier('keyword_id'),
                    'kwd.' . $this->connection->quoteSingleIdentifier('id')
                )
            )
            ->where($query->expr()->isNull('attr.id'));

        $statement = $query->executeQuery();
        $ids = $statement->fetchFirstColumn();

        if (empty($ids)) {
            return;
        }

        $deleteQuery = $this->connection->createQueryBuilder();
        $deleteQuery
            ->delete($this->connection->quoteSingleIdentifier(self::KEYWORD_TABLE))
            ->where(
                $deleteQuery->expr()->in($this->connection->quoteSingleIdentifier('id'), ':ids')
            )
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER);

        $deleteQuery->executeStatement();
    }
}
