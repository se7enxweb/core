<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Ibexa\Bundle\Core\DependencyInjection\Exponential\LanguageAdvice;
use Ibexa\Bundle\Core\DependencyInjection\Exponential\SettingsReader;
use Ibexa\Bundle\Core\DependencyInjection\Exponential\StorageAdvice;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ContentTableAdvice;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\TagAccessAdvice;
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

    /** @var Connection|null */
    private $connection;

    /** @var int */
    private $anonymousUserId;

    /** @var bool */
    private $announcesChanges;

    /**
     * @param array<string, mixed>|null $report
     * @param string[] $opaqueFieldTypes
     */
    public function __construct(
        ?array $report,
        array $opaqueFieldTypes,
        ?Connection $connection = null,
        int $anonymousUserId = 10,
        bool $announcesChanges = false
    ) {
        $this->report = $report;
        $this->opaqueFieldTypes = $opaqueFieldTypes;
        $this->connection = $connection;
        $this->anonymousUserId = $anonymousUserId;
        $this->announcesChanges = $announcesChanges;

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
        $report = $this->report;
        if ($report === null) {
            $io->note(sprintf('No settings are read from an Exponential installation, "%s" is not set.', SettingsReader::SETTING));
            $this->showTagAccess($io);

            return self::SUCCESS;
        }

        $io->title('Settings of ' . $report['root']);
        if ($report['environment'] !== null) {
            $io->text('Environment: ' . $report['environment']);
        }
        $rows = [];
        foreach ($report['settings'] as [$siteAccess, $name, $value, $isMapped]) {
            $rows[] = [$siteAccess, $name, $isMapped ? $value : '(set by the project)'];
        }
        $rows[] = ['', 'opaque_field_types', implode(', ', $this->opaqueFieldTypes)];
        $rows[] = ['', 'announce_changes', $this->announcesChanges ? 'true' : 'false'];
        $io->table(['Siteaccess', 'Setting', 'Value'], $rows);

        $this->showContentTable($io);
        $this->showStorage($io);
        $advice = LanguageAdvice::get($report);
        if ($advice !== []) {
            $io->warning($advice);
        }
        $missing = LanguageAdvice::getMissing($report);
        if ($missing !== []) {
            $io->note($missing);
        }

        if ($report['left_out'] !== []) {
            $io->section('Siteaccesses that are left out');
            $leftOut = [];
            foreach ($report['left_out'] as $siteAccess => $reason) {
                $leftOut[] = [$siteAccess, $reason];
            }
            $io->table(['Siteaccess', 'Reason'], $leftOut);
            $io->text('To use one that is protected or an administration, name it in "ibexa.siteaccess.list".');
        }
        if ($report['notes'] !== []) {
            $io->section('Differences from Exponential');
            $io->listing($report['notes']);
        }
        $this->showTagAccess($io);
        $io->note($this->announcesChanges
            ? 'Exponential is told about changes made in the platform. It needs the setting SharedWithPlatform=enabled in the block '
                . '[ContentSettings] of its site.ini; whether it has it is not checked here.'
            : 'Exponential is not told about changes made in the platform and can go on showing what it has cached. Set '
                . '"ibexa.shared_database.announce_changes: true" here and SharedWithPlatform=enabled in the block [ContentSettings] '
                . 'of its site.ini, or clear its content caches after such changes.');

        return $this->showState($io);
    }

    private function showStorage(SymfonyStyle $io): void
    {
        $shared = [];
        foreach ($this->report['settings'] ?? [] as [, $name, $value, $isMapped]) {
            if ($name === 'storage' && $isMapped) {
                $shared[] = $value;
            }
        }
        if ($shared !== []) {
            $io->warning(array_merge(
                ['Images and files uploaded in the platform are stored in the Exponential installation:'],
                array_values(array_unique($shared))
            ));
        }
        $advice = StorageAdvice::get($this->report);
        if ($advice !== []) {
            $io->warning($advice);
        }
    }

    private function showContentTable(SymfonyStyle $io): void
    {
        if ($this->connection === null) {
            return;
        }
        try {
            $advice = ContentTableAdvice::get($this->connection);
        } catch (DBALException $e) {
            // The settings can be shown without a database
            return;
        }
        if ($advice !== []) {
            $io->warning($advice);
        }
    }

    private function showTagAccess(SymfonyStyle $io): void
    {
        if ($this->connection === null) {
            return;
        }
        try {
            $advice = TagAccessAdvice::get($this->connection, $this->anonymousUserId);
        } catch (DBALException $e) {
            // The settings can be shown without a database
            return;
        }
        if ($advice !== []) {
            $io->note($advice);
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
