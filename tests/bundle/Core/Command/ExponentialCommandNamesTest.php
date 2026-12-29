<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Finder\Finder;

/**
 * The console commands of this package are named exponential:*. Their earlier names, ibexa:*, stay
 * registered as aliases, so that cron jobs and scripts that call them keep working.
 */
final class ExponentialCommandNamesTest extends TestCase
{
    private const array COMMANDS = [
        'check-urls',
        'content-type-group:set-system',
        'content:cleanup-versions',
        'content:remove-duplicate-fields',
        'copy-subtree',
        'debug:config',
        'debug:config-resolver',
        'delete-content-translation',
        'images:normalize-paths',
        'images:resize-original',
        'install',
        'io:migrate-files',
        'reindex',
        'timestamps:to-utc',
        'urls:regenerate-aliases',
        'user:expire-password',
        'user:validate-password-hashes',
    ];

    public function testEveryCommandAlsoAnswersToItsEarlierName(): void
    {
        foreach ($this->getCommandNames() as $class => $names) {
            foreach (preg_grep('/^exponential:/', $names) ?: [] as $name) {
                self::assertContains(
                    'ibexa:' . substr($name, strlen('exponential:')),
                    $names,
                    sprintf('%s: the command "%s" has no alias with its earlier name.', $class, $name)
                );
            }
        }
    }

    public function testNoCommandIsMissing(): void
    {
        $names = array_merge(...array_values($this->getCommandNames()));

        foreach (self::COMMANDS as $command) {
            self::assertContains('exponential:' . $command, $names);
            self::assertContains('ibexa:' . $command, $names);
        }
        self::assertSame(array_unique($names), $names, 'Two commands share a name.');
    }

    /**
     * @return array<class-string, list<string>> the name and the aliases of every command in src/bundle
     */
    private function getCommandNames(): array
    {
        $source = dirname(__DIR__, 4) . '/src/bundle';
        $commands = [];
        foreach ((new Finder())->files()->in($source)->path('/(^|\/)Command\//')->name('*.php') as $file) {
            /** @var class-string $class */
            $class = 'Ibexa\\Bundle\\' . strtr(substr($file->getRelativePathname(), 0, -4), '/', '\\');
            foreach ((new ReflectionClass($class))->getAttributes(AsCommand::class) as $attribute) {
                // AsCommand joins the name and the aliases: "name|alias|alias"
                $commands[$class] = explode('|', $attribute->newInstance()->name);
            }
        }

        return $commands;
    }
}
