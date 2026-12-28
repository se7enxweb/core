<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core;

use Doctrine\DBAL\Exception;
use Ibexa\Core\Persistence\Legacy\Content\Gateway;

trait LegacyFieldTypeIdentifierTestTrait
{
    abstract protected function getStoredRows(): StoredRows;

    /**
     * Sets `ibexa_content_field.data_type_string` to a legacy alias, leaving `ibexa_content_type_field_definition` untouched.
     *
     * @throws \ErrorException
     * @throws Exception
     */
    protected function downgradeFieldTypeIdentifierToLegacyAlias(
        string $legacyAlias,
        int $contentId,
        int $versionNo,
        int $fieldDefinitionId
    ): void {
        $this->getStoredRows()->update(
            Gateway::CONTENT_FIELD_TABLE,
            [
                'content_type_field_definition_id' => $fieldDefinitionId,
                'version' => $versionNo,
                'contentobject_id' => $contentId,
            ],
            ['data_type_string' => $legacyAlias]
        );
    }
}
