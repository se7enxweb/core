# Upgrade notes for the Exponential 6.x line

## 6.0.0.6: a database Exponential uses as well

`ibexa:doctrine:migrations:migrate` stops on the database of an Exponential
installation instead of renaming its tables. When the database also has a
release entry of the platform and an Exponential outside the project still
uses it, say so before you run the migrations:

```yaml
ibexa:
    shared_database:
        used_by_exponential: true
```

A project that comes from version 4.6 with
`ibexa.shared_database.exponential_root` gets an error about an unknown
option. Replace the line by `used_by_exponential: true` as long as that
Exponential uses the database, otherwise remove it. See
`doc/exponential-shared-database.md`, also for converting a database for good.

Before you upgrade a site of version 4.6, run
`ibexa:doctrine:migrations:migrate` once with version 4.6. Its installer does
not record the migrations, and the migrations of this version then stop with
a message that says so.

## Deliberate divergence from upstream: the language bitmask is kept

The 6.x line of this repository (`se7enxweb/exponential-platform-dxp-core`)
**keeps the language bitmask**. Upstream `ibexa/core` 6.0 removed it in the
IBX-13142 series (#941 to #946, #964, #965) and built IBX-13433 (#1007) on top
of that. All of those commits are reverted here, on purpose.

Why: the Exponential legacy kernel and TagsBundle read and write the same
database as this repository. Both rely on the bitmask columns, so removing them
would break every installation that runs them side by side.

What 6.x therefore keeps:

- `language_mask` on content, versions, content types and object states,
  `lang_mask` on URL aliases, and `initial_language_id`, in `schema.yaml` and
  the install SQL;
- bit `1` of a mask as the "always available" flag;
- language ids that are powers of two (2, 4, 8, ...), never renumbered;
- `MaskGenerator` and the gateways and search criteria handlers built on it.

What 6.x does not have:

- the translation join tables and their backfill, the foreign keys from the
  language id columns, the bitmask removal and the language renumbering
  Doctrine Migrations of upstream 6.0.

Upgrading from 5.x: nothing to do for the languages; the schema stays as it is.

A database that already ran upstream 6.0's IBX-13142 migrations (bitmask
columns dropped, languages renumbered) is not supported by this line. Restore
it from a backup taken before those migrations, or install from 5.x data.

When upstream changes are synchronised into 6.x, the IBX-13142 series and
anything built on it stay reverted; each revert is its own commit, so the
series can be re-applied cleanly if this decision ever changes.
