# Upgrade notes for the Exponential 6.x line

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
- language ids that are powers of two (2, 4, 8, ...), never renumbered. Languages
  beyond the 62 of a mask have ids from 1000000001 on and tables of their own;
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

## More than 62 content languages

This applies to the first release after 6.0.0.8. It can save on a website with
more than 62 content languages; up to 6.0.0.8 the platform refuses. A migration
notes this in the database. On a database that Exponential uses as well, run
`php bin/console exponential:database:adopt --apply` instead. On MongoDB, run
`php bin/console exponential:install exponential-oss`, which keeps the content.
Use this command on an existing website only on MongoDB, never on another
database. Websites with up to 62 languages keep their data and work as before.

With tags, update both packages in one command. Composer does not install
TagsBundle 7.0.0 or older next to this release. An update of this package alone,
or without the option, leaves it at its old version without an error:

    composer update se7enxweb/exponential-platform-dxp-core se7enxweb/tagsbundle --with-all-dependencies

Without tags:

    composer update se7enxweb/exponential-platform-dxp-core --with-all-dependencies

If more than one platform works on the database, update all of them before you
switch the languages on in Exponential: it cannot see the others. See
`doc/content-languages.md`.

## The database user must be able to read `ibexa_site_data`

This applies to the first release after 6.0.0.8. The table says whether the
website has more than 62 content languages. On a database with the table names
of Exponential it is `ezsite_data`. The platform saves nothing while it cannot
read it, because it could remove translations otherwise.

The user of an ordinary installation has this right. If yours has rights on
single tables only, run `php bin/console exponential:database:check` after the
upgrade: it reports the missing right. See `doc/content-languages.md`.

## A `schema_filter` that hides the tables of the platform

If you update from a version older than 6.0.0.8 and a `schema_filter` of your
project hides the tables of the platform, switch the filter off while you update.
