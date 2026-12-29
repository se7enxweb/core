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
 * Gives the column names and the rows of an "ezmatrix" field that Exponential stored as XML.
 */
final class MatrixParameterProvider extends StoredDataParameterProvider
{
    public function __construct()
    {
        parent::__construct('ezmatrix');
    }

    protected function getDisplay(
        array $storedData,
        Field $field
    ): ?array {
        $matrix = $this->loadXml($storedData['dataText'] ?? null);
        if ($matrix === null) {
            return null;
        }

        $columnsElement = $matrix->getElementsByTagName('columns')->item(0);
        if (!$columnsElement instanceof DOMElement) {
            return null;
        }

        $cells = [];
        foreach ($matrix->getElementsByTagName('c') as $cell) {
            $cells[] = $cell->textContent;
        }

        $columnCount = (int)$columnsElement->getAttribute('number');
        if ($cells === [] || $columnCount < 1) {
            return null;
        }

        $names = [];
        foreach ($columnsElement->getElementsByTagName('column') as $column) {
            $names[(int)$column->getAttribute('num')] = $column->textContent;
        }

        // Not more columns than cells: the stored number is not to be trusted
        $columnCount = min($columnCount, count($cells));
        $columns = [];
        for ($number = 0; $number < $columnCount; ++$number) {
            $columns[] = $names[$number] ?? '';
        }

        return ['columns' => $columns, 'rows' => array_chunk($cells, $columnCount)];
    }
}
