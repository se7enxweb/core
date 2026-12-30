<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Core\Persistence\Legacy\Content\Mapper as ContentMapper;
use Ibexa\Core\Search\Legacy\Content\Handler;
use Ibexa\Tests\Core\Search\Legacy\Content\HandlerLocationSortTest;

class LocationSortTest extends HandlerLocationSortTest
{
    use SearchOnMongoDb;

    /**
     * @param array<string, mixed> $fullTextSearchConfiguration
     */
    protected function getContentSearchHandler(array $fullTextSearchConfiguration = []): Handler
    {
        return $this->createSearchHandler(
            self::createStub(ContentMapper::class),
            $this->getLocationMapperMock(),
            $fullTextSearchConfiguration
        );
    }
}
