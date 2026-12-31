<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Search\Legacy\Content\Common\Gateway\SortClauseHandler\Random;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\SortClauseHandler\AbstractRandom;

class OracleRandom extends AbstractRandom
{
    public function supportsPlatform(AbstractPlatform $platform): bool
    {
        return $platform instanceof OraclePlatform;
    }

    public function getRandomFunctionName(?int $seed): string
    {
        if ($seed === null) {
            return 'DBMS_RANDOM.VALUE';
        }

        // DBMS_RANDOM takes no seed in a query; the hash is another order for each seed, and the same one every time
        return sprintf('ORA_HASH(c.id, 4294967295, %d)', $seed & 0xFFFFFFFF);
    }
}
