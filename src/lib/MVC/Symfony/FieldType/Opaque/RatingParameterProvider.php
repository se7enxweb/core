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
 * Gives the average and the number of votes of an "ezsrrating" field, which Exponential counts in a table of its own.
 */
final class RatingParameterProvider extends StoredDataParameterProvider
{
    private Connection $connection;

    public function __construct(Connection $connection)
    {
        parent::__construct('ezsrrating');

        $this->connection = $connection;
    }

    protected function getDisplay(
        array $storedData,
        Field $field
    ): ?array {
        try {
            $rating = $this->connection->fetchAssociative(
                'SELECT rating_average, rating_count FROM ezstarrating WHERE contentobject_attribute_id = ?',
                [(int)$field->id]
            );
        } catch (Exception $e) {
            // The extension of the data type is not installed
            return null;
        }

        if ($rating === false || (int)$rating['rating_count'] < 1) {
            return null;
        }

        $average = (float)$rating['rating_average'];

        return [
            'average' => round($average, 1),
            'stars' => floor($average * 2 + 0.5) / 2,
            'count' => (int)$rating['rating_count'],
        ];
    }
}
