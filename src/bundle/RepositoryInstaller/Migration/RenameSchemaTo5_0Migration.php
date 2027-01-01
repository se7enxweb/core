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
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;

/**
 * Renames the legacy eZ Publish-style core database schema (ez*) to the Ibexa naming
 * scheme (ibexa_*) introduced in 5.0. This is the incremental diff on top of
 * InstallSchemaMigration's 4.6.0 baseline; a fresh 6.0 install runs both in sequence,
 * while an existing 4.6 install only needs this one to reach the 5.0/6.0 shape.
 */
final class RenameSchemaTo5_0Migration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    use BookmarkLocationForeignKeyTrait;
    use CurrentSchemaInstallTrait;
    use ExponentialDatabaseTrait;

    public function getDescription(): string
    {
        return 'Renames the legacy core database schema to the Ibexa naming scheme (introduced in 5.0)';
    }

    public static function getTargetVersion(): string
    {
        return '5.0.0';
    }

    public static function getCreationDate(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-07-20 00:00:00');
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform(...SqlPlatform::all());
        $this->abortIfUsedByExponential();

        if ($this->startsWithCurrentSchema() || $this->hasTable($schema, 'ibexa_content')) {
            return;
        }

        // Without the tables there is nothing to check: they are only planned, by a migration that has not run
        $missing = $this->hasTable($schema, 'ezcontentobject') ? SchemaRenaming::getMissing($this->connection) : [];
        $this->abortIf(
            $missing !== [],
            sprintf(
                'The tables cannot be renamed, and nothing was changed. The database lacks %d parts of version 4.6: %s.',
                count($missing),
                implode(', ', array_slice($missing, 0, 20)) . (count($missing) > 20 ? ', ...' : '')
            )
        );

        $this->dropBookmarkLocationForeignKey();
        $this->addSqlFile(SchemaRenaming::getFile($this->connection));
    }

    /**
     * The schema has planned tables as well, but not those a "schema_filter" of the project hides.
     */
    private function hasTable(
        Schema $schema,
        string $name
    ): bool {
        return $schema->hasTable($name) || ExponentialDatabase::hasTables($this->connection, [$name]);
    }
}
