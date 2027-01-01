# A database Exponential uses as well

The platform of version 5 works with table names of its own (`ibexa_content`). Exponential 6 works with the names it
always had (`ezcontentobject`). The migrations of this version rename the tables, so a separate Exponential installation
on the same database would stop working.

Three setups let both work on the same content:

- version 4.6 of the platform, which uses the names of Exponential
- version 6 of the platform with `ibexa.shared_database.names: exponential`
- Platform Legacy 5, whose own Exponential knows the new names

## What stops

The migrations that rename or change the tables of Exponential stop with a message before anything changes, and are not
recorded as executed. They recognize the database by its version entries in `ezsite_data`: Exponential records
`ezpublish-version`, the platform `ibexa-release` (`ezplatform-release` before version 4). With an entry of the platform
the database counts as one of the platform, and is upgraded.

These commands of Doctrine stop as well: `doctrine:database:drop`, `doctrine:schema:drop`, `doctrine:migrations:diff`,
`ibexa:doctrine:migrations:diff`, and `doctrine:schema:update` with `--complete` or with an entity whose table has a name
of Exponential.

`exponential:install` stops for every type of installation, as it would delete data of Exponential. Install the platform
in an empty database.

## A separate Exponential next to an entry of the platform

A database can have a release entry of the platform and still be used by an Exponential installation in a directory of
its own. Only the settings can tell:

```yaml
ibexa:
    shared_database:
        used_by_exponential: true
```

The migrations, the installer and the commands above then stop as long as the database has tables only Exponential creates. The setting
changes nothing else. Remove it when that Exponential does not use the database any more.

Without the setting, `exponential:install` still looks for the entry `ezpublish-version`. The installer never writes it, so
a website with that entry was made in Exponential or is shared with it. As long as the database holds content items,
`exponential:install` stops with exit code 8 and changes nothing; `--delete-existing-content` installs all the same, and
the content is lost.

A project the platform installed itself has no such entry, and can be installed again without the option. If a separate
Exponential works on the database of such a project, nothing in the database tells. Add the setting there.

A project that comes from version 4.6 with `ibexa.shared_database.exponential_root` gets an error about an unknown option.
This version cannot read the settings of an Exponential installation, as Exponential cannot use its tables. Replace the
line by `used_by_exponential: true` as long as that Exponential uses the database, otherwise remove it.

## The right to read ibexa_site_data

The platform reads in the table `ibexa_site_data` (`ezsite_data` on a database of Exponential) whether the website has more
than 62 content languages. While it cannot read that, nothing is saved, because translations could get lost. The message
says so. The user of an ordinary installation has the right.

On MySQL and MariaDB, a user who has rights only on single tables may get this message although the table does not exist:
the server answers both cases in the same way. Give the user the right to read the whole database:

```sql
GRANT SELECT ON `database`.* TO 'user'@'host';
```

How a website gets more than 62 languages: [More than 62 content languages](content-languages.md).

## Drafts made in Exponential

A draft made in Exponential holds only the language that is edited. When the platform publishes such a draft, for example
through REST or GraphQL, it adds the other languages of the published version, as Exponential itself does. A language
that was removed on purpose from a draft made in the platform stays removed.

The platform recognizes the draft by the locations Exponential stores with it. Content without a location has none, so
publish a draft of such content in Exponential, or name the languages when the platform publishes it.

## Upgrading a site of version 4.6

The installer of version 4.6 does not record the migrations of that version. Before the upgrade, run
`ibexa:doctrine:migrations:migrate` once with version 4.6. Otherwise the migrations of this version stop with a message
that says so, and nothing is changed.

## Converting a database for good

A database that Exponential created and version 4.6 adopted has no release entry of the platform. To move it to this
version, for example from Platform Legacy 4.6 to Platform Legacy 5:

1. Make sure that no separate Exponential installation uses the database any more, and remove
   `used_by_exponential`.
2. Back up the database.
3. Look at what the command says, then run it:

```bash
php bin/console exponential:database:convert
php bin/console exponential:database:convert --apply
php bin/console ibexa:doctrine:migrations:migrate
```

`exponential:database:convert` adds the release entry of the platform, and an index and a foreign key that Exponential does
not have and the migrations need. It refuses when other parts of version 4.6 are missing. Bookmarks of system pages of
Exponential stay in the database, and the platform does not list them. In a script, add
`--backup-exists --no-interaction`.

Every other Exponential installation on the database stops working with the migrations, and there is no way back except
the backup. If the migrations fail before any table has a new name, remove the entry, and Exponential goes on as before:

```sql
DELETE FROM ezsite_data WHERE name = 'ibexa-release';
```
