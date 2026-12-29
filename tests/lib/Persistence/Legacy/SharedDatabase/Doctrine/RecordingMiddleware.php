<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * Stands for the driver of a database: remembers the statements that reach it.
 */
final class RecordingMiddleware implements Middleware
{
    /** @var string[] */
    public array $statements = [];

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this) extends AbstractDriverMiddleware {
            public function __construct(
                Driver $driver,
                private readonly RecordingMiddleware $recorder
            ) {
                parent::__construct($driver);
            }

            public function connect(
                #[\SensitiveParameter]
                array $params
            ): Connection {
                return new class(parent::connect($params), $this->recorder) extends AbstractConnectionMiddleware {
                    public function __construct(
                        Connection $connection,
                        private readonly RecordingMiddleware $recorder
                    ) {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        $this->recorder->statements[] = $sql;

                        return parent::prepare($sql);
                    }

                    public function query(string $sql): Result
                    {
                        $this->recorder->statements[] = $sql;

                        return parent::query($sql);
                    }

                    public function exec(string $sql): int | string
                    {
                        $this->recorder->statements[] = $sql;

                        return parent::exec($sql);
                    }
                };
            }
        };
    }
}
