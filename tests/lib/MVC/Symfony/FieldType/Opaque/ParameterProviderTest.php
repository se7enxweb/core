<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MVC\Symfony\FieldType\Opaque;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Core\FieldType\Opaque\Value;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\CurrencyFormatter;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\MatrixParameterProvider;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\OptionParameterProvider;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\PriceParameterProvider;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\RatingParameterProvider;
use Ibexa\Core\MVC\Symfony\FieldType\View\ParameterProviderInterface;
use Ibexa\Core\MVC\Symfony\Locale\LocaleConverterInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @covers \Ibexa\Core\MVC\Symfony\FieldType\Opaque\StoredDataParameterProvider
 * @covers \Ibexa\Core\MVC\Symfony\FieldType\Opaque\CurrencyFormatter
 * @covers \Ibexa\Core\MVC\Symfony\FieldType\Opaque\MatrixParameterProvider
 * @covers \Ibexa\Core\MVC\Symfony\FieldType\Opaque\OptionParameterProvider
 * @covers \Ibexa\Core\MVC\Symfony\FieldType\Opaque\PriceParameterProvider
 * @covers \Ibexa\Core\MVC\Symfony\FieldType\Opaque\RatingParameterProvider
 */
final class ParameterProviderTest extends TestCase
{
    private const FIELD_ID = 42;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
    }

    /**
     * @dataProvider providePrices
     */
    public function testPrice(
        float $stored,
        ?string $vat,
        float $amount,
        ?float $vatPercent,
        bool $vatIncluded
    ): void {
        $this->connection->executeStatement('CREATE TABLE ezvattype (id INTEGER, name TEXT, percentage FLOAT)');
        $this->connection->executeStatement("INSERT INTO ezvattype VALUES (1, 'Std', 0), (2, 'High', 25)");

        $display = $this->getDisplay(
            new PriceParameterProvider($this->connection, $this->createCurrencyFormatter()),
            ['dataFloat' => $stored, 'dataText' => $vat]
        );

        self::assertNotNull($display);
        self::assertEqualsWithDelta($amount, $display['amount'], 0.001);
        self::assertSame($vatPercent, $display['vatPercent']);
        self::assertSame($vatIncluded, $display['vatIncluded']);
        self::assertSame('$' . number_format($amount, 2), $display['price']);
    }

    /**
     * @return iterable<string, array{float, string|null, float, float|null, bool}>
     */
    public function providePrices(): iterable
    {
        yield 'without VAT rate' => [19.99, '1,1', 19.99, 0.0, true];
        yield 'VAT included' => [100.0, '2,1', 100.0, 25.0, true];
        yield 'VAT added' => [100.0, '2,2', 125.0, 25.0, true];
        yield 'VAT depends on the country of the customer' => [100.0, '-1,2', 100.0, null, false];
        yield 'VAT type was removed' => [100.0, '9,2', 100.0, 0.0, true];
        yield 'no VAT data' => [5.0, '', 5.0, 0.0, true];
        yield 'nothing stored about VAT' => [5.0, null, 5.0, 0.0, true];
    }

    public function testPriceWithoutTheTableOfVatTypes(): void
    {
        $provider = new PriceParameterProvider($this->connection, $this->createCurrencyFormatter());

        $display = $this->getDisplay($provider, ['dataFloat' => 100.0, 'dataText' => '2,2']);

        self::assertNotNull($display);
        self::assertNull($display['vatPercent']);
        self::assertFalse($display['vatIncluded']);
    }

    /**
     * @dataProvider provideLocales
     */
    public function testCurrency(
        ?string $requestLocale,
        ?string $currency,
        string $expected
    ): void {
        $formatted = $this->createCurrencyFormatter($requestLocale, $currency)->format(1234.5, $this->createField([]));

        self::assertSame($expected, str_replace("\u{a0}", ' ', $formatted));
    }

    /**
     * @return iterable<string, array{string|null, string|null, string}>
     */
    public function provideLocales(): iterable
    {
        yield 'locale of the field' => [null, null, '$1,234.50'];
        yield 'locale of the site' => ['de_DE', null, '1.234,50 €'];
        yield 'locale without a country' => ['de', null, '$1,234.50'];
        yield 'configured currency' => ['de', 'EUR', '1.234,50 €'];
    }

    public function testRating(): void
    {
        $this->connection->executeStatement(
            'CREATE TABLE ezstarrating (contentobject_attribute_id INTEGER, rating_average FLOAT, rating_count INTEGER)'
        );
        $this->connection->executeStatement('INSERT INTO ezstarrating VALUES (42, 4.32, 27)');
        $provider = new RatingParameterProvider($this->connection);

        self::assertSame(['average' => 4.3, 'stars' => 4.5, 'count' => 27], $this->getDisplay($provider, []));

        $this->connection->executeStatement('UPDATE ezstarrating SET rating_count = 0');
        self::assertNull($this->getDisplay($provider, []));
    }

    public function testRatingWithoutItsTable(): void
    {
        self::assertNull($this->getDisplay(new RatingParameterProvider($this->connection), []));
    }

    public function testMatrix(): void
    {
        $xml = '<ezmatrix><name/><columns number="2"><column num="1" id="b">Value</column><column num="0" id="a">Name</column></columns>'
            . '<rows number="2"/><c>Weight</c><c>480 g</c><c>Size</c><c>&lt;b&gt;</c></ezmatrix>';

        self::assertSame(
            ['columns' => ['Name', 'Value'], 'rows' => [['Weight', '480 g'], ['Size', '<b>']]],
            $this->getDisplay(new MatrixParameterProvider(), ['dataText' => $xml])
        );
    }

    public function testMultiOption(): void
    {
        $xml = '<ezmultioption option_counter="2"><name>Look</name><multioptions>'
            . '<multioption id="1" name="Color" priority="1" default_option_id="1">'
            . '<option id="1" option_id="1" value="Red" additional_price=""/>'
            . '<option id="2" option_id="2" value="Blue" additional_price="5"/>'
            . '</multioption><multioption id="2" name="Empty" priority="2" default_option_id=""/></multioptions></ezmultioption>';

        self::assertSame(
            ['name' => 'Look', 'groups' => [['name' => 'Color', 'options' => [
                ['name' => 'Red', 'surcharge' => null],
                ['name' => 'Blue', 'surcharge' => '+$5.00'],
            ]]]],
            $this->getDisplay(
                new OptionParameterProvider('ezmultioption', $this->createCurrencyFormatter()),
                ['dataText' => $xml]
            )
        );
    }

    public function testOption(): void
    {
        $xml = '<ezoption><name><![CDATA[Size]]></name><options><option id="0" additional_price="0"><![CDATA[S]]></option></options></ezoption>';

        self::assertSame(
            ['name' => '', 'groups' => [['name' => 'Size', 'options' => [['name' => 'S', 'surcharge' => null]]]]],
            $this->getDisplay(
                new OptionParameterProvider('ezoption', $this->createCurrencyFormatter()),
                ['dataText' => $xml]
            )
        );
    }

    /**
     * @dataProvider provideUnreadableText
     */
    public function testUnreadableDataIsNotShown(?string $text): void
    {
        $formatter = $this->createCurrencyFormatter();
        $data = ['dataFloat' => null, 'dataText' => $text];

        self::assertNull($this->getDisplay(new MatrixParameterProvider(), $data));
        self::assertNull($this->getDisplay(new OptionParameterProvider('ezoption', $formatter), $data));
        self::assertNull($this->getDisplay(new OptionParameterProvider('ezmultioption', $formatter), $data));
        self::assertNull($this->getDisplay(new PriceParameterProvider($this->connection, $formatter), $data));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public function provideUnreadableText(): iterable
    {
        yield 'nothing' => [null];
        yield 'empty' => [''];
        yield 'broken XML' => ['<ezmatrix><columns number="2">'];
        yield 'JSON' => ['[{"a":"b"}]'];
        yield 'other XML' => ['<other/>'];
        yield 'matrix without a cell' => ['<ezmatrix><columns number="999999999"/><rows number="1"/></ezmatrix>'];
        yield 'empty options' => ['<ezmultioption option_counter="0"><name></name><multioptions/></ezmultioption>'];
    }

    public function testValueOfAnotherImplementationIsLeftAlone(): void
    {
        $field = new Field(['id' => self::FIELD_ID, 'value' => null, 'languageCode' => 'eng-US']);

        self::assertSame([], (new MatrixParameterProvider())->getViewParameters($field));
    }

    /**
     * @param array<string, mixed> $storedData
     *
     * @return array<string, mixed>|null
     */
    private function getDisplay(
        ParameterProviderInterface $provider,
        array $storedData
    ): ?array {
        return $provider->getViewParameters($this->createField($storedData))['display'] ?? null;
    }

    /**
     * @param array<string, mixed> $storedData
     */
    private function createField(array $storedData): Field
    {
        return new Field(['id' => self::FIELD_ID, 'value' => new Value($storedData), 'languageCode' => 'eng-US']);
    }

    private function createCurrencyFormatter(
        ?string $requestLocale = null,
        ?string $currency = null
    ): CurrencyFormatter {
        $localeConverter = $this->createMock(LocaleConverterInterface::class);
        $localeConverter->method('convertToPOSIX')->with('eng-US')->willReturn('en_US');
        $requestStack = new RequestStack();
        if ($requestLocale !== null) {
            $requestStack->push(new Request([], [], ['_locale' => $requestLocale]));
        }

        return new CurrencyFormatter($localeConverter, $requestStack, $currency);
    }
}
