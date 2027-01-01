# SQL Server

Deutsch: [SQL Server](ger-de/database-sqlserver.md)

**SQL Server is in preparation and not supported yet.** You can try it with a copy of your data, not on a public site. The
tests of the platform run on SQL Server 2022. For the state of all databases see [Databases](databases.md).

**A new site can be installed from version 6.0.0.9 of the platform on.** It needs `se7enxweb/user` 6.0.0.4 or later and
`se7enxweb/messenger` 6.0.0.3 or later. In a test, a new site of the edition DXP was installed on SQL Server 2022 and
used in a browser.

**One database for the platform and Exponential** was tested too, from 6.0.0.9 on: a new installation of Exponential,
then `exponential:database:adopt --apply`, then saving and reading on both sides in turns. It needs the main branch of
Exponential.

Not tested yet:

- any other version of SQL Server. The driver is written for 2017 and later
- Azure SQL Database and Azure SQL Managed Instance
- the search with Solr on a site with SQL Server
- a database shared with Exponential that already has older content, or more than 62 languages
- a new site of the edition Nexus, one with demo content, and one with Exponential Platform Layouts
- encrypted connections with a checked certificate, and reading from replicas

## Requirements

- SQL Server 2022.
- The PHP extension `sqlsrv`. The extension `pdo_sqlsrv` is not enough.
- The ODBC driver of Microsoft. The tests use version 18 (`msodbcsql18`).
- Version **6.0.0.9 or later** of the platform, `se7enxweb/doctrine-schema` **6.0.0.6 or later** and
  `se7enxweb/doctrine-migrations` **6.0.0.2 or later**. Update the last two with
  `composer update se7enxweb/doctrine-schema se7enxweb/doctrine-migrations`.

Check the extension on the command line and for the web server:

```bash
php --ri sqlsrv
```

## New installation

1. Create the database, a login and a user, for example with `sqlcmd`:

   ```sql
   CREATE DATABASE site;
   GO
   ALTER DATABASE site SET READ_COMMITTED_SNAPSHOT ON;
   GO
   CREATE LOGIN site WITH PASSWORD = 'A-long-Passw0rd';
   GO
   USE site;
   CREATE USER site FOR LOGIN site;
   ALTER ROLE db_owner ADD MEMBER site;
   GO
   ```

   Do not leave out `READ_COMMITTED_SNAPSHOT`. With it, reading does not wait for saving. All tests run with it.

2. Set the address in `.env.local`:

   ```dotenv
   DATABASE_URL="sqlsrv://site:A-long-Passw0rd@127.0.0.1:1433/site"
   ```

   It has to start with `sqlsrv://`. An address with `mssql://` uses another PHP extension and not this driver. For special
   characters in the password see [Databases](databases.md).

3. Install, as the user of the web server:

   ```bash
   php bin/console exponential:install ibexa-oss
   ```

   The command creates the tables and the first content, asks for a new password for the user `admin`, and builds the
   search index.

4. Open the site and sign in.

The other types of installation have limits here. `exponential-media`, the demo site, has no data for SQL Server.
`exponential-oss` works only in a project without the directory `ezpublish_legacy`.

## Settings

The driver itself has no settings. Options of the PHP extension go into the address, in `driverOptions`:

```dotenv
DATABASE_URL="sqlsrv://site:A-long-Passw0rd@db.example.com:1433/site?driverOptions[Encrypt]=yes&driverOptions[LoginTimeout]=10"
```

| Option | Value without a setting |
| --- | --- |
| `CharacterSet` | `UTF-8` |
| `MultipleActiveResultSets` | off |
| `ReturnDatesAsStrings` | on. Do not change it, the platform expects texts. |
| `TransactionIsolation` | `READ COMMITTED` |
| `Encrypt` | decided by the ODBC driver. Version 18 encrypts. |
| `TrustServerCertificate` | decided by the ODBC driver. Version 18 checks the certificate. |
| `APP` | `PHP`. The driver adds the number of the process. |

