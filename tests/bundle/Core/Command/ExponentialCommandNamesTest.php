<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use Ibexa\Bundle\Core\Command;
use Ibexa\Bundle\IO\Command\MigrateFilesCommand;
use Ibexa\Bundle\RepositoryInstaller\Command\ConvertDatabaseCommand;
use Ibexa\Bundle\RepositoryInstaller\Command\InstallPlatformCommand;
use Ibexa\Bundle\RepositoryInstaller\Command\RepairKeywordsCommand;
use Ibexa\Bundle\RepositoryInstaller\Command\ValidatePasswordHashesCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Every console command of this package is named exponential:*, and its upstream ibexa:* name
 * keeps working as an alias, so projects and scripts written for either name run unchanged.
 */
final class ExponentialCommandNamesTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string, string, list<string>}>
     */
    public static function provideCommands(): iterable
    {
        $commands = [
            Command\CheckURLsCommand::class => ['exponential:check-urls', ['ibexa:check-urls']],
            Command\CleanupVersionsCommand::class => ['exponential:content:cleanup-versions', ['ibexa:content:cleanup-versions']],
            Command\CopySubtreeCommand::class => ['exponential:copy-subtree', ['ibexa:copy-subtree']],
            Command\DebugConfigResolverCommand::class => [
                'exponential:debug:config-resolver',
                ['exponential:debug:config', 'ibexa:debug:config-resolver', 'ibexa:debug:config'],
            ],
            Command\DeleteContentTranslationCommand::class => ['exponential:delete-content-translation', ['ibexa:delete-content-translation']],
            Command\ExpireUserPasswordsCommand::class => ['exponential:user:expire-password', ['ibexa:user:expire-password']],
            Command\NormalizeImagesPathsCommand::class => ['exponential:images:normalize-paths', ['ibexa:images:normalize-paths']],
            Command\RegenerateUrlAliasesCommand::class => ['exponential:urls:regenerate-aliases', ['ibexa:urls:regenerate-aliases']],
            Command\ReindexCommand::class => ['exponential:reindex', ['ibexa:reindex']],
            Command\ResizeOriginalImagesCommand::class => ['exponential:images:resize-original', ['ibexa:images:resize-original']],
            Command\SetSystemContentTypeGroupCommand::class => ['exponential:content-type-group:set-system', ['ibexa:content-type-group:set-system']],
            Command\UpdateTimestampsToUTCCommand::class => ['exponential:timestamps:to-utc', ['ibexa:timestamps:to-utc']],
            Command\VirtualFieldDuplicateFixCommand::class => ['exponential:content:remove-duplicate-fields', ['ibexa:content:remove-duplicate-fields']],
            MigrateFilesCommand::class => ['exponential:io:migrate-files', ['ibexa:io:migrate-files']],
            ConvertDatabaseCommand::class => ['exponential:database:convert', ['ibexa:database:convert']],
            RepairKeywordsCommand::class => ['exponential:database:repair-keywords', []],
            InstallPlatformCommand::class => ['exponential:install', ['ibexa:install']],
            ValidatePasswordHashesCommand::class => ['exponential:user:validate-password-hashes', ['ibexa:user:validate-password-hashes']],
        ];

        foreach ($commands as $class => [$name, $aliases]) {
            yield $name => [$class, $name, $aliases];
        }
    }

    /**
     * @param class-string $class
     * @param list<string> $aliases
     */
    #[DataProvider('provideCommands')]
    public function testCommandIsNamedExponentialWithItsIbexaNameAsAlias(
        string $class,
        string $name,
        array $aliases
    ): void {
        $attributes = (new \ReflectionClass($class))->getAttributes(AsCommand::class);
        self::assertCount(1, $attributes);

        // AsCommand folds the aliases into its name as "name|alias|alias", which is what the
        // console reads to register the command under every one of them.
        self::assertSame(
            [$name, ...$aliases],
            explode('|', $attributes[0]->newInstance()->name)
        );
    }
}
