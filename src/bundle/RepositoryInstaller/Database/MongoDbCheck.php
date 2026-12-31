<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

use Doctrine\DBAL\Connection as DoctrineConnection;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use Ibexa\DoctrineSchema\MongoDb\StructureVersion;
use Throwable;

/**
 * Looks at a MongoDB database, which has collections with the names of Exponential and no tables.
 */
final readonly class MongoDbCheck implements DatabaseCheck
{
    private const string OLDEST_VERSION = '5.0';
    private const string CONTENT_COLLECTION = 'ezcontentobject';

    /** Installed when Exponential is a part of the project */
    private const string LEGACY_BRIDGE = 'eZ\\Bundle\\EzPublishLegacyBundle\\EzPublishLegacyBundle';

    /** Exponential connects with it, the platform with the PHP extension alone */
    private const string LIBRARY_OF_EXPONENTIAL = 'MongoDB\\Client';

    /** What the platform does, as MongoDB names it in the rights of a user */
    private const array ACTIONS = [
        'find',
        'insert',
        'update',
        'remove',
        'createCollection',
        'createIndex',
        'listCollections',
        'listIndexes',
    ];

    private bool $lacksLibraryOfExponential;

    public function __construct(
        private DoctrineConnection $connection,
        private ConnectionProvider $connections,
        private CollectionDefinitions $definitions,
        ?bool $lacksLibraryOfExponential = null
    ) {
        $this->lacksLibraryOfExponential = $lacksLibraryOfExponential
            ?? (class_exists(self::LEGACY_BRIDGE) && !class_exists(self::LIBRARY_OF_EXPONENTIAL));
    }

    public function supports(): bool
    {
        return ConnectionProvider::isMongoDb($this->connection);
    }

    public function getDatabase(): DatabaseDescription
    {
        try {
            $version = extension_loaded('mongodb') ? $this->getConnection()->getServerVersion() : null;
        } catch (Throwable) {
            $version = null;
        }

        return new DatabaseDescription('MongoDB', $version === '' ? null : $version, SupportLevel::TestVersion);
    }

    public function check(CheckPurpose $purpose): iterable
    {
        if (!extension_loaded('mongodb')) {
            yield CheckResult::error(
                'php extension',
                'PHP does not have the extension mongodb.',
                sprintf('Install and enable it for the command line and for the web server, both with PHP %s.', PHP_VERSION)
            );

            return;
        }
        yield CheckResult::ok(
            'php extension',
            sprintf('PHP %s has mongodb %s.', PHP_VERSION, (string)phpversion('mongodb'))
        );
        if ($this->lacksLibraryOfExponential) {
            yield CheckResult::warning(
                'exponential library',
                'Exponential needs the PHP library mongodb/mongodb to use this database. The platform works without it.',
                'Install it with: composer require mongodb/mongodb'
            );
        }

        try {
            $connection = $this->getConnection();
            $version = $connection->getServerVersion();
        } catch (Throwable $e) {
            yield CheckResult::error(
                'connection',
                'No connection to the MongoDB database: ' . $this->clean($e->getMessage()),
                'Check DATABASE_URL, and that the server runs and accepts connections from here.'
            );

            return;
        }
        yield CheckResult::ok(
            'connection',
            sprintf('Connected to the MongoDB database "%s".', $connection->getDatabase())
        );
        yield CheckResult::warning(
            'level',
            sprintf('MongoDB %s: the platform is a test version on this database.', $version),
            'Do not use it for a public site yet.'
        );
        if (version_compare($version, self::OLDEST_VERSION, '<')) {
            yield CheckResult::error(
                'version',
                sprintf('MongoDB %s is older than %s.', $version, self::OLDEST_VERSION),
                'Update the database server.'
            );
        }

        yield from $this->guard('transactions', fn (): iterable => $this->checkTransactions($connection));
        yield from $this->guard('rights', fn (): iterable => $this->checkRights($connection));
        yield from $this->guard('schema', fn (): iterable => $this->checkSchema($connection, $purpose));
    }

    /**
     * @return iterable<CheckResult>
     */
    private function checkTransactions(Connection $connection): iterable
    {
        if (!$connection->supportsTransactions()) {
            yield CheckResult::error(
                'transactions',
                'The MongoDB server is not part of a replica set. Saving content needs transactions, which need one.',
                'Make the server a replica set. A single member is enough.'
            );

            return;
        }

        $limit = $connection->getTransactionTimeLimit();
        yield CheckResult::ok('transactions', $limit === null
            ? 'The server has transactions. This user may not read how long one can take; without another setting it is 60 seconds.'
            : sprintf('The server has transactions. One can take %d seconds (transactionLifetimeLimitSeconds).', $limit));
    }

    /**
     * @return iterable<CheckResult>
     */
    private function checkRights(Connection $connection): iterable
    {
        $status = $connection->runOutsideTransaction(['connectionStatus' => 1, 'showPrivileges' => true])[0]['authInfo'] ?? [];
        if (($status['authenticatedUsers'] ?? []) === []) {
            yield CheckResult::ok('rights', 'The connection names no user, and the server accepts it.');

            return;
        }

        $actions = [];
        foreach ($status['authenticatedUserPrivileges'] ?? [] as $privilege) {
            if ($this->isForDatabase($privilege['resource'] ?? [], $connection->getDatabase())) {
                array_push($actions, ...($privilege['actions'] ?? []));
            }
        }
        $missing = in_array('anyAction', $actions, true) ? [] : array_values(array_diff(self::ACTIONS, $actions));
        // Rights for single collections are possible, too, so this is no proof
        yield $missing === []
            ? CheckResult::ok('rights', 'The user can read and write, and create collections and indexes.')
            : CheckResult::warning(
                'rights',
                sprintf('The user lacks %d rights for the whole database.', count($missing)),
                'Give the user the role "readWrite" for this database.',
                $missing
            );
    }

    /**
     * @param array<string, mixed> $resource
     */
    private function isForDatabase(
        array $resource,
        string $database
    ): bool {
        return !empty($resource['anyResource'])
            || (isset($resource['db'], $resource['collection'])
                && $resource['collection'] === ''
                && in_array($resource['db'], ['', $database], true));
    }

    /**
     * @return iterable<CheckResult>
     */
    private function checkSchema(
        Connection $connection,
        CheckPurpose $purpose
    ): iterable {
        $version = (new StructureVersion($connection))->get();
        if ($version !== null && $version > StructureVersion::CURRENT) {
            yield CheckResult::error(
                'schema',
                sprintf('A newer release changed this database: its structure is %d, this release knows %d.', $version, StructureVersion::CURRENT),
                'Use the newer release.'
            );

            return;
        }

        $collections = $connection->listCollections();
        if ($purpose === CheckPurpose::Use) {
            yield $this->checkCollections($collections);
        } elseif (in_array(self::CONTENT_COLLECTION, $collections, true)) {
            $number = $connection->count(self::CONTENT_COLLECTION);
            yield CheckResult::ok('content', $number === 0
                ? 'The database has no content yet.'
                : sprintf('The database has %d content items. The installer keeps them, and adds only what is missing.', $number));
        }

        $stricterIndexes = (new SchemaInstaller($connection, $this->definitions))->findStricterIndexes();
        if ($stricterIndexes !== []) {
            yield CheckResult::warning(
                'indexes',
                sprintf(
                    '%d indexes made by an earlier version of Exponential refuse content the platform can save.',
                    count($stricterIndexes)
                ),
                'Correct them in the Exponential installation, in one of two ways: run the step '
                . '"6.0.15-mongodb-corrections" of its command exp:upgrade, or run its script '
                . 'bin/mongodb/create_indexes.js with mongosh.',
                array_values($stricterIndexes)
            );
        }
    }

    /**
     * @param string[] $collections
     */
    private function checkCollections(array $collections): CheckResult
    {
        if (!in_array(self::CONTENT_COLLECTION, $collections, true)) {
            return CheckResult::error('schema', 'The database has no content of the platform.', 'Run exponential:install.');
        }

        $missing = array_values(array_diff($this->definitions->getNames(), $collections));

        return $missing === []
            ? CheckResult::ok('schema', 'The database has every collection of the platform.')
            : CheckResult::error(
                'schema',
                sprintf('%d collections are missing.', count($missing)),
                'Run exponential:install: in a database with content it only adds what is missing.',
                $missing
            );
    }

    private function getConnection(): Connection
    {
        return $this->connections->getConnection($this->connection);
    }

    /**
     * A question the server does not answer is no reason to stop, and no proof of a fault either.
     *
     * @param callable(): iterable<CheckResult> $check
     *
     * @return iterable<CheckResult>
     */
    private function guard(
        string $name,
        callable $check
    ): iterable {
        try {
            foreach ($check() as $result) {
                yield $result;
            }
        } catch (Throwable $e) {
            yield CheckResult::warning($name, 'This could not be looked at: ' . $this->clean($e->getMessage()));
        }
    }

    /**
     * The driver can repeat a part of the address, which can hold a password.
     */
    private function clean(string $message): string
    {
        return (string)preg_replace(['#mongodb(\+srv)?://\S+#i', '#[^\s\'"/@]+:[^\s\'"/@]+@#'], ['mongodb://***', '***@'], $message);
    }
}
