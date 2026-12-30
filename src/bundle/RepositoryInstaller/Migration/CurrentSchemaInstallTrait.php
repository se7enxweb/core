<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;
use Symfony\Component\Yaml\Yaml;

/**
 * For databases no installation with an older schema exists on: they start with the current schema and
 * its data, and the migrations that change an older schema find nothing to do.
 *
 * @internal
 */
trait CurrentSchemaInstallTrait
{
    private function startsWithCurrentSchema(): bool
    {
        return $this->platform instanceof OraclePlatform || $this->platform instanceof SQLServerPlatform;
    }

    private function addCurrentSchema(): void
    {
        $schema = (new SchemaImporter())->importFromFile(
            dirname(__DIR__, 2) . '/Core/Resources/config/storage/legacy/schema.yaml'
        );
        foreach ($schema->toSql($this->platform) as $statement) {
            $this->addSql($statement);
        }
    }

    private function addCurrentData(): void
    {
        /** @var array<string, list<array<string, scalar|null>>> $data */
        $data = Yaml::parseFile(__DIR__ . '/sql/import-data.yaml');
        foreach ($data as $table => $rows) {
            foreach ($rows as $row) {
                // Doctrine Migrations cannot write a parameter that is null into its log
                $values = array_values(array_filter($row, static fn (mixed $value): bool => $value !== null));
                $this->addSql(
                    sprintf(
                        'INSERT INTO %s (%s) VALUES (%s)',
                        $this->platform->quoteSingleIdentifier($table),
                        implode(', ', array_map($this->platform->quoteSingleIdentifier(...), array_keys($row))),
                        implode(', ', array_map(static fn (mixed $value): string => $value === null ? 'NULL' : '?', $row))
                    ),
                    $values,
                    array_map(
                        static fn (mixed $value): ParameterType => is_int($value)
                            ? ParameterType::INTEGER
                            : ParameterType::STRING,
                        $values
                    )
                );
            }
        }
    }

    /**
     * The data has fixed ids, new rows have to get the ones behind them.
     */
    private function resetIdCounters(): void
    {
        DatabaseCapabilitiesResolver::resolve($this->platform)->resetIdCounters($this->connection);
    }
}
