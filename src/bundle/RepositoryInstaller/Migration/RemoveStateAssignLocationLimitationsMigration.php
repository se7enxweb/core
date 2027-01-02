<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use DateTimeImmutable;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Contracts\DoctrineMigrations\Migrations\AbstractSqlMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaMigrationInterface;
use Ibexa\Contracts\DoctrineMigrations\Migrations\SqlPlatform;

/**
 * Names the roles whose "state/assign" policies are limited to a Location or a Subtree, and removes every limitation
 * value left without its limitation (IBX-6592, originally shipped via installer's
 * upgrade/db/ibexa-4.6.3-to-4.6.4.sql).
 *
 * Since 4.6.4 these limitations can't be set on that policy anymore. A policy that still has one gives no right on the
 * platform. Without the limitation it would give the right for the whole content tree, so the policy stays as it is, and
 * the administrator decides. Skipped once "ezpolicy_limitation" is renamed (5.0): a database reaches 5.0 only through
 * the latest 4.6, which runs this.
 */
final class RemoveStateAssignLocationLimitationsMigration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    use ExponentialDatabaseTrait;

    private const string LIMITED_ROLES = <<<'SQL'
        SELECT DISTINCT r.name
        FROM ezrole r
        INNER JOIN ezpolicy p ON p.role_id = r.id
        INNER JOIN ezpolicy_limitation l ON l.policy_id = p.id
        WHERE p.module_name = 'state'
          AND p.function_name = 'assign'
          AND l.identifier IN ('Node', 'Subtree')
        ORDER BY r.name
        SQL;

    public function getDescription(): string
    {
        return 'Names the roles with a Location or Subtree limitation on "state/assign", and removes values without a limitation';
    }

    public static function getTargetVersion(): string
    {
        return '4.6.4';
    }

    public static function getCreationDate(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-10-29 00:00:00');
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform(...SqlPlatform::all());
        $this->abortIfUsedByExponential();

        if (!$schema->hasTable('ezpolicy_limitation')) {
            return;
        }

        $roles = array_map('strval', $this->connection->fetchFirstColumn(self::LIMITED_ROLES));
        $this->warnIf($roles !== [], sprintf(
            'These roles have a "state/assign" policy with a Location or Subtree limitation: %s. The platform does not support '
            . 'this limitation, and the policy gives no right there. It was not changed: without the limitation it would give '
            . 'the right in the whole content tree. To change that, delete the policy in the administration and add a new one. '
            . 'Do not edit it: the platform cannot save a policy with this limitation.',
            implode(', ', $roles)
        ));

        if ($this->isMySQL() || $this->isMariaDB()) {
            $this->addSqlFile(__DIR__ . '/sql/remove-state-assign-location-limitations-mysql.sql');
        } elseif ($this->isPostgreSQL()) {
            $this->addSqlFile(__DIR__ . '/sql/remove-state-assign-location-limitations-postgresql.sql');
        } elseif ($this->isSqlite()) {
            $this->addSqlFile(__DIR__ . '/sql/remove-state-assign-location-limitations-sqlite.sql');
        }
    }
}
