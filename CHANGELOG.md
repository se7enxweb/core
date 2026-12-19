# Changelog

Changes specific to the Exponential 6.x line of this repository. Upstream
changes are listed in the `ibexa/core` release notes.

## 6.x (unreleased)

- Updated: The console commands are named `exponential:` (`exponential:install`,
  `exponential:reindex` and the rest), as on the 5.1 line. Every `ibexa:` name
  stays registered as an alias, so projects and scripts that call the upstream
  names keep working.
- Added: The installer types `exponential-oss` (the core install, like
  `ibexa-oss`) and `exponential-media`. `exponential-media` is the
  `netgen-media` installer of the site installer bundle under the Exponential
  name, with the same netgen/media-site-data schema, data and storage files; it
  is available whenever that installer is.
- Updated: The language bitmask is kept. The upstream IBX-13142 series
  (#941 to #946, #964, #965) and IBX-13433 (#1007) are reverted, so the
  `language_mask` and `initial_language_id` columns, the always available bit,
  power-of-two language ids and `MaskGenerator` stay, and the Exponential legacy
  kernel and TagsBundle keep working on a shared database. See UPGRADE.md.
- Added: A CI workflow that runs on the fork's GitHub-hosted runners.
