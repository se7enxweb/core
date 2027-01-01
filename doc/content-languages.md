# More than 62 content languages

A content language has one of 62 places in the language masks of the database. A website can have more languages than
that. They are switched on in Exponential. On this version only Platform Legacy 5 can do that, as its own Exponential
works with the table names of this version.

## What the platform does with them

It reads and saves content, names, URL aliases, content types, object states and the list of languages in all languages.
The number of a language without a place starts at 1000000001. The platform and Exponential store them in the same way.

Version 5.1.6 does not save anything on such a website. It says so in the message, and nothing is changed.

**Version 5.1.5 and older do not know these languages.** They do save, and translations are lost. Do not switch the
languages on while such a version uses the database.

## Switching them on

1. Bring every platform on this database to a version after 5.1.6, and the TagsBundle to a version after 6.0.3 where it
   is used. Exponential cannot see a second platform on the database.
2. Run the migrations. They create the tables for these languages, and note in the database, for Exponential, that the
   platform can save in them. A new installation has both.
3. In Platform Legacy 5, bring the extension `sevenx_exponential_platform_v5_database_translator` to a version after
   1.0.2. Do not switch the languages on with an older one: Exponential cannot save content types with it then.
4. Switch them on in Exponential with `./console exp:language:extra enable`. The command says what is missing, and when
   to run it a second time.

Without step 4 nothing changes for a website with up to 62 languages.

When the database user is not allowed to read the table `ibexa_site_data`, the platform saves nothing. See
[The right to read ibexa_site_data](exponential-shared-database.md#the-right-to-read-ibexa_site_data).

## Limits of the languages without a place

Exponential has these limits too.

- **Main language:** content, content types, object states and their groups need a main language with a place. The others
  are translations.
- **Options of a selection field:** a language without a place uses the options of the main language. Options of its own
  are refused before anything is saved, and the message names the field and the language. Use the options of the main
  language there, or give the language one of the 62 places. Names and descriptions of fields can be translated into
  every language.
- **URL aliases:** a location has an address in a language without a place only next to one in a language with a place.
  A custom URL alias in such a language can lead to a destination of up to 255 bytes; a longer one is refused before
  anything is saved.
