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
use Ibexa\Core\FieldType\TextLine\Type as TextLineType;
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
     * A field type that is there, but does not keep what Exponential stores, would empty the field with an edit.
     */
    public function testAddsDataTypesOfExponentialThatWouldLoseTheirData(): void
    {
        $container = $this->createContainer([]);
        $container->setParameter(
            OpaqueFieldTypesPass::DATA_TYPES_PARAMETER,
            ['ezstring', 'ezprice', 'ezoption', 'ezmatrix', 'eztags']
        );
        $matrixType = 'Ibexa\FieldTypeMatrix\FieldType\Type';
        $services = [
            ['text', TextLineType::class, 'ezstring'],
            ['option', NullType::class, 'ezoption'],
            ['null_matrix', NullType::class, 'ezmatrix'],
            [$matrixType, null, 'ezmatrix'],
            // The type of a bundle counts, also next to the placeholder of the core
            ['null_tags', NullType::class, 'eztags'],
            ['tags', TextLineType::class, 'eztags'],
        ];
        foreach ($services as [$id, $class, $alias]) {
            $container->setDefinition($id, (new Definition($class))->addTag(self::FIELD_TYPE_TAG, ['alias' => $alias]));
        }

        (new OpaqueFieldTypesPass())->process($container);

        self::assertSame(
            ['ezprice', 'ezoption', 'ezmatrix'],
            $container->getParameter(OpaqueFieldTypesPass::PARAMETER)
        );
        self::assertFalse($container->getDefinition('option')->hasTag(self::FIELD_TYPE_TAG));
        self::assertFalse($container->getDefinition($matrixType)->hasTag(self::FIELD_TYPE_TAG));
        self::assertTrue($container->getDefinition('text')->hasTag(self::FIELD_TYPE_TAG));
        self::assertTrue($container->getDefinition('tags')->hasTag(self::FIELD_TYPE_TAG));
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
