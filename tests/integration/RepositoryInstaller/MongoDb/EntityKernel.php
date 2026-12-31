<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\MongoDb;

use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A project with an entity of its own.
 */
final class EntityKernel extends IbexaTestKernel
{
    protected function loadConfiguration(LoaderInterface $loader): void
    {
        parent::loadConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('doctrine', [
                'orm' => [
                    'mappings' => [
                        'Project' => [
                            'type' => 'attribute',
                            'is_bundle' => false,
                            'dir' => __DIR__ . '/Entity',
                            'prefix' => __NAMESPACE__ . '\Entity',
                        ],
                    ],
                ],
            ]);
        });
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/exponential-cache-clear/' . ($this->debug ? 'debug' : 'no-debug') . '/cache';
    }

    public function getBuildDir(): string
    {
        return sys_get_temp_dir() . '/exponential-cache-clear/' . ($this->debug ? 'debug' : 'no-debug') . '/build';
    }
}
