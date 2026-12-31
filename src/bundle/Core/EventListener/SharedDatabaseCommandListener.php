<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\EventListener;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\Migrations\Configuration\Migration\ConfigurationFileWithFallback;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ibexa\Bundle\Core\DependencyInjection\Compiler\ExponentialNamesPass;
use Ibexa\Bundle\Core\Doctrine\SchemaBuilderTablesSchemaListener;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

/**
 * Stops the commands of Doctrine that remove tables of Exponential, on a database Exponential uses too.
 *
 * "doctrine:database:drop" removes the whole database. The others compare all tables of a database with those the
 * platform or the entities of the project describe, and drop the others or write a migration that does. On a shared
 * database the others are the tables of Exponential and its extensions. "schema_filter" makes no difference here: it is
 * not known which tables the project left out.
 *
 * Every other database of the project can be used as before.
 */
final readonly class SharedDatabaseCommandListener implements EventSubscriberInterface
{
    /**
     * "doctrine:schema:update" removes every table it does not know. "doctrine:schema:drop" removes every table in the
     * schema of the entities, to which {@see SchemaBuilderTablesSchemaListener} adds those of the content.
     */
    private const array COMMANDS = [
        'doctrine:schema:drop',
        'doctrine:schema:update',
        self::PROJECT_DIFF,
        self::PLATFORM_DIFF,
        self::DROP_DATABASE,
    ];

    private const string PROJECT_DIFF = 'doctrine:migrations:diff';
    private const string PLATFORM_DIFF = 'ibexa:doctrine:migrations:diff';
    private const string DROP_DATABASE = 'doctrine:database:drop';

    private const string BRIDGE_PARAMETER = 'ezpublish_legacy.enabled';

    /**
     * @param ContainerInterface $locator has "doctrine" and "platform_connection", which most commands do not need
     */
    public function __construct(
        private ContainerInterface $locator,
        private ParameterBagInterface $parameters
    ) {}

    public static function getSubscribedEvents(): array
    {
        // After ConsoleCommandListener, which sets the siteaccess the connection of the platform depends on
        return [ConsoleEvents::COMMAND => ['onConsoleCommand', 64]];
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $name = $event->getCommand()?->getName();
        if ($name === null || !in_array($name, self::COMMANDS, true)) {
            return;
        }

        $input = $event->getInput();

        try {
            $connection = $this->getConnection($name, $input);
            if ($name === self::DROP_DATABASE && $this->isFileMissing($connection)) {
                return;
            }
            if (!$this->isShared($connection)) {
                if ($name === self::DROP_DATABASE) {
                    $this->leaveDatabase($connection);
                }

                return;
            }
            $reason = $this->isSwitchedOn(self::BRIDGE_PARAMETER)
                ? 'Exponential, which is part of this project, uses this database too.'
                : 'Exponential uses this database too.';
        } catch (Throwable $e) {
            if ($name === self::DROP_DATABASE && isset($connection) && $this->isDatabaseMissing($connection)) {
                return;
            }
            $reason = 'It could not be found out whether Exponential uses this database too: ' . $e->getMessage();
        }

        $event->disableCommand();
        (new SymfonyStyle($input, $event->getOutput()))->error(array_merge(
            [sprintf('"%s" was not run. %s', $name, $reason)],
            $name === self::DROP_DATABASE ? [
                'The command removes the whole database, with the content of Exponential and its extensions.',
                'A database that is no longer needed can be removed with the programs of the database server.',
            ] : [
                'The command removes tables or columns that Exponential and its extensions use, or writes a migration that does.',
                'Write the migration by hand: "doctrine:migrations:generate" creates an empty one.',
            ]
        ));
    }

    /**
     * SQL Server drops no database that is in use, and the question whether it is shared has opened a connection to it.
     *
     * The command closes that connection. With the connection pooling of ODBC, which the PHP extension pdo_odbc switches
     * on for the whole process, the server still has it afterwards. So it has to go to another database first.
     */
    private function leaveDatabase(Connection $connection): void
    {
        try {
            if ($connection->getDatabasePlatform() instanceof SQLServerPlatform) {
                $connection->executeStatement('USE master');
                $connection->close();
            }
        } catch (Throwable) {
            // Azure SQL Database cannot change to another one. If that matters, the command says so.
        }
    }

    /**
     * SQLite would create the file of a database that does not exist, only to be asked.
     */
    private function isFileMissing(Connection $connection): bool
    {
        $path = $this->getDatabaseParameters($connection)['path'] ?? null;

        return is_string($path) && $path !== '' && !file_exists($path);
    }

    /**
     * True only when the server says so. A server that does not answer may still have the database.
     */
    private function isDatabaseMissing(Connection $connection): bool
    {
        $params = $this->getDatabaseParameters($connection);
        $name = $params['dbname'] ?? null;
        if (!is_string($name) || $name === '') {
            return false;
        }

        // As the command does it: the server is asked without the name of the database
        unset($params['dbname'], $params['url']);
        if (str_contains((string)($params['driver'] ?? ''), 'pgsql')) {
            $params['dbname'] = $params['default_dbname'] ?? 'postgres';
        }

        try {
            $server = DriverManager::getConnection($params, $connection->getConfiguration());
            $names = $server->createSchemaManager()->listDatabases();
            $server->close();
        } catch (Throwable) {
            return false;
        }

        return !in_array(strtolower($name), array_map('strtolower', $names), true);
    }

    /**
     * @return array<string, mixed>
     */
    private function getDatabaseParameters(Connection $connection): array
    {
        $params = $connection->getParams();

        return $params['primary'] ?? $params;
    }

    /**
     * An empty database, or one without the tables of Exponential, is not shared (yet).
     *
     * The platform records its release in the database of a project that contains Exponential, like in one that was
     * upgraded and left Exponential behind. Only the project tells whether the tables of Exponential are still used.
     */
    private function isShared(Connection $connection): bool
    {
        // The filter of the project may hide the tables of Exponential, but not those of its extensions
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static fn (): bool => true);
        try {
            if (ExponentialDatabase::isUsedBy($connection)) {
                return true;
            }

            $tables = $this->getTableNames($connection);
            if ($this->containsExponential() && array_intersect(ExponentialDatabase::TABLES, $tables) !== []) {
                return true;
            }

            [$contentTable, $siteDataTable] = NamesMiddleware::isUsedBy($connection)
                ? ['ibexa_content', 'ibexa_site_data']
                : ['ezcontentobject', 'ezsite_data'];
            if (in_array($contentTable, $tables, true) && !in_array($siteDataTable, $tables, true)) {
                // MySQL and MariaDB do not list tables the user has no right to
                throw new RuntimeException(sprintf('the table "%s" cannot be read.', $siteDataTable));
            }
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }

        return false;
    }

    /**
     * True with the legacy bridge, with the names of Exponential, or when the settings say that Exponential
     * uses the database.
     */
    private function containsExponential(): bool
    {
        return $this->isSwitchedOn(self::BRIDGE_PARAMETER)
            || $this->isSwitchedOn(ExponentialNamesPass::PARAMETER)
            || $this->isSwitchedOn('ibexa.shared_database.used_by_exponential');
    }

    private function isSwitchedOn(string $parameter): bool
    {
        return $this->parameters->has($parameter)
            && !in_array($this->parameters->get($parameter), [null, false], true);
    }

    /**
     * @return string[]
     */
    private function getTableNames(Connection $connection): array
    {
        return array_map(
            static fn (OptionallyQualifiedName $name): string => strtolower($name->getUnqualifiedName()->getValue()),
            array_values($connection->createSchemaManager()->introspectTableNames())
        );
    }

    /**
     * The connection the command is going to use.
     */
    private function getConnection(
        string $name,
        InputInterface $input
    ): Connection {
        if ($name === self::PLATFORM_DIFF) {
            // It has this connection only, whatever --em and --conn say
            return $this->checkConnection($this->locator->get('platform_connection'));
        }

        /** @var ManagerRegistry $registry */
        $registry = $this->locator->get('doctrine');
        if ($name === self::DROP_DATABASE) {
            return $this->checkConnection($registry->getConnection($this->getOption($input, 'connection')));
        }

        $entityManagerName = $this->getOption($input, 'em');
        if ($name !== self::PROJECT_DIFF) {
            return $this->getConnectionOf($registry, $entityManagerName);
        }

        $connectionName = $this->getOption($input, 'conn');
        $configurationFile = $this->getOption($input, 'configuration');
        if ($configurationFile !== null) {
            $configuration = (new ConfigurationFileWithFallback($configurationFile))->getConfiguration();
            $entityManagerName ??= $configuration->getEntityManagerName();
            $connectionName ??= $configuration->getConnectionName();
        }

        // The migrations use a connection only when their settings name one, or when there is no entity manager at all.
        // Otherwise they ignore --conn and use an entity manager.
        $preferredConnectionName = $this->getParameter('doctrine.migrations.preferred_connection');
        if ($preferredConnectionName !== null || $registry->getManagerNames() === []) {
            return $this->checkConnection($registry->getConnection($connectionName ?? $preferredConnectionName));
        }

        return $this->getConnectionOf(
            $registry,
            $entityManagerName ?? $this->getParameter('doctrine.migrations.preferred_em')
        );
    }

    private function getConnectionOf(
        ManagerRegistry $registry,
        ?string $entityManagerName
    ): Connection {
        $entityManager = $registry->getManager($entityManagerName);

        return $this->checkConnection(
            $entityManager instanceof EntityManagerInterface ? $entityManager->getConnection() : null
        );
    }

    private function checkConnection(?object $connection): Connection
    {
        if (!$connection instanceof Connection) {
            throw new RuntimeException('its connection is not one of Doctrine DBAL.');
        }

        return $connection;
    }

    private function getOption(
        InputInterface $input,
        string $name
    ): ?string {
        $value = $input->hasOption($name) ? $input->getOption($name) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function getParameter(string $name): ?string
    {
        $value = $this->parameters->has($name) ? $this->parameters->get($name) : null;

        return is_string($value) ? $value : null;
    }
}
