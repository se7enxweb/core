<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Command;

use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopyOptions;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopyProgress;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopyRefusedException;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopyResult;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\DatabaseCopier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Moves a site to another database: copies, compares, and says what to set.
 */
#[AsCommand(
    name: 'exponential:database:switch',
    description: 'Copies the database of the site into an empty one, also of another product, and compares both',
    aliases: ['ibexa:database:switch']
)]
final class SwitchDatabaseCommand extends Command
{
    private const string DEFAULT_VARIABLE = 'TARGET_DATABASE_URL';

    public function __construct(
        private readonly DatabaseCopier $databaseCopier,
        private readonly string $projectDir
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'target-env',
                null,
                InputOption::VALUE_REQUIRED,
                'Name of the environment variable with the address of the new database',
                self::DEFAULT_VARIABLE
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Read and convert every row, and write nothing'
            )
            ->addOption(
                'resume',
                null,
                InputOption::VALUE_NONE,
                'Go on with a copy that was interrupted'
            )
            ->addOption(
                'with-exponential',
                null,
                InputOption::VALUE_NONE,
                'Copy a database that an Exponential installation uses too, with all of its tables'
            )
            ->addOption(
                'maintenance-is-on',
                null,
                InputOption::VALUE_NONE,
                'Confirm that nobody can save while the command runs. Required when no question can be asked.'
            )
            ->setHelp(
                <<<EOT
The command <info>%command.name%</info> copies every table of the database of the site into an empty one, and compares
tables, rows and the counters for new ids. It copies between MySQL, MariaDB, PostgreSQL, SQLite, SQL Server
and Oracle in every direction.

The old database is only read. No setting is changed: at the end the command says what to set.

Put the address of the new database in <info>.env.local</info>, in the form of DATABASE_URL. It is not an option of the
command, because other users of the server could read its password there:

    TARGET_DATABASE_URL="postgresql://user:password@localhost:5432/site?serverVersion=18"

Try it first. This reads every row and names the values that would not fit:

    <info>%command.full_name% --dry-run</info>

Then make a backup, switch the site to maintenance, so that nobody can save, and copy:

    <info>%command.full_name%</info>

What is saved after the start is not in the copy. After an interruption, go on with <info>--resume</info>: the tables that
are complete and still the same are not copied again.
EOT
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);
        $variable = (string)$input->getOption('target-env');
        $address = $this->getAddress($variable);
        if ($address === '') {
            $io->error(sprintf(
                'The environment variable %s is not set. Put the address of the new database there, for example in .env.local.',
                $variable
            ));

            return self::INVALID;
        }

        $isDryRun = (bool)$input->getOption('dry-run');
        if (!$isDryRun && !$input->getOption('maintenance-is-on')) {
            if (!$input->isInteractive()) {
                $io->error('Nothing was copied. Add --maintenance-is-on to confirm that nobody can save while the command runs.');

                return self::INVALID;
            }
            if (!$io->confirm('What is saved from now on is not in the copy. Is the site in maintenance, so that nobody can save?', false)) {
                $io->note('Nothing was copied.');

                return self::SUCCESS;
            }
        }

        try {
            $result = $this->databaseCopier->copy(
                $address,
                new CopyOptions($isDryRun, (bool)$input->getOption('resume'), (bool)$input->getOption('with-exponential')),
                $this->createProgress($io)
            );
        } catch (CopyRefusedException $e) {
            $messages = [$e->getMessage()];
            if ($io->isVerbose() && $e->getPrevious() !== null) {
                $messages[] = $e->getPrevious()->getMessage();
            }
            $messages[] = 'The site still uses the old database, which was not changed.';
            $io->error($messages);

            return self::FAILURE;
        }

        return $isDryRun ? $this->showDryRun($io, $result) : $this->showCopy($io, $result, $variable);
    }

    /**
     * As the settings of the project see it: from the files .env too.
     */
    private function getAddress(string $variable): string
    {
        $address = $_ENV[$variable] ?? $_SERVER[$variable] ?? getenv($variable);

        return is_string($address) ? str_replace('%kernel.project_dir%', $this->projectDir, trim($address)) : '';
    }

    private function createProgress(SymfonyStyle $io): CopyProgress
    {
        return new readonly class($io) implements CopyProgress {
            public function __construct(private SymfonyStyle $io) {}

            public function startStep(string $title): void
            {
                $this->io->section($title);
            }

            public function finishTable(
                string $table,
                int $rows,
                string $state
            ): void {
                $this->io->writeln(sprintf(' %s: %d rows, %s', $table, $rows, $state));
            }
        };
    }

    private function showDryRun(
        SymfonyStyle $io,
        CopyResult $result
    ): int {
        $this->showNotes($io, $result);
        $summary = sprintf(
            '%d tables with %d rows, from %s to %s.',
            count($result->rows),
            array_sum($result->rows),
            $result->source,
            $result->target
        );
        if ($result->problems !== []) {
            $io->section('Values that do not fit');
            $io->listing($result->problems);
            $io->error([$summary, 'Correct these values in the old database first. Nothing was written.']);

            return self::FAILURE;
        }

        $io->success([$summary, 'Every value fits. Nothing was written.']);
        $io->text([
            'Two values that differ only in upper and lower case, in accents or in blanks at the end can still be one for a',
            'unique index of the new database. The copy then stops, and names the table.',
        ]);

        return self::SUCCESS;
    }

    private function showCopy(
        SymfonyStyle $io,
        CopyResult $result,
        string $variable
    ): int {
        $this->showNotes($io, $result);
        if ($result->changedTables !== []) {
            $io->error([
                sprintf(
                    'The site was used during the copy: the number of rows changed in %s.',
                    implode(', ', $result->changedTables)
                ),
                'These changes are not in the new database. Switch the site to maintenance, and copy into another empty database.',
            ]);

            return self::FAILURE;
        }

        $io->success(sprintf(
            '%d tables with %d rows were copied from %s to %s, and are the same in both.',
            count($result->rows),
            array_sum($result->rows),
            $result->source,
            $result->target
        ));
        $steps = [
            sprintf('Set DATABASE_URL to the address that is now in %s, and remove %s.', $variable, $variable),
        ];
        if ($result->isShared) {
            $steps[] = 'Set the same database in Exponential: settings/override/site.ini.append.php, [DatabaseSettings]. '
                . 'Clear its caches.';
        }
        array_push(
            $steps,
            'Clear the caches: bin/console cache:clear, and bin/console cache:pool:clear --all.',
            'Check the new database: bin/console exponential:database:check.',
            'Look at the site, save something, then end the maintenance.'
        );
        $io->section('What to do now');
        $io->listing($steps);
        $io->text([
            'No setting was changed, and the old database is as it was. Keep it until the site has worked with the new one',
            'for some time. What is saved in the new one is not in the old one.',
        ]);

        return self::SUCCESS;
    }

    private function showNotes(
        SymfonyStyle $io,
        CopyResult $result
    ): void {
        if ($result->notes !== []) {
            $io->section('Good to know');
            $io->listing($result->notes);
        }
    }
}
