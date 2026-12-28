<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MVC\Symfony\FieldType\Opaque;

use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Core\MVC\Symfony\Locale\LocaleConverterInterface;
use NumberFormatter;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Formats an amount as Exponential does: the currency is not stored, it is the one of the country of the site's locale.
 */
class CurrencyFormatter
{
    private LocaleConverterInterface $localeConverter;

    private RequestStack $requestStack;

    private ?string $currency;

    /**
     * @param string|null $currency ISO 4217 code, for a site whose locale is of another country than its prices
     */
    public function __construct(
        LocaleConverterInterface $localeConverter,
        RequestStack $requestStack,
        ?string $currency = null
    ) {
        $this->localeConverter = $localeConverter;
        $this->requestStack = $requestStack;
        $this->currency = $currency;
    }

    public function format(
        float $amount,
        Field $field
    ): string {
        $locale = $this->getLocale($field);
        $currency = $this->currency ?? $this->getCurrency($locale);
        if ($currency !== null) {
            $formatted = (new NumberFormatter($locale, NumberFormatter::CURRENCY))->formatCurrency($amount, $currency);
        } else {
            $formatter = new NumberFormatter($locale, NumberFormatter::DECIMAL);
            $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, 2);
            $formatted = $formatter->format($amount);
        }

        return is_string($formatted) ? $formatted : number_format($amount, 2, '.', '');
    }

    /**
     * The locale of the request, or that of the field when the former names no country and so no currency.
     */
    private function getLocale(Field $field): string
    {
        $fieldLocale = (string)$this->localeConverter->convertToPOSIX($field->languageCode);
        $request = $this->requestStack->getCurrentRequest();
        $locale = $request !== null ? (string)$request->attributes->get('_locale') : '';
        if ($locale === '' || ($this->currency === null && $this->getCurrency($locale) === null)) {
            return $fieldLocale;
        }

        return $locale;
    }

    private function getCurrency(string $locale): ?string
    {
        if ($locale === '') {
            return null;
        }

        $currency = (string)(new NumberFormatter($locale, NumberFormatter::CURRENCY))->getTextAttribute(
            NumberFormatter::CURRENCY_CODE
        );

        return $currency !== '' && $currency !== 'XXX' ? $currency : null;
    }
}
