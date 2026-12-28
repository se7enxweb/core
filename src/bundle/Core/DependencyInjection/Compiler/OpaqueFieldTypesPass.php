<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Compiler;

use Ibexa\Core\FieldType\Opaque\Type;
use Ibexa\Core\FieldType\Opaque\VersionTableStorage;
use Ibexa\Core\FieldType\Unindexed;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\OpaqueConverter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers {@see Type} for every field type named in the setting "ibexa.shared_database.opaque_field_types".
 *
 * It replaces an implementation of the field type: the setting is also for the ones that store their data in another
 * way than Exponential.
 */
final class OpaqueFieldTypesPass implements CompilerPassInterface
{
    public const string PARAMETER = 'ibexa.shared_database.opaque_field_types';

    /** Data types of Exponential; the ones without an implementation are added. */
    public const string DATA_TYPES_PARAMETER = 'ibexa.shared_database.exponential_data_types';

    /**
     * Name, field ID column and version column of the tables Exponential data types keep rows per version in.
     */
    private const array VERSION_TABLES = [
        'cjwnewsletteredition' => [
            'cjwnl_edition', 'contentobject_attribute_id', 'contentobject_attribute_version',
        ],
        'cjwnewsletterlist' => [
            'cjwnl_list', 'contentobject_attribute_id', 'contentobject_attribute_version',
        ],
        'cjwnewsletterlistvirtual' => [
            'cjwnl_list', 'contentobject_attribute_id', 'contentobject_attribute_version',
        ],
        'ezmultiprice' => [
            'ezmultipricedata', 'contentobject_attr_id', 'contentobject_attr_version',
        ],
    ];

    private const string EXTERNAL_STORAGE_TAG = 'ibexa.field_type.storage.external.handler';
    private const string FIELD_TYPE_TAG = 'ibexa.field_type';
    private const string CONVERTER_TAG = 'ibexa.field_type.storage.legacy.converter';
    private const string INDEXABLE_TAG = 'ibexa.field_type.indexable';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PARAMETER)) {
            return;
        }

        /** @var list<string> $identifiers */
        $identifiers = $container->getParameter(self::PARAMETER);
        $identifiers = array_merge($identifiers, $this->findMissingFieldTypes($container));
        $identifiers = array_values(array_unique($identifiers));
        $container->setParameter(self::PARAMETER, $identifiers);
        if ($identifiers === []) {
            return;
        }

        $fieldTypes = $this->getFieldTypes($container, $identifiers);
        $replaced = array_merge(array_keys($fieldTypes), array_filter($fieldTypes));

        foreach ($container->findTags() as $tag) {
            // The storage of the field types, their forms, their REST processors ...
            if (str_starts_with($tag, 'ibexa.') && str_contains($tag, 'field_type')) {
                $this->removeImplementations($container, $tag, $replaced);
            }
        }

        foreach ($fieldTypes as $identifier => $storedIdentifier) {
            $attributes = ['alias' => $identifier];
            $id = 'ibexa.opaque_field_type.' . $identifier;
            $container->setDefinition(
                $id,
                (new Definition(Type::class, [$identifier]))->addTag(
                    self::FIELD_TYPE_TAG,
                    $storedIdentifier === null ? $attributes : $attributes + ['legacy_alias' => $storedIdentifier]
                )
            );
            $container->setDefinition(
                $id . '.converter',
                (new Definition(OpaqueConverter::class))->addTag(self::CONVERTER_TAG, $attributes)
            );
            $container->setDefinition(
                $id . '.indexable',
                (new Definition(Unindexed::class))->addTag(self::INDEXABLE_TAG, $attributes)
            );
            $versionTable = self::VERSION_TABLES[$storedIdentifier ?? $identifier] ?? null;
            if ($versionTable !== null) {
                $container->setDefinition(
                    $id . '.storage',
                    (new Definition(VersionTableStorage::class, [
                        new Reference('ibexa.persistence.connection'),
                        ...$versionTable,
                    ]))->addTag(self::EXTERNAL_STORAGE_TAG, $attributes)
                );
            }
        }
    }

    /**
     * The settings name a field type as Exponential does ("ezmatrix"), or as the platform does ("ibexa_matrix").
     *
     * @param list<string> $identifiers
     *
     * @return array<string, string|null> identifiers in Exponential, null if it is the same, per identifier in the platform
     */
    private function getFieldTypes(
        ContainerBuilder $container,
        array $identifiers
    ): array {
        $storedIdentifiers = [];
        foreach ($container->findTaggedServiceIds(self::FIELD_TYPE_TAG) as $tags) {
            foreach ($tags as $attributes) {
                if (isset($attributes['alias'], $attributes['legacy_alias'])) {
                    $parameterBag = $container->getParameterBag();
                    $storedIdentifiers[$parameterBag->resolveValue($attributes['alias'])]
                        = $parameterBag->resolveValue($attributes['legacy_alias']);
                }
            }
        }

        $fieldTypes = [];
        foreach ($identifiers as $identifier) {
            $platformIdentifier = array_search($identifier, $storedIdentifiers, true);
            $platformIdentifier = $platformIdentifier === false ? $identifier : $platformIdentifier;
            $fieldTypes[$platformIdentifier] = $storedIdentifiers[$platformIdentifier] ?? null;
        }

        return $fieldTypes;
    }

    /**
     * @return string[]
     */
    private function findMissingFieldTypes(ContainerBuilder $container): array
    {
        if (!$container->hasParameter(self::DATA_TYPES_PARAMETER)) {
            return [];
        }

        $registered = [];
        foreach ($container->findTaggedServiceIds(self::FIELD_TYPE_TAG) as $tags) {
            foreach ($tags as $attributes) {
                // Exponential knows a renamed field type under its earlier identifier
                foreach (['alias', 'legacy_alias'] as $name) {
                    $registered[] = $container->getParameterBag()->resolveValue($attributes[$name] ?? '');
                }
            }
        }
        /** @var string[] $dataTypes */
        $dataTypes = $container->getParameter(self::DATA_TYPES_PARAMETER);
        $container->getParameterBag()->remove(self::DATA_TYPES_PARAMETER);

        return array_diff($dataTypes, $registered);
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
