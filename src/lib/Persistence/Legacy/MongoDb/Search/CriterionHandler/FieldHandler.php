<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler;

use Ibexa\Contracts\Core\Persistence\Content\Type\Handler as ContentTypeHandler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriteriaConverter;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\MissingHandlerException;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SqlHandlers;
use Ibexa\Core\Persistence\TransformationProcessor;
use Ibexa\Contracts\Core\Repository\Exceptions\NotImplementedException;
use Ibexa\Contracts\Core\Repository\FieldTypeService;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\Operator;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\FieldType\Keyword\KeywordStorage\Gateway\DoctrineStorage as KeywordStorage;
use Ibexa\Core\FieldType\MapLocation\MapLocationStorage\Gateway\DoctrineStorage as MapLocationStorage;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\ConverterRegistry;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\FieldLanguages;
use RuntimeException;

/**
 * Criteria about the values of fields.
 *
 * @internal
 */
final class FieldHandler extends BaseHandler
{
    /** The value is one thing; "contains" means "is". */
    public const SINGLE = 'single';

    /** The value is a text in which something can be found. */
    public const TEXT = 'text';

    /** The words are in tables of their own. */
    public const KEYWORDS = 'keywords';

    /** Every other entry is the character between the parts of a list. */
    private const FIELD_TYPES = [
        'ibexa_author' => ',',
        'ibexa_country' => ',',
        'ibexa_object_relation_list' => ',',
        'ibexa_selection' => '-',
        'ibexa_keyword' => self::KEYWORDS,
        'ibexa_boolean' => self::SINGLE,
        'ibexa_date' => self::SINGLE,
        'ibexa_datetime' => self::SINGLE,
        'ibexa_email' => self::SINGLE,
        'ibexa_integer' => self::SINGLE,
        'ibexa_object_relation' => self::SINGLE,
        'ibexa_time' => self::SINGLE,
    ];

    private const DEGREE_KM = 111.195;
    private const EARTH_RADIUS = 6371.01;

    /** @var \Ibexa\Contracts\Core\Persistence\Content\Type\Handler */
    private $contentTypeHandler;

    /** @var \Ibexa\Core\Persistence\Legacy\Content\FieldValue\ConverterRegistry */
    private $converterRegistry;

    /** @var \Ibexa\Contracts\Core\Repository\FieldTypeService */
    private $fieldTypeService;

    /** @var \Ibexa\Core\Persistence\TransformationProcessor */
    private $transformationProcessor;

    /** @var \Ibexa\Core\Persistence\Legacy\MongoDb\Search\FieldLanguages */
    private $languages;

    /** @var array<string, string> */
    private $fieldTypes;

    /** @var \Ibexa\Core\Persistence\Legacy\MongoDb\Search\SqlHandlers */
    private $sqlHandlers;

    /**
     * @param array<string, string> $fieldTypes how the values of further field types are compared
     */
    public function __construct(
        ContentTypeHandler $contentTypeHandler,
        ConverterRegistry $converterRegistry,
        FieldTypeService $fieldTypeService,
        TransformationProcessor $transformationProcessor,
        FieldLanguages $languages,
        array $fieldTypes = [],
        ?SqlHandlers $sqlHandlers = null
    ) {
        $this->contentTypeHandler = $contentTypeHandler;
        $this->converterRegistry = $converterRegistry;
        $this->fieldTypeService = $fieldTypeService;
        $this->transformationProcessor = $transformationProcessor;
        $this->languages = $languages;
        $this->fieldTypes = $fieldTypes + self::FIELD_TYPES;
        $this->sqlHandlers = $sqlHandlers ?? new SqlHandlers();
    }

    public function getCondition(
        CriterionInterface $criterion,
        Context $context
    ): ?Condition {
        if ($criterion instanceof Criterion\Field) {
            return $this->getValueCondition($criterion, $context);
        }
        if ($criterion instanceof Criterion\IsFieldEmpty) {
            return $this->getEmptyCondition($criterion, $context);
        }
        if ($criterion instanceof Criterion\FieldRelation) {
            return $this->getRelationCondition($criterion, $context);
        }

        return $criterion instanceof Criterion\MapLocationDistance
            ? $this->getDistanceCondition($criterion, $context)
            : null;
    }

