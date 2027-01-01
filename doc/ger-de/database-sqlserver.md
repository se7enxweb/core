# SQL Server

English: [SQL Server](../database-sqlserver.md)

**SQL Server ist in Vorbereitung und wird noch nicht unterstützt.** Sie können es mit einer Kopie Ihrer Daten ausprobieren,
nicht auf einer öffentlichen Website. Die Tests der Plattform laufen auf SQL Server 2022. Den Stand aller Datenbanken finden
Sie unter [Datenbanken](databases.md).

**Ab Version 6.0.0.9 der Plattform lässt sich eine neue Website installieren.** Sie braucht `se7enxweb/user` ab Version
6.0.0.4 und `se7enxweb/messenger` ab Version 6.0.0.3. In einem Test wurde eine neue Website der Edition DXP auf SQL
Server 2022 installiert und im Browser benutzt.

**Eine gemeinsame Datenbank für die Plattform und Exponential** ist ab 6.0.0.9 ebenfalls getestet: eine neue
Installation von Exponential, danach `exponential:database:adopt --apply`, danach Speichern und Lesen abwechselnd auf
beiden Seiten. Sie braucht den Hauptzweig (`main`) von Exponential.

Noch nicht getestet:

- jede andere Version von SQL Server. Der Treiber ist für 2017 und neuer geschrieben
- Azure SQL Database und Azure SQL Managed Instance
- die Suche mit Solr auf einer Website mit SQL Server
- eine gemeinsame Datenbank mit Exponential, die schon ältere Inhalte oder mehr als 62 Sprachen hat
- eine neue Website der Edition Nexus, eine mit Demo-Inhalten und eine mit Exponential Platform Layouts
- verschlüsselte Verbindungen mit geprüftem Zertifikat und das Lesen von Replikaten

## Voraussetzungen

- SQL Server 2022.
- Die PHP-Erweiterung `sqlsrv`. Die Erweiterung `pdo_sqlsrv` genügt nicht.
- Der ODBC-Treiber von Microsoft. Die Tests verwenden Version 18 (`msodbcsql18`).
- Die Plattform ab Version **6.0.0.9**, `se7enxweb/doctrine-schema` ab Version **6.0.0.6** und
  `se7enxweb/doctrine-migrations` ab Version **6.0.0.2**. Die letzten beiden aktualisieren Sie mit
  `composer update se7enxweb/doctrine-schema se7enxweb/doctrine-migrations`.

Prüfen Sie die Erweiterung auf der Kommandozeile und für den Webserver:

```bash
php --ri sqlsrv
```

## Neue Installation

1. Legen Sie die Datenbank, eine Anmeldung und einen Benutzer an, zum Beispiel mit `sqlcmd`:

   ```sql
   CREATE DATABASE site;
   GO
   ALTER DATABASE site SET READ_COMMITTED_SNAPSHOT ON;
   GO
   CREATE LOGIN site WITH PASSWORD = 'A-long-Passw0rd';
   GO
   USE site;
   CREATE USER site FOR LOGIN site;
   ALTER ROLE db_owner ADD MEMBER site;
   GO
   ```

   Lassen Sie `READ_COMMITTED_SNAPSHOT` nicht weg. Damit wartet das Lesen nicht auf das Speichern. Alle Tests laufen mit
   dieser Einstellung.

2. Setzen Sie die Adresse in `.env.local`:

   ```dotenv
   DATABASE_URL="sqlsrv://site:A-long-Passw0rd@127.0.0.1:1433/site"
   ```

   Sie muss mit `sqlsrv://` beginnen. Eine Adresse mit `mssql://` benutzt eine andere PHP-Erweiterung und nicht diesen
   Treiber. Zu Sonderzeichen im Passwort siehe [Datenbanken](databases.md).

3. Installieren Sie als Benutzer des Webservers:

   ```bash
   php bin/console exponential:install ibexa-oss
   ```

   Der Befehl legt die Tabellen und die ersten Inhalte an, fragt nach einem neuen Passwort für den Benutzer `admin` und
   baut den Suchindex auf.

4. Öffnen Sie die Website und melden Sie sich an.

Die anderen Arten der Installation haben hier Grenzen. Für `exponential-media`, die Demo-Website, gibt es keine Daten für
SQL Server. `exponential-oss` funktioniert nur in einem Projekt ohne das Verzeichnis `ezpublish_legacy`.

## Einstellungen

Der Treiber selbst hat keine Einstellungen. Optionen der PHP-Erweiterung stehen in der Adresse, in `driverOptions`:

```dotenv
DATABASE_URL="sqlsrv://site:A-long-Passw0rd@db.example.com:1433/site?driverOptions[Encrypt]=yes&driverOptions[LoginTimeout]=10"
```

