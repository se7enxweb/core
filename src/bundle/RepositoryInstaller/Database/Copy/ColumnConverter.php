<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\Types;
use Exception;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesInterface;
use Ibexa\Contracts\DoctrineSchema\Database\DatabasePlatformName;
use JsonException;

/**
 * Takes the values of one column from one database to another, and gives them one form in which both sides can be
 * compared.
 *
 * The drivers return the same value in different ways, for example a boolean as true, 1 or "t", and SQLite stores any
 * value in any column. What the new column cannot hold is an error here, before the database changes it silently.
 *
 * Oracle stores an empty text as NULL. Both are the same in a comparison with Oracle, and {@see getEmptyTexts()} counts
 * them, as it counts empty binary values. From Oracle, NULL stays NULL in a column that takes it, and becomes an empty
 * text only in one that does not.
 *
 * @internal
 */
final class ColumnConverter
{
    private const array INTEGERS = [
        Types::SMALLINT => [-32768, 32767],
        Types::INTEGER => [-2147483648, 2147483647],
        Types::BIGINT => [PHP_INT_MIN, PHP_INT_MAX],
    ];

    private const array FLOATS = [Types::FLOAT, Types::SMALLFLOAT];

    private const array DECIMALS = [Types::DECIMAL, Types::NUMBER];

    private const array BINARIES = [Types::BLOB, Types::BINARY];

    private const array JSONS = [Types::JSON, Types::JSONB, Types::JSON_OBJECT, Types::JSONB_OBJECT];

    private const array DATES = [
        Types::DATE_MUTABLE,
        Types::DATE_IMMUTABLE,
        Types::DATETIME_MUTABLE,
        Types::DATETIME_IMMUTABLE,
        Types::TIME_MUTABLE,
        Types::TIME_IMMUTABLE,
        Types::DATETIME_UTC_MUTABLE,
        Types::DATETIME_UTC_IMMUTABLE,
    ];

    private const array DATES_WITH_ZONE = [Types::DATETIMETZ_MUTABLE, Types::DATETIMETZ_IMMUTABLE];

    private const array TIMES = [Types::TIME_MUTABLE, Types::TIME_IMMUTABLE];

    /** Oracle has no type for a time without a date. Doctrine gives it this one. */
    private const string DAY_OF_TIMES = '1900-01-01';

    /** The numbers of Oracle do not reach as far as a float */
    private const float ORACLE_SMALLEST_FLOAT = 1.0e-130;

    private const float ORACLE_LARGEST_FLOAT = 1.0e126;

    /** Oracle counts characters, and stores no more bytes than this */
    private const int ORACLE_TEXT_BYTES = 4000;

    private readonly string $type;

    private readonly bool $isSourceEmptyNull;

    private readonly bool $isTargetEmptyNull;

    private readonly DatabasePlatformName $target;

    /** Doctrine writes fractions of a second on SQL Server only */
    private readonly bool $isFractionCut;

    private int $emptyTexts = 0;

    /**
     * @param Column $column as it is in the new database
     * @param bool $isKey whether it is part of the primary key
     */
    public function __construct(
        private readonly Column $column,
        DatabaseCapabilitiesInterface $source,
        DatabaseCapabilitiesInterface $target,
        private readonly bool $isKey = false
    ) {
        $this->type = $column->getTypeName();
        $this->isSourceEmptyNull = $source->isEmptyStringNull();
        $this->isTargetEmptyNull = $target->isEmptyStringNull();
        $this->target = $target->getName();
        $this->isFractionCut = $source->getName() === DatabasePlatformName::SQLServer
            && $this->target !== DatabasePlatformName::SQLServer
            && in_array($this->type, [...self::DATES, ...self::DATES_WITH_ZONE], true);
    }

    public function getParameterType(): ParameterType
    {
        if ($this->type === Types::BINARY && $this->target === DatabasePlatformName::Oracle) {
            return ParameterType::BINARY;
        }

        return in_array($this->type, self::BINARIES, true) ? ParameterType::LARGE_OBJECT : ParameterType::STRING;
    }

    /**
     * To Oracle: the empty texts it stores as NULL. From Oracle: the values that were NULL there, which may have been
     * empty texts, or became one again.
     */
    public function getEmptyTexts(): int
    {
        return $this->emptyTexts;
    }

