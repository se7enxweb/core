<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Closure;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use Throwable;

/**
 * Lets another connection store a change right before the n-th read is sent.
 */
final class ChangeBeforeRead implements CommandSubscriber
{
    private int $reads = 0;

    private bool $hasChanged = false;

    private ?Throwable $error = null;

    /**
     * @param Closure(): void $change
     */
    public function __construct(
        private readonly int $position,
        private readonly Closure $change
    ) {}

    public function commandStarted(CommandStartedEvent $event): void
    {
        if (
            $this->hasChanged
            || !in_array($event->getCommandName(), ['find', 'aggregate', 'getMore'], true)
            || ++$this->reads !== $this->position
        ) {
            return;
        }

        // The commands of the change come here, too
        $this->hasChanged = true;
        try {
            ($this->change)();
        } catch (Throwable $e) {
            $this->error = $e;
        }
    }

    public function commandSucceeded(CommandSucceededEvent $event): void {}

    public function commandFailed(CommandFailedEvent $event): void {}

    /**
     * False when there were fewer reads.
     */
    public function hasChanged(): bool
    {
        if ($this->error !== null) {
            throw $this->error;
        }

        return $this->hasChanged;
    }
}
