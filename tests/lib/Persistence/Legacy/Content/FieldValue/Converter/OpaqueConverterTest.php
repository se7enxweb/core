<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\Content\FieldValue\Converter;

use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\Type\FieldDefinition;
use Ibexa\Core\FieldType\Opaque\Type;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\OpaqueConverter;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldDefinition;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldValue;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\OpaqueConverter
 * @covers \Ibexa\Core\FieldType\Opaque\Type
 * @covers \Ibexa\Core\FieldType\Opaque\Value
 */
final class OpaqueConverterTest extends TestCase
{
    public function testStoredValueIsKept(): void
    {
        $stored = new StorageFieldValue([
            'dataFloat' => 19.99,
            'dataInt' => 3,
            'dataText' => '1,1',
            'sortKeyInt' => 1999,
            'sortKeyString' => 'x',
        ]);
        $converter = new OpaqueConverter();
        $type = new Type('ezprice');

        $loaded = new FieldValue();
        $converter->toFieldValue($stored, $loaded);
        $value = $type->fromPersistenceValue($loaded);
        $storedAgain = new StorageFieldValue();
        $converter->toStorageValue($type->toPersistenceValue($value), $storedAgain);

        self::assertEquals($stored, $storedAgain);
        self::assertSame('', (string)$value);
    }

    public function testStoredDefinitionIsKept(): void
    {
        $stored = new StorageFieldDefinition([
            'dataFloat1' => 1.5,
            'dataInt1' => 1,
            'dataText1' => 'a',
            'dataText5' => '<options/>',
        ]);
        $converter = new OpaqueConverter();

        $definition = new FieldDefinition();
        $converter->toFieldDefinition($stored, $definition);
        $storedAgain = new StorageFieldDefinition();
        $converter->toStorageFieldDefinition($definition, $storedAgain);

        self::assertEquals($stored, $storedAgain);
    }
}
