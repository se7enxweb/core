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
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A project on a database file of its own, as the test changes every table.
 */
final class SharedDatabaseKernel extends IbexaTestKernel
{
    public const string DATABASE = 'EXPONENTIAL_TEST_DATABASE';

    /**
     * @param array<string, bool|string> $settings of "ibexa.shared_database", with or without "names"
     */
    public function __construct(
        private readonly string $names,
        private readonly bool $isDirectoryConfigured = false,
        private readonly array $settings = []
    ) {
        parent::__construct(
            'test_' . $names . ($isDirectoryConfigured ? '_directory' : '') . implode('', array_map(
                static fn (string $setting): string => '_' . $setting,
                array_keys($settings)
            )),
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
                'dbal' => ['url' => 'sqlite:///%env(' . self::DATABASE . ')%'],
            ]);
            $names = $this->names === '' ? [] : ['names' => $this->names];
            $container->loadFromExtension('ibexa', ['shared_database' => $names + $this->settings]);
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
