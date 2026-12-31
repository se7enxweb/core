# More than 62 content languages

Deutsch: [Mehr als 62 Sprachen für Inhalte](ger-de/content-languages.md)

A content language has one of 62 places in the language masks of the database. On a database shared with Exponential,
a website can have more languages than that. They are switched on in Exponential.

## What the platform does with them today

- It reads content, names, URL aliases, content types, object states and the list of languages in all languages.
- It does not save anything on such a website yet. It says so in the message, and nothing is changed. Make the change in
  Exponential.

## Limits of the languages without a place

These limits stay when saving is possible. Exponential has them too.

- **Main language:** content, content types, object states and their groups need a main language with a place. The others
  are translations.
- **Options of a selection field:** a language without a place uses the options of the main language. Options of its own
  are refused before anything is saved, and the message names the field and the language. Use the options of the main
  language there, or give the language one of the 62 places. Names and descriptions of fields can be translated into
  every language.
- **URL aliases:** a location has an address in a language without a place only next to one in a language with a place.
  A custom URL alias in such a language can lead to a destination of up to 255 bytes; a longer one is refused before
  anything is saved.
