<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SolrSearch;

use Ibexa\Bundle\Core\Command\ReindexCommand;
use Ibexa\Core\Search\Common\Indexer;
use LogicException;
use Psr\Log\AbstractLogger;
use ReflectionProperty;
use Stringable;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\LazyCommand;

/**
 * Keeps what the command for reindexing only logs: content it could not index, and a process that failed.
 */
final class IndexingErrors extends AbstractLogger
{
    /** @var list<string> */
    private array $errors = [];

    public static function collect(Application $application): self
    {
        $command = self::getCommand($application);
        $indexer = (new ReflectionProperty(ReindexCommand::class, 'searchIndexer'))->getValue($command);
        $errors = new self();
        (new ReflectionProperty(ReindexCommand::class, 'logger'))->setValue($command, $errors);
        (new ReflectionProperty(Indexer::class, 'logger'))->setValue($indexer, $errors);

        return $errors;
    }

    public static function getCommand(Application $application): ReindexCommand
    {
        $command = $application->find('ibexa:reindex');
        if ($command instanceof LazyCommand) {
            $command = $command->getCommand();
        }
        if (!$command instanceof ReindexCommand) {
            throw new LogicException('ibexa:reindex is another command');
        }

        return $command;
    }

    /**
     * @param mixed $level
     * @param array<string, mixed> $context
     */
    public function log(
        $level,
        string | Stringable $message,
        array $context = []
    ): void {
        $this->errors[] = $message . ' ' . json_encode($context, JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
