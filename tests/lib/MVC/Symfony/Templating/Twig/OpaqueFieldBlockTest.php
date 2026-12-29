<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MVC\Symfony\Templating\Twig;

use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Core\FieldType\Opaque\Value;
use Ibexa\Core\MVC\Symfony\Templating\Twig\FieldBlockRenderer;
use Ibexa\Core\MVC\Symfony\Templating\Twig\ResourceProviderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[CoversClass(FieldBlockRenderer::class)]
final class OpaqueFieldBlockTest extends TestCase
{
    private FieldBlockRenderer $renderer;

    private Field $field;

    protected function setUp(): void
    {
        $twig = new Environment(new ArrayLoader([
            'base' => '',
            'fields' => '{% block ibexa_matrix_field %}{{ field.value.rows }}{% endblock %}'
                . '{% block ibexa_matrix_opaque_field %}{{ parameters.display.cell }}{% endblock %}',
        ]));
        $resourceProvider = $this->createMock(ResourceProviderInterface::class);
        $resourceProvider->method('getFieldViewResources')->willReturn([['template' => 'fields', 'priority' => 0]]);

        $this->renderer = new FieldBlockRenderer($twig, $resourceProvider, 'base');
        $this->field = new Field(['value' => new Value(['dataText' => 'TOPSECRET'])]);
    }

    public function testFieldWithoutDisplayIsNotShown(): void
    {
        self::assertSame('', $this->renderer->renderContentFieldView($this->field, 'ibexa_matrix', ['parameters' => []]));
        self::assertSame('', $this->renderer->renderContentFieldView($this->field, 'sevenxauthentication2fa'));
    }

    public function testDisplayIsShownEscapedInABlockOfItsOwn(): void
    {
        $params = ['parameters' => ['display' => ['cell' => '<b>']]];

        self::assertSame('&lt;b&gt;', $this->renderer->renderContentFieldView($this->field, 'ibexa_matrix', $params));
    }

    public function testFieldIsNotOfferedForEditing(): void
    {
        $params = ['parameters' => ['display' => ['cell' => 'x']]];

        self::assertSame('', $this->renderer->renderContentFieldEdit($this->field, 'ibexa_matrix', $params));
    }
}
