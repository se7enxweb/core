<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Language\Gateway;

use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway;
use RuntimeException;

/**
 * Chooses the place (bit) of a new language, by the same rule on every database.
 *
 * A removed language may have left its bit behind in rows: on a database shared with Exponential in drafts, old
 * versions, names, URL aliases, object states and workflow events, and everywhere in tags. A new language on that bit
 * would take them over.
 *
 * @internal
 */
final class LanguagePlaces
{
    /**
     * @param int[] $languageIds the ids of all languages
     * @param callable(string, string): array<int, array{0: int, 1: int}> $countRows gets a table and one of its columns
     *        and gives each value with the number of its rows; nothing when the table does not exist
     * @param bool $isExponentialInstalled whether the database has Gateway::EXPONENTIAL_TABLE, so that the message can
     *        name the command of Exponential
     *
     * @return int the lowest place no language has and no row uses
     *
     * @throws RuntimeException if there is no such place
     */
    public static function findFree(
        array $languageIds,
        callable $countRows,
        bool $isExponentialInstalled = false
    ): int {
        if ($languageIds === []) {
            // the first language takes over the data imported before it
            return 2;
        }

        // Legacy only supports 8 * PHP_INT_SIZE - 2 languages:
        // One bit cannot be used because PHP uses signed integers and a second one is reserved for the
        // "always available flag".
        $freeIds = [];
        for ($bit = 1; $bit <= 8 * PHP_INT_SIZE - 2; ++$bit) {
            if (!in_array(1 << $bit, $languageIds, true)) {
                $freeIds[] = 1 << $bit;
            }
        }
        if ($freeIds === []) {
            throw new RuntimeException('Maximum number of languages reached.');
        }

        $leftovers = self::countLeftovers($freeIds, $countRows);
        foreach ($freeIds as $id) {
            if (!isset($leftovers[$id])) {
                return $id;
            }
        }

        throw new RuntimeException(sprintf(
            'There is no place for another language: %d languages exist, and content of removed languages is left in the '
            . 'other places (%d). Tables and rows: %s.%s',
            count($languageIds),
            count($freeIds),
            self::describe($leftovers),
            $isExponentialInstalled
                ? ' In Exponential, "./console exp:language:purge-leftovers" shows these rows, and with --apply removes them.'
                : ''
        ));
    }

    /**
     * Reads each language column once and locks nothing.
     *
     * @param int[] $languageIds
     *
     * @return array<int, array<string, int>> number of rows by language id and table name
     */
    private static function countLeftovers(
        array $languageIds,
        callable $countRows
    ): array {
        $count = [];
        foreach ([Gateway::MULTILINGUAL_TABLES_COLUMNS, Gateway::LANGUAGE_USAGE_COLUMNS] as $tables) {
            foreach ($tables as $tableName => $columns) {
                foreach ($columns as $column) {
                    $columnCount = [];
                    foreach ($countRows($tableName, $column) as [$value, $rows]) {
                        foreach ($languageIds as $id) {
                            // a negative number is no set of languages
                            if ($value > 1 && ($value & $id) !== 0) {
                                $columnCount[$id] = ($columnCount[$id] ?? 0) + $rows;
                            }
                        }
                    }
                    foreach ($columnCount as $id => $rows) {
                        // a row may have the language in both of its columns
                        $count[$id][$tableName] = max($count[$id][$tableName] ?? 0, $rows);
                    }
                }
            }
        }

        return $count;
    }

    /**
     * @param array<int, array<string, int>> $leftovers
     */
    private static function describe(array $leftovers): string
    {
        $rowsPerTable = [];
        foreach ($leftovers as $tables) {
            foreach ($tables as $tableName => $rows) {
                $rowsPerTable[$tableName] = ($rowsPerTable[$tableName] ?? 0) + $rows;
            }
        }
        $descriptions = [];
        foreach ($rowsPerTable as $tableName => $rows) {
            $descriptions[] = sprintf('%s (%d)', $tableName, $rows);
        }

        return implode(', ', $descriptions);
    }
}
