<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler;

use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\Operator;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Core\FieldType\User\UserStorage\Gateway\DoctrineStorage as UserStorage;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;
use Ibexa\Core\Persistence\Legacy\User\Gateway as UserGateway;
use Ibexa\Core\Persistence\TransformationProcessor;
use RuntimeException;

/**
 * Criteria about users, and about the users who own or changed a content.
 *
 * @internal
 */
final class UserHandler extends BaseHandler
{
    /** @var \Ibexa\Core\Persistence\TransformationProcessor */
    private $transformationProcessor;

    public function __construct(TransformationProcessor $transformationProcessor)
    {
        $this->transformationProcessor = $transformationProcessor;
    }

    public function getCondition(
        CriterionInterface $criterion,
        Context $context
    ): ?Condition {
        if ($criterion instanceof Criterion\UserMetadata) {
            return $this->getMetadataCondition($criterion, $context);
        }
        if ($criterion instanceof Criterion\UserId) {
            return $this->getUserCondition(['contentobject_id' => ['in' => $this->getValues($criterion)]], $context);
        }
        if ($criterion instanceof Criterion\UserLogin) {
            return $this->getUserCondition($this->getTextFilter('login', $criterion), $context);
        }
        if ($criterion instanceof Criterion\UserEmail) {
            return $this->getUserCondition($this->getTextFilter('email', $criterion), $context);
        }
        if ($criterion instanceof Criterion\IsUserBased) {
            $userIds = $context->findIds(UserGateway::USER_TABLE, 'contentobject_id', [], 'contentobject_id');
            if ($userIds === null || $this->getValues($criterion)[0]) {
                return Condition::contentIn($userIds);
            }

            return new Condition(['nor' => [['id' => ['ids' => $userIds]]]]);
        }
        if ($criterion instanceof Criterion\IsUserEnabled) {
            $userIds = $context->findIds(
                UserStorage::USER_SETTING_TABLE,
                'user_id',
                ['is_enabled' => (int)$this->getValues($criterion)[0]],
                'user_id'
            );

            return $userIds === null
                ? Condition::unknown()
                : $this->getUserCondition(['contentobject_id' => ['ids' => $userIds]], $context);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function getUserCondition(
        array $filter,
        Context $context
    ): Condition {
        return Condition::contentIn(
            $context->findIds(UserGateway::USER_TABLE, 'contentobject_id', $filter, 'contentobject_id')
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getTextFilter(
        string $column,
        Criterion $criterion
    ): array {
        if ($criterion->operator === Operator::LIKE) {
            $text = $this->transformationProcessor->transformByGroup(
                (string)$this->getValues($criterion)[0],
                'lowercase'
            );

            return [$column => ['likeText' => explode('*', $text)]];
        }

        $filters = [];
        foreach ($this->getValues($criterion) as $text) {
            $filters[] = [$column => ['sameText' => $text]];
        }

        return ['or' => $filters];
    }

    private function getMetadataCondition(
        Criterion\UserMetadata $criterion,
        Context $context
    ): Condition {
        $values = $this->getValues($criterion);
        switch ($criterion->target) {
            case Criterion\UserMetadata::OWNER:
                return new Condition(['owner_id' => ['in' => $values]]);
            case Criterion\UserMetadata::MODIFIER:
                return Condition::contentIn($context->findIds(
                    ContentGateway::CONTENT_VERSION_TABLE,
                    'contentobject_id',
                    ['creator_id' => ['in' => $values], 'status' => VersionInfo::STATUS_PUBLISHED],
                    'contentobject_id'
                ));
            case Criterion\UserMetadata::GROUP:
                return new Condition(['owner_id' => ['in' => $this->findMembers($values, $context)]]);
            default:
                throw new RuntimeException("Invalid target Criterion: '" . $criterion->target . "'");
        }
    }

    /**
     * @param array<int, mixed> $groupIds
     *
     * @return int[]
     */
    private function findMembers(
        array $groupIds,
        Context $context
    ): array {
        $groups = $context->getStorage()->findColumns(
            LocationGateway::CONTENT_TREE_TABLE,
            ['node_id', 'path_string'],
            ['contentobject_id' => ['in' => $groupIds]]
        );
        if ($context->getTarget()->isFiltering()) {
            $filter = ['parent_node_id' => ['ids' => array_column($groups, 'node_id')]];
        } else {
            $filter = ['or' => []];
            foreach ($groups as $group) {
                $filter['or'][] = ['path_string' => ['prefix' => $group['path_string']]];
            }
        }

        return array_values(array_unique(
            $context->getStorage()->findColumn(LocationGateway::CONTENT_TREE_TABLE, 'contentobject_id', $filter)
        ));
    }
}