| Option | Wert ohne Einstellung |
| --- | --- |
| `CharacterSet` | `UTF-8` |
| `MultipleActiveResultSets` | aus |
| `ReturnDatesAsStrings` | ein. Ändern Sie das nicht, die Plattform erwartet Texte. |
| `TransactionIsolation` | `READ COMMITTED` |
| `Encrypt` | bestimmt der ODBC-Treiber. Version 18 verschlüsselt. |
| `TrustServerCertificate` | bestimmt der ODBC-Treiber. Version 18 prüft das Zertifikat. |
| `APP` | `PHP`. Der Treiber hängt die Nummer des Prozesses an. |

Microsoft führt alle auf unter
[Connection Options](https://learn.microsoft.com/en-us/sql/connect/php/connection-options).

Auch hier können Sie verlorene Verbindungen wieder öffnen, Anweisungen nach einem Deadlock wiederholen und langsame
Anweisungen protokollieren lassen. Das ist zunächst ausgeschaltet, siehe die
[Einstellungen von MySQL und PostgreSQL](database-mysql-postgresql.md#einstellungen).

### Connection Pooling

Mit Pooling bleibt eine Verbindung offen, die PHP geschlossen hat, und die nächste im selben Prozess bekommt sie. Unter
Linux entscheidet darüber der Server und nicht das Projekt. Pooling ist eingeschaltet

- mit `Pooling = Yes` im Abschnitt `[ODBC]` der `odbcinst.ini` oder
- wenn die PHP-Erweiterung `pdo_odbc` geladen ist, unabhängig von der `odbcinst.ini`.

Die Plattform funktioniert mit und ohne Pooling. Bei jedem Verbinden nimmt der Treiber eine offen gebliebene Transaktion
zurück und setzt die Sprache, die Datenbank und die übrigen Optionen der Sitzung zurück.

Bis die Verbindung wirklich geschlossen wird, bleiben: temporäre Tabellen, Sperren mit `sp_getapplock` für die Sitzung und
`IDENTITY_INSERT` nach einem schweren Fehler. Muss das für Ihren eigenen Code mit dem Skript enden, schalten Sie Pooling
aus:

```ini
; php.ini
pdo_odbc.connection_pooling = off
```

```ini
; odbcinst.ini
[ODBC]
Pooling = No
```

## Die Datenbank mit Exponential teilen

Ab Version 6.0.0.9 wurde das nur mit einer neuen Installation von Exponential getestet. Es braucht den Hauptzweig (`main`) von
Exponential. Führen Sie `exponential:database:adopt --apply` nicht auf der SQL-Server-Datenbank einer Website aus, die Sie
brauchen.

Exponential 6.0.14 und früher behalten nicht alles, was die Plattform speichert, zum Beispiel Stichwörter: Lesen Sie zuerst
[Was Exponential nicht behält](exponential-settings.md#was-exponential-nicht-behält).

Vorhanden ist: Der Treiber kennt die eine Spalte, die in den Tabellen von Exponential auf SQL Server anders heißt (`size`
in der Tabelle für Dateien in der Datenbank). Die Grenze von 840 Zeichen weiter unten gilt auch für die Tabellen von
Exponential.

## Sicherung

```sql
BACKUP DATABASE site TO DISK = '/var/opt/mssql/backup/site.bak' WITH CHECKSUM;
```

Der Pfad liegt auf dem Datenbankserver. Bilder und Dateien stehen nicht in der Datenbank. Sichern Sie auch das
Speicherverzeichnis (storage). Leeren Sie den Cache-Pool, nachdem Sie eine Datenbank zurückgespielt haben:
`php bin/console cache:pool:clear ibexa.cache_pool`.

### Ein Export des Schemas ist keine Sicherung

Der Export des Schemas (`SchemaExporterInterface`) schreibt den Aufbau der Tabellen in eine Datei, ohne Inhalte. Er kann
nicht alles wiedergeben:

- Eine Spalte vom Typ `json` wird als `text` exportiert.
- Ein Text von genau 840 Zeichen wird als `text` exportiert, weil lange Texte in einem Index so angelegt werden. Geben Sie
  einer eigenen Spalte eine andere Länge.
- Ein Fremdschlüssel hat kein `onUpdate`. Der Treiber legt es nicht an.

Die Tabellen, die aus der Datei entstehen, sind dieselben wie in der Datenbank.

## Grenzen

### Texte in einem Index haben höchstens 840 Zeichen

SQL Server kann einen Text ohne Länge nicht in einen Index aufnehmen, und ein Eintrag im Index hat höchstens 1.700 Byte.
Ein Text in einem Index ist deshalb ein `NVARCHAR(840)`. Für alle anderen Texte gilt diese Grenze nicht.

| Feld | Was darin steht |
| --- | --- |
| `ibexa_url.url` | die Adresse eines externen Links |
| `ibexa_url_alias_ml.text`, `ibexa_url_alias_ml.action` | ein Teil der Adresse einer Seite und wohin er führt |
| `ibexa_url_alias.source_url`, `ibexa_url_alias.destination_url` | Adressen in der älteren Tabelle der Aliase |
| `ibexa_content_tree.path_identification_string`, `ibexa_content_trash.path_identification_string` | der Pfad einer Seite als Text, mit den Namen aller Seiten darüber |
| `ibexa_image_file.filepath` | der Pfad eines Bildes |
| `ibexa_dfs_file.name`, `ibexa_dfs_file.name_trunk` | der Pfad einer Datei, wenn Dateien in der Datenbank liegen |

Ein längerer Text wird mit einem Fehler abgelehnt, und von dieser Anweisung wird nichts gespeichert. Er wird nie gekürzt.
Zeichen wie Emojis zählen doppelt.

Neuere Versionen als 6.0.0.7 können eine vorhandene Website mit `exponential:database:switch` kopieren, siehe
[Von und nach SQL Server](databases.md#von-und-nach-sql-server). Der Probelauf nennt längere Texte. So suchen Sie selbst
danach, vor allem in Links, auf MySQL:

```sql
SELECT id, CHAR_LENGTH(url) FROM ibexa_url WHERE CHAR_LENGTH(url) > 840;
```

### Weitere Grenzen

- Ein Programm, das Kindprozesse startet, muss vorher seine Verbindungen schließen, mit `$connection->close()`. Der
  Treiber weigert sich, eine Verbindung zu benutzen, die ein anderer Prozess geöffnet hat.
- Kurze Textfelder fassen bis zu 255 Zeichen, manche weniger, und SQL Server zählt ein Emoji oder ein anderes Zeichen aus
  vier Byte doppelt. Ein Inhaltsname aus bis zu 127 solchen Zeichen passt immer. Ein längerer kann mit einem Datenbankfehler
  abgelehnt werden, und nichts wird gespeichert. Gewöhnliche Namen sind nicht betroffen. Getestet ist das für den Namen eines
  Inhalts. Für die anderen kurzen Textfelder ergibt es sich aus dem Schema.
- Ein Deadlock beendet die ganze Transaktion. Die Person muss noch einmal speichern.
- Ein `UPDATE` oder `DELETE` auf einer Tabelle mit einem eigenen Trigger kann die Zahl der Zeilen des Triggers melden statt
  der eigenen. Die Zeilen selbst werden richtig geändert.
- `ibexa:doctrine:schema:dump-sql --force-platform` kennt SQL Server nicht. Ohne diese Option verwendet der Befehl die
  Datenbank der Website.

## Häufige Fehler

| Meldung | Was zu tun ist |
| --- | --- |
| `Call to undefined function ...\sqlsrv_configure()` | Die PHP-Erweiterung `sqlsrv` fehlt, für den Webserver oder für die Kommandozeile. |
| `could not find driver` | Die Adresse beginnt mit `mssql://`. Schreiben Sie `sqlsrv://`. |
| `This extension requires the Microsoft ODBC Driver for SQL Server ...` | Installieren Sie den ODBC-Treiber von Microsoft. |
| `... certificate verify failed ...` | Der ODBC-Treiber vertraut dem Zertifikat des Servers nicht. Installieren Sie ein Zertifikat, das er prüfen kann. Auf einem Testsystem schaltet `driverOptions[TrustServerCertificate]=1` in der Adresse die Prüfung aus. |
| `Login failed for user 'site'.` | Prüfen Sie den Namen, das Passwort und die Datenbank in `DATABASE_URL`. |
| `String or binary data would be truncated in table ...` | Ein Text ist länger als seine Spalte, meist eine mit [840 Zeichen](#texte-in-einem-index-haben-höchstens-840-zeichen). Kürzen Sie ihn. |
| `SQL Server ended the transaction after an earlier error, nothing of it is saved. ...` | Der Rest der Meldung nennt den ersten Fehler. Beheben Sie diesen und speichern Sie noch einmal. |
| `This connection to SQL Server was opened before the process was forked and belongs to the other process. Close it before the fork, or open a new one.` | Ein eigenes Programm startet Kindprozesse. Schließen Sie vorher die Verbindung. |
| `The media site demo has no media_schema.sql for this database platform: ...` | Die Demo-Website lässt sich auf SQL Server nicht installieren. Verwenden Sie `ibexa-oss`. |
| `This installer has no schema of the legacy kernel for the database "sqlserver" ...` | Das Projekt enthält `ezpublish_legacy`. Verwenden Sie `ibexa-oss`. Die Tabellen der Plattform sind schon angelegt: Leeren Sie zuerst die Datenbank. |
