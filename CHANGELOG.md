# Changelog

Changes specific to the Exponential 6.x line of this repository. Upstream
changes are listed in the `ibexa/core` release notes.

## 6.x (unreleased)

- Updated: The guide for the database of an Exponential installation says to stop the
  cron job of Exponential while `exponential:database:adopt --apply` runs.
- Updated: When the platform is set to use the tables of Exponential and the content is in
  its own, `exponential:settings:show` now says so. The advice of
  `exponential:database:check` and `exponential:database:adopt` for this case is
  `names: platform`, which also works next to `exponential_root`.
- Added: A test, every night and by hand, in which Exponential's own setup makes a
  database on SQL Server or Oracle, the platform joins it, and both work in it, also
  with 62 languages.
- Fixed: With MariaDB 11.6.2 and newer, `exponential:reindex` and the installation of the
  media demo no longer leave content out of the search index. By default these versions
  refuse a change when another process has changed the same word meanwhile ("Record has
  changed since last read"). The search index switches this setting,
  `innodb_snapshot_isolation`, off for its own transactions, which then wait for each
  other as on the versions before. If the server does not allow that, the item is
  written again, as after a deadlock.
- Fixed: `exponential:reindex` needs far less memory in the environment `dev`, also as
  a part of `exponential:install`. There, Doctrine keeps every query for the
  profiler. The command empties this list after every ten items. The index, the
  debug mode and the log stay as they are. With `--profile` the list is kept.
- Fixed: A page that shows all fields of a content item no longer ends with an error
  when one of them has a field type that only Exponential implements, for example
  `ezoption` or `ezmultiprice`. Such a field shows nothing. A template block of
  your own for the field type is used as before. To show the options and prices of
  a shared database, set `ibexa.shared_database.exponential_root` or name the field
  types in `ibexa.shared_database.opaque_field_types`.
- Fixed: A search, also a full text search, works when the settings of a siteaccess
  name a language that the database does not have. It ended with an error before.
  If the database has none of the languages, only content that is always available
  is found.
- Changed: On MongoDB, `exponential:database:repair-keywords` says what to do
  instead: edit the content and enter the keywords again. The command is only for
  SQL databases.
- Fixed: On a database shared with Exponential, older versions of a content item
  keep their keywords when the platform saves a new version. Where Exponential
  had stored the keywords for all versions at once, the older ones also showed
  those of the new version.
- Fixed: `exponential:reindex` and the installation of the media demo could
  leave content out of the search index on MySQL and SQL Server. Several
  processes fill the index, and the database sometimes makes one of them give up
  (a deadlock). The item was then missing, on MySQL also every other one that
  process had left. Now it is written again. Versions before this one fill the
  index with `exponential:reindex --processes=1`.
- Changed: `exponential:install` ends with the exit status 3 when the search index
  lacks content items, like `exponential:reindex`. Before, it ended with 0. The
  installation is complete then, and the command names the items as before. **A
  script that goes on with `&&` stops there now.** Run `exponential:reindex
  --processes=1` and go on, or accept the exit status 3 in the script.
- Fixed: The forms of the media demo (`exponential-media`) had a preset recipient,
  and its two accounts had preset mail addresses. They are `you@example.com`,
  `admin@example.com` and `anonymous@example.com` now. In an existing project, set
  the recipient of the forms and the addresses of the two accounts to your own.
- Added: The installation type `exponential-media`, the media site demo, works on
  SQL Server and Oracle. It needs a version of `se7enxweb/layouts-core` whose
  tables have ids of their own there, newer than 2.0.2. An older one is named
  before anything is changed.
- Fixed: `exponential:install --delete-existing-content` stops also when a database
  has the versions of both Exponential and the platform on record and the content
  is in the tables of Exponential. To upgrade such a database, run
  `ibexa:doctrine:migrations:migrate`.
- Fixed: `exponential:install exponential-oss` creates the tables of Exponential
  Platform Layouts when it is installed. Its pages in the administration ended
  with an error before.
- Fixed: The migration that renames the tables of version 4.6 also finds them when a
  "schema_filter" of the project hides them. It then checks the database before it
  changes anything, and leaves renamed tables alone.
- Added: `ibexa.shared_database.announce_changes: true` tells an Exponential with
  its own installation on the same database about every change made in the
  platform, so that it does not go on showing what it has cached. Off by default.
  Exponential needs the setting `SharedWithPlatform=enabled` for it. See
  `doc/exponential-settings.md`.
- Added: `exponential:database:adopt --widen-columns` gives a column that is too
  short in the database of an Exponential installation the length the platform
  needs. A default value of more than 50 characters for a text line could not be
  saved there. Without the option the command only names the column.
- Fixed: On Oracle, `exponential:database:adopt` and `exponential:database:check`
  named the numbers of an Exponential installation as too small. They hold 38
  digits.

## 6.0.0.11

- Added: `exponential:database:repair-keywords` gives versions made in Exponential
  the keywords back they lost on a shared database. It only lists them without
  `--apply`. See `doc/exponential-settings.md`.
- Fixed: A new installation stored the name of the start page without the mark
  "always available". Exponential found no name on a website without the language
  of the start page.
- Fixed: Installing again into a database that has the tables of Exponential works
  on SQLite and PostgreSQL. It stopped at an index or a column that was there.
- Fixed: `exponential:database:check` and `exponential:database:adopt` work in a
  database that has the tables of the platform beside those of Exponential when
  the platform is set to use those of Exponential. `check` could not look at it,
  and `adopt` stopped with an error.
- Fixed: `ibexa:doctrine:migrations:migrate` no longer widens the right of roles
  with a `state/assign` policy that is limited to a Location or a Subtree.
  Earlier releases removed this limitation, which gave the right in the whole
  content tree. The command now names these roles and leaves them unchanged. The
  notes of the release say how to find roles that were changed.

## 6.0.0.10

- Fixed: In a project with the Exponential kernel, `exponential:database:check`
  and `exponential:database:adopt` no longer advise the setting
  `ibexa.shared_database.names: exponential` when the content is in the tables of
  the platform. With it, the platform reads tables without content. If it is set,
  both name the line to remove.

## 6.0.0.9

- Fixed: A `schema_filter` of the project that hides the tables of the platform
  hid the languages from the 63rd on as well on SQLite.
- Fixed: With more than 62 languages and a TagsBundle before 7.0.1, which would
  lose keywords, nothing is saved. The message asks to update TagsBundle.
- Fixed: Installing the media demo again keeps what visitors sent in forms.
- Fixed: `exponential:install` took a database for empty when a `schema_filter` of
  the project hides the tables of the platform. The type `exponential-media`
  replaced the content there without a question. Now it refuses, as without the
  filter. `exponential:database:adopt` no longer takes hidden tables for missing.
- Fixed: `exponential:install` left the website without its data when a
  `schema_filter` of the project hides the tables of the platform.
- Fixed: `exponential:reindex` shows the number, the exit code and the error output
  of a process that failed. So far the error output was only in the log.
- Added: `exponential:settings:show` and `exponential:database:adopt` name the
  languages Exponential uses for a siteaccess and the project leaves out. Content
  only in such a language answers with the status 404, also the start page.
- Added: `exponential:database:switch` copies to and from Oracle (test version).
  A database that Exponential uses as well is not copied to or from it, and
  neither is one from Oracle in which triggers number the rows of a table: the
  command stops and names the tables.
- Fixed: On Oracle, `exponential:database:adopt` said of the tables of
  Exponential that they get "no number of its own". A trigger numbers them.
- Added: `exponential:database:switch` copies a database shared with Exponential
  to and from SQL Server too (test version).
- Fixed: `exponential:database:adopt` stopped on SQL Server in a database of
  Exponential that has content: it added required columns without their default.
- Fixed: On SQL Server and Oracle, `exponential:database:check` and
  `exponential:database:adopt` took the column `size` of Exponential's table
  `ezdfsfile` for missing. It is called `filesize` there.
- Fixed: `exponential:database:switch` made the default `N'...'` of a table of a
  project on SQL Server a text with the quotes. MySQL and MariaDB refused it.
- Added: `exponential:database:check` looks at the character set, the rights and
  the space of the user on Oracle.
- Added: `ibexa.orm.hide_platform_tables: true` keeps the tables of the platform
  out of `doctrine:migrations:diff`, `doctrine:schema:update` and
  `doctrine:schema:validate`, which would drop or rebuild them. It is off by
  default. Without it, the commands warn on the error output when tables of the
  platform are compared; their result stays the same. See `doc/databases.md`.
- Added: `exponential:database:check` warns about tables on MySQL and MariaDB
  that have another collation than the content table.
- Changed: `doctrine:schema:drop` removes only the tables of the entities, as on
  the lines 5 and 4.6. It removed those of the platform too, with all content.
  It still removes `ibexa_messenger_messages`, the table of the queue, which can
  hold waiting jobs: Symfony adds it. To remove every table on purpose, run
  `php bin/console doctrine:schema:drop --full-database --force`.
- Fixed: On Oracle, `exponential:database:check` no longer warns about long texts
  that are defined as in a new installation.
- Fixed: `ibexa:doctrine:migrations:diff` and `ibexa:doctrine:schema:dump-sql
  --compare` compare only the tables of the platform. They proposed to drop the
  tables of the project and those that record the migrations,
  `doctrine_migration_versions` and `ibexa_doctrine_migration_versions`.
- Fixed: On MySQL and MariaDB, the tables `exponential:database:adopt` adds, and
  those for more than 62 languages, get the collation of the content table. With
  another one, the database can refuse to compare their texts ("Illegal mix of
  collations"). Both say so when the options for new tables name another one.
- Fixed: The platform publishes a draft that Exponential made for a translation
  also when the content type has a field that is not translatable, as the folder
  has. It stopped with an error, and nothing was stored. The field keeps the
  value of the published version, in all languages.
- Fixed: Saving a content type keeps the "always available" entry in its names,
  descriptions and language mask, and in those of its fields. Without it,
  Exponential on the same database showed the class without a name, and left it
  out of its list, on a siteaccess that has none of the languages of the class.
  A type that was saved before gets the entry back when it is saved once more.
- Added: The platform saves on a website with more than 62 content languages:
  content with its versions, URL aliases, content types, object states and the
  languages. Up to 6.0.0.8 it refuses. `exponential:database:adopt --apply` and a
  migration note in the database that it can, which Exponential needs before it
  switches these languages on. Such a language is never the main one, and a
  selection field uses the options of the main language in it; options of its
  own are refused before anything is saved. Tags need a TagsBundle after 7.0.0.
  See `doc/content-languages.md`.
- Changed: Nothing is saved while the platform cannot read in the database
  whether the website has more than 62 languages. It went on before, and could
  remove translations. The database user needs the right to read the table
  `ibexa_site_data` (`ezsite_data` on a database of Exponential), as the one of
  an ordinary installation has; `exponential:database:check` reports it when it
  is missing. See `doc/content-languages.md`.
- Fixed: In a new installation on MySQL, MariaDB, SQLite, SQL Server, Oracle and
  MongoDB, the title of an article has the values for its position and for
  "thumbnail" it always had on PostgreSQL and in Exponential. They were swapped.
  Existing sites need no change: the title is the first field either way.
- Fixed: On a database shared with Exponential, Exponential can bookmark the pages
  of its administration. A foreign key from the bookmarks to the locations refused
  that. A migration drops it, and the platform removes the bookmarks of a deleted
  location itself. SQLite keeps the key in an existing database.
- Fixed: When content is deleted, the cache forgets the content below it too.
- Fixed: The path above a custom URL alias, such as `/team` for `/team/people`,
  can be looked up when it has no destination of its own: a visitor gets the
  start page and not an error. `URLAlias::$destination` is null then.

## 6.0.0.8

- Added: `exponential:database:switch` copies to and from SQL Server (test
  version). A database that Exponential uses as well is not copied to or from it.
- Added: `exponential:database:check` looks at the rights and the locking of SQL
  Server too.
- Added: `exponential:database:switch` names the check constraints it does not
  copy, and on SQL Server also the conditions, the descending order and the added
  columns of indexes.
- Fixed: On SQL Server, `exponential:database:check` no longer warns about long
  texts that are defined as in a new installation.
- Fixed: Content loads on MySQL and MariaDB with more than 62 languages switched
  on, also if the tables of the site do not have the collation
  `utf8mb4_unicode_520_ci`. Loading stopped with "Illegal mix of collations".
- Fixed: Content keeps its other languages when the platform publishes a draft that was made in Exponential, for example
  through REST or GraphQL.
- Fixed: The platform removes the bookmarks of a location itself, and a migration
  drops the foreign key from the bookmarks to the locations. With this key,
  Exponential could not bookmark the pages of its administration on a database
  both use. In SQLite the key stays in existing databases.

## 6.x, up to 6.0.0.7

- Fixed: `cache:clear` works without debug mode on MongoDB (test version). It
  stopped when Doctrine prepared its entities, which needs an SQL database.
- Added: `exponential:database:check` tells whether the platform can work with
  the configured database: PHP extension, connection, product and version,
  character set, rights of the user, missing tables and columns, and whether an
  Exponential shares it. It only reads, has an exit code for scripts and
  `--format=json`, and names what to do about each fault. On MongoDB it looks at
  the replica set, the rights, the collections and the indexes, and names the PHP
  library `mongodb/mongodb` if Exponential needs it in the project and it is missing.
- Added: `exponential:database:switch` copies the database of a site into another,
  empty one, in every direction between MySQL, MariaDB, PostgreSQL and SQLite,
  and compares rows, values and the counters for new ids. It only reads the old
  database, changes no setting and says at the end what to set. `--dry-run`
  names the values that would not fit, `--resume` goes on after an interruption.
- Updated: `exponential:install` runs the same check first. It stops with the
  exit code 10 before it writes anything when an installation cannot work, for
  example without the right to create tables.
- Added: On MongoDB (test version), the commands for tables and migrations say that
  there are none, and what to use instead. Those that only look end with 0, those
  that would change the database do not.
- Fixed: `exponential:reindex` says how many content items could not be indexed
  and names them. It ends with the exit status 3 when only some are missing, and
  with 1 when nothing could be indexed. Before, it reported success. A faulty
  item no longer keeps the others of its portion out of the index.
  `exponential:install` shows a missing item as a warning and completes.
- Added: `ibexa.shared_database.used_by_exponential: true` says that an
  Exponential outside the project uses the database. The migrations that change
  its tables and Doctrine's commands that remove them then stop also when the
  database has a release entry of the platform. `exponential_root` implies it.
- Added: `exponential:database:convert` prepares the database of an Exponential
  that is given up for the migrations. See `doc/exponential-database-adopt.md`.
- Updated: `doctrine:database:drop` stops on a database Exponential uses too.
- Fixed: `exponential:install --delete-existing-content` stops on the database of
  a separate Exponential before it changes anything. `exponential-media` dropped
  the tables of tags and collected information, and then the migrations stopped.
- Updated: The migration that renames the tables of version 4.6 checks first
  that the database has everything it needs. When the migrations of version 4.6
  are not recorded, a message says to run them with that version first.
- Fixed: The import of the platform's first data is skipped when the platform
  already has its own content table.
- Added: On a database shared with Exponential, content, names, content types and
  object states are read in all content languages, also beyond the 62 that a
  language mask can hold. Saving on such a website is still refused. Websites
  with up to 62 languages send the same queries as before, and in addition ask
  the database at most every five minutes whether there are more. New languages
  and names of object states beyond the 62nd are noticed like the others.
- Fixed: The list of versions no longer gives a warning, or an error in debug
  mode, for a draft that was opened in Exponential and not saved yet.
- Updated: Copying a subtree publishes each copy without reading it again before
  and after. A class that extends the content handler is still called through
  its `publish()`.
- Added: The update adds five empty tables for further content languages, beyond
  the 62 that a language mask can hold. On a database
  shared with Exponential it adds the ones that are not there; the update of
  Exponential has the same tables and skips what exists.
- Updated: The search index in the database reads the field definitions of an
  item together instead of one by one. Items with three or more fields are
  indexed faster. A project that extends or replaces one of the
  content type handlers is asked for each definition as before.
- Fixed: Publishing a translation keeps the names the other languages got since
  the draft was made. With drafts in two languages, published one after another,
  the second one used to bring back the old name of the first language.
- Fixed: A password written URL-encoded in `SESSION_SAVE_PATH` or
  `SESSION_HANDLER_ID`, for example `auth=Ab%2Bc`, is used as given. It used to
  be read as the container parameter `2Bc`, which stopped the application.
  References to parameters and environment variables work as before, with one
  exception: a parameter that is set only by another bundle and whose name
  starts with two hexadecimal digits, for example `%database_dir%`, is not
  resolved in these two variables. Set it in the configuration of the
  application, or name it differently.
- Fixed: A draft in a new language can be created when an image field that is
  not translatable is empty.
- Fixed: An error of the database is reported as a `DatabaseException` in five
  more places: loading the content types that have a field of a certain type,
  and reading, counting, listing and saving user preferences. The first one let
  the exception of Doctrine DBAL pass, the others threw a `RuntimeException`.
  `DatabaseException` is a `RuntimeException`, so code that catches that one
  works as before.
- Fixed: The file cluster writes a file over the row of a deleted one inside a
  transaction on PostgreSQL. Other errors of the database, for example a missing
  table, are now reported; they used to be answered with a second statement that
  hid the cause.
- Fixed: Two conditions of the same kind in one query keep a value each: source,
  destination and type of URL wildcards, type and status of notifications. The
  last value used to count for both. The same goes for sorting by the distances
  to two places.
- Updated: `%` and `_` typed into the search of the URL list and of the URL
  wildcards, and into the full text search, stand for themselves. They used to
  act as wildcards, which was never documented: whoever typed `%` on purpose
  finds less now. `*` works as before.
- Fixed: Removing an image keeps the reference to another image with a similar
  name in the same version. `_` in the name used to stand for any character.
- Fixed: Searches for content names, field values, user logins and email
  addresses find a text with `%`, `_` or a backslash on every database. SQLite
  found nothing for `web_*` before.
- Fixed: Only files of the requested directory are streamed. When the web
  server does not serve a file of the storage itself, the platform streams it,
  images only. A request path with `..`, `.` or a backslash instead of a slash
  is answered with 404 now, before the storage resolves it. File names that
  contain dots are not affected.
- Updated: `exponential:reindex --processes=auto` (the default, and what
  `exponential:install` runs) reindexes in one process when the legacy search
  engine writes the index into an SQLite database. The parallel child
  processes all waited for the write lock of the one database file: the 290
  items of the media demo took over two minutes, some children failed with
  "There is already an active transaction", and in the Exponential Platform
  Nexus project the reindex ran past the installer's 300 second limit, so
  `exponential:install exponential-media` failed on SQLite. An explicit
  `--processes` value is kept.
- Updated: `exponential-media` empties and checks the tables a project hides
  from Doctrine with `doctrine.dbal.schema_filter`. The Exponential Platform
  Nexus project hides `nglayouts_*`, so the installer did not see the
  Exponential Layouts tables: it left the root rule group the layouts-core
  MySQL and PostgreSQL schema files insert in place, and the demo data
  inserted it again. 6.0.0.3 failed there with "Duplicate entry '1-1' for key
  'PRIMARY'" on MySQL/MariaDB and "duplicate key value violates unique
  constraint nglayouts_rule_group_pkey" on PostgreSQL. Every database now ends
  up with exactly one root rule group, whether the layouts-core schema inserts
  it or not, and a second install on top of the first is a fresh install
  again with the filter set.
- Updated: The content view controllers are allowed as fragment controllers
  under Symfony 8. `render(controller('ibexa_content::embedAction'))` and the
  other content view fragments (embeds and relations in content_fields.html.twig)
  failed with "Callable ... is not allowed as a controller", because Symfony 8
  accepts only AbstractController and #[AsController] classes there. Core
  registers `Ibexa\Core\MVC\Symfony\Controller\Controller` (and so every
  subclass), QueryController and QueryRenderController with
  `ControllerResolver::allowControllers()`.
- Updated: `exponential-oss` creates the tables of the Exponential legacy kernel
  when the project has `ezpublish_legacy`, as `exponential-media` does and as
  the 5.1 line did. In 6.0.0.2 the legacy kernel of an Exponential Platform
  Legacy project found tables such as `ezdiscountrule` missing.
- Updated: The install data lets the Anonymous role log in to every siteaccess
  (its user/login policy no longer carries the SiteAccess limitation of "site")
  and gives it shop/buy, as on the 5.1 line. In 6.0.0.2 the Exponential legacy
  kernel sent anonymous visitors of `legacy_site` and `legacy_admin` to the
  login page after `exponential:install exponential-oss`.
- Updated: `exponential-media` installs the Exponential Layouts root rule group
  (uuid `00000000-0000-0000-0000-000000000000`, id 1) and its
  `nglayouts_rule_group_data` row with the demo data, as the Layouts migration
  Version010300 does. 6.0.0.2 left them out on SQLite (the layouts-core
  MySQL and PostgreSQL schema files insert them, its SQLite schema does not),
  so the layouts resolver failed with "Could not find rule group with
  identifier 00000000-0000-0000-0000-000000000000" and the front page
  answered 500.
- Updated: The console commands are named `exponential:` (`exponential:install`,
  `exponential:reindex` and the rest), as on the 5.1 line. Every `ibexa:` name
  stays registered as an alias, so projects and scripts that call the upstream
  names keep working.
- Added: The installer types `exponential-oss` (the core install, like
  `ibexa-oss`) and `exponential-media` (the media site demo) on MySQL/MariaDB,
  PostgreSQL and SQLite, as on the 5.1 line. `exponential-media` installs the
  core schema through the Doctrine Migrations, the Exponential Layouts tables
  from layouts-core, the legacy kernel tables when the project has
  `ezpublish_legacy`, and the demo data of `data/<platform>/media_*.sql`; the
  demo images come from netgen/media-site-data.
- Updated: The language bitmask is kept. The upstream IBX-13142 series
  (#941 to #946, #964, #965) and IBX-13433 (#1007) are reverted, so the
  `language_mask` and `initial_language_id` columns, the always available bit,
  power-of-two language ids and `MaskGenerator` stay, and the Exponential legacy
  kernel and TagsBundle keep working on a shared database. See UPGRADE.md.
- Added: A CI workflow that runs on the fork's GitHub-hosted runners.
