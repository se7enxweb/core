<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase\MongoDb;

use Ibexa\Contracts\Core\Repository\LocationService;
use Ibexa\Contracts\Core\Repository\ObjectStateService;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\RoleService;
use Ibexa\Contracts\Core\Repository\SectionService;
use Ibexa\Contracts\Core\Repository\UserService;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\ObjectStateLimitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\SectionLimitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\SubtreeLimitation;

/**
 * Sections, object states, users and what their roles allow.
 */
final class AccessTest extends BaseSharedDatabaseTestCase
{
    private const string PASSWORD = 'Shared-Database-1';

    public function testSections(): void
    {
        $service = $this->getService(SectionService::class);
        $section = $service->loadSectionByIdentifier(self::SECTION);
        self::assertSame('Shared section', $section->name);

        $item = $this->publishInExponential(['title' => 'Section']);
        self::getExponential()->runStep('Section', ['mode' => 'assign', 'section' => self::SECTION, 'object' => $item['object_id']]);
        self::assertSame($section->id, $this->loadContent($item['object_id'])->contentInfo->getSectionId());

        $struct = $service->newSectionCreateStruct();
        $struct->identifier = 'platform_' . uniqid();
        $struct->name = 'Platform section';
        $created = $service->createSection($struct);
        $service->assignSection($this->loadContent($item['object_id'])->contentInfo, $created);
        self::assertSame($created->id, $this->readInExponential($item['object_id'])['section']);
    }

    public function testObjectStates(): void
    {
        $item = $this->publishInExponential(['title' => 'State'])['object_id'];
        $service = $this->getService(ObjectStateService::class);
        $group = $service->loadObjectStateGroupByIdentifier(self::STATE_GROUP);
        self::assertSame('Prüfung', $group->getName('ger-DE'));
        $contentInfo = $this->loadContent($item)->contentInfo;
        self::assertSame('open', $service->getContentState($contentInfo, $group)->identifier);

        self::getExponential()->run('assign_state', [$item, self::getStateId('approved')]);
        self::assertSame('approved', $service->getContentState($contentInfo, $group)->identifier);

        $content = $this->publishOnPlatform(['title' => 'State']);
        self::assertSame('open', $this->readInExponential($content->id)['states'][self::STATE_GROUP] ?? null);
        $service->setContentState($content->contentInfo, $group, $service->loadObjectState(self::getStateId('approved')));
        self::assertSame('approved', $this->readInExponential($content->id)['states'][self::STATE_GROUP]);
    }

    public function testUserAndRoleOfExponential(): void
    {
        $login = 'exponential_' . uniqid();
        $items = $this->createItems();
        $exponential = self::getExponential();
        $id = (int)$exponential->runStep('User', [
            'mode' => 'create',
            'language' => 'eng-US',
            'login' => $login,
            'email' => $login . '@example.com',
            'password' => self::PASSWORD,
            'groups' => [$this->createGroup()],
            'fields' => ['first_name' => 'Shared', 'last_name' => 'User'],
        ])['object_id'];
        $exponential->runStep('Role', [
            'mode' => 'create',
            'name' => $login,
            'policies' => [
                ['module' => 'content', 'function' => 'read', 'limitations' => ['Section' => [self::SECTION]]],
                ['module' => 'content', 'function' => 'read', 'limitations' => ['StateGroup_' . self::STATE_GROUP => ['approved']]],
                ['module' => 'content', 'function' => 'edit', 'limitations' => ['Subtree' => [$items['subtree']['path']]]],
            ],
        ]);
        $exponential->runStep('Role', ['mode' => 'assign', 'role' => $login, 'users' => [$login]]);

        $this->assertUser($login, $id);
        $this->assertAccess($login, $id, $items);
    }

