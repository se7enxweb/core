<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core;

use Ibexa\Bundle\Core\IbexaCoreBundle;
use Ibexa\Core\Base\Container\Compiler\Storage\Legacy\MongoDbServicesPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

#[CoversClass(IbexaCoreBundle::class)]
final class IbexaCoreBundleTest extends TestCase
{
    private IbexaCoreBundle $bundle;

    protected function setUp(): void
    {
        $this->bundle = new IbexaCoreBundle();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['PLATFORM_RELATIONSHIPS']);
    }

    public function testBuildDoesNotThrowWhenNotOnCloud(): void
    {
        unset($_SERVER['PLATFORM_RELATIONSHIPS']);

        $container = new ContainerBuilder();
        // No exception expected
        $this->bundle->build($container);

        $this->expectNotToPerformAssertions();
    }

    public function testBuildDoesNotThrowWhenOnCloudWithIbexaCloudExtension(): void
    {
        $_SERVER['PLATFORM_RELATIONSHIPS'] = 'some_value';

        $container = new ContainerBuilder();
        $container->registerExtension($this->createIbexaCloudExtension());

        $this->bundle->build($container);

        $this->expectNotToPerformAssertions();
    }

    public function testBuildThrowsWhenOnCloudWithoutIbexaCloudExtension(): void
    {
        $_SERVER['PLATFORM_RELATIONSHIPS'] = 'some_value';

        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The package `ibexa/cloud` is mandatory for Ibexa Cloud deployments.');

        $this->bundle->build($container);
    }

    /**
     * Only then does it move what the passes of other bundles and of the kernel have changed.
     */
    public function testServicesForMongoDbAreAddedAfterEveryOtherPass(): void
    {
        $container = new ContainerBuilder();
        $kernelPass = new class() implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void {}
        };
        $container->addCompilerPass($kernelPass, priority: -10000);
        $this->bundle->build($container);

        $passes = $container->getCompilerPassConfig()->getBeforeOptimizationPasses();
        self::assertInstanceOf(MongoDbServicesPass::class, end($passes));
    }

    private function createIbexaCloudExtension(): Extension
    {
        return new class() extends Extension {
            public function getAlias(): string
            {
                return 'ibexa_cloud';
            }

            public function load(
                array $configs,
                ContainerBuilder $container
            ): void {}
        };
    }
}
