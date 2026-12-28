<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Command;

use Ibexa\Bundle\Core\DependencyInjection\Exponential\SettingsReader;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Shows which settings the container has from the Exponential installation the project points to.
 */
#[AsCommand(
    name: 'exponential:settings:show',
    description: 'Shows the settings that are read from an Exponential installation'
)]
final class ShowExponentialSettingsCommand extends Command
{
    /** @var array<string, mixed>|null */
    private $report;

    /** @var string[] */
    private $opaqueFieldTypes;

    /**
     * @param array<string, mixed>|null $report
     * @param string[] $opaqueFieldTypes
     */
    public function __construct(
        ?array $report,
        array $opaqueFieldTypes
    ) {
        $this->report = $report;
        $this->opaqueFieldTypes = $opaqueFieldTypes;

        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(sprintf(
            'The setting <comment>%s</comment> names the root directory of the Exponential installation. ' .
            'Its settings are read when the container is built, and never written.',
            SettingsReader::SETTING
        ));
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);
        if ($this->report === null) {
            $io->note(sprintf('No settings are read from an Exponential installation, "%s" is not set.', SettingsReader::SETTING));

            return self::SUCCESS;
        }

        $io->title('Settings of ' . $this->report['root']);
        if ($this->report['environment'] !== null) {
            $io->text('Environment: ' . $this->report['environment']);
        }
        $rows = [];
        foreach ($this->report['settings'] as [$siteAccess, $name, $value, $isMapped]) {
            $rows[] = [$siteAccess, $name, $isMapped ? $value : '(set by the project)'];
        }
        $rows[] = ['', 'opaque_field_types', implode(', ', $this->opaqueFieldTypes)];
        $io->table(['Siteaccess', 'Setting', 'Value'], $rows);

        $this->showStorage($io);

        if ($this->report['left_out'] !== []) {
            $io->section('Siteaccesses that are left out');
            $leftOut = [];
            foreach ($this->report['left_out'] as $siteAccess => $reason) {
                $leftOut[] = [$siteAccess, $reason];
            }
            $io->table(['Siteaccess', 'Reason'], $leftOut);
            $io->text('To use one that is protected or an administration, name it in "ibexa.siteaccess.list".');
        }
        if ($this->report['notes'] !== []) {
            $io->section('Differences from Exponential');
            $io->listing($this->report['notes']);
        }

        return $this->showState($io);
    }

    private function showStorage(SymfonyStyle $io): void
    {
        $shared = [];
        $own = [];
        foreach ($this->report['settings'] ?? [] as [$siteAccess, $name, $value, $isMapped]) {
            if ($name === 'storage') {
                $isMapped ? $shared[] = $value : $own[] = $siteAccess;
            }
        }
        if ($shared !== []) {
            $io->warning(array_merge(
                ['Images and files uploaded in the platform are stored in the Exponential installation:'],
                array_values(array_unique($shared))
            ));
        }
        if ($own !== []) {
            $io->warning(sprintf(
                'The project sets "var_dir" or "storage_dir" for: %s. Files are not shared with Exponential there.',
                implode(', ', $own)
            ));
        }
    }

    private function showState(SymfonyStyle $io): int
    {
        try {
            $isCurrent = (new SettingsReader($this->report['root'] ?? ''))->getFingerprint() === ($this->report['fingerprint'] ?? null);
        } catch (InvalidConfigurationException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }
        if ($isCurrent) {
            $io->success('The container has the current settings.');
        } else {
            $io->warning('The settings of Exponential have changed since the container was built. Run cache:clear to use them.');
        }

        return self::SUCCESS;
    }
}
