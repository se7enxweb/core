<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

/**
 * Asks the check for the configured database. The command, the installer and pages about the system use this one service.
 */
final readonly class DatabaseReadiness
{
    /**
     * @param iterable<DatabaseCheck> $checks
     */
    public function __construct(
        private iterable $checks
    ) {}

    public function check(CheckPurpose $purpose): ReadinessReport
    {
        foreach ($this->checks as $check) {
            if ($check->supports()) {
                $results = [];
                foreach ($check->check($purpose) as $result) {
                    $results[] = $result;
                }

                return new ReadinessReport($check->getDatabase(), $results);
            }
        }

        return new ReadinessReport(null, [
            CheckResult::error('database', 'The platform does not know the configured database.', 'Check DATABASE_URL.'),
        ]);
    }
}
