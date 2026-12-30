<?php
require getcwd().'/vendor/autoload.php';
$c = getenv('REPO') === 'user' ? 'Ibexa\Tests\Integration\User\IbexaTestKernel' : 'Ibexa\Tests\Integration\Core\TestKernel';
$k = new $c('test', false);
(new Symfony\Bundle\FrameworkBundle\Console\Application($k))->run();
