# SQLite

Deutsch: [SQLite](ger-de/database-sqlite.md)

SQLite keeps the whole database in one file and needs no server. It fits small sites on one server, demos and
development. For the state of all databases see [Databases](databases.md).

## Requirements

- The PHP extension `pdo_sqlite`.
- A local disk. Do not put the file on a network drive.
- Write access to the file **and its directory** for the user of the web server. SQLite and the platform create files
  beside the database.
- For backups, the program `sqlite3`.

## New installation

1. Set the address in `.env.local`. This is the file `var/data.db` of the project:

   ```dotenv
   DATABASE_URL="sqlite:///%kernel.project_dir%/var/data.db"
   ```

   An absolute path has four slashes: `sqlite:////srv/data/site.db`.

2. Install, as the user of the web server:

   ```bash
   php bin/console exponential:install exponential-oss
   ```

   The command creates the file, the tables and the first content, asks for a new password for the user `admin`, and
   builds the search index. `exponential-media` instead of `exponential-oss` installs the demo site. It needs the package
   with the demo data and Exponential Platform Layouts.

3. Open the site and sign in.

In a script, `--no-interaction` answers all questions with the default. The password is not changed then: change it
yourself before the site is public.

## Settings

The package `se7enxweb/doctrine-schema` has a driver of its own for SQLite files. It works without any setting. These are
the defaults:

```yaml
# config/packages/ibexa_doctrine_schema.yaml
ibexa_doctrine_schema:
    sqlite:
        enabled: true
        wal: auto
        lock_directory: ''
        foreign_keys: false
        transaction_wait: 25
        cli_transaction_wait: 300
        statement_wait: 5000
        cli_statement_wait: 30000
```

| Setting | Meaning |
| --- | --- |
| `enabled` | `false` gives back the driver of Doctrine. So does the environment variable `EXP_SQLITE_DRIVER=off`. Saves can then be lost when several people save at once. |
| `wal` | In WAL mode, reading and saving do not block each other. `auto` switches it on for local disks, `on` for every disk, `off` never changes the mode. |
| `lock_directory` | Absolute path of the directory for the two lock files. Empty: beside the database. |
| `foreign_keys` | `true` makes SQLite check the foreign keys. Read [Foreign keys](#foreign-keys) first. |
| `transaction_wait` | Seconds a save waits for other saves, in a web request. |
| `cli_transaction_wait` | The same on the command line. |
| `statement_wait` | Milliseconds a single statement waits, in a web request. |
| `cli_statement_wait` | The same on the command line. |

After a change run `php bin/console cache:clear`.

### Several people saving at once

SQLite allows one save at a time. The driver lets the others wait in a queue, so that no save is lost. The queue uses two
small files, `<database>.writer-lock` and `<database>.writer-queue`. Do not delete them while the site is in use.

### Foreign keys

SQLite checks foreign keys only when it is told to. An existing database can hold rows that break them. This command
lists them. It has to print nothing before you set `foreign_keys: true`:

```bash
sqlite3 var/data.db "PRAGMA foreign_key_check"
```

Switch the check off while a migration changes tables. Doctrine creates a changed table again, and SQLite would delete
the rows that refer to it.

## Sharing the database with Exponential

The platform can use the SQLite file of an Exponential 6 installation. Set the address to that file and follow
[Using the database of an Exponential installation](exponential-database-adopt.md).

Line 6 has the command for it only in versions newer than 6.0.0.6, see
[Databases](databases.md#one-database-with-exponential-only-with-the-right-version).

- Both must be able to write to the file and its directory. Run them as the same user, or as users of one group.
- If `SQLiteLockDirectory` is set in Exponential, set `lock_directory` to the same directory, as an absolute path. Both
  then stand in one queue.
- Exponential up to 6.0.14 does not wait in the queue. While the platform saves, a save there can end with an error.
- `foreign_keys: true` applies to the platform only. Exponential goes on without the check.

## Backup

Do not copy only the database file while the site is running. In WAL mode a part of the data is in `<database>-wal`. This
command makes a complete copy, also while the site is running:

```bash
sqlite3 var/data.db ".backup '/srv/backup/data.db'"
```

Images and files are not in the database. Back up the storage directory as well.

To restore a copy:

1. Stop the site and everything else that uses the database.
2. Move the old database file away, and `<database>-wal` and `<database>-shm` with it if they exist.
3. Put the copy in place, with the owner and the permissions of the old file.
4. Clear the cache pool: `php bin/console cache:pool:clear ibexa.cache_pool`. Then start the site.

## Limits

- One save at a time. A site where many people save at once needs a database server.
- One server. Several web servers cannot share the file over a network drive.
- `exponential:reindex` runs in one process, unless you set `--processes` yourself.
- From its first statement on, a transaction holds up all other saves until it ends. Keep slow work in your own code
  outside of transactions.

## Common errors

| Message | What to do |
| --- | --- |
| `could not find driver` | Install or enable the PHP extension `pdo_sqlite`, for the web server and for the command line. |
| `unable to open database file` | Check the path, the number of slashes in `DATABASE_URL`, and the access to the directory. |
| `attempt to write a readonly database` | The user has no write access to the file or its directory. This happens after a command was run as `root`. Correct the owner. |
| `database is locked: the transaction could not start within 25 s; nothing was written` | Another process was saving for the whole time. Look for a long import or a program that hangs. Save again. |
| `database is locked: another connection of this same process has a transaction open on this database, so waiting could never end; finish that transaction first. Nothing was written` | Code in the project uses two connections to the same file at once. Use one, or end the first transaction before. |
| `database is locked: this connection has not finished reading an earlier result, and another process has written since; fetch all rows or free the result first. Nothing was written` | Code in the project reads a result and saves before it has read all rows. Read all rows first. |
| `the transaction is over and must be rolled back before anything else is written; it ended with: ...` | SQLite ended the transaction after an earlier error, for example a full disk. The end of the message names that error. |
| `SQLite: the lock file "..." cannot be opened, so the saves of this process do not stand in the queue of the other writers.` (in PHP's error log) | Give the lock files the owner and the permissions of the database, see below. |

```bash
chown --reference=data.db data.db.writer-lock data.db.writer-queue
chmod --reference=data.db data.db.writer-lock data.db.writer-queue
```

## Lines 5 and 4.6

What differs from line 6:

| | Line 5 | Line 4.6 |
| --- | --- | --- |
| First version of `se7enxweb/doctrine-schema` with the driver and its settings | 5.0.11.2 | 4.6.33.2 |
| `foreign_keys` | as in line 6 | does not exist |
| Types for `exponential:install` | as in line 6 | `exponential-oss` (the default) and `exponential-platform-dxp`. Both install the same |
| New password during the installation | is asked for | is not asked for. Change it before the site is public |
| `exponential:reindex` | always one process, if the index is in the database | several processes. Add `--processes=1` |
| Sharing the file with Exponential | [no](databases.md#one-database-with-exponential-only-with-the-right-version) | yes, from 4.6.33.5 on |

In line 4.6, tables of an older SQLite database can have a fault that prevents editing. A typical message is
`UNIQUE constraint failed: ezcontentobject_attribute.id`. From 4.6.33.8 on, this command lists such tables and changes
nothing:

```bash
php bin/console exponential:sqlite:repair-keys
```

With `--apply` it writes a copy of the database and repairs the tables. Read
[SQLite: tables that prevent editing](https://github.com/se7enxweb/core/blob/4.6/doc/sqlite-keys.md) first.
