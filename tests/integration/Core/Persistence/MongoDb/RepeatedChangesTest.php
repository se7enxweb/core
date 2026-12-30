<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\MongoDb;

use Ibexa\Contracts\Core\Repository\Events\Content\PublishVersionEvent;
use Ibexa\Contracts\Core\Repository\Events\User\CreateUserEvent;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use Ibexa\Tests\Core\Repository\Parallel\ParallelProcessList;
use Ibexa\Tests\Integration\Core\Repository\Parallel\BaseParallelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Another program holds the address that a new content item gets, for a second. MongoDB refuses to wait for it.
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

    public function testTheTransactionOfTheCallerIsNotRepeated(): void
    {
        $parentAddress = $this->getParentAddress($this->createFolder(['eng-GB' => 'First'], 2)->contentInfo);
        $draft = $this->createDraft('Second');
        $this->collectEvents();
        $repository = $this->getRepository(false);

        $this->whileAddressIsHeld($parentAddress, 'second', static function () use ($repository, $draft): void {
            $repository->beginTransaction();
            try {
                $repository->getContentService()->publishVersion($draft->versionInfo);
                self::fail('The publication met no conflict');
            } catch (TransactionConflictException) {
                // The caller gets the conflict itself and decides what to do
            } finally {
                $repository->rollback();
            }
        });

        self::assertSame([], $this->events);
        self::assertTrue($repository->getContentService()->loadVersionInfoById($draft->id)->isDraft());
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
        $url = (string)MongoDbDriver::getUrl($this->getRawDatabaseConnection());
        [$write, $read] = $this->createGate();
        $processList = new ParallelProcessList();
        $this->addParallelProcess($processList, static function () use ($url, $parentAddress, $address, $write): void {
            $other = new Connection(ConnectionSettings::fromUrl($url));
            $other->beginTransaction();
            $other->insert('ezurlalias_ml', [
                'parent' => $parentAddress,
                'text_md5' => md5($address),
                'text' => $address,
                'id' => 999999,
                'link' => 999999,
            ]);
            fwrite($write, '1');
            usleep(self::HELD_MICROSECONDS);
            $other->rollBack();
        });
        $this->runParallelProcesses($processList, static function () use ($read, $change): void {
            stream_set_timeout($read, 30);
            self::assertSame('1', fread($read, 1));
            $change();
        });
    }
}
