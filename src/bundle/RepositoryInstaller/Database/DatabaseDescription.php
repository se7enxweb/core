<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

final readonly class DatabaseDescription
{
    /**
     * @param string|null $version null when the server cannot be asked
     */
    public function __construct(
        public string $product,
        public ?string $version,
        public SupportLevel $level
    ) {}
}
