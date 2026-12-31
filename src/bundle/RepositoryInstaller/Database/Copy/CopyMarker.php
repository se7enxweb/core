<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * A table in the new database that says that its copy is not complete, and which tables are. It is dropped at the end.
 */
final readonly class CopyMarker
{
    public const string TABLE = 'exponential_database_switch';

    /** The row with the source; a table cannot have this name */
    private const string SOURCE = '(source)';

    public function __construct(
        private Connection $connection
    ) {}

    /**
     * Whether the database is the target of a copy that was not finished.
     *
     * @throws Exception
     */
    public static function isIn(Connection $connection): bool
    {
        $path = $connection->getParams()['path'] ?? '';
        if ($path !== '' && $path !== ':memory:' && !str_starts_with($path, 'file:') && !file_exists($path)) {
            // The first connection would create the file
            return false;
        }

        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static fn (): bool => true);
        try {
            return $connection->createSchemaManager()->tablesExist([self::TABLE]);
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }

    /**
     * @throws Exception
     */
    public function create(string $source): void
    {
        $table = Table::editor()
            ->setQuotedName(self::TABLE)
            ->setColumns($this->createColumn('table_name'), $this->createColumn('checksum'))
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setQuotedColumnNames('table_name')->create())
            ->create();
        foreach ($this->connection->getDatabasePlatform()->getCreateTableSQL($table) as $statement) {
            $this->connection->executeStatement($statement);
        }
        $this->write(self::SOURCE, $source);
    }

    /**
     * @throws Exception
     */
    public function getSource(): ?string
    {
        return $this->read(self::SOURCE);
    }

    /**
     * @throws Exception
     */
    public function finishTable(
        string $table,
        TableChecksum $checksum
    ): void {
        $this->write($table, (string)$checksum);
    }

    /**
     * @return string|null the checksum of the copied table, null when it is not complete
     *
     * @throws Exception
     */
    public function getChecksum(string $table): ?string
    {
        return $this->read($table);
    }

    /**
     * @throws Exception
     */
    public function restartTable(string $table): void
    {
        $this->connection->delete(self::TABLE, ['table_name' => $table]);
    }

    /**
     * @throws Exception
     */
    public function drop(): void
    {
        // Oracle would keep it in its recycle bin otherwise
        $this->connection->executeStatement($this->connection->getDatabasePlatform()->getDropTableSQL(self::TABLE));
    }

    /**
     * @param non-empty-string $name
     */
    private function createColumn(string $name): Column
    {
        return Column::editor()->setQuotedName($name)->setTypeName(Types::STRING)->setLength(190)->create();
    }

    private function write(
        string $name,
        string $value
    ): void {
        $this->connection->insert(self::TABLE, ['table_name' => $name, 'checksum' => $value]);
    }

    private function read(string $name): ?string
    {
        $value = $this->connection->fetchOne('SELECT checksum FROM ' . self::TABLE . ' WHERE table_name = ?', [$name]);

        return $value === false ? null : (string)$value;
    }
}
