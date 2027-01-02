<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Exceptions\UnauthorizedException;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\ObjectStateLimitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\SectionLimitation;
use Ibexa\Contracts\Core\Test\Persistence\Fixture\YamlFixture;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ChangeCheck;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ChangeNotice;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;
use Ibexa\Core\Repository\Values\User\UserReference;
use Ibexa\DoctrineSchema\MongoDb\Exception\MongoDbException;
use Ibexa\Tests\Bundle\Core\DependencyInjection\Exponential\ExponentialInstallation;
use Ibexa\Tests\Core\Repository\MongoDbImporter;
use Ibexa\Tests\Integration\Core\StoredRows;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * What Exponential changes in the database shows in the platform without clearing a cache by hand.
 *
 * Exponential's writes are repeated by hand, with the values its kernel stores. On MongoDB the database is the one of the
 * other integration tests instead of an adopted one. Each step is a request of its own, and the
 * kernel is started again for each of them, as with PHP-FPM. Every test sees the old state first, from the cache.
 */
final class NoticeExponentialChangesTest extends KernelTestCase
{
    private const int ADMIN_ID = 14;
    private const int ANONYMOUS_ID = 10;
    private const int ANONYMOUS_GROUP_ID = 42;
    private const int ROOT_LOCATION_ID = 2;
    private const int STANDARD_SECTION_ID = 1;
    private const int OTHER_SECTION_ID = 2;

    /** @var ExponentialInstallation|null */
    private static $installation;

    public static function setUpBeforeClass(): void
    {
        if (self::isMongoDb()) {
            self::$installation = new ExponentialInstallation();
            CachingTestKernel::$exponentialRoot = self::$installation->getRoot();
            self::$class = CachingTestKernel::class;
            self::bootKernel();
            $importer = self::getContainer()->get('test.ibexa.mongodb_importer');
            self::assertInstanceOf(MongoDbImporter::class, $importer);
            $importer->importSchema();
            $importer->import(new YamlFixture(
                dirname(__DIR__) . '/Core/Repository/_fixtures/Legacy/data/test_data.yaml'
            ));
            self::ensureKernelShutdown();

            return;
        }

        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('Set EXPONENTIAL_DIR to a checkout of se7enxweb/exponential.');
        }

