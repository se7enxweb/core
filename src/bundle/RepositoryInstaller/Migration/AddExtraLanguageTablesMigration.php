<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Adoption\SiteCollationNotice;
use Ibexa\Contracts\DoctrineMigrations\Migrations\AbstractSqlMigration;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaMigrationInterface;
use Ibexa\Contracts\DoctrineMigrations\Migrations\MigrationRunContext;
use Ibexa\Contracts\DoctrineMigrations\Migrations\SqlPlatform;
use Ibexa\Contracts\DoctrineSchema\Database\Collation\SiteCollationReaderInterface;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Psr\Log\LoggerInterface;

/**
 * Adds the tables of the content languages beyond the 62 that have a bit in the language masks.
 *
 * Exponential has the same tables. On a database both use, the first upgrade makes them, and the other one finds them.
 */
final class AddExtraLanguageTablesMigration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    use ExponentialDatabaseTrait;

    /** The last line of a CREATE TABLE statement, with the options for new tables */
    private const string TABLE_OPTIONS = '/^\) .*(?= ENGINE = InnoDB)/m';

    public function __construct(
        Connection $connection,
        LoggerInterface $logger,
        private readonly MigrationRunContext $runContext = new MigrationRunContext(),
        private readonly ?SiteCollationReaderInterface $siteCollationReader = null
    ) {
        parent::__construct($connection, $logger, $runContext);
    }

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

    /**
     * The new tables are compared with those of the content, so they follow these and not the options for new tables.
     */
    protected function readSqlFile(string $file): string
    {
        $sql = parent::readSqlFile($file);
        $siteCollation = $this->siteCollationReader?->read($this->connection);
        if ($siteCollation === null) {
            return $sql;
        }

        $notice = SiteCollationNotice::get($siteCollation, $this->runContext->getTableOptions());
        if ($notice !== null) {
            $this->warnIf(true, $notice);
        }

        return (string)preg_replace(
            self::TABLE_OPTIONS,
            sprintf(') DEFAULT CHARACTER SET %s COLLATE `%s`', $siteCollation->charset, $siteCollation->collation),
            $sql
        );
    }
}
