<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Symfony\Component\Yaml\Yaml;

/**
 * The core data of a new installation, for databases no installation with an older schema exists on.
 *
 * @internal
 */
final class CurrentSchemaData
{
    /**
     * @return iterable<array{string, list<scalar>, list<int>}> a statement, its values and their types
     */
    public static function getStatements(AbstractPlatform $platform): iterable
    {
        /** @var array<string, list<array<string, scalar|null>>> $data */
        $data = Yaml::parseFile(__DIR__ . '/sql/import-data.yaml');
        foreach ($data as $table => $rows) {
            foreach ($rows as $row) {
                // Doctrine Migrations cannot write a parameter that is null into its log
                $values = array_values(array_filter($row, static fn (mixed $value): bool => $value !== null));

                yield [
                    sprintf(
                        'INSERT INTO %s (%s) VALUES (%s)',
                        $platform->quoteSingleIdentifier($table),
                        implode(', ', array_map($platform->quoteSingleIdentifier(...), array_keys($row))),
                        implode(', ', array_map(static fn (mixed $value): string => $value === null ? 'NULL' : '?', $row))
                    ),
                    $values,
                    array_map(
                        static fn (mixed $value): int => is_int($value) ? ParameterType::INTEGER : ParameterType::STRING,
                        $values
                    ),
                ];
            }
        }
    }
}
