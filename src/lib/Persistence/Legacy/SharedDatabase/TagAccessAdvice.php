<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Tells why visitors see no tags of an Exponential installation: Exponential shows them without a policy, the platform
 * asks for "tags/read".
 *
 * @internal
 */
final class TagAccessAdvice
{
    private const array TABLES = [
        'eztags',
        'ezrole',
        'ezpolicy',
        'ezuser_role',
        'ezcontentobject_tree',
    ];

    /**
     * @return string[] paragraphs, empty when there are no tags or the user may read them
     */
    public static function get(
        Connection $connection,
        int $anonymousUserId
    ): array {
        // A failed query would end the transaction on PostgreSQL
        if (!ExponentialDatabase::hasTables($connection, self::TABLES) || !ExponentialDatabase::isUsedBy($connection)) {
            return [];
        }

        $roles = self::getRoles($connection, $anonymousUserId);
        if ($roles === [] || self::canReadTags($connection, array_keys($roles))) {
            return [];
        }

        $names = implode(', ', $roles);

        return [
            sprintf(
                'Visitors see no tags on the platform: the roles of visitors who are not logged in (%s) have no policy ' .
                'for the module "tags" with the function "read". Exponential shows tags without it, the platform does ' .
                'not, and lists by topic stay empty.',
                $names
            ),
            'To add it, open "Roles and policies" in the administration of Exponential, edit the role and add a policy ' .
            'for the module "tags" and the function "read", without limitations. This command never changes roles.',
        ];
    }

    /**
     * The published roles of the user and of the groups above it.
     *
     * @return array<int, string> names by ID
     */
    private static function getRoles(
        Connection $connection,
        int $userId
    ): array {
        $locationIds = [];
        $paths = $connection->fetchFirstColumn(
            'SELECT path_string FROM ezcontentobject_tree WHERE contentobject_id = ?',
            [$userId]
        );
        foreach ($paths as $path) {
            foreach (explode('/', trim((string)$path, '/')) as $locationId) {
                $locationIds[] = (int)$locationId;
            }
        }

        $rows = $connection->fetchAllAssociative(
            'SELECT DISTINCT r.id, r.name FROM ezrole r'
            . ' INNER JOIN ezuser_role ur ON ur.role_id = r.id'
            . ' WHERE r.version = 0 AND (ur.contentobject_id = ? OR ur.contentobject_id IN'
            . ' (SELECT t.contentobject_id FROM ezcontentobject_tree t WHERE t.node_id IN (?)))'
            . ' ORDER BY r.name, r.id',
            [$userId, $locationIds ?: [0]],
            [ParameterType::INTEGER, ArrayParameterType::INTEGER]
        );

        $roles = [];
        foreach ($rows as $row) {
            $roles[(int)$row['id']] = (string)$row['name'];
        }

        return $roles;
    }

    /**
     * @param int[] $roleIds
     */
    private static function canReadTags(
        Connection $connection,
        array $roleIds
    ): bool {
        return (int)$connection->fetchOne(
            'SELECT COUNT(*) FROM ezpolicy WHERE role_id IN (?)'
            . " AND module_name IN ('*', 'tags') AND function_name IN ('*', 'read')",
            [$roleIds],
            [ArrayParameterType::INTEGER]
        ) > 0;
    }
}
