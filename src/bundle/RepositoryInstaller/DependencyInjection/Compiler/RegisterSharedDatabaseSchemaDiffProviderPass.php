<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\DependencyInjection\Compiler;

use Doctrine\Migrations\Provider\SchemaDiffProvider;
use Ibexa\Bundle\RepositoryInstaller\Adoption\SharedDatabaseSchemaDiffProvider;
use Ibexa\Contracts\DoctrineMigrations\Migrations\IbexaOnlyDependencyFactory;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wires {@see SharedDatabaseSchemaDiffProvider} onto {@see IbexaOnlyDependencyFactory::SERVICE_ID}, so that the
 * migrations can read the schema of a database the Exponential kernel uses too.
 *
 * A no-op if ibexa/doctrine-migrations isn't installed/enabled.
 */
final class RegisterSharedDatabaseSchemaDiffProviderPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (
            !$container->hasDefinition(IbexaOnlyDependencyFactory::SERVICE_ID)
            || !$container->hasDefinition(SharedDatabaseSchemaDiffProvider::class)
        ) {
            return;
        }

        $container->getDefinition(IbexaOnlyDependencyFactory::SERVICE_ID)
            ->addMethodCall('setService', [SchemaDiffProvider::class, new Reference(SharedDatabaseSchemaDiffProvider::class)]);
    }
}
