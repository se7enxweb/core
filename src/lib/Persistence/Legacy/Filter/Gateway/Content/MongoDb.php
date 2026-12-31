<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Filter\Gateway\Content;

use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Contracts\Core\Repository\Values\Filter\FilteringCriterion;
use Ibexa\Contracts\Core\Repository\Values\Filter\FilteringSortClause;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Filter\Gateway\Content\Doctrine\DoctrineGateway;
use Ibexa\Core\Persistence\Legacy\Filter\Gateway\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Finder;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Target;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final class MongoDb implements Gateway
{
    private const int PORTION = 200;

    private const array FIELD_COLUMNS = [
        'content_id' => 'contentobject_id',
        'version_no' => 'version',
        'field_id' => 'id',
        'field_definition_id' => 'content_type_field_definition_id',
        'field_type' => 'data_type_string',
        'field_language_code' => 'language_code',
        'field_data_float' => 'data_float',
        'field_data_int' => 'data_int',
        'field_data_text' => 'data_text',
        'field_sort_key_int' => 'sort_key_int',
        'field_sort_key_string' => 'sort_key_string',
    ];

    public function __construct(
        private readonly Storage $storage,
        private readonly Finder $finder,
        private readonly ?ExtraLanguages $extraLanguages = null
    ) {}

    public function count(
        FilteringCriterion $criterion,
        ?int $limit = null
    ): int {
        if ($limit !== null && $limit <= 0) {
            throw new InvalidArgumentException('$limit', 'Limit must be greater than 0');
        }
        $count = $this->finder->count(Target::content(true), $criterion, $this->getCondition());

        return $limit === null ? $count : min($count, $limit);
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    public function find(
        FilteringCriterion $criterion,
        array $sortClauses,
        int $limit,
        int $offset
    ): iterable {
        /** @var array<SortClause&FilteringSortClause> $sortClauses */
        return $this->storage->readAtOnce(function () use ($criterion, $sortClauses, $limit, $offset): array {
            $found = $this->finder->find(
                Target::content(true),
                $criterion,
                $this->getCondition(),
                $sortClauses,
                $offset,
                max($limit, 0),
                [],
                false
            );
            $rows = [];
            foreach (array_chunk($found['rows'], self::PORTION) as $contents) {
                array_push($rows, ...$this->loadRows($contents));
            }

            return $rows;
        });
    }

    private function getCondition(): Condition
    {
        return new Condition(['status' => ContentInfo::STATUS_PUBLISHED]);
    }

    /**
     * @param array<int, array<string, mixed>> $contents
     *
     * @return list<array<string, mixed>>
     */
    private function loadRows(array $contents): array
    {
        $ids = array_column($contents, 'id');
        $versions = [];
        foreach ($this->storage->find(
            ContentGateway::CONTENT_VERSION_TABLE,
            ['contentobject_id' => ['ids' => $ids], 'status' => VersionInfo::STATUS_PUBLISHED]
        ) as $version) {
            $versions[$version['contentobject_id']][$version['version']] = $version;
        }
        $mainLocationIds = array_column($this->storage->findColumns(
            LocationGateway::CONTENT_TREE_TABLE,
            ['contentobject_id', 'node_id'],
            ['contentobject_id' => ['ids' => $ids], 'node_id' => ['sameAs' => 'main_node_id']]
        ), 'node_id', 'contentobject_id');
        $names = $this->loadForVersions(
            ContentGateway::CONTENT_NAME_TABLE,
            ['contentobject_id', 'content_version', 'language_id', 'real_translation', 'name'],
            $contents
        );
        $fields = $this->loadForVersions(
            ContentGateway::CONTENT_FIELD_TABLE,
            ['language_id', ...array_values(self::FIELD_COLUMNS)],
            $contents
        );
        $extraTranslations = $this->extraLanguages?->loadContentTranslations($ids) ?? [];

        $rows = [];
        foreach ($contents as $content) {
            $id = $content['id'];
            $version = $versions[$id][$content['current_version']] ?? null;
            if ($version === null) {
                continue;
            }
            $sources = [
                'content' => $content,
                'version' => $version,
                'main_location' => ['main_node_id' => $mainLocationIds[$id] ?? null],
            ];
            $row = [];
            foreach (DoctrineGateway::COLUMN_MAP as $alias => $source) {
                [$table, $column] = explode('.', $source);
                $row[$alias] = $sources[$table][$column];
            }
            $row['content_version_names'] = [];
            foreach ($names[$id] ?? [] as $name) {
                if (($version['language_mask'] & $name['language_id']) > 0) {
                    $row['content_version_names'][$name['real_translation']] = $name['name'];
                }
            }
            $row['content_version_fields'] = [];
            foreach ($fields[$id] ?? [] as $field) {
                if (($version['language_mask'] & $field['language_id']) === $field['language_id']) {
                    $row['content_version_fields'][] = array_map(
                        static fn (string $column): mixed => $field[$column],
                        self::FIELD_COLUMNS
                    );
                }
            }
            $extra = $extraTranslations[$id][$content['current_version']] ?? null;
            if ($extra !== null) {
                $row['content_version_names'] += $extra['names'];
                $row['content_version_extra_languages'] = $extra;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The rows of the current versions.
     *
     * @param string[] $columns
     * @param array<int, array<string, mixed>> $contents
     *
     * @return array<int, array<int, array<string, mixed>>> id of the content => rows
     */
    private function loadForVersions(
        string $table,
        array $columns,
        array $contents
    ): array {
        $versionColumn = $table === ContentGateway::CONTENT_NAME_TABLE ? 'content_version' : 'version';
        $byVersion = [];
        foreach ($contents as $content) {
            $byVersion[$content['current_version']][] = $content['id'];
        }
        $filters = [];
        foreach ($byVersion as $version => $ids) {
            $filters[] = ['contentobject_id' => ['ids' => $ids], $versionColumn => $version];
        }

        $rows = [];
        foreach ($this->storage->findColumns($table, $columns, ['or' => $filters]) as $row) {
            $rows[$row['contentobject_id']][] = $row;
        }

        return $rows;
    }
}
