<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Closure;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\User\Policy;
use Ibexa\Contracts\Core\Persistence\User\Role;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Core\FieldType\Keyword\KeywordStorage\Gateway\MongoDbStorage as MongoDbKeywordStorage;
use Ibexa\Core\FieldType\User\UserStorage\Gateway\MongoDbStorage as MongoDbUserStorage;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\MongoDbRelationListConverter;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Gateway\MongoDb as MongoDbContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway as ExtraLanguageGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway\MongoDb as MongoDbExtraLanguageGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway\MongoDb as MongoDbLocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway as ObjectStateGateway;
use Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway\MongoDb as MongoDbObjectStateGateway;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldValue;
use Ibexa\Core\Persistence\Legacy\Filter\Gateway\Content\MongoDb as MongoDbContentFilter;
use Ibexa\Core\Persistence\Legacy\Filter\Gateway\Location\MongoDb as MongoDbLocationFilter;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriteriaConverter;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler\ContentHandler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Finder;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseConverter;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Target;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\User\Gateway as UserGateway;
use Ibexa\Core\Persistence\Legacy\User\Gateway\MongoDb as MongoDbUserGateway;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway as RoleGateway;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway\MongoDb as MongoDbRoleGateway;
use Ibexa\Core\Persistence\Legacy\User\Role\LimitationHandler\MongoDbObjectStateHandler;
use Ibexa\Tests\Core\Persistence\Legacy\Content\LanguageHandlerMock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

use function MongoDB\Driver\Monitoring\addSubscriber;
use function MongoDB\Driver\Monitoring\removeSubscriber;

/**
 * Another program stores a change in one transaction while something is read in several steps. The answer has to be the
 * one from before or the one from after the change, wherever it falls.
 */
#[CoversClass(Storage::class)]
final class ReadAtOnceTest extends BaseGatewayComparisonTestCase
{
    /**
     * @param Closure(Storage): mixed $read
     * @param Closure(Storage): void $change
     * @param Closure(Storage): void|null $prepare
     */
    #[DataProvider('provideReads')]
    public function testAnswerIsEntirelyOldOrEntirelyNew(
        Closure $read,
        Closure $change,
        ?Closure $prepare = null
    ): void {
        self::assertSame([], $this->findMixedAnswers($read, $change, $prepare));
    }

    /**
     * The same change between two reads that nobody holds together. Shows that this test can see a mixed answer.
     */
    public function testReadsOnTheirOwnGiveAMixedAnswer(): void
    {
        self::assertSame([2], $this->findMixedAnswers(
            static fn (Storage $storage): array => [
                $storage->count(RoleGateway::POLICY_TABLE, ['id' => 328]),
                $storage->count(RoleGateway::POLICY_LIMITATION_TABLE, ['policy_id' => 328]),
            ],
            static function (Storage $storage): void {
                (new MongoDbRoleGateway($storage))->removePolicy(328);
            },
            null
        ));
    }

