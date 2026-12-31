<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;

/**
 * Oracle, where a database of the platform is a user with its tables.
 *
 * @internal
 */
final class OracleCheck implements SqlEngineCheck
{
    private const string OLDEST_TESTED_VERSION = '23';

    /** The only one that stores every character. What Oracle calls UTF8 has none of four bytes. */
    private const string CHARACTER_SET = 'AL32UTF8';

    /** The counter of a table is a sequence */
    private const array RIGHTS = ['CREATE TABLE', 'CREATE SEQUENCE'];

    public function describe(Connection $connection): DatabaseDescription
    {
        $version = $connection->getServerVersion();

        return $this->isAutonomous($connection)
            ? new DatabaseDescription('Oracle Autonomous Database', $version, SupportLevel::Untested)
            : new DatabaseDescription('Oracle', $version, SupportLevel::TestVersion);
    }

    public function getOldestTestedVersion(DatabaseDescription $database): ?string
    {
        return $database->product === 'Oracle' ? self::OLDEST_TESTED_VERSION : null;
    }

    public function checkCharacterSet(Connection $connection): iterable
    {
        $characterSet = (string)$connection->fetchOne(
            "SELECT VALUE FROM NLS_DATABASE_PARAMETERS WHERE PARAMETER = 'NLS_CHARACTERSET'"
        );
        yield $characterSet === self::CHARACTER_SET
            ? CheckResult::ok('character set', sprintf('The database uses %s.', $characterSet))
            : CheckResult::error(
                'character set',
                sprintf('The database uses %s, which cannot store every character.', $characterSet),
                'Create a new database with the character set AL32UTF8.'
            );

        $charset = (string)($connection->getParams()['charset'] ?? 'utf8');
        yield in_array(strtolower($charset), ['utf8', 'utf-8', 'utf8mb4', 'al32utf8'], true)
            ? CheckResult::ok('connection character set', 'The connection uses AL32UTF8.')
            : CheckResult::error(
                'connection character set',
                sprintf('The connection uses %s.', $charset),
                'Set "charset: utf8" for the connection in config/packages/doctrine.yaml, or remove the charset from DATABASE_URL.'
            );
    }

    /**
     * The tables belong to the user itself, who can always read them and save in them.
     */
    public function checkRights(
        Connection $connection,
        CheckPurpose $purpose
    ): iterable {
        if ($connection->fetchOne("SELECT SYS_CONTEXT('USERENV', 'DATABASE_ROLE') FROM DUAL") !== 'PRIMARY') {
            yield CheckResult::error(
                'read only',
                'The database can only be read, as a standby database.',
                'Use the address of the primary database.'
            );
        }

        $problems = false;
        $missing = array_diff(self::RIGHTS, $connection->fetchFirstColumn('SELECT PRIVILEGE FROM SESSION_PRIVS'));
        if ($missing !== []) {
            $problems = true;
            $message = sprintf('The user does not have the right %s.', implode(' and ', $missing));
            $remedy = sprintf('Have an administrator run GRANT %s TO ...', implode(', ', $missing));
            yield $purpose === CheckPurpose::Installation
                ? CheckResult::error('rights', $message, $remedy)
                : CheckResult::warning('rights', $message . ' The site works, but updates cannot add tables.', $remedy);
        }
        if (!$this->hasSpace($connection)) {
            $problems = true;
            yield CheckResult::error(
                'space',
                'The user must not store anything in its tablespace.',
                'Have an administrator run ALTER USER ... QUOTA UNLIMITED ON ..., with the default tablespace of the user.'
            );
        }
        if (!$problems) {
            yield CheckResult::ok('rights', 'The user can create and change tables, and save.');
        }

        yield CheckResult::ok('transactions', 'Every table can undo a failed save.');
    }

    /**
     * @throws Exception
     */
    private function hasSpace(Connection $connection): bool
    {
        return (int)$connection->fetchOne("SELECT COUNT(*) FROM SESSION_PRIVS WHERE PRIVILEGE = 'UNLIMITED TABLESPACE'") > 0
            || (int)$connection->fetchOne(
                'SELECT COUNT(*) FROM USER_TS_QUOTAS Q JOIN USER_USERS U ON U.DEFAULT_TABLESPACE = Q.TABLESPACE_NAME'
                . ' WHERE Q.MAX_BYTES <> 0'
            ) > 0;
    }

    private function isAutonomous(Connection $connection): bool
    {
        try {
            return (string)$connection->fetchOne("SELECT SYS_CONTEXT('USERENV', 'CLOUD_SERVICE') FROM DUAL") !== '';
        } catch (Exception) {
            // Older versions do not know the question
            return false;
        }
    }
}
