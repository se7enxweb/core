<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase\MongoDb;

use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;
use RuntimeException;

/**
 * The documents as they are, without a kernel in between.
 */
final class StoredDocuments
{
    private readonly Manager $manager;

    private readonly string $database;

    public function __construct(string $url)
    {
        $this->manager = new Manager($url);
        $this->database = trim((string)parse_url($url, PHP_URL_PATH), '/');
        if ($this->database === '') {
            throw new RuntimeException('DATABASE_URL names no database');
        }
    }

    /**
     * MongoDB compares numbers whatever their size, but a number never with a text. All numbers are one type here.
     *
     * @param array<string, mixed> $filter
     *
     * @return array<string, list<string>> the types of each field, sorted
     */
    public function getTypes(
        string $collection,
        array $filter
    ): array {
        $number = ['$in' => ['$type', ['int', 'long', 'double', 'decimal']]];
        $rows = $this->aggregate($collection, [
            ['$match' => (object)$filter],
            ['$project' => ['fields' => ['$objectToArray' => '$$ROOT']]],
            ['$unwind' => '$fields'],
            ['$match' => ['fields.k' => ['$ne' => '_id']]],
            ['$project' => ['name' => '$fields.k', 'type' => ['$type' => '$fields.v']]],
            ['$project' => ['name' => 1, 'type' => ['$cond' => [$number, 'number', '$type']]]],
            ['$group' => ['_id' => '$name', 'types' => ['$addToSet' => '$type']]],
        ]);
        $types = [];
        foreach ($rows as $row) {
            sort($row['types']);
            $types[$row['_id']] = $row['types'];
        }
        ksort($types);

        return $types;
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return list<mixed> sorted
     */
    public function getValues(
        string $collection,
        string $field,
        array $filter = []
    ): array {
        $values = array_column(
            $this->aggregate($collection, [['$match' => (object)$filter], ['$project' => ['value' => '$' . $field]]]),
            'value'
        );
        sort($values);

        return $values;
    }

    /**
     * @param list<array<string, mixed>> $pipeline
     *
     * @return list<array<string, mixed>>
     */
    private function aggregate(
        string $collection,
        array $pipeline
    ): array {
        $cursor = $this->manager->executeCommand($this->database, new Command([
            'aggregate' => $collection,
            'pipeline' => $pipeline,
            'cursor' => (object)[],
        ]));
        $cursor->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);

        return array_values($cursor->toArray());
    }
}
