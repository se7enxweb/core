<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

/**
 * Tells whether the platform can work with the configured database. There is one class for each kind of database, with
 * the service tag "ibexa.database.check"; {@see DatabaseReadiness} finds the one to ask.
 *
 * A check only reads. It neither changes the database nor creates one.
 */
interface DatabaseCheck
{
    /**
     * Whether the configured database is one this class knows. Does not connect to it.
     */
    public function supports(): bool;

    /**
     * Never throws: without a connection it tells what the settings say.
     */
    public function getDatabase(): DatabaseDescription;

    /**
     * Never throws because of the database: a server that does not answer is a result like any other.
     *
     * @return iterable<CheckResult>
     */
    public function check(CheckPurpose $purpose): iterable;
}
