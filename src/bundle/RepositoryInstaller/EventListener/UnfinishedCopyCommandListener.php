<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\EventListener;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopyMarker;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Stops the commands that change tables on a database exponential:database:switch did not finish.
 *
 * Some of them drop the table that says which tables are complete, because they do not know it.
 */
final readonly class UnfinishedCopyCommandListener implements EventSubscriberInterface
{
    private const array COMMANDS = [
        'doctrine:schema:drop',
        'doctrine:schema:update',
        'doctrine:migrations:diff',
        'doctrine:migrations:migrate',
        'ibexa:doctrine:migrations:diff',
        'ibexa:doctrine:migrations:migrate',
        'exponential:database:adopt',
    ];

    /**
     * @param ContainerInterface $locator has "connection", which most commands do not need
     */
    public function __construct(
        private ContainerInterface $locator
    ) {}

    public static function getSubscribedEvents(): array
    {
        // After ConsoleCommandListener, which sets the siteaccess the connection of the platform depends on
        return [ConsoleEvents::COMMAND => ['onConsoleCommand', 65]];
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $name = $event->getCommand()?->getName();
        if ($name === null || !in_array($name, self::COMMANDS, true)) {
            return;
        }

        /** @var Connection $connection */
        $connection = $this->locator->get('connection');
        try {
            if (!CopyMarker::isIn($connection)) {
                return;
            }
        } catch (Exception) {
            // The command itself tells best what is wrong with the connection
            return;
        }

        $event->disableCommand();
        (new SymfonyStyle($event->getInput(), $event->getOutput()))->error([
            sprintf('"%s" was not run: this database holds an unfinished copy of another one.', $name),
            'Set DATABASE_URL to the old database, and run exponential:database:switch with --resume.',
        ]);
    }
}
