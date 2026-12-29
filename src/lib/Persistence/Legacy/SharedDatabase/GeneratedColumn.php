<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Schema\Column;

/**
 * Tells whether the database gives a column its number by itself.
 *
 * Doctrine only knows identity columns. Exponential numbers the rows with a sequence as the default of the column on the
 * databases that have sequences.
 *
 * @internal
 */
final class GeneratedColumn
{
    private function __construct() {}

    public static function isGenerated(Column $column): bool
    {
        $default = $column->getDefault();

        return $column->getAutoincrement()
            || (is_string($default) && preg_match('/\bnextval\b/i', $default) === 1);
    }
}
