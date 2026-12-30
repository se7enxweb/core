<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Doctrine\DBAL\Connection as SqlConnection;
use Ibexa\Core\FieldType\FieldTypeAliasRegistry;
use Ibexa\Core\FieldType\FieldTypeAliasResolver;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway as ExtraLanguageGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway as ContentTypeGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use RuntimeException;

/**
 * The database in the environment variable MONGODB_URL. It is emptied and gets the rows of an SQL database.
 */
final class MongoDbDatabase
{
    /** Tables that only the Platform has; they keep their names. */
    private const array OWN_TABLES = ['ibexa_setting', 'ibexa_token', 'ibexa_token_type'];

    private static bool $isInstalled = false;

    public static function getUrl(): ?string
    {
        $url = getenv('MONGODB_URL');

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * Gives the SQL database what one of Exponential has and the schema of the Platform has not: the stored names of the
     * field types, and the columns that say who moved something to the trash.
     */
    public static function useSchemaOfExponential(SqlConnection $sql): void
    {
        foreach ((new ExponentialNames())->getFieldTypes() as $identifier => $storedIdentifier) {
            foreach ([ContentTypeGateway::FIELD_DEFINITION_TABLE, ContentGateway::CONTENT_FIELD_TABLE] as $table) {
                $sql->update(
                    $table,
                    ['data_type_string' => $storedIdentifier],
                    ['data_type_string' => $identifier]
                );
            }
        }
        foreach (['trashed_by INTEGER DEFAULT 0 NOT NULL', "trashed_via VARCHAR(100) DEFAULT '' NOT NULL"] as $column) {
            $sql->executeStatement(sprintf('ALTER TABLE %s ADD %s', LocationGateway::TRASH_TABLE, $column));
        }
    }

    /**
     * Knows the stored names of all field types, as the one of an installation does.
     */
    public static function createFieldTypeAliasResolver(): FieldTypeAliasResolver
    {
        $registry = new FieldTypeAliasRegistry();
        foreach ((new ExponentialNames())->getFieldTypes() as $identifier => $storedIdentifier) {
            $registry->register($storedIdentifier, $identifier);
        }

        return new FieldTypeAliasResolver($registry);
    }

    /**
     * The same database over a connection of its own, as another program has it.
     */
    public static function openAgain(): Storage
    {
        $url = self::getUrl() ?? throw new RuntimeException('MONGODB_URL names no server');
        // Without a difference in the address, the driver would use the same connection
        $connection = new Connection(ConnectionSettings::fromUrl(
            $url . (str_contains($url, '?') ? '&' : '?') . 'appName=another-program'
        ));

        return new Storage(
            $connection,
            new CollectionDefinitions(),
            new IdGenerator($connection),
            new ExponentialNames()
        );
    }

    public static function fill(SqlConnection $sql): Storage
    {
        $url = self::getUrl() ?? throw new RuntimeException('MONGODB_URL names no server');
        $connection = new Connection(ConnectionSettings::fromUrl($url));
        $definitions = new CollectionDefinitions();
        if (!self::$isInstalled) {
            $connection->runOutsideTransaction(['dropDatabase' => 1]);
            $messages = (new SchemaInstaller($connection, $definitions))->install();
            if ($messages !== []) {
                throw new RuntimeException(implode("\n", $messages));
            }
            self::$isInstalled = true;
        }
        $names = new ExponentialNames();
        $idGenerator = new IdGenerator($connection);
        $storage = new Storage($connection, $definitions, $idGenerator, $names);

        $connection->delete('ezsequence', []);
        $sameNames = [...self::OWN_TABLES, ...ExtraLanguageGateway::TABLES];
        foreach ($names->getTables() + array_combine($sameNames, $sameNames) as $table => $collection) {
            if (!$definitions->has($collection)) {
                continue;
            }
            $connection->delete($collection, []);
            $connection->insertMany($collection, array_map(
                static fn (array $row): array => $storage->toDocument($table, $row),
                $sql->fetchAllAssociative('SELECT * FROM ' . $table)
            ));
        }

        // The addresses are counted in a table of their own, which can be ahead of the highest id
        $idGenerator->notice(
            $names->getStoredTable(UrlAliasGateway::TABLE),
            'id',
            (int)$sql->fetchOne('SELECT MAX(id) FROM ' . UrlAliasGateway::INCR_TABLE)
        );

        return $storage;
    }
}
