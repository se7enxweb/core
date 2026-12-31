<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\Content\ObjectState;
use Ibexa\Contracts\Core\Persistence\Content\ObjectState\Group;
use Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway\MongoDb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class ObjectStateGatewayTest extends BaseGatewayComparisonTestCase
{
    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $sql = new DoctrineDatabase($this->getDatabaseConnection(), $this->getLanguageMaskGenerator());
        $mongoDb = new MongoDb($this->storage, $this->getLanguageMaskGenerator());

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            [
                Gateway::OBJECT_STATE_TABLE,
                Gateway::OBJECT_STATE_LANGUAGE_TABLE,
                Gateway::OBJECT_STATE_GROUP_TABLE,
                Gateway::OBJECT_STATE_GROUP_LANGUAGE_TABLE,
                Gateway::OBJECT_STATE_LINK_TABLE,
            ]
        );
    }

    public function testLockGroupHasTheNameOfExponential(): void
    {
        $stored = $this->storage->getConnection()->findOne('ezcobj_state_group', ['id' => 2]);

        self::assertSame('ez_lock', $stored['identifier'] ?? null);
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'load state' => [static fn (Gateway $g): array => $g->loadObjectStateData(1)];
        yield 'load state by identifier' => [
            static fn (Gateway $g): array => $g->loadObjectStateDataByIdentifier('locked', 2),
        ];
        yield 'load state of another group' => [
            static fn (Gateway $g): array => $g->loadObjectStateDataByIdentifier('locked', 3),
        ];
        yield 'states in their order' => [static function (Gateway $g): string {
            $g->updateObjectStatePriority(1, 5);

            return json_encode(array_map(
                static fn (array $rows): mixed => $rows[0]['ibexa_object_state_id'],
                $g->loadObjectStateListData(2)
            ), JSON_THROW_ON_ERROR);
        }];
        yield 'load group' => [static fn (Gateway $g): array => $g->loadObjectStateGroupData(2)];
        yield 'load group by identifier' => [
            static fn (Gateway $g): array => $g->loadObjectStateGroupDataByIdentifier('ibexa_lock'),
        ];
        yield 'list of groups' => [static function (Gateway $g): array {
            $g->insertObjectStateGroup(self::createGroup());

            return [
                $g->loadObjectStateGroupListData(0, -1),
                $g->loadObjectStateGroupListData(0, 1),
                $g->loadObjectStateGroupListData(1, 10),
            ];
        }];
        yield 'groups in pages' => [static function (Gateway $g): array {
            $g->insertObjectStateGroup(self::createGroup());
            $group = self::createGroup();
            $group->identifier = 'archive';
            $g->insertObjectStateGroup($group);

            return [
                $g->loadObjectStateGroupListData(0, 2),
                $g->loadObjectStateGroupListData(1, 1),
                $g->loadObjectStateGroupListData(2, 2),
                $g->loadObjectStateGroupListData(3, 2),
            ];
        }];
        yield 'insert state' => [static function (Gateway $g): string {
            $state = self::createState();
            $g->insertObjectState($state, 2);

            return $state->id . ' ' . $state->groupId . ' ' . $state->priority;
        }];
        yield 'first state of a group' => [static function (Gateway $g): string {
            $group = self::createGroup();
            $g->insertObjectStateGroup($group);
            $state = self::createState();
            $g->insertObjectState($state, $group->id);

            return $group->id . ' ' . $state->id . ' ' . $state->priority . ' ' . $g->getContentCount($state->id);
        }];
        yield 'update state' => [static function (Gateway $g): void {
            $state = self::createState();
            $state->id = 1;
            $g->updateObjectState($state);
        }];
        yield 'update group' => [static function (Gateway $g): void {
            $group = self::createGroup();
            $group->id = 2;
            $g->updateObjectStateGroup($group);
        }];
        yield 'delete state' => [static function (Gateway $g): void {
            $g->updateObjectStateLinks(1, 2);
            $g->deleteObjectState(1);
        }];
        yield 'delete links' => [static function (Gateway $g): void {
            $g->deleteObjectStateLinks(1);
        }];
        yield 'delete group' => [static function (Gateway $g): void {
            $g->deleteObjectStateGroup(2);
        }];
        yield 'set state' => [static function (Gateway $g): array {
            $g->setContentState(10, 2, 2);
            $g->setContentState(11, 2, 1);
            $g->setContentState(4711, 2, 2);

            return [$g->loadObjectStateDataForContent(10, 2), $g->getContentCount(1), $g->getContentCount(2)];
        }];
        yield 'state of content, not there' => [
            static fn (Gateway $g): array => $g->loadObjectStateDataForContent(4712, 2),
        ];
        yield 'language that is not there' => [static function (Gateway $g): void {
            $state = self::createState();
            $state->defaultLanguage = 'xxx-XX';
            $g->insertObjectState($state, 2);
        }];
    }

    private static function createState(): ObjectState
    {
        $state = new ObjectState();
        $state->identifier = 'review';
        $state->defaultLanguage = 'eng-US';
        $state->languageCodes = ['eng-US', 'eng-GB'];
        $state->name = ['eng-US' => 'Review', 'eng-GB' => 'In review'];
        $state->description = ['eng-US' => '', 'eng-GB' => 'Somebody reads it'];

        return $state;
    }

    private static function createGroup(): Group
    {
        $group = new Group();
        $group->identifier = 'workflow';
        $group->defaultLanguage = 'eng-US';
        $group->languageCodes = ['eng-US', 'eng-GB'];
        $group->name = ['eng-US' => 'Workflow', 'eng-GB' => 'Work'];
        $group->description = ['eng-US' => '', 'eng-GB' => 'Steps'];

        return $group;
    }
}
