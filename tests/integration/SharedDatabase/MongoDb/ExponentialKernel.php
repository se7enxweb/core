<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase\MongoDb;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The kernel of an installed Exponential, in a process of its own for each call: nothing it keeps in memory hides what
 * is in the database.
 */
final class ExponentialKernel
{
    public function __construct(private readonly string $directory)
    {
    }

    public function getDirectory(): string
    {
        return $this->directory;
    }

    /**
     * @param array<mixed> $arguments
     */
    public function run(
        string $operation,
        array $arguments = []
    ): mixed {
        return $this->runAll([[$operation, $arguments]])[0];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed> what the step tells about the thing it made or changed
     */
    public function runStep(
        string $type,
        array $step
    ): array {
        return $this->run('step', ['expMigrationStep' . $type, $step]);
    }

    /**
     * @param list<array{string, array<mixed>}> $operations
     *
     * @return list<mixed>
     */
    public function runAll(array $operations): array
    {
        $process = new Process(
            [PHP_BINARY, '-d', 'memory_limit=1G', __DIR__ . '/_fixtures/exponential.php'],
            $this->directory,
            null,
            json_encode($operations, JSON_THROW_ON_ERROR),
            300
        );
        $process->run();
        $parts = explode("\nRESULT", $process->getOutput());
        if (!$process->isSuccessful() || count($parts) !== 2) {
            throw new RuntimeException(sprintf(
                "Exponential failed with %s:\n%s\n%s",
                $process->getExitCodeText(),
                $process->getOutput(),
                $process->getErrorOutput()
            ));
        }

        return json_decode($parts[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
