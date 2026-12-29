<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;
use Ibexa\Contracts\Core\Test\Persistence\Fixture\RowConverterInterface;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;

/**
 * Gives a row of the test data the values Exponential stores, when the connection works on its names. The connection
 * translates the names of tables and columns, but not values.
 */
final readonly class ExponentialRowConverter implements RowConverterInterface
{
    private ?ExponentialNames $names;

    public function __construct(Connection $connection)
    {
        $this->names = NamesMiddleware::isUsedBy($connection) ? new ExponentialNames() : null;
    }

    public function convert(
        string $table,
        array $row
    ): array {
        if ($this->names === null) {
            return $row;
        }
        if (isset($row['data_type_string']) && is_string($row['data_type_string'])) {
            $row['data_type_string'] = $this->names->getStoredFieldType($row['data_type_string']);
        }
        if ($table === 'ibexa_object_state_group' && isset($row['identifier']) && is_string($row['identifier'])) {
            $row['identifier'] = $this->names->getStoredObjectStateGroup($row['identifier']);
        }

        return $row;
    }
}
