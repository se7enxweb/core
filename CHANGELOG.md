# Changelog

Changes specific to the Exponential 6.x line of this repository. Upstream
changes are listed in the `ibexa/core` release notes.

## 6.x (unreleased)

- Fixed: Doctrine commands and migrations stop on a database Exponential uses
  too, on request also with `ibexa.shared_database.used_by_exponential`.
  `doctrine:schema:update --force` removed the tables of Exponential, and
  `ibexa:doctrine:migrations:migrate` renamed them, so that Exponential did not
  work any more. `exponential:install` stops as well, before it changes
  anything: `exponential-media` dropped the tables of tags and collected
  information first. A site of the platform is upgraded as before, and
  `exponential:database:convert` converts the database of an Exponential that
  is given up. The migration that renames checks first that the database has
  everything it needs, as MySQL and MariaDB cannot undo half of it. See
  `doc/exponential-shared-database.md`.
- Fixed: The import of the platform's first data is skipped when the platform
  already has its own content table, instead of failing on empty tables of
  Exponential.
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
