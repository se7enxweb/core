<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb\Search;

/**
 * The same tests with so low a limit that the ways for large results are used.
 */
final class LocationSearchOfLargeResultTest extends LocationSearchTest
{
    protected function getFew(): int
    {
        return 4;
    }
}
