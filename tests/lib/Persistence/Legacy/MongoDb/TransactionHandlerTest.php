<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\TransactionHandler;
use Ibexa\DoctrineSchema\MongoDb\Exception\MongoDbException;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(TransactionHandler::class)]
final class TransactionHandlerTest extends BaseGatewayComparisonTestCase
{
    private TransactionHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handler = new TransactionHandler($this->storage->getConnection());
    }

    public function testRollbackWithoutATransactionIsRefused(): void
    {
        $this->expectException(MongoDbException::class);
        $this->handler->rollback();
    }

    public function testCommitWithoutATransactionDoesNotAllowARollback(): void
    {
        $this->assertFails($this->handler->commit(...));
        $this->assertFails($this->handler->rollback(...));
    }

    public function testASecondRollbackIsRefused(): void
    {
        $this->handler->beginTransaction();
        $this->handler->rollback();
        $this->assertFails($this->handler->rollback(...));
    }

    /**
     * The transaction is over then. Whoever started it rolls it back as after any other error, once.
     */
    public function testRollbackAfterARefusedCommit(): void
    {
        $this->refuseCommit();
        $this->handler->rollback();

        self::assertFalse($this->handler->isTransactionActive());
        self::assertNotSame('Changed', $this->getName());
        $this->assertFails($this->handler->rollback(...));
    }

    public function testTheTransactionAfterARefusedCommitIsRolledBack(): void
    {
        $this->refuseCommit();
        $this->storage->getConnection()->beginTransaction();
        $this->rename();
        $this->handler->rollback();

        self::assertFalse($this->handler->isTransactionActive());
        self::assertNotSame('Changed', $this->getName());
    }

    private function refuseCommit(): void
    {
        $this->handler->beginTransaction();
        $this->rename();
        // The server ends the transaction, as when it took too long
        MongoDbDatabase::openAgain()->getConnection()->runOutsideTransaction(['killAllSessions' => []]);
        $this->assertFails($this->handler->commit(...));
    }

    private function rename(): void
    {
        $this->storage->update(ContentGateway::CONTENT_ITEM_TABLE, ['id' => 10], ['name' => 'Changed']);
    }

    private function getName(): string
    {
        return $this->storage->findOne(ContentGateway::CONTENT_ITEM_TABLE, ['id' => 10])['name'] ?? '';
    }

    /**
     * @param callable(): void $call
     */
    private function assertFails(callable $call): void
    {
        try {
            $call();
        } catch (MongoDbException) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('It was accepted');
    }
}
