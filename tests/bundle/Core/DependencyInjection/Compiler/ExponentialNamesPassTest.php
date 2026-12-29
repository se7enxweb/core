<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\DependencyInjection\Compiler;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\MiddlewaresPass;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Ibexa\Bundle\Core\DependencyInjection\Compiler\ExponentialNamesPass;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesSchemaManagerFactory;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase\Doctrine\RecordingMiddleware;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(ExponentialNamesPass::class)]
final class ExponentialNamesPassTest extends TestCase
{
    public function testNothingChangesByDefault(): void
    {
        $container = $this->createContainer(false);
        $container->compile();

        self::assertFalse($container->has(ExponentialNames::class));
        self::assertCount(1, $this->getConfiguration($container, 'default')->getMiddlewares());
        self::assertInstanceOf(
            DefaultSchemaManagerFactory::class,
            $this->getConfiguration($container, 'default')->getSchemaManagerFactory()
        );
    }

    /**
     * Doctrine wraps the driver in the order of the list. The driver of a database has to get the names that exist, so
     * the names come last, whatever the order the services were registered in.
     */
    public function testTheNamesWrapTheDriverOfTheDatabase(): void
    {
        $container = $this->createContainer(true);
        $container->compile();

        foreach (['default', 'search'] as $connection) {
            $configuration = $this->getConfiguration($container, $connection);
            self::assertSame(
                [RecordingMiddleware::class, NamesMiddleware::class],
                array_map(static fn (object $middleware): string => $middleware::class, $configuration->getMiddlewares())
            );
            self::assertInstanceOf(NamesSchemaManagerFactory::class, $configuration->getSchemaManagerFactory());
        }
    }

    public function testConnectionsWithoutARepositoryStayAsTheyAre(): void
    {
        $container = $this->createContainer(true);
        $container->compile();

        self::assertCount(1, $this->getConfiguration($container, 'other')->getMiddlewares());
    }

    /**
     * The file cluster of a project has a connection of its own, as a service id or as an alias of one.
     */
    #[TestWith(['doctrine.dbal.other_connection'])]
    #[TestWith(['acme.cluster_connection'])]
    public function testTheConnectionOfTheFileClusterHasTheNames(string $serviceId): void
    {
        $container = $this->createContainer(true);
        $container->register('doctrine.dbal.other_connection', \stdClass::class)->setPublic(true);
        $container->setAlias('acme.cluster_connection', 'doctrine.dbal.other_connection')->setPublic(true);
        $container->setParameter('ibexa.io.metadata_handlers', [
            'local' => ['type' => 'flysystem', 'adapter' => 'nas_adapter'],
            'cluster' => ['type' => 'legacy_dfs_cluster', 'connection' => $serviceId],
        ]);
        $container->compile();

        $configuration = $this->getConfiguration($container, 'other');
        self::assertInstanceOf(NamesMiddleware::class, $configuration->getMiddlewares()[1] ?? null);
        self::assertInstanceOf(NamesSchemaManagerFactory::class, $configuration->getSchemaManagerFactory());
    }

    /**
     * Without a setting the search uses the default connection of Doctrine, whatever its name is.
     */
    public function testTheDefaultConnectionOfTheSearchHasTheNames(): void
    {
        $container = $this->createContainer(true);
        $container->setParameter('doctrine.default_connection', 'other');
        $container->setParameter('ibexa.repositories', ['main' => ['storage' => ['connection' => 'default']]]);
        $container->compile();

        foreach (['default' => 2, 'other' => 2, 'search' => 1] as $connection => $middlewares) {
            self::assertCount($middlewares, $this->getConfiguration($container, $connection)->getMiddlewares());
        }
    }

    public function testKnowsTheFieldTypesOfOtherPackages(): void
    {
        $container = $this->createContainer(true);
        $container->register('acme.field_type', \stdClass::class)
            ->addTag('ibexa.field_type', ['alias' => 'acme_new', 'legacy_alias' => 'acmeold']);
        $container->compile();
        $names = $container->get(ExponentialNames::class);

        self::assertInstanceOf(ExponentialNames::class, $names);
        self::assertSame('acmeold', $names->getStoredFieldType('acme_new'));
        self::assertSame('ezstring', $names->getStoredFieldType('ibexa_string'));
    }

    private function createContainer(bool $exponentialNames): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter(ExponentialNamesPass::PARAMETER, $exponentialNames);
        $container->setParameter('ibexa.repositories', [
            'main' => ['storage' => null, 'search' => ['connection' => 'search']],
        ]);
        $connections = [];
        foreach (['default', 'search', 'other'] as $name) {
            $connections[$name] = sprintf('doctrine.dbal.%s_connection', $name);
            $container->register($connections[$name] . '.configuration', Configuration::class)
                ->setPublic(true)
                ->addMethodCall(
                    'setSchemaManagerFactory',
                    [new Reference('doctrine.dbal.default_schema_manager_factory')]
                );
        }
        $container->setParameter('doctrine.connections', $connections);
        $container->register('doctrine.dbal.default_schema_manager_factory', DefaultSchemaManagerFactory::class);
        // As the drivers of se7enxweb/doctrine-schema register themselves
        $container->register(RecordingMiddleware::class, RecordingMiddleware::class)
            ->addTag('doctrine.middleware', ['priority' => 1000]);
        $container->addCompilerPass(new MiddlewaresPass());
        $container->addCompilerPass(new ExponentialNamesPass(), priority: 10);
        $container->addCompilerPass(new class() implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                if ($container->hasDefinition(ExponentialNames::class)) {
                    $container->getDefinition(ExponentialNames::class)->setPublic(true);
                }
            }
        });

        return $container;
    }

    private function getConfiguration(
        ContainerBuilder $container,
        string $connection
    ): Configuration {
        $configuration = $container->get(sprintf('doctrine.dbal.%s_connection.configuration', $connection));
        self::assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }
}