Microsoft lists all of them in
[Connection Options](https://learn.microsoft.com/en-us/sql/connect/php/connection-options).

Opening lost connections again, repeating statements after a deadlock and logging slow statements work here as well. They
are off by default, see the [settings of MySQL and PostgreSQL](database-mysql-postgresql.md#settings).

### Connection pooling

With pooling, a connection that PHP has closed stays open, and the next one in the same process gets it. On Linux, the
server decides about this and not the project. Pooling is on

- with `Pooling = Yes` in the section `[ODBC]` of `odbcinst.ini`, or
- when the PHP extension `pdo_odbc` is loaded, whatever `odbcinst.ini` says.

The platform works with and without pooling. Each time it connects, the driver takes back a transaction that was left
open, and resets the language, the database and the other options of the session.

These stay until the connection is really closed: temporary tables, locks taken with `sp_getapplock` for the session, and
`IDENTITY_INSERT` after a fatal error. If your own code needs them to end with the script, switch pooling off:

```ini
; php.ini
pdo_odbc.connection_pooling = off
```

```ini
; odbcinst.ini
[ODBC]
Pooling = No
```

## Sharing the database with Exponential

From version 6.0.0.9 on, this was tested with a new installation of Exponential only. It needs the main branch of
Exponential. Do not run `exponential:database:adopt --apply` on the SQL Server database of a site you need.

Exponential 6.0.14 and earlier do not keep everything that the platform stores, such as keywords: read
[What Exponential does not keep](exponential-settings.md#what-exponential-does-not-keep) first.

What is there: the driver knows the one column that has another name in the tables of Exponential on SQL Server (`size` in
the table for files in the database). The limit of 840 characters below applies to the tables of Exponential too.

## Backup

```sql
BACKUP DATABASE site TO DISK = '/var/opt/mssql/backup/site.bak' WITH CHECKSUM;
```

The path is on the database server. Images and files are not in the database. Back up the storage directory as well.
After you have restored a database, clear the cache pool: `php bin/console cache:pool:clear ibexa.cache_pool`.

### An export of the schema is no backup

The export of the schema (`SchemaExporterInterface`) writes the structure of the tables into a file, without content. It
cannot tell everything:

- A column of the type `json` is exported as `text`.
- A text of exactly 840 characters is exported as `text`, because long texts in an index are made that way. Give a column
  of your own another length.
- A foreign key has no `onUpdate`. The driver does not create it.

The tables made of the file are the same as those in the database.

## Limits

### Indexed texts take at most 840 characters

SQL Server cannot index a text without a length, and an index entry takes at most 1,700 bytes. A text in an index is
therefore an `NVARCHAR(840)`. All other texts have no such limit.

| Field | What it holds |
| --- | --- |
| `ibexa_url.url` | the address of an external link |
| `ibexa_url_alias_ml.text`, `ibexa_url_alias_ml.action` | one part of the address of a page, and where it leads |
| `ibexa_url_alias.source_url`, `ibexa_url_alias.destination_url` | addresses in the older table of aliases |
| `ibexa_content_tree.path_identification_string`, `ibexa_content_trash.path_identification_string` | the path of a page as a text, with the names of all pages above it |
| `ibexa_image_file.filepath` | the path of an image |
| `ibexa_dfs_file.name`, `ibexa_dfs_file.name_trunk` | the path of a file, when files are kept in the database |

A longer text is refused with an error, and nothing of that statement is saved. It is never cut. Characters such as
emojis count as two.

Versions newer than 6.0.0.7 can copy an existing site with `exponential:database:switch`, see
[To and from SQL Server](databases.md#to-and-from-sql-server). Its dry run names longer texts. To look for them yourself, most
of all in links, on MySQL:

```sql
SELECT id, CHAR_LENGTH(url) FROM ibexa_url WHERE CHAR_LENGTH(url) > 840;
```

### More limits

- A program that creates child processes has to close its connections before that, with `$connection->close()`. The driver
  refuses to use a connection that another process opened.
- Short text fields hold up to 255 characters, some of them fewer, and SQL Server counts an emoji or another character of
  four bytes as two. A content name of up to 127 such characters always fits. A longer one can be refused with a database
  error, and nothing is saved. An ordinary name is not affected. This is tested for the name of a content item. For the other
  short text fields it follows from the schema.
- A deadlock ends the whole transaction. The person has to save again.
- An `UPDATE` or `DELETE` on a table with a trigger of your own can report the number of rows of the trigger instead of its
  own. The rows themselves are changed correctly.
- `ibexa:doctrine:schema:dump-sql --force-platform` does not know SQL Server. Without this option the command uses the
  database of the site.

## Common errors

| Message | What to do |
| --- | --- |
| `Call to undefined function ...\sqlsrv_configure()` | The PHP extension `sqlsrv` is missing, for the web server or for the command line. |
| `could not find driver` | The address starts with `mssql://`. Write `sqlsrv://`. |
| `This extension requires the Microsoft ODBC Driver for SQL Server ...` | Install the ODBC driver of Microsoft. |
| `... certificate verify failed ...` | The ODBC driver does not trust the certificate of the server. Install a certificate it can check. On a test system, `driverOptions[TrustServerCertificate]=1` in the address switches the check off. |
| `Login failed for user 'site'.` | Check the name, the password and the database in `DATABASE_URL`. |
| `String or binary data would be truncated in table ...` | A text is longer than its column, most often one of the [840 characters](#indexed-texts-take-at-most-840-characters). Shorten it. |
| `SQL Server ended the transaction after an earlier error, nothing of it is saved. ...` | The rest of the message names the first error. Solve that one and save again. |
| `This connection to SQL Server was opened before the process was forked and belongs to the other process. Close it before the fork, or open a new one.` | A program of your own creates child processes. Close the connection before that. |
| `The media site demo has no media_schema.sql for this database platform: ...` | The demo site cannot be installed on SQL Server. Use `ibexa-oss`. |
| `This installer has no schema of the legacy kernel for the database "sqlserver" ...` | The project contains `ezpublish_legacy`. Use `ibexa-oss`. The tables of the platform exist already: empty the database first. |
