<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\MongoDb;

use Ibexa\Contracts\Core\Persistence\TransactionHandler;
use Ibexa\Contracts\Core\Repository\NameSchema\NameSchemaServiceInterface;
use Ibexa\Contracts\Core\Repository\PermissionCriterionResolver;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Core\Persistence\Cache\Handler;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Repository\Helper\PartialRemover;
use Ibexa\Core\Repository\ProxyFactory\ProxyDomainMapperInterface;
use Ibexa\Core\Repository\Repository;
use Ibexa\Core\Repository\TrashService;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use Ibexa\Tests\Integration\Core\Repository\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * A large subtree is removed in parts, here of three locations. The process is killed between or inside of them.
 */
final class InterruptedRemovalTest extends BaseTestCase
{
    use ShortTransactionsTrait;

    private const int PART = 3;

    private Storage $storage;

    private Handler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        if (MongoDbDriver::getUrl($this->getRawDatabaseConnection()) === null) {
            self::markTestSkipped('The database is an SQL one');
        }
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('Needs the PHP extensions pcntl and posix');
        }
        $this->getRepository();
        $container = $this->getSetupFactory()->getServiceContainer();
        $storage = $container->get(Storage::class);
        $handler = $container->get(Handler::class);
        self::assertInstanceOf(Storage::class, $storage);
        self::assertInstanceOf(Handler::class, $handler);
        $this->storage = $storage;
        $this->handler = $handler;
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function provideInterruptions(): iterable
    {
        yield 'deleted, killed after the first part' => [false, false];
        yield 'deleted, killed inside of the second part' => [false, true];
        yield 'into the trash, killed after the first part' => [true, false];
        yield 'into the trash, killed inside of the second part' => [true, true];
    }

    #[DataProvider('provideInterruptions')]
    public function testWhatIsLeftIsCompleteAndIsRemovedByTheNextAttempt(
        bool $isTrashed,
        bool $isInsideOfAPart
    ): void {
        [$rootId, $contentIds] = $this->createTree();

        $this->withShortTransactions(5, function () use ($rootId, $contentIds, $isTrashed, $isInsideOfAPart): void {
            $this->runUntilKilled(
                function (Repository $repository) use ($rootId, $isTrashed): void {
                    $remover = new PartialRemover($repository, $this->handler);
                    $isTrashed ? $remover->trashBelowLocation($rootId) : $remover->removeBelowLocation($rootId);
                },
                $isInsideOfAPart
            );

            $left = $this->findLocations(LocationGateway::CONTENT_TREE_TABLE, $contentIds);
            self::assertCount(count($contentIds) - self::PART, $left);
            self::assertArrayHasKey($rootId, $left);
            foreach ($left as $id => $location) {
                self::assertTrue($id === $rootId || isset($left[$location['parent_node_id']]), 'A parent is missing');
            }
            $this->assertStoredCompletely($contentIds, $left, $isTrashed);

            $locationService = $this->getRepository()->getLocationService();
            $this->tryUntilFree(function () use ($locationService, $rootId, $isTrashed): void {
                $location = $locationService->loadLocation($rootId);
                $isTrashed
                    ? $this->getRepository()->getTrashService()->trash($location)
                    : $locationService->deleteLocation($location);
            });
        });

        self::assertSame([], $this->findLocations(LocationGateway::CONTENT_TREE_TABLE, $contentIds));
        $this->assertStoredCompletely($contentIds, [], $isTrashed);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideWaysToStartATransaction(): iterable
    {
        yield 'on the repository' => [Repository::class];
        yield 'on the transaction handler' => [Handler::class];
        yield 'on the connection' => [Connection::class];
    }

    #[DataProvider('provideWaysToStartATransaction')]
    public function testTheTransactionOfTheCallerIsNotDivided(string $startedOn): void
    {
        [$rootId, $contentIds] = $this->createTree();
        $container = $this->getSetupFactory()->getServiceContainer();
        $transactions = $container->get($startedOn);
        if ($transactions instanceof Handler) {
            $transactions = $transactions->transactionHandler();
        }
        self::assertTrue(
            $transactions instanceof Repository
            || $transactions instanceof TransactionHandler
            || $transactions instanceof Connection
        );
        $repository = $container->get(Repository::class);
        self::assertInstanceOf(Repository::class, $repository);
        $remover = new PartialRemover($repository, $this->handler);

        $transactions->beginTransaction();
        try {
            self::assertSame([], $remover->trashBelowLocation($rootId));
            $remover->removeBelowLocation($rootId);
            self::assertCount(
                count($contentIds),
                $this->findLocations(LocationGateway::CONTENT_TREE_TABLE, $contentIds)
            );

            $locationService = $this->getRepository(false)->getLocationService();
            $locationService->deleteLocation($locationService->loadLocation($rootId));
            self::assertSame([], $this->findLocations(LocationGateway::CONTENT_TREE_TABLE, $contentIds));
        } finally {
            $transactions->rollBack();
        }

        $left = $this->findLocations(LocationGateway::CONTENT_TREE_TABLE, $contentIds);
        self::assertCount(count($contentIds), $left);
        $this->assertStoredCompletely($contentIds, $left, false);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideTrashInterruptions(): iterable
    {
        yield 'killed after the first part' => [false];
        yield 'killed inside of the second part' => [true];
    }

    #[DataProvider('provideTrashInterruptions')]
    public function testTheNextAttemptEmptiesTheTrash(bool $isInsideOfAPart): void
    {
        [$rootId, $contentIds] = $this->createTree();
        $trashService = $this->getRepository()->getTrashService();
        $trashService->emptyTrash();
        $trashService->trash($this->getRepository()->getLocationService()->loadLocation($rootId));
        self::assertCount(count($contentIds), $this->storage->find(LocationGateway::TRASH_TABLE));

        $this->withShortTransactions(5, function () use ($trashService, $contentIds, $isInsideOfAPart): void {
            $this->runUntilKilled(function (Repository $repository): void {
                $permissionResolver = self::createStub(PermissionResolver::class);
                $permissionResolver->method('hasAccess')->willReturn(true);
                (new TrashService(
                    $repository,
                    $this->handler,
                    self::createStub(NameSchemaServiceInterface::class),
                    self::createStub(PermissionCriterionResolver::class),
                    $permissionResolver,
                    self::createStub(ProxyDomainMapperInterface::class)
                ))->emptyTrash();
            }, $isInsideOfAPart);

            $left = $this->findLocations(LocationGateway::TRASH_TABLE, $contentIds);
            self::assertCount(count($contentIds) - self::PART, $left);
            self::assertSame(
                $this->sort(array_column($left, 'contentobject_id')),
                $this->findContentIds($contentIds),
                'Exactly the content that is still in the trash exists'
            );

            $this->tryUntilFree(static function () use ($trashService): void {
                $trashService->emptyTrash();
            });
        });

        self::assertSame([], $this->storage->find(LocationGateway::TRASH_TABLE));
        self::assertSame([], $this->findContentIds($contentIds));
    }

    /**
     * @return array{int, int[]} id of the uppermost location, ids of all nine contents
     */
    private function createTree(): array
    {
        $root = $this->createFolder(['eng-GB' => 'Root'], 2);
        $contentIds = [$root->id];
        for ($i = 0; $i < 4; ++$i) {
            $child = $this->createFolder(['eng-GB' => "Child $i"], $root->contentInfo->getMainLocationId());
            $grandchild = $this->createFolder(
                ['eng-GB' => "Grandchild $i"],
                $child->contentInfo->getMainLocationId()
            );
            array_push($contentIds, $child->id, $grandchild->id);
        }

        return [(int)$root->contentInfo->getMainLocationId(), $this->sort($contentIds)];
    }

    /**
     * @param callable(Repository): void $remove
     */
    private function runUntilKilled(
        callable $remove,
        bool $isInsideOfAPart
    ): void {
        $processId = pcntl_fork();
        if ($processId === 0) {
            $kill = static function (): void {
                posix_kill((int)getmypid(), SIGKILL);
            };
            try {
                $commits = 0;
                $repository = self::createStub(Repository::class);
                $repository->method('beginTransaction')->willReturnCallback(
                    $this->handler->transactionHandler()->beginTransaction(...)
                );
                $repository->method('commit')->willReturnCallback(
                    function () use (&$commits, $isInsideOfAPart, $kill): void {
                        if (++$commits === 2) {
                            $kill();
                        }
                        $this->handler->transactionHandler()->commit();
                        if (!$isInsideOfAPart) {
                            $kill();
                        }
                    }
                );
                $remove($repository);
                fwrite(STDERR, 'The removal was not divided' . PHP_EOL);
            } catch (Throwable $e) {
                fwrite(STDERR, $e . PHP_EOL);
            }
            // Never go on with the other tests here. The parent expects another signal
            posix_kill((int)getmypid(), SIGTERM);
            exit(1);
        }

        pcntl_waitpid($processId, $status);
        self::assertTrue(pcntl_wifsignaled($status), 'The process was not killed, its error was printed above');
        self::assertSame(SIGKILL, pcntl_wtermsig($status), 'The process failed, its error was printed above');
    }

    /**
     * @param callable(): void $attempt
     */
    private function tryUntilFree(callable $attempt): void
    {
        for ($i = 0; ; ++$i) {
            try {
                $attempt();

                return;
            } catch (TransactionConflictException $e) {
                if ($i === 30) {
                    throw $e;
                }
                sleep(1);
            }
        }
    }

    /**
     * @param int[] $contentIds all contents of the tree
     * @param array<int, array<string, mixed>> $left the locations that are left, by id
     */
    private function assertStoredCompletely(
        array $contentIds,
        array $left,
        bool $isTrashed
    ): void {
        $leftIds = $this->sort(array_column($left, 'contentobject_id'));
        $trashedIds = $this->sort(
            array_column($this->findLocations(LocationGateway::TRASH_TABLE, $contentIds), 'contentobject_id')
        );
        $removedIds = $this->sort(array_diff($contentIds, $leftIds));
        self::assertSame($isTrashed ? $removedIds : [], $trashedIds);

        $existingIds = $isTrashed ? $contentIds : $leftIds;
        self::assertSame($existingIds, $this->findContentIds($contentIds));
        foreach ([ContentGateway::CONTENT_VERSION_TABLE, ContentGateway::CONTENT_FIELD_TABLE] as $table) {
            $ids = $this->storage->findColumn(
                $table,
                'contentobject_id',
                ['contentobject_id' => ['in' => $contentIds]]
            );
            self::assertSame($existingIds, $this->sort(array_unique($ids)), $table);
        }

        $actions = array_map(static fn (int $id): string => 'eznode:' . $id, array_keys($left));
        $addresses = $this->storage->findColumn(UrlAliasGateway::TABLE, 'action', ['action' => ['in' => $actions]]);
        self::assertCount(count($left), array_unique($addresses), 'Every location that is left has its address');
    }

    /**
     * @param int[] $contentIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function findLocations(
        string $table,
        array $contentIds
    ): array {
        return array_column(
            $this->storage->find($table, ['contentobject_id' => ['in' => $contentIds]]),
            null,
            'node_id'
        );
    }

    /**
     * @param int[] $contentIds
     *
     * @return int[]
     */
    private function findContentIds(array $contentIds): array
    {
        return $this->sort(
            $this->storage->findColumn(ContentGateway::CONTENT_ITEM_TABLE, 'id', ['id' => ['in' => $contentIds]])
        );
    }

    /**
     * @param array<int|string> $ids
     *
     * @return int[]
     */
    private function sort(array $ids): array
    {
        $ids = array_map('intval', $ids);
        sort($ids);

        return $ids;
    }
}
