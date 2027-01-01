# Oracle

English: [Oracle](../database-oracle.md)

**Oracle ist in Vorbereitung und wird noch nicht unterstützt.** Sie können es mit einer Kopie Ihrer Daten ausprobieren,
nicht auf einer öffentlichen Website. Getestet ist die Plattform mit Oracle AI Database 26ai Free (23.26.4),
der Treiber auch mit Oracle 18c XE. Den Stand aller Datenbanken finden Sie unter [Datenbanken](databases.md).

**Ab Version 6.0.0.9 der Plattform lässt sich eine neue Website installieren.** Sie braucht `se7enxweb/user` ab Version
6.0.0.4 und `se7enxweb/messenger` ab Version 6.0.0.3. In einem Test wurde eine neue Website der Edition DXP auf
Oracle AI Database 26ai Free (23.26.4) installiert und im Browser benutzt.

**Eine gemeinsame Datenbank für die Plattform und Exponential** ist ab 6.0.0.9 ebenfalls getestet: eine neue
Installation von Exponential, danach `exponential:database:adopt --apply`, danach Speichern und Lesen abwechselnd auf
beiden Seiten. Sie braucht den Hauptzweig (`main`) von Exponential.

Noch nicht getestet:

- Oracle 19c und 21c selbst. Der Treiber ist für 19c und neuer geschrieben
- Autonomous Database, Real Application Clusters und Data Guard
- die Suche mit Solr auf einer Website mit Oracle. Die Suche in der Datenbank, die Voreinstellung, ist getestet
- eine gemeinsame Datenbank mit Exponential, die schon ältere Inhalte oder mehr als 62 Sprachen hat
- eine neue Website der Edition Nexus, eine mit Demo-Inhalten und eine mit Exponential Platform Layouts
- verschlüsselte Verbindungen und das Lesen von Replikaten

## Voraussetzungen

- Eine Oracle-Datenbank mit dem Zeichensatz `AL32UTF8`.
- Die PHP-Erweiterung `oci8`. Die Erweiterung `pdo_oci` genügt nicht.
- Die Plattform ab Version **6.0.0.9**, `se7enxweb/doctrine-schema` ab Version **6.0.0.6** und
  `se7enxweb/doctrine-migrations` ab Version **6.0.0.2**. Die letzten beiden aktualisieren Sie mit
  `composer update se7enxweb/doctrine-schema se7enxweb/doctrine-migrations`.

Prüfen Sie die Erweiterung auf der Kommandozeile und für den Webserver:

```bash
php --ri oci8
```

Diese Abfrage zeigt den Zeichensatz der Datenbank:

```sql
SELECT value FROM nls_database_parameters WHERE parameter = 'NLS_CHARACTERSET';
```

## Neue Installation

1. Auf Oracle ist die Datenbank einer Website ein Benutzer mit seinen Tabellen. Lassen Sie einen Administrator den Benutzer
   in der Pluggable Database anlegen:

   ```sql
   CREATE USER site IDENTIFIED BY "a-long-password";
   GRANT CREATE SESSION, CREATE TABLE, CREATE SEQUENCE TO site;
   ALTER USER site DEFAULT TABLESPACE users QUOTA UNLIMITED ON users;
   ```

   Verwenden Sie diesen Benutzer nur für die Plattform.

2. Setzen Sie die Adresse in `.env.local`. Der letzte Teil ist der Name des **Service**, nicht die SID:

   ```dotenv
   DATABASE_URL="oci8://site:a-long-password@127.0.0.1:1521/FREEPDB1"
   ```

   Zu Sonderzeichen im Passwort siehe [Datenbanken](databases.md).

3. Installieren Sie als Benutzer des Webservers:

   ```bash
   php bin/console exponential:install ibexa-oss
   ```

   Der Befehl legt die Tabellen und die ersten Inhalte an, fragt nach einem neuen Passwort für den Benutzer `admin` und
   baut den Suchindex auf. Den Benutzer aus dem ersten Schritt legt er nicht an und sagt das am Anfang: `Skipping
   doctrine:database:create: on this database, the user of the connection has to exist already.`

