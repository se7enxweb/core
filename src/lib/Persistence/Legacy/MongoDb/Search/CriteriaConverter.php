<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Repository\Exceptions\NotImplementedException;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;

/**
 * @internal
 */
final class CriteriaConverter
{
    public const HANDLER_TAG = 'ibexa.mongodb.search.criterion_handler';

    /** @var iterable<\Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler> */
    private $handlers;

    /** @var \Ibexa\Core\Persistence\Legacy\MongoDb\Search\SqlHandlers */
    private $sqlHandlers;

    /**
     * @param iterable<\Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler> $handlers
     */
    public function __construct(
        iterable $handlers,
        ?SqlHandlers $sqlHandlers = null
    ) {
        $this->handlers = $handlers;
        $this->sqlHandlers = $sqlHandlers ?? new SqlHandlers();
    }

    public function getCondition(
        CriterionInterface $criterion,
        Context $context
    ): Condition {
        if (!$context->getTarget()->accepts($criterion)) {
            throw new NotImplementedException('No visitor available for: ' . get_class($criterion));
        }
        if ($criterion instanceof Criterion\MatchAll) {
            return new Condition();
        }
        if ($criterion instanceof Criterion\MatchNone) {
            return Condition::none();
        }
        if ($criterion instanceof Criterion\CompositeCriterion) {
            return $this->getCondition($criterion->criteria, $context);
        }
        if ($criterion instanceof Criterion\LogicalOperator) {
            $conditions = [];
            foreach ($criterion->criteria as $part) {
                $conditions[] = $this->getCondition($part, $context);
            }
            if ($criterion instanceof Criterion\LogicalAnd) {
                return $this->matchAll($conditions);
            }
            if ($criterion instanceof Criterion\LogicalOr) {
                return $this->matchAny($conditions, $context);
            }
            if ($criterion instanceof Criterion\LogicalNot) {
                return $this->negate($conditions[0], $context);
            }
        }
        $sqlHandler = $this->sqlHandlers->findForCriterion($criterion, $context->getTarget()->isFiltering());
        foreach ($this->handlers as $handler) {
            if ($sqlHandler !== null && SqlHandlers::isFromCore(get_class($handler))) {
                // Core would answer with something else than the handler written for SQL
                continue;
            }
            $condition = $handler->getCondition($criterion, $context);
            if ($condition !== null) {
                return $condition;
            }
        }

        throw MissingHandlerException::create(
            get_class($criterion),
            CriterionHandler::class,
            self::HANDLER_TAG,
            $sqlHandler
        );
    }

    /**
     * @param \Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition[] $conditions
     */
    public function matchAll(array $conditions): Condition
    {
        $content = $location = [];
        $isExact = true;
        foreach ($conditions as $condition) {
            if ($condition->getContent() !== []) {
                $content[] = $condition->getContent();
            }
            if ($condition->getLocation() !== []) {
                $location[] = $condition->getLocation();
            }
            $isExact = $isExact && $condition->isExact();
        }

        return new Condition($this->join($content), $this->join($location), $isExact);
    }

    /**
     * What is asked of the content becomes a list of ids, so only something about the location is left.
     */
    public function toLocation(
        Condition $condition,
        Context $context
    ): Condition {
        if ($condition->getContent() === []) {
            return $condition;
        }
        $ids = $context->findIds(ContentGateway::CONTENT_ITEM_TABLE, 'id', $condition->getContent(), 'id');
        if ($ids === null) {
            return new Condition([], $condition->getLocation(), false);
        }

        return new Condition(
            [],
            $this->join(array_values(array_filter([
                $condition->getLocation(),
                ['contentobject_id' => ['ids' => $ids]],
            ]))),
            $condition->isExact()
        );
    }

    /**
     * @param \Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition[] $conditions
     */
    private function matchAny(
        array $conditions,
        Context $context
    ): Condition {
        $hasContent = $hasLocation = false;
        foreach ($conditions as $condition) {
            $hasContent = $hasContent || $condition->getContent() !== [];
            $hasLocation = $hasLocation || $condition->getLocation() !== [];
        }

        $filters = [];
        $isExact = true;
        foreach ($conditions as $condition) {
            if ($hasContent && $hasLocation) {
                $condition = $this->toLocation($condition, $context);
            }
            $filters[] = $hasLocation ? $condition->getLocation() : $condition->getContent();
            $isExact = $isExact && $condition->isExact();
        }
        if (in_array([], $filters, true)) {
            // One of them lets everything through
            return new Condition([], [], $isExact);
        }

        return $hasLocation
            ? new Condition([], ['or' => $filters], $isExact)
            : new Condition(['or' => $filters], [], $isExact);
    }

    private function negate(
        Condition $condition,
        Context $context
    ): Condition {
        if ($condition->isExact() && $condition->getContent() !== [] && $condition->getLocation() !== []) {
            $condition = $this->toLocation($condition, $context);
        }
        if (!$condition->isExact()) {
            // It lets too much through, so the opposite would let too little through
            return Condition::unknown();
        }

        return $condition->getLocation() !== []
            ? new Condition([], ['nor' => [$condition->getLocation()]])
            : new Condition(['nor' => [$condition->getContent()]]);
    }

    /**
     * @param array<int, array<string, mixed>> $filters
     *
     * @return array<string, mixed>
     */
    private function join(array $filters): array
    {
        return count($filters) > 1 ? ['and' => $filters] : $filters[0] ?? [];
    }
}
