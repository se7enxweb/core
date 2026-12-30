<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Ibexa\Bundle\DoctrineMigrations\IbexaDoctrineMigrationsBundle;
use Ibexa\Bundle\DoctrineSchema\DoctrineSchemaBundle;
use Ibexa\Bundle\RepositoryInstaller\IbexaRepositoryInstallerBundle;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A project whose database can be another one for each test: the address is read when the kernel boots.
 */
final class TestKernel extends IbexaTestKernel
{
    public const string DATABASE = 'EXPONENTIAL_TEST_DATABASE';

    /** With a value, the platform uses the table names of Exponential */
    public const string NAMES = 'EXPONENTIAL_TEST_NAMES';

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . ($this->usesExponentialNames() ? '/names' : '');
    }

    public function getBuildDir(): string
    {
        return parent::getBuildDir() . ($this->usesExponentialNames() ? '/names' : '');
    }

    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();

        yield new DoctrineSchemaBundle();
        yield new IbexaRepositoryInstallerBundle();
        yield new DoctrineMigrationsBundle();
        yield new IbexaDoctrineMigrationsBundle();
    }

    protected function loadConfiguration(LoaderInterface $loader): void
    {
        parent::loadConfiguration($loader);

        $names = $this->usesExponentialNames();
        $loader->load(static function (ContainerBuilder $container) use ($names): void {
            $container->loadFromExtension('doctrine', ['dbal' => ['url' => '%env(' . self::DATABASE . ')%']]);
            if ($names) {
                $container->loadFromExtension('ibexa', [
                    'shared_database' => [
                        'names' => 'exponential',
                        'opaque_field_types' => ['cjwnewsletterlist', 'ezinisetting', 'ezpackage', 'ezxmltext'],
                    ],
                ]);
            }
        });
    }

    private function usesExponentialNames(): bool
    {
        return ($_ENV[self::NAMES] ?? '') !== '';
    }
}
