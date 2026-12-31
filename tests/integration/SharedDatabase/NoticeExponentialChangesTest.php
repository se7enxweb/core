<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Exceptions\UnauthorizedException;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\ObjectStateLimitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\SectionLimitation;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ChangeCheck;
use Ibexa\Core\Repository\Values\User\UserReference;
use Ibexa\Tests\Bundle\Core\DependencyInjection\Exponential\ExponentialInstallation;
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
 * Exponential's writes are repeated as the statements its kernel sends. Each step is a request of its own, and the
 * kernel is started again for each of them, as with PHP-FPM. Every test sees the old state first, from the cache.
 */
final class NoticeExponentialChangesTest extends KernelTestCase
{
    private const int ADMIN_ID = 14;
    private const int ANONYMOUS_ID = 10;
    private const int ROOT_LOCATION_ID = 2;
    private const int STANDARD_SECTION_ID = 1;
    private const int OTHER_SECTION_ID = 2;

    /** @var ExponentialInstallation|null */
    private static $installation;

    public static function setUpBeforeClass(): void
    {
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
            self::bootKernel();
            (new ExponentialDatabase(self::getConnection(), (string)getenv('EXPONENTIAL_DIR')))->drop();
            self::ensureKernelShutdown();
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

        self::getConnection()->update(
            'ezcontentobject_attribute',
            ['data_text' => 'After'],
            ['contentobject_id' => $content->id, 'data_type_string' => 'ezstring', 'data_text' => 'Before']
        );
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
        self::getConnection()->update(
            'ezcontentobject_attribute',
            ['data_text' => 'Not from the cache'],
            ['contentobject_id' => $other->id, 'data_type_string' => 'ezstring', 'data_text' => 'Other']
        );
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

        self::getConnection()->executeStatement(
            'UPDATE ezcontentobject_tree SET is_invisible = 1, modified_subnode = ? WHERE path_string LIKE ?',
            [time(), "%/$parent/%"]
        );
        $this->touchPath($parent);
        $this->check();
        self::assertTrue($this->loadLocation($childId)->invisible);

        // The location that is moved gets the time, the ones below do not
        $this->settle();
        self::assertStringContainsString("/2/$parent/$childId/", $this->loadLocation($childId)->pathString);
        self::getConnection()->executeStatement(
            'UPDATE ezcontentobject_tree SET path_string = REPLACE(path_string, ?, ?) WHERE path_string LIKE ?',
            ["/2/$parent/", "/2/$target/$parent/", "%/$parent/%"]
        );
        self::getConnection()->update('ezcontentobject_tree', ['parent_node_id' => $target], ['node_id' => $parent]);
        $this->touchPath($parent);
        $this->check();
        self::assertStringContainsString("/$target/$parent/$childId/", $this->loadLocation($childId)->pathString);

        // Of a removed one only the parent is left
        $this->settle();
        $this->loadLocation($childId);
        self::getConnection()->delete('ezcontentobject_tree', ['node_id' => $childId]);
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

        self::getConnection()->delete('ezcontentobject_tree', ['node_id' => $removed]);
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

        self::getConnection()->update(
            'ezcontentobject',
            ['section_id' => self::OTHER_SECTION_ID],
            ['id' => $content->id]
        );
        $this->check();
        $this->assertAnonymousMayRead($content->id);

        $this->checkContent();
        $this->assertAnonymousMayNotRead($content->id);
    }

    public function testVisitorLosesAccessWithTheState(): void
    {
        $content = $this->createFolder('Public', self::ROOT_LOCATION_ID);
        [$from, $to] = array_map('intval', self::getConnection()->fetchFirstColumn(
            'SELECT id FROM ezcobj_state ORDER BY group_id, priority'
        ));
        $this->letAnonymousRead(new ObjectStateLimitation(['limitationValues' => [$from]]));
        $this->assertAnonymousMayRead($content->id);

        self::assertSame(1, self::getConnection()->update(
            'ezcobj_state_link',
            ['contentobject_state_id' => $to],
            ['contentobject_id' => $content->id, 'contentobject_state_id' => $from]
        ));
        $this->checkContent();
        $this->assertAnonymousMayNotRead($content->id);
    }