    /**
     * @return iterable<string, array{0: Closure, 1: Closure, 2?: Closure}>
     */
    public static function provideReads(): iterable
    {
        yield 'a policy with its limitations is removed' => [
            static fn (Storage $storage): array => (new MongoDbRoleGateway($storage))->loadRoles(),
            static function (Storage $storage): void {
                (new MongoDbRoleGateway($storage))->removePolicy(328);
            },
        ];
        yield 'the draft of a role is published' => [
            static fn (Storage $storage): array => (new MongoDbRoleGateway($storage))->loadRole(1),
            self::publishDraft(...),
            self::createDraft(...),
        ];
        yield 'the draft of an assigned role is published' => [
            static fn (Storage $storage): array => (new MongoDbRoleGateway($storage))->loadPoliciesByUserId(10),
            self::publishDraft(...),
            self::createDraft(...),
        ];
        yield 'a user leaves a group that gets a role, policies' => [
            static fn (Storage $storage): array => (new MongoDbRoleGateway($storage))->loadPoliciesByUserId(10),
            self::leaveGroup(...),
        ];
        yield 'a user leaves a group that gets a role, assignments' => [
            static fn (Storage $storage): array => (new MongoDbRoleGateway($storage))
                ->loadRoleAssignmentsByGroupId(10, true),
            self::leaveGroup(...),
        ];
        yield 'a user gets a new password and is enabled' => [
            static fn (Storage $storage): array => (new MongoDbUserGateway($storage))->load(14),
            static function (Storage $storage): void {
                $storage->update(UserGateway::USER_TABLE, ['contentobject_id' => 14], ['password_hash' => 'new']);
                $storage->update('ibexa_user_setting', ['user_id' => 14], ['is_enabled' => 1]);
            },
            static function (Storage $storage): void {
                $storage->update(
                    'ibexa_user_setting',
                    ['user_id' => 14],
                    ['is_enabled' => 0]
                );
            },
        ];
        yield 'content gets a new state' => [
            static fn (Storage $storage): array => (new MongoDbObjectStateGateway(
                $storage,
                self::createMaskGenerator()
            ))->loadObjectStateDataForContent(14, 2),
            static function (Storage $storage): void {
                $stateId = $storage->insert(ObjectStateGateway::OBJECT_STATE_TABLE, [
                    'default_language_id' => 2,
                    'group_id' => 2,
                    'identifier' => 'secret',
                    'language_mask' => 3,
                    'priority' => 2,
                ]);
                $storage->insert(ObjectStateGateway::OBJECT_STATE_LANGUAGE_TABLE, [
                    'contentobject_state_id' => $stateId,
                    'description' => '',
                    'language_id' => 3,
                    'name' => 'Secret',
                ]);
                $storage->update(
                    ObjectStateGateway::OBJECT_STATE_LINK_TABLE,
                    ['contentobject_id' => 14],
                    ['contentobject_state_id' => $stateId]
                );
            },
        ];
        // Allowed are state 1 and section 1. Before the change the section is another one, after it the state
        $allowed = new Criterion\LogicalAnd([new Criterion\ObjectStateId(1), new Criterion\SectionId(1)]);
        $changeBoth = static function (Storage $storage): void {
            $storage->update(ContentGateway::CONTENT_ITEM_TABLE, ['id' => 14], ['section_id' => 1]);
            $storage->update(
                ObjectStateGateway::OBJECT_STATE_LINK_TABLE,
                ['contentobject_id' => 14],
                ['contentobject_state_id' => 2]
            );
        };
        foreach (['content' => Target::content(), 'locations' => Target::location()] as $name => $target) {
            foreach ([2000, 1] as $few) {
                yield "$name change section and state, $few are few" => [
                    static fn (Storage $storage): array => self::createFinder($storage, $few)
                        ->find($target, $allowed, new Condition(), [], 0, 100),
                    $changeBoth,
                ];
                yield "$name change section and state, count, $few are few" => [
                    static fn (Storage $storage): int => self::createFinder($storage, $few)
                        ->count($target, $allowed, new Condition()),
                    $changeBoth,
                ];
            }
        }
        yield 'content is renamed and moved to another section, filter of locations' => [
            static fn (Storage $storage): array => iterator_to_array(
                (new MongoDbLocationFilter($storage, self::createFinder($storage)))
                    ->find(new Criterion\SectionId(2), [], 100, 0),
                false
            ),
            static function (Storage $storage): void {
                $storage->update(
                    ContentGateway::CONTENT_ITEM_TABLE,
                    ['id' => 14],
                    ['name' => 'Secret', 'section_id' => 1]
                );
            },
        ];
        yield 'another version is published, filter of contents' => [
            static fn (Storage $storage): array => iterator_to_array(
                (new MongoDbContentFilter($storage, self::createFinder($storage)))
                    ->find(new Criterion\SectionId(2), [], 100, 0),
                false
            ),
            static function (Storage $storage): void {
                $published = ['contentobject_id' => 14, 'version' => 4];
                $version = $storage->findOne(ContentGateway::CONTENT_VERSION_TABLE, $published);
                self::assertNotNull($version);
                $storage->update(ContentGateway::CONTENT_VERSION_TABLE, $published, ['status' => 3]);
                unset($version['id']);
                $storage->insert(ContentGateway::CONTENT_VERSION_TABLE, ['version' => 5] + $version);
                $storage->update(ContentGateway::CONTENT_ITEM_TABLE, ['id' => 14], ['current_version' => 5]);
            },
        ];
        yield 'content gets another name in a language without a bit' => [
            static fn (Storage $storage): array => (new MongoDbExtraLanguageGateway($storage))
                ->loadContentTranslations([14]),
            static function (Storage $storage): void {
                $storage->update(ExtraLanguageGateway::CONTENT_TABLE, ['contentobject_id' => 14], ['is_edited' => 1]);
                $storage->update(
                    ContentGateway::CONTENT_NAME_TABLE,
                    ['contentobject_id' => 14, 'content_translation' => 'gsw-CH'],
                    ['name' => 'New']
                );
            },
            static function (Storage $storage): void {
                self::addLanguageWithoutBit($storage);
                $storage->insert(ExtraLanguageGateway::CONTENT_TABLE, [
                    'contentobject_id' => 14,
                    'version' => 4,
                    'language_id' => 1000000001,
                    'is_edited' => 0,
                ]);
                $storage->insert(ContentGateway::CONTENT_NAME_TABLE, [
                    'contentobject_id' => 14,
                    'content_version' => 4,
                    'content_translation' => 'gsw-CH',
                    'real_translation' => 'gsw-CH',
                    'language_id' => 0,
                    'name' => 'Old',
                ]);
            },
        ];
        yield 'a language without a bit gets another code, a state another name' => [
            static fn (Storage $storage): array => (new MongoDbExtraLanguageGateway($storage))
                ->loadObjectStateTranslations(ExtraLanguageGateway::OBJECT_STATE, [1]),
            static function (Storage $storage): void {
                $storage->update(ExtraLanguageGateway::LANGUAGE_TABLE, ['id' => 1000000001], ['locale' => 'als-CH']);
                $storage->update(ExtraLanguageGateway::OBJECT_STATE_TABLE, ['owner_id' => 1], ['name' => 'New']);
            },
            static function (Storage $storage): void {
                self::addLanguageWithoutBit($storage);
                $storage->insert(ExtraLanguageGateway::OBJECT_STATE_TABLE, [
                    'owner_type' => ExtraLanguageGateway::OBJECT_STATE,
                    'owner_id' => 1,
                    'language_id' => 1000000001,
                    'name' => 'Old',
                    'description' => '',
                ]);
            },
        ];
        yield 'content gets other fields and another section' => [
            static fn (Storage $storage): array => self::createContentGateway($storage)->load(14, 4),
            static function (Storage $storage): void {
                $storage->update(ContentGateway::CONTENT_ITEM_TABLE, ['id' => 14], ['section_id' => 1]);
                $storage->update(
                    ContentGateway::CONTENT_FIELD_TABLE,
                    ['contentobject_id' => 14, 'version' => 4],
                    ['data_text' => 'Secret']
                );
            },
        ];
        yield 'a version is archived and the content moved to another section' => [
            static fn (Storage $storage): array => self::createContentGateway($storage)->loadVersionInfo(14, 4),
            static function (Storage $storage): void {
                $storage->update(ContentGateway::CONTENT_ITEM_TABLE, ['id' => 14], ['section_id' => 1]);
                $storage->update(
                    ContentGateway::CONTENT_VERSION_TABLE,
                    ['contentobject_id' => 14, 'version' => 4],
                    ['status' => 3]
                );
            },
        ];
        yield 'a location is hidden and its content translated' => [
            static fn (Storage $storage): iterable => (new MongoDbLocationGateway(
                $storage,
                self::createMaskGenerator(),
                self::createFinder($storage)
            ))->getNodeDataList([15], ['eng-GB'], false),
            static function (Storage $storage): void {
                $storage->update(LocationGateway::CONTENT_TREE_TABLE, ['node_id' => 15], ['is_invisible' => 1]);
                $storage->update(ContentGateway::CONTENT_ITEM_TABLE, ['id' => 14], ['language_mask' => 7]);
            },
        ];
        yield 'a user gets a new password and is enabled, data of the field' => [
            static fn (Storage $storage): array => (new MongoDbUserStorage($storage))->getFieldData(0, 14),
            static function (Storage $storage): void {
                $storage->update(UserGateway::USER_TABLE, ['contentobject_id' => 14], ['password_hash' => 'new']);
                $storage->update('ibexa_user_setting', ['user_id' => 14], ['is_enabled' => 1]);
            },
            static function (Storage $storage): void {
                $storage->update('ibexa_user_setting', ['user_id' => 14], ['is_enabled' => 0]);
            },
        ];
        yield 'a field gets another keyword' => [
            static function (Storage $storage): mixed {
                $field = self::createKeywordField([]);
                (new MongoDbKeywordStorage($storage))->getFieldData($field);

                return $field->value->externalData;
            },
            static function (Storage $storage): void {
                (new MongoDbKeywordStorage($storage))->storeFieldData(self::createKeywordField(['new']), 2);
            },
            static function (Storage $storage): void {
                (new MongoDbKeywordStorage($storage))->storeFieldData(self::createKeywordField(['old']), 2);
            },
        ];
        yield 'content is published and moved while a relation to it is stored' => [
            static function (Storage $storage): string {
                $value = new FieldValue();
                $value->data = ['destinationContentIds' => [14]];
                $value->sortKey = false;
                $stored = new StorageFieldValue();
                (new MongoDbRelationListConverter($storage))->toStorageValue($value, $stored);

                return (string)$stored->dataText;
            },
            static function (Storage $storage): void {
                $storage->update(ContentGateway::CONTENT_ITEM_TABLE, ['id' => 14], ['current_version' => 5]);
                $storage->update(
                    LocationGateway::CONTENT_TREE_TABLE,
                    ['contentobject_id' => 14],
                    ['parent_node_id' => 2]
                );
            },
        ];
        yield 'a state is removed and its group renamed' => [
            static function (Storage $storage): mixed {
                $policy = new Policy(['limitations' => ['State' => ['1', '2']]]);
                (new MongoDbObjectStateHandler($storage))->toLegacy($policy);

                return $policy->limitations;
            },
            static function (Storage $storage): void {
                $storage->delete(ObjectStateGateway::OBJECT_STATE_TABLE, ['id' => 1]);
                $storage->update(ObjectStateGateway::OBJECT_STATE_GROUP_TABLE, ['id' => 2], ['identifier' => 'other']);
            },
        ];
    }

