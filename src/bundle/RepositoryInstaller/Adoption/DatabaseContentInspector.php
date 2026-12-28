<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Ibexa\Bundle\RepositoryInstaller\Migration\RemoveStateAssignLocationLimitationsMigration;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\TagAccessAdvice;

/**
 * Tells what a database holds before a command changes its tables: nothing, a repository with the table names of
 * this release line, or a repository with the table names of the 5.0 line.
 */
final class DatabaseContentInspector
{
    private const CONTENT_TABLE = 'ezcontentobject';
    private const RENAMED_CONTENT_TABLE = 'ibexa_content';

    private Connection $connection;

    private int $anonymousUserId;

    public function __construct(
        Connection $connection,
        int $anonymousUserId = 10
    ) {
        $this->connection = $connection;
        $this->anonymousUserId = $anonymousUserId;
    }

    public function isEmpty(): bool
    {
        return $this->getTableNames() === [];
    }

    /**
     * True when the content table of this release line exists, with or without content items.
     */
    public function hasContentTable(): bool
    {
        return in_array(self::CONTENT_TABLE, $this->getTableNames(), true);
    }

    /**
     * True when the database has the table names the 5.0 line introduced ("ibexa_content" instead of
     * "ezcontentobject").
     */
    public function hasRenamedContentTable(): bool
    {
        return in_array(self::RENAMED_CONTENT_TABLE, $this->getTableNames(), true);
    }

    /**
     * The number of content items, under either table name.
     */
    public function countContentItems(): int
    {
        $count = 0;
        foreach ([self::CONTENT_TABLE, self::RENAMED_CONTENT_TABLE] as $table) {
            if (in_array($table, $this->getTableNames(), true)) {
                $count += (int)$this->connection->fetchOne('SELECT COUNT(*) FROM ' . $table);
            }
        }

        return $count;
    }

    /**
     * True when an Exponential installation created the content of this database.
     */
    public function hasExponentialContent(): bool
    {
        return $this->countContentItems() !== 0 && ExponentialDatabase::isUsedBy($this->connection);
    }

    /**
     * The roles whose "state/assign" policies are limited to a part of the content tree. The platform's migration
     * {@see RemoveStateAssignLocationLimitationsMigration} removes these limitations, which Exponential does honor.
     *
     * @return list<string>
     */
    public function getRolesWithStateAssignLocationLimitations(): array
    {
        return array_values(array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT r.name FROM ezrole r'
            . ' INNER JOIN ezpolicy p ON p.role_id = r.id'
            . ' INNER JOIN ezpolicy_limitation l ON l.policy_id = p.id'
            . " WHERE p.module_name = 'state' AND p.function_name = 'assign' AND l.identifier IN ('Node', 'Subtree')"
            . ' ORDER BY r.name'
        )));
    }

    /**
     * The roles with a policy that has both a Node and a Subtree limitation. Exponential gives access to content that
     * matches either of them, the platform asks for both unless "ibexa.shared_database.node_or_subtree_policies" is set.
     *
     * @return list<string>
     */
    public function getRolesWithNodeAndSubtreeLimitations(): array
    {
        return array_values(array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT r.name FROM ezrole r'
            . ' INNER JOIN ezpolicy p ON p.role_id = r.id'
            . " INNER JOIN ezpolicy_limitation n ON n.policy_id = p.id AND n.identifier = 'Node'"
            . " INNER JOIN ezpolicy_limitation s ON s.policy_id = p.id AND s.identifier = 'Subtree'"
            . ' WHERE r.version = 0'
            . ' ORDER BY r.name'
        )));
    }

    /**
     * What to tell when the platform shows no tags to visitors, because their roles lack "tags/read".
     *
     * @return string[] paragraphs, empty when nothing is missing
     */
    public function getTagAccessAdvice(): array
    {
        return TagAccessAdvice::get($this->connection, $this->anonymousUserId);
    }

    /**
     * Connecting creates a missing SQLite file, so a file that is not there is reported as an empty database
     * without a connection.
     *
     * @return list<string> lower-case names
     */
    private function getTableNames(): array
    {
        if ($this->connection->getDatabasePlatform() instanceof SqlitePlatform) {
            $path = $this->connection->getParams()['path'] ?? null;
            if (is_string($path) && $path !== '' && !is_file($path)) {
                return [];
            }
        }

        return array_map(
            static function (string $name): string {
                // PostgreSQL quotes reserved words and prefixes tables outside the search path
                return strtolower(trim($name, '"`'));
            },
            array_values($this->connection->getSchemaManager()->listTableNames())
        );
    }
}
