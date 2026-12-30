<?php

/**
 * Survey only: puts the rows of a demo site on SQLite into the MongoDB database of the same project.
 * Run in the project directory: php copy_demo.php <SQLite file>
 */

declare(strict_types=1);

use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;

require getcwd() . '/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(getcwd() . '/.env');
$kernel = new App\Kernel($_SERVER['APP_ENV'], (bool)$_SERVER['APP_DEBUG']);
$kernel->boot();
$storage = $kernel->getContainer()->get('survey.storage');
$definitions = $kernel->getContainer()->get('survey.definitions');
$ids = $kernel->getContainer()->get('survey.ids');
assert($definitions instanceof CollectionDefinitions && $ids instanceof IdGenerator);
$mongo = $storage->getConnection();
$sqlite = new PDO('sqlite:' . $argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$left = [];
$failed = 0;
foreach ($sqlite->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
    $rows = $sqlite->query('SELECT * FROM "' . $table . '"')->fetchAll();
    try {
        if (str_ends_with($table, 'ml_incr')) {
            $ids->notice('ezurlalias_ml', 'id', max([0, ...array_map('intval', array_column($rows, 'id'))]));
            continue;
        }
        $collection = $storage->getCollection($table);
        if (!$definitions->has($collection)) {
            if ($rows !== []) {
                $left[] = $table . ' (' . count($rows) . ')';
            }
            continue;
        }
        $documents = array_map(static fn (array $row): array => $storage->toDocument($table, $row), $rows);
        $mongo->delete($collection, []);
        foreach (array_chunk($documents, 500) as $part) {
            $mongo->insertMany($collection, $part);
        }
        $counter = $definitions->getCounterField($collection);
        if ($counter !== null && $documents !== []) {
            $ids->notice($collection, $counter, max(array_map('intval', array_column($documents, $counter))));
        }
        if ($mongo->count($collection) !== count($rows)) {
            throw new RuntimeException($mongo->count($collection) . ' of ' . count($rows) . ' rows');
        }
    } catch (Throwable $e) {
        ++$failed;
        echo 'FAIL ', $table, ': ', get_class($e), ' ', substr($e->getMessage(), 0, 300), "\n";
    }
}
echo 'Tables without a collection: ', implode(', ', $left), "\n", $failed, " tables failed\n";
exit($failed === 0 ? 0 : 1);
