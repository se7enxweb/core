<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Adoption;

use Ibexa\Bundle\RepositoryInstaller\Adoption\SiteCollationNotice;
use Ibexa\Contracts\DoctrineSchema\Database\Collation\TableCollation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SiteCollationNotice::class)]
final class SiteCollationNoticeTest extends TestCase
{
    /**
     * @param array<string, string> $tableOptions
     */
    #[DataProvider('provideOptions')]
    public function testOnlyOptionsThatDifferAreNamed(
        array $tableOptions,
        ?string $named
    ): void {
        $notice = SiteCollationNotice::get(new TableCollation('utf8mb4', 'utf8mb4_general_ci'), $tableOptions);
        if ($named === null) {
            self::assertNull($notice);

            return;
        }

        self::assertStringContainsString('get the collation utf8mb4_general_ci', (string)$notice);
        self::assertStringContainsString("would have given $named.", (string)$notice);
    }

    /**
     * @return iterable<string, array{array<string, string>, string|null}>
     */
    public static function provideOptions(): iterable
    {
        yield 'none' => [[], null];
        yield 'the same' => [['charset' => 'utf8mb4', 'collation' => 'utf8mb4_general_ci'], null];
        yield 'only the character set' => [['charset' => 'utf8mb4'], null];
        yield 'another collation' => [
            ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_520_ci', 'engine' => 'InnoDB'],
            'utf8mb4 utf8mb4_unicode_520_ci',
        ];
        yield 'by its older key' => [['collate' => 'utf8mb4_unicode_520_ci'], 'utf8mb4 utf8mb4_unicode_520_ci'];
        yield 'another character set' => [['charset' => 'latin1'], 'latin1'];
    }
}
