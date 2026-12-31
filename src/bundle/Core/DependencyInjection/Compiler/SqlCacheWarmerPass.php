<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Compiler;

use Doctrine\Bundle\DoctrineBundle\CacheWarmer\DoctrineMetadataCacheWarmer;
use Ibexa\Bundle\Core\Cache\Warmer\SqlCacheWarmer;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wraps the warmers DoctrineBundle has for each entity manager when the container is not in debug mode.
 *
 * @internal
 */
final readonly class SqlCacheWarmerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach (array_keys($container->findTaggedServiceIds('kernel.cache_warmer')) as $id) {
            if ($container->getDefinition($id)->getClass() !== DoctrineMetadataCacheWarmer::class) {
                continue;
            }
            // The decorator takes over the tag with its priority
            $container->setDefinition(
                $id . '.sql',
                (new Definition(SqlCacheWarmer::class, [new Reference('.inner')]))->setDecoratedService($id)
            );
        }
    }
}
