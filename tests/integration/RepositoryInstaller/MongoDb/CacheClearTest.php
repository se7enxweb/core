<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\MongoDb;

use Ibexa\Bundle\Core\Cache\Warmer\SqlCacheWarmer;
use Ibexa\Bundle\Core\DependencyInjection\Compiler\SqlCacheWarmerPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Clears the cache of a project with entities, as a deployment does. Works on each database.
 *
 * Doctrine prepares the entities only without debug mode, so a test with debug mode does not find a fault there.
 */
#[CoversClass(SqlCacheWarmer::class)]
#[CoversClass(SqlCacheWarmerPass::class)]
#[RunTestsInSeparateProcesses]
final class CacheClearTest extends TestCase
{
    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideDebugModes(): iterable
    {
        yield 'without debug mode' => [false];
        yield 'with debug mode' => [true];
    }

    #[DataProvider('provideDebugModes')]
    public function testTheCacheIsCleared(bool $debug): void
    {
        $_ENV['DATABASE_URL'] = (string)getenv('DATABASE_URL');
        $kernel = new EntityKernel('test', $debug);
        (new Filesystem())->remove([$kernel->getCacheDir(), $kernel->getBuildDir()]);
        $application = new Application($kernel);
        $application->setAutoExit(false);

        // The first run finds no cache, the second one replaces the cache
        foreach (['first', 'second'] as $run) {
            $output = new BufferedOutput();
            $exitCode = $application->run(new ArrayInput(['command' => 'cache:clear']), $output);

            self::assertSame(0, $exitCode, $run . ' run: ' . $output->fetch());
        }
    }
}
