# SQLite

English: [SQLite](../database-sqlite.md)

SQLite bewahrt die ganze Datenbank in einer Datei auf und braucht keinen Server. Sie eignet sich für kleine Websites auf
einem Server, für Demos und für die Entwicklung. Den Stand aller Datenbanken finden Sie unter
[Datenbanken](databases.md).

## Voraussetzungen

- Die PHP-Erweiterung `pdo_sqlite`.
- Eine lokale Festplatte. Legen Sie die Datei nicht auf ein Netzlaufwerk.
- Schreibrechte auf die Datei **und ihr Verzeichnis** für den Benutzer des Webservers. SQLite und die Plattform legen
  Dateien neben der Datenbank an.
- Für Sicherungen das Programm `sqlite3`.

## Neue Installation

1. Setzen Sie die Adresse in `.env.local`. Das ist die Datei `var/data.db` des Projekts:

   ```dotenv
   DATABASE_URL="sqlite:///%kernel.project_dir%/var/data.db"
   ```

   Ein absoluter Pfad hat vier Schrägstriche: `sqlite:////srv/data/site.db`.

2. Installieren Sie als Benutzer des Webservers:

   ```bash
   php bin/console exponential:install exponential-oss
   ```

   Der Befehl legt die Datei, die Tabellen und die ersten Inhalte an, fragt nach einem neuen Passwort für den Benutzer
   `admin` und baut den Suchindex auf. Mit `exponential-media` statt `exponential-oss` installieren Sie die Demo-Website.
   Sie braucht das Paket mit den Demodaten und Exponential Platform Layouts.

3. Öffnen Sie die Website und melden Sie sich an.

In einem Skript beantwortet `--no-interaction` alle Fragen mit der Voreinstellung. Das Passwort wird dann nicht geändert:
Ändern Sie es selbst, bevor die Website öffentlich wird.

## Einstellungen

Das Paket `se7enxweb/doctrine-schema` hat einen eigenen Treiber für SQLite-Dateien. Er arbeitet ohne jede Einstellung. Das
sind die Voreinstellungen:

```yaml
# config/packages/ibexa_doctrine_schema.yaml
ibexa_doctrine_schema:
    sqlite:
        enabled: true
        wal: auto
        lock_directory: ''
        foreign_keys: false
        transaction_wait: 25
        cli_transaction_wait: 300
        statement_wait: 5000
        cli_statement_wait: 30000
```

