<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;

/**
 * Keeps the migrations from changing the database of an Exponential installation.
 *
 * The check asks the database itself, right before the migration: it needs no setting, no command run before it, and
 * works for every way to run the migrations.
 *
 * @internal
 */
trait ExponentialDatabaseTrait
{
    /**
     * Stops before the tables Exponential works on get other names or contents.
     */
    private function abortIfUsedByExponential(): void
    {
        $this->abortIf(
            !$this->hasExponentialNames() && ExponentialDatabase::isUsedBy($this->connection),
            'This database belongs to an Exponential installation, which would stop working. Its tables were not changed. ' .
            'To use the database together with Exponential, set "ibexa.shared_database.names" to "exponential". ' .
            'To give it up for Exponential and convert it for the platform for good, make a backup, add a row with ' .
            'the name "ibexa-release" and the value "4.6" to the table "ezsite_data", and run the migrations again.'
        );
    }

    /**
     * True when the platform works on the tables of Exponential, whose names, contents and columns stay as they are.
     */
    private function hasExponentialNames(): bool
    {
        return NamesMiddleware::isUsedBy($this->connection);
    }
}
