<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway as ObjectStateGateway;
use Ibexa\Core\Persistence\Legacy\Content\Section\Gateway as SectionGateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;

/**
 * Criteria about the content itself, its type, section, states and names.
 *
 * @internal
 */
final class ContentHandler extends BaseHandler
{
    private const COLUMNS = [
        Criterion\ContentId::class => 'id',
        Criterion\ContentTypeId::class => 'content_type_id',
        Criterion\RemoteId::class => 'remote_id',
        Criterion\SectionId::class => 'section_id',
    ];

    /** @var \Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator */
    private $languageMaskGenerator;

    public function __construct(MaskGenerator $languageMaskGenerator)
    {
        $this->languageMaskGenerator = $languageMaskGenerator;
    }

    public function getCondition(
        CriterionInterface $criterion,
        Context $context
    ): ?Condition {
        if (!$criterion instanceof Criterion) {
            return null;
        }
        foreach (self::COLUMNS as $class => $column) {
            if ($criterion instanceof $class) {
                return new Condition([$column => ['in' => $this->getValues($criterion)]]);
            }
        }

        if ($criterion instanceof Criterion\DateMetadata) {
            $comparison = $this->compare($criterion->operator, $criterion->value);
            if ($criterion->target === Criterion\DateMetadata::TRASHED) {
                return new Condition([], ['trashed' => $comparison]);
            }

            return new Condition([
                $criterion->target === Criterion\DateMetadata::MODIFIED ? 'modified' : 'published' => $comparison,
            ]);
        }
        if ($criterion instanceof Criterion\LanguageCode) {
            return new Condition(['language_mask' => [
                'bits' => $this->languageMaskGenerator->generateLanguageMaskFromLanguageCodes(
                    $this->getValues($criterion),
                    $criterion->matchAlwaysAvailable
                ),
            ]]);
        }
        if ($criterion instanceof Criterion\SectionIdentifier) {
            return new Condition(['section_id' => ['in' => $context->getStorage()->findColumn(
                SectionGateway::CONTENT_SECTION_TABLE,
                'id',
                ['identifier' => ['in' => $this->getValues($criterion)]]
            )]]);
        }
        if ($criterion instanceof Criterion\ObjectStateId) {
            return $this->getStateCondition($this->getValues($criterion), $context);
        }
        if ($criterion instanceof Criterion\ObjectStateIdentifier) {
            return $this->getStateCondition($this->findStates($criterion, $context), $context);
        }
        if ($criterion instanceof Criterion\ContentName) {
            return $this->getNameCondition($criterion, $context);
        }

        $typeIds = $this->findTypes($criterion, $context);

        return $typeIds === null ? null : new Condition(['content_type_id' => ['in' => $typeIds]]);
    }

    /**
     * @return int[]|null null for a criterion that is not about the type
     */
    private function findTypes(
        Criterion $criterion,
        Context $context
    ): ?array {
        if ($criterion instanceof Criterion\ContentTypeGroupId) {
            return $context->getStorage()->findColumn(
                ContentTypeGateway::CONTENT_TYPE_TO_GROUP_ASSIGNMENT_TABLE,
                'content_type_id',
                ['group_id' => ['in' => $this->getValues($criterion)]]
            );
        }
        if ($criterion instanceof Criterion\ContentTypeIdentifier) {
            return $context->getStorage()->findColumn(
                ContentTypeGateway::CONTENT_TYPE_TABLE,
                'id',
                ['identifier' => ['in' => $this->getValues($criterion)], 'status' => 0]
            );
        }
        if ($criterion instanceof Criterion\IsContainer) {
            return $context->getStorage()->findColumn(
                ContentTypeGateway::CONTENT_TYPE_TABLE,
                'id',
                ['is_container' => (int)$this->getValues($criterion)[0], 'status' => 0]
            );
        }

        return null;
    }

    /**
     * @return int[]
     */
    private function findStates(
        Criterion\ObjectStateIdentifier $criterion,
        Context $context
    ): array {
        $filter = ['identifier' => ['in' => $this->getValues($criterion)]];
        if ($criterion->target !== null) {
            $filter['group_id'] = ['in' => $context->getStorage()->findColumn(
                ObjectStateGateway::OBJECT_STATE_GROUP_TABLE,
                'id',
                ['identifier' => ['in' => array_values((array)$criterion->target)]]
            )];
        }

        return $context->getStorage()->findColumn(ObjectStateGateway::OBJECT_STATE_TABLE, 'id', $filter);
    }

    /**
     * @param int[] $stateIds
     */
    private function getStateCondition(
        array $stateIds,
        Context $context
    ): Condition {
        return Condition::contentIn($context->findIds(
            ObjectStateGateway::OBJECT_STATE_LINK_TABLE,
            'contentobject_id',
            ['contentobject_state_id' => ['in' => $stateIds]],
            'contentobject_id'
        ));
    }

    private function getNameCondition(
        Criterion\ContentName $criterion,
        Context $context
    ): Condition {
        $names = $context->findRows(
            ContentGateway::CONTENT_NAME_TABLE,
            ['contentobject_id', 'content_version'],
            ['name' => ['likeText' => explode('*', (string)$this->getValues($criterion)[0])]],
            'contentobject_id'
        );
        if ($names === null) {
            return Condition::unknown();
        }
        $currentVersions = array_column($context->getStorage()->findColumns(
            ContentGateway::CONTENT_ITEM_TABLE,
            ['id', 'current_version'],
            ['id' => ['ids' => array_values(array_unique(array_column($names, 'contentobject_id')))]]
        ), 'current_version', 'id');

        $ids = [];
        foreach ($names as $name) {
            if (($currentVersions[$name['contentobject_id']] ?? null) === $name['content_version']) {
                $ids[$name['contentobject_id']] = $name['contentobject_id'];
            }
        }

        return Condition::contentIn(array_values($ids));
    }
}
