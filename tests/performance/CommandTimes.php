<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Performance;

use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;

/**
 * How often each command is sent and how long the program waits for its answer, with everything the server waits for.
 */
final class CommandTimes implements CommandSubscriber
{
    /** @var array<string, string> collection by request */
    private array $collections = [];

    /** @var array<string, array{int, int}> number and microseconds by command */
    private array $times = [];

    public function commandStarted(CommandStartedEvent $event): void
    {
        $collection = ((array)$event->getCommand())[$event->getCommandName()] ?? '';
        $this->collections[$event->getRequestId()] = is_string($collection) ? $collection : '';
    }

    public function commandSucceeded(CommandSucceededEvent $event): void
    {
        $this->add($event);
    }

    public function commandFailed(CommandFailedEvent $event): void
    {
        $this->add($event);
    }

    public function getSummary(int $items): string
    {
        uasort($this->times, static fn (array $a, array $b): int => $b[1] <=> $a[1]);
        $lines = [];
        foreach ($this->times as $name => [$number, $time]) {
            $lines[] = sprintf(
                "COMMANDS %7d %7.2f per item %7.2f ms per item %6.2f ms each  %s\n",
                $number,
                $number / $items,
                $time / 1000 / $items,
                $time / 1000 / $number,
                $name
            );
        }
        $number = array_sum(array_column($this->times, 0));
        $time = array_sum(array_column($this->times, 1)) / 1000;

        return implode('', $lines) . sprintf(
            "COMMANDS %7d %7.2f per item %7.2f ms per item  all commands\n",
            $number,
            $number / $items,
            $time / $items
        );
    }

    private function add(CommandSucceededEvent | CommandFailedEvent $event): void
    {
        $name = $event->getCommandName() . ' ' . ($this->collections[$event->getRequestId()] ?? '');
        unset($this->collections[$event->getRequestId()]);
        [$number, $time] = $this->times[$name] ?? [0, 0];
        $this->times[$name] = [$number + 1, $time + $event->getDurationMicros()];
    }
}
