<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Ibexa\Contracts\DoctrineSchema\Database\DatabasePlatformResolver;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

class DbBasedInstaller
{
    /** @var Connection */
    protected $db;

    /** @var OutputInterface */
    protected $output;

    public function __construct(Connection $db)
    {
        $this->db = $db;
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
     * Lower-case names of every table in the database.
     *
     * The schema assets filter of the connection is switched off while the tables are listed. A
     * project may hide tables from Doctrine with it (doctrine.dbal.schema_filter; the Exponential
     * Platform Nexus project hides nglayouts_*, which Exponential Layouts manages with its own
     * migrations), and the schema manager then reports those tables as missing. An installer has
     * to see every table it creates, drops or empties, whatever the project filters.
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

    /**
     * Whether the table exists, whatever the schema assets filter of the connection hides
     * ({@see listAllTableNames()}).
     */
    protected function tableExists(string $table): bool
    {
        return in_array(strtolower($table), $this->listAllTableNames(), true);
    }

    protected function getDBMSDataDirectoryName(): string
    {
        $platform = $this->db->getDatabasePlatform();
        $name = DatabasePlatformResolver::resolveName($platform);
        if ($name === null) {
            throw new InvalidArgumentException(
                'platform',
                sprintf('Unsupported database platform: %s', $platform::class)
            );
        }

        return $name->value;
    }
}
