<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Repository\Helper;

use Ibexa\Contracts\Core\Repository\Repository as RepositoryInterface;
use Ibexa\Core\Repository\Repository;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionTooLongException;
use RuntimeException;
use Throwable;

/**
 * Runs a change in a transaction, and runs it again when another one changed the same data at the same time.
 *
 * SQL lets the second of two transactions wait. MongoDB refuses it at once and stores nothing of it. Only the outermost
 * transaction can be repeated: within another one, the conflict ends that one, too.
 *
 * @internal
 */
final class TransactionRepeater
{
    public const int ATTEMPTS = 10;

    private const int SHORTEST_WAIT_MICROSECONDS = 50000;
    private const int LONGEST_WAIT_MICROSECONDS = 150000;
    private const int LONGEST_WAIT_FACTOR = 5;

    public function __construct(private readonly RepositoryInterface $repository) {}

    /**
     * @template T
     *
     * @param callable(int): T $change gets the number of the attempt, from 1. It must read again what it depends on
     *
     * @return T
     */
    public function run(callable $change): mixed
    {
        $isOutermost = $this->repository instanceof Repository && !$this->repository->internalIsInTransaction();

        for ($attempt = 1; ; ++$attempt) {
            $this->repository->beginTransaction();
            try {
                $result = $change($attempt);
                $this->repository->commit();

                return $result;
            } catch (Throwable $e) {
                $canRunAgain = $isOutermost && $attempt < self::ATTEMPTS && $this->isConflict($e);
                $this->repository->rollback();
                if (!$canRunAgain) {
                    throw $e;
                }
            }
            usleep(
                random_int(self::SHORTEST_WAIT_MICROSECONDS, self::LONGEST_WAIT_MICROSECONDS)
                * min($attempt, self::LONGEST_WAIT_FACTOR)
            );
        }
    }

    private function isConflict(Throwable $e): bool
    {
        // Repository::commit() wraps what the database answers
        if (get_class($e) === RuntimeException::class && $e->getPrevious() !== null) {
            $e = $e->getPrevious();
        }

        return $e instanceof TransactionConflictException && !$e instanceof TransactionTooLongException;
    }
}
