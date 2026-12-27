<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Opaque;

use Ibexa\Contracts\Core\FieldType\Value as SPIValue;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue as PersistenceValue;
use Ibexa\Contracts\Core\Repository\Values\ContentType\FieldDefinition;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\FieldType\FieldType;
use Ibexa\Core\FieldType\Null\Type as NullType;
use Ibexa\Core\FieldType\Value as BaseValue;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\OpaqueConverter;

/**
 * Stands in for a field type that only exists in the Exponential kernel sharing the database.
 *
 * Unlike with {@see NullType}, a new version of a content item keeps the stored data ({@see OpaqueConverter}).
 * Register it with the setting "ibexa.shared_database.opaque_field_types".
 */
final class Type extends FieldType
{
    private string $fieldTypeIdentifier;

    public function __construct(string $fieldTypeIdentifier)
    {
        $this->fieldTypeIdentifier = $fieldTypeIdentifier;
    }

    public function getFieldTypeIdentifier(): string
    {
        return $this->fieldTypeIdentifier;
    }

    /**
     * The settings are the stored columns of the field definition, which only Exponential can judge.
     *
     * @param mixed $fieldSettings
     *
     * @return array{}
     */
    public function validateFieldSettings($fieldSettings): array
    {
        return [];
    }

    /**
     * @param Value $value
     */
    public function getName(
        SPIValue $value,
        FieldDefinition $fieldDefinition,
        string $languageCode
    ): string {
        return '';
    }

    public function getEmptyValue(): Value
    {
        return new Value();
    }

    /**
     * @param mixed $inputValue
     *
     * @return mixed
     */
    protected function createValueFromInput($inputValue)
    {
        return $inputValue;
    }

    protected function checkValueStructure(BaseValue $value): void {}

    protected function getSortInfo(BaseValue $value): ?string
    {
        return null;
    }

    /**
     * A client of REST or GraphQL does not get the stored data and would empty the field with what it sends back.
     *
     * @param mixed $hash
     *
     * @throws \Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException always
     */
    public function fromHash($hash): Value
    {
        throw new InvalidArgumentException(
            '$hash',
            sprintf('A field of type "%s" can only be changed in Exponential, leave it out', $this->fieldTypeIdentifier)
        );
    }

    public function toHash(SPIValue $value)
    {
        return null;
    }

    public function fromPersistenceValue(PersistenceValue $fieldValue): Value
    {
        return new Value(is_array($fieldValue->data) ? $fieldValue->data : null);
    }

    public function toPersistenceValue(SPIValue $value): PersistenceValue
    {
        return new PersistenceValue([
            'data' => $value instanceof Value ? $value->getStoredData($this) : null,
            'externalData' => null,
            'sortKey' => null,
        ]);
    }

    public function isSearchable(): bool
    {
        return false;
    }
}
