<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationFileWithFallback;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Finds the connection a command of Doctrine or of the platform is going to use.
 *
 * @internal
 */
final readonly class CommandConnection
{
    /**
     * @param ContainerInterface $locator has "doctrine" and "platform_connection", which most commands do not need
     */
    public function __construct(
        private ContainerInterface $locator,
        private ParameterBagInterface $parameters
    ) {}

    /**
     * @throws RuntimeException when it is not a connection of Doctrine DBAL
     */
    public function get(
        string $name,
        InputInterface $input
    ): Connection {
        if (!str_starts_with($name, 'doctrine:')) {
            // The commands of the platform have this connection only, whatever --em and --conn say
            return $this->checkConnection($this->locator->get('platform_connection'));
        }

        /** @var ManagerRegistry $registry */
        $registry = $this->locator->get('doctrine');
        if (str_starts_with($name, 'doctrine:database:')) {
            return $this->checkConnection($registry->getConnection($this->getOption($input, 'connection')));
        }

        $entityManagerName = $this->getOption($input, 'em');
        if (!str_starts_with($name, 'doctrine:migrations:')) {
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
