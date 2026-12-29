<?php

// Prints what the commands of Doctrine would run, on the database the suite left behind. No console events: no listener.
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Ibexa\Tests\Integration\SharedDatabase\TestKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

$_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = (string)getenv('DATABASE_URL');
$_ENV['SEARCH_ENGINE'] = $_SERVER['SEARCH_ENGINE'] = 'legacy';
$kernel = new TestKernel('test', true);
$kernel->boot();
$application = new Application($kernel);
foreach ([['doctrine:schema:drop', []], ['doctrine:schema:update', []]] as [$name, $options]) {
    $command = $application->find($name);
    foreach (array_slice($argv, 1) as $entityManager) {
        $tester = new CommandTester($command);
        $status = $tester->execute(['--dump-sql' => true, '--em' => $entityManager] + $options, ['interactive' => false]);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $tester->getDisplay()))));
        printf("== %s --dump-sql --em=%s: status %d, %d lines\n", $name, $entityManager, $status, count($lines));
        echo implode("\n", array_slice($lines, 0, 60)), "\n";
    }
}

// The command stops early without an entity of the project; with one it runs these statements next to those of the entity
$entityManager = $kernel->getContainer()->get('doctrine')->getManager('ibexa_default');
$statements = (new Doctrine\ORM\Tools\SchemaTool($entityManager))->getDropSchemaSQL([]);
printf("== The tables of the Platform in doctrine:schema:drop: %d statements\n", count($statements));
echo implode("\n", array_slice($statements, 0, 60)), "\n";
