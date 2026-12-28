<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MVC\Symfony\FieldType\Opaque;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;

/**
 * Gives the price of an "ezprice" field, with VAT as Exponential shows it.
 *
 * Exponential stores the amount, the VAT type and whether the amount includes VAT ("<VAT type ID>,<1 or 2>"). The
 * discount rules for groups of customers are not applied, and the rate of the VAT type "determined by the country of
 * the customer" is unknown here: "vatPercent" is null then.
 */
final class PriceParameterProvider extends StoredDataParameterProvider
{
    private const string VAT_INCLUDED = '1';
    private const int VAT_TYPE_BY_COUNTRY = -1;

    private Connection $connection;

    private CurrencyFormatter $currencyFormatter;

    public function __construct(
        Connection $connection,
        CurrencyFormatter $currencyFormatter
    ) {
        parent::__construct('ezprice');

        $this->connection = $connection;
        $this->currencyFormatter = $currencyFormatter;
    }

    protected function getDisplay(
        array $storedData,
        Field $field
    ): ?array {
        if (!is_numeric($storedData['dataFloat'] ?? null)) {
            return null;
        }

        $amount = (float)$storedData['dataFloat'];
        [$vatType, $vatMode] = explode(',', (string)($storedData['dataText'] ?? ''), 2) + ['', ''];
        $vatIncluded = $vatMode === self::VAT_INCLUDED;
        $vatPercent = $vatType !== '' ? $this->loadVatPercent((int)$vatType) : 0.0;
        if (!$vatIncluded && $vatPercent !== null) {
            $amount *= 1 + $vatPercent / 100;
            $vatIncluded = true;
        }

        return [
            'amount' => $amount,
            'price' => $this->currencyFormatter->format($amount, $field),
            'vatIncluded' => $vatIncluded,
            'vatPercent' => $vatPercent,
        ];
    }

    private function loadVatPercent(int $vatTypeId): ?float
    {
        if ($vatTypeId === self::VAT_TYPE_BY_COUNTRY) {
            return null;
        }

        try {
            $percent = $this->connection->fetchOne('SELECT percentage FROM ezvattype WHERE id = ?', [$vatTypeId]);
        } catch (Exception $e) {
            return null;
        }

        // Exponential takes a VAT type that was removed for one of 0 %
        return (float)$percent;
    }
}
