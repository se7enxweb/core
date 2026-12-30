<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Command;

use Closure;
use Ibexa\Bundle\Core\Command\ExpireUserPasswordsCommand;
use Ibexa\Contracts\Core\Persistence\Handler;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\Decorator\ContentServiceDecorator;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentList;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Contracts\Core\Repository\Values\Filter\Filter;
use Ibexa\Contracts\Core\Repository\Values\Filter\FilteringSortClause;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

#[CoversClass(ExpireUserPasswordsCommand::class)]
final class ExpireUserPasswordsCommandTest extends AbstractCommandLockTestCase
{
    public function testATrialRunWritesNothingAndNobodyWaitsForIt(): void
    {
        $before = $this->fetchUserRows();
        $display = $this->executeCommand([], function (): void {
            $this->saveBesideTheCommand();
        });

        self::assertStringContainsString('Processed user', $display);
        self::assertStringContainsString('No changes made', $display);
        self::assertSame(1, substr_count($display, 'Content type "user" needs to be updated'));
        self::assertSame($before, $this->fetchUserRows());
    }

    public function testPasswordsExpire(): void
    {
        $display = $this->executeCommand(['--force' => true], static function (): void {});

        self::assertStringNotContainsString('No changes made', $display);
        self::assertSame(1, substr_count($display, 'Content type "user" needs to be updated'));
        self::assertFalse(self::getDoctrineConnection()->isTransactionActive());

        $processed = substr_count($display, 'Processed user');
        self::assertGreaterThan(1, $processed);
        $query = 'SELECT contentobject_id FROM ibexa_user WHERE password_updated_at = 1';
        self::assertCount($processed, $this->fetchRows([$query])[$query]);
    }

    public function testEveryPageOfUsersIsSorted(): void
    {
        $contentService = new class(self::getContentService()) extends ContentServiceDecorator {
            /** @var list<FilteringSortClause[]> */
            public array $sortClauses = [];

            public function find(
                Filter $filter,
                ?array $languages = null
            ): ContentList {
                $this->sortClauses[] = $filter->getSortClauses();

                return parent::find($filter, $languages);
            }
        };

        $this->executeCommand([], static function (): void {}, $contentService);

        self::assertGreaterThan(2, count($contentService->sortClauses));
        foreach ($contentService->sortClauses as $sortClauses) {
            self::assertEquals([new SortClause\ContentId()], $sortClauses);
        }
    }

    /**
     * @param array<string, string[]> $options
     */
    #[DataProvider('getOptionsForRestorableUsers')]
    public function testPasswordOfARestorableUserExpires(
        array $options,
        bool $isReached
    ): void {
        $userService = self::getUserService();
        $struct = $userService->newUserCreateStruct('restored', 'restored@example.com', 'VerySecret@Password.1234', 'eng-GB');
        $struct->setField('first_name', 'Restored');
        $struct->setField('last_name', 'User');
        $user = $userService->createUser($struct, [$userService->loadUserGroup(13)]);
        $location = $user->contentInfo->getMainLocation();
        self::assertNotNull($location);
        $trashItem = self::getRepository()->getTrashService()->trash($location);
        self::assertNotNull($trashItem);

        foreach ($options as $name => $values) {
            $options[$name] = str_replace('<user>', (string)$user->id, $values);
        }
        $display = $this->executeCommand($options, static function (): void {});
        self::assertSame($isReached ? 1 : 0, substr_count($display, ': restored'));

        $display = $this->executeCommand($options + ['--force' => true], static function (): void {});
        self::assertSame($isReached ? 1 : 0, substr_count($display, ': restored'));

        self::getRepository()->getTrashService()->recover($trashItem);
        $query = 'SELECT contentobject_id FROM ibexa_user WHERE password_updated_at = 1 AND contentobject_id = ' . $user->id;
        self::assertCount($isReached ? 1 : 0, $this->fetchRows([$query])[$query]);
    }

    /**
     * @return iterable<string, array{array<string, string[]>, bool}>
     */
    public static function getOptionsForRestorableUsers(): iterable
    {
        yield 'all users' => [[], true];
        yield 'user ID' => [['--user-id' => ['<user>']], true];
        yield 'other user ID' => [['--user-id' => ['14']], false];
        yield 'content type' => [['--user-content-type-identifier' => ['user']], true];
        yield 'user group, which needs a Location' => [['--user-group-id' => ['12']], false];
    }

    /**
     * @param array<string, bool|string[]> $options
     * @param Closure(): void $whileWriting
     */
    private function executeCommand(
        array $options,
        Closure $whileWriting,
        ?ContentService $contentService = null
    ): string {
        $output = new class($whileWriting) extends BufferedOutput {
            /** @var Closure(): void */
            private Closure $whileWriting;

            /**
             * @param Closure(): void $whileWriting
             */
            public function __construct(Closure $whileWriting)
            {
                parent::__construct();
                $this->whileWriting = $whileWriting;
            }

            protected function doWrite(
                string $message,
                bool $newline
            ): void {
                ($this->whileWriting)();
                parent::doWrite($message, $newline);
            }
        };

        $command = new ExpireUserPasswordsCommand(
            self::getRepository(),
            $contentService ?? self::getContentService(),
            self::getContentTypeService(),
            self::getServiceByClassName(Handler::class)->userHandler()
        );
        // several rounds
        self::assertSame(0, $command->run(new ArrayInput($options + ['--iteration-count' => '1']), $output));

        return $output->fetch();
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function fetchUserRows(): array
    {
        return $this->fetchRows([
            'SELECT * FROM ibexa_user ORDER BY contentobject_id',
            'SELECT * FROM ibexa_content_type ORDER BY id, status',
            'SELECT * FROM ibexa_content_type_field_definition ORDER BY id, status',
        ]);
    }
}
