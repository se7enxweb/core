<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Contracts\DoctrineMigrations\Migrations\AbstractSqlMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaMigrationInterface;
use Ibexa\Contracts\DoctrineMigrations\Migrations\SqlPlatform;

final class ImportDataMigration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    use CurrentSchemaInstallTrait;

    private bool $needsIdCounters = false;

    public function getDescription(): string
    {
        return 'Imports the core Ibexa bootstrap data';
    }

    public static function getTargetVersion(): string
    {
        return '4.6.0';
    }

    public static function getCreationDate(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-07-16 00:00:01');
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform(...SqlPlatform::all());

        if ($this->startsWithCurrentSchema()) {
            // the schema this migration gets is the one from before the run, so the database is asked
            if (!$this->connection->createSchemaManager()->tablesExist(['ibexa_content'])) {
                return;
            }

            if ((int)$this->connection->fetchOne('SELECT COUNT(*) FROM ibexa_content') > 0) {
                // Oracle saves the data as soon as the first counter is set. When that failed halfway, the run before
                // left the data, but no record of this migration. Its counters never go back, so this does no harm.
                $this->needsIdCounters = $this->platform instanceof OraclePlatform;

                return;
            }

            $this->needsIdCounters = true;
            $this->addCurrentData();

            return;
        }

        // The platform has its contents in its own tables. Empty tables with the names of Exponential then belong to
        // Exponential, and nothing is written to them.
        if ($schema->hasTable('ibexa_content')) {
            return;
        }

        if (!$schema->hasTable('ezcontentobject') || $this->connection->fetchOne('SELECT 1 FROM ezcontentobject LIMIT 1') !== false) {
            return;
        }

        if ($this->isMySQL() || $this->isMariaDB()) {
            $this->addSqlFile(__DIR__ . '/sql/import-data-mysql.sql');
        } elseif ($this->isPostgreSQL()) {
            $this->addSqlFile(__DIR__ . '/sql/import-data-postgresql.sql');
        } elseif ($this->isSqlite()) {
            $this->addSqlFile(__DIR__ . '/sql/import-data-sqlite.sql');
        }
    }

    public function postUp(Schema $schema): void
    {
        parent::postUp($schema);

        if ($this->needsIdCounters && !$this->isDryRun()) {
            $this->resetIdCounters();
        }
    }
}
