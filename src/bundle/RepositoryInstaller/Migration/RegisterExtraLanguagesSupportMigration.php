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
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\DoctrineDatabase;

/**
 * Says in the database that this version can save in more than 62 languages, so that Exponential can switch them on.
 *
 * It runs after AddExtraLanguageTablesMigration, which adds the tables of these languages.
 */
final class RegisterExtraLanguagesSupportMigration extends AbstractSqlMigration implements IbexaMigrationInterface
{
    use ExponentialDatabaseTrait;

    public function getDescription(): string
    {
        return 'Notes in the database that this version can save in more than 62 content languages';
    }

    public static function getTargetVersion(): string
    {
        return '5.0.11';
    }

    public static function getCreationDate(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-31 12:00:00');
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUsedByExponential();

        if ((new ExtraLanguagesSupport(new DoctrineDatabase($this->connection)))->isRegistered()) {
            return;
        }

        $obstacle = ExtraLanguagesSupport::getObstacle();
        if ($obstacle !== null) {
            $this->warnIf(true, sprintf('%s Then run: doctrine:migrations:execute --up "%s"', $obstacle, self::class));

            return;
        }

        $this->addSql('DELETE FROM ibexa_site_data WHERE name = ?', [ExtraLanguagesGuard::PLATFORM_NAME]);
        $this->addSql(
            'INSERT INTO ibexa_site_data (name, value) VALUES (?, ?)',
            [ExtraLanguagesGuard::PLATFORM_NAME, ExtraLanguagesSupport::getEntry()]
        );
    }
}
