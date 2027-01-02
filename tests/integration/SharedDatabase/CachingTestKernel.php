<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ChangeCheck;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * The platform with the root directory of an Exponential installation and a cache that outlives the request.
 */
final class CachingTestKernel extends IbexaTestKernel
{
    /** @var string */
    public static $exponentialRoot;

    protected static function getExposedServicesByClass(): iterable
    {
        yield from parent::getExposedServicesByClass();

        yield ChangeCheck::class;
        yield SiteData::class;
        yield Storage::class;
    }

    protected function loadServices(LoaderInterface $loader): void
    {
        parent::loadServices($loader);

        $loader->load(dirname(__DIR__, 2) . '/bundle/Core/Resources/services/mongodb-services.yaml');
    }

    protected function loadConfiguration(LoaderInterface $loader): void
    {
        parent::loadConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $files = new Definition(FilesystemAdapter::class, ['', 0, '%kernel.cache_dir%/persistence']);
            $container->setDefinition('test.persistence_cache', new Definition(TagAwareAdapter::class, [$files]))
                ->setPublic(true);
            $container->loadFromExtension('ibexa', [
                'shared_database' => [
                    'opaque_field_types' => ['ezinisetting', 'ezpackage', 'ezxmltext'],
                    'exponential_root' => self::$exponentialRoot,
                    'announce_changes' => true,
                ],
                'system' => [
                    'default' => [
                        'cache_service_name' => 'test.persistence_cache',
                        'languages' => ['eng-US'],
                    ],
                ],
            ]);
        });
    }
}
