<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

/**
 * A small file of this server with what a check has seen. It also makes sure that only one process checks at a time, and
 * not more often than the interval.
 *
 * @internal
 */
class ServerState
{
    /** @var string */
    private $directory;

    public function __construct(string $directory)
    {
        $this->directory = $directory;
    }

    /**
     * Between two checks this only reads the time of the file.
     */
    public function isDue(
        string $name,
        int $interval
    ): bool {
        $file = $this->getFile($name);
        clearstatcache(true, $file);
        $time = @filemtime($file);

        return $time === false || time() - $time >= $interval;
    }

    /**
     * Runs the work with the last state and keeps the state it returns. Another process that is at it is not waited for.
     *
     * @param callable(array<string, mixed>|null): array<string, mixed> $work its result may have the key "pause", the
     *        seconds to wait in addition to the interval
     *
     * @return bool whether this process did the work
     */
    public function run(
        string $name,
        int $interval,
        callable $work
    ): bool {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0777, true);
        }
        $file = $this->getFile($name);
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            throw new \RuntimeException("Cannot write $file");
        }

        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $contents = (string)stream_get_contents($handle);
            // Another process may have finished since isDue()
            if ($contents !== '' && !$this->isDue($name, $interval)) {
                return false;
            }
            @touch($file);
            $state = json_decode($contents, true);
            $state = $work(is_array($state) ? $state : null);
            $pause = (int)($state['pause'] ?? 0);
            unset($state['pause']);

            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, (string)json_encode($state));
            fflush($handle);
            @touch($file, time() + $pause);

            return true;
        } finally {
            fclose($handle);
        }
    }

    private function getFile(string $name): string
    {
        return $this->directory . '/' . $name . '.json';
    }
}
