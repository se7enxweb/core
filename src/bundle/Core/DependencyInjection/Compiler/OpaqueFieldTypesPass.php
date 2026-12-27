<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Compiler;

use Ibexa\Core\FieldType\Opaque\Type;
use Ibexa\Core\FieldType\Unindexed;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\OpaqueConverter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Registers {@see Type} for every field type named in the setting "ibexa.shared_database.opaque_field_types".
 *
 * It replaces an implementation of the field type: the setting is also for the ones that store their data in another
 * way than Exponential.
 */
final class OpaqueFieldTypesPass implements CompilerPassInterface
{
    public const PARAMETER = 'ibexa.shared_database.opaque_field_types';

    private const FIELD_TYPE_TAG = 'ibexa.field_type';
    private const CONVERTER_TAG = 'ibexa.field_type.storage.legacy.converter';
    private const INDEXABLE_TAG = 'ibexa.field_type.indexable';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PARAMETER)) {
            return;
        }

        /** @var list<string> $identifiers */
        $identifiers = $container->getParameter(self::PARAMETER);
        $identifiers = array_unique($identifiers);
        if ($identifiers === []) {
            return;
        }

        foreach ($container->findTags() as $tag) {
            // The storage of the field types, their forms, their REST processors ...
            if (strpos($tag, 'ibexa.') === 0 && strpos($tag, 'field_type') !== false) {
                $this->removeImplementations($container, $tag, $identifiers);
            }
        }

        foreach ($identifiers as $identifier) {
            $attributes = ['alias' => $identifier];
            $id = 'ibexa.opaque_field_type.' . $identifier;
            $container->setDefinition(
                $id,
                (new Definition(Type::class, [$identifier]))->addTag(self::FIELD_TYPE_TAG, $attributes)
            );
            $container->setDefinition(
                $id . '.converter',
                (new Definition(OpaqueConverter::class))->addTag(self::CONVERTER_TAG, $attributes)
            );
            $container->setDefinition(
                $id . '.indexable',
                (new Definition(Unindexed::class))->addTag(self::INDEXABLE_TAG, $attributes)
            );
        }
    }

    /**
     * @param string[] $identifiers
     */
    private function removeImplementations(
        ContainerBuilder $container,
        string $tag,
        array $identifiers
    ): void {
        foreach ($container->findTaggedServiceIds($tag) as $id => $tags) {
            $definition = $container->getDefinition($id);
            $definition->clearTag($tag);
            foreach ($tags as $attributes) {
                $fieldType = $attributes['alias'] ?? $attributes['fieldType'] ?? $attributes['fieldtype'] ?? null;
                if (!in_array($container->getParameterBag()->resolveValue($fieldType), $identifiers, true)) {
                    $definition->addTag($tag, $attributes);
                }
            }
        }
    }
}
