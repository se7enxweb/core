<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Compiler;

use Ibexa\Core\Base\Container\Compiler\AbstractFieldTypeBasedPass;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesSchemaManagerFactory;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Lets the repositories work on databases with the names of Exponential, if "ibexa.shared_database.names" says so.
 *
 * @internal
 */
final class ExponentialNamesPass extends AbstractFieldTypeBasedPass
{
    public const string PARAMETER = 'ibexa.shared_database.exponential_names';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PARAMETER) || $container->getParameter(self::PARAMETER) !== true) {
            return;
        }

        $container->setDefinition(
            ExponentialNames::class,
            new Definition(ExponentialNames::class, [$this->getStoredFieldTypes($container)])
        );
        $names = new Reference(ExponentialNames::class);
        $middleware = new Definition(NamesMiddleware::class, [$names]);
        foreach ($this->getConnections($container) as $connection) {
            $middleware->addTag(
                'doctrine.middleware',
                ['connection' => $connection, 'priority' => NamesMiddleware::PRIORITY]
            );
            $this->decorateSchemaManagerFactory($container, $connection, $names);
        }
        $container->setDefinition(NamesMiddleware::class, $middleware);
    }

    /**
     * @return array<string, string> platform identifier => stored identifier
     */
    private function getStoredFieldTypes(ContainerBuilder $container): array
    {
        $fieldTypes = [];
        foreach ($this->getFieldTypeServiceIds($container) as $tags) {
            foreach ($tags as $tag) {
                if (isset($tag['legacy_alias'])) {
                    $fieldTypes[$tag['alias']] = $tag['legacy_alias'];
                }
            }
        }

        return $fieldTypes;
    }

    /**
     * @return string[] names of the connections the repositories store and search content with, and of those the
     *         file cluster stores its list of files with
     */
    private function getConnections(ContainerBuilder $container): array
    {
        $connections = [];
        /** @var array<string, array<string, array<string, mixed>|null>> $repositories */
        $repositories = $container->getParameter('ibexa.repositories');
        foreach ($repositories as $repository) {
            // The fallbacks are those of StorageConnectionFactory and of the ConnectionFactory of the search engine
            $connections[] = $repository['storage']['connection'] ?? 'default';
            $connections[] = $repository['search']['connection'] ?? $this->getDefaultConnection($container);
        }

        /** @var array<string, array<string, mixed>> $metadataHandlers */
        $metadataHandlers = $container->hasParameter('ibexa.io.metadata_handlers')
            ? $container->getParameter('ibexa.io.metadata_handlers')
            : [];
        foreach ($metadataHandlers as $handler) {
            if (isset($handler['connection'])) {
                $connections[] = $this->getConnectionName($container, $handler['connection']);
            }
        }

        return array_values(
            array_filter(
                array_unique($connections),
                static fn (string $name): bool => $container->hasDefinition(self::getConfigurationId($name))
            )
        );
    }

    private function getDefaultConnection(ContainerBuilder $container): string
    {
        $name = $container->hasParameter('doctrine.default_connection')
            ? $container->getParameter('doctrine.default_connection')
            : null;

        return is_string($name) ? $name : 'default';
    }

    /**
     * @param string $serviceId e.g. "doctrine.dbal.dfs_connection", or an alias like "database_connection"
     */
    private function getConnectionName(
        ContainerBuilder $container,
        string $serviceId
    ): string {
        while ($container->hasAlias($serviceId)) {
            $serviceId = (string)$container->getAlias($serviceId);
        }

        return preg_replace('/^doctrine\.dbal\.(.+)_connection$/', '$1', $serviceId) ?? $serviceId;
    }

    private function decorateSchemaManagerFactory(
        ContainerBuilder $container,
        string $connection,
        Reference $names
    ): void {
        $configuration = $container->getDefinition(self::getConfigurationId($connection));
        $innerFactory = new Reference('doctrine.dbal.default_schema_manager_factory');
        foreach ($configuration->getMethodCalls() as [$method, $arguments]) {
            if ($method === 'setSchemaManagerFactory') {
                $innerFactory = $arguments[0];
            }
        }

        $configuration->removeMethodCall('setSchemaManagerFactory');
        $configuration->addMethodCall(
            'setSchemaManagerFactory',
            [new Definition(NamesSchemaManagerFactory::class, [$innerFactory, $names])]
        );
    }

    private static function getConfigurationId(string $connection): string
    {
        return sprintf('doctrine.dbal.%s_connection.configuration', $connection);
    }
}
