<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Configuration;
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
final class CommandConnection
{
    private const PREFERRED_CONNECTION = 'doctrine.migrations.preferred_connection';

    private ContainerInterface $locator;

    private ParameterBagInterface $parameters;

    /**
     * @param ContainerInterface $locator has "doctrine" and "platform_connection", which most commands do not need
     */
    public function __construct(
        ContainerInterface $locator,
        ParameterBagInterface $parameters
    ) {
        $this->locator = $locator;
        $this->parameters = $parameters;
    }

    /**
     * @throws RuntimeException when it is not a connection of Doctrine DBAL
     */
    public function get(
        string $name,
        InputInterface $input
    ): Connection {
        if (strpos($name, 'doctrine:') !== 0) {
            // The commands of the platform have this connection only, whatever --em and --conn say
            return $this->checkConnection($this->locator->get('platform_connection'));
        }

        /** @var ManagerRegistry $registry */
        $registry = $this->locator->get('doctrine');
        if (strpos($name, 'doctrine:database:') === 0) {
            return $this->checkConnection($registry->getConnection($this->getOption($input, 'connection')));
        }

        $entityManager = $this->getEntityManager($name, $input);

        return $entityManager !== null
            ? $entityManager->getConnection()
            : $this->checkConnection($registry->getConnection($this->getMigrationsConnectionName($input)));
    }

    /**
     * @param string $name of a command that compares or changes tables, "doctrine:migrations:..." or "doctrine:schema:..."
     *
     * @return EntityManagerInterface|null null when the migrations use a connection without an entity manager
     *
     * @throws RuntimeException when it is not an entity manager of Doctrine ORM
     */
    public function getEntityManager(
        string $name,
        InputInterface $input
    ): ?EntityManagerInterface {
        /** @var ManagerRegistry $registry */
        $registry = $this->locator->get('doctrine');
        $entityManagerName = $this->getOption($input, 'em');
        if (strpos($name, 'doctrine:migrations:') === 0) {
            // The migrations use a connection only when their settings name one, or when there is no entity manager at all.
            // Otherwise they ignore --conn and use an entity manager.
            if ($this->getParameter(self::PREFERRED_CONNECTION) !== null || $registry->getManagerNames() === []) {
                return null;
            }
            $configuration = $this->getMigrationsConfiguration($input);
            $entityManagerName = $entityManagerName
                ?? ($configuration !== null ? $configuration->getEntityManagerName() : null)
                ?? $this->getParameter('doctrine.migrations.preferred_em');
        }

        $entityManager = $registry->getManager($entityManagerName);
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new RuntimeException('its connection is not one of Doctrine DBAL.');
        }

        return $entityManager;
    }

    private function getMigrationsConnectionName(InputInterface $input): ?string
    {
        $configuration = $this->getMigrationsConfiguration($input);

        return $this->getOption($input, 'conn')
            ?? ($configuration !== null ? $configuration->getConnectionName() : null)
            ?? $this->getParameter(self::PREFERRED_CONNECTION);
    }

    private function getMigrationsConfiguration(InputInterface $input): ?Configuration
    {
        $file = $this->getOption($input, 'configuration');

        return $file !== null ? (new ConfigurationFileWithFallback($file))->getConfiguration() : null;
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
