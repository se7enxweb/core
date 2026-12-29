<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\EventListener;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Refuses the commands of Doctrine that remove what they do not know, on a database Exponential uses too.
 *
 * They compare all tables of the database with those the platform and the project describe, and drop the others or write
 * a migration that does. The others are the tables of Exponential and its extensions.
 *
 * It is a service only when "ibexa.shared_database.names" is "exponential".
 */
final class SharedDatabaseCommandListener implements EventSubscriberInterface
{
    public const array REFUSED_COMMANDS = [
        'doctrine:schema:drop',
        'doctrine:schema:update',
        'doctrine:migrations:diff',
        'ibexa:doctrine:migrations:diff',
    ];

    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::COMMAND => ['onConsoleCommand', 1000]];
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $name = $event->getCommand()?->getName();
        if (!in_array($name, self::REFUSED_COMMANDS, true)) {
            return;
        }

        $event->disableCommand();
        (new SymfonyStyle($event->getInput(), $event->getOutput()))->error([
            sprintf('"%s" is not available: the platform shares this database with Exponential.', $name),
            'The command would remove the tables, columns and indexes that only Exponential knows, or write a migration that does.',
            'Use "exponential:database:adopt" to add what the platform needs, and write the migrations of the project by hand '
            . '("doctrine:migrations:generate").',
        ]);
    }
}
