<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

use Doctrine\DBAL\Connection;

/**
 * SQLite. The rights are those of the user of the operating system that runs the check.
 *
 * @internal
 */
final class SqliteCheck implements SqlEngineCheck
{
    public function describe(Connection $connection): DatabaseDescription
    {
        return new DatabaseDescription(
            'SQLite',
            (string)$connection->fetchOne('SELECT sqlite_version()'),
            SupportLevel::Supported
        );
    }

    public function getOldestTestedVersion(DatabaseDescription $database): ?string
    {
        return null;
    }

    public function checkCharacterSet(Connection $connection): iterable
    {
        $encoding = (string)$connection->fetchOne('PRAGMA encoding');
        yield str_starts_with($encoding, 'UTF-')
            ? CheckResult::ok('character set', sprintf('The database uses %s.', $encoding))
            : CheckResult::error('character set', sprintf('The database uses %s.', $encoding));
    }

    public function checkRights(
        Connection $connection,
        CheckPurpose $purpose
    ): iterable {
        $path = (string)($connection->getParams()['path'] ?? '');
        if ($path === '' || $path === ':memory:') {
            yield CheckResult::warning(
                'file',
                'The database is in memory, and is gone when the process ends.',
                'Name a file in DATABASE_URL, for example sqlite:///%kernel.project_dir%/var/site.db.'
            );

            return;
        }

        $directory = dirname($path);
        $problems = [];
        if (!is_writable($path)) {
            $problems[] = $path;
        }
        // SQLite creates files beside the database while it saves
        if (!is_writable($directory)) {
            $problems[] = $directory;
        }
        if ($problems !== []) {
            yield CheckResult::error(
                'rights',
                sprintf('This user cannot write to %s. SQLite needs the file and its directory.', implode(' and ', $problems)),
                'Give the user of the web server the right to write to both.'
            );

            return;
        }

        yield CheckResult::ok(
            'rights',
            'The user that runs this check can write to the file and its directory. The user of the web server needs that too.'
        );
        yield CheckResult::ok('transactions', 'Every table can undo a failed save.');
    }
}
