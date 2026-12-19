<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core;

use Ibexa\Bundle\Core\DependencyInjection\Configuration\ConfigResolver;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MVC\Exception\ParameterNotFoundException;
use Ibexa\Core\MVC\Symfony\Configuration\VersatileScopeInterface;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessAware;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Covers the deprecated ConfigResolver kept for bundles built against earlier 5.0 releases.
 *
 * @covers \Ibexa\Bundle\Core\DependencyInjection\Configuration\ConfigResolver
 */
final class ConfigResolverTest extends TestCase
{
    private const string OLD_FQCN = 'Ibexa\\Bundle\\Core\\DependencyInjection\\Configuration\\ConfigResolver';

    private SiteAccess $siteAccess;

    private ContainerInterface & MockObject $containerMock;

    protected function setUp(): void
    {
        $this->siteAccess = new SiteAccess('test');
        $this->containerMock = $this->createMock(ContainerInterface::class);
    }

    /**
     * @param array<string, string[]> $groupsBySiteAccess
     */
    private function getResolver(
        int $undefinedStrategy = ConfigResolver::UNDEFINED_STRATEGY_EXCEPTION,
        array $groupsBySiteAccess = []
    ): ConfigResolver {
        $configResolver = new ConfigResolver(
            $this->containerMock,
            null,
            $groupsBySiteAccess,
            'ibexa.site_access.config',
            $undefinedStrategy
        );
        $configResolver->setSiteAccess($this->siteAccess);

        return $configResolver;
    }

    public function testDeprecatedClassNameStillResolves(): void
    {
        self::assertTrue(class_exists(self::OLD_FQCN));

        $interfaces = class_implements(self::OLD_FQCN);
        self::assertContains(ConfigResolverInterface::class, $interfaces);
        self::assertContains(VersatileScopeInterface::class, $interfaces);
        self::assertContains(SiteAccessAware::class, $interfaces);
    }

    public function testScopeConstantsMatchTheInterface(): void
    {
        self::assertSame(
            [ConfigResolverInterface::SCOPE_DEFAULT, ConfigResolverInterface::SCOPE_GLOBAL],
            [\constant(self::OLD_FQCN . '::SCOPE_DEFAULT'), \constant(self::OLD_FQCN . '::SCOPE_GLOBAL')]
        );
    }

    public function testGetParameterResolvesScopesInOrder(): void
    {
        $this->containerMock
            ->method('hasParameter')
            ->willReturnMap([
                ['ibexa.site_access.config.global.foo', false],
                ['ibexa.site_access.config.test.foo', false],
                ['ibexa.site_access.config.test_group.foo', true],
                ['ibexa.site_access.config.default.foo', true],
            ]);
        $this->containerMock
            ->method('getParameter')
            ->with('ibexa.site_access.config.test_group.foo')
            ->willReturn('group value');

        self::assertSame(
            'group value',
            $this->getResolver(ConfigResolver::UNDEFINED_STRATEGY_EXCEPTION, ['test' => ['test_group']])->getParameter('foo')
        );
    }

    public function testUndefinedParameterThrows(): void
    {
        $this->expectException(ParameterNotFoundException::class);

        $this->getResolver()->getParameter('foo');
    }

    public function testUndefinedParameterReturnsNullWithNullStrategy(): void
    {
        self::assertNull($this->getResolver(ConfigResolver::UNDEFINED_STRATEGY_NULL)->getParameter('foo'));
    }

    public function testHasParameter(): void
    {
        $this->containerMock
            ->method('hasParameter')
            ->willReturnCallback(static fn (string $name): bool => $name === 'ibexa.site_access.config.default.bar');

        $resolver = $this->getResolver();
        self::assertTrue($resolver->hasParameter('bar'));
        self::assertFalse($resolver->hasParameter('baz'));
    }

    public function testDefaultScopeFollowsSiteAccessUntilSet(): void
    {
        $resolver = $this->getResolver();
        self::assertSame('test', $resolver->getDefaultScope());

        $resolver->setDefaultScope('other');
        self::assertSame('other', $resolver->getDefaultScope());
    }
}
