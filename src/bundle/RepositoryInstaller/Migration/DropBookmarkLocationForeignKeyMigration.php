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
 * Drops the foreign key from the bookmarks to the locations.
 *
 * It may run on a database that Exponential uses as well ("ibexa.shared_database.used_by_exponential"): no table, column
 * or row changes, and Exponential does not have this key.
 */
final class DropBookmarkLocationForeignKeyMigration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    use BookmarkLocationForeignKeyTrait;

    public function getDescription(): string
    {
        return 'Drops the foreign key from the bookmarks to the locations';
    }

    public static function getTargetVersion(): string
    {
        return '4.6.33';
    }

    public static function getCreationDate(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-31 00:00:00');
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform(SqlPlatform::MYSQL, SqlPlatform::MARIADB, SqlPlatform::POSTGRESQL, SqlPlatform::SQLITE);

        $this->dropBookmarkLocationForeignKey();
    }
}
