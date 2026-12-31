<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Sqlite;

use Doctrine\DBAL\Schema\Table;

/**
 * Exponential up to 6.0.14 inserts a row without its id and numbers it right after that, in the same transaction.
 * SQLite numbers rows itself only if the id is the whole key, so in the other tables the id must not be mandatory,
 * as in Exponential's own schema.
 *
 * @internal
 */
final class OptionalIds
{
    public static function allowRowsWithoutId(Table $table): void
    {
        $primaryKey = $table->hasPrimaryKey() ? $table->getPrimaryKey() : null;
        if ($primaryKey === null || count($primaryKey->getColumns()) < 2) {
            return;
        }

        foreach ($table->getColumns() as $column) {
            if ($column->getAutoincrement()) {
                $column->setNotnull(false);
            }
        }
    }
}
