<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Command;

use Ibexa\Bundle\RepositoryInstaller\Database\CheckPurpose;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckResult;
use Ibexa\Bundle\RepositoryInstaller\Database\CheckStatus;
use Ibexa\Bundle\RepositoryInstaller\Database\DatabaseReadiness;
use Ibexa\Bundle\RepositoryInstaller\Database\ReadinessReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'exponential:database:check',
    description: 'Tells whether the platform can work with the configured database, and what to do about each fault',
    aliases: ['ibexa:database:check']
)]
final class CheckDatabaseCommand extends Command
{
    private const array FORMATS = ['text', 'json'];

    private const int SHOWN_DETAILS = 5;

    private const array LABELS = [
        CheckStatus::Ok->value => '<info>OK</info>',
        CheckStatus::Warning->value => '<comment>WARNING</comment>',
        CheckStatus::Error->value => '<fg=red>ERROR</>',
    ];

    public function __construct(
        private readonly DatabaseReadiness $databaseReadiness
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'for-installation',
                null,
                InputOption::VALUE_NONE,
                'Check a database for a new site: it may be empty, or not exist yet'
            )
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: ' . implode(' or ', self::FORMATS), 'text')
            ->setHelp(
                <<<EOT
The command <info>%command.name%</info> looks at the configured database: PHP extension, connection, product and
version, character set, rights of the user, tables, and whether an Exponential installation shares it. It only reads.

    <info>%command.full_name%</info>

Before a new installation, on an empty database or one that does not exist yet:

    <info>%command.full_name% --for-installation</info>

In a script:

    <info>%command.full_name% --format=json</info>

The exit code is 0 when the platform can work with the database, also with warnings, and 1 when it cannot.
All names behind a message, for example of the missing tables, are shown with <info>-v</info> and in JSON.
EOT
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);
        $format = $input->getOption('format');
        if (!in_array($format, self::FORMATS, true)) {
            $io->error(sprintf('The format has to be %s.', implode(' or ', self::FORMATS)));

            return self::INVALID;
        }

        $report = $this->databaseReadiness->check(
            $input->getOption('for-installation') ? CheckPurpose::Installation : CheckPurpose::Use
        );
        if ($format === 'json') {
            $output->writeln(
                json_encode(
                    $report->toArray(),
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
                ),
                OutputInterface::OUTPUT_RAW
            );
        } else {
            $this->show($io, $report);
        }

        return $report->isReady() ? self::SUCCESS : self::FAILURE;
    }

    private function show(
        SymfonyStyle $io,
        ReadinessReport $report
    ): void {
        foreach ($report->results as $result) {
            $this->showResult($io, $result);
        }
        $io->newLine();

        $errors = count($report->getErrors());
        $warnings = count($report->getWarnings());
        if ($errors > 0) {
            $io->error(sprintf('The platform cannot work with this database yet. Errors: %d, warnings: %d.', $errors, $warnings));
        } elseif ($warnings > 0) {
            $io->warning(sprintf('The platform can work with this database. Warnings: %d.', $warnings));
        } else {
            $io->success('The platform can work with this database.');
        }
    }

    private function showResult(
        SymfonyStyle $io,
        CheckResult $result
    ): void {
        $io->writeln(sprintf(' %s %s', self::LABELS[$result->status->value], OutputFormatter::escape($result->message)));

        $details = $result->details;
        $hidden = $io->isVerbose() ? 0 : count($details) - self::SHOWN_DETAILS;
        foreach ($hidden > 0 ? array_slice($details, 0, self::SHOWN_DETAILS) : $details as $detail) {
            $io->writeln('     - ' . OutputFormatter::escape($detail));
        }
        if ($hidden > 0) {
            $io->writeln(sprintf('     and %d more, shown with -v', $hidden));
        }
        if ($result->remedy !== null) {
            $io->writeln('     ' . OutputFormatter::escape($result->remedy));
        }
    }
}