    public function testVisitorLosesAccessWithThePolicy(): void
    {
        $content = $this->createFolder('Public', self::ROOT_LOCATION_ID);
        $this->letAnonymousRead(null);
        $this->assertAnonymousMayRead($content->id);

        self::getConnection()->executeStatement(
            "DELETE FROM ezpolicy WHERE module_name = 'content' AND function_name = 'read' AND role_id IN " .
            '(SELECT role_id FROM ezuser_role WHERE contentobject_id IN (?, ?))',
            [self::ANONYMOUS_ID, 42]
        );
        $this->check();
        $this->assertAnonymousMayNotRead($content->id);
    }

    public function testVisitorLosesAccessWithTheRoleAssignment(): void
    {
        $content = $this->createFolder('Public', self::ROOT_LOCATION_ID);
        $this->letAnonymousRead(null);
        $this->assertAnonymousMayRead($content->id);

        self::getConnection()->executeStatement(
            'DELETE FROM ezuser_role WHERE contentobject_id IN (?, ?)',
            [self::ANONYMOUS_ID, 42]
        );
        $this->check();
        $this->assertAnonymousMayNotRead($content->id);
    }

    public function testRenamedSectionAndClassAndNewLanguage(): void
    {
        $repository = $this->getRepository();
        $folder = $repository->getContentTypeService()->loadContentTypeByIdentifier('folder');
        self::assertSame('Standard', $this->loadSectionName());
        self::assertFalse($folder->isContainer() === false);

        self::getConnection()->update('ezsection', ['name' => 'Öffentlich, geändert'], ['id' => 1]);
        $this->check();
        self::assertSame('Öffentlich, geändert', $this->loadSectionName());

        self::getConnection()->update(
            'ezcontentclass',
            ['is_container' => 0, 'modified' => time() + 5],
            ['id' => $folder->id, 'version' => 0]
        );
        $this->check();
        self::assertFalse(
            $this->getRepository()->getContentTypeService()->loadContentTypeByIdentifier('folder')->isContainer()
        );
        // The Platform creates nothing below a folder that is no container, and other tests do
        self::getConnection()->update(
            'ezcontentclass',
            ['is_container' => 1, 'modified' => time() + 10],
            ['id' => $folder->id, 'version' => 0]
        );
        $this->check();
        self::assertTrue(
            $this->getRepository()->getContentTypeService()->loadContentTypeByIdentifier('folder')->isContainer()
        );

        $count = count([...$this->getRepository()->getContentLanguageService()->loadLanguages()]);
        self::getConnection()->insert('ezcontent_language', [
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
        self::getConnection()->insert('ezsite_data', ['name' => 'exp-extra-languages', 'value' => 'pending']);
        $this->clearPersistenceCache();
        $this->check();
        self::assertCount($count, $this->getRepository()->getContentLanguageService()->loadLanguages());

        self::getConnection()->update('ezsite_data', ['value' => 'enabled'], ['name' => 'exp-extra-languages']);
        self::getConnection()->insert('exp_language', ['id' => 1000000001, 'locale' => 'gsw-CH', 'name' => 'Swiss', 'disabled' => 0]);
        self::assertCount($count, $this->getRepository()->getContentLanguageService()->loadLanguages());
        $this->check();
        self::assertSame('Swiss', $this->getRepository()->getContentLanguageService()->loadLanguage('gsw-CH')->name);
        self::assertCount($count + 1, $this->getRepository()->getContentLanguageService()->loadLanguages());

        self::getConnection()->update('exp_language', ['name' => 'Schwiizerdütsch'], ['id' => 1000000001]);
        $this->check();
        self::assertSame(
            'Schwiizerdütsch',
            $this->getRepository()->getContentLanguageService()->loadLanguage('gsw-CH')->name
        );

        $this->loadStateName();
        self::getConnection()->insert('exp_state_translation', [
            'owner_type' => 1, 'owner_id' => 1, 'language_id' => 1000000001, 'name' => 'Offe', 'description' => '',
        ]);
        $this->nextRequest();
        self::assertNotSame('Offe', $this->loadStateName());
        $this->check();
        self::assertSame('Offe', $this->loadStateName());

        // The other tests save, which is refused with these languages
        self::getConnection()->delete('exp_state_translation', ['language_id' => 1000000001]);
        self::getConnection()->delete('exp_language', ['id' => 1000000001]);
        self::getConnection()->delete('ezsite_data', ['name' => 'exp-extra-languages']);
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
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function getStoredClassTexts(string $identifier): array
    {
        $connection = self::getConnection();
        $id = $connection->fetchOne('SELECT id FROM ezcontentclass WHERE version = 0 AND identifier = ?', [$identifier]);

        return [
            'class' => $connection->fetchAllAssociative(
                'SELECT serialized_name_list, language_mask, initial_language_id FROM ezcontentclass WHERE version = 0 AND id = ?',
                [$id]
            ),
            'names' => $connection->fetchAllAssociative(
                'SELECT language_id, language_locale, name FROM ezcontentclass_name ' .
                'WHERE contentclass_version = 0 AND contentclass_id = ? ORDER BY language_id',
                [$id]
            ),
            'fields' => $connection->fetchAllAssociative(
                'SELECT id, serialized_name_list FROM ezcontentclass_attribute ' .
                'WHERE version = 0 AND contentclass_id = ? ORDER BY id',
                [$id]
            ),
        ];
    }

    public function testNewPasswordCounts(): void
    {
        $userService = $this->getRepository()->getUserService();
        $userService->loadUserByLogin('admin');
        self::getConnection()->update(
            'ezuser',
            ['password_hash' => password_hash('new in Exponential', PASSWORD_BCRYPT), 'password_hash_type' => 7],
            ['contentobject_id' => self::ADMIN_ID]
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

        self::getConnection()->update(
            'ezcontentobject_attribute',
            ['data_text' => 'Not from the cache'],
            ['contentobject_id' => $content->id, 'data_type_string' => 'ezstring', 'data_text' => 'Own']
        );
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
        self::getConnection()->update(
            'ezcontentobject_attribute',
            ['data_text' => 'Not from the cache'],
            ['contentobject_id' => $old->id, 'data_type_string' => 'ezstring', 'data_text' => 'Old']
        );

        $this->createFolder('New', self::ROOT_LOCATION_ID);
        $this->check();
        $this->checkContent();
        self::assertSame('Old', $this->loadName($old->id));
    }

    public function testPagesAreServedWhenTheCheckFails(): void
    {
        $content = $this->createFolder('Served', self::ROOT_LOCATION_ID);
        $connection = self::getConnection();
        $connection->executeStatement('ALTER TABLE ezurlwildcard RENAME TO ezurlwildcard_away');
        try {
            $this->check();
            $this->checkContent();
            self::assertSame('Served', $this->loadName($content->id));
        } finally {
            self::getConnection()->executeStatement('ALTER TABLE ezurlwildcard_away RENAME TO ezurlwildcard');
        }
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
        $path = (string)self::getConnection()->fetchOne(
            'SELECT path_string FROM ezcontentobject_tree WHERE node_id = ?',
            [$locationId]
        );
        self::getConnection()->executeStatement(
            'UPDATE ezcontentobject_tree SET modified_subnode = ? WHERE node_id IN (?)',
            [time(), array_map('intval', explode('/', trim($path, '/')))],
            [ParameterType::INTEGER, ArrayParameterType::INTEGER]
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
        return (int)self::getConnection()->fetchOne(
            'SELECT main_node_id FROM ezcontentobject_tree WHERE contentobject_id = ?',
            [$content->id]
        );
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

    private static function getConnection(): Connection
    {
        $connection = self::getContainer()->get('test.' . Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
