<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\Content\Type;
use Ibexa\Contracts\Core\Persistence\Content\Type\CriterionHandlerInterface;
use Ibexa\Contracts\Core\Persistence\Content\Type\FieldDefinition;
use Ibexa\Contracts\Core\Persistence\Content\Type\Group;
use Ibexa\Contracts\Core\Persistence\Content\Type\Group\UpdateStruct as GroupUpdateStruct;
use Ibexa\Contracts\Core\Repository\Values\ContentType\Query\ContentTypeQuery;
use Ibexa\Contracts\Core\Repository\Values\ContentType\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\ContentType\Query\CriterionInterface;
use Ibexa\Contracts\Core\Repository\Values\ContentType\Query\SortClause;
use Ibexa\Core\Persistence\Legacy\Content\MultilingualStorageFieldDefinition;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldDefinition;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway\CriterionHandler;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway\CriterionVisitor\CriterionVisitor;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway\MongoDb;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class ContentTypeGatewayTest extends BaseGatewayComparisonTestCase
{
    private const array TABLES = [
        Gateway::CONTENT_TYPE_TABLE,
        Gateway::CONTENT_TYPE_NAME_TABLE,
        Gateway::CONTENT_TYPE_GROUP_TABLE,
        Gateway::CONTENT_TYPE_TO_GROUP_ASSIGNMENT_TABLE,
        Gateway::FIELD_DEFINITION_TABLE,
        Gateway::MULTILINGUAL_FIELD_DEFINITION_TABLE,
    ];

    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $connection = $this->getDatabaseConnection();
        /** @var iterable<CriterionHandlerInterface<CriterionInterface>> $criterionHandlers */
        $criterionHandlers = [
            new CriterionHandler\ContainsFieldDefinitionId($connection),
            new CriterionHandler\ContentTypeGroupId($connection),
            new CriterionHandler\ContentTypeGroupName($connection),
            new CriterionHandler\ContentTypeId(),
            new CriterionHandler\ContentTypeIdentifier(),
            new CriterionHandler\IsSystem($connection),
            new CriterionHandler\LogicalAnd(),
            new CriterionHandler\LogicalNot(),
            new CriterionHandler\LogicalOr(),
        ];
        $sql = new DoctrineDatabase(
            $connection,
            $this->getSharedGateway(),
            $this->getLanguageMaskGenerator(),
            new CriterionVisitor($criterionHandlers),
            new ExponentialNames()
        );
        $mongoDb = new MongoDb($this->storage, $this->getLanguageMaskGenerator());

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            self::TABLES
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'groups' => [static fn (Gateway $g): array => [
            $g->loadAllGroupsData(),
            $g->loadGroupData([1, 2, 4711]),
            $g->loadGroupDataByIdentifier('Users'),
            [$g->countTypesInGroup(1), $g->countGroupsForType(4, 0), $g->countTypes(), $g->countInstancesOfType(4)],
        ]];
        yield 'write groups' => [static function (Gateway $g): array {
            $group = new Group([
                'identifier' => 'New', 'created' => 1, 'modified' => 2, 'creatorId' => 14, 'modifierId' => 10,
            ]);
            $id = $g->insertGroup($group);
            $group->isSystem = true;
            $g->insertGroup($group);
            $g->deleteGroup(1);
            $g->updateGroup(new GroupUpdateStruct([
                'id' => $id, 'identifier' => 'Changed', 'modified' => 3, 'modifierId' => 14, 'isSystem' => false,
            ]));

            return [$id, $g->loadAllGroupsData()];
        }];
        yield 'load types' => [static fn (Gateway $g): array => [
            $g->loadTypeData(4, 0),
            $g->loadTypeData(4, 1),
            $g->loadTypeDataByIdentifier('folder', 0),
            $g->loadTypeDataByRemoteId('a3d405b81be900468eb153d774f4f0d2', 0),
            $g->loadTypesListData([1, 3, 4]),
            $g->loadTypesDataByFieldDefinitionIdentifier('ibexa_user'),
        ]];
        yield 'types of a group in their order' => [static fn (Gateway $g): string => json_encode(
            self::getOrderedIds($g->loadTypesDataForGroup(1, 0)),
            JSON_THROW_ON_ERROR
        )];
        yield 'fields in their order' => [static fn (Gateway $g): string => json_encode(
            array_column($g->loadTypeData(4, 0), 'content_type_field_definition_id'),
            JSON_THROW_ON_ERROR
        )];
        yield 'searchable fields' => [static fn (Gateway $g): array => $g->getSearchableFieldMapData()];
        yield 'new type' => [static fn (Gateway $g): array => self::createType($g)];
        yield 'type with an id' => [static function (Gateway $g): array {
            $type = self::getType();
            $type->status = Type::STATUS_DRAFT;

            return [$g->insertType($type, 4), $g->loadTypeData(4, 1), $g->insertType($type)];
        }];
        yield 'publish' => [static function (Gateway $g): array {
            [$typeId] = self::createType($g);
            $g->publishTypeAndFields($typeId, Type::STATUS_DRAFT, Type::STATUS_DEFINED);

            return $g->loadTypeData($typeId, Type::STATUS_DEFINED);
        }];
        yield 'update type' => [static function (Gateway $g): void {
            $g->updateType(4, 0, self::getType());
        }];
        yield 'names without the always available language' => [static function (Gateway $g): array {
            $type = self::getType();
            $type->name = ['eng-US' => 'Recipe', 'eng-GB' => 'Receipt'];
            $typeId = $g->insertType($type);
            $field = self::getField();
            $field->mainLanguageCode = 'eng-US';
            $g->insertFieldDefinition($typeId, Type::STATUS_DEFINED, $field, self::getStorageField());
            $g->updateType(4, 0, $type);

            return $g->loadTypeData($typeId, Type::STATUS_DEFINED);
        }];
        yield 'update field' => [static function (Gateway $g): array {
            [, $fieldId] = self::createType($g);
            $field = self::getField();
            $field->id = $fieldId;
            $field->identifier = 'changed';
            $storage = self::getStorageField();
            $storage->multilingualData[] = self::getTranslation(8);
            $g->updateFieldDefinition(4711, Type::STATUS_DRAFT, $field, $storage);
            $g->removeFieldDefinitionTranslation($fieldId, 'eng-US', Type::STATUS_DRAFT);

            return $g->loadFieldDefinition($fieldId, Type::STATUS_DRAFT);
        }];
        yield 'load field' => [static fn (Gateway $g): array => [
            $g->loadFieldDefinition(8, 0),
            $g->loadFieldDefinition(4711, 0),
        ]];
        yield 'delete field' => [static function (Gateway $g): void {
            [$typeId, $fieldId] = self::createType($g);
            $g->deleteFieldDefinition($typeId, Type::STATUS_DRAFT, $fieldId);
        }];
        yield 'delete type' => [static function (Gateway $g): void {
            [$typeId] = self::createType($g);
            $g->delete($typeId, Type::STATUS_DRAFT);
            $g->delete(4, 0);
        }];
        yield 'assign groups' => [static function (Gateway $g): void {
            $g->insertGroupAssignment(3, 4, 0);
            $g->deleteGroupAssignment(2, 4, 0);
        }];
        yield 'assign a group that is not there' => [
            static function (Gateway $g): void {
                $g->insertGroupAssignment(4711, 4, 0);
            },
        ];
        yield 'drafts of a user' => [static function (Gateway $g): void {
            self::createType($g);
            $g->removeByUserAndStatus(14, Type::STATUS_DRAFT);
        }];

        foreach (self::getQueries() as $name => $query) {
            yield 'find ' . $name => [static function (Gateway $g) use ($query): array {
                $found = $g->findContentTypes(clone $query, ['eng-US', 'eng-GB']);

                return [
                    'count' => $found['count'],
                    'order' => json_encode(self::getOrderedIds($found['items']), JSON_THROW_ON_ERROR),
                    'rows' => array_values(array_unique(array_map('serialize', $found['items']))),
                ];
            }];
        }
    }

    /**
     * @return iterable<string, ContentTypeQuery>
     */
    private static function getQueries(): iterable
    {
        $byId = [new SortClause\Id()];

        yield 'all' => new ContentTypeQuery(null, $byId, 0, 100);
        yield 'a page, backwards' => new ContentTypeQuery(
            null,
            [new SortClause\Identifier(SortClause::SORT_DESC)],
            3,
            5
        );
        yield 'by name' => new ContentTypeQuery(
            new Criterion\ContentTypeId([1, 3, 4]),
            [new SortClause\Name(), new SortClause\Id()]
        );
        yield 'criterion of a project' => new ContentTypeQuery(new class() implements CriterionInterface {});
        yield 'by identifier' => new ContentTypeQuery(new Criterion\ContentTypeIdentifier(['user', 'folder']), $byId);
        yield 'by group' => new ContentTypeQuery(new Criterion\ContentTypeGroupId(2), $byId);
        yield 'by name of the group' => new ContentTypeQuery(new Criterion\ContentTypeGroupName('USERS'), $byId);
        yield 'system' => new ContentTypeQuery(new Criterion\IsSystem(false), $byId, 0, 100);
        yield 'by field' => new ContentTypeQuery(new Criterion\ContainsFieldDefinitionId([8, 4]), $byId);
        yield 'nothing' => new ContentTypeQuery(new Criterion\ContentTypeId(4711), $byId);
        yield 'combined' => new ContentTypeQuery(
            new Criterion\LogicalOr([
                new Criterion\ContentTypeId(1),
                new Criterion\LogicalAnd([
                    new Criterion\ContentTypeGroupId([2]),
                    new Criterion\LogicalNot([new Criterion\ContentTypeIdentifier('user')]),
                ]),
            ]),
            $byId
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, mixed>
     */
    private static function getOrderedIds(array $rows): array
    {
        return array_values(array_unique(array_column($rows, 'content_type_id')));
    }

    /**
     * @return array{int, int}
     */
    private static function createType(Gateway $gateway): array
    {
        $type = self::getType();
        $type->status = Type::STATUS_DRAFT;
        $typeId = $gateway->insertType($type);
        $gateway->insertGroupAssignment(1, $typeId, Type::STATUS_DRAFT);

        return [
            $typeId,
            $gateway->insertFieldDefinition($typeId, Type::STATUS_DRAFT, self::getField(), self::getStorageField()),
        ];
    }

    private static function getType(): Type
    {
        return new Type([
            'status' => Type::STATUS_DEFINED,
            'name' => ['always-available' => 'eng-US', 'eng-US' => 'Recipe', 'eng-GB' => 'Receipt'],
            'description' => ['eng-US' => 'With ingredients'],
            'identifier' => 'recipe',
            'created' => 1700000000,
            'modified' => 1700000001,
            'creatorId' => 14,
            'modifierId' => 14,
            'remoteId' => '12345678',
            'urlAliasSchema' => '',
            'nameSchema' => '<title>',
            'isContainer' => true,
            'initialLanguageId' => 2,
            'sortField' => 1,
            'sortOrder' => 1,
            'defaultAlwaysAvailable' => true,
            'languageCodes' => ['eng-US', 'eng-GB'],
        ]);
    }

    private static function getField(): FieldDefinition
    {
        return new FieldDefinition([
            'name' => ['eng-US' => 'Title'],
            'description' => ['eng-US' => ''],
            'identifier' => 'title',
            'fieldGroup' => 'content',
            'position' => 4,
            'fieldType' => 'ibexa_string',
            'isTranslatable' => true,
            'isRequired' => true,
            'isInfoCollector' => false,
            'isSearchable' => true,
            'isThumbnail' => false,
        ]);
    }

    private static function getStorageField(): StorageFieldDefinition
    {
        return new StorageFieldDefinition([
            'dataFloat1' => 0.5,
            'dataInt1' => 255,
            'dataInt2' => 0,
            'dataText1' => '2024',
            'dataText2' => null,
            'serializedDataText' => ['eng-US' => 'Default'],
            'multilingualData' => [self::getTranslation(2), self::getTranslation(4)],
        ]);
    }

    private static function getTranslation(int $languageId): MultilingualStorageFieldDefinition
    {
        $translation = new MultilingualStorageFieldDefinition();
        $translation->name = 'Title ' . $languageId;
        $translation->description = '';
        $translation->dataText = 'text';
        $translation->dataJson = '{"a":1}';
        $translation->languageId = $languageId;

        return $translation;
    }
}
