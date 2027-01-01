<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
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
     * @param bool $isUsedByExponential the setting "ibexa.shared_database.used_by_exponential"
     */
    public static function getReasonToStop(
        Connection $connection,
        bool $isUsedByExponential
    ): ?string {
        if ($isUsedByExponential && ExponentialDatabase::hasOwnTables($connection)) {
            return 'The settings say that Exponential uses this database. An installation would delete data of it. '
                . 'Use an empty database. If Exponential does not use this one any more, remove '
                . '"ibexa.shared_database.used_by_exponential". Nothing was changed.';
        }
        if (ExponentialDatabase::isUsedBy($connection)) {
            return 'This database belongs to an Exponential installation. An installation of the platform would delete '
                . 'data of it. Use an empty database. To convert the database for this version for good, run '
                . '"exponential:database:convert", which explains the steps. Nothing was changed.';
        }

        return null;
    }

    /**
     * The content items in a database Exponential recorded its version in, whether the platform recorded its release as
     * well or not. The installer of the platform never writes the version of Exponential, so the content is not what an
     * earlier installation has left: it was made in Exponential, or Exponential works on it.
     *
     * @throws Exception
     */
    public static function countContentItemsOfExponential(Connection $connection): int
    {
        $isVersionRecorded = false;
        // The migrations of this version give the tables the second name
        foreach (['ezsite_data', 'ibexa_site_data'] as $table) {
            $isVersionRecorded = $isVersionRecorded || (
                ExponentialDatabase::hasTables($connection, [$table])
                && (int)$connection->fetchOne("SELECT COUNT(*) FROM $table WHERE name = 'ezpublish-version'") > 0
            );
        }
        if (!$isVersionRecorded) {
            return 0;
        }

        $contentItems = 0;
        foreach (['ezcontentobject', 'ibexa_content'] as $table) {
            if (ExponentialDatabase::hasTables($connection, [$table])) {
                $contentItems += (int)$connection->fetchOne("SELECT COUNT(*) FROM $table");
            }
        }

        return $contentItems;
    }
}
