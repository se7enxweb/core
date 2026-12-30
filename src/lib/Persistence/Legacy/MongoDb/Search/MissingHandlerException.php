<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Repository\Exceptions\NotImplementedException;

/**
 * A criterion or sort clause of a site or a package has a handler for SQL only.
 */
final class MissingHandlerException extends NotImplementedException
{
    /**
     * @param string $asked class of the criterion or sort clause
     * @param string $interface what a handler for MongoDB implements
     * @param string $tag the tag of its service
     * @param string|null $sqlHandler class of the handler for SQL, when there is one
     */
    public static function create(
        string $asked,
        string $interface,
        string $tag,
        ?string $sqlHandler
    ): self {
        return new self(sprintf(
            '"%s" has no handler for MongoDB, the database of this site. %sWrite a class that implements "%s" and tag'
                . ' its service "%s".',
            $asked,
            $sqlHandler === null ? '' : sprintf('"%s" works with SQL only. ', $sqlHandler),
            $interface,
            $tag
        ));
    }
}