    public function testUserAndRoleOfThePlatform(): void
    {
        $login = 'platform_' . uniqid();
        $items = $this->createItems();
        $userService = $this->getService(UserService::class);
        $struct = $userService->newUserCreateStruct($login, $login . '@example.com', self::PASSWORD, 'eng-US');
        $struct->setField('first_name', 'Shared');
        $struct->setField('last_name', 'User');
        $groupId = $this->readNodeContentId($this->createGroup());
        $user = $userService->createUser($struct, [$userService->loadUserGroup($groupId)]);

        $roleService = $this->getService(RoleService::class);
        $role = $roleService->newRoleCreateStruct($login);
        foreach ([
            ['read', new SectionLimitation(['limitationValues' => [$this->getService(SectionService::class)->loadSectionByIdentifier(self::SECTION)->id]])],
            ['read', new ObjectStateLimitation(['limitationValues' => [self::getStateId('approved')]])],
            ['edit', new SubtreeLimitation(['limitationValues' => [$items['subtree']['path']]])],
        ] as [$function, $limitation]) {
            $policy = $roleService->newPolicyCreateStruct('content', $function);
            $policy->addLimitation($limitation);
            $role->addPolicy($policy);
        }
        $draft = $roleService->createRole($role);
        $roleService->publishRoleDraft($draft);
        $roleService->assignRoleToUser($roleService->loadRoleByIdentifier($login), $user);

        $this->assertUser($login, $user->id);
        $this->assertAccess($login, $user->id, $items);
    }

    /**
     * A group without any role, so that only the policies of the test count.
     */
    private function createGroup(): int
    {
        return (int)self::getExponential()->runStep('Content', [
            'mode' => 'create',
            'language' => 'eng-US',
            'class' => 'user_group',
            'parent' => self::getExponential()->run('configuration')['users_node'],
            'fields' => ['name' => 'Group ' . uniqid()],
        ])['node_id'];
    }

    private function readNodeContentId(int $locationId): int
    {
        return $this->getService(LocationService::class)->loadLocation($locationId)->contentId;
    }

    /**
     * One item for each limitation, and one for none.
     *
     * @return array<string, array{id: int, path: string}>
     */
    private function createItems(): array
    {
        $items = [];
        foreach (['section', 'state', 'subtree', 'none'] as $name) {
            $item = $this->publishInExponential(['title' => ucfirst($name)]);
            $items[$name] = ['id' => $item['object_id'], 'path' => self::getExponential()->run('read_node', [$item['node_id']])['path']];
        }
        self::getExponential()->runStep('Section', ['mode' => 'assign', 'section' => self::SECTION, 'object' => $items['section']['id']]);
        self::getExponential()->run('assign_state', [$items['state']['id'], self::getStateId('approved')]);

        return $items;
    }

    private function assertUser(
        string $login,
        int $id
    ): void {
        $service = $this->getService(UserService::class);
        $user = $service->loadUserByLogin($login);
        self::assertSame([$id, $login . '@example.com', true, 'Shared User'], [$user->id, $user->email, $user->enabled, $user->getName()]);
        self::assertTrue($service->checkUserCredentials($user, self::PASSWORD));
        self::assertFalse($service->checkUserCredentials($user, 'wrong'));
        self::assertSame($id, self::getExponential()->run('sign_in', [$login, self::PASSWORD]));
        self::assertNull(self::getExponential()->run('sign_in', [$login, 'wrong']));
    }

    /**
     * @param array<string, array{id: int, path: string}> $items
     */
    private function assertAccess(
        string $login,
        int $id,
        array $items
    ): void {
        $expected = [
            'section' => ['read' => true, 'edit' => false],
            'state' => ['read' => true, 'edit' => false],
            'subtree' => ['read' => false, 'edit' => true],
            'none' => ['read' => false, 'edit' => false],
        ];
        $platform = $exponential = [];
        foreach ($expected as $name => $functions) {
            $contentInfo = $this->loadContent($items[$name]['id'])->contentInfo;
            $this->useUser($id);
            foreach (array_keys($functions) as $function) {
                $platform[$name][$function] = $this->getService(PermissionResolver::class)->canUser('content', $function, $contentInfo);
                $exponential[$name][$function] = self::getExponential()->run('can', [$login, $function, $contentInfo->id]);
            }
            $this->useUser(self::ADMINISTRATOR);
        }
        self::assertSame($expected, $exponential, 'Exponential');
        self::assertSame($expected, $platform, 'Platform');
    }
}
