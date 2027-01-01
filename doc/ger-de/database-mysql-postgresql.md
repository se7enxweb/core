# MySQL, MariaDB und PostgreSQL

English: [MySQL, MariaDB and PostgreSQL](../database-mysql-postgresql.md)

Diese drei sind die üblichen Datenbanken für eine Website. Die Seite beschreibt die Installation und drei Helfer: eine
verlorene Verbindung wieder öffnen, eine Anweisung nach einem Deadlock wiederholen und langsame Anweisungen protokollieren.
Den Stand aller Datenbanken finden Sie unter [Datenbanken](databases.md).

## Voraussetzungen

| Datenbank | PHP-Erweiterung | Versionen in den Tests |
| --- | --- | --- |
| MySQL | `pdo_mysql` | 8.0, 8.4 |
| MariaDB | `pdo_mysql` | 11.4 |
| PostgreSQL | `pdo_pgsql` | 14, 18 |

Doctrine, das die Plattform verwendet, bezeichnet MySQL vor 8.4 und MariaDB vor 10.11 als veraltet. Wählen Sie für eine
neue Website eine neuere Version.

## Neue Installation

1. Legen Sie einen Benutzer und eine leere Datenbank an. Auf MySQL und MariaDB:

   ```sql
   CREATE DATABASE site CHARACTER SET utf8mb4;
   CREATE USER 'site'@'localhost' IDENTIFIED BY 'a-long-password';
   GRANT ALL PRIVILEGES ON site.* TO 'site'@'localhost';
   ```

   Auf PostgreSQL:

   ```sql
   CREATE ROLE site LOGIN PASSWORD 'a-long-password';
   CREATE DATABASE site OWNER site ENCODING 'UTF8' TEMPLATE template0;
   ```

