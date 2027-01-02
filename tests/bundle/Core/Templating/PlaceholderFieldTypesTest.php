<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Templating;

use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Core\FieldType\Null\Type as NullType;
use Ibexa\Core\FieldType\Null\Value;
use Ibexa\Core\MVC\Symfony\Templating\Twig\FieldBlockRenderer;
use Ibexa\Core\MVC\Symfony\Templating\Twig\ResourceProviderInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * A field type without a template block ends every page that shows all fields of a content item with an error.
 */
#[CoversNothing]
final class PlaceholderFieldTypesTest extends TestCase
{
    private const string FIELD_TYPES = __DIR__ . '/../../../../src/lib/Resources/settings/fieldtypes.yml';
    private const string SETTINGS = __DIR__ . '/../../../../src/bundle/Core/Resources/config/default_settings.yml';
    private const string VIEWS = __DIR__ . '/../../../../src/bundle/Core/Resources/views/';
    private const string PLACEHOLDERS = 'content_fields_placeholders.html.twig';

    public function testEveryRegisteredFieldTypeHasABlock(): void
    {
        $blocks = [];
        foreach (array_keys(self::getDefaultTemplates()) as $template) {
            preg_match_all('/{%\s*block\s+(\w+)_field\s*%}/', self::read(self::VIEWS . $template), $matches);
            $blocks = array_merge($blocks, $matches[1]);
        }

        $fieldTypes = array_keys(self::getFieldTypes());
        self::assertContains('ibexa_string', $fieldTypes);
        self::assertSame([], array_values(array_diff($fieldTypes, $blocks)));
    }

    public function testPlaceholdersShowNothing(): void
    {
        $placeholders = array_keys(self::getFieldTypes(), NullType::class, true);
        self::assertContains('ezoption', $placeholders);

        $renderer = $this->createRenderer([['template' => self::PLACEHOLDERS, 'priority' => 0]]);
        foreach ($placeholders as $fieldType) {
            $field = new Field(['value' => new Value(4711)]);
            self::assertSame('', $renderer->renderContentFieldView($field, $fieldType), $fieldType);
        }
    }

    /**
     * The templates of a project or a bundle are added after the default ones and have the priority 0 if they name none.
     * The tags bundle, which implements "eztags", names 0.
     */
    #[TestWith(['ezoption', 'project', 'options of the project'])]
    #[TestWith(['eztags', 'tags_bundle', 'tags of the bundle'])]
    public function testBlockOfAProjectOrABundleIsUsedInstead(
        string $fieldType,
        string $template,
        string $expected
    ): void {
        $resources = [];
        foreach (self::getDefaultTemplates() as $defaultTemplate => $priority) {
            $resources[] = ['template' => $defaultTemplate, 'priority' => $priority];
        }
        $resources[] = ['template' => $template, 'priority' => 0];

        $field = new Field(['value' => new Value(null)]);
        self::assertSame(
            $expected,
            $this->createRenderer($resources)->renderContentFieldView($field, $fieldType)
        );
    }

    /**
     * @param list<array{template: string, priority: int}> $resources
     */
    private function createRenderer(array $resources): FieldBlockRenderer
    {
        $twig = new Environment(new ArrayLoader([
            'base' => '',
            // Needs the filters of the bundles, and only matters as a template without the blocks
            'content_fields.html.twig' => '',
            self::PLACEHOLDERS => self::read(self::VIEWS . self::PLACEHOLDERS),
            'project' => '{% block ezoption_field %}options of the project{% endblock %}',
            'tags_bundle' => '{% block eztags_field %}tags of the bundle{% endblock %}',
        ]));
        $resourceProvider = self::createStub(ResourceProviderInterface::class);
        $resourceProvider->method('getFieldViewResources')->willReturn($resources);

        return new FieldBlockRenderer($twig, $resourceProvider, 'base');
    }

    /**
     * @return array<string, int> priorities per file name
     */
    private static function getDefaultTemplates(): array
    {
        $parameters = Yaml::parse(self::read(self::SETTINGS))['parameters'];
        $templates = [];
        foreach ($parameters['ibexa.site_access.config.default.field_templates'] as $resource) {
            $name = $parameters[trim($resource['template'], '%')] ?? $resource['template'];
            $templates[basename($name)] = $resource['priority'];
        }
        self::assertGreaterThan(1, count($templates));

        return $templates;
    }

    /**
     * @return array<string, string> classes per identifier
     */
    private static function getFieldTypes(): array
    {
        $fieldTypes = [];
        foreach (Yaml::parse(self::read(self::FIELD_TYPES), Yaml::PARSE_CUSTOM_TAGS)['services'] as $id => $service) {
            foreach ($service['tags'] ?? [] as $tag) {
                if (($tag['name'] ?? null) === 'ibexa.field_type') {
                    $fieldTypes[$tag['alias']] = $service['class'] ?? $id;
                }
            }
        }

        return $fieldTypes;
    }

    private static function read(string $file): string
    {
        $content = file_get_contents($file);
        self::assertIsString($content);

        return $content;
    }
}
