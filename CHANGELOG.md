# Changelog

Changes specific to the Exponential 6.x line of this repository. Upstream
changes are listed in the `ibexa/core` release notes.

## 6.x (unreleased)

- Updated: The install data lets the Anonymous role log in to every siteaccess
  (its user/login policy no longer carries the SiteAccess limitation of "site")
  and gives it shop/buy, as on the 5.1 line. In 6.0.0.2 the Exponential legacy
  kernel sent anonymous visitors of `legacy_site` and `legacy_admin` to the
  login page after `exponential:install exponential-oss`.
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
