<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class ExponentialMediaAddressesTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function providePlatforms(): iterable
    {
        yield 'mysql' => ['mysql'];
        yield 'postgresql' => ['postgresql'];
        yield 'sqlite' => ['sqlite'];
    }

    /**
     * A new site must not send the messages of its forms, or the mails to its accounts, to somebody else.
     *
     * @dataProvider providePlatforms
     */
    public function testTheDemoUsesExampleAddresses(string $platform): void
    {
        $lines = $this->getLines($platform);
        $rows = $this->findInserts($lines, '(?:ibexa_user|ezuser)');
        self::assertCount(2, $rows);

        // also the recipients of the forms and the mail links of the texts
        preg_match_all('/[\w.+-]+@([\w-]+(?:\.[\w-]+)+)/', implode("\n", $lines), $matches);
        self::assertSame(['example.com'], array_values(array_unique($matches[1])));
    }

    /**
     * @return list<string>
     */
    private function getLines(string $platform): array
    {
        $file = dirname(__DIR__, 4) . '/data/' . $platform . '/media_data.sql';
        self::assertFileIsReadable($file);

        return explode("\n", (string) file_get_contents($file));
    }

    /**
     * @param list<string> $lines
     *
     * @return array<int, string> the INSERT statements into $table
     */
    private function findInserts(
        array $lines,
        string $table
    ): array {
        return array_filter(
            $lines,
            static fn (string $line): bool => (bool) preg_match('/^INSERT INTO [`"]' . $table . '[`"] /', $line)
        );
    }
}