2. Setzen Sie die Adresse in `.env.local`. Nennen Sie die Version Ihres Servers:

   ```dotenv
   # MySQL
   DATABASE_URL="mysql://site:a-long-password@127.0.0.1:3306/site?serverVersion=8.4.0&charset=utf8mb4"
   # MariaDB
   DATABASE_URL="mysql://site:a-long-password@127.0.0.1:3306/site?serverVersion=11.4.0-MariaDB&charset=utf8mb4"
   # PostgreSQL
   DATABASE_URL="postgresql://site:a-long-password@127.0.0.1:5432/site?serverVersion=18&charset=utf8"
   ```

   Behalten Sie nur eine der drei. Zu Sonderzeichen im Passwort siehe
   [Die Adresse der Datenbank](databases.md#die-adresse-der-datenbank).

3. Installieren Sie als Benutzer des Webservers:

   ```bash
   php bin/console exponential:install exponential-oss
   ```

   Der Befehl legt die Tabellen und die ersten Inhalte an, fragt nach einem neuen Passwort für den Benutzer `admin` und
   baut den Suchindex auf. Mit `exponential-media` statt `exponential-oss` installieren Sie die Demo-Website. Sie braucht
   das Paket mit den Demodaten und Exponential Platform Layouts.

4. Öffnen Sie die Website und melden Sie sich an.

In einem Skript beantwortet `--no-interaction` alle Fragen mit der Voreinstellung. Das Passwort wird dann nicht geändert:
Ändern Sie es selbst, bevor die Website öffentlich wird.

## Einstellungen

Die drei Helfer sind ausgeschaltet, solange Sie nichts einstellen. Sie brauchen
`se7enxweb/doctrine-schema` **6.0.0.3 oder neuer**, das wiederum Version 6.0.0.6 oder neuer der Plattform braucht. Das sind
die Voreinstellungen:

```yaml
# config/packages/ibexa_doctrine_schema.yaml
ibexa_doctrine_schema:
    connection:
        reconnect: false
        deadlock_retries: 0
        deadlock_retry_wait: 50
        slow_query_threshold: 0
```

| Einstellung | Bedeutung |
| --- | --- |
| `reconnect` | `true` öffnet eine verlorene Verbindung wieder. |
| `deadlock_retries` | So oft wird eine einzelne Anweisung nach einem Deadlock noch einmal gesendet. `0`: nie. |
| `deadlock_retry_wait` | Millisekunden zwischen zwei Versuchen. |
| `slow_query_threshold` | Protokolliert Anweisungen, die so viele Millisekunden oder länger dauern. `0`: keine. |

Sie gelten für alle Verbindungen des Projekts. Führen Sie nach einer Änderung `php bin/console cache:clear` aus.

### Verbindung wieder öffnen

Ein Server schließt Verbindungen, die lange nicht benutzt wurden, und alle, wenn er neu startet. Das betrifft vor allem
Prozesse, die lange laufen, etwa die Worker einer Nachrichtenwarteschlange.

Mit `reconnect: true` öffnet die Plattform die Verbindung wieder und wiederholt ein fehlgeschlagenes `SELECT` einmal. Wurde
5 Sekunden lang keine Anweisung gesendet, prüft sie zuerst die Verbindung.

- Eine **Änderung**, die mit der Verbindung scheitert, wird nicht wiederholt. Niemand kann wissen, ob sie angekommen ist.
  Der Fehler wird gemeldet.
- **Innerhalb einer Transaktion** wird nichts wiederholt.
- Die neue Verbindung beginnt leer. Sitzungsvariablen, temporäre Tabellen und Sperren mit `GET_LOCK` oder
  `pg_advisory_lock` sind weg. Lassen Sie `reconnect` ausgeschaltet, wenn Ihr Code sich außerhalb einer Transaktion darauf
  verlässt.

### Wiederholung nach einem Deadlock

Bei einem Deadlock warten zwei Prozesse aufeinander. Die Datenbank bricht einen von ihnen ab und nimmt seine Änderung
zurück. Mit `deadlock_retries: 3` sendet die Plattform diese Anweisung bis zu dreimal noch einmal.

Das gilt nur für **einzelne Anweisungen außerhalb einer Transaktion**. Inhalte speichert die Plattform in Transaktionen.
Ein Deadlock dort wird weiterhin gemeldet, und die Person muss noch einmal speichern.

### Protokoll langsamer Anweisungen

Setzen Sie die Schwelle, solange Sie die Ursache langsamer Seiten suchen, zum Beispiel:

```yaml
ibexa_doctrine_schema:
    connection:
        slow_query_threshold: 1000
```

Jede langsame Anweisung ergibt eine Warnung im Protokollkanal `doctrine`: `Slow database statement: 1240 ms`. Die Anweisung
gehört zum Eintrag. Ihre Werte fehlen darin, weil sie persönliche Daten enthalten können.

Ob Warnungen in einer Protokolldatei ankommen, hängt vom Projekt ab. Ein eigener Handler stellt es sicher:

```yaml
# config/packages/monolog.yaml
monolog:
    handlers:
        database:
            type: stream
            path: '%kernel.logs_dir%/database.log'
            level: notice
            channels: [doctrine]
```

Mit der Stufe `notice` zeigt die Datei auch, wann eine Verbindung wieder geöffnet oder eine Anweisung wiederholt wurde.

## Die Datenbank mit Exponential teilen

Die Plattform kann die Datenbank einer Installation von Exponential 6 verwenden. Setzen Sie die Adresse auf diese Datenbank
und folgen Sie [Die Datenbank einer Exponential-Installation verwenden](exponential-database-adopt.md).

Linie 6 hat den Befehl dafür nur in Versionen, die neuer als 6.0.0.6 sind, siehe
[Datenbanken](databases.md#eine-datenbank-mit-exponential-nur-mit-der-richtigen-version).

Exponential 6.0.14 und früher behalten nicht alles, was die Plattform speichert, zum Beispiel Stichwörter: Lesen Sie zuerst
[Was Exponential nicht behält](exponential-settings.md#was-exponential-nicht-behält).

- Getestet sind MariaDB 11.4 und PostgreSQL 18.
- MySQL und MariaDB speichern jeden Schritt von `exponential:database:adopt --apply` für sich. Bricht ein Lauf auf halbem
  Weg ab, führen Sie ihn noch einmal aus. PostgreSQL nimmt den ganzen Lauf zurück.
- Auf MySQL und MariaDB bekommen die neuen Tabellen in Versionen, die neuer als 6.0.0.8 sind, die Kollation der
  Inhaltstabelle (`ezcontentobject`), wenn diese `utf8mb4` verwendet. Der Befehl sagt es, wenn die Optionen für neue
  Tabellen eine andere nennen. Vorhandene Tabellen behalten ihre; `exponential:database:check` listet die mit einer
  anderen Kollation auf.
- Die Einstellungen oben gelten nur für die Plattform. Exponential hat eigene Einstellungen.

## Sicherung

MySQL und MariaDB, während die Website läuft:

```bash
mysqldump --single-transaction --routines --triggers -u site -p site > site.sql
```

In neueren Versionen von MariaDB heißt das Programm `mariadb-dump`.

PostgreSQL:

```bash
pg_dump -Fc -h 127.0.0.1 -U site site > site.dump
```

Bilder und Dateien stehen nicht in der Datenbank. Sichern Sie auch das Speicherverzeichnis (storage). Leeren Sie den
Cache-Pool, nachdem Sie eine Datenbank zurückgespielt haben: `php bin/console cache:pool:clear ibexa.cache_pool`.

## Grenzen

- Die Plattform richtet das Lesen von Replikaten nicht ein.
- Das Protokoll langsamer Anweisungen misst die Zeit, bis die Datenbank antwortet. Das Lesen vieler Zeilen danach zählt
  nicht mit.
- Ein Text mit mehreren Anweisungen wird nie wiederholt.

## Häufige Fehler

| Meldung | Was zu tun ist |
| --- | --- |
| `could not find driver` | Installieren oder aktivieren Sie `pdo_mysql` oder `pdo_pgsql`, für den Webserver und für die Kommandozeile. |
| `The configured database '...' does not exist or cannot be created (...)` | Die Installation konnte den Server nicht erreichen oder die Datenbank nicht anlegen. Der Text in Klammern sagt, warum. Prüfen Sie `DATABASE_URL` und die Rechte des Benutzers. |
| `The database holds 12 content items, which an installation would delete. Nothing was changed.` | Die Datenbank ist in Gebrauch. Prüfen Sie `DATABASE_URL`. Um sie mit Exponential zu teilen, verwenden Sie `exponential:database:adopt`. |
| `[public/ \| public/var] is not writable` | Führen Sie den Befehl im Verzeichnis des Projekts aus, als Benutzer, der in `public/var` schreiben darf. |
| `Unrecognized option "connection" under "ibexa_doctrine_schema"` | Das installierte `se7enxweb/doctrine-schema` ist zu alt für die drei Helfer. Aktualisieren Sie es oder entfernen Sie die Einstellung. |
| `MySQL server has gone away`, `Lost connection to MySQL server`, `server closed the connection unexpectedly` | Die Verbindung ging verloren. Schalten Sie in einem lange laufenden Prozess `reconnect` ein. |
| `Deadlock found when trying to get lock; try restarting transaction`, `deadlock detected` | Speichern Sie noch einmal. Passiert es oft, suchen Sie nach Importen, die gleichzeitig laufen. |

## Linien 5 und 4.6

Unterschiede zu Linie 6:

| | Linie 5 | Linie 4.6 |
| --- | --- | --- |
| Versionen in den Tests | MySQL 8.0 und 8.4, PostgreSQL 14 und 18 | MySQL 8.0 und 8.4, PostgreSQL 14. MariaDB 11.4 nur für eine gemeinsame Datenbank mit Exponential |
| Die drei Helfer (`connection:`) | gibt es nicht | gibt es nicht |
| Typen für `exponential:install` | wie in Linie 6 | `exponential-oss` (die Voreinstellung) und `exponential-platform-dxp`. Beide installieren dasselbe |
| Neues Passwort bei der Installation | wird abgefragt | wird nicht abgefragt. Ändern Sie es, bevor die Website öffentlich wird |
| Installation auf einer Datenbank mit Inhalten | wird nicht abgelehnt | wird ab 4.6.33.5 abgelehnt |
| Die Datenbank mit Exponential teilen | [nein](databases.md#eine-datenbank-mit-exponential-nur-mit-der-richtigen-version) | ja, ab 4.6.33.5. Getestet mit MySQL 8.4, MariaDB 11.4 und PostgreSQL 14 |

Wo die Installation nicht abgelehnt wird, fragt sie
`Running this command will delete data in all Ibexa generated tables. Continue?`. Mit `--no-interaction` ist die Antwort Ja.
Linie 6 bis 6.0.0.5 fragt dasselbe und lehnt ebenfalls nicht ab. Version 6.0.0.6 lehnt nur eine Datenbank ab, die
Exponential verwendet. Prüfen Sie `DATABASE_URL`, bevor Sie beginnen.

Ist die Datenbank nicht erreichbar, nennt Linie 4.6 die Datei `app/config/parameters.yml`. Die Adresse steht auch dort in
`.env.local`.
