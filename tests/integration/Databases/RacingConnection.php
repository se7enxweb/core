<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use Closure;
use Doctrine\DBAL\Connection;

/**
 * Lets another process be faster, once, between the decision to insert a row and the insertion.
 */
final class RacingConnection extends Connection
{
    /** @var (Closure(): void)|null */
    public ?Closure $beforeInsert = null;

    public function insert(
        string $table,
        array $data,
        array $types = []
    ): int | string {
        $beforeInsert = $this->beforeInsert;
        $this->beforeInsert = null;
        if ($beforeInsert !== null) {
            $beforeInsert();
        }

        return parent::insert($table, $data, $types);
    }
}