        // The adopted database, made with the kernel that has no cache
        self::$installation = new ExponentialInstallation();
        CachingTestKernel::$exponentialRoot = self::$installation->getRoot();
        self::bootKernel();
        $database = new ExponentialDatabase(self::getConnection(), $directory);
        $database->create();
        $database->mixCollations();
        $application = new Application(self::getBootedKernel());
        $command = new CommandTester(
            $application->find('exponential:database:adopt')
        );
        $command->execute(['--apply' => true, '--backup-exists' => true], ['interactive' => false]);
        self::assertSame(0, $command->getStatusCode(), $command->getDisplay());
        self::ensureKernelShutdown();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$installation !== null) {
            if (!self::isMongoDb()) {
                self::bootKernel();
                (new ExponentialDatabase(self::getConnection(), (string)getenv('EXPONENTIAL_DIR')))->drop();
                self::ensureKernelShutdown();
            }
            self::$installation->remove();
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        self::$class = CachingTestKernel::class;
        $this->nextRequest();
        // A server that starts
        (new Filesystem())->remove(self::getBootedKernel()->getCacheDir() . '/exponential_changes');
        $this->check();
        $this->checkContent();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        self::$class = null;
    }

    public function testPublishedVersion(): void
    {
        $content = $this->createFolder('Before', self::ROOT_LOCATION_ID);
        $this->settle();
        self::assertSame('Before', $this->loadName($content->id));

        $this->changeText($content->id, 'Before', 'After');
        $this->touchPath($this->getMainLocationId($content));
        $this->nextRequest();
        self::assertSame('Before', $this->loadName($content->id));

        $this->check();
        self::assertSame('After', $this->loadName($content->id));
    }

    public function testOtherContentStaysInTheCache(): void
    {
        $changed = $this->createFolder('Changed', self::ROOT_LOCATION_ID);
        $other = $this->createFolder('Other', self::ROOT_LOCATION_ID);
        $this->settle();
        $this->loadName($other->id);

        // Without a trace, so that only the cache knows the old name
        $this->changeText($other->id, 'Other', 'Not from the cache');
        $this->touchPath($this->getMainLocationId($changed));
        $this->check();
        self::assertSame('Other', $this->loadName($other->id));
    }

    public function testHiddenAndMovedAndRemovedLocations(): void
    {
        $parent = $this->getMainLocationId($this->createFolder('Parent', self::ROOT_LOCATION_ID));
        $target = $this->getMainLocationId($this->createFolder('Target', self::ROOT_LOCATION_ID));
        $child = $this->createFolder('Child', $parent);
        $childId = $this->getMainLocationId($child);
        $this->settle();
        self::assertFalse($this->loadLocation($childId)->invisible);

        foreach (array_keys($this->findPathsThrough($parent)) as $id) {
            $this->getRows()->update('ibexa_content_tree', ['node_id' => $id], [
                'is_invisible' => 1, 'modified_subnode' => time(),
            ]);
        }
        $this->touchPath($parent);
        $this->check();
        self::assertTrue($this->loadLocation($childId)->invisible);

        // The location that is moved gets the time, the ones below do not
        $this->settle();
        self::assertStringContainsString("/2/$parent/$childId/", $this->loadLocation($childId)->pathString);
        foreach ($this->findPathsThrough($parent) as $id => $path) {
            $this->getRows()->update('ibexa_content_tree', ['node_id' => $id], [
                'path_string' => str_replace("/2/$parent/", "/2/$target/$parent/", $path),
            ]);
        }
        $this->getRows()->update('ibexa_content_tree', ['node_id' => $parent], ['parent_node_id' => $target]);
        $this->touchPath($parent);
        $this->check();
        self::assertStringContainsString("/$target/$parent/$childId/", $this->loadLocation($childId)->pathString);

        // Of a removed one only the parent is left
        $this->settle();
        $this->loadLocation($childId);
        $this->getRows()->delete('ibexa_content_tree', ['node_id' => $childId]);
        $this->touchPath($parent);
        $this->check();
        $this->expectException(NotFoundException::class);
        $this->loadLocation($childId);
    }

    /**
     * Removed and published in the same place between two checks: the time of the parent has a reason, so the removal is
     * only found by the slower check.
     */
    public function testRemovalNextToANewVersion(): void
    {
        $parent = $this->getMainLocationId($this->createFolder('Parent', self::ROOT_LOCATION_ID));
        $removed = $this->getMainLocationId($this->createFolder('Removed', $parent));
        $published = $this->getMainLocationId($this->createFolder('Published', $parent));
        $this->settle();
        $this->checkContent();
        $this->loadLocation($removed);

        $this->getRows()->delete('ibexa_content_tree', ['node_id' => $removed]);
        $this->touchPath($published);
        $this->check();
        $this->checkContent();
        $this->nextRequest();
        $this->expectException(NotFoundException::class);
        $this->loadLocation($removed);
    }

    public function testVisitorLosesAccessWithTheSection(): void
    {
        $content = $this->createFolder('Public', self::ROOT_LOCATION_ID);
        $this->letAnonymousRead(new SectionLimitation(['limitationValues' => [self::STANDARD_SECTION_ID]]));
        $this->assertAnonymousMayRead($content->id);

        $this->getRows()->update(
            'ibexa_content',
            ['id' => $content->id],
            ['section_id' => self::OTHER_SECTION_ID]
        );
        $this->check();
        $this->assertAnonymousMayRead($content->id);

        $this->checkContent();
        $this->assertAnonymousMayNotRead($content->id);
    }

    public function testVisitorLosesAccessWithTheState(): void
    {
        $content = $this->createFolder('Public', self::ROOT_LOCATION_ID);
        $states = $this->getRows()->find('ibexa_object_state');
        usort($states, static fn (array $a, array $b): int => [(int)$a['group_id'], (int)$a['priority']]
            <=> [(int)$b['group_id'], (int)$b['priority']]);
        [$from, $to] = array_map('intval', array_column($states, 'id'));
        $this->letAnonymousRead(new ObjectStateLimitation(['limitationValues' => [$from]]));
        $this->assertAnonymousMayRead($content->id);

        self::assertSame(1, $this->getRows()->update(
            'ibexa_object_state_link',
            ['contentobject_id' => $content->id, 'contentobject_state_id' => $from],
            ['contentobject_state_id' => $to]
        ));
        $this->checkContent();
        $this->assertAnonymousMayNotRead($content->id);
    }

    public function testVisitorLosesAccessWithThePolicy(): void
    {
        $content = $this->createFolder('Public', self::ROOT_LOCATION_ID);
        $this->letAnonymousRead(null);
        $this->assertAnonymousMayRead($content->id);

        foreach ([self::ANONYMOUS_ID, self::ANONYMOUS_GROUP_ID] as $id) {
            foreach ($this->getRows()->find('ibexa_user_role', ['contentobject_id' => $id]) as $assignment) {
                $this->getRows()->delete('ibexa_policy', [
                    'role_id' => (int)$assignment['role_id'], 'module_name' => 'content', 'function_name' => 'read',
                ]);
            }
        }
        $this->check();
        $this->assertAnonymousMayNotRead($content->id);
    }

    public function testVisitorLosesAccessWithTheRoleAssignment(): void
    {
        $content = $this->createFolder('Public', self::ROOT_LOCATION_ID);
        $this->letAnonymousRead(null);
        $this->assertAnonymousMayRead($content->id);

        foreach ([self::ANONYMOUS_ID, self::ANONYMOUS_GROUP_ID] as $id) {
            $this->getRows()->delete('ibexa_user_role', ['contentobject_id' => $id]);
        }
        $this->check();
        $this->assertAnonymousMayNotRead($content->id);
    }

    public function testRenamedSectionAndClassAndNewLanguage(): void
    {
        $repository = $this->getRepository();
        $folder = $repository->getContentTypeService()->loadContentTypeByIdentifier('folder');
        self::assertSame('Standard', $this->loadSectionName());
        self::assertFalse($folder->isContainer() === false);

        $this->getRows()->update('ibexa_section', ['id' => 1], ['name' => 'Öffentlich, geändert']);
        $this->check();
        self::assertSame('Öffentlich, geändert', $this->loadSectionName());

        $this->getRows()->update(
            'ibexa_content_type',
            ['id' => $folder->id, 'status' => 0],
            ['is_container' => 0, 'modified' => time() + 5]
        );
        $this->check();
        self::assertFalse(
            $this->getRepository()->getContentTypeService()->loadContentTypeByIdentifier('folder')->isContainer()
        );
        // The Platform creates nothing below a folder that is no container, and other tests do
        $this->getRows()->update(
            'ibexa_content_type',
            ['id' => $folder->id, 'status' => 0],
            ['is_container' => 1, 'modified' => time() + 10]
        );
        $this->check();
        self::assertTrue(
            $this->getRepository()->getContentTypeService()->loadContentTypeByIdentifier('folder')->isContainer()
        );

        $count = count([...$this->getRepository()->getContentLanguageService()->loadLanguages()]);
        $this->getRows()->insert('ibexa_content_language', [
            'id' => 1024, 'locale' => 'nor-NO', 'name' => 'Norsk', 'disabled' => 0,
        ]);
        $this->check();
        self::assertCount($count + 1, $this->getRepository()->getContentLanguageService()->loadLanguages());
    }

    /**
     * With more than 62 languages. Their tables are not looked at before Exponential has switched them on.
     */
    public function testExtraLanguageAndItsNames(): void
    {
        $count = count([...$this->getRepository()->getContentLanguageService()->loadLanguages()]);
        self::assertNotSame('Offe', $this->loadStateName());

        // The first step of switching on, and what was cached before has expired when the second one is possible
        $this->getRows()->insert('ibexa_site_data', ['name' => 'exp-extra-languages', 'value' => 'pending']);
        $this->clearPersistenceCache();
        $this->check();
        self::assertCount($count, $this->getRepository()->getContentLanguageService()->loadLanguages());

        $this->getRows()->update('ibexa_site_data', ['name' => 'exp-extra-languages'], ['value' => 'enabled']);
        $this->getRows()->insert('exp_language', ['id' => 1000000001, 'locale' => 'gsw-CH', 'name' => 'Swiss', 'disabled' => 0]);
        self::assertCount($count, $this->getRepository()->getContentLanguageService()->loadLanguages());
        $this->check();
        self::assertSame('Swiss', $this->getRepository()->getContentLanguageService()->loadLanguage('gsw-CH')->name);
        self::assertCount($count + 1, $this->getRepository()->getContentLanguageService()->loadLanguages());

        $this->getRows()->update('exp_language', ['id' => 1000000001], ['name' => 'Schwiizerdütsch']);
        $this->check();
        self::assertSame(
            'Schwiizerdütsch',
            $this->getRepository()->getContentLanguageService()->loadLanguage('gsw-CH')->name
        );

        $this->loadStateName();
        $this->getRows()->insert('exp_state_translation', [
            'owner_type' => 1, 'owner_id' => 1, 'language_id' => 1000000001, 'name' => 'Offe', 'description' => '',
        ]);
        $this->nextRequest();
        self::assertNotSame('Offe', $this->loadStateName());
        $this->check();
        self::assertSame('Offe', $this->loadStateName());

        // The other tests save, which is refused with these languages
        $this->getRows()->delete('exp_state_translation', ['language_id' => 1000000001]);
        $this->getRows()->delete('exp_language', ['id' => 1000000001]);
        $this->getRows()->delete('ibexa_site_data', ['name' => 'exp-extra-languages']);
        $this->clearPersistenceCache();
        $this->check();
        self::assertCount($count, $this->getRepository()->getContentLanguageService()->loadLanguages());
    }

    /**
     * A siteaccess of Exponential without the language of a class finds the class only with this entry.
     */
    public function testSavedClassKeepsTheAlwaysAvailableLanguage(): void
    {
        $before = $this->getStoredClassTexts('article');
        self::assertStringContainsString('always-available', json_encode($before, JSON_THROW_ON_ERROR));

        $service = $this->getRepository()->getContentTypeService();
        $draft = $service->createContentTypeDraft($service->loadContentTypeByIdentifier('article'));
        $service->updateContentTypeDraft($draft, $service->newContentTypeUpdateStruct());
        $field = $draft->getFieldDefinition('title');
        self::assertNotNull($field);
        $service->updateFieldDefinition($draft, $field, $service->newFieldDefinitionUpdateStruct());
        $service->publishContentTypeDraft($draft);

        self::assertSame($before, $this->getStoredClassTexts('article'));
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function getStoredClassTexts(string $identifier): array
    {
        $rows = $this->getRows();
        $classes = $rows->find('ibexa_content_type', ['identifier' => $identifier, 'status' => 0]);
        self::assertCount(1, $classes);
        $id = $classes[0]['id'];
        $names = $rows->find('ibexa_content_type_name', ['content_type_id' => $id, 'content_type_status' => 0]);
        $fields = $rows->find('ibexa_content_type_field_definition', ['content_type_id' => $id, 'status' => 0]);
        array_multisort(array_column($names, 'language_id'), $names);
        array_multisort(array_column($fields, 'id'), $fields);

        return [
            'class' => self::getColumns($classes, ['serialized_name_list', 'language_mask', 'initial_language_id']),
            'names' => self::getColumns($names, ['language_id', 'language_locale', 'name']),
            'fields' => self::getColumns($fields, ['id', 'serialized_name_list']),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $columns
     *
     * @return list<array<string, mixed>>
     */
    private static function getColumns(
        array $rows,
        array $columns
    ): array {
        return array_map(
            static fn (array $row): array => array_map(static fn (string $column): mixed => $row[$column], array_combine($columns, $columns)),
            $rows
        );
    }

    public function testNewPasswordCounts(): void
    {
        $userService = $this->getRepository()->getUserService();
        $userService->loadUserByLogin('admin');
        $this->getRows()->update(
            'ibexa_user',
            ['contentobject_id' => self::ADMIN_ID],
            ['password_hash' => password_hash('new in Exponential', PASSWORD_BCRYPT), 'password_hash_type' => 7]
        );
        sleep(4);
        $this->nextRequest();
        $userService = $this->getRepository()->getUserService();
        self::assertTrue(
            $userService->checkUserCredentials($userService->loadUserByLogin('admin'), 'new in Exponential')
        );
    }

    /**
     * Its own changes look like the ones of Exponential, so they are cleared once more, but not again and again.
     */
    public function testOwnChangesAreClearedOnlyOnceMore(): void
    {
        $content = $this->createFolder('Own', self::ROOT_LOCATION_ID);
        $this->settle();
        $this->checkContent();
        $this->loadName($content->id);

        $this->changeText($content->id, 'Own', 'Not from the cache');
        for ($i = 0; $i < 3; ++$i) {
            $this->check();
            $this->checkContent();
        }
        self::assertSame('Own', $this->loadName($content->id));
    }

    public function testNewContentDoesNotClearEverything(): void
    {
        $old = $this->createFolder('Old', self::ROOT_LOCATION_ID);
        $this->settle();
        $this->checkContent();
        $this->loadName($old->id);
        $this->changeText($old->id, 'Old', 'Not from the cache');

        $this->createFolder('New', self::ROOT_LOCATION_ID);
        $this->check();
        $this->checkContent();
        self::assertSame('Old', $this->loadName($old->id));
    }

    public function testPagesAreServedWhenTheCheckFails(): void
    {
        $content = $this->createFolder('Served', self::ROOT_LOCATION_ID);
        $this->breakCheck();
        try {
            $this->check();
            $this->checkContent();
            self::assertSame('Served', $this->loadName($content->id));
        } finally {
            $this->repairCheck();
        }
        $this->check();
    }

    public function testOwnChangesAreAnnounced(): void
    {
        $notices = [$this->getNotice()];
        $content = $this->createFolder('Announced', self::ROOT_LOCATION_ID);
        $notices[] = $this->getNotice();
        $repository = $this->getRepository();
        $contentService = $repository->getContentService();
        $contentService->hideContent($content->contentInfo);
        $notices[] = $this->getNotice();

        $repository->beginTransaction();
        $contentService->revealContent($content->contentInfo);
        self::assertSame(end($notices), $this->getNotice());
        $repository->commit();
        $notices[] = $this->getNotice();

        $repository->beginTransaction();
        $contentService->hideContent($content->contentInfo);
        $repository->rollback();
        self::assertSame(end($notices), $this->getNotice());

        $contentService->deleteContent($content->contentInfo);
        $notices[] = $this->getNotice();
        self::assertCount(5, array_unique($notices, SORT_REGULAR));
    }

    /**
     * Otherwise both systems would clear their caches in turn without an end.
     */
    public function testNoticingAChangeIsNotAnnounced(): void
    {
        $content = $this->createFolder('Before', self::ROOT_LOCATION_ID);
        $this->settle();
        $notice = $this->getNotice();
        $this->changeText($content->id, 'Before', 'After');
        $this->touchPath($this->getMainLocationId($content));
        $this->check();
        $this->checkContent();

        self::assertSame('After', $this->loadName($content->id));
        self::assertSame($notice, $this->getNotice());
    }

    private function getNotice(): ?string
    {
        $siteData = self::getContainer()->get('test.' . SiteData::class);
        self::assertInstanceOf(SiteData::class, $siteData);

        return $siteData->getValue(ChangeNotice::NAME);
    }

    private function breakCheck(): void
    {
        if (self::isMongoDb()) {
            // The names of the roles are no numbers, so everything that reads this view fails
            $this->getStorage()->getConnection()->runOutsideTransaction([
                'create' => 'eztags',
                'viewOn' => 'ezrole',
                'pipeline' => [['$project' => ['id' => ['$toInt' => '$name'], 'modified' => ['$toInt' => '$name']]]],
            ]);
            try {
                $this->getStorage()->getConnection()->find('eztags');
                self::fail('The view can be read');
            } catch (MongoDbException $e) {
                return;
            }
        }
        self::getConnection()->executeStatement('ALTER TABLE ezurlwildcard RENAME TO ezurlwildcard_away');
    }

    private function repairCheck(): void
    {
        if (self::isMongoDb()) {
            $this->getStorage()->getConnection()->runOutsideTransaction(['drop' => 'eztags']);

            return;
        }
        self::getConnection()->executeStatement('ALTER TABLE ezurlwildcard_away RENAME TO ezurlwildcard');
    }

    /**
     * A request two seconds later or more: the time of the file is set back instead of waiting.
     */
    private function check(): void
    {
        $this->nextRequest();
        $this->setBack('changes');
        $response = self::getBootedKernel()->handle(Request::create('/exponential/check-changes'));
        self::assertSame(204, $response->getStatusCode());
        $this->nextRequest();
    }

    /**
     * What follows the response, 30 seconds after the last time.
     */
    private function checkContent(): void
    {
        $this->nextRequest();
        $this->setBack('content');
        $check = self::getContainer()->get('test.' . ChangeCheck::class);
        self::assertInstanceOf(ChangeCheck::class, $check);
        $check->checkContent();
        $this->nextRequest();
    }

    private function setBack(string $name): void
    {
        foreach (glob(self::getBootedKernel()->getCacheDir() . "/exponential_changes/$name-*.json") ?: [] as $file) {
            touch($file, time() - 60);
        }
    }

    /**
     * Until what was changed so far is not cleared any more.
     */
    private function settle(): void
    {
        $this->check();
        sleep(3);
        $this->check();
    }

    private function nextRequest(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
    }

    /**
     * @see \eZContentObjectTreeNode::updateAndStoreModified()
     */
    private function touchPath(int $locationId): void
    {
        $rows = $this->getRows()->find('ibexa_content_tree', ['node_id' => $locationId]);
        self::assertCount(1, $rows);
        $time = time();
        foreach (explode('/', trim((string)$rows[0]['path_string'], '/')) as $id) {
            $this->getRows()->update('ibexa_content_tree', ['node_id' => (int)$id], ['modified_subnode' => $time]);
        }
    }

    private function changeText(
        int $contentId,
        string $from,
        string $to
    ): void {
        self::assertSame(1, $this->getRows()->update(
            'ibexa_content_field',
            ['contentobject_id' => $contentId, 'data_text' => $from],
            ['data_text' => $to]
        ));
    }

    /**
     * @return array<int, string> the path of the location and of those below, by id
     */
    private function findPathsThrough(int $locationId): array
    {
        return array_filter(
            array_column($this->getRows()->find('ibexa_content_tree'), 'path_string', 'node_id'),
            static fn (string $path): bool => str_contains($path, "/$locationId/")
        );
    }

    /**
     * Leaves the visitor one policy to read, without a limitation or with the given one, and nothing in the caches.
     */
    private function letAnonymousRead(?Limitation $limitation): void
    {
        $repository = $this->getRepository();
        $roleService = $repository->getRoleService();
        $user = $repository->getUserService()->loadUser(self::ANONYMOUS_ID);
        foreach ($roleService->getRoleAssignmentsForUser($user, true) as $assignment) {
            $roleService->removeRoleAssignment($assignment);
        }

        $create = $roleService->newRoleCreateStruct('Visitor ' . uniqid());
        $policy = $roleService->newPolicyCreateStruct('content', 'read');
        if ($limitation !== null) {
            $policy->addLimitation($limitation);
        }
        $create->addPolicy($policy);
        $draft = $roleService->createRole($create);
        $roleService->publishRoleDraft($draft);
        $roleService->assignRoleToUser($roleService->loadRole($draft->id), $user);
        $this->settle();
        $this->checkContent();
    }

    private function assertAnonymousMayRead(int $contentId): void
    {
        $this->nextRequest();
        self::assertSame($contentId, $this->getRepository(self::ANONYMOUS_ID)->getContentService()->loadContent($contentId)->id);
        $this->nextRequest();
    }

    private function assertAnonymousMayNotRead(int $contentId): void
    {
        $this->nextRequest();
        try {
            $this->getRepository(self::ANONYMOUS_ID)->getContentService()->loadContent($contentId);
        } catch (UnauthorizedException $e) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('The visitor can still read the content.');
    }

    private function createFolder(
        string $name,
        int $parentLocationId
    ): Content {
        $repository = $this->getRepository();
        $contentService = $repository->getContentService();
        $create = $contentService->newContentCreateStruct(
            $repository->getContentTypeService()->loadContentTypeByIdentifier('folder'),
            'eng-US'
        );
        $create->setField('name', $name);

        return $contentService->publishVersion($contentService->createContent(
            $create,
            [$repository->getLocationService()->newLocationCreateStruct($parentLocationId)]
        )->getVersionInfo());
    }

    private function getMainLocationId(Content $content): int
    {
        $rows = $this->getRows()->find('ibexa_content_tree', ['contentobject_id' => $content->id]);
        self::assertCount(1, $rows);

        return (int)$rows[0]['main_node_id'];
    }

    private function loadName(int $contentId): string
    {
        return (string)$this->getRepository()->getContentService()->loadContent($contentId)->getFieldValue('name');
    }

    private function loadLocation(int $locationId): Location
    {
        return $this->getRepository()->getLocationService()->loadLocation($locationId);
    }

    private function clearPersistenceCache(): void
    {
        $cache = self::getContainer()->get('test.persistence_cache');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
    }

    private function loadStateName(): ?string
    {
        return $this->getRepository()->getObjectStateService()->loadObjectState(1)->getName('gsw-CH');
    }

    private function loadSectionName(): string
    {
        return $this->getRepository()->getSectionService()->loadSection(1)->name;
    }

    private function getRepository(int $userId = self::ADMIN_ID): Repository
    {
        $repository = self::getContainer()->get('test.' . Repository::class);
        self::assertInstanceOf(Repository::class, $repository);
        $repository->getPermissionResolver()->setCurrentUserReference(
            new UserReference($userId)
        );

        return $repository;
    }

    private static function getBootedKernel(): KernelInterface
    {
        self::assertNotNull(self::$kernel);

        return self::$kernel;
    }

    private static function isMongoDb(): bool
    {
        return str_starts_with((string)($_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL')), 'mongodb');
    }

    private function getRows(): StoredRows
    {
        return new StoredRows(self::getConnection(), self::isMongoDb() ? $this->getStorage() : null);
    }

    private function getStorage(): Storage
    {
        $storage = self::getContainer()->get('test.' . Storage::class);
        self::assertInstanceOf(Storage::class, $storage);

        return $storage;
    }

    private static function getConnection(): Connection
    {
        $connection = self::getContainer()->get('test.' . Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
