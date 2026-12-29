<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Doctrine\DBAL\Driver\Middleware\AbstractResultMiddleware;
use Doctrine\DBAL\Driver\Result;

/**
 * Gives the renamed columns behind a "*" back under the names of the platform.
 *
 * @internal
 */
final class NamesResult extends AbstractResultMiddleware
{
    /**
     * @param array<string, string> $names stored column => platform column
     */
    public function __construct(
        Result $result,
        private readonly array $names
    ) {
        parent::__construct($result);
    }

    public function fetchAssociative(): array | false
    {
        $row = parent::fetchAssociative();

        return $row === false ? false : $this->rename($row);
    }

    public function fetchAllAssociative(): array
    {
        return array_map($this->rename(...), parent::fetchAllAssociative());
    }

    public function getColumnName(int $index): string
    {
        $name = parent::getColumnName($index);

        return $this->names[$name] ?? $name;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function rename(array $row): array
    {
        $renamed = [];
        foreach ($row as $name => $value) {
            $renamed[$this->names[$name] ?? $name] = $value;
        }

        return $renamed;
    }
}
