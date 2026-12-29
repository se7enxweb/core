<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Ibexa\DoctrineSchema\Database\Oracle\OracleMiddleware;
use Ibexa\DoctrineSchema\Database\SqlServer\SqlServerMiddleware;

return static function (ContainerConfigurator $container): void {
    if (!isset($_ENV['DATABASE_URL'])) {
        $_ENV['DATABASE_URL'] = 'sqlite://:memory:';
    }

    $container->extension('doctrine', [
        'dbal' => [
            'url' => '%env(DATABASE_URL)%',
            'logging' => false,
        ],
    ]);

    // the kernel has no DoctrineSchemaBundle, which puts the drivers of the repository in place
    foreach ([OracleMiddleware::class, SqlServerMiddleware::class] as $middleware) {
        if (class_exists($middleware)) {
            $container->services()
                ->set($middleware)
                ->tag('doctrine.middleware', ['priority' => $middleware::PRIORITY]);
        }
    }

    // Runs the tests on tables with the names of Exponential
    if (getenv('IBEXA_TEST_EXPONENTIAL_NAMES') === '1') {
        $container->extension('ibexa', ['shared_database' => ['names' => 'exponential']]);
    }
};
