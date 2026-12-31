<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

/*
 * Prints what Storage::readAtOnce() costs on MongoDB: signing in, a page with permission checks and a search, each with
 * a cold and with a warm cache. DATABASE_URL names the database, WHICH IS OVERWRITTEN.
 *
 * Both ways are measured in the same run, in turns, each time in a new process. Only the ratio says something: the
 * server is on the same machine, and the time of one round trip depends on the network.
 */

use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\LocationQuery;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Ibexa\Contracts\Core\Test\Persistence\Fixture\YamlFixture;
use Ibexa\Core\Repository\Values\User\UserReference;
use Ibexa\Tests\Core\Repository\MongoDbImporter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

require_once __DIR__ . '/../../vendor/autoload.php';

// The configuration of the test kernel reads $_ENV, which PHP leaves empty by default
$_ENV += getenv();

const ROUNDS = 6;
const REQUESTS = 25;
const FOLDERS = 200;
const ADMIN_ID = 14;
const ANONYMOUS_ID = 10;
const ROOT_LOCATION_ID = 2;

/**
 * A cache that outlives the request, as on a site.
 */
final class MeasuringKernel extends IbexaTestKernel
{
    protected function loadConfiguration(LoaderInterface $loader): void
    {
        parent::loadConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $files = new Definition(FilesystemAdapter::class, ['', 0, '%kernel.cache_dir%/persistence']);
            $container->setDefinition('test.persistence_cache', new Definition(TagAwareAdapter::class, [$files]))
                ->setPublic(true);
            $container->loadFromExtension('ibexa', [
                'system' => ['default' => ['cache_service_name' => 'test.persistence_cache']],
            ]);
        });
    }

    public function getRepository(): Repository
    {
        return $this->getServiceOfClass(self::getAliasServiceId(Repository::class), Repository::class);
    }

    public function getPersistenceCache(): TagAwareAdapter
    {
        return $this->getServiceOfClass('test.persistence_cache', TagAwareAdapter::class);
    }

    public function getImporter(): MongoDbImporter
    {
        return $this->getServiceOfClass('test.ibexa.mongodb_importer', MongoDbImporter::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function getServiceOfClass(
        string $id,
        string $class
    ): object {
        $service = $this->getContainer()->get($id);
        if (!$service instanceof $class) {
            throw new LogicException(sprintf('The service "%s" must be an instance of %s', $id, $class));
        }

        return $service;
    }
}

/**
 * Loads the class Storage with a readAtOnce() that only reads.
 */
$readWithoutTransaction = static function (): void {
    $code = (string)file_get_contents(__DIR__ . '/../../src/lib/Persistence/Legacy/MongoDb/Storage.php');
    $code = str_replace(
        "        if (\$this->connection->isTransactionActive()) {\n            return \$read();",
        "        if (true) {\n            return \$read();",
        $code,
        $count
    );
    if ($count !== 1) {
        throw new RuntimeException('Storage::readAtOnce() does not look as expected');
    }
    eval(substr($code, strlen('<?php')));
};

$boot = static function (): MeasuringKernel {
    $kernel = new MeasuringKernel('test', false);
    $kernel->boot();

    return $kernel;
};

$signIn = static function (Repository $repository): void {
    $userService = $repository->getUserService();
    $user = $userService->loadUserByLogin('admin');
    $repository->getPermissionResolver()->setCurrentUserReference(new UserReference($user->id));
    $repository->getPermissionResolver()->hasAccess('user', 'login');
};

$showPage = static function (Repository $repository): void {
    $permissions = $repository->getPermissionResolver();
    $permissions->setCurrentUserReference(new UserReference(ANONYMOUS_ID));
    $location = $repository->getLocationService()->loadLocation(ROOT_LOCATION_ID);
    foreach ($repository->getLocationService()->loadLocationChildren($location, 0, 25) as $child) {
        $content = $repository->getContentService()->loadContent($child->contentId);
        $permissions->canUser('content', 'edit', $content, [$child]);
    }
};

$search = static function (Repository $repository): void {
    $repository->getPermissionResolver()->setCurrentUserReference(new UserReference(ANONYMOUS_ID));
    $repository->getSearchService()->findLocations(new LocationQuery([
        'filter' => new Criterion\LogicalAnd([
            new Criterion\Subtree('/1/2/'),
            new Criterion\Visibility(Criterion\Visibility::VISIBLE),
        ]),
        'sortClauses' => [new SortClause\ContentName()],
        'limit' => 25,
    ]));
};

$actions = ['sign-in' => $signIn, 'page with permission checks' => $showPage, 'search' => $search];

if (($argv[1] ?? '') === 'measure') {
    if ($argv[2] === 'without') {
        $readWithoutTransaction();
    }

    /** @var array<string, non-empty-list<float>> $times */
    $times = [];
    foreach ($actions as $name => $action) {
        foreach (['cold', 'warm'] as $cache) {
            // The first two requests only load classes and fill the cache
            for ($request = -2; $request < REQUESTS; ++$request) {
                $kernel = $boot();
                if ($cache === 'cold') {
                    $kernel->getPersistenceCache()->clear();
                }
                $repository = $kernel->getRepository();
                $start = hrtime(true);
                $action($repository);
                if ($request >= 0) {
                    $times["$name, $cache cache"][] = (hrtime(true) - $start) / 1e6;
                }
                $kernel->shutdown();
            }
        }
    }
    echo json_encode($times, JSON_THROW_ON_ERROR);

    return;
}

if (!str_starts_with((string)getenv('DATABASE_URL'), 'mongodb')) {
    throw new RuntimeException('DATABASE_URL must be the address of a MongoDB');
}

$kernel = $boot();
$importer = $kernel->getImporter();
$importer->importSchema();
$importer->import(new YamlFixture(
    dirname(__DIR__) . '/integration/Core/Repository/_fixtures/Legacy/data/test_data.yaml'
));
$repository = $kernel->getRepository();
$repository->getPermissionResolver()->setCurrentUserReference(new UserReference(ADMIN_ID));
$folder = $repository->getContentTypeService()->loadContentTypeByIdentifier('folder');
for ($number = 1; $number <= FOLDERS; ++$number) {
    $struct = $repository->getContentService()->newContentCreateStruct($folder, 'eng-US');
    $struct->setField('name', "Folder $number");
    $draft = $repository->getContentService()->createContent($struct, [
        $repository->getLocationService()->newLocationCreateStruct(ROOT_LOCATION_ID),
    ]);
    $repository->getContentService()->publishVersion($draft->versionInfo);
}
$kernel->shutdown();

/** @var array<string, array<string, non-empty-list<float>>> $times */
$times = ['with' => [], 'without' => []];
for ($round = 0; $round < ROUNDS; ++$round) {
    // Neither way always runs first
    foreach ($round % 2 === 0 ? ['with', 'without'] : ['without', 'with'] as $way) {
        $output = [];
        exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, __FILE__, 'measure', $way])), $output, $status);
        if ($status !== 0) {
            throw new RuntimeException("Measuring failed:\n" . implode("\n", $output));
        }
        foreach (json_decode((string)end($output), true, 512, JSON_THROW_ON_ERROR) as $name => $values) {
            $times[$way][$name] = array_merge($times[$way][$name] ?? [], $values);
        }
    }
}

/**
 * @param non-empty-list<float> $values
 */
$getMedian = static function (array $values): float {
    sort($values);

    return $values[intdiv(count($values), 2)];
};
printf("%-45s %10s %10s %8s\n", '', 'with', 'without', 'ratio');
foreach ($times['with'] as $name => $values) {
    $with = $getMedian($values);
    $without = $getMedian($times['without'][$name]);
    printf("%-45s %7.2f ms %7.2f ms %8.2f\n", $name, $with, $without, $with / $without);
}
