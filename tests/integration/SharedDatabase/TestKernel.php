<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Ibexa\Bundle\DoctrineMigrations\IbexaDoctrineMigrationsBundle;
use Ibexa\Bundle\DoctrineSchema\DoctrineSchemaBundle;
use Ibexa\Bundle\RepositoryInstaller\IbexaRepositoryInstallerBundle;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The platform with the settings exponential:database:adopt recommends.
 */
final class TestKernel extends IbexaTestKernel
{
    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();

        yield new DoctrineSchemaBundle();
        yield new DoctrineMigrationsBundle();
        yield new IbexaDoctrineMigrationsBundle();
        yield new IbexaRepositoryInstallerBundle();
    }

    protected function loadConfiguration(LoaderInterface $loader): void
    {
        parent::loadConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            // A database of the project itself
            $container->loadFromExtension('doctrine', [
                'dbal' => ['connections' => ['project' => ['url' => 'sqlite:///:memory:']]],
                'orm' => [
                    'default_entity_manager' => 'ibexa_default',
                    'entity_managers' => [
                        'project' => ['connection' => 'project'],
                        // Entities of the project in the shared database
                        'site' => [
                            'connection' => 'default',
                            'mappings' => [
                                'site' => [
                                    'type' => 'xml',
                                    'dir' => __DIR__ . '/_fixtures/entities',
                                    'prefix' => 'Ibexa\Tests\Integration\SharedDatabase\Entity',
                                    'is_bundle' => false,
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
            $container->loadFromExtension('doctrine_migrations', [
                'migrations_paths' => ['App\\Migrations' => '%kernel.cache_dir%'],
            ]);
            $container->loadFromExtension('ibexa', [
                'shared_database' => [
                    'opaque_field_types' => ['cjwnewsletterlist', 'ezinisetting', 'ezpackage', 'ezxmltext'],
                    'node_or_subtree_policies' => true,
                ],
                'system' => [
                    'default' => [
                        'cache_service_name' => 'ibexa.cache_pool.none',
                        'languages' => ['eng-US'],
                    ],
                ],
            ]);
        });
    }
}
