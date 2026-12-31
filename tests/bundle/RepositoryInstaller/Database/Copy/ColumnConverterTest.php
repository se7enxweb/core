<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Database\Copy;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\Types;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\ColumnConverter;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\UnfitValueException;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesInterface;
use Ibexa\Contracts\DoctrineSchema\Database\DatabasePlatformName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ColumnConverter::class)]
final class ColumnConverterTest extends TestCase
{
    /**
     * What the drivers return for the same value, and what SQLite may have stored for it.
     */
    #[DataProvider('provideForms')]
    public function testOneValueInDifferentFormsIsTheSame(
        string $type,
        mixed $first,
        mixed $second
    ): void {
        $converter = $this->createConverter($type);

        self::assertNotNull($converter->toComparable($first));
        self::assertSame($converter->toComparable($first), $converter->toComparable($second));
        self::assertSame($converter->toComparable($first), $converter->toComparable($converter->toTarget($second)));
    }

    /**
     * @return iterable<string, array{string, mixed, mixed}>
     */
    public static function provideForms(): iterable
    {
        yield 'integer and text' => [Types::INTEGER, 5, '5'];
        yield 'integer and number with a point' => [Types::INTEGER, -5, '-5.0'];
        yield 'integer with zeros in front' => [Types::INTEGER, 0, '-000'];
        yield 'largest integer' => [Types::BIGINT, PHP_INT_MAX, '9223372036854775807'];
        yield 'smallest integer' => [Types::BIGINT, PHP_INT_MIN, '-9223372036854775808'];
        yield 'boolean and integer' => [Types::BOOLEAN, true, 1];
        yield 'boolean and letter' => [Types::BOOLEAN, false, 'f'];
        yield 'float and text' => [Types::FLOAT, 0.1, '0.10'];
        yield 'float with an exponent' => [Types::FLOAT, 1.5e300, '1.5E+300'];
        yield 'float and integer' => [Types::FLOAT, 3.0, 3];
        yield 'negative zero' => [Types::FLOAT, 0.0, '-0'];
        yield 'decimal with zeros at the end' => [Types::DECIMAL, '12.5', '12.500'];
        yield 'decimal and integer' => [Types::DECIMAL, '100.00', 100];
        yield 'decimal and float' => [Types::DECIMAL, '-0.25', -0.25];
        yield 'date with a time' => [Types::DATE_MUTABLE, '1969-02-28', '1969-02-28 00:00:00'];
        yield 'time without a fraction' => [Types::DATETIME_MUTABLE, '1901-01-01 10:20:30', '1901-01-01T10:20:30.000000'];
        yield 'time with a time zone' => [Types::DATETIMETZ_MUTABLE, '2020-01-01 12:00:00+02', '2020-01-01 10:00:00+00:00'];
        yield 'json with other blanks and another order' => [Types::JSON, '{"b": 1, "a": [2, {}]}', '{"a":[2,{}],"b":1}'];
        yield 'uuid in capitals' => [Types::GUID, 'ab12', 'AB12'];
    }

    public function testAnEmptyListAndAnEmptyObjectOfJsonDiffer(): void
    {
        $converter = $this->createConverter(Types::JSON);

        self::assertNotSame($converter->toComparable('[]'), $converter->toComparable('{}'));
    }

    public function testBinaryDataStaysAsItIs(): void
    {
        $converter = $this->createConverter(Types::BLOB);
        $data = "\0\xFF\xFEabc'\\\n";
        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);
        fwrite($stream, $data);

