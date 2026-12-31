<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Database\Copy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use Generator;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopyRefusedException;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\OracleCopyEngine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OracleCopyEngine::class)]
final class OracleCopyEngineTest extends TestCase
{
    public function testSaysWhatToDoWhenTheOldRowsAreGone(): void
    {
        $this->expectException(CopyRefusedException::class);
        $this->expectExceptionMessage('have an administrator raise UNDO_RETENTION');

        $this->readRows([[1, 'a']], $this->createDriverException(1555));
    }

    public function testNamesAChangedTable(): void
    {
        $this->expectException(CopyRefusedException::class);
        $this->expectExceptionMessage('changed the definition of a table');

        $this->readRows([], $this->createDriverException(1466));
    }

    public function testKeepsOtherErrors(): void
    {
        $exception = $this->createDriverException(942);
        $this->expectExceptionObject($exception);

        $this->readRows([[1, 'a']], $exception);
    }

    /**
     * The extension returns false for a long text it could not read, and only gives a warning.
     */
    public function testStopsAtALongTextThatWasNotRead(): void
    {
        self::assertSame([[1, null], [2, 0], [3, '']], $this->readRows([[1, null], [2, 0], [3, '']]));

        $this->expectException(CopyRefusedException::class);
        $this->expectExceptionMessage('did not return a long text or a binary value');
        $this->readRows([[1, 'a'], [2, false]]);
    }

    /**
     * @param list<list<mixed>> $rows
     *
     * @return list<list<mixed>>
     */
    private function readRows(
        array $rows,
        ?DriverException $exception = null
    ): array {
        $connection = self::createStub(Connection::class);
        $connection->method('iterateNumeric')->willReturnCallback(static function () use ($rows, $exception): Generator {
            yield from $rows;
            if ($exception !== null) {
                throw $exception;
            }
        });

        $result = [];
        foreach ((new OracleCopyEngine())->readRows($connection, 'SELECT * FROM a_table') as $row) {
            $result[] = $row;
        }

        return $result;
    }

    private function createDriverException(int $code): DriverException
    {
        return new DriverException(new class('An error of the server', null, $code) extends AbstractException {}, null);
    }
}