    /**
     * @throws UnfitValueException
     */
    public function toTarget(mixed $value): ?string
    {
        $value = $this->read($value);
        if ($value === null) {
            if ($this->isSourceEmptyNull && $this->isText()) {
                ++$this->emptyTexts;

                return $this->column->getNotnull() ? '' : null;
            }
            if ($this->column->getNotnull()) {
                throw new UnfitValueException('has no value (NULL), and the column needs one');
            }

            return null;
        }
        if ($value === '' && $this->isTargetEmptyNull && ($this->isText() || $this->isBinary())) {
            if ($this->isKey || ($this->isBinary() && $this->column->getNotnull())) {
                throw new UnfitValueException('is empty, which Oracle takes for no value (NULL), and the column needs one');
            }
            ++$this->emptyTexts;

            return $value;
        }

        $canonical = $this->toCanonical($value);
        $this->checkRange($value, $canonical);
        if ($this->target === DatabasePlatformName::Oracle && in_array($this->type, self::TIMES, true)) {
            return self::DAY_OF_TIMES . ' ' . $canonical;
        }
        if ($this->target === DatabasePlatformName::Oracle && in_array($this->type, self::DATES_WITH_ZONE, true)) {
            // It reads only the form the driver has set
            return substr($canonical, 0, (int)strpos($canonical, '.')) . ' +00:00';
        }

        // The canonical form of these is only for the comparison
        return $this->isText() || in_array($this->type, [...self::BINARIES, ...self::JSONS, ...self::DATES_WITH_ZONE], true)
            ? $value
            : $canonical;
    }

    /**
     * The value in the form in which both databases are compared.
     *
     * @throws UnfitValueException
     */
    public function toComparable(mixed $value): ?string
    {
        $value = $this->read($value);
        if ($value === null || ($value === '' && $this->isText() && ($this->isSourceEmptyNull || $this->isTargetEmptyNull))) {
            // Where the column takes no NULL, one from Oracle is written as an empty text
            return null;
        }
        if ($value === '' && $this->isTargetEmptyNull && ($this->isBinary() || in_array($this->type, self::JSONS, true))) {
            // The driver for Oracle returns an empty text for NULL in a column for JSON too
            return null;
        }

        return $this->toCanonical($value);
    }

    private function isText(): bool
    {
        return !isset(self::INTEGERS[$this->type])
            && $this->type !== Types::BOOLEAN
            && !in_array(
                $this->type,
                [
                    ...self::FLOATS,
                    ...self::DECIMALS,
                    ...self::BINARIES,
                    ...self::JSONS,
                    ...self::DATES,
                    ...self::DATES_WITH_ZONE,
                ],
                true
            );
    }

    private function isBinary(): bool
    {
        return in_array($this->type, self::BINARIES, true);
    }

    private function read(mixed $value): ?string
    {
        return match (true) {
            // The driver for Oracle returns an empty text for every NULL in a column for texts
            $value === '' && $this->isSourceEmptyNull && !$this->isBinary() => null,
            $value === null => null,
            is_string($value) => $this->isFractionCut
                ? (string)preg_replace('/(:\d\d:\d\d)\.\d+/', '$1', $value)
                : $value,
            is_bool($value) => $value ? '1' : '0',
            // With every digit, which (string) does not give
            is_float($value) => var_export($value, true),
            is_resource($value) => (string)stream_get_contents($value, -1, 0),
            is_scalar($value) => (string)$value,
            default => throw new UnfitValueException('is of a kind this command does not know'),
        };
    }

