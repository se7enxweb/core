<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Compiler;

use Doctrine\ORM\Tools\ToolEvents;
use Ibexa\Bundle\Core\Doctrine\HiddenTablesSchemaListener;
use Ibexa\Bundle\Core\Doctrine\PlatformTablesFilter;
use Ibexa\Bundle\Core\EventListener\PlatformTablesCommandListener;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Gives every connection the filter for the tables of the platform, if "ibexa.orm.hide_platform_tables" says so.
 *
 * A repository can have a connection of its own, and a filter without the name of one is for the default connection only.
 *
 * @internal
 */
final class HidePlatformTablesPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (
            !$container->hasParameter(PlatformTablesCommandListener::PARAMETER)
            || $container->getParameter(PlatformTablesCommandListener::PARAMETER) !== true
            || !$container->hasParameter('doctrine.connections')
        ) {
            return;
        }

        $filter = $container->getDefinition(PlatformTablesFilter::class);
        $listener = $container->getDefinition(HiddenTablesSchemaListener::class);
        /** @var array<string, string> $connections */
        $connections = $container->getParameter('doctrine.connections');
        foreach (array_keys($connections) as $connection) {
            $filter->addTag('doctrine.dbal.schema_filter', ['connection' => $connection]);
            $listener->addTag('doctrine.event_listener', [
                'event' => ToolEvents::postGenerateSchema,
                'connection' => $connection,
                'priority' => HiddenTablesSchemaListener::PRIORITY,
            ]);
        }
    }
}