        self::assertSame(ParameterType::LARGE_OBJECT, $converter->getParameterType());
        self::assertSame($data, $converter->toTarget($stream));
        // A row is read for the checksum and for the new database
        self::assertSame($data, $converter->toComparable($stream));
        self::assertSame('', $converter->toTarget(''));
    }

    #[DataProvider('provideTexts')]
    public function testTextStaysAsItIs(string $text): void
    {
        foreach ([Types::STRING, Types::TEXT] as $type) {
            $converter = $this->createConverter($type, target: DatabasePlatformName::PostgreSQL);

            self::assertSame($text, $converter->toTarget($text));
            self::assertSame($text, $converter->toComparable($text));
            self::assertSame(0, $converter->getEmptyTexts());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTexts(): iterable
    {
        yield 'empty' => [''];
        yield 'only blanks' => ['  '];
        yield 'number with a zero in front' => ['007'];
        yield 'characters of four bytes' => ["\u{1F600}\u{20BB7}"];
        yield 'line ends' => ["a\r\nb\n"];
    }

    #[DataProvider('provideUnfitValues')]
    public function testUnfitValueIsNamedWithoutItsContent(
        string $type,
        mixed $value,
        string $message,
        DatabasePlatformName $target = DatabasePlatformName::PostgreSQL
    ): void {
        $converter = $this->createConverter($type, target: $target);

        $this->expectException(UnfitValueException::class);
        $this->expectExceptionMessage($message);

        $converter->toTarget($value);
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed, 2: string, 3?: DatabasePlatformName}>
     */
    public static function provideUnfitValues(): iterable
    {
        yield 'NULL' => [Types::STRING, null, 'has no value (NULL), and the column needs one'];
        yield 'text as a number' => [Types::INTEGER, 'secret', 'is not a whole number'];
        yield 'empty text as a number' => [Types::INTEGER, '', 'is not a whole number'];
        yield 'large integer' => [Types::INTEGER, 2147483648, 'is a larger number than the column holds'];
        yield 'integer larger than 64 bits' => [Types::BIGINT, '9223372036854775808', 'is a larger number than the column holds'];
        yield 'two as a boolean' => [Types::BOOLEAN, 2, 'is neither yes nor no'];
        yield 'long text' => [Types::STRING, str_repeat("\u{E4}", 21), 'is longer than the 20 characters of the column'];
        yield 'broken text' => [Types::TEXT, "secret\xFF", 'is not valid UTF-8'];
        yield 'NUL in a text' => [Types::TEXT, "a\0b", 'has a NUL character, which PostgreSQL does not store'];
        yield 'exact decimal' => [Types::DECIMAL, '0.1234567', 'has more digits after the point than the column holds'];
        yield 'zero date' => [
            Types::DATETIME_MUTABLE,
            '0000-00-00 00:00:00',
            'is a date with a month or day of 0, which only MySQL and MariaDB know',
        ];
        yield 'text as a date' => [Types::DATE_MUTABLE, 'secret', 'is not a date or time in the usual form'];
        yield 'float too large for Oracle' => [
            Types::FLOAT,
            1.5e200,
            'is a larger or smaller number than Oracle stores',
            DatabasePlatformName::Oracle,
        ];
        yield 'float too small for Oracle' => [
            Types::FLOAT,
            -1.5e-200,
            'is a larger or smaller number than Oracle stores',
            DatabasePlatformName::Oracle,
        ];
        yield 'fraction of a second with a zone on Oracle' => [
            Types::DATETIMETZ_MUTABLE,
            '2020-01-01 10:20:30.5+02',
            'has a fraction of a second, which the column does not hold',
            DatabasePlatformName::Oracle,
        ];
        yield 'text as json' => [Types::JSON, 'secret', 'is not valid JSON', DatabasePlatformName::MySQL];
    }

    /**
     * SQLite holds what other databases refuse, so a copy into it takes it too.
     */
    public function testSqliteTakesTextOfAnyLength(): void
    {
        $text = str_repeat('a', 21);

        self::assertSame($text, $this->createConverter(Types::STRING)->toTarget($text));
    }

    public function testLongTextIsMeasuredInBytesOnMySql(): void
    {
        $column = Column::editor()->setUnquotedName('value')->setTypeName(Types::TEXT)->setLength(20)->create();
        $converter = new ColumnConverter(
            $column,
            $this->createCapabilities(DatabasePlatformName::SQLite),
            $this->createCapabilities(DatabasePlatformName::MySQL)
        );
        $text = str_repeat("\u{E4}", 10);

        self::assertSame($text, $converter->toTarget($text));

        $this->expectException(UnfitValueException::class);
        $this->expectExceptionMessage('is longer than the 20 bytes of the column');

        $converter->toTarget($text . 'a');
    }

    public function testToOracleEmptyTextsAreNull(): void
    {
        foreach ([true, false] as $isNotNull) {
            $converter = $this->createConverter(Types::STRING, target: DatabasePlatformName::Oracle, isNotNull: $isNotNull);

            self::assertSame('', $converter->toTarget(''));
            self::assertSame(1, $converter->getEmptyTexts());
            // Read from the old database, and from Oracle
            self::assertNull($converter->toComparable(''));
            self::assertNull($converter->toComparable(null));
            self::assertSame(' ', $converter->toComparable(' '));
        }
    }

    public function testToOracleANullThatIsNotAllowedIsNoEmptyText(): void
    {
        $this->expectException(UnfitValueException::class);

        $this->createConverter(Types::STRING, target: DatabasePlatformName::Oracle)->toTarget(null);
    }

    public function testFromOracleNullStaysNullWhereItIsAllowed(): void
    {
        $converter = $this->createConverter(Types::TEXT, source: DatabasePlatformName::Oracle, isNotNull: false);

        self::assertNull($converter->toTarget(null));
        self::assertSame(1, $converter->getEmptyTexts());
        self::assertNull($converter->toComparable(null));
    }

    public function testFromOracleNullIsAnEmptyTextWhereAValueIsNeeded(): void
    {
        $converter = $this->createConverter(Types::TEXT, source: DatabasePlatformName::Oracle);

        self::assertSame('', $converter->toTarget(null));
        self::assertSame(1, $converter->getEmptyTexts());
        self::assertSame($converter->toComparable(null), $converter->toComparable(''));
    }

    public function testFromOracleAMissingNumberIsNoEmptyText(): void
    {
        $converter = $this->createConverter(Types::INTEGER, source: DatabasePlatformName::Oracle);

        $this->expectException(UnfitValueException::class);

        $converter->toTarget(null);
    }

    /**
     * The driver for Oracle returns an empty text for NULL.
     */
    public function testFromOracleAnEmptyTextOfTheDriverIsNull(): void
    {
        foreach ([Types::TEXT, Types::JSON] as $type) {
            $converter = $this->createConverter($type, source: DatabasePlatformName::Oracle, isNotNull: false);

            self::assertNull($converter->toTarget(''));
            self::assertNull($converter->toComparable(''));
        }
        // Binary values have both there
        self::assertSame('', $this->createConverter(Types::BLOB, source: DatabasePlatformName::Oracle)->toTarget(''));
    }

    public function testToOracleAnEmptyBinaryValueIsNull(): void
    {
        $converter = $this->createConverter(Types::BLOB, target: DatabasePlatformName::Oracle, isNotNull: false);

        self::assertSame('', $converter->toTarget(''));
        self::assertNull($converter->toComparable(''));
        self::assertNull($converter->toComparable(null));

        $this->expectException(UnfitValueException::class);
        $this->expectExceptionMessage('is empty, which Oracle takes for no value (NULL), and the column needs one');
        $this->createConverter(Types::BLOB, target: DatabasePlatformName::Oracle)->toTarget('');
    }

    public function testToOracleAJsonValueThatIsNullIsTheSame(): void
    {
        $converter = $this->createConverter(Types::JSON, target: DatabasePlatformName::Oracle, isNotNull: false);

        self::assertNull($converter->toTarget(null));
        self::assertSame($converter->toComparable(null), $converter->toComparable(''));

        // An empty text in the old database is no JSON
        $this->expectException(UnfitValueException::class);
        $converter->toTarget('');
    }

    public function testToOracleAKeyCannotBeEmpty(): void
    {
        $converter = new ColumnConverter(
            Column::editor()->setUnquotedName('value')->setTypeName(Types::STRING)->setLength(20)->create(),
            $this->createCapabilities(DatabasePlatformName::SQLite),
            $this->createCapabilities(DatabasePlatformName::Oracle),
            true
        );
        self::assertSame('a', $converter->toTarget('a'));

        $this->expectException(UnfitValueException::class);
        $converter->toTarget('');
    }

    public function testToOracleTimesHaveADayAndZonesOneForm(): void
    {
        $converter = $this->createConverter(Types::TIME_MUTABLE, target: DatabasePlatformName::Oracle);
        self::assertSame('1900-01-01 10:20:30', $converter->toTarget('10:20:30'));
        self::assertSame($converter->toComparable('10:20:30'), $converter->toComparable('1900-01-01 10:20:30'));

        $converter = $this->createConverter(Types::DATETIMETZ_MUTABLE, target: DatabasePlatformName::Oracle);
        self::assertSame('2020-01-01 10:20:30 +00:00', $converter->toTarget('2020-01-01 12:20:30+02'));
        self::assertSame(
            $converter->toComparable('2020-01-01 12:20:30+02'),
            $converter->toComparable('2020-01-01 10:20:30 +00:00')
        );
    }

    public function testToOracleBinaryValuesWithALengthAreNoLongOnes(): void
    {
        self::assertSame(
            ParameterType::BINARY,
            $this->createConverter(Types::BINARY, target: DatabasePlatformName::Oracle)->getParameterType()
        );
        self::assertSame(
            ParameterType::LARGE_OBJECT,
            $this->createConverter(Types::BLOB, target: DatabasePlatformName::Oracle)->getParameterType()
        );
    }

    public function testFromOracleADayWithATimeIsNamed(): void
    {
        $converter = $this->createConverter(Types::DATE_MUTABLE, source: DatabasePlatformName::Oracle);
        self::assertSame('2020-01-01', $converter->toTarget('2020-01-01 00:00:00'));

        $this->expectException(UnfitValueException::class);
        $this->expectExceptionMessage('has a time, and the column is only for the day');
        $converter->toTarget('2020-01-01 10:20:30');
    }

    public function testSqlServerCountsAnEmojiAsTwoCharacters(): void
    {
        $text = str_repeat("\u{1F600}", 11);
        self::assertSame($text, $this->createConverter(Types::STRING, target: DatabasePlatformName::MySQL)->toTarget($text));

        $converter = $this->createConverter(Types::STRING, target: DatabasePlatformName::SQLServer);
        self::assertSame(str_repeat('ä', 20), $converter->toTarget(str_repeat('ä', 20)));
        $this->expectException(UnfitValueException::class);
        $converter->toTarget($text);
    }

    public function testFractionsOfASecondStayOnSqlServerOnly(): void
    {
        $value = '2020-01-01 10:20:30.987654';
        foreach ([Types::DATETIME_MUTABLE => '', Types::DATETIMETZ_MUTABLE => ' +02:00'] as $type => $zone) {
            $converter = $this->createConverter($type, DatabasePlatformName::SQLServer, DatabasePlatformName::PostgreSQL);
            self::assertSame('2020-01-01 10:20:30' . $zone, $converter->toTarget($value . $zone));
            self::assertSame(
                $converter->toComparable('2020-01-01 10:20:30' . $zone),
                $converter->toComparable($value . $zone)
            );
        }

        $converter = $this->createConverter(Types::DATETIME_MUTABLE, DatabasePlatformName::MySQL, DatabasePlatformName::SQLServer);
        self::assertSame($value, $converter->toTarget($value));

        $converter = $this->createConverter(Types::DATETIME_MUTABLE, DatabasePlatformName::MySQL, DatabasePlatformName::PostgreSQL);
        $this->expectException(UnfitValueException::class);
        $converter->toTarget($value);
    }

    private function createConverter(
        string $type,
        DatabasePlatformName $source = DatabasePlatformName::SQLite,
        DatabasePlatformName $target = DatabasePlatformName::SQLite,
        bool $isNotNull = true
    ): ColumnConverter {
        $editor = Column::editor()->setUnquotedName('value')->setTypeName($type)->setNotNull($isNotNull);
        if ($type === Types::STRING) {
            $editor->setLength(20);
        } elseif ($type === Types::DECIMAL) {
            $editor->setPrecision(20)->setScale(6);
        }

        return new ColumnConverter($editor->create(), $this->createCapabilities($source), $this->createCapabilities($target));
    }

    private function createCapabilities(DatabasePlatformName $name): DatabaseCapabilitiesInterface
    {
        $capabilities = self::createStub(DatabaseCapabilitiesInterface::class);
        $capabilities->method('getName')->willReturn($name);
        $capabilities->method('isEmptyStringNull')->willReturn($name === DatabasePlatformName::Oracle);

        return $capabilities;
    }
}
