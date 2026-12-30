<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler;

use Ibexa\Contracts\Core\Persistence\Content\Type\Handler;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler as ContentTypeHandler;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause\Target\FieldTarget;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause\Target\MapLocationTarget;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\FieldType\MapLocation\MapLocationStorage\Gateway\DoctrineStorage as MapLocationStorage;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\FieldLanguages;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortKey;

/**
 * Sorts by the value of a field, or by the distance of a field with a place on the map.
 *
 * @internal
 */
final class FieldHandler implements SortClauseHandler
{
    /** @var Handler */
    private $contentTypeHandler;

    /** @var FieldLanguages */
    private $languages;

    public function __construct(
        ContentTypeHandler $contentTypeHandler,
        FieldLanguages $languages
    ) {
        $this->contentTypeHandler = $contentTypeHandler;
        $this->languages = $languages;
    }

    public function getSortKey(
        SortClause $sortClause,
        Context $context
    ): ?SortKey {
        $direction = $sortClause->direction === Query::SORT_ASC ? 1 : -1;
        if ($sortClause instanceof SortClause\Field) {
            /** @var FieldTarget $target */
            $target = $sortClause->targetData;
            $definitionId = $this->getDefinitionId($target->typeIdentifier, $target->fieldIdentifier);

            // Contents without the field come last in both directions
            return SortKey::values(
                [-1, $direction, $direction],
                function (array $contentIds) use ($definitionId, $context): array {
                    $fields = $this->loadFields($contentIds, $definitionId, $context);

                    return array_map(static function (int $id) use ($fields): array {
                        return isset($fields[$id])
                            ? [1, $fields[$id]['sort_key_int'], $fields[$id]['sort_key_string']]
                            : [0, null, null];
                    }, $contentIds);
                }
            );
        }
        if (!$sortClause instanceof SortClause\MapLocationDistance) {
            return null;
        }

        /** @var MapLocationTarget $target */
        $target = $sortClause->targetData;
        $definitionId = $this->getDefinitionId($target->typeIdentifier, $target->fieldIdentifier);

        return SortKey::values([$direction], function (array $contentIds) use (
            $definitionId,
            $context,
            $target
        ): array {
            $fields = $this->loadFields($contentIds, $definitionId, $context);
            $distances = $this->loadDistances($fields, $target, $context);

            return array_map(static function (int $id) use ($fields, $distances): array {
                return [isset($fields[$id]) ? $distances[$fields[$id]['id']][$fields[$id]['version']] ?? null : null];
            }, $contentIds);
        });
    }

    private function getDefinitionId(
        string $typeIdentifier,
        string $fieldIdentifier
    ): int {
        $fieldMap = $this->contentTypeHandler->getSearchableFieldMap();
        if (!isset($fieldMap[$typeIdentifier][$fieldIdentifier]['field_definition_id'])) {
            throw new InvalidArgumentException(
                '$sortClause->targetData',
                'No searchable Fields found for the provided Sort Clause target ' .
                "'{$fieldIdentifier}' on '{$typeIdentifier}'."
            );
        }

        return (int)$fieldMap[$typeIdentifier][$fieldIdentifier]['field_definition_id'];
    }

    /**
     * @param int[] $contentIds
     *
     * @return array<int, array<string, mixed>> id of the content => the field in the language that counts
     */
    private function loadFields(
        array $contentIds,
        int $definitionId,
        Context $context
    ): array {
        $contentIds = array_values(array_unique($contentIds));
        $contents = array_column($context->getStorage()->findColumns(
            ContentGateway::CONTENT_ITEM_TABLE,
            ['id', 'current_version', 'language_mask', 'initial_language_id'],
            ['id' => ['ids' => $contentIds]]
        ), null, 'id');

        $fields = [];
        foreach ($context->getStorage()->findColumns(
            ContentGateway::CONTENT_FIELD_TABLE,
            ['id', 'version', 'contentobject_id', 'language_id', 'sort_key_int', 'sort_key_string'],
            ['contentobject_id' => ['ids' => $contentIds], 'content_type_field_definition_id' => $definitionId]
        ) as $field) {
            $content = $contents[$field['contentobject_id']] ?? null;
            if ($content !== null
                && $content['current_version'] === $field['version']
                && $this->languages->isWanted($content, $field['language_id'], $context->getLanguageSettings())
            ) {
                $fields[$content['id']] = $field;
            }
        }

        return $fields;
    }

    /**
     * @param array<int, array<string, mixed>> $fields
     *
     * @return array<int, array<int, float>> id of the field => version => square of the distance in degrees
     */
    private function loadDistances(
        array $fields,
        MapLocationTarget $center,
        Context $context
    ): array {
        $correction = cos(deg2rad($center->latitude)) ** 2;
        $distances = [];
        foreach ($context->getStorage()->findColumns(
            MapLocationStorage::MAP_LOCATION_TABLE,
            ['contentobject_attribute_id', 'contentobject_version', 'latitude', 'longitude'],
            ['contentobject_attribute_id' => ['ids' => array_column($fields, 'id')]]
        ) as $point) {
            $distances[$point['contentobject_attribute_id']][$point['contentobject_version']] =
                ($point['latitude'] - $center->latitude) ** 2
                + ($point['longitude'] - $center->longitude) ** 2 * $correction;
        }

        return $distances;
    }
}
