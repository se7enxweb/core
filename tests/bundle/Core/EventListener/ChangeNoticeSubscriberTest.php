<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\EventListener;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\Core\EventListener\ChangeNoticeSubscriber;
use Ibexa\Contracts\Core\Repository\Events\Section\DeleteSectionEvent;
use Ibexa\Contracts\Core\Repository\Values\Content\Section;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ChangeNotice;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;
use Ibexa\Core\Persistence\Legacy\TransactionHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * With the transactions of a real database.
 */
#[CoversClass(ChangeNoticeSubscriber::class)]
final class ChangeNoticeSubscriberTest extends TestCase
{
    private Connection $connection;

    private TransactionHandler $transaction;

    private EventDispatcher $dispatcher;

    private int $notices = 0;

    private bool $isBroken = false;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE edits (id INTEGER)');
        $siteData = $this->createMock(SiteData::class);
        $siteData->method('replaceValue')->willReturnCallback(function (): void {
            self::assertFalse($this->connection->isTransactionActive(), 'Written within a transaction');
            if ($this->isBroken) {
                throw new RuntimeException('No right to write');
            }
            ++$this->notices;
        });
        $notice = new ChangeNotice($siteData);
        $this->transaction = new TransactionHandler($this->connection);
        $this->transaction->setChangeNotice($notice);
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addSubscriber(new ChangeNoticeSubscriber($notice, $this->transaction));
    }

    public function testAChangeIsAnnouncedAtOnce(): void
    {
        $this->change();
        self::assertSame(1, $this->notices);
    }

    public function testWaitsForTheOutermostCommit(): void
    {
        $this->transaction->beginTransaction();
        $this->transaction->beginTransaction();
        $this->change();
        $this->transaction->commit();
        $this->change();
        self::assertSame(0, $this->notices);

        $this->transaction->commit();
        self::assertSame(1, $this->notices);
    }

    public function testNothingIsAnnouncedAfterARollback(): void
    {
        $this->transaction->beginTransaction();
        $this->change();
        $this->transaction->rollback();
        $this->end();
        self::assertSame(0, $this->notices);
    }

    public function testACommitWithoutAChangeAnnouncesNothing(): void
    {
        $this->transaction->beginTransaction();
        $this->transaction->commit();
        $this->end();
        self::assertSame(0, $this->notices);
    }

    public function testAnErrorLeavesTheChangeSavedAndIsTriedAgainAtTheEnd(): void
    {
        $this->isBroken = true;
        $this->transaction->beginTransaction();
        $this->connection->insert('edits', ['id' => 1]);
        $this->change();
        $this->transaction->commit();
        self::assertSame(1, (int)$this->connection->fetchOne('SELECT COUNT(*) FROM edits'));

        $this->isBroken = false;
        $this->end();
        self::assertSame(1, $this->notices);
    }

    public function testACommitPastTheRepositoryIsAnnouncedAtTheEnd(): void
    {
        $this->connection->beginTransaction();
        $this->change();
        $this->connection->commit();
        self::assertSame(0, $this->notices);

        $this->dispatcher->dispatch(new Event(), ConsoleEvents::TERMINATE);
        self::assertSame(1, $this->notices);
    }

    public function testEveryEventExists(): void
    {
        foreach (array_keys(ChangeNoticeSubscriber::getSubscribedEvents()) as $event) {
            if (str_starts_with($event, 'Ibexa\\')) {
                self::assertTrue(class_exists($event), $event);
            }
        }
    }

    private function change(): void
    {
        $this->dispatcher->dispatch(new DeleteSectionEvent(new Section()));
    }

    private function end(): void
    {
        $this->dispatcher->dispatch(new Event(), KernelEvents::TERMINATE);
    }
}
