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
use Ibexa\Core\Persistence\Legacy\SharedDatabase\TagAccessAdvice;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Shows which settings the container has from the Exponential installation the project points to.
 */
final class ShowExponentialSettingsCommand extends Command
{
    /** @var string named here, so that other commands do not create this one and its connection */
    protected static $defaultName = 'exponential:settings:show';

    /** @var array<string, mixed>|null */
    private $report;

    /** @var string[] */
    private $opaqueFieldTypes;

    /** @var Connection|null */
    private $connection;

    /** @var int */
    private $anonymousUserId;

    /**
     * @param array<string, mixed>|null $report
     * @param string[] $opaqueFieldTypes
     */
    public function __construct(
        ?array $report,
        array $opaqueFieldTypes,
        ?Connection $connection = null,
        int $anonymousUserId = 10
    ) {
        $this->report = $report;
        $this->opaqueFieldTypes = $opaqueFieldTypes;
        $this->connection = $connection;
        $this->anonymousUserId = $anonymousUserId;

        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription('Shows the settings that are read from an Exponential installation');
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
            $this->showTagAccess($io);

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
        $advice = LanguageAdvice::get($this->report);
        if ($advice !== []) {
            $io->warning($advice);
        }
        $missing = LanguageAdvice::getMissing($this->report);
        if ($missing !== []) {
            $io->note($missing);
        }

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
        $this->showTagAccess($io);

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
