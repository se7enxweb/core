<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;

/**
 * What {@see SqlDatabaseCheck} has to ask each SQL database in its own words. Everything here only reads.
 *
 * @internal
 */
interface SqlEngineCheck
{
    /**
     * The product behind the connection, which may be another one than the driver is made for.
     *
     * @throws Exception
     */
    public function describe(Connection $connection): DatabaseDescription;

    /**
     * The oldest version the tests of the platform run on, null when there is no fixed one.
     */
    public function getOldestTestedVersion(DatabaseDescription $database): ?string;

    /**
     * @return iterable<CheckResult>
     *
     * @throws Exception
     */
    public function checkCharacterSet(Connection $connection): iterable;

    /**
     * Rights of the user, and whether the server can save and undo at all.
     *
     * @return iterable<CheckResult>
     *
     * @throws Exception
     */
    public function checkRights(
        Connection $connection,
        CheckPurpose $purpose
    ): iterable;
}
