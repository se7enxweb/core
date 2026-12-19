<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\DependencyInjection\Compiler;

use Ibexa\Bundle\RepositoryInstaller\DependencyInjection\Compiler\RegisterExponentialMediaInstallerTypePass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ServiceLocator;

#[CoversClass(RegisterExponentialMediaInstallerTypePass::class)]
final class RegisterExponentialMediaInstallerTypePassTest extends TestCase
{
    public function testTagsTheNetgenMediaInstallerAsExponentialMedia(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('netgen_site_installer.media_site', $this->installer('netgen-media'));

        (new RegisterExponentialMediaInstallerTypePass())->process($container);

        self::assertSame(
            [['type' => 'netgen-media'], ['type' => 'exponential-media']],
            $container->getDefinition('netgen_site_installer.media_site')->getTag('ibexa.installer')
        );
    }

    public function testKeepsAnExponentialMediaInstallerAProjectRegistersItself(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('netgen_site_installer.media_site', $this->installer('netgen-media'));
        $container->setDefinition('app.media_installer', $this->installer('exponential-media'));

        (new RegisterExponentialMediaInstallerTypePass())->process($container);

        self::assertSame(
            [['type' => 'netgen-media']],
            $container->getDefinition('netgen_site_installer.media_site')->getTag('ibexa.installer')
        );
    }

    public function testDoesNothingWithoutANetgenMediaInstaller(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('core_installer', $this->installer('ibexa-oss'));

        (new RegisterExponentialMediaInstallerTypePass())->process($container);

        self::assertSame(
            [['type' => 'ibexa-oss']],
            $container->getDefinition('core_installer')->getTag('ibexa.installer')
        );
    }

    /**
     * The install command reads its installers from a locator indexed by type: after the pass,
     * both names lead to the one netgen-media installer.
     */
    public function testBothTypesResolveToTheSameInstallerInTheCompiledContainer(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('netgen_site_installer.media_site', $this->installer('netgen-media'))->setPublic(true);
        $container->setDefinition('locator_holder', new Definition(\ArrayObject::class))
            ->setArguments([[new ServiceLocatorArgument(new TaggedIteratorArgument('ibexa.installer', 'type', null, true))]])
            ->setPublic(true);
        $container->addCompilerPass(new RegisterExponentialMediaInstallerTypePass());
        $container->compile();

        $holder = $container->get('locator_holder');
        self::assertInstanceOf(\ArrayObject::class, $holder);
        $locator = $holder[0];
        self::assertInstanceOf(ServiceLocator::class, $locator);

        self::assertTrue($locator->has('netgen-media'));
        self::assertTrue($locator->has('exponential-media'));
        self::assertSame($locator->get('netgen-media'), $locator->get('exponential-media'));
    }

    private function installer(string $type): Definition
    {
        return (new Definition(\stdClass::class))->addTag('ibexa.installer', ['type' => $type]);
    }
}
