<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\EventListener;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadataInfo;
use Ibexa\Bundle\Core\Doctrine\CommandConnection;
use Ibexa\Bundle\Core\Doctrine\PlatformTablesFilter;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

/**
 * Keeps the tables of the platform out of the commands of Doctrine that compare a whole database with the entities of
 * the project. No entity describes these tables, so Doctrine would drop them.
 *
 * This is only done with the setting "ibexa.orm.hide_platform_tables". Without it, the commands work as before and a
 * warning says what to look for. All other commands always see every table.
 */
final class PlatformTablesCommandListener implements EventSubscriberInterface
{
    /** Also the path of the setting */
    public const PARAMETER = 'ibexa.orm.hide_platform_tables';

    private const DIFF = 'doctrine:migrations:diff';
    private const UPDATE = 'doctrine:schema:update';
    private const VALIDATE = 'doctrine:schema:validate';

    private const COMMANDS = [
        self::DIFF,
        self::UPDATE,
        self::VALIDATE,
    ];

    /** Records the migrations of the platform and is in no schema. */
    private const MIGRATIONS_TABLE = 'ibexa_doctrine_migration_versions';

    private ContainerInterface $locator;

    private ParameterBagInterface $parameters;

    private PlatformTablesFilter $filter;

    /**
     * @param ContainerInterface $locator has "doctrine", "platform_connection" and, with the bundle of the schema,
     *        "schema_builder". Most commands do not need them.
     */
    public function __construct(
        ContainerInterface $locator,
        ParameterBagInterface $parameters,
        PlatformTablesFilter $filter
    ) {
        $this->locator = $locator;
        $this->parameters = $parameters;
        $this->filter = $filter;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the listeners that stop a command
            ConsoleEvents::COMMAND => ['onConsoleCommand', 0],
            ConsoleEvents::TERMINATE => 'onConsoleTerminate',
        ];
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();
        $name = $command !== null ? (string)$command->getName() : '';
        if (!in_array($name, self::COMMANDS, true) || !$event->commandShouldRun()) {
            return;
        }

        $input = $event->getInput();
        if ($name === self::VALIDATE && $input->getOption('skip-sync')) {
            // Compares nothing with the database
            return;
        }

        $schemaBuilder = $this->getSchemaBuilder();
        if ($schemaBuilder === null) {
            return;
        }

        $expression = $name === self::DIFF ? $input->getOption('filter-expression') : null;
        $isSwitchedOn = $this->parameters->get(self::PARAMETER) === true;
        if ($isSwitchedOn && $expression === null) {
            $this->filter->hide($this->getNamesToHide($schemaBuilder, $name, $input));

            return;
        }

        if ($name === self::UPDATE && !$input->getOption('complete')) {
            // Drops no table
            return;
        }

        if ($this->arePlatformTablesCompared($schemaBuilder, $name, $input, $expression)) {
            (new SymfonyStyle($input, $event->getOutput()))->getErrorStyle()->warning([
                'Doctrine compares tables of the platform too. They can be in the result, up to DROP TABLE. '
                    . 'Read it before you run it.',
                $isSwitchedOn
                    ? sprintf('The option --filter-expression replaces the setting "%s".', self::PARAMETER)
                    : sprintf('The setting "%s: true" leaves them out.', self::PARAMETER),
            ]);
        }
    }

    public function onConsoleTerminate(): void
    {
        $this->filter->showAll();
    }

    /**
     * What an entity of the project describes has to stay visible: Doctrine would create it again.
     *
     * @return string[]
     */
    private function getNamesToHide(
        SchemaBuilderInterface $schemaBuilder,
        string $command,
        InputInterface $input
    ): array {
        $entityManager = $this->getCommandConnection()->getEntityManager($command, $input);
        $entityTables = $entityManager !== null ? $this->getEntityTables($entityManager) : [];

        $names = [self::MIGRATIONS_TABLE];
        $schema = $schemaBuilder->buildSchema();
        foreach ($schema->getTables() as $table) {
            $tableName = self::getUnqualifiedName($table->getName());
            if (in_array($tableName, $entityTables, true)) {
                continue;
            }
            $names[] = $tableName;
            foreach ($table->getColumns() as $column) {
                if ($column->getAutoincrement()) {
                    // PostgreSQL has these for the ids
                    $names[] = sprintf('%s_%s_seq', $tableName, self::getUnqualifiedName($column->getName()));
                }
            }
        }
        foreach ($schema->getSequences() as $sequence) {
            $names[] = self::getUnqualifiedName($sequence->getName());
        }

        return $names;
    }

    /**
     * @return string[]
     */
    private function getEntityTables(EntityManagerInterface $entityManager): array
    {
        $tables = [];
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            $tables[] = strtolower($metadata->getTableName());
            foreach ($metadata->getAssociationMappings() as $mapping) {
                if ($mapping['type'] === ClassMetadataInfo::MANY_TO_MANY && isset($mapping['joinTable']['name'])) {
                    $tables[] = strtolower($mapping['joinTable']['name']);
                }
            }
        }

        return $tables;
    }

    /**
     * Tables that a filter of the project hides already are not compared.
     */
    private function arePlatformTablesCompared(
        SchemaBuilderInterface $schemaBuilder,
        string $command,
        InputInterface $input,
        ?string $expression
    ): bool {
        try {
            $connection = $this->getCommandConnection()->get($command, $input);
            $tables = $expression === null
                ? $this->getTableNames($connection)
                : @preg_grep($expression, $this->getAllTableNames($connection));
            if ($tables === false || $tables === []) {
                return false;
            }

            $platformTables = [self::MIGRATIONS_TABLE];
            foreach ($schemaBuilder->buildSchema()->getTables() as $table) {
                $platformTables[] = self::getUnqualifiedName($table->getName());
            }

            return array_intersect($platformTables, $tables) !== [];
        } catch (Throwable $e) {
            // The command itself tells best what is wrong
            return false;
        }
    }

    /**
     * The option --filter-expression replaces every other filter.
     *
     * @return string[]
     */
    private function getAllTableNames(Connection $connection): array
    {
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(null);
        try {
            return $this->getTableNames($connection);
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }

    /**
     * @return string[]
     */
    private function getTableNames(Connection $connection): array
    {
        return array_map(
            static function (string $name): string {
                return self::getUnqualifiedName($name);
            },
            array_values($connection->getSchemaManager()->listTableNames())
        );
    }

    private static function getUnqualifiedName(string $name): string
    {
        $parts = explode('.', $name);

        return strtolower(trim(end($parts), '"`[]'));
    }

    private function getCommandConnection(): CommandConnection
    {
        return new CommandConnection($this->locator, $this->parameters);
    }

    private function getSchemaBuilder(): ?SchemaBuilderInterface
    {
        /** @var SchemaBuilderInterface|null */
        return $this->locator->has('schema_builder') ? $this->locator->get('schema_builder') : null;
    }
}
