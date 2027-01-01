<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Language\Gateway;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DBALException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Contracts\Core\Persistence\Content\Language\Handler;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialDatabase;
use RuntimeException;

/**
 * Doctrine database based Language Gateway.
 *
 * @internal Gateway implementation is considered internal. Use Persistence Language Handler instead.
 *
 * @see Handler
 */
final class DoctrineDatabase extends Gateway
{
    /**
     * The native Doctrine connection.
     *
     * @var Connection
     */
    private $connection;

    /** @var AbstractPlatform */
    private $dbPlatform;

    /**
     * @throws DBALException
     */
    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        $this->dbPlatform = $this->connection->getDatabasePlatform();
    }

    public function insertLanguage(Language $language): int
    {
        $nextId = $this->findFreeLanguageId();

        $query = $this->connection->createQueryBuilder();
        $query
            ->insert(self::CONTENT_LANGUAGE_TABLE)
            ->values(
                [
                    'id' => ':id',
                    'locale' => ':language_code',
                    'name' => ':name',
                    'disabled' => ':disabled',
                ]
            )
            ->setParameter('id', $nextId, ParameterType::INTEGER);

        $this->setLanguageQueryParameters($query, $language);

        try {
            $query->execute();
        } catch (UniqueConstraintViolationException $e) {
            throw new RuntimeException('Another language was added at the same time. Please try again.', 0, $e);
        }

        return $nextId;
    }

    /**
     * Find the lowest place no language has and no row uses.
     *
     * A removed language may have left its bit behind in rows: on a database shared with Exponential in drafts, old
     * versions, names, URL aliases, object states and workflow events, and everywhere in tags. A new language on that
     * bit would take them over.
     */
    private function findFreeLanguageId(): int
    {
        $languageIds = array_map('intval', array_column($this->loadAllLanguagesData(), 'id'));
        if (empty($languageIds)) {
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
        if (empty($freeIds)) {
            throw new NoFreePlaceException('Maximum number of languages reached.');
        }

        $leftovers = $this->countRowsByLanguageId($freeIds);
        foreach ($freeIds as $id) {
            if (!isset($leftovers[$id])) {
                return $id;
            }
        }

        $rowsPerTable = [];
        foreach ($leftovers as $tables) {
            foreach ($tables as $tableName => $rows) {
                $rowsPerTable[$tableName] = ($rowsPerTable[$tableName] ?? 0) + $rows;
            }
        }
        $tables = [];
        foreach ($rowsPerTable as $tableName => $rows) {
            $tables[] = sprintf('%s (%d)', $tableName, $rows);
        }

        throw new NoFreePlaceException(
            sprintf(
                'There is no place for another language: %d languages exist, and content of removed languages is left in the other places (%d). Tables and rows: %s.%s',
                count($languageIds),
                count($freeIds),
                implode(', ', $tables),
                ExponentialDatabase::hasTables($this->connection, [self::EXPONENTIAL_TABLE])
                    ? ' In Exponential, "./console exp:language:purge-leftovers" shows these rows, and with --apply removes them.'
                    : ''
            )
        );
    }

    /**
     * Count the rows using the given languages. Reads each language column once, grouped by value, and locks nothing.
     *
     * @param int[] $languageIds
     *
     * @return array<int, array<string, int>> number of rows by language id and table name
     */
    private function countRowsByLanguageId(array $languageIds): array
    {
        $optionalTables = array_filter(
            self::OPTIONAL_LANGUAGE_TABLES,
            function (string $tableName): bool {
                return ExponentialDatabase::hasTables($this->connection, [$tableName]);
            }
        );

        $count = [];
        foreach ([self::MULTILINGUAL_TABLES_COLUMNS, self::LANGUAGE_USAGE_COLUMNS] as $tables) {
            foreach ($tables as $tableName => $columns) {
                if (in_array($tableName, self::OPTIONAL_LANGUAGE_TABLES, true) && !in_array($tableName, $optionalTables, true)) {
                    continue;
                }
                $condition = isset(self::LANGUAGE_USAGE_CONDITIONS[$tableName])
                    ? ' WHERE ' . self::LANGUAGE_USAGE_CONDITIONS[$tableName]
                    : '';
                foreach ($columns as $column) {
                    $rows = $this->connection->fetchAllAssociative(
                        sprintf('SELECT %1$s AS language_value, COUNT(1) AS row_count FROM %2$s%3$s GROUP BY %1$s', $column, $tableName, $condition)
                    );
                    $columnCount = [];
                    foreach ($rows as $row) {
                        foreach ($languageIds as $id) {
                            // a negative number is no set of languages
                            if ((int)$row['language_value'] > 1 && ((int)$row['language_value'] & $id) !== 0) {
                                $columnCount[$id] = ($columnCount[$id] ?? 0) + (int)$row['row_count'];
                            }
                        }
                    }
                    foreach ($columnCount as $id => $rowCount) {
                        // a row may have the language in both of its columns
                        $count[$id][$tableName] = max($count[$id][$tableName] ?? 0, $rowCount);
                    }
                }
            }
        }

        return $count;
    }

    /**
     * Set columns for $query based on $language.
     */
    private function setLanguageQueryParameters(
        QueryBuilder $query,
        Language $language
    ): void {
        $query
            ->setParameter('language_code', $language->languageCode, ParameterType::STRING)
            ->setParameter('name', $language->name, ParameterType::STRING)
            ->setParameter('disabled', (int)!$language->isEnabled, ParameterType::INTEGER);
    }

    public function updateLanguage(Language $language): void
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->update(self::CONTENT_LANGUAGE_TABLE)
            ->set('locale', ':language_code')
            ->set('name', ':name')
            ->set('disabled', ':disabled');

        $this->setLanguageQueryParameters($query, $language);

        $query->where(
            $query->expr()->eq(
                'id',
                $query->createNamedParameter($language->id, ParameterType::INTEGER, ':id')
            )
        );

        $query->execute();
    }

    public function loadLanguageListData(array $ids): iterable
    {
        $query = $this->createFindQuery();
        $query
            ->where('id IN (:ids)')
            ->setParameter('ids', $ids, Connection::PARAM_INT_ARRAY);

        return $query->execute()->fetchAll();
    }

    public function loadLanguageListDataByLanguageCode(array $languageCodes): iterable
    {
        $query = $this->createFindQuery();
        $query
            ->where('locale IN (:locale)')
            ->setParameter('locale', $languageCodes, Connection::PARAM_STR_ARRAY);

        return $query->execute()->fetchAll();
    }

    /**
     * Build a Language find (fetch) query.
     */
    private function createFindQuery(): QueryBuilder
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->select('id', 'locale', 'name', 'disabled')
            ->from(self::CONTENT_LANGUAGE_TABLE);

        return $query;
    }

    public function loadAllLanguagesData(): array
    {
        return $this->createFindQuery()->execute()->fetchAll();
    }

    public function deleteLanguage(int $id): void
    {
        $query = $this->connection->createQueryBuilder();
        $query
            ->delete(self::CONTENT_LANGUAGE_TABLE)
            ->where(
                $query->expr()->eq(
                    'id',
                    $query->createPositionalParameter($id, ParameterType::INTEGER)
                )
            );

        $query->execute();
    }

    public function canDeleteLanguage(int $id): bool
    {
        // note: at some point this should be delegated to specific gateways
        foreach (self::MULTILINGUAL_TABLES_COLUMNS as $tableName => $columns) {
            $languageMaskColumn = $columns[0];
            $languageIdColumn = $columns[1] ?? null;
            if (
                $this->countTableData($id, $tableName, $languageMaskColumn, $languageIdColumn) > 0
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Count table data rows related to the given language.
     *
     * @param string|null $languageIdColumn optional column name containing explicit language id
     */
    private function countTableData(
        int $languageId,
        string $tableName,
        string $languageMaskColumn,
        ?string $languageIdColumn = null
    ): int {
        $query = $this->connection->createQueryBuilder();
        $query
            // avoiding using "*" as count argument, but don't specify column name because it varies
            ->select($this->dbPlatform->getCountExpression(1))
            ->from($tableName)
            ->where(
                $query->expr()->gt(
                    $this->dbPlatform->getBitAndComparisonExpression(
                        $languageMaskColumn,
                        $query->createPositionalParameter($languageId, ParameterType::INTEGER)
                    ),
                    0
                )
            );
        if (null !== $languageIdColumn) {
            $query
                ->orWhere(
                    $query->expr()->eq(
                        $languageIdColumn,
                        $query->createPositionalParameter($languageId, ParameterType::INTEGER)
                    )
                );
        }

        return (int)$query->execute()->fetchColumn();
    }
}

class_alias(DoctrineDatabase::class, 'eZ\Publish\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase');