    private function toCanonical(string $value): string
    {
        if (isset(self::INTEGERS[$this->type])) {
            return $this->toInteger($value);
        }
        if ($this->type === Types::BOOLEAN) {
            return match (strtolower($value)) {
                't', 'true' => '1',
                'f', 'false' => '0',
                default => $this->toInteger($value),
            };
        }
        if (in_array($this->type, self::FLOATS, true)) {
            if (!is_numeric($value)) {
                throw new UnfitValueException('is not a number');
            }

            return (float)$value === 0.0 ? '0' : var_export((float)$value, true);
        }
        if (in_array($this->type, self::DECIMALS, true)) {
            return $this->toDecimal($value);
        }
        if (in_array($this->type, self::BINARIES, true)) {
            return $value;
        }
        if (in_array($this->type, self::JSONS, true)) {
            return $this->toJson($value);
        }
        if (in_array($this->type, self::DATES, true)) {
            return $this->toDate($value);
        }
        if (in_array($this->type, self::DATES_WITH_ZONE, true)) {
            return $this->toDateWithZone($value);
        }
        if ($this->type === Types::GUID) {
            return strtolower($value);
        }

        // Databases differ in whether they return the blanks a CHAR is filled up with
        return $this->column->getFixed() ? rtrim($value, ' ') : $value;
    }

    private function toInteger(string $value): string
    {
        // SQLite may have stored a whole number as 3.0
        if (preg_match('/^(-?)0*(\d+)(?:\.0+)?$/D', $value, $matches) !== 1) {
            throw new UnfitValueException('is not a whole number');
        }
        $number = ($matches[2] === '0' ? '' : $matches[1]) . $matches[2];
        if ((string)(int)$number !== $number) {
            throw new UnfitValueException('is a larger number than the column holds');
        }

        return $number;
    }

    private function toDecimal(string $value): string
    {
        if (stripos($value, 'e') !== false && is_numeric($value)) {
            $value = number_format((float)$value, $this->column->getScale(), '.', '');
        }
        if (preg_match('/^(-?)0*(\d+)(?:\.(\d*?)0*)?$/D', $value, $matches) !== 1) {
            throw new UnfitValueException('is not a decimal number');
        }
        $number = $matches[2] . (($matches[3] ?? '') === '' ? '' : '.' . $matches[3]);

        return $number === '0' ? '0' : $matches[1] . $number;
    }

    private function toJson(string $value): string
    {
        try {
            $data = json_decode($value, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);

            return json_encode(
                $this->sortKeys($data),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        } catch (JsonException) {
            throw new UnfitValueException('is not valid JSON');
        }
    }

    /**
     * The order of the keys means nothing, and some databases change it.
     */
    private function sortKeys(mixed $data): mixed
    {
        if (is_array($data)) {
            return array_map($this->sortKeys(...), $data);
        }
        if (!is_object($data)) {
            return $data;
        }

        $values = get_object_vars($data);
        ksort($values, SORT_STRING);

        return (object)array_map($this->sortKeys(...), $values);
    }

    private function toDate(string $value): string
    {
        // SQLite has no type for it and may hold anything
        if (preg_match('/^(\d{4}-\d\d-\d\d)?[ T]?(\d\d:\d\d)?(:\d\d)?(\.\d+)?$/D', $value, $matches) !== 1) {
            throw new UnfitValueException('is not a date or time in the usual form');
        }
        $date = $matches[1] ?? '';
        $time = $matches[2] ?? '';
        if (
            $date === self::DAY_OF_TIMES
            && $this->target === DatabasePlatformName::Oracle
            && in_array($this->type, self::TIMES, true)
        ) {
            $date = '';
        }
        if ($time !== '') {
            $time .= ($matches[3] ?? '') === '' ? ':00' : $matches[3];
            $time .= rtrim(rtrim($matches[4] ?? '', '0'), '.');
        }

        $isExpected = match ($this->type) {
            Types::DATE_MUTABLE, Types::DATE_IMMUTABLE => $date !== '' && in_array($time, ['', '00:00:00'], true),
            Types::TIME_MUTABLE, Types::TIME_IMMUTABLE => $date === '' && $time !== '',
            default => $date !== '',
        };
        if (!$isExpected) {
            throw new UnfitValueException(
                // A DATE of Oracle has both
                $this->isSourceEmptyNull && $date !== '' && in_array($this->type, [Types::DATE_MUTABLE, Types::DATE_IMMUTABLE], true)
                    ? 'has a time, and the column is only for the day'
                    : 'is not a date or time in the usual form'
            );
        }

        return match ($this->type) {
            Types::DATE_MUTABLE, Types::DATE_IMMUTABLE => $date,
            Types::TIME_MUTABLE, Types::TIME_IMMUTABLE => $time,
            default => $date . ' ' . ($time === '' ? '00:00:00' : $time),
        };
    }

    private function toDateWithZone(string $value): string
    {
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        } catch (Exception) {
            throw new UnfitValueException('is not a date or time in the usual form');
        }
    }

