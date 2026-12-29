<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\EventListener;

use Ibexa\Bundle\Core\EventListener\SharedDatabaseCommandListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[CoversClass(SharedDatabaseCommandListener::class)]
final class SharedDatabaseCommandListenerTest extends TestCase
{
    private bool $isExecuted = false;

    #[DataProvider('provideCommands')]
    public function testCommand(
        string $name,
        bool $isRefused
    ): void {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SharedDatabaseCommandListener());
        $command = new Command($name);
        $command->setCode(function (): int {
            $this->isExecuted = true;

            return Command::SUCCESS;
        });
        $application = new Application();
        $application->setAutoExit(false);
        $application->setDispatcher($dispatcher);
        $application->addCommand($command);
        $tester = new ApplicationTester($application);

        $status = $tester->run(['command' => $name]);

        self::assertSame(!$isRefused, $this->isExecuted);
        self::assertSame($isRefused ? ConsoleCommandEvent::RETURN_CODE_DISABLED : Command::SUCCESS, $status);
        self::assertSame($isRefused, str_contains($tester->getDisplay(), 'shares this database with Exponential'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideCommands(): iterable
    {
        foreach (SharedDatabaseCommandListener::REFUSED_COMMANDS as $name) {
            yield $name => [$name, true];
        }
        foreach (['doctrine:migrations:migrate', 'doctrine:migrations:generate', 'exponential:database:adopt'] as $name) {
            yield $name => [$name, false];
        }
    }
}
