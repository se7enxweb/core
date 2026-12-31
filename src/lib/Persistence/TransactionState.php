<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence;

/**
 * A transaction handler that knows whether its database connection is in a transaction, no matter who has started it.
 *
 * @internal
 */
interface TransactionState
{
    public function isTransactionActive(): bool;
}
