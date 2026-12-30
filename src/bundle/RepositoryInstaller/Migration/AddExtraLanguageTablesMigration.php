<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Contracts\DoctrineMigrations\Migrations\AbstractSqlMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaMigrationInterface;
use Ibexa\Contracts\DoctrineMigrations\Migrations\SqlPlatform;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;

/**
 * Adds the tables of the content languages beyond the 62 that have a bit in the language masks.
 *
 * A database that was made by Exponential and belongs to the platform now can have some of them already.
 */
final class AddExtraLanguageTablesMigration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    use ExponentialDatabaseTrait;

    public function getDescription(): string
    {
        return 'Adds the tables of the content languages beyond the 62nd';
    }

    public static function getTargetVersion(): string
    {
        return '6.0.0';
    }

    public static function getCreationDate(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-29 00:00:00');
    }

    public function up(Schema $schema): void
    {
        // An installation on these databases starts with the current schema, which has the tables
        if ($this->platform instanceof OraclePlatform || $this->platform instanceof SQLServerPlatform) {
            return;
        }
        $this->abortIfUnsupportedPlatform(SqlPlatform::MYSQL, SqlPlatform::MARIADB, SqlPlatform::POSTGRESQL, SqlPlatform::SQLITE);

        // Exponential creates them itself
        if ($this->hasExponentialNames()) {
            return;
        }
        $this->abortIfUsedByExponential();

        $missingTables = array_filter(
            Gateway::TABLES,
            static fn (string $table): bool => !$schema->hasTable($table)
        );
        if ($missingTables === []) {
            return;
        }

        if ($this->isMySQL() || $this->isMariaDB()) {
            $this->addSqlFile(__DIR__ . '/sql/add-extra-language-tables-mysql.sql');
        } elseif ($this->isPostgreSQL()) {
            $this->addSqlFile(__DIR__ . '/sql/add-extra-language-tables-postgresql.sql');
        } elseif ($this->isSqlite()) {
            $this->addSqlFile(__DIR__ . '/sql/add-extra-language-tables-sqlite.sql');
        }
    }
}
