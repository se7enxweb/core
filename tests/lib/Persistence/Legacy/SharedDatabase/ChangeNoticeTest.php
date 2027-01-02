<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\ChangeNotice;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(ChangeNotice::class)]
final class ChangeNoticeTest extends TestCase
{
    /** @var list<string> */
    private array $values = [];

    private bool $isBroken = false;

    public function testWritesOnceForSeveralChanges(): void
    {
        $notice = $this->createNotice(0);
        $notice->send();
        self::assertSame([], $this->values);

        $notice->plan();
        $notice->plan();
        $notice->send();
        $notice->send();
        self::assertCount(1, $this->values);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $this->values[0]);

        $notice->plan();
        $notice->send();
        self::assertCount(2, array_unique($this->values));
    }

    public function testNothingIsWrittenAfterARollback(): void
    {
        $notice = $this->createNotice(0);
        $notice->plan();
        $notice->cancel();
        $notice->send();
        self::assertSame([], $this->values);
    }

    public function testAnErrorIsLoggedOnceAndTheNoticeIsTriedAgain(): void
    {
        $notice = $this->createNotice(1);
        $this->isBroken = true;
        $notice->plan();
        $notice->send();
        $notice->send();
        // A later transaction that is rolled back does not take it back: it belongs to a change that is saved
        $notice->plan();
        $notice->cancel();
        self::assertSame([], $this->values);

        $this->isBroken = false;
        $notice->send();
        $notice->send();
        self::assertCount(1, $this->values);
    }

    private function createNotice(int $errors): ChangeNotice
    {
        $siteData = $this->createMock(SiteData::class);
        $siteData->method('replaceValue')->willReturnCallback(function (
            string $name,
            string $value
        ): void {
            self::assertSame('exp-platform-changes', $name);
            if ($this->isBroken) {
                throw new RuntimeException('No right to write');
            }
            $this->values[] = $value;
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly($errors))->method('error');

        return new ChangeNotice($siteData, $logger);
    }
}
