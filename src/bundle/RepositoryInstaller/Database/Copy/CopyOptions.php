<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

final readonly class CopyOptions
{
    /**
     * @param bool $isDryRun reads and converts every row, and writes nothing
     * @param bool $isResumed goes on with a copy that was interrupted
     * @param bool $isExponentialIncluded copies a database that an Exponential installation uses too
     */
    public function __construct(
        public bool $isDryRun = false,
        public bool $isResumed = false,
        public bool $isExponentialIncluded = false
    ) {}
}
