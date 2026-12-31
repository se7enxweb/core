<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Contracts\DoctrineSchema\Exception\UnsupportedDatabaseException;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

class DbBasedInstaller
{
    /** @var Connection */
    protected $db;

    /** @var OutputInterface */
    protected $output;

    /** @var string */
    protected $baseDataDir;

    public function __construct(Connection $db)
    {
        $this->db = $db;
        // parametrized so other installer implementations can override this
        $this->baseDataDir = __DIR__ . '/../../../../data';
    }

    /**
     * @param OutputInterface $output
     */
    public function setOutput($output)
    {
        $this->output = $output;
    }

    /**
     * Copy and override configuration file.
     *
     * @param string $source
     * @param string $target
     */
    protected function copyConfigurationFile(
        $source,
        $target
    ) {
        $fs = new Filesystem();
        $fs->copy($source, $target, true);

        if (!$this->output->isQuiet()) {
            $this->output->writeln("Copied $source to $target");
        }
    }

    /**
     * Moves the counters for new ids past the largest id of each table, on the databases that need it, such
     * as PostgreSQL. The data files insert rows with their ids, which leaves a sequence at its start, so the
     * first row the repository creates afterwards would reuse an existing id.
     * Other databases, such as MySQL and SQLite, continue their counters from the inserted rows.
     */
    protected function resetPostgreSqlSequences(): void
    {
        DatabaseCapabilitiesResolver::resolve($this->db->getDatabasePlatform())->resetIdCounters($this->db);
    }

    protected function runQueriesFromFile($file)
    {
        $queries = array_filter(preg_split('(;\\s*$)m', file_get_contents($file)));

        if (!$this->output->isQuiet()) {
            $this->output->writeln(
                sprintf(
                    '<info>Executing %d queries from <comment>%s</comment> on database <comment>%s</comment></info>',
                    count($queries),
                    $file,
                    $this->db->getDatabase()
                )
            );
        }

        foreach ($queries as $query) {
            $this->db->executeStatement($query);
        }
    }

    /**
     * Get DBMS-specific SQL data file path.
     *
     * @param string $relativeFilePath SQL file path relative to {baseDir}/{dbms} directory
     *
     * @return string absolute existing file path
     *
     * @throws \Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException
     * @throws Exception
     *
     * @since 6.13
     */
    final protected function getKernelSQLFileForDBMS($relativeFilePath)
    {
        try {
            $databasePlatform = DatabaseCapabilitiesResolver::resolve($this->db->getDatabasePlatform())->getName()->value;
        } catch (UnsupportedDatabaseException $e) {
            throw new InvalidArgumentException('platform', $e->getMessage(), $e);
        }
        $filePath = "{$this->baseDataDir}/{$databasePlatform}/{$relativeFilePath}";

        if (!is_readable($filePath)) {
            throw new InvalidArgumentException(
                '$relativeFilePath',
                sprintf(
                    'DBMS-specific file for %s database platform does not exist or is not readable: %s',
                    $databasePlatform,
                    $filePath
                )
            );
        }

        // apply realpath for more user-friendly Console output
        return realpath($filePath);
    }

    /**
     * The names of all tables in lower case, also of those the project hides from Doctrine with
     * doctrine.dbal.schema_filter. The filter is there again afterwards.
     *
     * @return list<string>
     */
    protected function listAllTableNames(): array
    {
        $configuration = $this->db->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static fn (): bool => true);

        try {
            return array_values(array_map('strtolower', $this->db->createSchemaManager()->listTableNames()));
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }
}
