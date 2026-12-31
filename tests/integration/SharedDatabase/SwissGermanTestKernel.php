<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A site in a language beyond the 62 with a bit, on which the platform saves; see SavingTestKernel.
 */
final class SwissGermanTestKernel extends TestKernel implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition(ExtraLanguagesGuard::class)->setArgument('$isSavingSupported', true);
    }

    protected function loadConfiguration(LoaderInterface $loader): void
    {
        parent::loadConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('ibexa', [
                'system' => ['default' => ['languages' => ['gsw-CH', 'eng-US']]],
            ]);
        });
    }
}
