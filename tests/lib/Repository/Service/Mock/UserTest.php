<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Core\Repository\Service\Mock;

use Exception;
use Ibexa\Contracts\Core\Persistence\User\Handler as PersistenceUserHandler;
use Ibexa\Contracts\Core\Persistence\User\RoleAssignment;
use Ibexa\Contracts\Core\Repository\ContentService as APIContentService;
use Ibexa\Contracts\Core\Repository\Exceptions\UnauthorizedException;
use Ibexa\Contracts\Core\Repository\LocationService;
use Ibexa\Contracts\Core\Repository\PasswordHashService;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\SearchService;
use Ibexa\Contracts\Core\Repository\UserService as APIUserService;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo as APIContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\LocationQuery;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause\Location\Id as LocationIdSortClause;
use Ibexa\Contracts\Core\Repository\Values\Content\Search\SearchResult;
use Ibexa\Contracts\Core\Repository\Values\Content\VersionInfo as APIVersionInfo;
use Ibexa\Contracts\Core\Repository\Values\User\User;
use Ibexa\Contracts\Core\Repository\Values\User\User as APIUser;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\Repository\User\PasswordValidatorInterface;
use Ibexa\Core\Repository\UserService;
use Ibexa\Core\Repository\Values\Content\Location;
use Ibexa\Tests\Core\Repository\Service\Mock\Base as BaseServiceMockTest;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * @covers \Ibexa\Core\Repository\UserService
 */
class UserTest extends BaseServiceMockTest
{
    private const MOCKED_USER_ID = 42;

    public function testGroupsOfAUserAreSorted(): void
    {
        $versionInfo = $this->createMock(APIVersionInfo::class);
        $versionInfo->method('getContentInfo')->willReturn($this->createMock(APIContentInfo::class));
        $user = $this->createMock(APIUser::class);
        $user->method('getVersionInfo')->willReturn($versionInfo);

        $this->getPermissionResolverMock()->method('canUser')->willReturn(true);
        $locationService = $this->createMock(LocationService::class);
        $locationService->method('loadLocations')->willReturn([new Location(['parentLocationId' => 13])]);
        $searchService = $this->createMock(SearchService::class);
        $searchService
            ->expects($this->once())
            ->method('findLocations')
            ->with(self::callback(static function (LocationQuery $query): bool {
                return $query->sortClauses == [new LocationIdSortClause()];
            }))
            ->willReturn(new SearchResult());
        $repository = $this->getRepositoryMock();
        $repository->method('getPermissionResolver')->willReturn($this->getPermissionResolverMock());
        $repository->method('getLocationService')->willReturn($locationService);
        $repository->method('getSearchService')->willReturn($searchService);
        $configResolver = $this->createMock(ConfigResolverInterface::class);
        $configResolver->method('getParameter')->willReturn(['user_group']);

        $userService = new UserService(
            $repository,
            $this->getPermissionResolverMock(),
            $this->getPersistenceMock()->userHandler(),
            $this->getPersistenceMock()->locationHandler(),
            $this->createMock(PasswordHashService::class),
            $this->createMock(PasswordValidatorInterface::class),
            $configResolver
        );

        self::assertSame([], $userService->loadUserGroupsOfUser($user));
    }

    /**
     * @throws UnauthorizedException
     */
    public function testDeleteUser(): void
    {
        $repository = $this->getRepositoryMock();
        $userService = $this->getPartlyMockedUserService(['loadUser']);
        $contentService = $this->createMock(APIContentService::class);
        /* @var \PHPUnit\Framework\MockObject\MockObject $userHandler */
        $userHandler = $this->getPersistenceMock()->userHandler();

        $user = $this->createMock(APIUser::class);
        $contentInfo = $this->createMock(APIContentInfo::class);
        $this->mockDeleteUserFlow($repository, $userService, $contentService, $user, $contentInfo, $userHandler);

        $contentService->expects(self::once())->method('deleteContent')->with($contentInfo);
        $userHandler->expects(self::once())->method('delete')->with(self::MOCKED_USER_ID);
        $repository->expects(self::once())->method('commit');

        $userService->deleteUser($user);
    }

    /**
     * @throws UnauthorizedException
     */
    public function testDeleteUserWithRollback(): void
    {
        $repository = $this->getRepositoryMock();
        $userService = $this->getPartlyMockedUserService(['loadUser']);
        $contentService = $this->createMock(APIContentService::class);
        /* @var PersistenceUserHandler&\PHPUnit\Framework\MockObject\MockObject $userHandler */
        $userHandler = $this->getPersistenceMock()->userHandler();

        $user = $this->createMock(APIUser::class);
        $contentInfo = $this->createMock(APIContentInfo::class);
        $this->mockDeleteUserFlow($repository, $userService, $contentService, $user, $contentInfo, $userHandler);

        $exception = new Exception();
        $contentService->expects(self::once())
            ->method('deleteContent')
            ->with($contentInfo)
            ->willThrowException($exception);

        $repository->expects(self::once())->method('rollback');

        $this->expectExceptionObject($exception);
        $userService->deleteUser($user);
    }

    /**
     * Returns the User service to test with $methods mocked.
     *
     * Injected Repository comes from {@see getRepositoryMock()} and persistence handler from {@see getPersistenceMock()}
     *
     * @param string[] $methods
     *
     * @return APIUserService&MockObject
     */
    protected function getPartlyMockedUserService(?array $methods = null): APIUserService
    {
        return $this->getMockBuilder(UserService::class)
            ->onlyMethods($methods)
            ->setConstructorArgs(
                [
                    $this->getRepositoryMock(),
                    $this->getPermissionResolverMock(),
                    $this->getPersistenceMock()->userHandler(),
                    $this->getPersistenceMock()->locationHandler(),
                    $this->createMock(PasswordHashService::class),
                    $this->createMock(PasswordValidatorInterface::class),
                    $this->createMock(ConfigResolverInterface::class),
                ]
            )
            ->getMock();
    }

    /**
     * @param Repository&MockObject $repository
     * @param APIUserService&MockObject $userService
     * @param APIContentService&MockObject $contentService
     * @param APIUser&MockObject $user
     * @param APIContentInfo&MockObject $contentInfo
     * @param PersistenceUserHandler&MockObject $userHandler
     */
    private function mockDeleteUserFlow(
        Repository $repository,
        APIUserService $userService,
        APIContentService $contentService,
        User $user,
        APIContentInfo $contentInfo,
        PersistenceUserHandler $userHandler
    ): void {
        $loadedUser = $this->createMock(APIUser::class);
        $versionInfo = $this->createMock(APIVersionInfo::class);

        $user->method('__get')->with('id')->willReturn(self::MOCKED_USER_ID);
        $versionInfo->method('getContentInfo')->willReturn($contentInfo);
        $loadedUser->method('getVersionInfo')->willReturn($versionInfo);
        $loadedUser->method('__get')->with('id')->willReturn(self::MOCKED_USER_ID);

        $userService->method('loadUser')->with(self::MOCKED_USER_ID)->willReturn($loadedUser);

        $userHandler
            ->expects(self::once())
            ->method('loadRoleAssignmentsByGroupId')
            ->with(self::MOCKED_USER_ID)
            ->willReturn([new RoleAssignment(['id' => 1])]);

        $userHandler->method('removeRoleAssignment')->with(1);

        $repository->expects(self::once())->method('beginTransaction');
        $repository->expects(self::once())->method('getContentService')->willReturn($contentService);
    }
}

class_alias(UserTest::class, 'eZ\Publish\Core\Repository\Tests\Service\Mock\UserTest');
