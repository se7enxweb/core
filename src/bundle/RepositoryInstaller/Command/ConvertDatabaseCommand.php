<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Command;

use Doctrine\DBAL\Connection;
use Ibexa\Bundle\RepositoryInstaller\Migration\SchemaRenaming;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Records that a database of Exponential belongs to the platform from now on, so that its migrations may rename the
 * tables. Nothing but a person can know that no separate Exponential uses the database any more.
 */
#[AsCommand(
    name: 'exponential:database:convert',
    description: 'Allows the migrations to convert the database of an Exponential installation for the platform for good',
    aliases: ['ibexa:database:convert']
)]
final class ConvertDatabaseCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly bool $isUsedByExponential = false
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'apply',
                null,
                InputOption::VALUE_NONE,
                'Record it. Without this option the command only explains what would happen.'
            )
            ->addOption(
                'backup-exists',
                null,
                InputOption::VALUE_NONE,
                'Confirm that a backup of the database exists. Required with --apply when no question can be asked.'
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);
        if (NamesMiddleware::isUsedBy($this->connection)) {
            $io->error('Nothing was changed. The platform is set to use the names of Exponential ("ibexa.shared_database.names"), so there is nothing to convert.');

            return self::FAILURE;
        }
        if ($this->isUsedByExponential) {
            $io->error(
                'Nothing was changed. The settings say that an Exponential outside the project uses this database. '
                . 'Remove "ibexa.shared_database.used_by_exponential" or "exponential_root" first if it does not any more.'
            );

            return self::FAILURE;
        }
        if (!ExponentialDatabase::isUsedBy($this->connection)) {
            $io->success('Nothing to do: the migrations do not take this database for one of Exponential.');

            return self::SUCCESS;
        }

        // The migration that renames needs all of them
        $missing = SchemaRenaming::getMissing($this->connection);
        $additions = SchemaRenaming::getAdditions($missing);
        $missing = array_diff($missing, array_keys($additions));
        if ($missing !== []) {
            $io->error(sprintf(
                'Nothing was changed. These parts of version 4.6 are missing: %s. Prepare the database with '
                . '"exponential:database:adopt" of version 4.6 first.',
                implode(', ', $missing)
            ));

            return self::FAILURE;
        }
        $systemPages = SchemaRenaming::countSystemPageBookmarks($this->connection, array_keys($additions));
        if ($systemPages > 0) {
            $io->error(sprintf(
                'Nothing was changed. The database has %d bookmark(s) of system pages of Exponential. They are valid, but '
                . 'the platform cannot keep them yet, so it cannot take over this database.',
                $systemPages
            ));

            return self::FAILURE;
        }
        $obsolete = SchemaRenaming::getObsoleteBookmarks($this->connection, array_keys($additions));
        if ($obsolete !== []) {
            $io->error('Nothing was changed. There are bookmarks of deleted locations or users. Delete them first:');
            foreach ($obsolete as $condition => $count) {
                $io->writeln("DELETE FROM ezcontentbrowsebookmark WHERE $condition; -- $count");
            }

            return self::FAILURE;
        }

        $io->warning([
            'The migrations will rename the tables of this database. There is no way back except a backup.',
            'Every other Exponential installation on this database stops working. Only the Exponential inside a Platform '
            . 'Legacy project of this version goes on, as it knows the new names.',
        ]);
        if ($additions !== []) {
            $io->text('These parts of version 4.6 are missing and will be added. Exponential works with them as before:');
            $io->listing(array_keys($additions));
        }
        if (!$input->getOption('apply')) {
            $io->note('Nothing was changed. Back up the database, then run the command again with --apply.');

            return self::SUCCESS;
        }

        if (!$input->getOption('backup-exists')) {
            if (!$input->isInteractive()) {
                $io->error('Nothing was changed. Add --backup-exists to confirm that a backup of the database exists.');

                return self::INVALID;
            }
            if (!$io->confirm('Does a backup of this database exist, and shall the platform take it over now?', false)) {
                $io->note('Nothing was changed.');

                return self::SUCCESS;
            }
        }

        foreach ($additions as $statement) {
            $this->connection->executeStatement($statement);
        }
        // A table of MySQL or MariaDB with another engine than InnoDB takes a foreign key without keeping it
        $missing = SchemaRenaming::getMissing($this->connection);
        if ($missing !== []) {
            $io->error(sprintf(
                'The database was not converted. It did not keep these additions: %s. On MySQL and MariaDB all tables have to use the '
                . 'InnoDB engine.',
                implode(', ', $missing)
            ));

            return self::FAILURE;
        }

        $this->connection->insert('ezsite_data', ['name' => 'ibexa-release', 'value' => '4.6']);
        $io->success('Recorded. The next run of "ibexa:doctrine:migrations:migrate" converts the database.');
        $io->note(
            'If the migrations fail before any table has a new name, this statement takes the record back, and Exponential '
            . 'goes on as before. After that only the backup helps.'
        );
        $io->writeln('DELETE FROM ezsite_data WHERE name = \'ibexa-release\';');

        return self::SUCCESS;
    }
}
