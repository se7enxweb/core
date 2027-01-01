<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What tells Exponential that this version can save in more than 62 languages.
 */
final class ExtraLanguagesSupportTest extends KernelTestCase
{
    private string $directory;

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function setUp(): void
    {
        $this->directory = (string)getenv('EXPONENTIAL_DIR');
        if ($this->directory === '') {
            self::markTestSkipped('Set EXPONENTIAL_DIR to a checkout of se7enxweb/exponential.');
        }

        self::bootKernel();
        (new ExponentialDatabase($this->getConnection(), $this->directory))->create();
    }

    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            (new ExponentialDatabase($this->getConnection(), $this->directory))->drop();
        }
        parent::tearDown();
    }

    public function testAdoptionNotesIt(): void
    {
        $this->adopt([]);
        self::assertNull($this->getEntry());

        $this->adopt(['--apply' => true, '--backup-exists' => true]);
        self::assertSame(ExtraLanguagesSupport::getEntry(), $this->getEntry());

        // Also in a database that was adopted before and has all tables
        $this->getConnection()->delete('ezsite_data', ['name' => ExtraLanguagesGuard::PLATFORM_NAME]);
        self::assertStringContainsString('more than 62', $this->adopt([]));
        self::assertNull($this->getEntry());
        $this->adopt(['--apply' => true]);
        self::assertSame(ExtraLanguagesSupport::getEntry(), $this->getEntry());

        // The entry of another line does not count
        $this->getConnection()->update('ezsite_data', ['value' => '5.x 5.0.99.1'], ['name' => ExtraLanguagesGuard::PLATFORM_NAME]);
        self::assertStringContainsString('more than 62', $this->adopt([]));
        $this->adopt(['--apply' => true]);
        self::assertSame(ExtraLanguagesSupport::getEntry(), $this->getEntry());
    }

    public function testExponentialAcceptsTheForm(): void
    {
        $file = file_get_contents($this->directory . '/kernel/classes/expextralanguageswitch.php');
        self::assertIsString($file);
        self::assertSame(1, preg_match("/const PLATFORM_PATTERN = '([^']+)';/", $file, $match));

        self::assertMatchesRegularExpression($match[1], ExtraLanguagesSupport::getEntry());
        self::assertStringStartsWith('4.6 ', ExtraLanguagesSupport::getEntry());
    }

    /**
     * @param array<string, bool> $options
     */
    private function adopt(array $options): string
    {
        self::assertNotNull(self::$kernel);
        $command = new CommandTester((new Application(self::$kernel))->find('exponential:database:adopt'));
        $command->execute($options, ['interactive' => false]);
        self::assertSame(0, $command->getStatusCode(), $command->getDisplay());

        return $command->getDisplay();
    }

    /** @phpstan-impure */
    private function getEntry(): ?string
    {
        $value = $this->getConnection()->fetchOne(
            'SELECT value FROM ezsite_data WHERE name = ?',
            [ExtraLanguagesGuard::PLATFORM_NAME]
        );

        return $value === false ? null : (string)$value;
    }

    private function getConnection(): Connection
    {
        $connection = self::getContainer()->get('test.' . Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
