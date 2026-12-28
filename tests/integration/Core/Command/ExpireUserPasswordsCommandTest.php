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
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * @covers \Ibexa\Bundle\Core\Command\ExpireUserPasswordsCommand
 */
final class ExpireUserPasswordsCommandTest extends AbstractCommandLockTestCase
{
    public function testATrialRunWritesNothingAndNobodyWaitsForIt(): void
    {
        $before = $this->fetchUserRows();
        $display = $this->runCommand([], function (): void {
            $this->saveBesideTheCommand();
        });

        self::assertStringContainsString('Processed user', $display);
        self::assertStringContainsString('No changes made', $display);
        self::assertSame(1, substr_count($display, 'Content type "user" needs to be updated'));
        self::assertSame($before, $this->fetchUserRows());
    }

    public function testPasswordsExpire(): void
    {
        $display = $this->runCommand(['--force' => true], static function (): void {});

        self::assertStringNotContainsString('No changes made', $display);
        self::assertSame(1, substr_count($display, 'Content type "user" needs to be updated'));
        self::assertFalse(self::getDoctrineConnection()->isTransactionActive());

        $processed = substr_count($display, 'Processed user');
        self::assertGreaterThan(1, $processed);
        $query = 'SELECT contentobject_id FROM ezuser WHERE password_updated_at = 1';
        self::assertCount($processed, $this->fetchRows([$query])[$query]);
    }

    /**
     * @param array<string, bool> $options
     * @param Closure(): void $whileWriting
     */
    private function runCommand(
        array $options,
        Closure $whileWriting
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

            /**
             * @return void
             */
            protected function doWrite(
                string $message,
                bool $newline
            ) {
                ($this->whileWriting)();
                parent::doWrite($message, $newline);
            }
        };

        $command = new ExpireUserPasswordsCommand(
            self::getRepository(),
            self::getContentService(),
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
            'SELECT * FROM ezuser ORDER BY contentobject_id',
            'SELECT * FROM ezcontentclass ORDER BY id, version',
            'SELECT * FROM ezcontentclass_attribute ORDER BY id, version',
        ]);
    }
}
