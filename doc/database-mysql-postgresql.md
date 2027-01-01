# MySQL, MariaDB and PostgreSQL

Deutsch: [MySQL, MariaDB und PostgreSQL](ger-de/database-mysql-postgresql.md)

These three are the usual databases for a site. This page covers the installation and three helpers: opening a lost
connection again, repeating a statement after a deadlock, and logging slow statements. For the state of all databases see
[Databases](databases.md).

## Requirements

| Database | PHP extension | Versions in the tests |
| --- | --- | --- |
| MySQL | `pdo_mysql` | 8.0, 8.4 |
| MariaDB | `pdo_mysql` | 11.4 |
| PostgreSQL | `pdo_pgsql` | 14, 18 |

Doctrine, which the platform uses, calls MySQL before 8.4 and MariaDB before 10.11 outdated. Choose a newer version for a
new site.

## New installation

1. Create a user and an empty database. On MySQL and MariaDB:

   ```sql
   CREATE DATABASE site CHARACTER SET utf8mb4;
   CREATE USER 'site'@'localhost' IDENTIFIED BY 'a-long-password';
   GRANT ALL PRIVILEGES ON site.* TO 'site'@'localhost';
   ```

   On PostgreSQL:

   ```sql
   CREATE ROLE site LOGIN PASSWORD 'a-long-password';
   CREATE DATABASE site OWNER site ENCODING 'UTF8' TEMPLATE template0;
   ```

