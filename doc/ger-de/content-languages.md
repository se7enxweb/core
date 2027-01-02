# Mehr als 62 Sprachen für Inhalte

English: [More than 62 content languages](../content-languages.md)

Eine Sprache für Inhalte hat einen von 62 Plätzen in den Sprachmasken der Datenbank. Auf einer Datenbank, die mit
Exponential geteilt wird, kann eine Website mehr Sprachen haben. Eingeschaltet werden sie in Exponential.

## Was die Plattform damit macht

Sie liest und speichert Inhalte, Namen, URL-Aliase, Inhaltstypen, Objektzustände und die Liste der Sprachen in allen
Sprachen. Die Nummern der Sprachen ohne Platz beginnen bei 1000000001. Die Plattform und Exponential speichern sie gleich.

Die Versionen 6.0.0.7 und 6.0.0.8 speichern auf einer solchen Website nichts. Das steht dann in der Meldung, und nichts wird
geändert.

**Version 6.0.0.6 und ältere kennen diese Sprachen nicht.** Sie speichern trotzdem, und Übersetzungen gehen verloren.
Schalten Sie die Sprachen nicht ein, solange eine solche Version die Datenbank benutzt.

## Einschalten

**Schalten Sie diese Sprachen auf Oracle, SQL Server und MongoDB für eine öffentliche Website noch nicht ein.** Dass
Exponential und die Plattform abwechselnd mit einer Datenbank arbeiten, ist auf SQLite, MySQL, MariaDB und PostgreSQL
getestet.

1. Bringen Sie jede Plattform auf dieser Datenbank auf eine Version nach 6.0.0.8 und das TagsBundle, wo es verwendet
   wird, auf eine Version nach 7.0.0. Eine zweite Plattform auf der Datenbank kann Exponential nicht erkennen.
2. Führen Sie auf einer Datenbank von Exponential `php bin/console exponential:database:adopt --apply` aus, auf einer
   Datenbank der Plattform die Migrationen. Auf MongoDB führen Sie `php bin/console exponential:install exponential-oss`
   aus: Der Befehl behält die Inhalte. Verwenden Sie diesen Befehl auf einer bestehenden Website nur mit MongoDB, nie mit
   einer anderen Datenbank. Mit diesem Schritt steht für Exponential in der Datenbank, dass die Plattform in diesen
   Sprachen speichern kann.
3. Schalten Sie die Sprachen in Exponential mit `./console exp:language:extra enable` ein. Der Befehl sagt, was fehlt und
   wann Sie ihn ein zweites Mal ausführen.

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

Diese Grenzen gelten auch in Exponential.

- **Hauptsprache:** Inhalte, Inhaltstypen, Objektzustände und ihre Gruppen brauchen eine Hauptsprache mit einem Platz.
  Die anderen Sprachen sind Übersetzungen.
- **Optionen eines Auswahlfelds:** Eine Sprache ohne Platz verwendet die Optionen der Hauptsprache. Eigene Optionen
  werden abgelehnt, bevor etwas gespeichert wird, und die Meldung nennt das Feld und die Sprache. Verwenden Sie dort die
  Optionen der Hauptsprache, oder geben Sie der Sprache einen der 62 Plätze. Namen und Beschreibungen von Feldern lassen
  sich in jede Sprache übersetzen.
- **URL-Aliase:** Eine Location hat eine Adresse in einer Sprache ohne Platz nur neben einer in einer Sprache mit
  Platz. Ein eigener URL-Alias in einer solchen Sprache kann zu einem Ziel mit bis zu 255 Byte führen. Ein längeres wird abgelehnt,
  bevor etwas gespeichert wird.