| Einstellung | Bedeutung |
| --- | --- |
| `enabled` | `false` gibt den Treiber von Doctrine zurück, ebenso die Umgebungsvariable `EXP_SQLITE_DRIVER=off`. Speichern mehrere Personen gleichzeitig, können dann Änderungen verloren gehen. |
| `wal` | Im WAL-Modus behindern sich Lesen und Speichern nicht. `auto` schaltet ihn auf lokalen Festplatten ein, `on` auf jeder Festplatte, `off` ändert den Modus nie. |
| `lock_directory` | Absoluter Pfad des Verzeichnisses für die beiden Sperrdateien. Leer: neben der Datenbank. |
| `foreign_keys` | Mit `true` prüft SQLite die Fremdschlüssel. Lesen Sie zuerst [Fremdschlüssel](#fremdschlüssel). |
| `transaction_wait` | So viele Sekunden wartet ein Speichervorgang in einer Webanfrage auf andere. |
| `cli_transaction_wait` | Dasselbe auf der Kommandozeile. |
| `statement_wait` | So viele Millisekunden wartet eine einzelne Anweisung in einer Webanfrage. |
| `cli_statement_wait` | Dasselbe auf der Kommandozeile. |

Führen Sie nach einer Änderung `php bin/console cache:clear` aus.

### Mehrere Personen speichern gleichzeitig

SQLite erlaubt nur einen Speichervorgang zur selben Zeit. Der Treiber lässt die anderen in einer Warteschlange warten,
damit keine Änderung verloren geht. Die Warteschlange benutzt zwei kleine Dateien, `<Datenbank>.writer-lock` und
`<Datenbank>.writer-queue`. Löschen Sie sie nicht, solange die Website in Betrieb ist.

### Fremdschlüssel

SQLite prüft Fremdschlüssel nur auf Anweisung. In einer vorhandenen Datenbank können Zeilen stehen, die sie verletzen.
Dieser Befehl listet sie auf. Er darf nichts ausgeben, bevor Sie `foreign_keys: true` setzen:

```bash
sqlite3 var/data.db "PRAGMA foreign_key_check"
```

Schalten Sie die Prüfung aus, während eine Migration Tabellen ändert. Doctrine legt eine geänderte Tabelle neu an, und
SQLite würde die Zeilen löschen, die auf sie verweisen.

## Die Datenbank mit Exponential teilen

Die Plattform kann die SQLite-Datei einer Installation von Exponential 6 verwenden. Setzen Sie die Adresse auf diese Datei
und folgen Sie [Die Datenbank einer Exponential-Installation verwenden](exponential-database-adopt.md).

Linie 6 hat den Befehl dafür nur in Versionen, die neuer als 6.0.0.6 sind, siehe
[Datenbanken](databases.md#eine-datenbank-mit-exponential-nur-mit-der-richtigen-version).

- Beide müssen in die Datei und ihr Verzeichnis schreiben können. Lassen Sie sie unter demselben Benutzer laufen oder
  unter Benutzern einer gemeinsamen Gruppe.
- Ist in Exponential `SQLiteLockDirectory` gesetzt, setzen Sie `lock_directory` auf dasselbe Verzeichnis, als absoluten
  Pfad. Beide stehen dann in einer Warteschlange.
- Exponential bis 6.0.14 wartet nicht in der Warteschlange. Während die Plattform speichert, kann ein Speichervorgang dort
  mit einem Fehler enden.
- `foreign_keys: true` gilt nur für die Plattform. Exponential arbeitet weiter ohne diese Prüfung.

## Sicherung

Kopieren Sie nicht nur die Datenbankdatei, während die Website läuft. Im WAL-Modus steht ein Teil der Daten in
`<Datenbank>-wal`. Dieser Befehl macht eine vollständige Kopie, auch während die Website läuft:

```bash
sqlite3 var/data.db ".backup '/srv/backup/data.db'"
```

Bilder und Dateien stehen nicht in der Datenbank. Sichern Sie auch das Speicherverzeichnis (storage).

So spielen Sie eine Kopie zurück:

1. Halten Sie die Website und alles andere an, was die Datenbank verwendet.
2. Verschieben Sie die alte Datenbankdatei an einen anderen Ort, zusammen mit `<Datenbank>-wal` und `<Datenbank>-shm`,
   falls es sie gibt.
3. Legen Sie die Kopie an die Stelle der alten Datei, mit deren Eigentümer und Rechten.
4. Leeren Sie den Cache-Pool: `php bin/console cache:pool:clear ibexa.cache_pool`. Starten Sie dann die Website.

## Grenzen

- Ein Speichervorgang zur selben Zeit. Eine Website, auf der viele Personen gleichzeitig speichern, braucht einen
  Datenbankserver.
- Ein Server. Mehrere Webserver können die Datei nicht über ein Netzlaufwerk teilen.
- `exponential:reindex` läuft in einem Prozess, außer Sie setzen `--processes` selbst.
- Von ihrer ersten Anweisung an hält eine Transaktion alle anderen Speichervorgänge auf, bis sie endet. Halten Sie
  langsame Arbeit in eigenem Code außerhalb von Transaktionen.

## Häufige Fehler

| Meldung | Was zu tun ist |
| --- | --- |
| `could not find driver` | Installieren oder aktivieren Sie die PHP-Erweiterung `pdo_sqlite`, für den Webserver und für die Kommandozeile. |
| `unable to open database file` | Prüfen Sie den Pfad, die Zahl der Schrägstriche in `DATABASE_URL` und den Zugriff auf das Verzeichnis. |
| `attempt to write a readonly database` | Der Benutzer darf nicht in die Datei oder ihr Verzeichnis schreiben. Das passiert, nachdem ein Befehl als `root` ausgeführt wurde. Berichtigen Sie den Eigentümer. |
| `database is locked: the transaction could not start within 25 s; nothing was written` | Ein anderer Prozess hat die ganze Zeit gespeichert. Suchen Sie nach einem langen Import oder einem Programm, das hängt. Speichern Sie noch einmal. |
| `database is locked: another connection of this same process has a transaction open on this database, so waiting could never end; finish that transaction first. Nothing was written` | Code im Projekt benutzt zwei Verbindungen zur selben Datei gleichzeitig. Verwenden Sie eine, oder beenden Sie vorher die erste Transaktion. |
| `database is locked: this connection has not finished reading an earlier result, and another process has written since; fetch all rows or free the result first. Nothing was written` | Code im Projekt liest ein Ergebnis und speichert, bevor er alle Zeilen gelesen hat. Lesen Sie zuerst alle Zeilen. |
| `the transaction is over and must be rolled back before anything else is written; it ended with: ...` | SQLite hat die Transaktion nach einem früheren Fehler beendet, zum Beispiel weil die Festplatte voll ist. Das Ende der Meldung nennt diesen Fehler. |
| `SQLite: the lock file "..." cannot be opened, so the saves of this process do not stand in the queue of the other writers.` (im Fehlerprotokoll von PHP) | Geben Sie den Sperrdateien den Eigentümer und die Rechte der Datenbank, siehe unten. |

```bash
chown --reference=data.db data.db.writer-lock data.db.writer-queue
chmod --reference=data.db data.db.writer-lock data.db.writer-queue
```

## Linien 5 und 4.6

Unterschiede zu Linie 6:

| | Linie 5 | Linie 4.6 |
| --- | --- | --- |
| Erste Version von `se7enxweb/doctrine-schema` mit dem Treiber und seinen Einstellungen | 5.0.11.2 | 4.6.33.2 |
| `foreign_keys` | wie in Linie 6 | gibt es nicht |
| Typen für `exponential:install` | wie in Linie 6 | `exponential-oss` (die Voreinstellung) und `exponential-platform-dxp`. Beide installieren dasselbe |
| Neues Passwort bei der Installation | wird abgefragt | wird nicht abgefragt. Ändern Sie es, bevor die Website öffentlich wird |
| `exponential:reindex` | immer ein Prozess, wenn der Index in der Datenbank liegt | mehrere Prozesse. Ergänzen Sie `--processes=1` |
| Die Datei mit Exponential teilen | [nein](databases.md#eine-datenbank-mit-exponential-nur-mit-der-richtigen-version) | ja, ab 4.6.33.5 |

In Linie 4.6 können Tabellen einer älteren SQLite-Datenbank einen Fehler haben, der das Bearbeiten verhindert. Eine typische
Meldung ist `UNIQUE constraint failed: ezcontentobject_attribute.id`. Ab 4.6.33.8 listet dieser Befehl solche Tabellen auf
und ändert nichts:

```bash
php bin/console exponential:sqlite:repair-keys
```

Mit `--apply` schreibt er eine Kopie der Datenbank und repariert die Tabellen. Lesen Sie zuerst
[SQLite: tables that prevent editing](https://github.com/se7enxweb/core/blob/4.6/doc/sqlite-keys.md) (englisch).
