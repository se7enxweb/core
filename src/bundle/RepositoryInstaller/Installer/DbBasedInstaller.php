<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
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
     * On PostgreSQL, move every sequence that feeds a column past the largest value of that
     * column. The data files insert rows with their ids, which leaves the sequences at their
     * start, so the first row the repository creates afterwards would reuse an existing id.
     * Other platforms continue their auto increment counters from the inserted rows.
     */
    protected function resetPostgreSqlSequences(): void
    {
        if (!$this->db->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return;
        }

        $sequences = $this->db->fetchAllAssociative(
            "SELECT seq.relname AS sequence_name, tab.relname AS table_name, attr.attname AS column_name
               FROM pg_class seq
               JOIN pg_depend dep ON dep.objid = seq.oid AND dep.deptype IN ('a', 'i')
               JOIN pg_class tab ON tab.oid = dep.refobjid
               JOIN pg_attribute attr ON attr.attrelid = tab.oid AND attr.attnum = dep.refobjsubid
               JOIN pg_namespace ns ON ns.oid = seq.relnamespace
              WHERE seq.relkind = 'S' AND ns.nspname = current_schema()"
        );

        foreach ($sequences as $sequence) {
            $this->db->executeStatement(sprintf(
                'SELECT setval(%s, COALESCE((SELECT MAX(%s) FROM %s), 0) + 1, false)',
                $this->db->quote($sequence['sequence_name']),
                $this->db->quoteIdentifier($sequence['column_name']),
                $this->db->quoteIdentifier($sequence['table_name'])
            ));
        }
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
        $platform = $this->db->getDatabasePlatform();
        if ($platform instanceof SqlitePlatform) {
            $databasePlatform = 'sqlite';
        } elseif ($platform instanceof PostgreSQLPlatform) {
            $databasePlatform = 'postgresql';
        } else {
            $databasePlatform = 'mysql';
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
}
