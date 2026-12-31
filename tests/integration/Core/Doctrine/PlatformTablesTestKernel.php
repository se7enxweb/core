<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Doctrine;

use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Ibexa\Bundle\DoctrineMigrations\IbexaDoctrineMigrationsBundle;
use Ibexa\Bundle\DoctrineSchema\DoctrineSchemaBundle;
use Ibexa\Bundle\RepositoryInstaller\IbexaRepositoryInstallerBundle;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Ibexa\Tests\Integration\Core\Doctrine\Stub\QueueSchemaListener;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A project with entities of its own: next to the platform, in a database of the project, and next to a second repository.
 */
class PlatformTablesTestKernel extends IbexaTestKernel
{
    /** The cache directory has another name when a command changes the environment, this parameter stays the same. */
    public const string MIGRATIONS_DIRECTORY = 'project_migrations_directory';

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

        $loader->load(function (ContainerBuilder $container): void {
            $container->register(QueueSchemaListener::class)
                ->addTag('doctrine.event_listener', ['event' => 'postGenerateSchema']);
            // Symfony makes the handler of the session when Doctrine builds a schema, and the one for files is too late then:
            // the test has printed something already
            $container->setParameter('ibexa.session.handler_id', 'session.handler.native');
            $project = $this->getMapping('Project');
            $container->loadFromExtension('doctrine', [
                'dbal' => [
                    'connections' => [
                        'project' => ['url' => 'sqlite:///:memory:'],
                        'second' => ['url' => 'sqlite:///:memory:'],
                    ],
                ],
                'orm' => [
                    'default_entity_manager' => 'default',
                    'entity_managers' => [
                        'default' => ['connection' => 'default', 'mappings' => $project],
                        'bookmark' => ['connection' => 'default', 'mappings' => $this->getMapping('Bookmark')],
                        'project' => ['connection' => 'project', 'mappings' => $project],
                        'second' => ['connection' => 'second', 'mappings' => $project],
                    ],
                ],
            ]);
            $container->setParameter(self::MIGRATIONS_DIRECTORY, $this->getCacheDir() . '/project-migrations');
            $container->loadFromExtension('doctrine_migrations', [
                'migrations_paths' => ['App\Migrations' => '%' . self::MIGRATIONS_DIRECTORY . '%'],
            ]);
            $container->loadFromExtension('ibexa', [
                'orm' => $this->getOrmSettings(),
                'repositories' => [
                    'second' => [
                        'storage' => ['engine' => 'legacy', 'connection' => 'second'],
                        'search' => ['engine' => 'legacy', 'connection' => 'second'],
                    ],
                ],
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOrmSettings(): array
    {
        return [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getMapping(string $name): array
    {
        return [
            $name => [
                'type' => 'attribute',
                'is_bundle' => false,
                'dir' => __DIR__ . '/Stub/' . $name,
                'prefix' => __NAMESPACE__ . '\Stub\\' . $name,
            ],
        ];
    }
}
