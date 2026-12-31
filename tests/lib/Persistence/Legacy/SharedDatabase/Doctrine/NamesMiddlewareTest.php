<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesConnection;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesDriver;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesResult;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesSchemaManager;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesSchemaManagerFactory;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesStatement;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(NamesMiddleware::class)]
#[CoversClass(NamesDriver::class)]
#[CoversClass(NamesConnection::class)]
#[CoversClass(NamesStatement::class)]
#[CoversClass(NamesResult::class)]
#[CoversClass(NamesSchemaManager::class)]
#[CoversClass(NamesSchemaManagerFactory::class)]
final class NamesMiddlewareTest extends TestCase
{
    private RecordingMiddleware $driver;

    private Connection $connection;

    protected function setUp(): void
    {
        $names = new ExponentialNames();
        $this->driver = new RecordingMiddleware();
        $configuration = new Configuration();
        // The order of the container: the driver of the database first, the names last
        $configuration->setMiddlewares([$this->driver, new NamesMiddleware($names)]);
        $configuration->setSchemaManagerFactory(
            new NamesSchemaManagerFactory(new DefaultSchemaManagerFactory(), $names)
        );
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        foreach ($this->createSchema()->toSql($this->connection->getDatabasePlatform()) as $statement) {
            $this->connection->executeStatement($statement);
        }
    }

    public function testCreatesTheTablesOfExponential(): void
    {
        self::assertSame(
            ['acme', 'ezcontentclass', 'ezcontentobject'],
            $this->connection->fetchFirstColumn(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite%' ORDER BY name"
            )
        );
        self::assertSame(
            ['id', 'version', 'identifier'],
            $this->connection->fetchFirstColumn("SELECT name FROM pragma_table_info('ezcontentclass')")
        );
    }

    public function testTheDriverOfTheDatabaseGetsTheNamesThatExist(): void
    {
        $this->driver->statements = [];

        $this->connection->insert('ibexa_content', ['content_type_id' => 3, 'name' => 'ibexa_user']);
        $this->connection->executeStatement('UPDATE ibexa_content SET content_type_id = 4');
        $this->connection->fetchAllAssociative('SELECT content_type_id FROM ibexa_content');

        self::assertSame(
            [
                'INSERT INTO ezcontentobject (contentclass_id, name) VALUES (?, ?)',
                'UPDATE ezcontentobject SET contentclass_id = 4',
                'SELECT contentclass_id AS content_type_id FROM ezcontentobject',
            ],
            $this->driver->statements
        );
    }

    public function testReadsAndWrites(): void
    {
        // The name of a table as a value stays what it is
        $this->connection->insert('ibexa_content', ['content_type_id' => 3, 'name' => 'ibexa_user']);
        self::assertSame(1, (int)$this->connection->lastInsertId());
        $this->connection->insert('ibexa_content_type', ['id' => 3, 'status' => 1, 'identifier' => 'article']);

        $row = ['id' => 1, 'content_type_id' => 3, 'name' => 'ibexa_user'];
        $prepared = $this->connection->prepare('SELECT * FROM ibexa_content WHERE name = :name');
        $prepared->bindValue('name', 'ibexa_user');

        self::assertSame($row, $prepared->executeQuery()->fetchAssociative());
        self::assertSame([$row], $this->connection->fetchAllAssociative('SELECT * FROM ibexa_content'));
        self::assertSame([[1, 3, 'ibexa_user']], $this->connection->fetchAllNumeric('SELECT * FROM ibexa_content'));
        self::assertSame(
            'content_type_id',
            $this->connection->executeQuery('SELECT * FROM ibexa_content')->getColumnName(1)
        );
        self::assertSame(
            ['name' => 'ibexa_user', 'type_status' => 1],
            $this->connection->createQueryBuilder()
                ->select('c.name', 't.status AS type_status')
                ->from('ibexa_content', 'c')
                ->innerJoin('c', 'ibexa_content_type', 't', 't.id = c.content_type_id AND t.status = :status')
                ->setParameter('status', 1)
                ->executeQuery()
                ->fetchAssociative()
        );
        // What asks for the names of Exponential gets them
        self::assertSame(3, $this->connection->fetchOne('SELECT contentclass_id FROM ezcontentobject'));
    }

    public function testDoctrineSeesTheTablesOfThePlatform(): void
    {
        $schemaManager = $this->connection->createSchemaManager();

        self::assertTrue($schemaManager->tableExists('ibexa_content'));
        self::assertFalse($schemaManager->tableExists('ezcontentobject'));
        $names = array_map(static fn ($name): string => $name->toString(), $schemaManager->introspectTableNames());
        sort($names);
        self::assertSame(['acme', 'ibexa_content', 'ibexa_content_type'], array_map(self::unquote(...), $names));

        $table = $schemaManager->introspectTableByUnquotedName('ibexa_content_type');
        self::assertTrue($table->hasColumn('status'));
        self::assertFalse($table->hasColumn('version'));
        self::assertSame(
            ['id', 'status'],
            array_map(
                static fn ($name): string => self::unquote($name->toString()),
                $table->getPrimaryKeyConstraint()?->getColumnNames() ?? []
            )
        );
    }

