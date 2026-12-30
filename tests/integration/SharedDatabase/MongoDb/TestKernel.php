<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase\MongoDb;

use Ibexa\Bundle\Core\DependencyInjection\Compiler\OpaqueFieldTypesPass;
use Ibexa\Contracts\Core\Repository\URLWildcardService;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The platform next to an Exponential installation: its database (DATABASE_URL) and its files.
 */
final class TestKernel extends IbexaTestKernel
{
    public static string $exponentialDirectory;

    /** Relative to the directory of Exponential */
    public static string $varDirectory;

    /** @var list<string> the ones the platform does not know keep their data, as with the setting "exponential_root" */
    public static array $dataTypes;

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $container->setParameter(OpaqueFieldTypesPass::DATA_TYPES_PARAMETER, self::$dataTypes);
            $container->setParameter('webroot_dir', self::$exponentialDirectory);
            $container->setParameter('ibexa.site_access.config.default.var_dir', self::$varDirectory);
            // Exponential writes in between, and the values in memory would hide it for a few seconds
            $container->setParameter('ibexa.spi.persistence.cache.inmemory.enable', false);
            $container->setParameter('ibexa.spi.persistence.cache.inmemory.content.enable', false);
        });
    }

    protected static function getExposedServicesByClass(): iterable
    {
        yield from parent::getExposedServicesByClass();

        yield URLWildcardService::class;
    }

    protected function loadConfiguration(LoaderInterface $loader): void
    {
        parent::loadConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', ['router' => ['resource' => __DIR__ . '/_fixtures/routes.yaml']]);
            $container->loadFromExtension('ibexa', [
                'shared_database' => [
                    'names' => 'exponential',
                    'node_or_subtree_policies' => true,
                ],
                'system' => [
                    'default' => [
                        'cache_service_name' => 'ibexa.cache_pool.none',
                        'languages' => ['eng-US', 'ger-DE'],
                    ],
                ],
            ]);
        });
    }
}
