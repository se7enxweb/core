<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\ServerState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ServerState::class)]
final class ServerStateTest extends TestCase
{
    /** @var string */
    private $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('server-state', true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testKeepsTheStateAndTheInterval(): void
    {
        $state = new ServerState($this->directory);
        $given = [];
        $work = static function (?array $last) use (&$given): array {
            $given[] = $last;

            return ['number' => count($given)];
        };

        self::assertTrue($state->isDue('check', 2));
        self::assertTrue($state->run('check', 2, $work));
        self::assertFalse($state->isDue('check', 2));
        self::assertFalse($state->run('check', 2, $work));

        touch($this->directory . '/check.json', time() - 2);
        self::assertTrue($state->isDue('check', 2));
        self::assertTrue($state->run('check', 2, $work));
        self::assertSame([null, ['number' => 1]], $given);
    }

    public function testPauseIsAddedToTheInterval(): void
    {
        $state = new ServerState($this->directory);
        $state->run('check', 2, static function (): array {
            return ['pause' => 60];
        });
        touch($this->directory . '/check.json', filemtime($this->directory . '/check.json') - 50);

        self::assertFalse($state->isDue('check', 2));
        self::assertSame('[]', file_get_contents($this->directory . '/check.json'));
    }

    public function testBrokenStateIsNoState(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory . '/check.json', '{"half');
        touch($this->directory . '/check.json', time() - 60);
        $given = false;
        (new ServerState($this->directory))->run('check', 2, static function (?array $last) use (&$given): array {
            $given = $last;

            return [];
        });

        self::assertNull($given);
    }

    /**
     * The second process goes on at once, without waiting for the first one.
     */
    public function testOnlyOneProcessWorksAtATime(): void
    {
        $class = var_export((string)(new \ReflectionClass(ServerState::class))->getFileName(), true);
        $directory = var_export($this->directory, true);
        $code = "require $class; (new " . ServerState::class . "($directory))->run('check', 0, function () {" .
            " echo 'started'; fgets(STDIN); return []; });";
        $process = proc_open(
            escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code),
            [['pipe', 'r'], ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        self::assertSame('started', fread($pipes[1], 7));

        $state = new ServerState($this->directory);
        $isWorking = false;
        $work = static function () use (&$isWorking): array {
            $isWorking = true;

            return [];
        };
        $start = microtime(true);
        self::assertFalse($state->run('check', 0, $work));
        self::assertFalse($isWorking);
        self::assertLessThan(0.5, microtime(true) - $start);

        fwrite($pipes[0], "\n");
        array_map('fclose', $pipes);
        self::assertSame(0, proc_close($process));
        self::assertTrue($state->run('check', 0, $work));
    }
}
