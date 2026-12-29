<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Ibexa\Core\Persistence\Legacy\Content\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use Ibexa\DoctrineSchema\MongoDb\StructureVersion;
use RuntimeException;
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
    public const string NOTICE = 'MongoDB storage is a test version. Layouts and tags are not available on it yet. '
        . 'It is meant for sites with up to about 50,000 content items; for larger sites, use Solr or Elasticsearch '
        . 'for search. Saving content needs a MongoDB replica set.';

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
        $messages = (new SchemaInstaller($connection, $this->definitions))->install();
        if ($messages !== []) {
            throw new RuntimeException(implode(PHP_EOL, $messages));
        }
        $structureVersion->markIfMissing();
        $this->output?->writeln(sprintf(
            '<info>Created the collections and indexes in database <comment>%s</comment></info>',
            $connection->getDatabase()
        ));
    }

    public function importData(): void
    {
        if ($this->storage->count(Gateway::CONTENT_ITEM_TABLE) > 0) {
            $this->output?->writeln('<info>The database has content already, so no start data is added.</info>');

            return;
        }

        $documents = $this->getStartData();
        $connection = $this->storage->getConnection();
        $connection->beginTransaction();
        try {
            foreach ($documents as $collection => $rows) {
                $connection->insertMany($collection, $rows);
            }
            $connection->commit();
        } catch (Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
        $this->raiseCounters($documents);
    }

    public function importBinaries(): void {}

    /**
     * @return array<string, array<int, array<string, mixed>>> documents by collection
     */
    private function getStartData(): array
    {
        $documents = [];
        foreach (Yaml::parseFile(self::DATA_FILE) as $table => $rows) {
            $collection = $this->storage->getCollection($table);
            // The table with the counter of the URL aliases has no collection
            if ($this->definitions->has($collection)) {
                $documents[$collection] = array_map(
                    fn (array $row): array => $this->storage->toDocument($table, $row),
                    $rows
                );
            }
        }

        return $documents;
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $documents
     */
    private function raiseCounters(array $documents): void
    {
        foreach ($documents as $collection => $rows) {
            $field = $this->definitions->getCounterField($collection);
            if ($field !== null && $rows !== []) {
                $ids = array_map('intval', array_column($rows, $field));
                $this->idGenerator->notice($collection, $field, max([0, ...$ids]));
            }
        }
    }
}