    /**
     * @param Closure(Storage): mixed $read
     * @param Closure(Storage): void $change
     * @param Closure(Storage): void|null $prepare
     *
     * @return int[] before which reads the change gave an answer that is neither the old nor the new one
     */
    private function findMixedAnswers(
        Closure $read,
        Closure $change,
        ?Closure $prepare
    ): array {
        $other = MongoDbDatabase::openAgain();
        $changeAtOnce = static function () use ($other, $change): void {
            $other->getConnection()->beginTransaction();
            $change($other);
            $other->getConnection()->commit();
        };

        $mixed = [];
        for ($position = 1; ; ++$position) {
            $storage = MongoDbDatabase::fill($this->getDatabaseConnection());
            if ($prepare !== null) {
                $prepare($storage);
            }
            $old = $read($storage);

            $subscriber = new ChangeBeforeRead($position, $changeAtOnce);
            addSubscriber($subscriber);
            try {
                $answer = $read($storage);
            } finally {
                removeSubscriber($subscriber);
            }
            if (!$subscriber->hasChanged()) {
                self::assertGreaterThan(2, $position, 'There is only one read');

                return $mixed;
            }
            if ($answer !== $old && $answer !== $read($storage)) {
                $mixed[] = $position;
            }
        }
    }

    private static function addLanguageWithoutBit(Storage $storage): void
    {
        $storage->insert(
            ExtraLanguageGateway::LANGUAGE_TABLE,
            ['id' => 1000000001, 'locale' => 'gsw-CH', 'name' => 'Schwiizerdütsch', 'disabled' => 0]
        );
    }

