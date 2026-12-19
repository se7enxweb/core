<?php

/**
 * @copyright Copyright (C) Exponential Platform Contributors. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Makes the "netgen-media" installer available as the "exponential-media" install type.
 *
 * On the 6.x line the media site demo data (schema, data and storage binaries of
 * netgen/media-site-data) is installed by the "netgen-media" installer of the site installer
 * bundle. This pass tags that same installer service with the type "exponential-media", so
 *
 *   bin/console exponential:install exponential-media
 *
 * installs exactly what "netgen-media" installs. Nothing happens when no "netgen-media"
 * installer is registered, or when a project already registers its own "exponential-media".
 */
final class RegisterExponentialMediaInstallerTypePass implements CompilerPassInterface
{
    public const string INSTALLER_TAG = 'ibexa.installer';

    public const string MEDIA_TYPE = 'exponential-media';

    public const string NETGEN_MEDIA_TYPE = 'netgen-media';

    public function process(ContainerBuilder $container): void
    {
        $netgenMediaServiceId = null;
        foreach ($container->findTaggedServiceIds(self::INSTALLER_TAG) as $serviceId => $tags) {
            foreach ($tags as $attributes) {
                $type = $attributes['type'] ?? null;
                if ($type === self::MEDIA_TYPE) {
                    return;
                }

                if ($type === self::NETGEN_MEDIA_TYPE && $netgenMediaServiceId === null) {
                    $netgenMediaServiceId = $serviceId;
                }
            }
        }

        if ($netgenMediaServiceId === null) {
            return;
        }

        $container
            ->getDefinition($netgenMediaServiceId)
            ->addTag(self::INSTALLER_TAG, ['type' => self::MEDIA_TYPE]);
    }
}
