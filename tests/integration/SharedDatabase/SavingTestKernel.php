<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Ibexa\Core\Persistence\Legacy\Content\Handler as ContentHandler;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Saves on a website with more than 62 languages, which the platform refuses as long as not everything can be saved.
 */
final class SavingTestKernel extends TestKernel implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition(ExtraLanguagesGuard::class)->setArgument('$isSavingSupported', true);
        $container->setAlias('test.' . ContentHandler::class, ContentHandler::class)->setPublic(true);
    }
}
