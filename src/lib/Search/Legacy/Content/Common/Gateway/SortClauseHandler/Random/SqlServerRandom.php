<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Search\Legacy\Content\Common\Gateway\SortClauseHandler\Random;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\SortClauseHandler\AbstractRandom;

class SqlServerRandom extends AbstractRandom
{
    public function supportsPlatform(AbstractPlatform $platform): bool
    {
        return $platform instanceof SQLServerPlatform;
    }

    public function getRandomFunctionName(?int $seed): string
    {
        if ($seed === null) {
            // RAND() gives every row of a query the same number
            return 'CHECKSUM(NEWID())';
        }

        // RAND() takes a seed, but no other one for each row; the hash is another order for each seed, and the same one
        // every time
        return sprintf("HASHBYTES('SHA2_256', CONCAT('%d-', c.id))", $seed);
    }
}
