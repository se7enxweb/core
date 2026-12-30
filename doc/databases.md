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

## In preparation

A site cannot use these databases yet, with any release. The table shows what is already part of line 6.

| Database | What is there | What is missing |
| --- | --- | --- |
| SQL Server | The driver, in `se7enxweb/doctrine-schema`. Its own tests run on SQL Server 2022 | The installation and the changes to the core are in the open pull request [#162](https://github.com/se7enxweb/core/pull/162). There is no release with the driver |
| Oracle | The driver, in `se7enxweb/doctrine-schema`. Its own tests run on Oracle 18c XE and 23ai Free | The tests of the core are in the open pull request [#163](https://github.com/se7enxweb/core/pull/163), which needs #162. There is no release with the driver |
| [MongoDB](mongodb.md) | The storage of content, users, URLs and languages, and the search. Tested on MongoDB 5.0 and 8.0 | The storage is not connected to a site, and there is no installation |

`exponential:install` does not work on any of them.

## Other lines

| Database | Line 5: versions in the tests | Line 4.6: versions in the tests |
| --- | --- | --- |
| MySQL | 8.0, 8.4 | 8.0, 8.4 |
| MariaDB | none | none |
| PostgreSQL | 14, 18 | 14 |
| SQLite | the one that comes with PHP | the one that comes with PHP |
| One database with Exponential | no command for it | yes, with `exponential:database:adopt` |

SQL Server, Oracle and MongoDB exist in line 6 only. The guides describe line 6. Settings and commands of the other lines
can differ.

## Which one to choose

- **A new site:** MySQL, MariaDB or PostgreSQL.
- **A small site on one server, a demo or development:** SQLite. It needs no server.
- **A site next to an existing Exponential installation:** the database Exponential already uses, if it is in the first
  table. See [Using the database of an Exponential installation](exponential-database-adopt.md).

There is no command that moves a site from one database to another.

## The address of the database

All guides set the address in `DATABASE_URL`, in the file `.env.local` of the project:

```dotenv
DATABASE_URL="mysql://user:password@127.0.0.1:3306/database?serverVersion=8.4.0&charset=utf8mb4"
```

Encode special characters in the user name and the password as in every URL: `@` is `%40`, `/` is `%2F`, `#` is `%23`.
The projects of the platform read the address with `%env(resolve:DATABASE_URL)%`, where a percent sign has a meaning of
its own. Write it twice there: `%%40` instead of `%40`.
