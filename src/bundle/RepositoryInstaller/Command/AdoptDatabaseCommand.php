<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Command;

use Doctrine\DBAL\Schema\Index\IndexedColumn;
use Doctrine\DBAL\Schema\Table;
use Ibexa\Bundle\Core\DependencyInjection\Exponential\LanguageAdvice;
use Ibexa\Bundle\Core\DependencyInjection\Exponential\StorageAdvice;
use Ibexa\Bundle\RepositoryInstaller\Adoption\AdoptionPlan;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use Ibexa\Bundle\RepositoryInstaller\Adoption\FieldTypeInspector;
use Ibexa\Bundle\RepositoryInstaller\Adoption\MigrationRecorder;
use Ibexa\Bundle\RepositoryInstaller\Adoption\SchemaAdopter;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lets the platform use the database of an existing Exponential 6 installation, next to that installation.
 */
#[AsCommand(
    name: 'exponential:database:adopt',
    description: 'Prepares the database of an existing Exponential 6 installation for the platform, which then shares it',
    aliases: ['ibexa:database:adopt']
)]
final class AdoptDatabaseCommand extends Command
{
    /**
     * @param array<string, mixed>|null $exponentialSettings what is read from the Exponential installation, if anything
     */
    public function __construct(
        private readonly DatabaseContentInspector $databaseContentInspector,
        private readonly SchemaAdopter $schemaAdopter,
        private readonly FieldTypeInspector $fieldTypeInspector,
        private readonly CacheItemPoolInterface $cachePool,
        private readonly ?MigrationRecorder $migrationRecorder = null,
        private readonly ?ExponentialNames $exponentialNames = null,
        private readonly ?array $exponentialSettings = null,
        private readonly ?ExtraLanguagesSupport $extraLanguagesSupport = null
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
                'Add what is missing. Without this option the command only shows the plan.'
            )
            ->addOption(
                'backup-exists',
                null,
                InputOption::VALUE_NONE,
                'Confirm that a backup of the database exists. Required with --apply when no question can be asked.'
            )
            ->addOption(
                'dump-sql',
                null,
                InputOption::VALUE_NONE,
                'Show the SQL statements of the plan'
            )
            ->addOption(
                'widen-columns',
                null,
                InputOption::VALUE_NONE,
                'Also give the columns named as too short the length the platform needs. Without --apply it shows the statements.'
            )
            ->setHelp(
                <<<EOT
The command <info>%command.name%</info> compares the database with the schema of the platform and adds the tables,
columns and indexes that are missing. It drops, renames and changes nothing that exists, and writes no content.
Exponential 6 keeps working on the same database.

The tables keep the names of Exponential ("ezcontentobject"), which the platform has to be told first:

    ibexa:
        shared_database:
            names: exponential

Show the plan, changing nothing:

    <info>%command.full_name%</info>

Carry it out, after a backup of the database:

    <info>%command.full_name% --apply</info>

The same in a script:

    <info>%command.full_name% --apply --backup-exists --no-interaction</info>

A column that refuses a text the platform accepts is named and left as it is. To widen it as well, which keeps every
value, show the statements first, then carry them out:

    <info>%command.full_name% --widen-columns</info>
    <info>%command.full_name% --widen-columns --apply</info>

With <info>ibexa.shared_database.exponential_root</info> the platform notices edits in Exponential within seconds. Without it an
edit does not clear the persistence cache of the platform. Then set <info>CACHE_POOL=ibexa.cache_pool.none</info>
(or <info>cache_service_name</info> in the settings of the siteaccesses) to read all content from the database, or clear the
cache after edits in Exponential.

In the other direction Exponential can go on showing what it has cached. Set <info>ibexa.shared_database.announce_changes</info>
to true, and SharedWithPlatform=enabled in the block [ContentSettings] of Exponential's site.ini. An Exponential that
does not have this setting needs its content caches cleared after edits in the platform.

Running it again is safe: it only adds what is still missing. For an empty database use
<info>exponential:install</info> instead.
EOT
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);

        $refusal = $this->getRefusal();
        if ($refusal !== null) {
            $io->error($refusal);

            return self::FAILURE;
        }

