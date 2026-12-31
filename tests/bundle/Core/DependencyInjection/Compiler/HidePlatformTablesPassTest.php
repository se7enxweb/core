<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\DependencyInjection\Compiler;

use Ibexa\Bundle\Core\DependencyInjection\Compiler\HidePlatformTablesPass;
use Ibexa\Bundle\Core\Doctrine\HiddenTablesSchemaListener;
use Ibexa\Bundle\Core\Doctrine\PlatformTablesFilter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(HidePlatformTablesPass::class)]
final class HidePlatformTablesPassTest extends TestCase
{
    /**
     * @param array<string, mixed> $parameters
     * @param string[] $expectedConnections
     */
    #[DataProvider('provideParameters')]
    public function testEveryConnectionGetsTheFilterAndTheListener(
        array $parameters,
        array $expectedConnections
    ): void {
        $container = new ContainerBuilder();
        $container->getParameterBag()->add($parameters);
        $filter = $container->register(PlatformTablesFilter::class);
        $listener = $container->register(HiddenTablesSchemaListener::class);

        (new HidePlatformTablesPass())->process($container);

        self::assertSame(
            $expectedConnections,
            array_column($filter->getTag('doctrine.dbal.schema_filter'), 'connection')
        );
        $tags = $listener->getTag('doctrine.event_listener');
        self::assertSame($expectedConnections, array_column($tags, 'connection'));
        foreach ($tags as $tag) {
            self::assertSame('postGenerateSchema', $tag['event']);
            self::assertLessThan(0, $tag['priority']);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string[]}>
     */
    public static function provideParameters(): iterable
    {
        $connections = ['doctrine.connections' => ['default' => 'service_1', 'second' => 'service_2']];

        yield 'on' => [
            ['ibexa.orm.hide_platform_tables' => true] + $connections,
            ['default', 'second'],
        ];
        yield 'off' => [['ibexa.orm.hide_platform_tables' => false] + $connections, []];
        yield 'unknown' => [$connections, []];
        yield 'without Doctrine' => [['ibexa.orm.hide_platform_tables' => true], []];
    }
}
