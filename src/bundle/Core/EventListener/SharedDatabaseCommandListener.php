<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\EventListener;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationFileWithFallback;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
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
 * Stops the commands of Doctrine that remove the tables they do not know, on a database Exponential uses too.
 *
 * They compare all tables of a database with those the platform or the entities of the project describe, and drop the
 * others or write a migration that does. On a shared database the others are the tables of Exponential and its
 * extensions. "schema_filter" makes no difference here: it is not known which tables the project left out.
 *
 * Every other database of the project can be used as before.
 */
final class SharedDatabaseCommandListener implements EventSubscriberInterface
{
    private const array COMMANDS = [
        'doctrine:schema:drop',
        self::UPDATE,
        'doctrine:migrations:diff',
        self::PLATFORM_DIFF,
    ];

    /** Without --complete it only changes the tables the entities describe. */
    private const string UPDATE = 'doctrine:schema:update';

    private const string PLATFORM_DIFF = 'ibexa:doctrine:migrations:diff';

    /** The table with the version, for a database that has the table with the content. */
    private const array SITE_DATA_TABLES = [
        'ezcontentobject' => 'ezsite_data',
        'ibexa_content' => 'ibexa_site_data',
    ];

    /** Tables of every Exponential database, none of which the platform has. */
    private const array EXPONENTIAL_TABLES = [
        'ezoperation_memento',
        'ezpending_actions',
        'ezsession',
        'eztrigger',
        'ezworkflow',
    ];

    /** Has "doctrine" and "platform_connection", which most commands do not need. */
    private ContainerInterface $locator;

    private ParameterBagInterface $parameters;

    public function __construct(
        ContainerInterface $locator,
        ParameterBagInterface $parameters
    ) {
        $this->locator = $locator;
        $this->parameters = $parameters;
    }

    public static function getSubscribedEvents(): array
    {
        // After ConsoleCommandListener, which sets the siteaccess the connection of the platform depends on
        return [ConsoleEvents::COMMAND => ['onConsoleCommand', 64]];
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();
        $name = $command !== null ? (string)$command->getName() : '';
        $input = $event->getInput();
        if (!in_array($name, self::COMMANDS, true)) {
            return;
        }

        try {
            if ($name === self::UPDATE && !$input->getOption('complete')) {
                $entityTable = $this->findEntityTableLikeExponential($input);
                if ($entityTable === null) {
                    return;
                }
            }
            if (!$this->isShared($this->getConnection($name, $input))) {
                return;
            }
            $reason = $this->containsExponential()
                ? 'Exponential, which is part of this project, uses this database too.'
                : 'Exponential uses this database too.';
            if (isset($entityTable)) {
                $reason .= sprintf(
                    ' An entity describes the table "%s", whose name is one Exponential uses for its own tables.',
                    $entityTable
                );
            }
        } catch (Throwable $e) {
            $reason = 'It could not be found out whether Exponential uses this database too: ' . $e->getMessage();
        }

        $event->disableCommand();
        (new SymfonyStyle($input, $event->getOutput()))->error([
            sprintf('"%s" was not run. %s', $name, $reason),
            'The command removes tables or columns that Exponential and its extensions use, or writes a migration that does.',
            'Write the migration by hand: "doctrine:migrations:generate" creates an empty one.',
        ]);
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
        $configuration->setSchemaAssetsFilter(null);
        try {
            $tables = array_map('strtolower', $connection->createSchemaManager()->listTableNames());
            foreach (self::SITE_DATA_TABLES as $contentTable => $siteDataTable) {
                if (in_array($siteDataTable, $tables, true)) {
                    if ($this->isInstalledByExponential($connection, $siteDataTable)) {
                        return true;
                    }
                } elseif (in_array($contentTable, $tables, true)) {
                    // MySQL and MariaDB do not list tables the user has no right to
                    throw new RuntimeException(sprintf('the table "%s" cannot be read.', $siteDataTable));
                }
            }

            return $this->containsExponential() && array_intersect(self::EXPONENTIAL_TABLES, $tables) !== [];
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }

    /**
     * Exponential records its version as "ezpublish-version", the platform "ibexa-release", or "ezplatform-release"
     * before version 4. A database that was upgraded to the platform has both.
     */
    private function isInstalledByExponential(
        Connection $connection,
        string $siteDataTable
    ): bool {
        $names = $connection->fetchFirstColumn('SELECT name FROM ' . $siteDataTable);

        return in_array('ezpublish-version', $names, true)
            && array_intersect(['ibexa-release', 'ezplatform-release'], $names) === [];
    }

    /**
     * True with the legacy bridge.
     */
    private function containsExponential(): bool
    {
        return $this->parameters->has('ezpublish_legacy.enabled')
            && $this->parameters->get('ezpublish_legacy.enabled') === true;
    }

    /**
     * The tables of Exponential itself start with "ez" or "exp"; one of the project with such a name counts as well.
     * Doctrine removes the columns an entity does not have.
     */
    private function findEntityTableLikeExponential(InputInterface $input): ?string
    {
        $entityManager = $this->locator->get('doctrine')->getManager($this->getOption($input, 'em'));
        if ($entityManager instanceof EntityManagerInterface) {
            foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
                if (preg_match('/^(ez|exp)/i', $metadata->getTableName()) === 1) {
                    return $metadata->getTableName();
                }
            }
        }

        return null;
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
            return $this->locator->get('platform_connection');
        }

        /** @var ManagerRegistry $registry */
        $registry = $this->locator->get('doctrine');
        $entityManagerName = $this->getOption($input, 'em');
        if ($name !== 'doctrine:migrations:diff') {
            return $this->getConnectionOf($registry, $entityManagerName);
        }

        $connectionName = $this->getOption($input, 'conn');
        $configurationFile = $this->getOption($input, 'configuration');
        if ($configurationFile !== null) {
            $configuration = (new ConfigurationFileWithFallback($configurationFile))->getConfiguration();
            $entityManagerName = $entityManagerName ?? $configuration->getEntityManagerName();
            $connectionName = $connectionName ?? $configuration->getConnectionName();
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
