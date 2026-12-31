<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\DependencyInjection\Compiler;

use Doctrine\Bundle\DoctrineBundle\CacheWarmer\DoctrineMetadataCacheWarmer;
use Ibexa\Bundle\Core\Cache\Warmer\SqlCacheWarmer;
use Ibexa\Bundle\Core\DependencyInjection\Compiler\SqlCacheWarmerPass;
use Ibexa\Contracts\DoctrineSchema\Exception\SqlOnMongoDbException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;
use Throwable;

#[CoversClass(SqlCacheWarmerPass::class)]
#[CoversClass(SqlCacheWarmer::class)]
final class SqlCacheWarmerPassTest extends TestCase
{
    public function testOnlyTheWarmersOfDoctrineAreWrapped(): void
    {
        $container = new ContainerBuilder();
        $container->register('doctrine.warmer', DoctrineMetadataCacheWarmer::class)
            ->addTag('kernel.cache_warmer', ['priority' => 1000]);
        $container->register('other.warmer', self::class)->addTag('kernel.cache_warmer');

        (new SqlCacheWarmerPass())->process($container);
        (new DecoratorServicePass())->process($container);

        self::assertSame(SqlCacheWarmer::class, $container->findDefinition('doctrine.warmer')->getClass());
        self::assertSame(self::class, $container->findDefinition('other.warmer')->getClass());
        self::assertSame(
            ['other.warmer' => [[]], 'doctrine.warmer.sql' => [['priority' => 1000]]],
            $container->findTaggedServiceIds('kernel.cache_warmer')
        );
    }

    public function testNothingIsPreparedOnMongoDb(): void
    {
        self::assertSame([], $this->warmUp(SqlOnMongoDbException::create()));
    }

    public function testOtherFaultsAreShown(): void
    {
        $this->expectExceptionMessage('Another fault');

        $this->warmUp(new RuntimeException('Another fault'));
    }

    public function testTheWarmerWorksAsBefore(): void
    {
        self::assertSame(['A class'], $this->warmUp(null));
    }

    /**
     * @return string[]
     */
    private function warmUp(?Throwable $fault): array
    {
        $warmer = $this->createMock(CacheWarmerInterface::class);
        $call = $warmer->expects($this->once())->method('warmUp')->with('cache', 'build');
        $fault === null ? $call->willReturn(['A class']) : $call->willThrowException($fault);

        return (new SqlCacheWarmer($warmer))->warmUp('cache', 'build');
    }
}
