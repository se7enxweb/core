<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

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
    private bool $isUsedByExponential = false;

    /**
     * Whether an Exponential outside the project uses the database, from "ibexa.shared_database.used_by_exponential".
     */
    public function setUsedByExponential(bool $isUsedByExponential): void
    {
        $this->isUsedByExponential = $isUsedByExponential;
    }

    /**
     * Stops before the tables Exponential works on get other names or contents.
     */
    private function abortIfUsedByExponential(): void
    {
        // The settings know it when the database also has a release entry of the platform
        $this->abortIf(
            $this->isUsedByExponential && ExponentialDatabase::hasOwnTables($this->connection),
            'The settings say that Exponential uses this database. It would stop working, so its tables were not changed. ' .
            'If it does not use the database any more, remove "ibexa.shared_database.used_by_exponential".'
        );
        $this->abortIf(
            ExponentialDatabase::isUsedBy($this->connection),
            'This database belongs to an Exponential installation, which would stop working. Its tables were not changed. ' .
            'A separate Exponential can share its database with version 4.6 of the platform, and with version 6 when ' .
            '"ibexa.shared_database.names" is "exponential". To convert the database for this version for good, also for ' .
            'the Exponential inside a Platform Legacy project, run "exponential:database:convert", which explains the steps.'
        );
    }
}
