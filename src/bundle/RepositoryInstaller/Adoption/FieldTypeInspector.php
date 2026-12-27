<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Base\Exceptions\NotFound\FieldTypeNotFoundException;
use Ibexa\Core\FieldType\FieldTypeRegistry;
use Ibexa\Core\FieldType\Null\Type as NullType;
use Ibexa\Core\FieldType\Opaque\Type as OpaqueType;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\Exception\NotFound;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\ConverterRegistry;

/**
 * Finds the field types of the content types in a database that the platform cannot handle.
 */
final class FieldTypeInspector
{
    private const MATRIX = 'ezmatrix';

    private Connection $connection;

    private ConverterRegistry $converterRegistry;

    private FieldTypeRegistry $fieldTypeRegistry;

    public function __construct(
        Connection $connection,
        ConverterRegistry $converterRegistry,
        FieldTypeRegistry $fieldTypeRegistry
    ) {
        $this->connection = $connection;
        $this->converterRegistry = $converterRegistry;
        $this->fieldTypeRegistry = $fieldTypeRegistry;
    }

    /**
     * Field types without an implementation: no content item of these content types can be loaded.
     *
     * @return array<string, list<string>> content type identifiers by field type
     */
    public function getUnknown(): array
    {
        return array_filter($this->getUsed(), function (string $fieldType): bool {
            return !$this->hasConverter($fieldType);
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Field types registered without storage, or with one that does not read what Exponential stores: content items can
     * be loaded, and lose the stored data of these fields in every version the platform creates.
     *
     * @return array<string, list<string>> content type identifiers by field type
     */
    public function getNotStored(): array
    {
        return array_filter($this->getUsed(), function (string $fieldType): bool {
            try {
                $implementation = $this->fieldTypeRegistry->getFieldType($fieldType);
            } catch (FieldTypeNotFoundException $e) {
                return false;
            }

            if ($implementation instanceof OpaqueType) {
                return false;
            }

            return $implementation instanceof NullType || ($fieldType === self::MATRIX && $this->hasXmlMatrix());
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Exponential stores a matrix as XML, the matrix field type of the platform as JSON.
     */
    private function hasXmlMatrix(): bool
    {
        return (int)$this->connection->fetchOne(
            'SELECT COUNT(*) FROM ezcontentobject_attribute WHERE data_type_string = ? AND data_text LIKE ?',
            [self::MATRIX, '<?xml%']
        ) > 0;
    }

    private function hasConverter(string $fieldType): bool
    {
        try {
            $this->converterRegistry->getConverter($fieldType);
        } catch (NotFound $e) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    private function getUsed(): array
    {
        $rows = $this->connection->fetchAllNumeric(
            'SELECT DISTINCT a.data_type_string, c.identifier'
            . ' FROM ezcontentclass_attribute a'
            . ' INNER JOIN ezcontentclass c ON c.id = a.contentclass_id AND c.version = a.version'
            . ' WHERE a.version = 0'
            . ' ORDER BY a.data_type_string, c.identifier'
        );
        $used = [];
        foreach ($rows as [$fieldType, $contentType]) {
            $used[(string)$fieldType][] = (string)$contentType;
        }

        return $used;
    }
}