    private function getValueCondition(
        Criterion\Field $criterion,
        Context $context
    ): Condition {
        $value = $criterion->value;
        if (is_array($value) && Operator::isUnary($criterion->operator)) {
            if (count($value) > 1) {
                throw new InvalidArgumentException(
                    '$criterion->value',
                    "Too many arguments for unary operator '$criterion->operator'"
                );
            }
            $value = reset($value);
        }

        $filters = $versions = [];
        $definitions = $this->getDefinitions($criterion);
        foreach ($definitions as $fieldType => $ids) {
            $sqlHandler = $this->sqlHandlers->findForFieldType($fieldType);
            if ($sqlHandler !== null) {
                throw MissingHandlerException::create(
                    sprintf('%s" for the field type "%s', get_class($criterion), $fieldType),
                    CriterionHandler::class,
                    CriteriaConverter::HANDLER_TAG,
                    $sqlHandler
                );
            }
            $kind = $this->fieldTypes[$fieldType] ?? self::TEXT;
            $column = $this->converterRegistry->getConverter($fieldType)->getIndexColumn();
            if ($kind === self::KEYWORDS) {
                $links = $this->findKeywordLinks($criterion->operator, $value, $context);
                if ($links === null) {
                    return Condition::unknown();
                }
                foreach ($links as $link) {
                    $versions[$link['objectattribute_id']][$link['version']] = true;
                }
                $filter = ['id' => ['ids' => array_values(array_unique(array_column($links, 'objectattribute_id')))]];
            } elseif ($column === false) {
                continue;
            } else {
                $filter = $this->getValueFilter($kind, $column, $criterion->operator, $value);
            }
            $filters[] = ['and' => [['content_type_field_definition_id' => ['in' => $ids]], $filter]];
        }
        $this->refuseEmptyList($filters, $definitions);

        return $this->findContents(['or' => $filters], $context, static function (array $field) use ($versions): bool {
            return !isset($versions[$field['id']]) || isset($versions[$field['id']][$field['version']]);
        });
    }

    /**
     * @param mixed $value
     *
     * @return array<int, array{objectattribute_id: int, version: int}>|null
     */
    private function findKeywordLinks(
        string $operator,
        $value,
        Context $context
    ): ?array {
        $wordIds = $context->findIds(
            KeywordStorage::KEYWORD_TABLE,
            'id',
            $this->getValueFilter(',', 'keyword', $operator, $value)
        );
        if ($wordIds === null) {
            return null;
        }
        /** @var array<int, array{objectattribute_id: int, version: int}>|null $links */
        $links = $context->findRows(
            KeywordStorage::KEYWORD_ATTRIBUTE_LINK_TABLE,
            ['objectattribute_id', 'version'],
            ['keyword_id' => ['ids' => $wordIds]]
        );

        return $links;
    }

    /**
     * @param mixed $value
     *
     * @return array<string, mixed>
     */
    private function getValueFilter(
        string $kind,
        string $column,
        string $operator,
        $value
    ): array {
        if ($kind === self::SINGLE && ($operator === Operator::CONTAINS
            || ($operator === Operator::LIKE && $column === 'sort_key_int'))
        ) {
            return [$column => ['in' => [$this->lowerCase($value)]]];
        }
        if ($operator === Operator::LIKE || $operator === Operator::CONTAINS) {
            $filters = [];
            foreach ($this->getSpellings($column, (string)$value) as $text) {
                $parts = $operator === Operator::LIKE ? explode('*', $text) : [$text];
                if ($kind === self::SINGLE || $kind === self::TEXT) {
                    $filters[] = [$column => [
                        'like' => $operator === Operator::LIKE ? $parts : array_merge([''], $parts, ['']),
                    ]];
                } else {
                    $filters[] = $this->getListFilter($column, $kind, $parts);
                }
            }

            return count($filters) === 1 ? $filters[0] : ['or' => $filters];
        }

        if ($value === []) {
            throw new InvalidArgumentException('$values', 'Array cannot be empty');
        }
        if ($column === 'keyword' && $operator === Operator::EQ) {
            // SQL changes the case of the words in a list and in a pattern, but not of a single word
            return [$column => ['in' => [(string)$value]]];
        }
        if ($column === 'keyword' && $operator === Operator::IN) {
            $texts = [];
            foreach ($value as $text) {
                array_push($texts, ...$this->getSpellings($column, (string)$text));
            }

            return [$column => ['in' => $texts]];
        }
        $value = is_array($value) ? array_map([$this, 'lowerCase'], $value) : $this->lowerCase($value);

        return [$column => $this->compare($operator, $value)];
    }

    /**
     * The keys for sorting are written in lower case, keywords are not. SQL looks for the keywords of a list or a
     * pattern in lower case; whether that finds "Music" depends on the database. Exponential finds a keyword as it was
     * written, so both count here.
     *
     * @return string[]
     */
    private function getSpellings(
        string $column,
        string $text
    ): array {
        $lowerCase = (string)$this->lowerCase($text);

        return $column === 'keyword' && $lowerCase !== $text ? [$text, $lowerCase] : [$lowerCase];
    }

