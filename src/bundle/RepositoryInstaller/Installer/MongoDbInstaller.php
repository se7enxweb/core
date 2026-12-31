<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Ibexa\Core\Persistence\Legacy\Content\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use Ibexa\DoctrineSchema\MongoDb\StructureVersion;
use LogicException;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Creates the collections and the start data of a new site on MongoDB.
 *
 * Nothing is removed. A database that has content already, for example one shared with Exponential, gets only the
 * collections and indexes it is missing.
 *
 * @internal
 */
final class MongoDbInstaller implements Installer
{
    public const string NOTICE = 'MongoDB storage is a test version. '
        . 'It is meant for sites with up to about 50,000 content items; for larger sites, use Solr for search. '
        . 'Saving content needs a MongoDB replica set. '
        . 'Layouts and tags need versions of their packages that can use MongoDB.';

    private const int ROWS_AT_ONCE = 500;

    private const string DATA_FILE = __DIR__ . '/../Migration/sql/import-data.yaml';

    private ?OutputInterface $output = null;

    public function __construct(
        private readonly Storage $storage,
        private readonly CollectionDefinitions $definitions,
        private readonly IdGenerator $idGenerator
    ) {}

    public function setOutput(OutputInterface $output): void
    {
        $this->output = $output;
    }

    public function importSchema(): void
    {
        $this->output?->writeln('<comment>' . self::NOTICE . '</comment>');
        $connection = $this->storage->getConnection();
        if (!$connection->supportsTransactions()) {
            throw new RuntimeException(
                'The MongoDB server is not part of a replica set. Saving content needs transactions, which need a '
                . 'replica set; one with a single member is enough.'
            );
        }

        $limit = $connection->getTransactionTimeLimit();
        $this->output?->writeln(sprintf(
            '<info>One change may take %s (server setting transactionLifetimeLimitSeconds). Copying a very large '
            . 'subtree can need more; it is then refused, and nothing is saved.</info>',
            $limit === null
                ? '60 seconds unless the server was set differently, which this user may not read'
                : sprintf('%d seconds', $limit)
        ));

        $structureVersion = new StructureVersion($connection);
        $structureVersion->check();
        $schemaInstaller = new SchemaInstaller($connection, $this->definitions);
        $messages = $schemaInstaller->install();
        if ($messages !== []) {
            throw new RuntimeException(implode(PHP_EOL, $messages));
        }
        $structureVersion->markIfMissing();
        $this->output?->writeln(sprintf(
            '<info>Created the collections and indexes in database <comment>%s</comment></info>',
            $connection->getDatabase()
        ));
        $this->showStricterIndexes($schemaInstaller->findStricterIndexes());
    }

    /**
     * @param string[] $warnings one sentence for each index
     */
    private function showStricterIndexes(array $warnings): void
    {
        if ($warnings === []) {
            return;
        }

        $this->output?->writeln([
            '<comment>Warning: indexes made by an earlier version of Exponential refuse content the platform can save:</comment>',
            ...array_map(static fn (string $warning): string => ' * ' . OutputFormatter::escape($warning), $warnings),
            '<comment>The installer changes no index that exists. Correct them in the Exponential installation, in one of '
            . 'two ways: run the step "6.0.15-mongodb-corrections" of its command exp:upgrade, or run its script '
            . 'bin/mongodb/create_indexes.js with mongosh. Then run this command again.</comment>',
        ]);
    }

    public function importData(): void
    {
        if ($this->storage->count(Gateway::CONTENT_ITEM_TABLE) > 0) {
            $this->output?->writeln('<info>The database has content already, so no start data is added.</info>');

            return;
        }

        $this->insertRows(self::getCoreData());
    }

    /**
     * @return array<string, array<int, array<string, mixed>>> the rows of every new site by table
     */
    public static function getCoreData(): array
    {
        return Yaml::parseFile(self::DATA_FILE);
    }

    /**
     * Adds all rows or none.
     *
     * @param array<string, array<int, array<string, mixed>>> $data rows by table, as in an SQL database
     */
    public function insertRows(array $data): void
    {
        $documents = $this->getStartData($data);
        // Before the data: an attempt that is interrupted later leaves gaps, but no counter that is too low
        $this->raiseCounters($documents, array_column($data[UrlAliasGateway::INCR_TABLE] ?? [], 'id'));

        $connection = $this->storage->getConnection();
        $connection->beginTransaction();
        try {
            foreach ($documents as $collection => $rows) {
                foreach (array_chunk($rows, self::ROWS_AT_ONCE) as $part) {
                    $connection->insertMany($collection, $part);
                }
            }
            $connection->commit();
        } catch (Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
    }

    public function importBinaries(): void {}

    /**
     * @param array<string, array<int, array<string, mixed>>> $data rows by table
     *
     * @return array<string, array<int, array<string, mixed>>> documents by collection
     */
    private function getStartData(array $data): array
    {
        $documents = [];
        foreach ($data as $table => $rows) {
            // This table only counts, which a counter does on MongoDB
            if ($table === UrlAliasGateway::INCR_TABLE) {
                continue;
            }
            $collection = $this->storage->getCollection($table);
            if (!$this->definitions->has($collection)) {
                throw new LogicException(sprintf('The start data has the table "%s", which MongoDB does not know', $table));
            }
            $documents[$collection] = array_map(
                fn (array $row): array => $this->storage->toDocument($table, $row) + $this->definitions->getDefaults($collection),
                $rows
            );
        }

        return $documents;
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $documents
     * @param int[] $urlAliasIds the ids the SQL databases count in a table of their own
     */
    private function raiseCounters(
        array $documents,
        array $urlAliasIds
    ): void {
        foreach ($documents as $collection => $rows) {
            $field = $this->definitions->getCounterField($collection);
            if ($field !== null && $rows !== []) {
                $ids = array_map('intval', array_column($rows, $field));
                $this->idGenerator->notice($collection, $field, max([0, ...$ids]));
            }
        }
        $this->idGenerator->notice(
            $this->storage->getCollection(UrlAliasGateway::TABLE),
            'id',
            max([0, ...array_map('intval', $urlAliasIds)])
        );
    }
}
