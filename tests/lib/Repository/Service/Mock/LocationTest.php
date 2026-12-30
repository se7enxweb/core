<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Repository\Service\Mock;

use Ibexa\Contracts\Core\Persistence\Content\Location as SPILocation;
use Ibexa\Contracts\Core\Persistence\Content\Location\Handler as LocationHandler;
use Ibexa\Contracts\Core\Persistence\Filter\Location\Handler as LocationFilteringHandler;
use Ibexa\Contracts\Core\Persistence\Handler;
use Ibexa\Contracts\Core\Repository\ContentTypeService;
use Ibexa\Contracts\Core\Repository\Exceptions\BadStateException;
use Ibexa\Contracts\Core\Repository\NameSchema\NameSchemaServiceInterface;
use Ibexa\Contracts\Core\Repository\PermissionCriterionResolver;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Core\Repository\LocationService;
use Ibexa\Core\Repository\Mapper\ContentDomainMapper;
use Ibexa\Core\Repository\Values\Content\Location;
use Ibexa\Core\Repository\Values\User\UserReference;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionTooLongException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(LocationService::class)]
final class LocationTest extends TestCase
{
    /**
     * @return iterable<string, array{int|null, string}>
     */
    public static function provideSubtreeSizes(): iterable
    {
        yield 'size is known' => [5000, 'the subtree with 5000 Locations was not copied'];
        yield 'database is out of reach' => [null, 'the subtree was not copied'];
    }

    #[DataProvider('provideSubtreeSizes')]
    public function testCopyThatTakesTooLongSaysWhatToDo(
        ?int $size,
        string $expectedMessage
    ): void {
        $refusal = new TransactionTooLongException('The database ended the transaction after 60 seconds.');
        $locationHandler = self::createStub(LocationHandler::class);
        $locationHandler->method('load')->willReturnCallback(
            static fn (int $id): SPILocation => new SPILocation(['id' => $id])
        );
        $locationHandler->method('copySubtree')->willThrowException($refusal);
        $locationHandler->method('getSubtreeSize')->willReturnCallback(
            static fn (string $path): int => $path === '/1/2/42/' && $size !== null
                ? $size
                : throw new RuntimeException('No server')
        );
        $handler = self::createStub(Handler::class);
        $handler->method('locationHandler')->willReturn($locationHandler);

        $permissionResolver = self::createStub(PermissionResolver::class);
        $permissionResolver->method('canUser')->willReturn(true);
        $permissionResolver->method('getCurrentUserReference')->willReturn(new UserReference(14));
        $permissionCriterionResolver = self::createStub(PermissionCriterionResolver::class);
        $permissionCriterionResolver->method('getPermissionsCriterion')->willReturn(true);

        $repository = $this->createMock(Repository::class);
        $repository->method('getPermissionResolver')->willReturn($permissionResolver);
        $repository->expects($this->once())->method('rollback');
        $repository->expects($this->never())->method('commit');

        $contentDomainMapper = self::createStub(ContentDomainMapper::class);
        $contentDomainMapper->method('buildLocation')->willReturnCallback(
            static fn (SPILocation $location): Location => self::createLocation((int)$location->id)
        );

        $locationService = new LocationService(
            $repository,
            $handler,
            $contentDomainMapper,
            self::createStub(NameSchemaServiceInterface::class),
            $permissionCriterionResolver,
            $permissionResolver,
            self::createStub(LocationFilteringHandler::class),
            self::createStub(ContentTypeService::class)
        );

        try {
            $locationService->copySubtree(self::createLocation(42), self::createLocation(43));
            self::fail('The subtree was copied');
        } catch (BadStateException $e) {
            self::assertStringContainsString(
                $expectedMessage . ', copy smaller parts of it. '
                    . 'The database ended the transaction after 60 seconds.',
                $e->getMessage()
            );
            self::assertSame($refusal, $e->getPrevious());
        }
    }

    private static function createLocation(int $id): Location
    {
        return new Location([
            'id' => $id,
            'pathString' => "/1/2/$id/",
            'contentInfo' => new ContentInfo(['id' => $id]),
        ]);
    }
}
