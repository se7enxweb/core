<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\EventListener;

use Ibexa\Bundle\Core\Doctrine\CommandConnection;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

/**
 * Answers in place of the commands for tables and migrations when the database is MongoDB, which has neither.
 *
 * A command that only looks finds nothing to do and ends with 0, so that a script can go on. One that would change the
 * database has not done what it was called for, and does not end with 0.
 *
 * Other databases of the project can be used as before. "exponential:database:adopt" has an answer of its own.
 */
final class MongoDbCommandListener implements EventSubscriberInterface
{
    private const string FACT = 'This site stores its content in MongoDB (test version), which has no tables and no migrations.';

    private const string DROP_DATABASE = 'doctrine:database:drop';
    private const string VALIDATE = 'doctrine:schema:validate';
    private const string CONVERT = 'exponential:database:convert';
    private const string REPAIR_KEYWORDS = 'exponential:database:repair-keywords';

    private const array COMMANDS = [
        self::DROP_DATABASE,
        'doctrine:database:create',
        'doctrine:schema:create',
        'doctrine:schema:drop',
        'doctrine:schema:update',
        self::VALIDATE,
        self::CONVERT,
        self::REPAIR_KEYWORDS,
    ];

    /** "generate" is not among them: it writes an empty file and needs no database */
    private const string MIGRATION_COMMANDS = '/^(ibexa:)?doctrine:migrations:'
        . '(current|diff|dump-schema|execute|latest|list|migrate|rollup|status|sync-metadata-storage|up-to-date|version|versions)$/';

    private const string LOOKING_MIGRATION_COMMANDS = '/:(current|latest|list|status|up-to-date|versions)$/';

    private ?Command $lookingCommand = null;

    /**
     * @param ContainerInterface $locator has "doctrine" and "platform_connection", which most commands do not need
     */
    public function __construct(
        private readonly ContainerInterface $locator,
        private readonly ParameterBagInterface $parameters
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            // After ConsoleCommandListener, which sets the siteaccess the connection of the platform depends on. Before
            // the listeners that ask an SQL database
            ConsoleEvents::COMMAND => ['onConsoleCommand', 66],
            ConsoleEvents::TERMINATE => 'onConsoleTerminate',
        ];
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();
        $name = (string)$command?->getName();
        if (!in_array($name, self::COMMANDS, true) && preg_match(self::MIGRATION_COMMANDS, $name) !== 1) {
            return;
        }

        $input = $event->getInput();
        if ($name === self::VALIDATE && $this->hasOption($input, 'skip-sync')) {
            // Compares nothing with the database
            return;
        }
        try {
            $connection = (new CommandConnection($this->locator, $this->parameters))->get($name, $input);
        } catch (Throwable) {
            // The command itself tells best what is wrong with the connection
            return;
        }
        if (!ConnectionProvider::isMongoDb($connection)) {
            return;
        }

        $event->disableCommand();
        $event->stopPropagation();

        $io = new SymfonyStyle($input, $event->getOutput());
        if ($this->isLooking($name, $input)) {
            $this->lookingCommand = $command;
            $io->note([
                self::FACT . ' There is nothing to check.',
                'To check the database, run exponential:database:check.',
            ]);

            return;
        }
        $io->error([
            self::FACT,
            sprintf('"%s" was not run, nothing was changed.', $name),
            $this->getAdvice($name),
        ]);
    }

    /**
     * A command that was not run ends with {@see ConsoleCommandEvent::RETURN_CODE_DISABLED} otherwise.
     */
    public function onConsoleTerminate(ConsoleTerminateEvent $event): void
    {
        if ($this->lookingCommand !== null && $event->getCommand() === $this->lookingCommand) {
            $this->lookingCommand = null;
            $event->setExitCode(Command::SUCCESS);
        }
    }

    private function isLooking(
        string $name,
        InputInterface $input
    ): bool {
        return match (true) {
            $name === self::VALIDATE => true,
            // Without --force it changes nothing, but does not do either what it was called for
            str_starts_with($name, 'doctrine:schema:') => $this->hasOption($input, 'dump-sql')
                && !$this->hasOption($input, 'force'),
            default => preg_match(self::LOOKING_MIGRATION_COMMANDS, $name) === 1 || $this->hasOption($input, 'dry-run'),
        };
    }

    private function getAdvice(string $name): string
    {
        return match ($name) {
            self::DROP_DATABASE => 'A database that is no longer needed can be removed with the programs of the MongoDB server.',
            self::CONVERT => 'The platform and Exponential use the same collections. exponential:install adds '
                . 'those that are missing and keeps the content. exponential:reindex builds the search index.',
            self::REPAIR_KEYWORDS => 'It repairs SQL databases only. If a version saved in Exponential has lost its '
                . 'keywords, edit the content and enter them again.',
            default => 'exponential:install creates the collections and indexes that are missing and keeps the content. '
                . 'exponential:reindex builds the search index.',
        };
    }

    private function hasOption(
        InputInterface $input,
        string $name
    ): bool {
        return $input->hasOption($name) && (bool)$input->getOption($name);
    }
}
