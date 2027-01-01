<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\MongoDb;

use Ibexa\Bundle\RepositoryInstaller\Installer\MongoDbInstaller;
use Ibexa\Bundle\RepositoryInstaller\Installer\MongoDbMediaInstaller;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\ContentTypeService;
use Ibexa\Contracts\Core\Repository\LocationService;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\SearchService;
use Ibexa\Contracts\Core\Repository\URLAliasService;
use Ibexa\Contracts\Core\Repository\UserService;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Installs a site on an empty MongoDB database with the command an administrator uses, and works with it.
 *
 * The database in DATABASE_URL is emptied.
 */
#[CoversClass(MongoDbInstaller::class)]
#[CoversClass(MongoDbMediaInstaller::class)]
#[RunTestsInSeparateProcesses]
final class InstallationTest extends IbexaKernelTestCase
{
    /** The first item of the start data has the id 1, the last one 51 */
    private const int HIGHEST_CONTENT_ID = 51;

    /** Counter => highest id in the start data */
    private const array COUNTERS = ['ezcontentobject.id' => 51, 'ezcontentobject_tree.node_id' => 53];

    private Connection $connection;

    private string $projectDir;

    protected static ?string $class;

    protected static function getKernelClass(): string
    {
        return InstallationKernel::class;
    }

