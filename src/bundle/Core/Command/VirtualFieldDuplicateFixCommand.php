<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Command;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Persistence\Legacy\Maintenance\Gateway as MaintenanceGateway;
use Ibexa\Core\Persistence\Legacy\Maintenance\Gateway\DoctrineDatabase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Stopwatch\Stopwatch;

#[AsCommand(
    name: 'exponential:content:remove-duplicate-fields',
    description: 'Removes duplicate fields created as a result of faulty IBX-5388 performance fix.',
    aliases: ['ibexa:content:remove-duplicate-fields']
)]
final class VirtualFieldDuplicateFixCommand extends Command
{
    private const DEFAULT_BATCH_SIZE = 10000;

    private const MAX_ITERATIONS_UNLIMITED = -1;

    private const DEFAULT_SLEEP = 0;

    private readonly MaintenanceGateway $gateway;

    public function __construct(
        Connection $connection,
        ?MaintenanceGateway $gateway = null
    ) {
        parent::__construct();

        $this->gateway = $gateway ?? new DoctrineDatabase($connection);
    }

    public function configure(): void
    {
        $this->addOption(
            'batch-size',
            'b',
            InputOption::VALUE_REQUIRED,
            'Number of attributes affected per iteration',
            self::DEFAULT_BATCH_SIZE
        );

        $this->addOption(
            'max-iterations',
            'i',
            InputOption::VALUE_REQUIRED,
            'Max iterations count (default or -1: unlimited)',
            self::MAX_ITERATIONS_UNLIMITED
        );

        $this->addOption(
            'sleep',
            's',
            InputOption::VALUE_REQUIRED,
            'Wait between iterations, in milliseconds',
            self::DEFAULT_SLEEP
        );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $style = new SymfonyStyle($input, $output);
        $stopwatch = new Stopwatch(true);
        $stopwatch->start('total', 'command');

        $batchSize = (int)$input->getOption('batch-size');
        if ($batchSize === 0) {
            $style->warning('Batch size is set to 0. Nothing to do.');

            return Command::INVALID;
        }

        $maxIterations = (int)$input->getOption('max-iterations');
        if ($maxIterations === 0) {
            $style->warning('Max iterations is set to 0. Nothing to do.');

            return Command::INVALID;
        }

        $sleep = (int)$input->getOption('sleep');

        $totalCount = $this->getDuplicatedAttributeTotalCount($style, $stopwatch);

        if ($totalCount === 0) {
            $style->success('Database is clean of attribute duplicates. Nothing to do.');

            return Command::SUCCESS;
        }

        if ($input->isInteractive()) {
            $confirmation = $this->askForConfirmation($style);
            if (!$confirmation) {
                $style->info('Confirmation rejected. Terminating.');

                return Command::FAILURE;
            }
        }

        $iteration = 1;
        $totalDeleted = 0;
        do {
            $deleted = 0;
            $stopwatch->start('iteration', 'sql');

            $attributes = $this->gateway->findDuplicateFields($batchSize);
            foreach ($attributes as $attribute) {
                $attributeIds = $this->gateway->findDuplicateFieldIds($attribute);

                if (!empty($attributeIds)) {
                    $iterationDeleted = $this->gateway->deleteFields($attributeIds, (int)$attribute['version']);

                    $deleted += $iterationDeleted;
                    $totalDeleted += $iterationDeleted;
                }
            }

            $style->info(
                sprintf(
                    'Iteration %d: Removed %d duplicate database rows (total removed this execution: %d). [Debug %s]',
                    $iteration,
                    $deleted,
                    $totalDeleted,
                    $stopwatch->stop('iteration')
                )
            );

            if ($maxIterations !== self::MAX_ITERATIONS_UNLIMITED && ++$iteration > $maxIterations) {
                $style->warning('Max iterations count reached. Terminating.');

                return self::SUCCESS;
            }

            // Wait, if needed, before moving to next iteration
            usleep($sleep * 1000);
        } while ($batchSize === count($attributes));

        $style->success(sprintf(
            'Operation successful. Removed total of %d duplicate database rows. [Debug %s]',
            $totalDeleted,
            $stopwatch->stop('total')
        ));

        return Command::SUCCESS;
    }

    private function getDuplicatedAttributeTotalCount(
        SymfonyStyle $style,
        Stopwatch $stopwatch
    ): int {
        $stopwatch->start('total_count', 'sql');
        $count = $this->gateway->countDuplicateFields();

        if ($count > 0) {
            $style->warning(
                sprintf(
                    'Found %d of affected attributes. [Debug: %s]',
                    $count,
                    $stopwatch->stop('total_count')
                )
            );
        }

        return $count;
    }

    private function askForConfirmation(SymfonyStyle $style): bool
    {
        $style->warning('Operation is irreversible.');

        return $style->askQuestion(
            new ConfirmationQuestion(
                'Proceed with deletion?',
                false
            )
        );
    }
}
