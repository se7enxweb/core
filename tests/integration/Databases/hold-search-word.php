<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

use Doctrine\DBAL\Exception\DeadlockException;
use Ibexa\Tests\Integration\Databases\TestDatabase;

// The second process of SearchIndexDeadlockTest: hold-search-word.php ENGINE PURPOSE. Holds the word "zzz", and asks for
// the word "aaa" when the other process has that one and waits for "zzz". Exit status 2: the database chose this process
// to give up, and not the other one.

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

const SECONDS_UNTIL_THE_OTHER_WAITS = 3;

$database = TestDatabase::get($_SERVER['argv'][1], $_SERVER['argv'][2]);
$connection = $database->connect();
if ($database->isPostgreSql()) {
    // Who waits this long looks for a deadlock, and gives up. The other process does so after four seconds.
    $connection->executeStatement("SET deadlock_timeout = '60s'");
} elseif ($database->isSqlServer()) {
    $connection->executeStatement('SET DEADLOCK_PRIORITY HIGH');
}
$connection->beginTransaction();
// MySQL and MariaDB let the process give up that has changed less. New rows: an UPDATE could hold "aaa" as well.
for ($number = 1; $number <= 200; ++$number) {
    $connection->insert('ibexa_search_word', ['word' => 'filler' . $number, 'object_count' => 1]);
}
$connection->executeStatement("UPDATE ibexa_search_word SET object_count = object_count + 100 WHERE word = 'zzz'");
echo "holds zzz\n";
sleep(SECONDS_UNTIL_THE_OTHER_WAITS);
try {
    $connection->executeStatement("UPDATE ibexa_search_word SET object_count = object_count + 100 WHERE word = 'aaa'");
    $connection->commit();
} catch (DeadlockException $e) {
    echo $e->getMessage(), "\n";
    exit(2);
}
