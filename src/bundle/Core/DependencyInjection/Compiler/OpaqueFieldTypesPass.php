<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Compiler;

use Ibexa\Core\Base\Container\Compiler\Storage\Legacy\MongoDbServicesPass;
use Ibexa\Core\FieldType\Null\Type as NullType;
use Ibexa\Core\FieldType\Opaque\MongoDbVersionTableStorage;
use Ibexa\Core\FieldType\Opaque\Type;
use Ibexa\Core\FieldType\Opaque\VersionTableStorage;
use Ibexa\Core\FieldType\Unindexed;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\CurrencyFormatter;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\MatrixParameterProvider;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\OptionParameterProvider;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\PriceParameterProvider;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\RatingParameterProvider;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\OpaqueConverter;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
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

    /** Data types of Exponential; the ones without an implementation for its data are added. */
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

    /**
     * The field types that are shown, read only, with the additional arguments of their parameter providers.
     */
    private const array PARAMETER_PROVIDERS = [
        'ezmatrix' => [MatrixParameterProvider::class, []],
        'ezmultioption' => [OptionParameterProvider::class, ['ezmultioption', CurrencyFormatter::class]],
        'ezoption' => [OptionParameterProvider::class, ['ezoption', CurrencyFormatter::class]],
        'ezprice' => [PriceParameterProvider::class, [self::CONNECTION, CurrencyFormatter::class]],
        'ezsrrating' => [RatingParameterProvider::class, [self::CONNECTION]],
    ];

    /**
     * The platform has a field type of this name, but it does not read what Exponential stores.
     */
    private const array OTHER_FORMAT = ['ezmatrix'];

    private const string CONNECTION = 'ibexa.persistence.connection';
    private const string PARAMETER_PROVIDER_TAG = 'ibexa.field_type.view.parameter.provider';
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
            // The tables, their data and the display are the ones of Exponential, whatever name the platform has for the type
            $exponentialIdentifier = $storedIdentifier ?? $identifier;
            if (isset(self::PARAMETER_PROVIDERS[$exponentialIdentifier])) {
                [$class, $arguments] = self::PARAMETER_PROVIDERS[$exponentialIdentifier];
                $container->setDefinition(
                    $id . '.parameter_provider',
                    (new Definition($class, array_map(
                        static fn (string $argument): string | Reference => $argument === $exponentialIdentifier
                            ? $argument
                            : new Reference($argument),
                        $arguments
                    )))->addTag(self::PARAMETER_PROVIDER_TAG, $attributes)
                );
            }
            if (isset(self::VERSION_TABLES[$exponentialIdentifier])) {
                $container->setDefinition(
                    $id . '.storage',
                    (new Definition(VersionTableStorage::class, [
                        new Reference(self::CONNECTION),
                        ...self::VERSION_TABLES[$exponentialIdentifier],
                    ]))->addTag(self::EXTERNAL_STORAGE_TAG, $attributes)
                );
                $container->setDefinition(
                    $id . '.storage.mongodb',
                    (new Definition(MongoDbVersionTableStorage::class, [
                        new Reference(Connection::class),
                        new Reference(IdGenerator::class),
                        ...self::VERSION_TABLES[$exponentialIdentifier],
                    ]))->addTag(MongoDbServicesPass::TAG, ['service' => $id . '.storage'])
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
                    $alias = $parameterBag->resolveValue($attributes['alias']);
                    $storedIdentifier = $parameterBag->resolveValue($attributes['legacy_alias']);
                    if (is_string($alias) && is_string($storedIdentifier)) {
                        $storedIdentifiers[$alias] = $storedIdentifier;
                    }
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
        foreach ($container->findTaggedServiceIds(self::FIELD_TYPE_TAG) as $id => $tags) {
            if ($container->getDefinition($id)->getClass() === NullType::class) {
                // Only keeps the content readable, it has no value and no template
                continue;
            }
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
