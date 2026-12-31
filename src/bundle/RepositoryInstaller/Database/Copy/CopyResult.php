<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

final readonly class CopyResult
{
    /**
     * @param array<string, int> $rows number of rows by table
     * @param list<string> $notes what the administrator should know about the new database
     * @param list<string> $problems values that do not fit, found by a dry run
     * @param list<string> $changedTables tables with another number of rows at the end than in the copy
     */
    public function __construct(
        public string $source,
        public string $target,
        public array $rows,
        public array $notes,
        public array $problems,
        public array $changedTables,
        public bool $isShared
    ) {}
}
