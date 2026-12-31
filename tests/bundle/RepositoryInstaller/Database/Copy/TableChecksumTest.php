<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Database\Copy;

use Ibexa\Bundle\RepositoryInstaller\Database\Copy\TableChecksum;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(TableChecksum::class)]
final class TableChecksumTest extends TestCase
{
    public function testTheOrderOfTheRowsDoesNotMatter(): void
    {
        self::assertSame(
            $this->getChecksum([['1', 'a'], ['2', 'b'], ['3', null]]),
            $this->getChecksum([['3', null], ['1', 'a'], ['2', 'b']])
        );
    }

    /**
     * @param list<list<string|null>> $rows
     */
    #[DataProvider('provideOtherRows')]
    public function testEveryOtherContentHasAnotherChecksum(array $rows): void
    {
        self::assertNotSame($this->getChecksum([['ab', 'c'], ['', null]]), $this->getChecksum($rows));
    }

    /**
     * @return iterable<string, array{list<list<string|null>>}>
     */
    public static function provideOtherRows(): iterable
    {
        yield 'a row is missing' => [[['ab', 'c']]];
        yield 'a row is there twice' => [[['ab', 'c'], ['', null], ['', null]]];
        yield 'the border between two values moved' => [[['a', 'bc'], ['', null]]];
        yield 'NULL became an empty text' => [[['ab', 'c'], ['', '']]];
        yield 'NULL became the letter that stands for it' => [[['ab', 'c'], ['', 'N']]];
        yield 'two values changed places' => [[['c', 'ab'], ['', null]]];
        yield 'values of two rows changed places' => [[['', 'c'], ['ab', null]]];
    }

    /**
     * @param list<list<string|null>> $rows
     */
    private function getChecksum(array $rows): string
    {
        $checksum = new TableChecksum();
        foreach ($rows as $row) {
            $checksum->add($row);
        }
        self::assertSame(count($rows), $checksum->getRows());

        return (string)$checksum;
    }
}
