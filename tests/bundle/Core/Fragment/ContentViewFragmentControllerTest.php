<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Fragment;

use Ibexa\Bundle\Core\DependencyInjection\Compiler\AllowFragmentControllersPass;
use Ibexa\Core\MVC\Symfony\Controller\Content\ViewController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Controller\ControllerResolver;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Resolves the content view controller the way a fragment does
 * (`render(controller('ibexa_content::embedAction'))` in content_fields.html.twig): with the
 * "_check_controller_is_allowed" attribute that FragmentListener and the fragment renderers set,
 * on the controller resolver of FrameworkBundle with the types core allows.
 */
#[CoversClass(AllowFragmentControllersPass::class)]
final class ContentViewFragmentControllerTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function provideActions(): iterable
    {
        yield 'embedAction' => ['ibexa_content::embedAction'];
        yield 'viewAction' => ['ibexa_content::viewAction'];
    }

    #[DataProvider('provideActions')]
    public function testContentViewControllerIsAllowedAsFragmentController(string $controller): void
    {
        $resolver = $this->createResolver();
        $resolver->allowControllers(AllowFragmentControllersPass::CONTROLLER_TYPES);

        $resolved = $resolver->getController($this->createFragmentRequest($controller));

        self::assertIsArray($resolved);
        self::assertInstanceOf(ViewController::class, $resolved[0]);
        self::assertSame(explode('::', $controller)[1], $resolved[1]);
    }

    public function testContentViewControllerIsRefusedWithoutTheAllowedTypes(): void
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('is not allowed as a controller');

        $this->createResolver()->getController($this->createFragmentRequest('ibexa_content::embedAction'));
    }

    private function createResolver(): ControllerResolver
    {
        $container = new Container();
        $container->set('ibexa_content', $this->createMock(ViewController::class));

        return new ControllerResolver($container);
    }

    private function createFragmentRequest(string $controller): Request
    {
        return new Request([], [], [
            '_controller' => $controller,
            '_check_controller_is_allowed' => true,
        ]);
    }
}
