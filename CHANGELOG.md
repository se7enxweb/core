# Changelog

Changes specific to the Exponential 6.x line of this repository. Upstream
changes are listed in the `ibexa/core` release notes.

## 6.x (unreleased)

- Updated: The language bitmask is kept. The upstream IBX-13142 series
  (#941 to #946, #964, #965) and IBX-13433 (#1007) are reverted, so the
  `language_mask` and `initial_language_id` columns, the always available bit,
  power-of-two language ids and `MaskGenerator` stay, and the Exponential legacy
  kernel and TagsBundle keep working on a shared database. See UPGRADE.md.
- Added: A CI workflow that runs on the fork's GitHub-hosted runners.
