<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\MongoDb;

use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;

trait ShortTransactionsTrait
{
    /**
     * The server ends a transaction when its time is over, usually after a minute. Here after a few seconds.
     *
     * @param callable(): void $test
     */
    private function withShortTransactions(
        int $seconds,
        callable $test
    ): void {
        $url = (string)preg_replace(
            '#^(mongodb(?:\+srv)?://[^/]+)/[^?]*#',
            '$1/admin',
            (string)MongoDbDriver::getUrl($this->getRawDatabaseConnection())
        );
        $admin = new Connection(ConnectionSettings::fromUrl($url));
        $parameter = 'transactionLifetimeLimitSeconds';
        $limit = $admin->runOutsideTransaction(['getParameter' => 1, $parameter => 1])[0][$parameter];
        $admin->runOutsideTransaction(['setParameter' => 1, $parameter => $seconds]);
        try {
            $test();
        } finally {
            $admin->runOutsideTransaction(['setParameter' => 1, $parameter => $limit]);
        }
    }
}
