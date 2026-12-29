<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Closure;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * @internal
 */
final class NamesConnection extends AbstractConnectionMiddleware
{
    /**
     * @param Closure(): SqlTranslator $getTranslator
     */
    public function __construct(
        Connection $connection,
        private readonly Closure $getTranslator
    ) {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        $translated = ($this->getTranslator)()->translate($sql);
        $statement = parent::prepare($translated->sql);

        return $translated->resultNames === [] ? $statement : new NamesStatement($statement, $translated->resultNames);
    }

    public function query(string $sql): Result
    {
        $translated = ($this->getTranslator)()->translate($sql);
        $result = parent::query($translated->sql);

        return $translated->resultNames === [] ? $result : new NamesResult($result, $translated->resultNames);
    }

    public function exec(string $sql): int | string
    {
        return parent::exec(($this->getTranslator)()->translate($sql)->sql);
    }
}
