<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase;

use Ibexa\Core\Persistence\Cache\Identifier\CacheIdentifierGeneratorInterface;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ChangeCheck;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ChangeReader;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ServerState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ChangeCheck::class)]
final class ChangeCheckTest extends TestCase
{
    private const array NOTHING = ['locations' => [], 'small' => 'a', 'alias' => 1];
    private const array SUMS = ['ezcontentobject' => ['last' => 5, 'known' => '5/10', 'all' => '5/10']];
    private const array EVERYTHING = ['ez-all', 'ez-user-context-hash'];

    /** @var string */
    private $directory;

    /** @var ChangeReader&MockObject */
    private $reader;

    /** @var LoggerInterface&MockObject */
    private $logger;

    /** @var TagAwareAdapter */
    private $cache;

    /** @var array<int, string[]> */
    private $purged = [];

    /** @var object */
    private $purgeClient;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('change-check', true);
        $this->reader = $this->createMock(ChangeReader::class);
        $this->reader->method('getDatabaseId')->willReturn('0123456789abcdef');
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->cache = new TagAwareAdapter(new ArrayAdapter());
        $this->purged = [];
        $this->purgeClient = new class($this->purged) {
            /** @var array<int, string[]> */
            private $purged;

            /** @param array<int, string[]> $purged */
            public function __construct(array &$purged)
            {
                $this->purged = &$purged;
            }

            /** @param string[] $tags */
            public function purge(array $tags): void
            {
                $this->purged[] = $tags;
            }
        };
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testFailureIsLoggedOnceAndNeverThrown(): void
    {
        $this->reader->method('readChanges')->willReturnOnConsecutiveCalls(
            $this->throwException(new RuntimeException('No such table')),
            $this->throwException(new RuntimeException('No such table')),
            $this->throwException(new RuntimeException('No such table')),
            self::NOTHING,
            self::NOTHING
        );
        $this->logger->expects($this->once())->method('error')->with(self::stringContains('No such table'));
        $this->logger->expects($this->once())->method('notice');

        $this->checkChanges(3);
        self::assertSame([], $this->purged);

        // Nobody knows what was missed
        $this->checkChanges(2);
        self::assertSame([self::EVERYTHING], $this->purged);
    }

    public function testDirectoryThatIsNotWritableIsLoggedOnce(): void
    {
        file_put_contents($this->directory, 'a file');
        $this->reader->expects($this->never())->method('readChanges');
        $this->logger->expects($this->once())->method('error');

        $check = $this->createCheck();
        $check->checkChanges();
        $check->checkChanges();
        $check->checkContent();
    }

    public function testNothingIsReadBetweenTwoChecksOrInATransactionOrWhenSwitchedOff(): void
    {
        $isInTransaction = true;
        $this->reader->method('isInTransaction')->willReturnCallback(static function () use (&$isInTransaction): bool {
            return $isInTransaction;
        });
        $this->reader->expects($this->once())->method('readChanges')->willReturn(self::NOTHING);
        $this->reader->expects($this->never())->method('readSums');

        $check = $this->createCheck(2, 0);
        $check->checkChanges();
        $isInTransaction = false;
        $check->checkContent();
        $check->checkChanges();
        $check->checkChanges();
    }

    public function testChangedLocationIsClearedTwiceAtMost(): void
    {
        $now = time();
        $this->reader->method('findLatestTime')->willReturn($now - 500);
        $this->reader->method('findRelatedContent')->willReturn([70]);
        $changes = self::NOTHING;
        $this->reader->method('readChanges')->willReturnCallback(static function () use (&$changes): array {
            return $changes;
        });
        $this->checkChanges();
        $this->purged = [];

        $changes['locations'] = [
            60 => ['content' => 50, 'path' => '/1/2/60/', 'time' => $now],
            2 => ['content' => 1, 'path' => '/1/2/', 'time' => $now],
        ];
        $this->checkChanges();
        self::assertCount(1, $this->purged);
        $tags = $this->purged[0];
        // Of the parent only itself, not all below
        foreach (['l60', 'pl60', 'p60', 'c50', 'r50', 'c70', 'l2', 'pl2', 'c1', 'ez-user-context-hash'] as $tag) {
            self::assertContains($tag, $tags);
        }
        self::assertNotContains('p2', $tags);
        self::assertNotContains('ez-all', $tags);

        sleep(2);
        $this->checkChanges(3);
        self::assertCount(2, $this->purged);
    }

    public function testTooManyLocationsClearEverything(): void
    {
        $now = time();
        $changes = self::NOTHING;
        $after = null;
        $this->reader->method('readChanges')->willReturnCallback(
            static function (int $time) use (&$changes, &$after): array {
                $after = $time;

                return $changes;
            }
        );
        $this->checkChanges();
        $this->purged = [];

        $changes['locations'] = array_fill(
            100,
            ChangeReader::MAX_LOCATIONS + 1,
            ['content' => 50, 'path' => '/1/2/', 'time' => $now]
        );
        $this->checkChanges();
        self::assertSame([self::EVERYTHING], $this->purged);

        // These are not read again
        $changes = self::NOTHING;
        $this->checkChanges();
        self::assertSame($now, $after);
    }

    public function testTimeInTheFutureDoesNotHideLaterChanges(): void
    {
        $changes = self::NOTHING;
        $after = null;
        $this->reader->method('readChanges')->willReturnCallback(
            static function (int $time) use (&$changes, &$after): array {
                $after = $time;

                return $changes;
            }
        );
        $changes['locations'] = [60 => ['content' => 50, 'path' => '/1/2/60/', 'time' => time() + 86400]];
        $this->checkChanges(2);

        self::assertLessThanOrEqual(time(), $after);
    }

    public function testContentIsClearedWhenASumOfKnownContentDiffers(): void
    {
        $sums = self::SUMS;
        $this->reader->method('readSums')->willReturnCallback(static function () use (&$sums): array {
            return $sums;
        });
        $this->checkContent();
        $this->purged = [];
        $this->checkContent();

        // Only new content
        $sums['ezcontentobject'] = ['last' => 6, 'known' => '5/10', 'all' => '6/30'];
        $this->checkContent();
        self::assertSame([], $this->purged);

        $sums['ezcontentobject'] = ['last' => 6, 'known' => '6/31', 'all' => '6/31'];
        $this->checkContent();
        self::assertSame([self::EVERYTHING], $this->purged);
    }

    private function checkChanges(int $times = 1): void
    {
        for ($i = 0; $i < $times; ++$i) {
            $this->setBack();
            $this->createCheck()->checkChanges();
        }
    }

    private function checkContent(): void
    {
        $this->setBack();
        $this->createCheck()->checkContent();
    }

    private function setBack(): void
    {
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            touch($file, time() - 60);
        }
    }

    /**
     * A new one, as in another request.
     */
    private function createCheck(
        int $interval = 2,
        int $contentInterval = 30
    ): ChangeCheck {
        $identifiers = $this->createMock(CacheIdentifierGeneratorInterface::class);
        $identifiers->method('generateTag')->willReturnCallback(static function (
            string $name,
            array $values = []
        ): string {
            return implode('-', array_merge([$name], $values));
        });

        return new ChangeCheck(
            $this->reader,
            new ServerState($this->directory),
            $this->cache,
            $identifiers,
            $interval,
            $contentInterval,
            $this->purgeClient,
            $this->logger
        );
    }
}
