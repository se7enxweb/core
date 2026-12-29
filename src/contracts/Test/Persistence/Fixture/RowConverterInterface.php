<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Core\Test\Persistence\Fixture;

/**
 * Gives a row of the test data the values the database stores.
 *
 * @internal for internal use by Repository test setup
 */
interface RowConverterInterface
{
    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function convert(
        string $table,
        array $row
    ): array;
}
