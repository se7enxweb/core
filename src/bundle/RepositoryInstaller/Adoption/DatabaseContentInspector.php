<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ibexa\Bundle\RepositoryInstaller\Migration\RemoveStateAssignLocationLimitationsMigration;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\TagAccessAdvice;

/**
 * Tells what a database holds before a command changes its tables: nothing, a repository with the table names of
 * Exponential, or a repository with the table names of the platform.
 *
 * The statements have the names of Exponential, which reach the database unchanged with and without the setting
 * "ibexa.shared_database.names".
 */
final class DatabaseContentInspector
{
    private const string EXPONENTIAL_CONTENT_TABLE = 'ezcontentobject';
    private const string PLATFORM_CONTENT_TABLE = 'ibexa_content';

    public function __construct(
        private readonly Connection $connection,
        private readonly int $anonymousUserId = 10,
        private readonly ConnectionProvider $mongoDbConnections = new ConnectionProvider()
    ) {}

    /**
     * MongoDB has the collections of Exponential and no tables: only the content items can be counted there.
     */
    public function isMongoDb(): bool
    {
        return ConnectionProvider::isMongoDb($this->connection);
    }

    public function isEmpty(): bool
    {
        return $this->getTableNames() === [];
    }

    /**
     * Whether the setting "ibexa.shared_database.names" makes the platform use the table names of Exponential.
     */
    public function usesExponentialNames(): bool
    {
        return NamesMiddleware::isUsedBy($this->connection);
    }

    /**
     * True when the content table of Exponential exists, with or without content items.
     */
    public function hasExponentialContentTable(): bool
    {
        $tables = $this->getTableNames();
        if (!$this->usesExponentialNames()) {
            return in_array(self::EXPONENTIAL_CONTENT_TABLE, $tables, true);
        }

        // Doctrine shows the table under the name of the platform then, whichever of the two it has
        if (!in_array(self::PLATFORM_CONTENT_TABLE, $tables, true)) {
            return false;
        }
        try {
            $this->connection->executeQuery('SELECT id FROM ' . self::EXPONENTIAL_CONTENT_TABLE . ' WHERE 1 = 0')->free();
        } catch (TableNotFoundException) {
            return false;
        }

        return true;
    }

    /**
     * True when the content table has the name of the platform: the database is not one of Exponential.
     */
    public function hasPlatformContentTable(): bool
    {
        return in_array(self::PLATFORM_CONTENT_TABLE, $this->getTableNames(), true)
            && !($this->usesExponentialNames() && $this->hasExponentialContentTable());
    }

    /**
     * True when the platform and Exponential have a content table each. A project with the Exponential kernel has the
     * tables of that kernel as well, and its content is in those of the platform.
     */
    public function hasBothContentTables(): bool
    {
        $tables = $this->getTableNames();

        // With the names of Exponential, Doctrine shows both under the name of the platform
        return $this->usesExponentialNames()
            ? count(array_keys($tables, self::PLATFORM_CONTENT_TABLE, true)) > 1
            : in_array(self::PLATFORM_CONTENT_TABLE, $tables, true) && in_array(self::EXPONENTIAL_CONTENT_TABLE, $tables, true);
    }

    /**
     * True when the database has both content tables, and the setting "ibexa.shared_database.names" selects the one
     * without content.
     */
    public function usesEmptyOneOfBothContentTables(): bool
    {
        if (!$this->hasBothContentTables()) {
            return false;
        }
        // The setting decides which of the two this name stands for
        if ((int)$this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::PLATFORM_CONTENT_TABLE) !== 0) {
            return false;
        }

        // With the names of Exponential the platform cannot look into the other table
        return $this->usesExponentialNames() || $this->countContentItems() !== 0;
    }

    /**
     * The number of content items the platform or Exponential can lose, under either table name.
     */
    public function countContentItems(): int
    {
        if ($this->isMongoDb()) {
            return $this->mongoDbConnections->getConnection($this->connection)->count(self::EXPONENTIAL_CONTENT_TABLE);
        }

        $count = 0;
        if ($this->hasExponentialContentTable()) {
            $count += (int)$this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::EXPONENTIAL_CONTENT_TABLE);
        }
        // With the names of Exponential the platform cannot reach a table that has its own name
        if (!$this->usesExponentialNames() && $this->hasPlatformContentTable()) {
            $count += (int)$this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::PLATFORM_CONTENT_TABLE);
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
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $path = $this->connection->getParams()['path'] ?? null;
            if (is_string($path) && $path !== '' && !is_file($path)) {
                return [];
            }
        }

        return array_map(strtolower(...), ExponentialDatabase::getTableNames($this->connection));
    }
}
