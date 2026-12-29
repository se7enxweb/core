<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Performance;

use Ibexa\Core\Persistence\UncachedFieldDefinitionLoader;

/**
 * The same, and all field definitions of a type can be read at once.
 */
final class PassingTypeHandlerWithLoader extends PassingTypeHandler implements UncachedFieldDefinitionLoader
{
    public function loadFieldDefinitionsUncached(
        int $contentTypeId,
        int $status
    ): ?array {
        return $this->handler instanceof UncachedFieldDefinitionLoader
            ? $this->handler->loadFieldDefinitionsUncached($contentTypeId, $status)
            : null;
    }
}
