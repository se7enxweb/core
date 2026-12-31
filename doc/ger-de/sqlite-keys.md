# SQLite: Tabellen, die das Bearbeiten verhindern

English: [SQLite: tables that prevent editing](../sqlite-keys.md)

Drei Tabellen halten mehrere Versionen einer Zeile und haben den Schlüssel `(id, version)`: `ezcontentclass`,
`ezcontentclass_attribute` und `ezcontentobject_attribute`. In vorhandenen SQLite-Datenbanken können sie zwei Fehler haben:

- **Die `id` ist Pflicht.** Betroffen ist eine Plattform 4.6 auf SQLite, die mit core v4.6.24 bis v4.6.33.7 installiert
  wurde, wenn Exponential bis 6.0.14 dieselbe Datenbank verwendet. Exponential speichert eine Zeile zuerst und nummeriert
  sie gleich danach, so wie es sein eigenes Schema erlaubt. Ist die `id` Pflicht, kann es keine Inhalte und Klassen
  anlegen. Die Plattform selbst ist nicht betroffen, und spätere Versionen von Exponential kommen damit zurecht.
- **Der Schlüssel ist `(id)`.** Inhalte und Inhaltstypen lassen sich anlegen, aber das Bearbeiten scheitert mit
  `UNIQUE constraint failed: ezcontentobject_attribute.id`. Das Installationsprogramm von 4.6 verursacht das nicht; eine
  Datenbank, die von der Linie 3.3 kommt, kann den Fehler haben.

Neue Installationen haben beides nicht. MySQL, MariaDB und PostgreSQL sind nicht betroffen.

## Prüfen

    php bin/console exponential:sqlite:repair-keys

Der Befehl nennt die Tabellen, die einen der Fehler haben. Er ändert nichts.

## Reparieren

    php bin/console exponential:sqlite:repair-keys --apply

1. Der Befehl hält alle anderen Programme vom Schreiben ab. Sie warten; wählen Sie bei einer großen Datenbank eine ruhige
   Stunde.
2. Er schreibt eine Kopie der Datenbank daneben, mit dem Namen `<Datenbank>.before-key-repair-<Datum>-<Uhrzeit>`, und
   vergleicht jede Zeile der Kopie mit der Datenbank. `--copy=<Datei>` bestimmt einen anderen Ort. Eine vorhandene Datei
   wird nie überschrieben.
3. Er baut die Tabellen in einer Transaktion neu auf. Spalten, Indizes, Trigger und Zeilen bleiben gleich. Nur der
   Schlüssel und die Pflicht der `id` ändern sich.
4. Er vergleicht die Struktur, die Zahl der Zeilen und den Inhalt jeder Tabelle mit dem Stand davor und führt die
   Integritätsprüfung und die Prüfung der Fremdschlüssel von SQLite aus. Weicht etwas ab oder fällt der Strom aus, bleibt
   die Datenbank, wie sie war.

Ein zweiter Lauf findet nichts mehr zu reparieren. Für die Zeit der Reparatur braucht die Datenbank etwa das Doppelte ihrer
Größe als freien Platz. Nötig ist SQLite 3.27 oder neuer.

Die Kopie enthält alles, was die Datenbank enthält. Behalten Sie sie, bis Sie die Website geprüft haben, und schützen Sie
sie so gut wie die Datenbank selbst.

## Zurück zur Kopie

Halten Sie den Webserver und alle anderen Programme an, die die Datenbank verwenden. Legen Sie die jetzigen Dateien zur
Seite, auch die mit `-wal` und `-shm` am Ende, falls es sie gibt, und setzen Sie dann die Kopie ein:

    mv data.db data.db.repaired
    mv data.db-wal data.db.repaired-wal
    mv data.db-shm data.db.repaired-shm
    cp data.db.before-key-repair-20270101-120000 data.db

Besitzer und Rechte von `data.db` müssen dieselben sein wie vorher.

## exponential:reindex meldet Inhalt 54

Das gilt nur für Websites auf SQLite und der Linie 4.6, die mit core vor v4.6.33.9 und Exponential bis 6.0.14 installiert
wurden und bei denen `exponential:reindex` ein Element meldet, das nicht indexiert werden konnte, Inhalt 54, und mit dem
Status 3 endet. Das Element gehört zu den eigenen Einrichtungsdaten von Exponential. Seine Zeilenumbrüche wurden als die
zwei Zeichen `\n` gespeichert, deshalb kann die Plattform es nicht lesen.

Sichern Sie zuerst die Datenbankdatei. Führen Sie dann diese Anweisung auf der Datenbank aus:

    UPDATE ezcontentobject_attribute SET data_text = REPLACE(data_text, '\n', char(10))
    WHERE contentobject_id = (SELECT id FROM ezcontentobject WHERE id = 54 AND remote_id = '8b8b22fe3c6061ed500fbd2b377b885f')
      AND version IN (2, (SELECT current_version FROM ezcontentobject WHERE id = 54))
      AND data_type_string IN ('ezimage', 'ezinisetting') AND instr(data_text, '\n') > 0;

Sie ändert 2 Zeilen, oder 4, wenn das Element seitdem bearbeitet und veröffentlicht wurde. Danach:

    php bin/console cache:clear
    php bin/console exponential:reindex

`exponential:reindex` endet jetzt mit dem Status 0. Ältere Versionen dazwischen werden nicht geändert; die Plattform kann
sie nicht öffnen. Hat jemand die zwei Zeichen `\n` absichtlich in die INI-Einstellung dieses Elements geschrieben, werden
auch sie zu einem Zeilenumbruch.
