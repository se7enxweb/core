<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\SharedDatabase;

use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Ibexa\Bundle\DoctrineMigrations\IbexaDoctrineMigrationsBundle;
use Ibexa\Bundle\DoctrineSchema\DoctrineSchemaBundle;
use Ibexa\Bundle\RepositoryInstaller\IbexaRepositoryInstallerBundle;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Ibexa\DoctrineSchema\Database\DbPlatform\SqliteDbPlatform;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A project on a database file of its own, as the test changes every table.
 */
final class SharedDatabaseKernel extends IbexaTestKernel
{
    public const string DATABASE = 'EXPONENTIAL_TEST_DATABASE';

    public function __construct(
        private readonly bool $isDirectoryConfigured = false,
        private readonly bool $isUsedByExponential = false
    ) {
        parent::__construct(
            'test_shared' . ($isDirectoryConfigured ? '_directory' : '') . ($isUsedByExponential ? '_used' : ''),
            true
        );
    }

    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();

        yield new DoctrineSchemaBundle();
        yield new IbexaRepositoryInstallerBundle();
        yield new DoctrineMigrationsBundle();
        yield new IbexaDoctrineMigrationsBundle();
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . $this->environment;
    }

    public function getBuildDir(): string
    {
        return parent::getBuildDir() . $this->environment;
    }

    protected function loadConfiguration(LoaderInterface $loader): void
    {
        parent::loadConfiguration($loader);

        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('doctrine', [
                'dbal' => [
                    'url' => 'sqlite:///%env(' . self::DATABASE . ')%',
                    // The tests of the package set the platform of DATABASE_URL, which can be another database
                    'platform_service' => SqliteDbPlatform::class,
                ],
            ]);
            if ($this->isUsedByExponential) {
                $container->loadFromExtension('ibexa', ['shared_database' => ['used_by_exponential' => true]]);
            }
            if ($this->isDirectoryConfigured) {
                $container->loadFromExtension('doctrine_migrations', [
                    'migrations_paths' => [
                        'Ibexa\\Bundle\\RepositoryInstaller\\Migration' => __DIR__ . '/../../../../src/bundle/RepositoryInstaller/Migration',
                    ],
                ]);
            }
        });
    }
}
