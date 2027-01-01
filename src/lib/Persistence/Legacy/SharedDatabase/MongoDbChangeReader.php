<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\MongoDb as SiteData;
use Ibexa\DoctrineSchema\MongoDb\Connection;

/**
 * Reads the same from MongoDB. The collections have the names of Exponential.
 *
 * Nothing here needs Storage::readAtOnce(): a change that one check sees only in part looks different to the next one,
 * which then clears the caches again.
 *
 * ChangeCheck decides how often it is asked, as on SQL databases: readChanges() every two seconds, with an index for the
 * locations and the addresses, and readSums(), which reads three whole collections, every 30 seconds or less often, so
 * that it takes 1% of the time at most. Both can be set.
 *
 * @internal
 */
final class MongoDbChangeReader extends ChangeReader
{
    /**
     * Small collections, as in the parent class: kind and the fields with text, number, number, number.
     */
    private const array LISTS = [
        ['ezsection', 'section', ['identifier', 'id']],
        ['ezsection', 'section_name', ['name', 'id']],
        ['ezcobj_state_group', 'state_group', ['identifier', 'id']],
        ['ezcobj_state_group_language', 'state_group_name', ['name', 'contentobject_state_group_id', 'language_id']],
        ['ezcobj_state', 'state', ['identifier', 'id', 'group_id', 'priority']],
        ['ezcobj_state_language', 'state_name', ['name', 'contentobject_state_id', 'language_id']],
        ['ezcontent_language', 'language', ['locale', 'id', 'disabled']],
        ['ezcontent_language', 'language_name', ['name', 'id']],
        ['ezrole', 'role', ['name', 'id', 'version']],
    ];

    /** The same for the collections that are only asked where Exponential has more than 62 content languages. */
    private const array EXTRA_LANGUAGE_LISTS = [
        ['exp_language', 'extra_language', ['locale', 'id', 'disabled']],
        ['exp_language', 'extra_language_name', ['name', 'id']],
        ['exp_state_translation', 'extra_state_name', ['name', 'owner_type', 'owner_id', 'language_id']],
    ];

    /**
     * Kind and the fields whose highest value and whose sum are read, next to the number of documents.
     */
    private const array TOTALS = [
        ['ezpolicy', 'policy', 'id', 'id'],
        ['ezpolicy_limitation', 'limitation', 'id', 'id'],
        ['ezpolicy_limitation_value', 'limitation_value', 'id', 'id'],
        ['ezuser_role', 'role_assignment', 'id', 'id'],
        ['ezcontentclass', 'class', 'modified', 'id'],
        ['ezcontentclassgroup', 'class_group', 'modified', 'id'],
        ['ezcontentclass_classgroup', 'class_in_group', 'contentclass_id', 'group_id'],
        ['ezurlwildcard', 'url_wildcard', 'id', 'id'],
        // Of an extension; a collection that is not there counts as empty
        ['eztags', 'tag', 'modified', 'id'],
    ];

    private const int SUM_DIVISOR = 1000003;

    public function __construct(
        private readonly Connection $mongoDb,
        private readonly Storage $storage,
        private readonly SiteData $siteData
    ) {}

    public function isInTransaction(): bool
    {
        return $this->mongoDb->isTransactionActive();
    }

    public function getDatabaseId(): string
    {
        return $this->siteData->getDatabaseId();
    }

    /**
     * A collection that is not there reads as an empty one, so nothing has to be looked for.
     *
     * @return string[]
     */
    public function findOptionalTables(bool $hasExtraLanguages = false): array
    {
        return $hasExtraLanguages ? array_values(array_unique(array_column(self::EXTRA_LANGUAGE_LISTS, 0))) : [];
    }

    public function findLatestTime(int $notAfter): int
    {
        $location = $this->mongoDb->findOne(
            'ezcontentobject_tree',
            ['modified_subnode' => ['$lte' => $notAfter]],
            ['sort' => ['modified_subnode' => -1], 'projection' => ['modified_subnode' => 1]]
        );

        return (int)($location['modified_subnode'] ?? 0);
    }

