<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MVC\Symfony\FieldType\Opaque;

use DOMElement;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;

/**
 * Gives the choices of an "ezoption" field (one group) or an "ezmultioption" field (several groups), with the
 * surcharge of each.
 */
final class OptionParameterProvider extends StoredDataParameterProvider
{
    private CurrencyFormatter $currencyFormatter;

    public function __construct(
        string $fieldTypeIdentifier,
        CurrencyFormatter $currencyFormatter
    ) {
        parent::__construct($fieldTypeIdentifier);

        $this->currencyFormatter = $currencyFormatter;
    }

    protected function getDisplay(
        array $storedData,
        Field $field
    ): ?array {
        $root = $this->loadXml($storedData['dataText'] ?? null);
        if ($root === null) {
            return null;
        }

        $nameElement = $root->getElementsByTagName('name')->item(0);
        $name = $nameElement !== null ? trim($nameElement->textContent) : '';

        $groups = [];
        if ($root->tagName === 'ezmultioption') {
            foreach ($root->getElementsByTagName('multioption') as $element) {
                $groups[] = [
                    'name' => $element->getAttribute('name'),
                    'options' => $this->getOptions($element, $field),
                ];
            }
        } else {
            $groups[] = ['name' => $name, 'options' => $this->getOptions($root, $field)];
            $name = '';
        }

        $groups = array_values(array_filter($groups, static function (array $group): bool {
            return $group['options'] !== [];
        }));

        return $groups !== [] ? ['name' => $name, 'groups' => $groups] : null;
    }

    /**
     * @return list<array{name: string, surcharge: string|null}>
     */
    private function getOptions(
        DOMElement $group,
        Field $field
    ): array {
        $options = [];
        foreach ($group->getElementsByTagName('option') as $option) {
            $surcharge = (float)$option->getAttribute('additional_price');
            $options[] = [
                'name' => $option->hasAttribute('value') ? $option->getAttribute('value') : $option->textContent,
                'surcharge' => $surcharge !== 0.0
                    ? ($surcharge > 0 ? '+' : '') . $this->currencyFormatter->format($surcharge, $field)
                    : null,
            ];
        }

        return $options;
    }
}
