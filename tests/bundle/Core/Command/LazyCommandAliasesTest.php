<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use Ibexa\Bundle\Core\Command\BackwardCompatibleCommand;
use Ibexa\Bundle\Core\Command\ExpireUserPasswordsCommand;
use Ibexa\Bundle\Core\Command\NormalizeImagesPathsCommand;
use Ibexa\Bundle\Core\Command\SetSystemContentTypeGroupCommand;
use Ibexa\Bundle\Core\Command\VirtualFieldDuplicateFixCommand;
use Ibexa\Bundle\RepositoryInstaller\Command\AdoptDatabaseCommand;
use Ibexa\Bundle\RepositoryInstaller\Command\InstallPlatformCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;

/**
 * A command with a static default name is registered from that name alone, before it is created: aliases set in
 * configure() are unknown to the console then, so they have to be part of the default name.
 */
final class LazyCommandAliasesTest extends TestCase
{
    /**
     * @dataProvider providerForCommands
     *
     * @param class-string<Command> $class
     */
    public function testDefaultNameContainsDeprecatedAliases(string $class): void
    {
        $command = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        self::assertInstanceOf(BackwardCompatibleCommand::class, $command);
        $names = explode('|', (string)$class::getDefaultName());

        self::assertStringStartsWith('exponential:', $names[0]);
        self::assertSame($command->getDeprecatedAliases(), array_slice($names, 1));

        $command->setAliases(array_slice($names, 1));
        self::assertSame($command->getDeprecatedAliases(), $command->getAliases());
    }

    /**
     * @return iterable<array{class-string<Command>}>
     */
    public function providerForCommands(): iterable
    {
        yield [ExpireUserPasswordsCommand::class];
        yield [NormalizeImagesPathsCommand::class];
        yield [SetSystemContentTypeGroupCommand::class];
        yield [VirtualFieldDuplicateFixCommand::class];
        yield [InstallPlatformCommand::class];
        yield [AdoptDatabaseCommand::class];
    }
}
