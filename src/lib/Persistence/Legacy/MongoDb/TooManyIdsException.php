<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb;

use RuntimeException;

/**
 * A query would be larger than MongoDB accepts, because too many items fit a part of a search.
 */
final class TooManyIdsException extends RuntimeException
{
    public static function create(
        int $number,
        int $limit
    ): self {
        return new self(sprintf(
            'The query needs a list of %d ids, MongoDB takes up to %d in one query. Use narrower criteria, or a search'
                . ' engine such as Solr or Elasticsearch.',
            $number,
            $limit
        ));
    }
}
