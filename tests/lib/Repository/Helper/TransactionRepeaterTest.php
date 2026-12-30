<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Repository\Helper;

use Ibexa\Core\Repository\Helper\TransactionRepeater;
use Ibexa\Core\Repository\Repository;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionTooLongException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

#[CoversClass(TransactionRepeater::class)]
final class TransactionRepeaterTest extends TestCase
{
    public function testRunsAgainAfterAConflict(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->expects($this->exactly(3))->method('beginTransaction');
        $repository->expects($this->exactly(2))->method('rollback');
        $repository->expects($this->once())->method('commit');

        $runs = 0;
        $result = (new TransactionRepeater($repository))->run(static function () use (&$runs): string {
            if (++$runs < 3) {
                throw new TransactionConflictException('Write conflict');
            }

            return 'stored';
        });

        self::assertSame('stored', $result);
        self::assertSame(3, $runs);
    }

    public function testRunsAgainWhenTheCommitIsRefused(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->expects($this->once())->method('rollback');
        $commits = 0;
        $repository->expects($this->exactly(2))->method('commit')->willReturnCallback(
            static function () use (&$commits): void {
                if (++$commits === 1) {
                    throw new RuntimeException('Conflict', 0, new TransactionConflictException('Conflict'));
                }
            }
        );

        self::assertSame(1, (new TransactionRepeater($repository))->run(static fn (): int => 1));
    }

    public function testGivesUpAfterTheLastAttempt(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->expects($this->exactly(TransactionRepeater::ATTEMPTS))->method('rollback');
        $repository->expects($this->never())->method('commit');

        $this->assertFails($repository, new TransactionConflictException('Write conflict'));
    }

    /**
     * The repository wraps what a commit answers. The caller gets the same wrapped error as without repeating.
     */
    public function testTheErrorOfTheLastRefusedCommitReachesTheCaller(): void
    {
        $repository = $this->createMock(Repository::class);
        $errors = [];
        $repository->expects($this->exactly(TransactionRepeater::ATTEMPTS))->method('commit')->willReturnCallback(
            static function () use (&$errors): void {
                throw $errors[] = new RuntimeException('Conflict', 0, new TransactionConflictException('Conflict'));
            }
        );

        try {
            (new TransactionRepeater($repository))->run(static fn (): int => 1);
            self::fail('The error is lost');
        } catch (RuntimeException $e) {
            self::assertSame($errors[TransactionRepeater::ATTEMPTS - 1], $e);
        }
    }

    public function testWithoutAConflictItIsOneTransaction(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->expects($this->once())->method('beginTransaction');
        $repository->expects($this->once())->method('commit');
        $repository->expects($this->never())->method('rollback');

        self::assertSame(1, (new TransactionRepeater($repository))->run(static fn (): int => 1));
    }

    public function testWithinAnotherTransactionItRunsOnce(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->method('internalIsInTransaction')->willReturn(true);
        $repository->expects($this->once())->method('beginTransaction');
        $repository->expects($this->once())->method('rollback');

        $this->assertFails($repository, new TransactionConflictException('Write conflict'));
    }

    public function testOtherErrorsAreNotRepeated(): void
    {
        foreach ([new LogicException('Wrong'), new TransactionTooLongException('Too long')] as $error) {
            $repository = $this->createMock(Repository::class);
            $repository->expects($this->once())->method('beginTransaction');
            $repository->expects($this->once())->method('rollback');

            $this->assertFails($repository, $error);
        }
    }

    private function assertFails(
        Repository $repository,
        Throwable $error
    ): void {
        try {
            (new TransactionRepeater($repository))->run(static fn (): never => throw $error);
        } catch (Throwable $e) {
            self::assertSame($error, $e);

            return;
        }
        self::fail('The error is lost');
    }
}
