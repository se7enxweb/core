<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Compiler;

use Ibexa\Core\FieldType\Null\Type as NullType;
use Ibexa\Core\FieldType\Opaque\Type;
use Ibexa\Core\FieldType\Opaque\VersionTableStorage;
use Ibexa\Core\FieldType\Unindexed;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\CurrencyFormatter;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\MatrixParameterProvider;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\OptionParameterProvider;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\PriceParameterProvider;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\RatingParameterProvider;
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
    public const PARAMETER = 'ibexa.shared_database.opaque_field_types';

    /** Data types of Exponential; the ones without an implementation for its data are added. */
    public const DATA_TYPES_PARAMETER = 'ibexa.shared_database.exponential_data_types';

    /**
     * Name, field ID column and version column of the tables Exponential data types keep rows per version in.
     */
    private const VERSION_TABLES = [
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

    /**
     * The field types that are shown, read only, with the additional arguments of their parameter providers.
     */
    private const PARAMETER_PROVIDERS = [
        'ezmatrix' => [MatrixParameterProvider::class, []],
        'ezmultioption' => [OptionParameterProvider::class, ['ezmultioption', CurrencyFormatter::class]],
        'ezoption' => [OptionParameterProvider::class, ['ezoption', CurrencyFormatter::class]],
        'ezprice' => [PriceParameterProvider::class, [self::CONNECTION, CurrencyFormatter::class]],
        'ezsrrating' => [RatingParameterProvider::class, [self::CONNECTION]],
    ];

    /**
     * The platform has a field type of this name, but it does not read what Exponential stores.
     */
    private const OTHER_FORMAT = ['ezmatrix'];

    private const CONNECTION = 'ibexa.persistence.connection';
    private const PARAMETER_PROVIDER_TAG = 'ibexa.field_type.view.parameter.provider';
    private const EXTERNAL_STORAGE_TAG = 'ibexa.field_type.storage.external.handler';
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
        $identifiers = array_merge($identifiers, $this->findMissingFieldTypes($container));
        $identifiers = array_values(array_unique($identifiers));
        $container->setParameter(self::PARAMETER, $identifiers);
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
            if (isset(self::PARAMETER_PROVIDERS[$identifier])) {
                [$class, $arguments] = self::PARAMETER_PROVIDERS[$identifier];
                $container->setDefinition(
                    $id . '.parameter_provider',
                    (new Definition($class, array_map(static function (string $argument) use ($identifier) {
                        return $argument === $identifier ? $argument : new Reference($argument);
                    }, $arguments)))->addTag(self::PARAMETER_PROVIDER_TAG, $attributes)
                );
            }
            if (isset(self::VERSION_TABLES[$identifier])) {
                $container->setDefinition(
                    $id . '.storage',
                    (new Definition(VersionTableStorage::class, [
                        new Reference(self::CONNECTION),
                        ...self::VERSION_TABLES[$identifier],
                    ]))->addTag(self::EXTERNAL_STORAGE_TAG, $attributes)
                );
            }
        }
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
        foreach ($container->findTaggedServiceIds(self::FIELD_TYPE_TAG) as $id => $tags) {
            if ($container->getDefinition($id)->getClass() === NullType::class) {
                // Only keeps the content readable, it has no value and no template
                continue;
            }
            foreach ($tags as $attributes) {
                $registered[] = $container->getParameterBag()->resolveValue($attributes['alias'] ?? '');
            }
        }
        /** @var string[] $dataTypes */
        $dataTypes = $container->getParameter(self::DATA_TYPES_PARAMETER);
        $container->getParameterBag()->remove(self::DATA_TYPES_PARAMETER);

        return array_diff($dataTypes, array_diff($registered, self::OTHER_FORMAT));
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
