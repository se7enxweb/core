# Databases

Deutsch: [Datenbanken](ger-de/databases.md)

This page says which database the platform runs on, how well that is tested, and what is missing. It describes line 6.
The [other lines](#other-lines) have a table of their own.

## Three levels

| Level | Meaning |
| --- | --- |
| Supported | The tests of the platform run on this database for every change. |
| Test version | You can try it. Tests exist, but something important is missing or not tested. Not for a public site. |
| Untested | Nobody has tested it for the platform. It may work. |

A database that a site cannot use yet has no level. It is listed under [In preparation](#in-preparation).

## Line 6

| Database | Versions in the tests | Level | One database with Exponential | Guide |
| --- | --- | --- | --- | --- |
| MySQL | 8.0, 8.4 | Supported | Works the same way as on MariaDB, but only MariaDB is tested | [MySQL, MariaDB and PostgreSQL](database-mysql-postgresql.md) |
| MariaDB | 11.4 | Supported | Yes, tested on 11.4 | [MySQL, MariaDB and PostgreSQL](database-mysql-postgresql.md) |
| PostgreSQL | 14, 18 | Supported | Yes, tested on 18 | [MySQL, MariaDB and PostgreSQL](database-mysql-postgresql.md) |
| SQLite | the one that comes with PHP | Supported, for one server and one save at a time | Yes, tested | [SQLite](database-sqlite.md) |

Other versions of these databases are untested. The same goes for databases that speak the language of MySQL or
PostgreSQL, such as Percona Server, Amazon Aurora, TiDB, CockroachDB or YugabyteDB.

What is missing:

- **MySQL, MariaDB, PostgreSQL:** the platform does not set up reading from replicas.
- **SQLite:** publishing the same content in two processes at once is not part of the tests of the platform. The driver
  itself is tested with eight processes that save at the same time.

### One database with Exponential: only with the right version

| Line | Versions that can share a database with Exponential |
| --- | --- |
| 6 | newer than 6.0.0.6 |
| 5 | none |
| 4.6 | 4.6.33.5 and newer. Use 4.6.33.8 or newer, which also stops commands that would remove the tables of Exponential |

This is about an Exponential installation of its own. The Exponential inside Platform Legacy 5 and 6 works with the table
names of the platform.

**Do not use any other version on a database of Exponential, not even to try it.** The migrations of line 5 up to 5.1.5, and
of line 6 up to 6.0.0.5, can rename the tables of Exponential, which then stops working.

Version 6.0.0.6 cannot share a database either, but it protects one. On a database of Exponential these stop with a message:
the migrations, the commands of Doctrine that would remove tables, and `exponential:install` with every type. The message of
the installation ends with `Nothing was changed.`, and its exit status is 9. If the database also has a release entry of the
platform, this needs the setting `ibexa.shared_database.used_by_exponential: true`. From the version after 5.1.5 on, the
migrations of line 5 stop on such a database as well.

**Never run `exponential:install` there with line 5, or with line 6 up to 6.0.0.5.** The type `exponential-media` first
removes tables that Exponential uses too, such as those of the tags and of the collected information.

Line 4.6 refuses the installation from 4.6.33.5 on, because the database holds content. The option
`--delete-existing-content` skips this check and deletes the content of Exponential. Never use it there.

## In preparation

A live site cannot use these databases yet, with any release. The table shows what is already part of line 6.

| Database | What is there | What is missing |
| --- | --- | --- |
| [SQL Server](database-sqlserver.md) | The driver, in `se7enxweb/doctrine-schema`: use 6.0.0.6 or later. The changes to the core, for a new installation from version 6.0.0.9 on. The tests of both run on SQL Server 2022 | Tests of a site with demo content, with Exponential Platform Layouts or of the edition Nexus |
| [Oracle](database-oracle.md) | The driver, in `se7enxweb/doctrine-schema`: use 6.0.0.6 or later. Tested with Oracle 18c XE and Oracle AI Database 26ai Free (23.26.4). The changes to the core, from version 6.0.0.9 on. The core is tested with Oracle AI Database 26ai Free (23.26.4) | Tests of a site with demo content, with Exponential Platform Layouts or of the edition Nexus |
| [MongoDB](mongodb.md) | A test version: the storage of content, users, URLs and languages, the search, and the installation. It needs a version newer than 6.0.0.6. The complete tests run on MongoDB 8.0. On 5.0, the storage, the installation and complete sites are tested | Some parts of a site still need an SQL database, and [there are limits](mongodb.md#limits) |

From version 6.0.0.9 of the platform on, a new site can be installed on SQL Server and Oracle. It needs `se7enxweb/user`
6.0.0.4 or later and `se7enxweb/messenger` 6.0.0.3 or later. This was tested on SQL Server 2022 and Oracle AI Database
26ai Free (23.26.4), also with one new database for the platform and Exponential. Sharing a database needs the main
branch of Exponential. These were single tests. The tests of the core, which run with every change, cover less: they run
the migrations of the core, not those of other packages.

## Other lines

| Database | Line 5: versions in the tests | Line 4.6: versions in the tests |
| --- | --- | --- |
| MySQL | 8.0, 8.4 | 8.0, 8.4 |
| MariaDB | none | 11.4, only for a database shared with Exponential |
| PostgreSQL | 14, 18 | 14 |
| SQLite | the one that comes with PHP | the one that comes with PHP |
| One database with Exponential | no | yes, tested on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 14 |

SQL Server, Oracle and MongoDB exist in line 6 only. The guides describe line 6. Where the other lines
differ, the guide has a section "Lines 5 and 4.6".

## Which one to choose

- **A new site:** MySQL, MariaDB or PostgreSQL.
- **A small site on one server, a demo or development:** SQLite. It needs no server.
- **A site next to an existing Exponential installation:** the database Exponential already uses, if it is in the first
  table. See [Using the database of an Exponential installation](exponential-database-adopt.md).

To move an existing site of line 6 between MySQL, MariaDB, PostgreSQL and SQLite, use the command
`exponential:database:switch`. It copies the database into another, empty one, compares both, and only reads the old
one:

1. Back up the database and create an empty new one.
2. Put its address into the environment variable `TARGET_DATABASE_URL`, written like `DATABASE_URL`.
3. Run `php bin/console exponential:database:switch --dry-run`. It writes nothing and names values that would not fit.
4. Put the site into maintenance and run the command without `--dry-run`. At the end it says which settings to change.

Check constraints and the descending order of indexes are not copied. The tables of the platform have none; tables of
your own project may. Versions newer than 6.0.0.7 name the check constraints in the output.

MySQL, MariaDB and SQL Server usually take "a" and "A" for the same, PostgreSQL, SQLite and Oracle do not. If a unique index of
the old database holds both, the copy stops and names the table. The new database is not used then. Correct the values
in the old one and run the command again with `--resume`.

The command refuses MongoDB. Lines 5 and 4.6 do not have it.

### To and from SQL Server

Versions newer than 6.0.0.7 also copy to and from SQL Server, as a test version. Not for a public site. Up to 6.0.0.7
the command refuses it.

- **To SQL Server:** create the new database with `READ_COMMITTED_SNAPSHOT` on. Without it, whoever reads a page waits
  while somebody saves:

  ```sql
  CREATE DATABASE site;
  ALTER DATABASE site SET READ_COMMITTED_SNAPSHOT ON;
  ```

  A long text that is part of an index holds 840 characters there. The dry run names longer ones.
- **From SQL Server:** allow snapshots first, with `ALTER DATABASE site SET ALLOW_SNAPSHOT_ISOLATION ON`. The command
  then reads all tables as they were at one moment. Without it, the command says that a change during the copy can be in
  it by half.
- **From SQL Server to another database:** fractions of a second in dates are cut off, because the platform stores them on
  SQL Server only.
- **Indexes:** the condition of an index, its descending order and columns added with `INCLUDE` are not copied. The
  command names them.
- **With Exponential:** versions newer than 6.0.0.8 also copy a database shared with Exponential, with the option
  `--with-exponential`. The tests use the platform on the copy, not Exponential itself: try Exponential on the copy
  before you switch. Up to 6.0.0.8 the command refuses such a database.

### To and from Oracle

Versions newer than 6.0.0.8 also copy to and from Oracle, as a test version. Not for a public site. Up to 6.0.0.8 the
command refuses it. It needs `se7enxweb/doctrine-schema` newer than 6.0.0.5, the PHP extension `oci8`, and an address that
starts with `oci8://`. A database is a user with its tables there.

- **To Oracle:** an administrator creates the user first, in a database with the character set `AL32UTF8`:

  ```sql
  CREATE USER site IDENTIFIED BY "..." DEFAULT TABLESPACE users QUOTA UNLIMITED ON users;
  GRANT CREATE SESSION, CREATE TABLE, CREATE SEQUENCE TO site;
  ```

- **Empty texts:** Oracle takes an empty text for no value (`NULL`). The command says how many there are. It names an
  empty value in a primary key and does not copy it. In a unique index on several columns, two rows that are the same
  apart from a missing value are too many for Oracle.
- **Lengths:** a long text that is part of an index holds 3000 bytes there, and any other text with a length 4000. The
  dry run names longer ones.
- **From Oracle:** the counters for new ids go on up to 20 higher, because Oracle hands ids out in portions. No id is used
  twice. Fractions of a second, views, sequences of your own and indexes on a calculation are not copied. The command
  names them.
- **Long copies from Oracle:** Oracle keeps the old values of changed rows for a limited time only. If other users of the
  same database save much meanwhile, the copy stops with the error ORA-01555. Run it again with `--resume` when less is
  saved, or have an administrator raise `UNDO_RETENTION` and the size of the undo tablespace.
- **Not with Exponential:** the command refuses to copy a database shared with Exponential to or from Oracle.
- **Not with triggers that number rows:** if a trigger and a sequence number a table of your project on Oracle, the command
  stops before it copies anything, and names the table. It has no option to leave a table out, so the site stays on Oracle
  for now. Tables with an identity column are copied with their counter.

## Tables of your own project

Your project can have entities of its own, with tables next to those of the platform. Three commands of Doctrine compare
the whole database with these entities: `doctrine:migrations:diff`, `doctrine:schema:update` and `doctrine:schema:validate`.
No entity describes the tables of the platform. So these can be in the result, up to `DROP TABLE`.

In versions newer than 6.0.0.8, this setting leaves them out. We recommend it for new projects:

```yaml
# config/packages/ibexa.yaml
ibexa:
    orm:
        hide_platform_tables: true
```

- **Without the setting** the commands work as before. They write a warning to the error output when tables of the
  platform are compared. The result and the exit status stay the same.
- **All other commands** see every table, with or without the setting. The two that compare the tables of the platform are
  the exception, see below.
- **The table of the queue,** `ibexa_messenger_messages`, is left out like the others. Symfony keeps waiting jobs there.
- **A table of the platform that an entity of your project describes** stays in the comparison.
- **A table of your project without an entity** is treated as before: Doctrine drops it, or writes a migration that does.
  Give it an entity, or leave it out with `schema_filter` in the settings of Doctrine.
- **`--filter-expression`** of `doctrine:migrations:diff` replaces the setting. If the expression matches tables of the
  platform, a warning says so.
- **On a database shared with Exponential**, `doctrine:migrations:diff` and `doctrine:schema:update` do not run at all.

Read every migration before you run it. A `DROP TABLE` or `ALTER TABLE` for a table with `ibexa_` or `ez` at the
beginning of its name does not belong into a migration of your project.

Two commands of the platform compare its own tables with the database: `ibexa:doctrine:migrations:diff` and
`ibexa:doctrine:schema:dump-sql --compare`. In versions newer than 6.0.0.8 they leave out all other tables, with or without
the setting. **Up to 6.0.0.8 their result can contain `DROP TABLE` for the tables of your project and for
`doctrine_migration_versions` and `ibexa_doctrine_migration_versions`, which record the migrations: remove these lines
before you run it.** The option `--filter-expression` of `ibexa:doctrine:migrations:diff` replaces this too. If the
expression matches other tables, a warning says so.

A table that only an older version of the platform had is left out too, so these commands do not propose to remove it. That
is up to the migrations of the platform. So far they rename tables and remove none.

`doctrine:schema:drop` removes the tables of your entities, in versions newer than 6.0.0.8 with or without the setting.
**Up to 6.0.0.8 it removes the tables of the platform too, with all content.**

- **It also removes `ibexa_messenger_messages`, the table of the queue.** Symfony adds this table to those of the
  entities. It can hold jobs that are still waiting. Let the workers finish them first.
- **To remove every table on purpose,** run `php bin/console doctrine:schema:drop --full-database --force`. If the entity
  manager has no entities, Doctrine removes nothing, even with this option.

## The address of the database

All guides set the address in `DATABASE_URL`, in the file `.env.local` of the project:

```dotenv
DATABASE_URL="mysql://user:password@127.0.0.1:3306/database?serverVersion=8.4.0&charset=utf8mb4"
```

Encode special characters in the user name and the password as in every URL: `@` is `%40`, `/` is `%2F`, `#` is `%23`.
The projects of the platform read the address with `%env(resolve:DATABASE_URL)%`, where a percent sign has a meaning of
its own. Write it twice there: `%%40` instead of `%40`.
