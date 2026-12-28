<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\MVC\Symfony\FieldType\Opaque;

use DOMDocument;
use DOMElement;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Core\FieldType\Opaque\Type;
use Ibexa\Core\FieldType\Opaque\Value;
use Ibexa\Core\MVC\Symfony\FieldType\View\ParameterProviderInterface;

/**
 * Reads what Exponential stored in a field and gives the template the part a visitor may see, as "display".
 *
 * Only a field type with such a provider is shown, every other opaque field stays invisible. A value the provider
 * cannot read gives no "display", and the field is not shown either. Nothing is written.
 */
abstract class StoredDataParameterProvider implements ParameterProviderInterface
{
    private string $fieldTypeIdentifier;

    public function __construct(string $fieldTypeIdentifier)
    {
        $this->fieldTypeIdentifier = $fieldTypeIdentifier;
    }

    /**
     * @return array{display?: array<string, mixed>}
     */
    final public function getViewParameters(Field $field): array
    {
        $value = $field->value;
        $storedData = $value instanceof Value ? $value->getStoredData(new Type($this->fieldTypeIdentifier)) : null;
        $display = $storedData !== null ? $this->getDisplay($storedData, $field) : null;

        return $display !== null ? ['display' => $display] : [];
    }

    /**
     * @param array<string, mixed> $storedData
     *
     * @return array<string, mixed>|null null when there is nothing to show
     */
    abstract protected function getDisplay(
        array $storedData,
        Field $field
    ): ?array;

    final protected function loadXml(?string $xml): ?DOMElement
    {
        if ($xml === null || trim($xml) === '') {
            return null;
        }

        $document = new DOMDocument();
        $useErrors = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($useErrors);

        return $loaded ? $document->documentElement : null;
    }
}
