<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

/**
 * A number for the content of a table that does not depend on the order of the rows, which databases sort differently.
 *
 * It finds what was lost, changed or added on the way. It is no protection against somebody who changes rows on purpose.
 *
 * @internal
 */
final class TableChecksum
{
    private int $rows = 0;

    /** @var array{int, int, int, int} */
    private array $sums = [0, 0, 0, 0];

    /**
     * @param list<string|null> $values
     */
    public function add(array $values): void
    {
        $row = '';
        foreach ($values as $value) {
            // With the length, so that "ab" and "c" differ from "a" and "bc"
            $row .= $value === null ? 'N' : strlen($value) . ':' . $value;
        }

        /** @var array{int, int, int, int} $parts */
        $parts = array_values((array)unpack('N4', hash('xxh128', $row, true)));
        foreach ($parts as $i => $part) {
            $this->sums[$i] = ($this->sums[$i] + $part) & 0xFFFFFFFF;
        }
        ++$this->rows;
    }

    public function getRows(): int
    {
        return $this->rows;
    }

    public function __toString(): string
    {
        return sprintf('%d-%08x%08x%08x%08x', $this->rows, ...$this->sums);
    }
}
