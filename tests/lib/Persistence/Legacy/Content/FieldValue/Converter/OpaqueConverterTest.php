<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\Content\FieldValue\Converter;

use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\Type\FieldDefinition;
use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Core\FieldType\Opaque\Type;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\OpaqueConverter;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldDefinition;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldValue;
use PHPUnit\Framework\TestCase;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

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

    /**
     * The data can be a secret, such as the one of a second sign-in factor.
     */
    public function testStoredValueIsNotShown(): void
    {
        $type = new Type('sevenxauthentication2fa');
        $value = $type->fromPersistenceValue(new FieldValue(['data' => ['dataText' => 'TOPSECRET']]));
        $twig = new Environment(new ArrayLoader([
            'text' => '{{ value }}{{ value.storedData|json_encode }}{{ value.getStoredData()|json_encode }}'
                . '{{ value|json_encode }}{{ value.attributes()|json_encode }}',
        ]));

        self::assertStringNotContainsString('TOPSECRET', $twig->render('text', ['value' => $value]));
        self::assertNull($type->toHash($value));
        self::assertStringNotContainsString('TOPSECRET', print_r($value, true));
        self::assertStringNotContainsString(
            'TOPSECRET',
            (string)(new CliDumper())->dump((new VarCloner())->cloneVar($value), true)
        );
        self::assertSame(['dataText' => 'TOPSECRET'], $type->toPersistenceValue($value)->data);
    }

    public function testClientsCannotEmptyTheStoredValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A field of type "ezprice" can only be changed in Exponential');

        (new Type('ezprice'))->fromHash(null);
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