2. Set the address in `.env.local`. Name the version of your server:

   ```dotenv
   # MySQL
   DATABASE_URL="mysql://site:a-long-password@127.0.0.1:3306/site?serverVersion=8.4.0&charset=utf8mb4"
   # MariaDB
   DATABASE_URL="mysql://site:a-long-password@127.0.0.1:3306/site?serverVersion=11.4.0-MariaDB&charset=utf8mb4"
   # PostgreSQL
   DATABASE_URL="postgresql://site:a-long-password@127.0.0.1:5432/site?serverVersion=18&charset=utf8"
   ```

   Keep only one of the three. For special characters in the password see
   [The address of the database](databases.md#the-address-of-the-database).

3. Install, as the user of the web server:

   ```bash
   php bin/console exponential:install exponential-oss
   ```

   The command creates the tables and the first content, asks for a new password for the user `admin`, and builds the
   search index. `exponential-media` instead of `exponential-oss` installs the demo site. It needs the package with the
   demo data and Exponential Platform Layouts.

4. Open the site and sign in.

In a script, `--no-interaction` answers all questions with the default. The password is not changed then: change it
yourself before the site is public.

## Settings

The three helpers are off by default. They need `se7enxweb/doctrine-schema` **6.0.0.3 or newer**, which
needs version 6.0.0.6 or newer of the platform. These are the defaults:

```yaml
# config/packages/ibexa_doctrine_schema.yaml
ibexa_doctrine_schema:
    connection:
        reconnect: false
        deadlock_retries: 0
        deadlock_retry_wait: 50
        slow_query_threshold: 0
```

| Setting | Meaning |
| --- | --- |
| `reconnect` | `true` opens a lost connection again. |
| `deadlock_retries` | How often a single statement is sent again after a deadlock. `0`: never. |
| `deadlock_retry_wait` | Milliseconds between two tries. |
| `slow_query_threshold` | Logs statements that take this many milliseconds or more. `0`: none. |

They apply to all connections of the project. After a change run `php bin/console cache:clear`.

### Reconnect

A server closes connections that were idle for a long time, and all of them when it restarts. This matters for processes
that run for a long time, such as the workers of a message queue.

With `reconnect: true` the platform opens the connection again and repeats a `SELECT` that failed, once. When no statement
was sent for 5 seconds, it checks the connection first.

- A **change** that fails with the connection is not repeated. Nobody can know whether it arrived. The error is
  reported.
- Nothing is repeated **inside a transaction**.
- The new connection starts empty. Session variables, temporary tables and locks taken with `GET_LOCK` or
  `pg_advisory_lock` are gone. Leave `reconnect` off if your code relies on them outside of a transaction.

### Deadlock retries

In a deadlock, two processes wait for each other. The database ends one of them and takes its change back. With
`deadlock_retries: 3` the platform sends that statement up to three times again.

This applies to **single statements outside of a transaction** only. The platform saves content in transactions. A
deadlock there is still reported, and the person has to save again.

### Slow query log

Set the threshold while you look for the cause of slow pages, for example:

```yaml
ibexa_doctrine_schema:
    connection:
        slow_query_threshold: 1000
```

Each slow statement gives a warning in the log channel `doctrine`: `Slow database statement: 1240 ms`. The statement is
part of the entry. Its values are left out, because they can be personal.

Whether warnings reach a log file depends on the project. A handler of its own makes sure of it:

```yaml
# config/packages/monolog.yaml
monolog:
    handlers:
        database:
            type: stream
            path: '%kernel.logs_dir%/database.log'
            level: notice
            channels: [doctrine]
```

With the level `notice` the file also shows when a connection was opened again or a statement was repeated.

## Sharing the database with Exponential

The platform can use the database of an Exponential 6 installation. Set the address to that database and follow
[Using the database of an Exponential installation](exponential-database-adopt.md).

Line 6 has the command for it only in versions newer than 6.0.0.6, see
[Databases](databases.md#one-database-with-exponential-only-with-the-right-version).

Exponential 6.0.14 and earlier do not keep everything that the platform stores, such as keywords: read
[What Exponential does not keep](exponential-settings.md#what-exponential-does-not-keep) first.

- Tested are MariaDB 11.4 and PostgreSQL 18.
- MySQL and MariaDB save each step of `exponential:database:adopt --apply` on its own. If a run stops half way, run it
  again. PostgreSQL takes the whole run back.
- On MySQL and MariaDB, in versions newer than 6.0.0.8, the new tables get the collation of the content table
  (`ezcontentobject`) if it is in `utf8mb4`. The command says so when the options for new tables name another one.
  Tables that exist keep theirs; `exponential:database:check` lists those with another collation.
- The settings above apply to the platform only. Exponential has settings of its own.

## Backup

MySQL and MariaDB, while the site is running:

```bash
mysqldump --single-transaction --routines --triggers -u site -p site > site.sql
```

On newer versions of MariaDB the program is called `mariadb-dump`.

PostgreSQL:

```bash
pg_dump -Fc -h 127.0.0.1 -U site site > site.dump
```

Images and files are not in the database. Back up the storage directory as well. After you have restored a database, clear
the cache pool: `php bin/console cache:pool:clear ibexa.cache_pool`.

## Limits

- The platform does not set up reading from replicas.
- The slow query log measures the time until the database answers. Reading many rows afterwards does not count.
- A text with several statements is never repeated.

## Common errors

| Message | What to do |
| --- | --- |
| `could not find driver` | Install or enable `pdo_mysql` or `pdo_pgsql`, for the web server and for the command line. |
| `The configured database '...' does not exist or cannot be created (...)` | The installation could not reach the server or create the database. The text in brackets says why. Check `DATABASE_URL` and the rights of the user. |
| `The database holds 12 content items, which an installation would delete. Nothing was changed.` | The database is in use. Check `DATABASE_URL`. To share it with Exponential use `exponential:database:adopt`. |
| `[public/ \| public/var] is not writable` | Run the command in the directory of the project, as a user who can write to `public/var`. |
| `Unrecognized option "connection" under "ibexa_doctrine_schema"` | The installed `se7enxweb/doctrine-schema` is too old for the three helpers. Update it or remove the setting. |
| `MySQL server has gone away`, `Lost connection to MySQL server`, `server closed the connection unexpectedly` | The connection was lost. In a long-running process switch `reconnect` on. |
| `Deadlock found when trying to get lock; try restarting transaction`, `deadlock detected` | Save again. If it happens often, look for imports that run at the same time. |

## Lines 5 and 4.6

What differs from line 6:

| | Line 5 | Line 4.6 |
| --- | --- | --- |
| Versions in the tests | MySQL 8.0 and 8.4, PostgreSQL 14 and 18 | MySQL 8.0 and 8.4, PostgreSQL 14. MariaDB 11.4 only for a database shared with Exponential |
| The three helpers (`connection:`) | do not exist | do not exist |
| Types for `exponential:install` | as in line 6 | `exponential-oss` (the default) and `exponential-platform-dxp`. Both install the same |
| New password during the installation | is asked for | is not asked for. Change it before the site is public |
| Installation on a database that holds content | is not refused | is refused from 4.6.33.5 on |
| Sharing the database with Exponential | [no](databases.md#one-database-with-exponential-only-with-the-right-version) | yes, from 4.6.33.5 on. Tested on MySQL 8.4, MariaDB 11.4 and PostgreSQL 14 |

Where the installation is not refused, it asks
`Running this command will delete data in all Ibexa generated tables. Continue?`. With `--no-interaction` the answer is yes.
Line 6 up to 6.0.0.5 asks the same and does not refuse either. Version 6.0.0.6 refuses only a database that Exponential uses.
Check `DATABASE_URL` before you start.

When the database cannot be reached, line 4.6 names the file `app/config/parameters.yml`. The address is in `.env.local`
there as well.