    /**
     * Exponential calls the column "filesize" on SQL Server and Oracle.
     */
    public function testDoctrineSeesTheColumnThatHasAnotherNameOnTheDatabase(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE ezdfsfile (name_hash VARCHAR(34) PRIMARY KEY, filesize BIGINT)');
        foreach ([new SQLServerPlatform(), new OraclePlatform()] as $platform) {
            $manager = new NamesSchemaManager($connection, $platform, $connection->createSchemaManager(), new ExponentialNames());

            $table = $manager->introspectTableByUnquotedName('ibexa_dfs_file');

            self::assertTrue($table->hasColumn('size'));
            self::assertFalse($table->hasColumn('filesize'));
        }
    }

    public function testTheSchemaOfThePlatformNeedsNoChange(): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        $difference = $schemaManager->createComparator()->compareSchemas(
            $schemaManager->introspectSchema(),
            $this->createSchema()
        );

        self::assertSame([], $this->connection->getDatabasePlatform()->getAlterSchemaSQL($difference));
    }

    public function testTheFilterOfTheProjectChoosesNamesOfThePlatform(): void
    {
        $filter = static fn (string $name): bool => str_starts_with(self::unquote($name), 'ibexa_');
        $this->connection->getConfiguration()->setSchemaAssetsFilter($filter);
        $schemaManager = $this->connection->createSchemaManager();

        self::assertTrue($schemaManager->tableExists('ibexa_content'));
        self::assertFalse($schemaManager->tableExists('acme'));
        self::assertSame($filter, $this->connection->getConfiguration()->getSchemaAssetsFilter());
    }

    public function testEntitiesOfOtherBundles(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__], true);
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager($this->connection, $configuration);
        $entity = new Entity();
        $entity->contentTypeId = 7;
        $entity->name = 'status';
        $entityManager->persist($entity);
        $entityManager->flush();
        $entityManager->clear();

        self::assertSame(7, $this->connection->fetchOne('SELECT contentclass_id FROM ezcontentobject'));
        self::assertSame(7, $entityManager->find(Entity::class, $entity->id)?->contentTypeId);
        $found = $entityManager->createQuery(
            'SELECT e FROM ' . Entity::class . ' e WHERE e.contentTypeId IN (:types) ORDER BY e.contentTypeId'
        )->setParameter('types', [6, 7])->getResult();
        self::assertCount(1, $found);

        $update = (new SchemaTool($entityManager))->getUpdateSchemaSql(
            [$entityManager->getClassMetadata(Entity::class)]
        );
        self::assertSame([], array_values(array_filter(
            $update,
            static fn (string $sql): bool => str_contains($sql, 'CREATE TABLE ibexa_content ')
        )));
    }

    /**
     * As "doctrine:database:drop" does it, also for a file that does not exist.
     */
    public function testDropsTheDatabaseFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'names');
        self::assertIsString($file);

        $schemaManager = $this->connection->createSchemaManager();
        $schemaManager->dropDatabase($file);
        self::assertFileDoesNotExist($file);

        $schemaManager->dropDatabase($file);
        self::assertFileDoesNotExist($file);
    }

    /**
     * A connection with read replicas opens several connections with the same driver.
     */
    public function testReplicaAndPrimaryHaveTheNames(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'names');
        self::assertIsString($file);

        try {
            $plain = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
            $plain->executeStatement('CREATE TABLE ezcontentobject (id INTEGER, contentclass_id INTEGER)');
            $plain->close();

            $connection = DriverManager::getConnection(
                [
                    'wrapperClass' => PrimaryReadReplicaConnection::class,
                    'driver' => 'pdo_sqlite',
                    'primary' => ['path' => $file],
                    'replica' => [['path' => $file]],
                ],
                $this->connection->getConfiguration()
            );
            self::assertInstanceOf(PrimaryReadReplicaConnection::class, $connection);

            self::assertSame([], $connection->fetchAllAssociative('SELECT content_type_id FROM ibexa_content'));
            self::assertFalse($connection->isConnectedToPrimary());

            $connection->insert('ibexa_content', ['id' => 1, 'content_type_id' => 16]);
            self::assertTrue($connection->isConnectedToPrimary());
            self::assertEquals(
                [['content_type_id' => 16]],
                $connection->fetchAllAssociative('SELECT content_type_id FROM ibexa_content')
            );
            $connection->close();
        } finally {
            unlink($file);
        }
    }

    public function testIsUsedBy(): void
    {
        self::assertTrue(NamesMiddleware::isUsedBy($this->connection));
        self::assertFalse(
            NamesMiddleware::isUsedBy(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]))
        );
    }

    private function createSchema(): Schema
    {
        $schema = new Schema();
        $type = $schema->createTable('ibexa_content_type');
        $type->addColumn('id', 'integer');
        $type->addColumn('status', 'integer');
        $type->addColumn('identifier', 'string', ['length' => 50]);
        $type->setPrimaryKey(['id', 'status']);
        $type->addIndex(['status'], 'ibexa_content_type_status');

        $content = $schema->createTable('ibexa_content');
        $content->addColumn('id', 'integer', ['autoincrement' => true]);
        $content->addColumn('content_type_id', 'integer');
        $content->addColumn('name', 'string', ['length' => 255]);
        $content->setPrimaryKey(['id']);

        $other = $schema->createTable('acme');
        $other->addColumn('type_id', 'integer');
        $other->addColumn('status', 'integer');
        $other->addForeignKeyConstraint(
            'ibexa_content_type',
            ['type_id', 'status'],
            ['id', 'status'],
            [],
            'acme_type_fk'
        );

        return $schema;
    }

    private static function unquote(string $name): string
    {
        return trim($name, '"');
    }
}
