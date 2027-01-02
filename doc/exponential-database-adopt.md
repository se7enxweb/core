# Using the database of an Exponential installation

Deutsch: [Die Datenbank einer Exponential-Installation verwenden](ger-de/exponential-database-adopt.md)

`exponential:database:adopt` prepares the database of an existing Exponential 6 installation, so that the platform can
use it together with Exponential. Both then show and edit the same content.

The command adds the tables, columns and indexes the platform needs and Exponential does not have. It drops, renames and
changes nothing that exists, and writes no content. Exponential keeps working on the database. Only with the option
`--widen-columns` it also makes the columns longer that it names as too short.

The tables keep the names of Exponential. This line of the platform has other names for many of them (`ibexa_content`
instead of `ezcontentobject`), so it has to be told that the database has those of Exponential:

```yaml
# config/packages/ibexa.yaml
ibexa:
    shared_database:
        names: exponential
```

After this change, run `php bin/console cache:clear`. Until then the platform in production does not see the setting.

[`exponential_root`](exponential-settings.md) sets this as well. The platform then translates the names of tables,
columns and field types in every statement. Statements of your own code can use either name.

The migrations that rename these tables refuse to run on the database of an Exponential installation, whether the
setting is there or not, because Exponential would stop working.

All of this needs a version of line 6 **newer than 6.0.0.6**. For the other lines see
[Lines 5 and 4.6](#lines-5-and-46).

To give the database up for a separate Exponential and rename its tables for good, for example when a Platform Legacy
project moves to a new version, back it up, run `exponential:database:convert`, which explains the consequences, then the
same with `--apply`, and run the migrations. Remove `exponential_root`, `used_by_exponential` and `names` from
the settings first. Bookmarks of system pages of Exponential stay in the database, and the platform does not list
them. The command exists from version 6.0.0.6 on.

The installer of version 4.6 does not record the migrations of that version. Before you upgrade such a site, run
`ibexa:doctrine:migrations:migrate` once with version 4.6. Otherwise the migrations of this version stop with a message
that says so, and nothing is changed.

## Usage

Configure the database of Exponential as the database of the platform (`DATABASE_URL`) and set the names as above. The
guides for [SQLite](database-sqlite.md) and for [MySQL, MariaDB and PostgreSQL](database-mysql-postgresql.md) say what to
watch on each database, and [Databases](databases.md) what is tested. Then
show the plan, which changes nothing:

```bash
php bin/console exponential:database:adopt
```

If Exponential has a cron job, stop it before you go on. Otherwise its queue can write to the tables meanwhile. In the
directory of Exponential:

```bash
php bin/php/installcrontab.php --remove --apply
```

Back up the database, then carry the plan out:

```bash
php bin/console exponential:database:adopt --apply
```

Then start the cron job of Exponential again:

```bash
php bin/php/installcrontab.php --add --apply
```

| Option | Effect |
| --- | --- |
| none | Shows the plan and changes nothing. |
| `--dump-sql` | Shows the SQL statements of the plan as well. Can be combined with `--apply`. |
| `--apply` | Carries the plan out, after asking whether a backup exists. |
| `--widen-columns` | Also gives the columns named as too short the length the platform needs. Every value stays. Without `--apply` it shows the statements. |
| `--backup-exists` | Confirms the backup, so that nothing is asked. Required with `--apply` in scripts (`--no-interaction`). |

`ibexa:database:adopt` is a deprecated name of the same command.

| Exit status | Meaning |
| --- | --- |
| `0` | The plan was shown or carried out, there was nothing to do, or the question was answered with "no". |
| `1` | The database cannot be used, see [Messages](#messages). |
| `2` | `--apply` in a script without `--backup-exists`. Nothing was changed. |

The user of the database needs the right to create and alter tables for `--apply`.

Running the command again is safe, it only adds what is still missing. MySQL and MariaDB save each statement on its own:
if a run stops half way, run it again to complete it. PostgreSQL and SQLite undo the whole run.

## What the command shows

Each part is only shown if there is something to say.

| Part | Meaning |
| --- | --- |
| Definitions that differ, left as they are | Columns and indexes that both know, but define differently. For information. The command does not change them. |
| Columns that are too short | Columns that refuse a text the platform accepts, see [Columns that are too short](#columns-that-are-too-short). |
| Field types without an implementation in the platform | Content with such a field cannot be loaded, or an edit in the platform would empty the field. The setting below prevents both. |
| Roles that give less access in the platform | Roles with a policy that has a Node and a Subtree limitation. Exponential asks for one of them, the platform for both. |
| Settings for config/packages/ibexa.yaml | The settings for the last two. They are not needed with [`exponential_root`](exponential-settings.md), which covers both. |
| Missing tables, columns, indexes | The plan. |
| Migrations with nothing left to do | Migrations of the platform that would not change this database. `--apply` records them as executed. |
| Migrations left for you to run | They change rows that Exponential uses as well, so the command does not run them. Read what they do first. |

An example, from an Exponential installation with demo content on MariaDB:

```text
Missing tables
--------------

 * ibexa_user_invitations
 * ibexa_user_invitations_assignments
 * ezcontentclass_attribute_ml
 * ezdfsfile
 * eznotification
 * ibexa_setting
 * ibexa_token_type
 * ibexa_token

Missing columns
---------------

 * ezuser.password_updated_at
 * ezcontentclass_attribute.is_thumbnail
 * ezcontentclassgroup.is_system
 * ezcontentobject.is_hidden
 * ezkeyword_attribute_link.version
 * ezsearch_object_word_link.language_mask
```

## Messages

| Message | What to do |
| --- | --- |
| The database is empty. | Check `DATABASE_URL`. For a new installation use `exponential:install`. |
| The database has tables, but no "ezcontentobject": it does not belong to an Exponential installation. | Check `DATABASE_URL`. |
| The database has no content items: its installation was not finished. | Finish the installation of Exponential first. |
| The database has the table names of the platform ("ibexa_content"): there is nothing to adopt. | It is the database of a platform. Remove `ibexa.shared_database.names` if it is set. |
| The database has the table names of Exponential ("ezcontentobject"), and the platform is not set to use them. | Set `names` or `exponential_root`, see above. |
| Nothing was changed. These columns have no type, and the platform cannot read their tables | Only on SQLite. Create each named table again with a type for every column and copy its rows. Tables the platform does not use can stay as they are. |
| Nothing was changed. Add --backup-exists to confirm that a backup of the database exists. | Make the backup, then add the option. |
| Images and files are not shared with Exponential | Set [`exponential_root`](exponential-settings.md) and remove `var_dir` from the project. |
| These roles have a "state/assign" policy with a Location or Subtree limitation | On the platform such a policy gives no right. The command and the migrations leave it as it is. Without the limitation, the policy would give the right in the whole content tree. |

`exponential:install` refuses the database of an Exponential installation and names this command. It stops also with the
option `--delete-existing-content`, before it changes anything. That includes a database with the version entries of both,
as long as the content is in the tables of Exponential. When the platform has content tables of its own there
("ibexa_content"), it recognizes Exponential only by the settings `exponential_root` or `used_by_exponential`: never use
the option on a shared database. To upgrade a database Exponential does not use any more, run
`ibexa:doctrine:migrations:migrate` instead of the installation.

## Columns that are too short

An Exponential installation can have 50 characters for the column `data_text1` of `ezcontentclass_attribute`, where the
platform has 255. It holds the default value of a text line, an e-mail address or an ISBN. Saving a longer default value
in the platform then ends in a database error. The old value stays, and nothing that is stored is lost. SQLite has no such
limit.

Show the statement, then carry it out after a backup:

```bash
php bin/console exponential:database:adopt --widen-columns
php bin/console exponential:database:adopt --widen-columns --apply
```

The upgrade check of an Exponential whose own schema still has 50 characters lists the column as changed. Do not
run the statement it proposes: it would make the column shorter again. Once Exponential's own schema has 255 characters,
the check no longer lists the column, and this warning does not apply any more.

## Commands that are stopped

These commands of Doctrine compare the whole database with what the platform and the entities of the project describe, and
remove the rest or write a migration that does. On a database Exponential uses they stop with a message. That includes a
project that contains Exponential, with the legacy bridge or with `exponential_root`. When Exponential runs outside the
project on a database that has a release entry of the platform, and the platform has tables of its own there, set
`ibexa.shared_database.used_by_exponential: true`. The migrations that would change the tables of Exponential then stop as
well. The setting changes nothing else, and `exponential_root` implies it:

- `doctrine:migrations:diff` and `ibexa:doctrine:migrations:diff`
- `doctrine:schema:update` and `doctrine:schema:drop`
- `doctrine:database:drop`, which removes the whole database

Write the migrations of the project by hand: `doctrine:migrations:generate` creates an empty one. A project that has a
database of its own can use the commands there: `--em` selects its entity manager. `doctrine:migrations:diff` uses `--conn`
only when `doctrine_migrations.connection` is set, and ignores it otherwise.

They also stop when the database cannot be read, because it is then not known whether Exponential uses it.

On any other database they run, and also propose to remove tables that Doctrine does not know, such as those of
extensions and bundles, or tables from before an upgrade. Read the generated migration before you run it, or exclude the
tables with `schema_filter`.

## Afterwards

- **Content edited in Exponential.** The platform keeps content in its persistence cache. With `exponential_root` (next
  point) it [notices edits made in Exponential](exponential-settings.md#changes-made-in-exponential) by itself. Without
  it, set `CACHE_POOL=ibexa.cache_pool.none` in the environment to read all content from the database, or clear the cache
  pool `ibexa.cache_pool` after such edits.
- **Content edited in the platform.** Exponential caches pages too. With `announce_changes: true` here and
  `SharedWithPlatform=enabled` there it
  [is told about edits made in the platform](exponential-settings.md#changes-made-in-the-platform). Without them, clear its
  content caches after such edits.
- **Content with keywords.** Keywords entered in the platform can be missing there after somebody has published a new
  version of the content in Exponential, even if they did not touch the keywords. Edit such content only in the
  platform, or enter the keywords again there afterwards. With an Exponential that keeps the keywords,
  [a command gives them back](exponential-settings.md#what-exponential-does-not-keep).
- **Siteaccesses, languages, images and files.** Set
  [`ibexa.shared_database.exponential_root`](exponential-settings.md) to take them from Exponential.
- **Going back.** Stop using the platform. What the command added does not disturb Exponential and can stay. To
  remove it as well, restore the backup, which also discards every edit made since.

## Lines 5 and 4.6

**Line 5** does not have the command. Do not use line 5 on a database of Exponential, see
[Databases](databases.md#one-database-with-exponential-only-with-the-right-version).

**Line 4.6** has the command from 4.6.33.5 on, with the same options. It differs from line 6:

- `ibexa.shared_database.names` does not exist and is not needed: line 4.6 uses the table names of Exponential itself. The
  messages about the names do not appear.
- For the database of a newer platform the message is
  `The database has the table names of version 5.0 ("ibexa_content"), which this version cannot use.`
- The command does not look for columns without a type on SQLite.
- The [commands of Doctrine](#commands-that-are-stopped) are stopped from 4.6.33.8 on. Older versions run them, and they can
  remove the tables of Exponential.
- `doctrine:schema:update` is only stopped with `--complete`, or when an entity of the project describes a table whose name
  starts with `ez` or `exp`.
- `doctrine:database:drop` is not stopped, and `ibexa.shared_database.used_by_exponential` and
  `exponential:database:convert` do not exist.
- `exponential:install` does not stop when you add `--delete-existing-content`. It then deletes the content of Exponential.
