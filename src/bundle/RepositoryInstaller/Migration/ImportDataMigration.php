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

final class ImportDataMigration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    use CurrentSchemaInstallTrait;
    use ExponentialDatabaseTrait;

    private bool $hasToResetIdCounters = false;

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
                // Oracle keeps the data of an earlier run that failed at the counters. SQL Server takes it back.
                $this->hasToResetIdCounters = $this->isOracle();

                return;
            }

            $this->hasToResetIdCounters = true;
            $this->addCurrentData();

            return;
        }

        // The platform has its contents in its own tables. Empty tables with the names of Exponential then belong to
        // Exponential, and nothing is written to them.
        if (!$this->hasExponentialNames() && $schema->hasTable('ibexa_content')) {
            return;
        }

        // With the names of Exponential, the platform sees this table by its own name
        $table = $this->hasExponentialNames() ? 'ibexa_content' : 'ezcontentobject';
        if (!$schema->hasTable($table) || $this->connection->fetchOne("SELECT 1 FROM $table LIMIT 1") !== false) {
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

        if ($this->hasToResetIdCounters && !$this->isDryRun()) {
            $this->resetIdCounters();
        }
    }
}
