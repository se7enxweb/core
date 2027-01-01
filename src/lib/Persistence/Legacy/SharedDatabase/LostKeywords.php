<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ibexa\Core\FieldType\Keyword\KeywordStorage\Gateway\DoctrineStorage;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway\DoctrineDatabase as LocationDatabase;

/**
 * Finds versions that lost their keywords: Exponential made them from a version whose keywords the platform had linked
 * to that version alone, and did not link them to the new one.
 *
 * @internal
 */
final readonly class LostKeywords
{
    public function __construct(private Connection $connection) {}

    /**
     * @return iterable<array{contentId: int, fieldId: int, versionNo: int, language: string, keywords: array<int, string>, isCertain: bool}>
     *         keywords by their id. Not certain: the platform saved the version without keywords after the loss, which
     *         can have been on purpose
     */
    public function find(): iterable
    {
        $fieldIds = $this->connection->fetchFirstColumn(sprintf(
            'SELECT DISTINCT objectattribute_id FROM %s WHERE version > 0 ORDER BY objectattribute_id',
            DoctrineStorage::KEYWORD_ATTRIBUTE_LINK_TABLE
        ));
        foreach ($fieldIds as $fieldId) {
            yield from $this->findInField((int)$fieldId);
        }
    }

    /**
     * @param array<int, string> $keywords by their id
     */
    public function restore(
        int $fieldId,
        int $versionNo,
        array $keywords
    ): void {
        foreach (array_keys($keywords) as $keywordId) {
            $this->connection->insert(
                DoctrineStorage::KEYWORD_ATTRIBUTE_LINK_TABLE,
                ['keyword_id' => $keywordId, 'objectattribute_id' => $fieldId, 'version' => $versionNo],
                array_fill(0, 3, ParameterType::INTEGER)
            );
        }
    }

    /**
     * @return iterable<array{contentId: int, fieldId: int, versionNo: int, language: string, keywords: array<int, string>, isCertain: bool}>
     */
    private function findInField(int $fieldId): iterable
    {
        $keywords = $this->getKeywordsByVersion($fieldId);
        // Links for all versions: no version is without keywords
        if (isset($keywords[0])) {
            return;
        }

        $fields = $this->connection->fetchAllNumeric(
            sprintf(
                'SELECT version, contentobject_id, language_code FROM %s WHERE id = ? ORDER BY version',
                ContentGateway::CONTENT_FIELD_TABLE
            ),
            [$fieldId],
            [ParameterType::INTEGER]
        );
        if ($fields === [] || count($fields) === count($keywords)) {
            return;
        }

        $madeInExponential = $this->getVersionsMadeInExponential((int)$fields[0][1]);
        $last = [];
        $isLost = $isCertain = false;
        foreach ($fields as [$versionNo, $contentId, $language]) {
            $versionNo = (int)$versionNo;
            if (isset($keywords[$versionNo])) {
                $last = $keywords[$versionNo];
                $isLost = false;
                continue;
            }
            if (!$isLost) {
                // Emptied in the platform
                if (!in_array($versionNo, $madeInExponential, true)) {
                    $last = [];
                }
                $isLost = $isCertain = $last !== [];
            } elseif (!in_array($versionNo, $madeInExponential, true)) {
                $isCertain = false;
            }
            if ($isLost) {
                yield [
                    'contentId' => (int)$contentId,
                    'fieldId' => $fieldId,
                    'versionNo' => $versionNo,
                    'language' => (string)$language,
                    'keywords' => $last,
                    'isCertain' => $isCertain,
                ];
            }
        }
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function getKeywordsByVersion(int $fieldId): array
    {
        $rows = $this->connection->fetchAllNumeric(
            sprintf(
                'SELECT link.version, kwd.id, kwd.keyword FROM %s link INNER JOIN %s kwd ON kwd.id = link.keyword_id '
                . 'WHERE link.objectattribute_id = ? ORDER BY kwd.id',
                DoctrineStorage::KEYWORD_ATTRIBUTE_LINK_TABLE,
                DoctrineStorage::KEYWORD_TABLE
            ),
            [$fieldId],
            [ParameterType::INTEGER]
        );
        $keywords = [];
        foreach ($rows as [$versionNo, $id, $keyword]) {
            $keywords[(int)$versionNo][(int)$id] = (string)$keyword;
        }

        return $keywords;
    }

    /**
     * @return list<int>
     */
    private function getVersionsMadeInExponential(int $contentId): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT contentobject_version FROM ' . LocationDatabase::NODE_ASSIGNMENT_TABLE
                . ' WHERE contentobject_id = ? AND from_node_id = ?',
            [$contentId, LocationGateway::NODE_ASSIGNMENT_FROM_NODE_ID_EXPONENTIAL_DRAFT],
            [ParameterType::INTEGER, ParameterType::INTEGER]
        ));
    }
}
