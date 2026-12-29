<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Search\Legacy\Content\Mapper;

use Ibexa\Contracts\Core\Persistence\Content\Type;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\NullConverter;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\ConverterRegistry;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway;
use Ibexa\Core\Persistence\UncachedFieldDefinitionLoader;
use Ibexa\Tests\Core\Search\Legacy\Content\AbstractTestCase;

/**
 * The full text mapper reads the definitions of a type together instead of one by one.
 */
final class FieldDefinitionsOfTypeTest extends AbstractTestCase
{
    public function testDefinitionIsTheSameWhetherReadAloneOrWithItsType(): void
    {
        $handler = $this->getContentTypeHandler();
        self::assertInstanceOf(UncachedFieldDefinitionLoader::class, $handler);
        $typeIds = $this->getDatabaseConnection()->fetchFirstColumn(sprintf(
            'SELECT id FROM %s WHERE status = %d',
            Gateway::CONTENT_TYPE_TABLE,
            Type::STATUS_DEFINED
        ));
        self::assertNotEmpty($typeIds);

        foreach ($typeIds as $typeId) {
            $fieldDefinitions = $handler->loadFieldDefinitionsUncached((int)$typeId, Type::STATUS_DEFINED);
            self::assertNotNull($fieldDefinitions);
            foreach ($fieldDefinitions as $id => $fieldDefinition) {
                self::assertEquals(
                    $handler->getFieldDefinition($id, Type::STATUS_DEFINED),
                    $fieldDefinition
                );
            }
        }
    }

    protected function getConverterRegistry(): ConverterRegistry
    {
        $fieldTypes = $this->getDatabaseConnection()->fetchFirstColumn(
            'SELECT DISTINCT data_type_string FROM ' . Gateway::FIELD_DEFINITION_TABLE
        );

        return new ConverterRegistry(array_fill_keys($fieldTypes, new NullConverter()));
    }
}
