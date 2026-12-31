<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Cache\Warmer;

use Ibexa\Contracts\DoctrineSchema\Exception\SqlOnMongoDbException;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/**
 * Leaves out what another warmer of an SQL database prepares, when the database is MongoDB.
 *
 * Doctrine asks the database for its product to prepare the description of the entities. The address of the database is
 * known only at runtime, so the warmer cannot be left out of the container.
 *
 * @internal
 */
final readonly class SqlCacheWarmer implements CacheWarmerInterface
{
    public function __construct(
        private CacheWarmerInterface $warmer
    ) {}

    public function isOptional(): bool
    {
        return $this->warmer->isOptional();
    }

    public function warmUp(
        string $cacheDir,
        ?string $buildDir = null
    ): array {
        try {
            return $this->warmer->warmUp($cacheDir, $buildDir);
        } catch (SqlOnMongoDbException) {
            return [];
        }
    }
}