4. Öffnen Sie die Website und melden Sie sich an.

Die anderen Arten der Installation haben hier Grenzen. Für `exponential-media`, die Demo-Website, gibt es keine Daten für
Oracle. `exponential-oss` funktioniert nur in einem Projekt ohne das Verzeichnis `ezpublish_legacy`.

## Einstellungen

Der Treiber hat eine eigene Option. Sie steht in der Adresse:

| Option | Ohne sie | Bedeutung |
| --- | --- | --- |
| `persistent` | aus | `?persistent=1` hält die Verbindung eines PHP-Prozesses für die nächste Anfrage offen. Der Treiber nimmt eine offen gebliebene Transaktion zurück. |

Die Sitzung stellt der Treiber selbst ein: den Zeichensatz `AL32UTF8`, Längen in Zeichen, einen Punkt in Dezimalzahlen, ein
Format für Datumsangaben und Vergleiche, die Groß- und Kleinschreibung unterscheiden. Die Sprach- und Ländereinstellungen
des Servers spielen keine Rolle.

Auch hier können Sie verlorene Verbindungen wieder öffnen, Anweisungen nach einem Deadlock wiederholen und langsame
Anweisungen protokollieren lassen. Das ist zunächst ausgeschaltet, siehe die
[Einstellungen von MySQL und PostgreSQL](database-mysql-postgresql.md#einstellungen).

## Die Datenbank mit Exponential teilen

Ab Version 6.0.0.9 wurde das nur mit einer neuen Installation von Exponential getestet. Es braucht den Hauptzweig (`main`) von
Exponential. Führen Sie `exponential:database:adopt --apply` nicht auf der Oracle-Datenbank einer Website aus, die Sie
brauchen.

Exponential 6.0.14 und früher behalten nicht alles, was die Plattform speichert, zum Beispiel Stichwörter: Lesen Sie zuerst
[Was Exponential nicht behält](exponential-settings.md#was-exponential-nicht-behält).

Vorhanden ist: Der Treiber kennt die Spalten, die in den Tabellen von Exponential auf Oracle anders heißen. Für neue Zeilen
verwendet er den Trigger und die Sequenz, die Exponential für eine Tabelle angelegt hat.

## Sicherung

Sichern Sie die Tabellen des Benutzers mit Data Pump, auf dem Datenbankserver:

```bash
expdp site@FREEPDB1 schemas=site directory=BACKUP_DIR dumpfile=site.dmp logfile=site.log
```

Das Verzeichnis legt ein Administrator einmal an:

```sql
CREATE DIRECTORY BACKUP_DIR AS '/srv/backup';
GRANT READ, WRITE ON DIRECTORY BACKUP_DIR TO site;
```

Bilder und Dateien stehen nicht in der Datenbank. Sichern Sie auch das Speicherverzeichnis (storage). Leeren Sie den
Cache-Pool, nachdem Sie eine Datenbank zurückgespielt haben: `php bin/console cache:pool:clear ibexa.cache_pool`.

### Ein Export des Schemas ist keine Sicherung

Der Export des Schemas (`SchemaExporterInterface`) schreibt den Aufbau der Tabellen in eine Datei, ohne Inhalte. Er kann
nicht alles wiedergeben:

- Eine Spalte vom Typ `json` wird als `text` exportiert.
- Ein Text von genau 3.000 Byte wird als `text` exportiert, weil lange Texte in einem Index so angelegt werden. Geben Sie
  einer eigenen Spalte eine andere Länge.
- Ein Fremdschlüssel hat kein `onUpdate`, und ein zweiter Index auf denselben Spalten fehlt. Der Treiber legt beides nicht
  an.
- Ids, die Exponential mit einem Trigger und einer Sequenz füllt, werden ohne `autoincrement` exportiert.

Abgesehen von diesen Ids sind die Tabellen, die aus der Datei entstehen, dieselben wie in der Datenbank.

## Grenzen

### Ein leerer Text ist dasselbe wie kein Text

Oracle speichert einen leeren Text (`''`) als `NULL`. Der Treiber gleicht das meiste davon aus:

- Eine Textspalte nimmt immer `NULL` an, auch wo das Schema einen Wert verlangt.
- Ein leerer Text kommt als `''` zurück. Auch eine Spalte, in der `NULL` stand, kommt als `''` zurück.
- `= ''` findet die leeren Texte, und `<> 'x'` findet auch die Zeilen ohne Text, wie auf den anderen Datenbanken.

Legen Sie in eigenem Code keine Bedeutung in den Unterschied zwischen `NULL` und `''`. Er geht auf Oracle verloren. SQL,
das nicht über die Plattform läuft, zum Beispiel in SQL*Plus, muss mit `IS NULL` fragen.

### Lange Texte

- Ein Text in einem Index hat höchstens 3.000 Byte. Ein Zeichen kann bis zu vier Byte brauchen, es passen
  also mindestens 750 Zeichen hinein. Das betrifft die Adressen
  von Links, die Teile der Adressen von Seiten, die Pfade von Seiten als Text und die Pfade von Bildern und von Dateien in
  der Datenbank. Ein längerer Text wird mit einem Fehler abgelehnt, er wird nie gekürzt.
- Andere Texte dürfen beliebig lang sein. Listen, die nach einem solchen Text sortiert sind, verwenden seine ersten 1.000
  Zeichen.
- `DISTINCT`, `GROUP BY` und `UNION` arbeiten mit Texten bis 4.000 Byte. Einen längeren beantwortet Oracle mit einem Fehler.

### Weitere Grenzen

- Nach einem Import können bei den Ids Lücken entstehen. Oracle vergibt eine Id nicht noch einmal.
- Ein Deadlock beendet die Anweisung. Die Person muss noch einmal speichern.
- `ibexa:doctrine:schema:dump-sql --force-platform` kennt Oracle nicht. Ohne diese Option verwendet der Befehl die Datenbank
  der Website.

## Häufige Fehler

| Meldung | Was zu tun ist |
| --- | --- |
| `Call to undefined function ...\oci_new_connect()` | Die PHP-Erweiterung `oci8` fehlt, für den Webserver oder für die Kommandozeile. |
| `ORA-12514` | Der Server kennt den Service nicht. Prüfen Sie den letzten Teil von `DATABASE_URL`: Er ist der Name des Service, nicht die SID. `lsnrctl services` auf dem Server listet die Namen auf. |
| `ORA-12541` | Unter dieser Adresse antwortet nichts. Prüfen Sie den Server, den Port und den Listener. |
| `ORA-01017` | Der Name oder das Passwort ist falsch. |
| `ORA-01031` | Dem Benutzer fehlt ein Recht, siehe den ersten Schritt der Installation. |
| `ORA-01950` | Der Benutzer darf im Tablespace keinen Platz belegen. Setzen Sie eine Quota, siehe den ersten Schritt der Installation. |
| `ORA-12899` | Ein Text ist länger als seine Spalte, siehe [Lange Texte](#lange-texte). Kürzen Sie ihn. |
| `ORA-22835` | Ein Text von mehr als 4.000 Byte in `DISTINCT`, `GROUP BY` oder `UNION`. Lassen Sie diese Spalte in der Abfrage weg. |
| `ORA-00060` | Ein Deadlock. Speichern Sie noch einmal. Passiert es oft, suchen Sie nach Importen, die gleichzeitig laufen. |
| `The media site demo has no media_schema.sql for this database platform: ...` | Die Demo-Website lässt sich auf Oracle nicht installieren. Verwenden Sie `ibexa-oss`. |
| `This installer has no schema of the legacy kernel for the database "oracle" ...` | Das Projekt enthält `ezpublish_legacy`. Verwenden Sie `ibexa-oss`. Die Tabellen der Plattform sind schon angelegt: Leeren Sie zuerst die Tabellen des Benutzers. |
