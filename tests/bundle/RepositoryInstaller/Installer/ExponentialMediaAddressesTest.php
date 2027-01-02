<?php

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
    public function testFormsAndAccountsUseExampleAddresses(string $platform): void
    {
        $lines = $this->getLines($platform);
        $rows = $this->findInserts($lines, '(?:ibexa_user|ezuser)');
        self::assertCount(2, $rows);

        $emailFields = array_filter(
            $this->findInserts($lines, '(?:ibexa_content_field|ezcontentobject_attribute)'),
            static fn (string $line): bool => (bool) preg_match("/'(?:ibexa_email|ezemail)'/", $line)
        );
        self::assertNotEmpty($emailFields);

        $domains = [];
        foreach ([...$rows, ...$emailFields] as $row) {
            preg_match_all('/[\w.+-]+@([\w.-]+)/', $row, $matches);
            $domains = [...$domains, ...$matches[1]];
        }

        self::assertSame(['example.com'], array_values(array_unique($domains)));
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
    private function findInserts(array $lines, string $table): array
    {
        return array_filter(
            $lines,
            static fn (string $line): bool => (bool) preg_match('/^INSERT INTO [`"]' . $table . '[`"] /', $line)
        );
    }
}