    private static function createDraft(Storage $storage): void
    {
        $gateway = new MongoDbRoleGateway($storage);
        $draft = $gateway->createRole(
            new Role(['id' => 1, 'identifier' => 'Anonymous', 'status' => Role::STATUS_DRAFT])
        );
        $gateway->addPolicy((int)$draft->id, new Policy([
            'module' => 'content',
            'function' => 'read',
            'limitations' => ['Section' => ['1'], 'Class' => ['1', '2']],
        ]));
    }

    private static function publishDraft(Storage $storage): void
    {
        $gateway = new MongoDbRoleGateway($storage);
        foreach ($storage->findColumn(RoleGateway::POLICY_TABLE, 'id', ['role_id' => 1]) as $policyId) {
            $gateway->removePolicy($policyId);
        }
        $draftId = $storage->findColumn(RoleGateway::ROLE_TABLE, 'id', ['version' => 1])[0];
        $storage->delete(RoleGateway::ROLE_TABLE, ['id' => 1, 'version' => Role::STATUS_DEFINED]);
        $gateway->publishRoleDraft($draftId, 1);
    }

    /**
     * User 10 leaves group 42, and the group gets the role of the administrators.
     */
    private static function leaveGroup(Storage $storage): void
    {
        $storage->update(
            LocationGateway::CONTENT_TREE_TABLE,
            ['contentobject_id' => 10],
            ['parent_node_id' => 5, 'path_string' => '/1/5/45/']
        );
        $storage->insert(RoleGateway::USER_ROLE_TABLE, [
            'contentobject_id' => 42,
            'role_id' => 2,
            'limit_identifier' => '',
            'limit_value' => '',
        ]);
    }

    /**
     * @param string[] $keywords
     */
    private static function createKeywordField(array $keywords): Field
    {
        return new Field([
            'id' => 987654,
            'versionNo' => 1,
            'value' => new FieldValue(['externalData' => $keywords]),
        ]);
    }

    private static function createMaskGenerator(): MaskGenerator
    {
        return new MaskGenerator(new LanguageHandlerMock());
    }

    private static function createFinder(
        Storage $storage,
        int $few = 2000
    ): Finder {
        return new Finder(
            $storage,
            new CriteriaConverter([new ContentHandler(self::createMaskGenerator())]),
            new SortClauseConverter([]),
            $few
        );
    }

    private static function createContentGateway(Storage $storage): MongoDbContentGateway
    {
        return new MongoDbContentGateway(
            $storage,
            new LanguageHandlerMock(),
            self::createMaskGenerator(),
            MongoDbDatabase::createFieldTypeAliasResolver()
        );
    }
}
