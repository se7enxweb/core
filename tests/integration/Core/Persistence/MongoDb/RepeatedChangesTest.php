<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\MongoDb;

use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Contracts\Core\Persistence\TransactionHandler;
use Ibexa\Contracts\Core\Repository\Events\Content\PublishVersionEvent;
use Ibexa\Contracts\Core\Repository\Events\User\CreateUserEvent;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Core\Persistence\Cache\Handler;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use Ibexa\Tests\Core\Repository\Parallel\ParallelProcessList;
use Ibexa\Tests\Integration\Core\Repository\Parallel\BaseParallelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Throwable;

/**
 * Another program changes for a second what a publication needs, too. MongoDB refuses to wait for it.
 */
final class RepeatedChangesTest extends BaseParallelTestCase
{
    private const int HELD_MICROSECONDS = 1000000;

    /** @var string[] */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (MongoDbDriver::getUrl($this->getRawDatabaseConnection()) === null) {
            self::markTestSkipped('The database is an SQL one');
        }
    }

    public function testARepeatedPublicationIsAnnouncedOnce(): void
    {
        $parentAddress = $this->getParentAddress($this->createFolder(['eng-GB' => 'First'], 2)->contentInfo);
        $draft = $this->createDraft('Second');
        $this->collectEvents();

        $this->whileAddressIsHeld($parentAddress, 'second', function () use ($draft): void {
            $start = microtime(true);
            $this->getRepository(false)->getContentService()->publishVersion($draft->versionInfo);
            self::assertGreaterThan(0.5, microtime(true) - $start, 'The publication met no conflict');
        });

        self::assertSame([PublishVersionEvent::class], $this->events);
        $contentService = $this->getRepository(false)->getContentService();
        self::assertTrue($contentService->loadVersionInfoById($draft->id)->isPublished());
        self::assertCount(1, $this->getStoredRows()->find('ibexa_content_tree', ['contentobject_id' => $draft->id]));
    }

    public function testARepeatedUserIsStoredAndAnnouncedOnce(): void
    {
        $userService = $this->getRepository()->getUserService();
        $group = $userService->loadUserGroup(4);
        $create = static function (string $name) use ($userService, $group): Content {
            $struct = $userService->newUserCreateStruct(
                $name,
                $name . '@example.com',
                'Repeated-Password-1',
                'eng-GB'
            );
            $struct->setField('first_name', 'Repeated');
            $struct->setField('last_name', $name);

            return $userService->createUser($struct, [$group]);
        };
        $parentAddress = $this->getParentAddress($create('one')->contentInfo);
        $contents = count($this->getStoredRows()->find('ibexa_content', []));
        $this->collectEvents();

        $this->whileAddressIsHeld($parentAddress, 'repeated-two', static function () use ($create): void {
            $start = microtime(true);
            $create('two');
            self::assertGreaterThan(0.5, microtime(true) - $start, 'Creating the user met no conflict');
        });

        self::assertSame([CreateUserEvent::class], $this->events);
        self::assertCount($contents + 1, $this->getStoredRows()->find('ibexa_content', []));
        self::assertCount(1, $this->getStoredRows()->find('ibexa_user', ['login' => 'two']));
    }

    /**
     * SQL waits for such a change and publishes then. The change is kept.
     */
    public function testAContentGetsAnotherSectionWhileItIsPublished(): void
    {
        $contentService = $this->getRepository()->getContentService();
        $contentInfo = $this->createFolder(['eng-GB' => 'Folder'], 2)->contentInfo;
        $draft = $contentService->createContentDraft($contentInfo);

        $this->whileAnotherTransactionWaits(
            static function (Connection $other) use ($contentInfo): void {
                $other->update('ezcontentobject', ['id' => $contentInfo->id], ['$set' => ['section_id' => 3]]);
            },
            true,
            static function () use ($contentService, $draft): void {
                $start = microtime(true);
                $contentService->publishVersion($draft->versionInfo);
                self::assertGreaterThan(0.5, microtime(true) - $start, 'The publication met no conflict');
            }
        );

        $rows = $this->getStoredRows()->find('ibexa_content', ['id' => $contentInfo->id]);
        self::assertSame([3, 2], [(int)$rows[0]['section_id'], (int)$rows[0]['current_version']]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideWaysToStartATransaction(): iterable
    {
        yield 'on the repository' => ['repository'];
        yield 'on the transaction handler' => [Handler::class];
        yield 'on the connection' => [Connection::class];
    }

    #[DataProvider('provideWaysToStartATransaction')]
    public function testTheTransactionOfTheCallerIsNotRepeated(string $startedOn): void
    {
        $firstFolder = $this->createFolder(['eng-GB' => 'First'], 2)->contentInfo;
        $parentAddress = $this->getParentAddress($firstFolder);
        $draft = $this->createDraft('Second');
        $this->collectEvents();
        $contentService = $this->getRepository(false)->getContentService();
        $transactions = $this->getTransactions($startedOn);
        $rows = $this->getStoredRows();

        $this->whileAddressIsHeld(
            $parentAddress,
            'second',
            static function () use ($transactions, $contentService, $rows, $draft, $firstFolder): void {
                $transactions->beginTransaction();
                try {
                    $rows->update('ibexa_content', ['id' => $firstFolder->id], ['name' => 'Of the caller']);
                    $start = microtime(true);
                    $error = self::getError(
                        static fn (): Content => $contentService->publishVersion($draft->versionInfo)
                    );
                    $seconds = microtime(true) - $start;
                    self::assertInstanceOf(TransactionConflictException::class, $error);
                    self::assertLessThan(0.5, $seconds, 'It ran more than once');
                    // Everything or nothing
                    self::assertInstanceOf(RuntimeException::class, self::getError($transactions->commit(...)));
                } finally {
                    $transactions->rollBack();
                }
            }
        );

        self::assertSame([], $this->events);
        self::assertSame('First', $rows->find('ibexa_content', ['id' => $firstFolder->id])[0]['name']);
        $versions = $rows->find('ibexa_content_version', ['contentobject_id' => $draft->id]);
        self::assertSame([VersionInfo::STATUS_DRAFT], array_map('intval', array_column($versions, 'status')));
    }

    /**
     * @param callable(): mixed $change
     */
    private static function getError(callable $change): ?Throwable
    {
        try {
            $change();
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }

    private function getTransactions(string $startedOn): Repository | TransactionHandler | Connection
    {
        $transactions = $startedOn === 'repository'
            ? $this->getRepository(false)
            : $this->getSetupFactory()->getServiceContainer()->get($startedOn);
        if ($transactions instanceof Handler) {
            $transactions = $transactions->transactionHandler();
        }
        self::assertTrue(
            $transactions instanceof Repository
            || $transactions instanceof TransactionHandler
            || $transactions instanceof Connection
        );

        return $transactions;
    }

    private function createDraft(string $name): Content
    {
        $repository = $this->getRepository(false);
        $contentService = $repository->getContentService();
        $struct = $contentService->newContentCreateStruct(
            $repository->getContentTypeService()->loadContentTypeByIdentifier('folder'),
            'eng-GB'
        );
        $struct->setField('name', $name);

        return $contentService->createContent(
            $struct,
            [$repository->getLocationService()->newLocationCreateStruct(2)]
        );
    }

    private function getParentAddress(ContentInfo $contentInfo): int
    {
        $addresses = $this->getStoredRows()->find(
            'ibexa_url_alias_ml',
            ['action' => 'eznode:' . $contentInfo->getMainLocationId()]
        );
        self::assertCount(1, $addresses);

        return (int)$addresses[0]['parent'];
    }

    private function collectEvents(): void
    {
        $dispatcher = $this->getSetupFactory()->getServiceContainer()->get(EventDispatcher::class);
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);
        foreach ([PublishVersionEvent::class, CreateUserEvent::class] as $event) {
            $dispatcher->addListener($event, function () use ($event): void {
                $this->events[] = $event;
            });
        }
    }

    /**
     * @param callable(): void $change runs while another transaction has stored the address, but not committed it
     */
    private function whileAddressIsHeld(
        int $parentAddress,
        string $address,
        callable $change
    ): void {
        $this->whileAnotherTransactionWaits(
            static function (Connection $other) use ($parentAddress, $address): void {
                $other->insert('ezurlalias_ml', [
                    'parent' => $parentAddress,
                    'text_md5' => md5($address),
                    'text' => $address,
                    'id' => 999999,
                    'link' => 999999,
                ]);
            },
            false,
            $change
        );
    }

    /**
     * @param callable(Connection): void $otherChange
     * @param callable(): void $change
     */
    private function whileAnotherTransactionWaits(
        callable $otherChange,
        bool $isCommitted,
        callable $change
    ): void {
        $url = (string)MongoDbDriver::getUrl($this->getRawDatabaseConnection());
        [$write, $read] = $this->createGate();
        $processList = new ParallelProcessList();
        $this->addParallelProcess(
            $processList,
            static function () use ($url, $otherChange, $isCommitted, $write): void {
                $other = new Connection(ConnectionSettings::fromUrl($url));
                $other->beginTransaction();
                $otherChange($other);
                fwrite($write, '1');
                usleep(self::HELD_MICROSECONDS);
                $isCommitted ? $other->commit() : $other->rollBack();
            }
        );
        $this->runParallelProcesses($processList, static function () use ($read, $change): void {
            stream_set_timeout($read, 30);
            self::assertSame('1', fread($read, 1));
            $change();
        });
    }
}
