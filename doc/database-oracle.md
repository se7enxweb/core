# Oracle

Deutsch: [Oracle](ger-de/database-oracle.md)

**Oracle is in preparation and not supported yet.** You can try it with a copy of your data, not on a public site. The
platform is tested with Oracle AI Database 26ai Free (23.26.4), the driver also with Oracle 18c XE. For the state of all
databases see [Databases](databases.md).

**A new site can be installed from version 6.0.0.9 of the platform on.** It needs `se7enxweb/user` 6.0.0.4 or later and
`se7enxweb/messenger` 6.0.0.3 or later. In a test, a new site of the edition DXP was installed on Oracle AI Database
26ai Free (23.26.4) and used in a browser.

**One database for the platform and Exponential** was tested too, from 6.0.0.9 on: a new installation of Exponential,
then `exponential:database:adopt --apply`, then saving and reading on both sides in turns. It needs the main branch of
Exponential.

Not tested yet:

- Oracle 19c and 21c themselves. The driver is written for 19c and later
- Autonomous Database, Real Application Clusters and Data Guard
- the search with Solr on a site with Oracle. The search in the database, which is the default, is tested
- a database shared with Exponential that already has older content, or more than 62 languages
- a new site of the edition Nexus, one with demo content, and one with Exponential Platform Layouts
- encrypted connections and reading from replicas

## Requirements

- An Oracle database with the character set `AL32UTF8`.
- The PHP extension `oci8`. The extension `pdo_oci` is not enough.
- Version **6.0.0.9 or later** of the platform, `se7enxweb/doctrine-schema` **6.0.0.6 or later** and
  `se7enxweb/doctrine-migrations` **6.0.0.2 or later**. Update the last two with
  `composer update se7enxweb/doctrine-schema se7enxweb/doctrine-migrations`.

Check the extension on the command line and for the web server:

```bash
php --ri oci8
```

This query shows the character set of the database:

```sql
SELECT value FROM nls_database_parameters WHERE parameter = 'NLS_CHARACTERSET';
```

## New installation

1. On Oracle, the database of a site is a user with its tables. Let an administrator create the user in the pluggable
   database:

   ```sql
   CREATE USER site IDENTIFIED BY "a-long-password";
   GRANT CREATE SESSION, CREATE TABLE, CREATE SEQUENCE TO site;
   ALTER USER site DEFAULT TABLESPACE users QUOTA UNLIMITED ON users;
   ```

   Use this user for the platform only.

2. Set the address in `.env.local`. The last part is the name of the **service**, not the SID:

   ```dotenv
   DATABASE_URL="oci8://site:a-long-password@127.0.0.1:1521/FREEPDB1"
   ```

   For special characters in the password see [Databases](databases.md).

3. Install, as the user of the web server:

   ```bash
   php bin/console exponential:install ibexa-oss
   ```

   The command creates the tables and the first content, asks for a new password for the user `admin`, and builds the
   search index. It does not create the user of the first step, and says so at the start: `Skipping
   doctrine:database:create: on this database, the user of the connection has to exist already.`

4. Open the site and sign in.

The other types of installation have limits here. `exponential-media`, the demo site, has no data for Oracle.
`exponential-oss` works only in a project without the directory `ezpublish_legacy`.

## Settings

The driver has one option of its own. It goes into the address:

| Option | Without it | Meaning |
| --- | --- | --- |
| `persistent` | off | `?persistent=1` keeps the connection of a PHP process open for the next request. The driver takes back a transaction that was left open. |

The driver sets the session itself: the character set `AL32UTF8`, lengths in characters, a point in decimal numbers, one
format for dates, and comparisons that tell upper case from lower case. The language and country settings of the server do
not matter.