    protected function setUp(): void
    {
        $url = (string)getenv('DATABASE_URL');
        if (!str_starts_with($url, 'mongodb')) {
            self::markTestSkipped('DATABASE_URL is not the address of a MongoDB');
        }
        $this->connection = new Connection(ConnectionSettings::fromUrl($url));
        $this->connection->runOutsideTransaction(['dropDatabase' => 1]);

        $this->projectDir = sys_get_temp_dir() . '/' . uniqid('mongodb-project', true);
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->projectDir . '/public');
        $filesystem->dumpFile(
            $this->projectDir . '/bin/console',
            sprintf('<?php require %s;', var_export(__DIR__ . '/console.php', true))
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->projectDir)) {
            (new Filesystem())->remove($this->projectDir);
        }
        parent::tearDown();
    }

    public function testAnEmptyDatabaseBecomesASite(): void
    {
        $output = $this->install();
        self::assertStringContainsString('Created the collections and indexes', $output);
        self::assertStringNotContainsString('earlier version of Exponential', $output);
        foreach (self::COUNTERS as $counter => $highestId) {
            self::assertGreaterThanOrEqual(
                $highestId,
                $this->connection->findOne('ezsequence', ['_id' => $counter])['seq'] ?? null,
                $counter
            );
        }

        self::bootKernel();
        // The installation has built the search index
        self::assertGreaterThan(0, $this->countFound('Administrator'));
        $this->signIn();
        $contentId = $this->publishFolder('First Aardvark');
        self::assertGreaterThan(self::HIGHEST_CONTENT_ID, $contentId);
        self::ensureKernelShutdown();

        // Another request, with nothing left in memory
        self::bootKernel();
        $location = self::getServiceByClassName(LocationService::class)->loadLocation(
            (int)self::getServiceByClassName(URLAliasService::class)->lookup('/First-Aardvark')->destination
        );
        self::assertSame($contentId, $location->contentId);
        self::assertSame('First Aardvark', $location->getContent()->getName());
        self::assertSame(1, $this->countFound('Aardvark'));
    }

    public function testASiteInUseStaysAsItIs(): void
    {
        $this->install();
        self::bootKernel();
        $this->signIn();
        $this->publishFolder('Kept Aardvark');
        self::ensureKernelShutdown();

        // What Exponential has and the Platform does not know
        $this->connection->insert('ezworkflow', ['id' => 1, 'name' => 'Of Exponential']);
        // An index as an earlier version of Exponential made it
        $this->connection->runOutsideTransaction(
            ['dropIndexes' => 'ezcontentobject', 'index' => $this->getRemoteIdIndex()]
        );
        $this->connection->runOutsideTransaction(['createIndexes' => 'ezcontentobject', 'indexes' => [
            ['key' => ['remote_id' => 1], 'name' => 'ezcontentobject_remote_id', 'unique' => true],
        ]]);
        $this->connection->runOutsideTransaction(['drop' => 'ibexa_token']);
        // A site of a version that could not save in more than 62 languages
        $note = ['name' => ExtraLanguagesGuard::PLATFORM_NAME];
        self::assertSame(1, $this->connection->delete('ezsite_data', $note));
        $before = $this->readDatabase();

        $output = $this->install();

        self::assertStringContainsString('has content already', $output);
        self::assertStringContainsString('accepts only one document without a value in "remote_id"', $output);
        self::assertStringContainsString('6.0.15-mongodb-corrections', $output);
        self::assertStringContainsString('bin/mongodb/create_indexes.js', $output);
        self::assertSame(
            ExtraLanguagesSupport::getEntry(),
            $this->connection->findOne('ezsite_data', $note)['value'] ?? null
        );
        $this->connection->delete('ezsite_data', $note);
        $after = $this->readDatabase();
        self::assertSame([], $after['ibexa_token']['documents'], 'The missing collection was added');
        unset($after['ibexa_token']);
        self::assertSame($before, $after);
    }

    public function testMediaSiteWithoutItsPackagesIsRefusedBeforeAnythingIsWritten(): void
    {
        $process = $this->runInstaller('exponential-media');

        self::assertNotSame(0, $process->getExitCode());
        self::assertStringContainsString(
            'needs versions of the packages for layouts, tags and field types that can use MongoDB',
            $this->normalize($process->getOutput() . $process->getErrorOutput())
        );
        self::assertSame([], $this->connection->listCollections());
    }

    public function testNothingIsAdopted(): void
    {
        $process = $this->runConsole('exponential:database:adopt');

        self::assertNotSame(0, $process->getExitCode());
        self::assertStringContainsString(
            'there is nothing to adopt',
            $this->normalize($process->getOutput() . $process->getErrorOutput())
        );
    }

    public function testCommandsForTablesAndMigrationsChangeNothing(): void
    {
        $this->install();
        $before = $this->readDatabase();

        $looks = [
            ['doctrine:migrations:status'],
            ['doctrine:migrations:list'],
            ['doctrine:migrations:migrate', '--dry-run'],
            ['ibexa:doctrine:migrations:status'],
            ['doctrine:schema:validate'],
            ['doctrine:schema:update', '--dump-sql'],
        ];
        $changes = [
            ['doctrine:migrations:migrate'],
            ['doctrine:migrations:diff'],
            ['ibexa:doctrine:migrations:migrate'],
            ['ibexa:doctrine:migrations:diff'],
            ['doctrine:schema:update', '--force'],
            ['doctrine:schema:drop', '--force'],
            ['doctrine:database:create'],
            ['doctrine:database:drop', '--force'],
            ['exponential:database:convert', '--apply', '--backup-exists'],
        ];
        foreach ([...$looks, ...$changes] as $command) {
            $process = $this->runConsole(...$command);
            $output = $this->normalize($process->getOutput() . $process->getErrorOutput());

            self::assertSame(in_array($command, $looks, true), $process->getExitCode() === 0, $command[0] . $output);
            self::assertSame(1, substr_count($output, 'stores its content in MongoDB (test version)'), $command[0] . $output);
            self::assertStringNotContainsString('Exception', $output);
        }

        self::assertSame($before, $this->readDatabase());
    }

    private function install(): string
    {
        $process = $this->runInstaller('exponential-oss');
        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        return $this->normalize($process->getOutput());
    }

    private function runInstaller(string $type): Process
    {
        return $this->runConsole('exponential:install', $type);
    }

    private function runConsole(string ...$arguments): Process
    {
        $process = new Process(
            [PHP_BINARY, 'bin/console', ...$arguments, '--no-interaction'],
            $this->projectDir,
            ['DATABASE_URL' => (string)getenv('DATABASE_URL')],
            null,
            300
        );
        $process->run();

        return $process;
    }

    /**
     * The console breaks long lines.
     */
    private function normalize(string $output): string
    {
        return (string)preg_replace('/\s+/', ' ', $output);
    }

    private function signIn(): void
    {
        $userService = self::getServiceByClassName(UserService::class);
        $user = $userService->loadUserByLogin('admin');
        self::assertFalse($userService->checkUserCredentials($user, 'wrong'));
        self::assertTrue($userService->checkUserCredentials($user, 'publish'));
        self::getServiceByClassName(PermissionResolver::class)->setCurrentUserReference($user);
    }

    private function publishFolder(string $name): int
    {
        $contentService = self::getServiceByClassName(ContentService::class);
        $struct = $contentService->newContentCreateStruct(
            self::getServiceByClassName(ContentTypeService::class)->loadContentTypeByIdentifier('folder'),
            'eng-GB'
        );
        $struct->setField('name', $name);
        $draft = $contentService->createContent(
            $struct,
            [self::getServiceByClassName(LocationService::class)->newLocationCreateStruct(2)]
        );

        return $contentService->publishVersion($draft->getVersionInfo())->id;
    }

    private function countFound(string $text): int
    {
        // Without the permissions of the visitor, who may not read users
        return self::getServiceByClassName(SearchService::class)->findContent(
            new Query(['query' => new Criterion\FullText($text)]),
            [],
            false
        )->totalCount ?? 0;
    }

    private function getRemoteIdIndex(): string
    {
        foreach ($this->connection->listIndexes('ezcontentobject') as $index) {
            if (array_keys($index['key']) === ['remote_id']) {
                return $index['name'];
            }
        }
        self::fail('The installer made no index for the remote ids');
    }

    /**
     * @return array<string, array{documents: string[], indexes: string[]}> by collection
     */
    private function readDatabase(): array
    {
        $database = [];
        foreach ($this->connection->listCollections() as $collection) {
            $documents = array_map(serialize(...), $this->connection->find($collection));
            $indexes = array_map(serialize(...), $this->connection->listIndexes($collection));
            sort($documents);
            sort($indexes);
            $database[$collection] = ['documents' => $documents, 'indexes' => $indexes];
        }

        return $database;
    }
}
