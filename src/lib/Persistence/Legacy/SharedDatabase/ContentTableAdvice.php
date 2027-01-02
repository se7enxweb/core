<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;

/**
 * Tells what to set when the platform uses the tables of Exponential, and only its own can have content: the case of a
 * new project that reads the settings of the Exponential it comes with.
 *
 * @internal
 */
final class ContentTableAdvice
{
    private const string PLATFORM_TABLE = 'ibexa_content';

    /**
     * @return string[] paragraphs, empty when the tables of Exponential have content or there are no others
     */
    public static function get(Connection $connection): array
    {
        // No query that can fail: it would end an open transaction on PostgreSQL
        if (
            ConnectionProvider::isMongoDb($connection)
            || !in_array(self::PLATFORM_TABLE, ExponentialDatabase::getUnreachableTableNames($connection), true)
            || self::hasContentOfExponential($connection)
        ) {
            return [];
        }

        return [
            'The platform is set to use the tables of Exponential ("ezcontentobject"), which have no content. The database ' .
            'has tables of the platform ("ibexa_content") too. The pages of the website do not work this way.',
            'If your content is in the tables of the platform, set "ibexa.shared_database.names: platform" in ' .
            'config/packages/ibexa.yaml, also next to "exponential_root", and run cache:clear.',
        ];
    }

    private static function hasContentOfExponential(Connection $connection): bool
    {
        // Doctrine shows the content tables of both under the name of the platform
        $tables = array_keys(
            array_map(strtolower(...), ExponentialDatabase::getTableNames($connection)),
            self::PLATFORM_TABLE,
            true
        );

        return count($tables) > 1 && (int)$connection->fetchOne('SELECT COUNT(*) FROM ezcontentobject') > 0;
    }
}
