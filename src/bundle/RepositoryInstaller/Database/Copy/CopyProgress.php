<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

/**
 * Is told what happens while a database is copied.
 */
interface CopyProgress
{
    public function startStep(string $title): void;

    /**
     * @param string $state for example "copied, equal"
     */
    public function finishTable(
        string $table,
        int $rows,
        string $state
    ): void;
}
