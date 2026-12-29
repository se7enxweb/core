<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

/*
 * Prints what the names of Exponential cost per statement and on a page with many statements, without a database that
 * takes time itself: SQLite in memory.
 */

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;

require_once __DIR__ . '/../../vendor/autoload.php';

const PAGES = 50;

$createConnection = static function (bool $exponentialNames): Connection {
    $configuration = new Configuration();
    if ($exponentialNames) {
        $configuration->setMiddlewares([new NamesMiddleware(new ExponentialNames())]);
    }
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
    $connection->executeStatement('CREATE TABLE ibexa_content (id INTEGER PRIMARY KEY, content_type_id INTEGER, name TEXT, status INTEGER)');
    $connection->executeStatement('CREATE TABLE ibexa_content_version (id INTEGER PRIMARY KEY, contentobject_id INTEGER, version INTEGER, status INTEGER)');
    $connection->executeStatement('CREATE TABLE ibexa_content_type (id INTEGER, status INTEGER, identifier TEXT)');
    for ($id = 1; $id <= 50; ++$id) {
        $connection->insert('ibexa_content', ['id' => $id, 'content_type_id' => 1 + $id % 5, 'name' => 'n', 'status' => 1]);
        $connection->insert('ibexa_content_version', ['id' => $id, 'contentobject_id' => $id, 'version' => 1, 'status' => 1]);
        $connection->insert('ibexa_content_type', ['id' => $id, 'status' => 0, 'identifier' => 't' . $id]);
    }

    return $connection;
};

$renderPage = static function (
    Connection $connection,
    int $distinct
): void {
    for ($number = 0; $number < 200; ++$number) {
        $variant = 1 + $number % $distinct;
        $connection->fetchAllAssociative(
            'SELECT c.id AS content_id, c.content_type_id AS type_id, c.name AS content_name, v.version AS version_no, ' .
            't.identifier AS type_identifier FROM ibexa_content c ' .
            'INNER JOIN ibexa_content_version v ON v.contentobject_id = c.id AND v.version = c.status ' .
            'LEFT JOIN ibexa_content_type t ON t.id = c.content_type_id AND t.status = 0 ' .
            'WHERE c.id IN (' . implode(', ', array_fill(0, $variant, '?')) . ') AND v.status = 1 ORDER BY c.id ASC',
            range(1, $variant)
        );
    }
};

foreach ([20, 50] as $distinct) {
    $milliseconds = [];
    foreach ([false, true] as $exponentialNames) {
        $times = [];
        for ($page = 0; $page < PAGES; ++$page) {
            // Every request starts without translated statements
            $connection = $createConnection($exponentialNames);
            $start = hrtime(true);
            $renderPage($connection, $distinct);
            $times[] = (hrtime(true) - $start) / 1e6;
            $connection->close();
        }
        sort($times);
        $milliseconds[] = $times[intdiv(PAGES, 2)];
    }
    printf(
        "200 statements, %d different: %.2f ms without, %.2f ms with the names of Exponential, %.1f microseconds per new statement\n",
        $distinct,
        $milliseconds[0],
        $milliseconds[1],
        ($milliseconds[1] - $milliseconds[0]) * 1000 / $distinct
    );
}