    /**
     * The text is the whole list, or stands at its beginning, at its end or between two others.
     *
     * @param string[] $parts
     *
     * @return array<string, mixed>
     */
    private function getListFilter(
        string $column,
        string $separator,
        array $parts
    ): array {
        $before = $parts;
        $before[0] = $separator . $before[0];
        array_unshift($before, '');
        $between = $before;
        $between[count($between) - 1] .= $separator;
        $between[] = '';
        $after = $parts;
        $after[count($after) - 1] .= $separator;
        $after[] = '';

        $filters = [];
        foreach ([$parts, $before, $after, $between] as $pattern) {
            $filters[] = [$column => ['like' => $pattern]];
        }

        return ['or' => $filters];
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    private function lowerCase($value)
    {
        return is_string($value) ? $this->transformationProcessor->transformByGroup($value, 'lowercase') : $value;
    }

    private function getEmptyCondition(
        Criterion\IsFieldEmpty $criterion,
        Context $context
    ): Condition {
        $filters = [];
        $definitions = $this->getDefinitions($criterion);
        foreach ($definitions as $fieldType => $ids) {
            $column = $this->converterRegistry->getConverter($fieldType)->getIndexColumn();
            if ($column === false) {
                continue;
            }
            $empty = (string)$this->fieldTypeService->getFieldType($fieldType)->getEmptyValue();
            $filters[] = [
                'content_type_field_definition_id' => ['in' => $ids],
                $column => $this->getValues($criterion)[0] ? ['in' => [$empty]] : ['not' => $empty],
            ];
        }
        $this->refuseEmptyList($filters, $definitions);

        return $this->findContents(['or' => $filters], $context);
    }

    private function getRelationCondition(
        Criterion\FieldRelation $criterion,
        Context $context
    ): Condition {
        $definitionIds = array_merge(...array_values($this->getDefinitions($criterion)));
        $contentIds = $this->getValues($criterion);
        if ($criterion->operator === Operator::IN) {
            $lists = [$contentIds];
        } elseif ($criterion->operator === Operator::CONTAINS) {
            // All of them have to be there
            $lists = array_chunk($contentIds, 1) ?: [[]];
        } else {
            throw new RuntimeException(
                "Unknown operator '{$criterion->operator}' for RelationList Criterion handler."
            );
        }

        $filters = [];
        foreach ($lists as $list) {
            $relations = $context->findRows(
                ContentGateway::CONTENT_RELATION_TABLE,
                ['from_contentobject_id', 'from_contentobject_version'],
                [
                    'content_type_field_definition_id' => ['in' => $definitionIds],
                    'to_contentobject_id' => ['in' => $list],
                ],
                'from_contentobject_id'
            );
            if ($relations === null) {
                return Condition::unknown();
            }
            $contents = $this->loadContents(array_column($relations, 'from_contentobject_id'), $context);
            $ids = [];
            foreach ($relations as $relation) {
                $id = $relation['from_contentobject_id'];
                if (($contents[$id]['current_version'] ?? null) === $relation['from_contentobject_version']) {
                    $ids[$id] = $id;
                }
            }
            $filters[] = ['id' => ['ids' => array_values($ids)]];
        }

        return new Condition(['and' => $filters]);
    }

    private function getDistanceCondition(
        Criterion\MapLocationDistance $criterion,
        Context $context
    ): Condition {
        $definitions = $this->getDefinitions($criterion);
        if (!isset($definitions['ibexa_gmap_location'])) {
            throw $this->createNothingFoundException((string)$criterion->target);
        }
        /** @var \Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\Value\MapLocationValue $center */
        $center = $criterion->valueData;
        $distances = array_map('floatval', $this->getValues($criterion));
        $limits = [];
        foreach ($distances as $distance) {
            $limits[] = round(($distance / self::DEGREE_KM) ** 2, 10);
        }
        $comparison = $this->compare($criterion->operator, $limits);

        $points = $context->findRows(
            MapLocationStorage::MAP_LOCATION_TABLE,
            ['contentobject_attribute_id', 'contentobject_version', 'latitude', 'longitude'],
            isset($comparison['lt']) || isset($comparison['lte'])
                ? $this->getSquare($center, max($distances))
                : []
        );
        if ($points === null) {
            return Condition::unknown();
        }

        $versions = [];
        $correction = cos(deg2rad($center->latitude)) ** 2;
        foreach ($points as $point) {
            $distance = ($point['latitude'] - $center->latitude) ** 2
                + ($point['longitude'] - $center->longitude) ** 2 * $correction;
            if ($this->isInside($distance, $comparison)) {
                $versions[$point['contentobject_attribute_id']][$point['contentobject_version']] = true;
            }
        }

        return $this->findContents(
            [
                'content_type_field_definition_id' => ['in' => $definitions['ibexa_gmap_location']],
                'id' => ['ids' => array_keys($versions)],
            ],
            $context,
            static function (array $field) use ($versions): bool {
                return isset($versions[$field['id']][$field['version']]);
            }
        );
    }

    /**
     * @param array<string, mixed> $comparison
     */
    private function isInside(
        float $distance,
        array $comparison
    ): bool {
        return (!isset($comparison['in']) || in_array($distance, $comparison['in'], true))
            && (!isset($comparison['gt']) || $distance > $comparison['gt'])
            && (!isset($comparison['gte']) || $distance >= $comparison['gte'])
            && (!isset($comparison['lt']) || $distance < $comparison['lt'])
            && (!isset($comparison['lte']) || $distance <= $comparison['lte']);
    }

    /**
     * A square around the circle, which an index can find.
     *
     * @return array<string, mixed>
     */
    private function getSquare(
        Criterion\Value\MapLocationValue $center,
        float $distance
    ): array {
        $latitude = deg2rad($center->latitude);
        $longitude = deg2rad($center->longitude);
        $angle = $distance / self::EARTH_RADIUS;
        $low = $latitude - $angle;
        $high = $latitude + $angle;
        if ($low <= -M_PI_2 || $high >= M_PI_2) {
            // A pole is inside
            return [
                'latitude' => ['gte' => rad2deg(max($low, -M_PI_2)), 'lte' => rad2deg(min($high, M_PI_2))],
                'longitude' => ['gte' => -180.0, 'lte' => 180.0],
            ];
        }
        $width = asin(sin($angle) / cos($latitude));

        return [
            'latitude' => ['gte' => rad2deg($low), 'lte' => rad2deg($high)],
            'longitude' => ['gte' => rad2deg($longitude - $width), 'lte' => rad2deg($longitude + $width)],
        ];
    }

    /**
     * The contents whose current version has such a field in the language that counts.
     *
     * @param array<string, mixed> $filter
     * @param (callable(array<string, mixed>): bool)|null $isWanted
     */
    private function findContents(
        array $filter,
        Context $context,
        ?callable $isWanted = null
    ): Condition {
        $fields = $context->findRows(
            ContentGateway::CONTENT_FIELD_TABLE,
            ['id', 'version', 'contentobject_id', 'language_id'],
            $filter,
            'contentobject_id'
        );
        if ($fields === null) {
            return Condition::unknown();
        }

        $contents = $this->loadContents(array_column($fields, 'contentobject_id'), $context);
        $ids = [];
        foreach ($fields as $field) {
            $content = $contents[$field['contentobject_id']] ?? null;
            if ($content !== null
                && $content['current_version'] === $field['version']
                && ($isWanted === null || $isWanted($field))
                && $this->languages->isWanted($content, $field['language_id'], $context->getLanguageSettings())
            ) {
                $ids[$content['id']] = $content['id'];
            }
        }

        return Condition::contentIn(array_values($ids));
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadContents(
        array $ids,
        Context $context
    ): array {
        return array_column($context->getStorage()->findColumns(
            ContentGateway::CONTENT_ITEM_TABLE,
            ['id', 'current_version', 'language_mask', 'initial_language_id'],
            ['id' => ['ids' => array_values(array_unique($ids))]]
        ), null, 'id');
    }

    /**
     * @return array<string, int[]> field type => ids of the field definitions with this identifier
     */
    private function getDefinitions(Criterion $criterion): array
    {
        if ($criterion->target === null) {
            throw new InvalidArgumentException(
                '$criterion->target',
                sprintf('Criterion target must be set for %s criterion.', get_class($criterion))
            );
        }
        $definitions = [];
        foreach ($this->contentTypeHandler->getSearchableFieldMap() as $fields) {
            if (isset($fields[$criterion->target])) {
                $field = $fields[$criterion->target];
                $definitions[$field['field_type_identifier']][] = (int)$field['field_definition_id'];
            }
        }
        if ($definitions === []) {
            throw $this->createNothingFoundException($criterion->target);
        }

        return $definitions;
    }

    private function createNothingFoundException(string $target): InvalidArgumentException
    {
        return new InvalidArgumentException(
            '$criterion->target',
            "No searchable Fields found for the provided Criterion target '{$target}'."
        );
    }

    /**
     * @param array<int, mixed> $filters
     * @param array<string, int[]> $definitions
     */
    private function refuseEmptyList(
        array $filters,
        array $definitions
    ): void {
        if ($filters === []) {
            throw new NotImplementedException(sprintf(
                'The following Field Types are not searchable in the Legacy search engine: %s',
                implode(', ', array_keys($definitions))
            ));
        }
    }
}
