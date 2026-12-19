<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\DependencyInjection\Compiler;

use Ibexa\Bundle\Core\DependencyInjection\Compiler\AllowFragmentControllersPass;
use Matthias\SymfonyDependencyInjectionTest\PhpUnit\AbstractCompilerPassTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Controller\ControllerResolver;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

#[CoversClass(AllowFragmentControllersPass::class)]
final class AllowFragmentControllersPassTest extends AbstractCompilerPassTestCase
{
    protected function registerCompilerPass(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new AllowFragmentControllersPass());
    }

    public function testAllowsTheContentViewControllers(): void
    {
        $this->setDefinition('controller_resolver', new Definition(ControllerResolver::class));

        $this->compile();

        $this->assertContainerBuilderHasServiceDefinitionWithMethodCall(
            'controller_resolver',
            'allowControllers',
            [AllowFragmentControllersPass::CONTROLLER_TYPES]
        );
    }

    public function testLeavesAResolverOfAnotherKindAlone(): void
    {
        $this->setDefinition('controller_resolver', new Definition(stdClass::class));

        $this->compile();

        self::assertFalse(
            $this->container->getDefinition('controller_resolver')->hasMethodCall('allowControllers')
        );
    }

    public function testDoesNothingWithoutAControllerResolver(): void
    {
        $this->compile();

        self::assertFalse($this->container->hasDefinition('controller_resolver'));
    }
}