    private function checkRange(
        string $value,
        string $canonical
    ): void {
        if ($this->isText() || in_array($this->type, self::JSONS, true)) {
            $this->checkText($value);

            return;
        }

        // SQLite stores the values as they are
        if ($this->target === DatabasePlatformName::SQLite) {
            return;
        }
        if (isset(self::INTEGERS[$this->type])) {
            [$minimum, $maximum] = self::INTEGERS[$this->type];
            if ((int)$canonical < $minimum || (int)$canonical > $maximum) {
                throw new UnfitValueException('is a larger number than the column holds');
            }
        }
        if (
            $this->type === Types::BOOLEAN
            && $this->target !== DatabasePlatformName::MySQL
            && $canonical !== '0'
            && $canonical !== '1'
        ) {
            throw new UnfitValueException('is neither yes nor no');
        }
        if ($this->target === DatabasePlatformName::Oracle) {
            $this->checkRangeOfOracle($canonical);
        }
        if (in_array($this->type, self::DECIMALS, true) && strlen((string)strstr($canonical, '.')) - 1 > $this->column->getScale()) {
            throw new UnfitValueException('has more digits after the point than the column holds');
        }
        if (in_array($this->type, self::DATES, true)) {
            if ($this->target !== DatabasePlatformName::SQLServer && str_contains($canonical, '.')) {
                throw new UnfitValueException('has a fraction of a second, which the column does not hold');
            }
            if ($this->target !== DatabasePlatformName::MySQL && preg_match('/^\d{4}-00|^\d{4}-\d\d-00/', $canonical) === 1) {
                throw new UnfitValueException('is a date with a month or day of 0, which only MySQL and MariaDB know');
            }
        }
    }

    private function checkRangeOfOracle(string $canonical): void
    {
        if (in_array($this->type, self::FLOATS, true) && $canonical !== '0') {
            $size = abs((float)$canonical);
            // Also what is no number at all
            if (!($size >= self::ORACLE_SMALLEST_FLOAT && $size < self::ORACLE_LARGEST_FLOAT)) {
                throw new UnfitValueException('is a larger or smaller number than Oracle stores');
            }
        }
        if (in_array($this->type, self::DATES_WITH_ZONE, true) && !str_ends_with($canonical, '.000000')) {
            throw new UnfitValueException('has a fraction of a second, which the column does not hold');
        }
    }

    private function checkText(string $value): void
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new UnfitValueException('is not valid UTF-8');
        }
        if ($this->target === DatabasePlatformName::PostgreSQL && str_contains($value, "\0")) {
            throw new UnfitValueException('has a NUL character, which PostgreSQL does not store');
        }

        $length = $this->column->getLength();
        if (
            $this->target !== DatabasePlatformName::SQLite
            && $length !== null
            && in_array($this->type, [Types::STRING, Types::ASCII_STRING], true)
            && $this->countCharacters($value) > $length
        ) {
            throw new UnfitValueException(sprintf('is longer than the %d characters of the column', $length));
        }
        if (
            $this->target === DatabasePlatformName::Oracle
            && $this->type !== Types::TEXT
            && $this->isText()
            && strlen($value) > self::ORACLE_TEXT_BYTES
        ) {
            throw new UnfitValueException(sprintf('is longer than the %d bytes of the column', self::ORACLE_TEXT_BYTES));
        }
        // Counted in bytes: the long texts of several sizes of MySQL and MariaDB, and an indexed one of Oracle
        if (
            in_array($this->target, [DatabasePlatformName::MySQL, DatabasePlatformName::Oracle], true)
            && $length !== null
            && $this->type === Types::TEXT
            && strlen($value) > $length
        ) {
            throw new UnfitValueException(sprintf('is longer than the %d bytes of the column', $length));
        }
    }

    private function countCharacters(string $value): int
    {
        // An emoji counts as two on SQL Server
        return $this->target === DatabasePlatformName::SQLServer
            ? intdiv(strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')), 2)
            : mb_strlen($value, 'UTF-8');
    }
}
