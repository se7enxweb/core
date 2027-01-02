# More than 62 content languages

Deutsch: [Mehr als 62 Sprachen für Inhalte](ger-de/content-languages.md)

A content language has one of 62 places in the language masks of the database. On a database shared with Exponential,
a website can have more languages than that. They are switched on in Exponential.

## What the platform does with them

It reads and saves content, names, URL aliases, content types, object states and the list of languages in all languages.
The number of a language without a place starts at 1000000001. The platform and Exponential store them in the same way.

Versions 6.0.0.7 and 6.0.0.8 do not save anything on such a website. They say so in the message, and nothing is changed.

**Version 6.0.0.6 and older do not know these languages.** They do save, and translations are lost. Do not switch the
languages on while such a version uses the database.

## Switching them on

**On Oracle, SQL Server and MongoDB, do not switch these languages on yet for a public site.** Exponential and the platform
taking turns on one database is tested on SQLite, MySQL, MariaDB and PostgreSQL.

1. Bring every platform on this database to a version after 6.0.0.8, and the TagsBundle to a version after 7.0.0 where it
   is used. Exponential cannot see a second platform on the database.
2. Run `php bin/console exponential:database:adopt --apply` on a database of Exponential, or the migrations on a database
   of the platform. On MongoDB, run `php bin/console exponential:install exponential-oss`: it keeps the content. Use this
   command on an existing website only on MongoDB, never on another database. This step notes in the database, for
   Exponential, that the platform can save in these languages.
3. Switch them on in Exponential with `./console exp:language:extra enable`. The command says what is missing, and when
   to run it a second time.

## The right to read ibexa_site_data

The platform reads in the table `ibexa_site_data` whether the website has more than 62 languages. On a database with the
table names of Exponential it is `ezsite_data`. When it cannot read that, it saves nothing: going on without knowing it
could lose translations.

- **The database fails for a moment:** the message says that this is usually temporary. The answer is kept in the cache
  for five minutes, and it is used in that time.
- **The database user is not allowed to read the table:** the message names the table. Give the user the right to read it.
  The command `php bin/console exponential:database:check` reports this too. A user of an ordinary installation has the
  right.
- **There is no such table:** the website has no more than 62 languages, and everything works. Oracle gives the same
  answer for a missing table and for a missing right. There the tables belong to the database user, who can read them.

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
