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

final class InstallSchemaMigration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    use CurrentSchemaInstallTrait;
    use ExponentialDatabaseTrait;

    public function getDescription(): string
    {
        return 'Creates the core Ibexa database schema';
    }

    public static function getTargetVersion(): string
    {
        return '4.6.0';
    }

    public static function getCreationDate(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-07-16 00:00:00');
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform(...SqlPlatform::all());
        $this->abortIfUsedByExponential();

        // Checks the final, post-rename table name (not "ezcontentobject", which this
        // migration creates): an install that built its schema via schema.yaml (rather than
        // through this migration) never has "ezcontentobject" -- it already has
        // "ibexa_content" directly.
        if ($schema->hasTable('ibexa_content')) {
            return;
        }

        // The installer of version 4.6 makes the tables without recording its migrations
        $this->abortIf(
            $schema->hasTable('ezcontentobject'),
            'The database has the tables of version 4.6, but the migrations of that version are not recorded. Nothing was ' .
            'changed. Run "ibexa:doctrine:migrations:migrate" with version 4.6 first, then again with this version.'
        );

        if ($this->startsWithCurrentSchema()) {
            $this->addCurrentSchema();
        } elseif ($this->isMariaDB()) {
            // Same DDL as MySQL: Doctrine DBAL 4 creates JSON columns the same way on MariaDB
            $this->addSqlFile(__DIR__ . '/sql/install-schema-json-tables.mariadb.sql');
            $this->addSqlFile(__DIR__ . '/sql/install-schema-mysql.sql');
        } elseif ($this->isMySQL()) {
            $this->addSqlFile(__DIR__ . '/sql/install-schema-json-tables.mysql.sql');
            $this->addSqlFile(__DIR__ . '/sql/install-schema-mysql.sql');
        } elseif ($this->isPostgreSQL()) {
            $this->addSqlFile(__DIR__ . '/sql/install-schema-postgresql.sql');
        } elseif ($this->isSqlite()) {
            $this->addSqlFile(__DIR__ . '/sql/install-schema-sqlite.sql');
        }
    }
}