Opening lost connections again, repeating statements after a deadlock and logging slow statements work here as well. They
are off by default, see the [settings of MySQL and PostgreSQL](database-mysql-postgresql.md#settings).

## Sharing the database with Exponential

From version 6.0.0.9 on, this was tested with a new installation of Exponential only. It needs the main branch of
Exponential. Do not run `exponential:database:adopt --apply` on the Oracle database of a site you need.

Exponential 6.0.14 and earlier do not keep everything that the platform stores, such as keywords: read
[What Exponential does not keep](exponential-settings.md#what-exponential-does-not-keep) first.

What is there: the driver knows the columns that have another name in the tables of Exponential on Oracle. For new rows it
uses the trigger and the sequence that Exponential created for a table.

## Backup

Back up the tables of the user with Data Pump, on the database server:

```bash
expdp site@FREEPDB1 schemas=site directory=BACKUP_DIR dumpfile=site.dmp logfile=site.log
```

An administrator creates the directory once:

```sql
CREATE DIRECTORY BACKUP_DIR AS '/srv/backup';
GRANT READ, WRITE ON DIRECTORY BACKUP_DIR TO site;
```

Images and files are not in the database. Back up the storage directory as well. After you have restored a database, clear
the cache pool: `php bin/console cache:pool:clear ibexa.cache_pool`.

### An export of the schema is no backup

The export of the schema (`SchemaExporterInterface`) writes the structure of the tables into a file, without content. It
cannot tell everything:

- A column of the type `json` is exported as `text`.
- A text of exactly 3,000 bytes is exported as `text`, because long texts in an index are made that way. Give a column of
  your own another length.
- A foreign key has no `onUpdate`, and a second index on the same columns is missing. The driver creates neither.
- Ids that Exponential fills with a trigger and a sequence are exported without `autoincrement`.

Apart from these ids, the tables made of the file are the same as those in the database.

## Limits

### An empty text is the same as no text

Oracle stores an empty text (`''`) as `NULL`. The driver hides most of this:

- A text column always accepts `NULL`, also where the schema says it must have a value.
- An empty text comes back as `''`. A column that held `NULL` comes back as `''` too.
- `= ''` finds the empty texts, and `<> 'x'` also finds the rows without a text, as on the other databases.

In your own code, do not store a meaning in the difference between `NULL` and `''`. It is lost on Oracle. SQL that does
not go through the platform, for example in SQL*Plus, has to ask with `IS NULL`.

### Long texts

- A text in an index takes at most 3,000 bytes. A character can take up to four bytes, so that at
  least 750 characters fit. These are the addresses of links,
  the parts of the addresses of pages, the paths of pages as a text, and the paths of images and of files in the database.
  A longer text is refused with an error, it is never cut.
- Other texts can be as long as you like. Lists sorted by such a text use its first 1,000 characters.
- `DISTINCT`, `GROUP BY` and `UNION` work with texts of up to 4,000 bytes. Oracle answers a longer one with an error.

### More limits

- After an import, ids can have gaps. Oracle does not give out an id again.
- A deadlock ends the statement. The person has to save again.
- `ibexa:doctrine:schema:dump-sql --force-platform` does not know Oracle. Without this option the command uses the database
  of the site.

## Common errors

| Message | What to do |
| --- | --- |
| `Call to undefined function ...\oci_new_connect()` | The PHP extension `oci8` is missing, for the web server or for the command line. |
| `ORA-12514` | The server does not know the service. Check the last part of `DATABASE_URL`: it is the service name, not the SID. `lsnrctl services` on the server lists the names. |
| `ORA-12541` | Nothing answers at this address. Check the server, the port and the listener. |
| `ORA-01017` | The name or the password is wrong. |
| `ORA-01031` | The user lacks a right, see the first step of the installation. |
| `ORA-01950` | The user may not use space in the tablespace. Set a quota, see the first step of the installation. |
| `ORA-12899` | A text is longer than its column, see [Long texts](#long-texts). Shorten it. |
| `ORA-22835` | A text of more than 4,000 bytes in `DISTINCT`, `GROUP BY` or `UNION`. Leave that column out of the query. |
| `ORA-00060` | A deadlock. Save again. If it happens often, look for imports that run at the same time. |
| `The media site demo has no media_schema.sql for this database platform: ...` | The demo site cannot be installed on Oracle. Use `ibexa-oss`. |
| `This installer has no schema of the legacy kernel for the database "oracle" ...` | The project contains `ezpublish_legacy`. Use `ibexa-oss`. The tables of the platform exist already: empty the user's tables first. |