    /**
     * @param string[] $optionalTables
     *
     * @return array{locations: array<int, array{content: int, path: string, time: int}>, small: string, alias: int}
     */
    public function readChanges(
        int $after,
        array $optionalTables
    ): array {
        // One command, as the SQL databases get one statement
        $pipeline = [
            ['$match' => ['modified_subnode' => ['$gt' => $after]]],
            ['$sort' => ['modified_subnode' => -1]],
            ['$limit' => self::MAX_LOCATIONS + 1],
            $this->project('location', ['path_string', 'node_id', 'contentobject_id', 'modified_subnode']),
            ['$unionWith' => ['coll' => 'ezurlalias_ml', 'pipeline' => [
                ['$sort' => ['id' => -1]],
                ['$limit' => 1],
                $this->project('alias', ['', 'id']),
            ]]],
        ];
        $extraLists = array_filter(
            self::EXTRA_LANGUAGE_LISTS,
            static fn (array $list): bool => in_array($list[0], $optionalTables, true)
        );
        foreach ([...self::LISTS, ...$extraLists] as [$collection, $kind, $fields]) {
            $pipeline[] = ['$unionWith' => ['coll' => $collection, 'pipeline' => [$this->project($kind, $fields)]]];
        }
        foreach (self::TOTALS as [$collection, $kind, $highest, $sum]) {
            $pipeline[] = ['$unionWith' => ['coll' => $collection, 'pipeline' => [
                // Drafts of content types do not count
                ...($collection === 'ezcontentclass' ? [['$match' => ['version' => ['$in' => [0, null]]]]] : []),
                ['$group' => [
                    '_id' => null,
                    'a' => ['$sum' => 1],
                    'b' => [$highest === 'contentclass_id' ? '$sum' : '$max' => '$' . $highest],
                    'c' => ['$sum' => '$' . $sum],
                ]],
                ['$project' => ['_id' => 0, 'kind' => ['$literal' => $kind], 'a' => 1, 'b' => 1, 'c' => 1]],
            ]]];
        }

        $locations = [];
        $small = [];
        $alias = 0;
        foreach ($this->mongoDb->aggregate('ezcontentobject_tree', $pipeline) as $row) {
            $row += ['t' => '', 'a' => 0, 'b' => 0, 'c' => 0];
            if ($row['kind'] === 'location') {
                $locations[(int)$row['a']] = [
                    'content' => (int)$row['b'],
                    'path' => (string)$row['t'],
                    'time' => (int)$row['c'],
                ];
            } elseif ($row['kind'] === 'alias') {
                $alias = (int)$row['a'];
            } else {
                $small[] = implode("\t", [$row['kind'], $row['t'], (int)$row['a'], (int)$row['b'], (int)$row['c']]);
            }
        }
        sort($small);

        return ['locations' => $locations, 'small' => hash('sha256', implode("\n", $small)), 'alias' => $alias];
    }

    /**
     * @param int[] $contentIds
     *
     * @return int[]
     */
    public function findRelatedContent(array $contentIds): array
    {
        return array_values(array_unique(array_map('intval', $this->storage->findColumn(
            'ibexa_content_relation',
            'to_contentobject_id',
            ['from_contentobject_id' => ['in' => $contentIds]]
        ))));
    }

    /**
     * @param array<string, int> $lastIds
     *
     * @return array<string, array{last: int, known: string, all: string}>
     */
    public function readSums(array $lastIds): array
    {
        $plusOne = static fn (string $field): array => ['$add' => [['$ifNull' => ['$' . $field, 0]], 1]];
        $sums = [];
        foreach ([
            'ezcontentobject' => ['id', $plusOne('section_id')],
            'ezcobj_state_link' => ['contentobject_id', $plusOne('contentobject_state_id')],
            'ezcontentobject_tree' => ['node_id', ['$add' => [
                $plusOne('main_node_id'),
                ['$multiply' => [3, ['$ifNull' => ['$parent_node_id', 0]]]],
            ]]],
        ] as $collection => [$id, $factor]) {
            $value = ['$mod' => [['$multiply' => [['$toLong' => '$' . $id], $factor]], self::SUM_DIVISOR]];
            $isKnown = ['$lte' => ['$' . $id, $lastIds[$collection] ?? 0]];
            $row = $this->mongoDb->aggregate($collection, [['$group' => [
                '_id' => null,
                'last' => ['$max' => '$' . $id],
                'knownNumber' => ['$sum' => ['$cond' => [$isKnown, 1, 0]]],
                'knownSum' => ['$sum' => ['$cond' => [$isKnown, $value, 0]]],
                'number' => ['$sum' => 1],
                'sum' => ['$sum' => $value],
            ]]])[0] ?? ['last' => 0, 'knownNumber' => 0, 'knownSum' => 0, 'number' => 0, 'sum' => 0];
            $sums[$collection] = [
                'last' => (int)$row['last'],
                'known' => (int)$row['knownNumber'] . '/' . (int)$row['knownSum'],
                'all' => (int)$row['number'] . '/' . (int)$row['sum'],
            ];
        }

        return $sums;
    }

    /**
     * @param string[] $fields of the text and up to three numbers, empty for none
     *
     * @return array<string, array<string, mixed>>
     */
    private function project(
        string $kind,
        array $fields
    ): array {
        $projection = ['_id' => 0, 'kind' => ['$literal' => $kind]];
        foreach ($fields as $i => $field) {
            if ($field !== '') {
                $projection[['t', 'a', 'b', 'c'][$i]] = '$' . $field;
            }
        }

        return ['$project' => $projection];
    }
}
