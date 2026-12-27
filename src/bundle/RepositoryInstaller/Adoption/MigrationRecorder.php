<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use DateTimeImmutable;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Metadata\AvailableMigration;
use Doctrine\Migrations\Metadata\MigrationPlan;
use Doctrine\Migrations\Metadata\MigrationPlanList;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\ExecutionResult;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaMigrationTag;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaOnlyDependencyFactory;

/**
 * Records the platform's migrations an adopted database does not need as executed.
 *
 * Every migration tagged with {@see IbexaMigrationTag::TAG} that has not run yet is asked for its statements, without
 * executing them. One without any has nothing left to do (the baseline migrations on a complete schema, for example)
 * and is recorded, so that a later "migrate" does not go through it again. One with statements changes data; it stays
 * pending, for the administrator to run.
 *
 * Not registered when "ibexa/doctrine-migrations" isn't installed/enabled, see {@see IbexaOnlyDependencyFactory}.
 */
final class MigrationRecorder
{
    private DependencyFactory $dependencyFactory;

    public function __construct(DependencyFactory $dependencyFactory)
    {
        $this->dependencyFactory = $dependencyFactory;
    }

    /**
     * @return list<string> the migrations {@see record()} would record on the database as it is
     */
    public function getRecordable(): array
    {
        $recordable = [];
        foreach ($this->getNotExecuted() as $migration) {
            if (!$this->hasStatements($migration)) {
                $recordable[] = (string)$migration->getVersion();
            }
        }

        return $recordable;
    }

    /**
     * @return list<string> the recorded migrations
     */
    public function record(): array
    {
        $recordable = $this->getRecordable();
        if ($recordable === []) {
            return [];
        }

        $metadataStorage = $this->dependencyFactory->getMetadataStorage();
        $metadataStorage->ensureInitialized();
        foreach ($this->getNotExecuted() as $migration) {
            if (in_array((string)$migration->getVersion(), $recordable, true)) {
                $metadataStorage->complete(
                    new ExecutionResult($migration->getVersion(), Direction::UP, new DateTimeImmutable())
                );
            }
        }

        return $recordable;
    }

    /**
     * @return array<string, string> the descriptions of the migrations that are still to be run, by version
     */
    public function getPending(): array
    {
        $pending = [];
        foreach ($this->getNotExecuted() as $migration) {
            $pending[(string)$migration->getVersion()] = $migration->getMigration()->getDescription();
        }

        return $pending;
    }

    /**
     * @return list<AvailableMigration>
     */
    private function getNotExecuted(): array
    {
        $executed = $this->dependencyFactory->getMetadataStorage()->getExecutedMigrations();

        return array_values(array_filter(
            $this->dependencyFactory->getMigrationPlanCalculator()->getMigrations()->getItems(),
            static function (AvailableMigration $migration) use ($executed): bool {
                return !$executed->hasMigration($migration->getVersion());
            }
        ));
    }

    /**
     * What "migrate --dry-run" does for this one migration.
     */
    private function hasStatements(AvailableMigration $migration): bool
    {
        $configuration = (new MigratorConfiguration())->setDryRun(true);
        $plan = new MigrationPlanList(
            [new MigrationPlan($migration->getVersion(), $migration->getMigration(), Direction::UP)],
            Direction::UP
        );
        foreach ($this->dependencyFactory->getMigrator()->migrate($plan, $configuration) as $queries) {
            if ($queries !== []) {
                return true;
            }
        }

        return false;
    }
}
