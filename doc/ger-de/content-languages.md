# Mehr als 62 Sprachen für Inhalte

English: [More than 62 content languages](../content-languages.md)

Eine Sprache für Inhalte hat einen von 62 Plätzen in den Sprachmasken der Datenbank. Auf einer Datenbank, die mit
Exponential geteilt wird, kann eine Website mehr Sprachen haben. Eingeschaltet werden sie in Exponential.

## Was die Plattform heute damit macht

- Sie liest Inhalte, Namen, URL-Aliase, Inhaltstypen, Objektzustände und die Liste der Sprachen in allen Sprachen.
- Sie speichert auf einer solchen Website noch nichts. Das steht dann in der Meldung, und nichts wird geändert. Machen
  Sie die Änderung in Exponential.

## Das Recht, ibexa_site_data zu lesen

Die Plattform liest in der Tabelle `ibexa_site_data`, ob die Website mehr als 62 Sprachen hat. Auf einer Datenbank mit
den Tabellennamen von Exponential heißt sie `ezsite_data`. Kann die Plattform das nicht lesen, speichert sie nichts: Ohne
dieses Wissen könnten Übersetzungen verloren gehen.

- **Die Datenbank fällt kurz aus:** Die Meldung sagt, dass das meist vorübergeht. Die Antwort bleibt fünf Minuten im
  Cache und wird in dieser Zeit verwendet.
- **Der Datenbankbenutzer darf die Tabelle nicht lesen:** Die Meldung nennt die Tabelle. Geben Sie dem Benutzer das Recht,
  sie zu lesen. Auch der Befehl `php bin/console exponential:database:check` meldet das. Der Benutzer einer gewöhnlichen
  Installation hat dieses Recht.
- **Es gibt die Tabelle nicht:** Die Website hat höchstens 62 Sprachen, und alles funktioniert. Oracle antwortet bei einer
  fehlenden Tabelle und bei einem fehlenden Recht gleich. Dort gehören die Tabellen dem Datenbankbenutzer, und er kann
  sie lesen.

## Grenzen der Sprachen ohne Platz

Diese Grenzen bleiben, wenn das Speichern möglich ist. In Exponential gelten sie auch.

- **Hauptsprache:** Inhalte, Inhaltstypen, Objektzustände und ihre Gruppen brauchen eine Hauptsprache mit einem Platz.
  Die anderen Sprachen sind Übersetzungen.
- **Optionen eines Auswahlfelds:** Eine Sprache ohne Platz verwendet die Optionen der Hauptsprache. Eigene Optionen
  werden abgelehnt, bevor etwas gespeichert wird, und die Meldung nennt das Feld und die Sprache. Verwenden Sie dort die
  Optionen der Hauptsprache, oder geben Sie der Sprache einen der 62 Plätze. Namen und Beschreibungen von Feldern lassen
  sich in jede Sprache übersetzen.
- **URL-Aliase:** Eine Location hat eine Adresse in einer Sprache ohne Platz nur neben einer in einer Sprache mit
  Platz. Ein eigener URL-Alias in einer solchen Sprache kann zu einem Ziel mit bis zu 255 Byte führen. Ein längeres wird abgelehnt,
  bevor etwas gespeichert wird.
