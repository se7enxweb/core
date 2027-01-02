<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;

/**
 * Tells why the platform must not be installed in a database: Exponential works on it, and an installation replaces
 * tables and data.
 *
 * It recognizes the database as the migrations do, but has to be asked before the installation changes anything.
 *
 * @internal
 */
final class ExponentialDatabaseCheck
{
    /**
     * @param bool $isUsedByExponential the setting "ibexa.shared_database.used_by_exponential", which
     *                                  "exponential_root" implies
     */
    public static function getReasonToStop(
        Connection $connection,
        bool $isUsedByExponential
    ): ?string {
        if ($isUsedByExponential && ExponentialDatabase::hasOwnTables($connection)) {
            return 'The settings say that Exponential uses this database. An installation would delete data of it. '
                . 'Use an empty database. If Exponential does not use this one any more, remove '
                . '"ibexa.shared_database.used_by_exponential" or "exponential_root". Nothing was changed.';
        }
        if (ExponentialDatabase::isUsedBy($connection)) {
            return 'This database belongs to an Exponential installation. An installation of the platform would delete '
                . 'data of it. Use an empty database, or "exponential:database:adopt" to share this one. To convert the '
                . 'database for this version for good, run "exponential:database:convert", which explains the steps. Nothing was changed.';
        }
        if (ExponentialDatabase::hasContentOfExponential($connection)) {
            return 'This database has the tables of Exponential, and the versions of both Exponential and the platform '
                . 'are on record. An installation could delete data of Exponential. Use an empty database. If Exponential '
                . 'does not use this one any more, upgrade it with "ibexa:doctrine:migrations:migrate". Nothing was changed.';
        }

        return null;
    }
}
