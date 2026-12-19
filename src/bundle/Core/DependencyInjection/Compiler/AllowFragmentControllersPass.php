<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Compiler;

use Ibexa\Core\MVC\Symfony\Controller\Content\QueryController;
use Ibexa\Core\MVC\Symfony\Controller\Controller;
use Ibexa\Core\MVC\Symfony\Controller\QueryRenderController;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;

/**
 * Allows the controllers of the content view as controllers of fragments.
 *
 * A fragment (`render(controller(...))` in Twig, ESI and hinclude fragments) is resolved with
 * the "_check_controller_is_allowed" request attribute, and since Symfony 8 the controller
 * resolver then accepts only subclasses of AbstractController and classes with #[AsController].
 * Everything else fails with "Callable ... is not allowed as a controller", which broke
 * `ibexa_content::viewAction` and `ibexa_content::embedAction` in embeds and relation fields.
 *
 * The types are allowed with ControllerResolver::allowControllers(), as FrameworkBundle does
 * for AbstractController, so subclasses of {@see Controller} in other packages are allowed too
 * (#[AsController] is not inherited).
 *
 * @internal
 */
final class AllowFragmentControllersPass implements CompilerPassInterface
{
    public const array CONTROLLER_TYPES = [
        Controller::class,
        QueryController::class,
        QueryRenderController::class,
    ];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('controller_resolver')) {
            return;
        }

        $definition = $container->getDefinition('controller_resolver');
        $class = $container->getParameterBag()->resolveValue($definition->getClass());
        if (!is_string($class) || !is_a($class, ControllerResolver::class, true)) {
            return;
        }

        $definition->addMethodCall('allowControllers', [self::CONTROLLER_TYPES]);
    }
}
