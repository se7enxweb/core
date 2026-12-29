<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

/**
 * A statement with the names of Exponential, and the names its result has to be given back with.
 *
 * @internal
 */
final readonly class TranslatedSql
{
    /**
     * @param array<string, string> $resultNames stored column => platform column, for the columns a "*" selects
     */
    public function __construct(
        public string $sql,
        public array $resultNames = []
    ) {}
}
