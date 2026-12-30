<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb;

use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\CollectionProvider;

/**
 * @internal
 */
final class CollectionDefinitionsFactory
{
    /**
     * @param iterable<CollectionProvider> $providers of packages with own collections
     */
    public static function create(iterable $providers): CollectionDefinitions
    {
        $collections = [];
        foreach ($providers as $provider) {
            $collections += $provider->getCollections();
        }

        return new CollectionDefinitions($collections);
    }
}
