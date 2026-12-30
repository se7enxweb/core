<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\Content\Language\ExtraLanguage;

use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\LanguageSet;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(LanguageSet::class)]
final class LanguageSetTest extends TestCase
{
    private const int FIRST = LanguageSet::FIRST_EXTRA_ID;

    #[TestWith([self::FIRST, true])]
    #[TestWith([self::FIRST + 2, true])]
    #[TestWith([self::FIRST - 2, false], 'below the first id')]
    #[TestWith([self::FIRST + 1, false], 'even')]
    #[TestWith([1 << 30, false], 'a bit')]
    #[TestWith([(1 << 30) + 1, false], 'a bit with "always available"')]
    #[TestWith([(1 << 30) + 3, true])]
    #[TestWith([1 << 62, false], 'the last bit')]
    #[TestWith([(1 << 62) + 1, false], 'the last bit with "always available"')]
    #[TestWith([0, false])]
    #[TestWith([-1, false])]
    public function testIsExtraId(
        int $id,
        bool $isExtra
    ): void {
        self::assertSame($isExtra, LanguageSet::isExtraId($id));
    }

    public function testAnExtraLanguageIsNeverInTheMask(): void
    {
        $set = LanguageSet::fromLanguageIds([self::FIRST + 2, 4, self::FIRST, 1 << 62, 4], true);

        self::assertSame((1 << 62) | 4 | 1, $set->getMask());
        self::assertSame([self::FIRST, self::FIRST + 2], $set->getExtraIds());
        self::assertSame([4, 1 << 62, self::FIRST, self::FIRST + 2], $set->getLanguageIds());
        self::assertTrue($set->isAlwaysAvailable());

        $onlyExtra = LanguageSet::fromLanguageIds([self::FIRST]);
        self::assertSame(0, $onlyExtra->getMask());
        self::assertFalse($onlyExtra->isEmpty());
        self::assertFalse($onlyExtra->isAlwaysAvailable());
    }

    public function testChangesGiveAnotherSet(): void
    {
        $set = LanguageSet::fromMask(3, [self::FIRST]);
        $more = $set->with(8)->with(self::FIRST + 2)->with(8);

        self::assertSame([2, self::FIRST], $set->getLanguageIds());
        self::assertSame([2, 8, self::FIRST, self::FIRST + 2], $more->getLanguageIds());
        self::assertTrue($more->has(self::FIRST + 2));
        self::assertTrue($more->has(8));
        self::assertFalse($set->has(self::FIRST + 2));
        self::assertFalse($set->has(8));

        $less = $more->without(self::FIRST)->without(8)->without(8);
        self::assertSame([2, self::FIRST + 2], $less->getLanguageIds());
        self::assertTrue($less->isAlwaysAvailable());
        self::assertTrue($set->union($less)->equals(LanguageSet::fromMask(3, [self::FIRST + 2, self::FIRST])));
        self::assertFalse($set->equals($less));
        self::assertTrue(LanguageSet::fromMask(1)->isEmpty());
    }

    #[TestWith([2])]
    #[TestWith([(1 << 30) + 1])]
    #[TestWith([0])]
    public function testRefusesOtherIdsAsExtraLanguages(int $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        LanguageSet::fromMask(2, [$id]);
    }

    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([3])]
    #[TestWith([6])]
    #[TestWith([-2])]
    #[TestWith([self::FIRST + 1])]
    public function testRefusesANumberThatIsNoLanguage(int $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        LanguageSet::fromMask(2)->with($id);
    }
}
