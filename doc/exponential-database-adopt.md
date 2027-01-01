# Using the database of an Exponential installation

`exponential:database:adopt` prepares the database of an existing Exponential 6 installation, so that the platform can
use it together with Exponential. Both then show and edit the same content.

The command adds the tables, columns and indexes the platform needs and Exponential does not have. It never drops,
renames or changes anything that exists, and writes no content. Exponential keeps working on the database.

It is part of the platform core of the 4.6 line. The lines 5.x and 6.x do not have it.

## Usage

Configure the database of Exponential as the database of the platform (`DATABASE_URL`). Then show the plan, which
changes nothing:

```bash
php bin/console exponential:database:adopt
```

Back up the database, then carry the plan out:

```bash
php bin/console exponential:database:adopt --apply
```

| Option | Effect |
| --- | --- |
| none | Shows the plan and changes nothing. |
| `--dump-sql` | Shows the SQL statements of the plan as well. Can be combined with `--apply`. |
| `--apply` | Carries the plan out, after asking whether a backup exists. |
| `--backup-exists` | Confirms the backup, so that nothing is asked. Required with `--apply` in scripts (`--no-interaction`). |

`ibexa:database:adopt` is a deprecated name of the same command.

| Exit status | Meaning |
| --- | --- |
| `0` | The plan was shown or carried out, there was nothing to do, or the question was answered with "no". |
| `1` | The database cannot be used, see [Messages](#messages). |
| `2` | `--apply` in a script without `--backup-exists`. Nothing was changed. |

The user of the database needs the right to create and alter tables for `--apply`.

The platform always needs the right to read the table `ezsite_data`. It says whether the website has more than 62 content
languages. While the platform cannot read it, nothing is saved, because translations could get lost. The message says so.

On MySQL and MariaDB, a user who has rights only on single tables may get this message although the table does not exist:
the server answers both cases in the same way. Give the user the right to read the whole database:

```sql
GRANT SELECT ON `database`.* TO 'user'@'host';
```

Running the command again is safe, it only adds what is still missing. MySQL and MariaDB save each statement on its own:
if a run stops half way, run it again to complete it. PostgreSQL and SQLite undo the whole run.

## What the command shows

Each part is only shown if there is something to say.

| Part | Meaning |
| --- | --- |
| Definitions that differ, left as they are | Columns and indexes that both know, but define differently, and foreign keys that only the platform has. For information. The command does not change them, and does not add the keys, because Exponential has rows they would forbid. |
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
| The database has the table names of version 5.0 ("ibexa_content"), which this version cannot use. | The database belongs to a newer platform. |
| Nothing was changed. Add --backup-exists to confirm that a backup of the database exists. | Make the backup, then add the option. |
| Images and files are not shared with Exponential | Set [`exponential_root`](exponential-settings.md) and remove `var_dir` from the project. |
| These roles have a "state/assign" policy with a Location or Subtree limitation | On the platform such a policy gives no right. The command and the migrations leave it as it is. Without the limitation, the policy would give the right in the whole content tree. |

`exponential:install` refuses the database of an Exponential installation and names this command. Its option
`--delete-existing-content` would delete the content of Exponential: never use it on a shared database.

## Commands that are stopped

These commands of Doctrine compare the whole database with what the platform or the entities of the project describe, and
remove the rest or write a migration that does. On a database Exponential uses they stop with a message. That includes a
project that contains Exponential, with the legacy bridge or with `exponential_root`. Set `exponential_root` as well when
Exponential runs outside the project on a database that has a release entry of the platform:

- `doctrine:migrations:diff` and `ibexa:doctrine:migrations:diff`
- `doctrine:schema:drop`
- `doctrine:schema:update --complete`. Without `--complete` it removes no unknown tables, and runs unless an entity of the
  project describes a table of Exponential (`ez...` or `exp...`): Doctrine would remove the columns the entity does not
  have. Tables of the project itself that start with `ez` or `exp` are treated the same way.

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
- **Siteaccesses, languages, images and files.** Set
  [`ibexa.shared_database.exponential_root`](exponential-settings.md) to take them from Exponential.
- **Going back.** Stop using the platform. What the command added does not disturb Exponential and can stay. To
  remove it as well, restore the backup, which also discards every edit made since.