        $result = $this->adopt($io, $input, $output);
        $advice = StorageAdvice::get($this->exponentialSettings);
        if ($result === self::SUCCESS && $advice !== []) {
            $io->note($advice);
        }
        $missingLanguages = LanguageAdvice::getMissing($this->exponentialSettings);
        if ($result === self::SUCCESS && $missingLanguages !== []) {
            $io->note($missingLanguages);
        }
        $tagAdvice = $result === self::SUCCESS ? $this->databaseContentInspector->getTagAccessAdvice() : [];
        if ($tagAdvice !== []) {
            $io->note($tagAdvice);
        }
        $limitedRoles = $result === self::SUCCESS
            ? $this->databaseContentInspector->getRolesWithStateAssignLocationLimitations()
            : [];
        if ($limitedRoles !== []) {
            $io->warning(sprintf(
                'These roles have a "state/assign" policy with a Location or Subtree limitation: %s. The platform does not '
                . 'support this limitation, and the policy gives no right there. It is left as it is.',
                implode(', ', $limitedRoles)
            ));
        }

        return $result;
    }

    private function adopt(
        SymfonyStyle $io,
        InputInterface $input,
        OutputInterface $output
    ): int {
        $plan = $this->schemaAdopter->plan();
        $widensColumns = $input->getOption('widen-columns') && $plan->getShortColumns() !== [];
        $this->showDifferences($io, $plan);
        $this->showShortColumns($io, $plan, $widensColumns);
        $this->showSettings($io);
        $this->warnAboutPackages($io);

        if ($plan->isEmpty() && !$widensColumns) {
            return $this->finishCompleteSchema($io, (bool)$input->getOption('apply'));
        }

        $this->showPlan($io, $plan);
        $collationNotice = $this->schemaAdopter->getCollationNotice($plan);
        if ($collationNotice !== null) {
            $io->getErrorStyle()->note($collationNotice);
        }
        $statements = $input->getOption('dump-sql') ? $this->schemaAdopter->getSql($plan) : [];
        if ($widensColumns && ($input->getOption('dump-sql') || !$input->getOption('apply'))) {
            array_push($statements, ...$this->schemaAdopter->getWideningSql($plan));
        }
        if ($statements !== []) {
            $io->section('SQL');
            foreach ($statements as $statement) {
                $output->writeln($statement . ';', OutputInterface::OUTPUT_RAW);
            }
            $io->newLine();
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
            if (!$io->confirm('Does a backup of this database exist, and shall the changes be made now?', false)) {
                $io->note('Nothing was changed.');

                return self::SUCCESS;
            }
        }

        $this->schemaAdopter->apply($plan, $widensColumns);
        $this->extraLanguagesSupport?->register();
        $this->recordMigrations($io);
        $this->cachePool->clear();

        $io->note(
            'The platform caches content. It notices edits made in Exponential with "ibexa.shared_database.exponential_root". '
            . 'Without that setting, set CACHE_POOL=ibexa.cache_pool.none to always read the database, or clear the cache '
            . 'pool "ibexa.cache_pool" after such edits.'
        );
        $io->note(
            'Exponential caches pages and can go on showing them after edits made in the platform. Set '
            . '"ibexa.shared_database.announce_changes: true" here and SharedWithPlatform=enabled in the block [ContentSettings] '
            . 'of its site.ini, or clear its content caches after such edits.'
        );
        $io->success('The platform can use this database now, together with the Exponential installation it belongs to.');

        return self::SUCCESS;
    }

    private function getRefusal(): ?string
    {
        if ($this->databaseContentInspector->isMongoDb()) {
            return 'On MongoDB there is nothing to adopt: the platform uses the collections of Exponential as they are. '
                . 'Run exponential:install instead. In a database with content it only adds missing collections and '
                . 'indexes, and changes no content.';
        }
        $untypedColumns = $this->schemaAdopter->findUntypedColumns();
        if ($untypedColumns !== []) {
            return sprintf(
                'Nothing was changed. These columns have no type, and the platform cannot read their tables: %s. '
                . 'Create each of these tables again with a type for every column, copy its rows, then run this command again.',
                implode(', ', $untypedColumns)
            );
        }
        if ($this->databaseContentInspector->isEmpty()) {
            return 'The database is empty. Use exponential:install to create a new installation.';
        }
        if (!$this->databaseContentInspector->hasExponentialContentTable()) {
            return $this->databaseContentInspector->hasPlatformContentTable()
                ? 'The database has the table names of the platform ("ibexa_content"): there is nothing to adopt. '
                    . 'If "ibexa.shared_database.names" or "exponential_root" is set, set "names: platform" there. Then run the migrations.'
                : 'The database has tables, but no "ezcontentobject": it does not belong to an Exponential installation. '
                    . 'Check the configured connection, or use exponential:install on an empty database.';
        }
        $usesExponentialNames = $this->databaseContentInspector->usesExponentialNames();
        $usesEmptyTables = $this->databaseContentInspector->usesEmptyOneOfBothContentTables();
        if (!$usesExponentialNames && !$usesEmptyTables && $this->databaseContentInspector->hasBothContentTables()) {
            return 'The platform uses its own tables ("ibexa_content"), and those of the Exponential kernel are beside them: '
                . 'there is nothing to adopt. Do not set "ibexa.shared_database.names: exponential".';
        }
        if ($usesExponentialNames && $usesEmptyTables) {
            return 'The platform is set to use the tables of Exponential, which have no content. The database has tables of '
                . 'the platform too. If the content is in those, set "ibexa.shared_database.names: platform" in '
                . 'config/packages/ibexa.yaml, also next to "exponential_root", and clear the cache. Do not run exponential:install.';
        }
        if (!$usesExponentialNames) {
            return 'The database has the table names of Exponential ("ezcontentobject"), and the platform is not set to use them. '
                . 'Set "ibexa.shared_database.names: exponential" in config/packages/ibexa.yaml, or "exponential_root" there '
                . 'to use the settings of the installation too, then run this command again.';
        }
        if ($this->databaseContentInspector->countContentItems() === 0) {
            return 'The database has no content items: its installation was not finished. '
                . 'Finish the installation of Exponential first, or use exponential:install to create a new one.';
        }

        return null;
    }

    private function warnAboutPackages(SymfonyStyle $io): void
    {
        $obstacle = $this->extraLanguagesSupport === null ? null : ExtraLanguagesSupport::getObstacle();
        if ($obstacle !== null) {
            $io->warning($obstacle . ' Then run this command again.');
        }
    }

    private function finishCompleteSchema(
        SymfonyStyle $io,
        bool $apply
    ): int {
        $isNoted = $this->extraLanguagesSupport === null || $this->extraLanguagesSupport->isRegistered()
            || ExtraLanguagesSupport::getObstacle() !== null;
        $recordable = $this->migrationRecorder === null ? [] : $this->migrationRecorder->getRecordable();
        if ($recordable === [] && $isNoted) {
            $io->success('Nothing to do: the database has every table, column and index the platform needs.');

            return self::SUCCESS;
        }

        // Only rows of the platform's own migration table are added, so this needs no backup
        if ($apply) {
            $this->extraLanguagesSupport?->register();
            $this->recordMigrations($io);
            $io->success('The database has every table, column and index the platform needs.');

            return self::SUCCESS;
        }

        if ($recordable !== []) {
            $io->section('Migrations with nothing left to do, to be recorded as executed');
            $io->listing($recordable);
        }
        if (!$isNoted) {
            $io->text('To be noted for Exponential: this version can save in more than 62 content languages.');
        }
        $io->note('Nothing was changed. Run the command again with --apply.');

        return self::SUCCESS;
    }

    private function recordMigrations(SymfonyStyle $io): void
    {
        if ($this->migrationRecorder === null) {
            return;
        }

        $recorded = $this->migrationRecorder->record();
        if ($recorded !== []) {
            $io->section('Migrations with nothing left to do, recorded as executed');
            $io->listing($recorded);
        }

        $pending = $this->migrationRecorder->getPending();
        if ($pending !== []) {
            $io->section('Migrations left for you to run');
            $io->definitionList(...array_map(
                static function (
                    string $version,
                    string $description
                ): array {
                    return [$version => $description];
                },
                array_keys($pending),
                array_values($pending)
            ));
            $io->text([
                'They change rows Exponential uses as well, so this command does not run them. Read what they do,',
                'then run ibexa:doctrine:migrations:migrate, or record one you do not want with',
                'ibexa:doctrine:migrations:version --add.',
            ]);
        }
    }

    private function showPlan(
        SymfonyStyle $io,
        AdoptionPlan $plan
    ): void {
        if ($plan->getTables() !== []) {
            $io->section('Missing tables');
            $io->listing(array_map($this->getTableName(...), array_values($plan->getTables())));
        }
        if ($plan->getColumns() !== []) {
            $io->section('Missing columns');
            $io->listing(array_map(
                fn (array $missing): string => sprintf(
                    '%s.%s',
                    $this->getTableName($missing['table']),
                    $missing['column']->getObjectName()->toString()
                ),
                $plan->getColumns()
            ));
        }
        if ($plan->getIndexes() !== []) {
            $io->section('Missing indexes');
            $io->listing(array_map(
                fn (array $missing): string => sprintf(
                    '%s on %s (%s)',
                    $missing['index']->getObjectName()->toString(),
                    $this->getTableName($missing['table']),
                    implode(', ', array_map(
                        static fn (IndexedColumn $column): string => $column->getColumnName()->toString(),
                        $missing['index']->getIndexedColumns()
                    ))
                ),
                $plan->getIndexes()
            ));
        }
    }

    /**
     * Shows what the platform reads differently from Exponential, and the settings that make both agree.
     */
    private function showSettings(SymfonyStyle $io): void
    {
        $unknown = $this->fieldTypeInspector->getUnknown();
        $notStored = $this->fieldTypeInspector->getNotStored();
        $roles = $this->databaseContentInspector->getRolesWithNodeAndSubtreeLimitations();
        $settings = [];

        if ($unknown !== [] || $notStored !== []) {
            $io->section('Field types without an implementation in the platform');
            $rows = [];
            foreach ($unknown as $fieldType => $contentTypes) {
                $rows[] = [$fieldType, 'content cannot be loaded', implode(', ', $contentTypes)];
            }
            foreach ($notStored as $fieldType => $contentTypes) {
                $rows[] = [$fieldType, 'an edit in the platform empties it', implode(', ', $contentTypes)];
            }
            $io->table(['Field type', 'Effect', 'Content types'], $rows);
            $io->text([
                'Install a package that implements them, or name them in "opaque_field_types": the platform then loads and',
                'edits the content, and keeps the data of these fields without showing it.',
            ]);
            $settings[] = sprintf(
                'opaque_field_types: [%s]',
                implode(', ', array_merge(array_keys($unknown), array_keys($notStored)))
            );
        }

        if ($roles !== []) {
            $io->section('Roles that give less access in the platform');
            $io->listing($roles);
            $io->text([
                'They have a policy with both a Node and a Subtree limitation. Exponential gives access to content that',
                'matches either of them, the platform asks for both unless "node_or_subtree_policies" is set.',
            ]);
            $settings[] = 'node_or_subtree_policies: true';
        }

        if ($settings === []) {
            return;
        }

        $io->text(['', 'Settings for config/packages/ibexa.yaml:', '', '    ibexa:', '        shared_database:']);
        $io->text(array_map(static function (string $setting): string {
            return '            ' . $setting;
        }, $settings));
        $io->newLine();
    }

    private function showDifferences(
        SymfonyStyle $io,
        AdoptionPlan $plan
    ): void {
        if ($plan->getDifferences() === []) {
            return;
        }

        $io->section('Definitions that differ, left as they are');
        $io->table(['Table', 'Column or index', 'Difference'], array_map(
            fn (array $difference): array => [
                $this->getStoredName($difference['table']),
                $difference['name'],
                $difference['problem'],
            ],
            $plan->getDifferences()
        ));
    }

    private function showShortColumns(
        SymfonyStyle $io,
        AdoptionPlan $plan,
        bool $widensColumns
    ): void {
        if ($plan->getShortColumns() === []) {
            return;
        }

        $io->section($widensColumns ? 'Columns to widen' : 'Columns that are too short');
        $io->listing(array_map(
            fn (array $short): string => sprintf(
                '%s.%s: %d characters, the platform accepts %d',
                $this->getTableName($short['table']),
                $short['column']->getObjectName()->getIdentifier()->getValue(),
                $short['column']->getLength(),
                $short['length']
            ),
            $plan->getShortColumns()
        ));
        if (!$widensColumns) {
            $io->text([
                'The platform cannot save a longer text there: a content type whose text line has a longer default value ends in',
                'a database error, and keeps the old one. Nothing that is stored is lost. Add --widen-columns to widen them.',
            ]);
        }
    }

    private function getTableName(Table $table): string
    {
        return $this->getStoredName($table->getObjectName()->getUnqualifiedName()->getValue());
    }

    /**
     * The name in the database, as Exponential and the administrator know it.
     */
    private function getStoredName(string $table): string
    {
        return $this->exponentialNames?->getStoredTable($table) ?? $table;
    }
}
