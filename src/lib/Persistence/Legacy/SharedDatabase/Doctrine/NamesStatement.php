<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * @internal
 */
final class NamesStatement extends AbstractStatementMiddleware
{
    /**
     * @param array<string, string> $names stored column => platform column
     */
    public function __construct(
        Statement $statement,
        private readonly array $names
    ) {
        parent::__construct($statement);
    }

    public function execute(): Result
    {
        return new NamesResult(parent::execute(), $this->names);
    }
}
