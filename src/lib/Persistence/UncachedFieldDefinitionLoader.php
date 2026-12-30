<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence;

use Ibexa\Contracts\Core\Persistence\Content\Type\FieldDefinition;

/**
 * A content type handler that can read all field definitions of a type at once, past every cache.
 *
 * @internal
 */
interface UncachedFieldDefinitionLoader
{
    /**
     * @return array<int, FieldDefinition>|null by id, or null when each has to be asked for with getFieldDefinition(),
     *         because a project has extended or replaced one of the handlers
     */
    public function loadFieldDefinitionsUncached(
        int $contentTypeId,
        int $status
    ): ?array;
}
