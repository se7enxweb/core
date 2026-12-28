<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\DependencyInjection\Compiler;

use Ibexa\Bundle\Core\DependencyInjection\Compiler\OpaqueFieldTypesPass;
use Ibexa\Core\FieldType\Null\Type as NullType;
use Ibexa\Core\FieldType\Opaque\Type;
use Ibexa\Core\FieldType\Opaque\VersionTableStorage;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\PriceParameterProvider;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\OpaqueConverter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * @covers \Ibexa\Bundle\Core\DependencyInjection\Compiler\OpaqueFieldTypesPass
 */
final class OpaqueFieldTypesPassTest extends TestCase
{
    private const FIELD_TYPE_TAG = 'ibexa.field_type';
    private const CONVERTER_TAG = 'ibexa.field_type.storage.legacy.converter';

    public function testRegistersTheNamedFieldTypes(): void
    {
        $container = $this->createContainer(['ezprice']);

        (new OpaqueFieldTypesPass())->process($container);

        $id = 'ibexa.opaque_field_type.ezprice';
        self::assertSame(Type::class, $container->getDefinition($id)->getClass());
        self::assertSame(['ezprice'], $container->getDefinition($id)->getArguments());
        self::assertSame([['alias' => 'ezprice']], $container->getDefinition($id)->getTag(self::FIELD_TYPE_TAG));
        self::assertSame(OpaqueConverter::class, $container->getDefinition($id . '.converter')->getClass());
        self::assertSame(
            [['alias' => 'ezprice']],
            $container->getDefinition($id . '.converter')->getTag(self::CONVERTER_TAG)
        );
    }

    public function testOnlyDataTypesWithTheirOwnTableGetAStorage(): void
    {
        $container = $this->createContainer(['ezprice', 'ezmultiprice']);

        (new OpaqueFieldTypesPass())->process($container);

        self::assertFalse($container->hasDefinition('ibexa.opaque_field_type.ezprice.storage'));
        $storage = $container->getDefinition('ibexa.opaque_field_type.ezmultiprice.storage');
        self::assertSame(VersionTableStorage::class, $storage->getClass());
        self::assertSame('ezmultipricedata', $storage->getArgument(1));
        self::assertSame(
            [['alias' => 'ezmultiprice']],
            $storage->getTag('ibexa.field_type.storage.external.handler')
        );
    }

    /**
     * The stored data can be confidential, so a field type is shown only when it is known to be public.
     */
    public function testOnlyKnownFieldTypesAreShown(): void
    {
        $container = $this->createContainer(['ezprice', 'ezmultioption', 'sevenxauthentication2fa']);

        (new OpaqueFieldTypesPass())->process($container);

        self::assertFalse($container->hasDefinition('ibexa.opaque_field_type.sevenxauthentication2fa.parameter_provider'));
        $provider = $container->getDefinition('ibexa.opaque_field_type.ezprice.parameter_provider');
        self::assertSame(PriceParameterProvider::class, $provider->getClass());
        self::assertSame(
            [['alias' => 'ezprice']],
            $provider->getTag('ibexa.field_type.view.parameter.provider')
        );
        self::assertSame(
            'ezmultioption',
            $container->getDefinition('ibexa.opaque_field_type.ezmultioption.parameter_provider')->getArgument(0)
        );
    }

    public function testReplacesTheImplementationOfNamedFieldTypesOnly(): void
    {
        $container = $this->createContainer(['ezmatrix', 'ezprice']);
        $container->setParameter('matrix', 'ezmatrix');
        $container->setDefinition('shared', (new Definition())
            ->addTag(self::FIELD_TYPE_TAG, ['alias' => 'ezprice'])
            ->addTag(self::FIELD_TYPE_TAG, ['alias' => 'ezstring']));
        $container->setDefinition('form', (new Definition())
            ->addTag('ibexa.admin_ui.field_type.form.mapper.value', ['fieldType' => 'ezmatrix']));
        $container->setDefinition('graphql', (new Definition())
            ->addTag('ibexa.graphql.field_type.input.handler', ['fieldtype' => '%matrix%']));
        $container->setDefinition('other', (new Definition())->addTag('other.tag', ['alias' => 'ezmatrix']));

        (new OpaqueFieldTypesPass())->process($container);

        self::assertSame([['alias' => 'ezstring']], $container->getDefinition('shared')->getTag(self::FIELD_TYPE_TAG));
        self::assertSame([], $container->getDefinition('form')->getTags());
        self::assertSame([], $container->getDefinition('graphql')->getTag('ibexa.graphql.field_type.input.handler'));
        self::assertTrue($container->getDefinition('other')->hasTag('other.tag'));
    }

    public function testDataTypesOfExponentialWithoutAnImplementationForTheirDataAreAdded(): void
    {
        $container = $this->createContainer([]);
        $container->setParameter(
            OpaqueFieldTypesPass::DATA_TYPES_PARAMETER,
            ['ezoption', 'ezmatrix', 'eztext', 'ezsrrating']
        );
        $types = ['ezoption' => NullType::class, 'ezmatrix' => \stdClass::class, 'eztext' => \stdClass::class];
        foreach ($types as $alias => $class) {
            $container->setDefinition(
                'type.' . $alias,
                (new Definition($class))->addTag(self::FIELD_TYPE_TAG, ['alias' => $alias])
            );
        }

        (new OpaqueFieldTypesPass())->process($container);

        self::assertSame(
            ['ezoption', 'ezmatrix', 'ezsrrating'],
            $container->getParameter(OpaqueFieldTypesPass::PARAMETER)
        );
        self::assertSame([], $container->getDefinition('type.ezoption')->getTag(self::FIELD_TYPE_TAG));
        self::assertNotSame([], $container->getDefinition('type.eztext')->getTag(self::FIELD_TYPE_TAG));
    }

    public function testDoesNothingWithoutNamedFieldTypes(): void
    {
        $container = $this->createContainer([]);
        $container->setDefinition('type', (new Definition())->addTag(self::FIELD_TYPE_TAG, ['alias' => 'ezmatrix']));
        $ids = array_keys($container->getDefinitions());

        (new OpaqueFieldTypesPass())->process($container);

        self::assertSame($ids, array_keys($container->getDefinitions()));
        self::assertTrue($container->getDefinition('type')->hasTag(self::FIELD_TYPE_TAG));
    }

    /**
     * @param list<string> $fieldTypes
     */
    private function createContainer(array $fieldTypes): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter(OpaqueFieldTypesPass::PARAMETER, $fieldTypes);

        return $container;
    }
}
