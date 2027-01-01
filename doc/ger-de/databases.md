# Datenbanken

English: [Databases](../databases.md)

Diese Seite sagt, auf welchen Datenbanken die Plattform läuft, wie gut das getestet ist und was fehlt. Sie beschreibt
Linie 6. Für die [anderen Linien](#andere-linien) gibt es eine eigene Tabelle.

## Drei Stufen

| Stufe | Bedeutung |
| --- | --- |
| Unterstützt | Die Tests der Plattform laufen bei jeder Änderung auf dieser Datenbank. |
| Testversion | Sie können sie ausprobieren. Es gibt Tests, aber etwas Wichtiges fehlt oder ist nicht getestet. Nicht für eine öffentliche Website. |
| Ungetestet | Niemand hat sie für die Plattform getestet. Sie kann funktionieren. |

Eine Datenbank, die eine Website noch nicht verwenden kann, hat keine Stufe. Sie steht unter
[In Vorbereitung](#in-vorbereitung).

## Linie 6

| Datenbank | Versionen in den Tests | Stufe | Eine Datenbank mit Exponential | Anleitung |
| --- | --- | --- | --- | --- |
| MySQL | 8.0, 8.4 | Unterstützt | Funktioniert auf demselben Weg wie mit MariaDB, getestet ist aber nur MariaDB | [MySQL, MariaDB und PostgreSQL](database-mysql-postgresql.md) |
| MariaDB | 11.4 | Unterstützt | Ja, getestet mit 11.4 | [MySQL, MariaDB und PostgreSQL](database-mysql-postgresql.md) |
| PostgreSQL | 14, 18 | Unterstützt | Ja, getestet mit 18 | [MySQL, MariaDB und PostgreSQL](database-mysql-postgresql.md) |
| SQLite | die mit PHP gelieferte | Unterstützt, für einen Server und einen Speichervorgang zur selben Zeit | Ja, getestet | [SQLite](database-sqlite.md) |

Andere Versionen dieser Datenbanken sind ungetestet. Das gilt auch für Datenbanken, die die Sprache von MySQL oder
PostgreSQL sprechen, etwa Percona Server, Amazon Aurora, TiDB, CockroachDB oder YugabyteDB.

Was fehlt:

- **MySQL, MariaDB, PostgreSQL:** Die Plattform richtet das Lesen von Replikaten nicht ein.
- **SQLite:** Dass zwei Prozesse denselben Inhalt gleichzeitig veröffentlichen, gehört nicht zu den Tests der Plattform.
  Der Treiber selbst ist mit acht Prozessen getestet, die gleichzeitig speichern.

### Eine Datenbank mit Exponential: nur mit der richtigen Version

| Linie | Versionen, die eine Datenbank mit Exponential teilen können |
| --- | --- |
| 6 | neuer als 6.0.0.6 |
| 5 | keine |
| 4.6 | 4.6.33.5 und neuer. Verwenden Sie 4.6.33.8 oder neuer, das auch Befehle anhält, die die Tabellen von Exponential entfernen würden |

Das gilt für eine eigenständige Exponential-Installation. Das Exponential in Platform Legacy 5 und 6 arbeitet mit den
Tabellennamen der Plattform.

**Verwenden Sie keine andere Version auf einer Datenbank von Exponential, auch nicht zum Ausprobieren.** Die Migrationen von
Linie 5 bis 5.1.5 und von Linie 6 bis 6.0.0.5 können die Tabellen von Exponential umbenennen, das dann nicht mehr
funktioniert.

Auch Version 6.0.0.6 kann eine Datenbank nicht teilen, aber sie schützt sie. Auf einer Datenbank von Exponential halten mit
einer Meldung an: die Migrationen, die Befehle von Doctrine, die Tabellen entfernen würden, und `exponential:install` mit
jedem Typ. Die Meldung der Installation endet mit `Nothing was changed.`, und ihr Rückgabewert ist 9. Hat die Datenbank auch
einen Versionseintrag der Plattform, braucht das die Einstellung `ibexa.shared_database.used_by_exponential: true`. Ab der
Version nach 5.1.5 halten auch die Migrationen von Linie 5 auf einer solchen Datenbank an.

**Führen Sie dort nie `exponential:install` mit Linie 5 oder mit Linie 6 bis 6.0.0.5 aus.** Der Typ `exponential-media`
entfernt zuerst Tabellen, die auch Exponential verwendet, etwa die der Schlagwörter und der gesammelten Informationen.

Linie 4.6 lehnt die Installation ab 4.6.33.5 ab, weil die Datenbank Inhalte enthält. Die Option `--delete-existing-content`
übergeht diese Prüfung und löscht die Inhalte von Exponential. Verwenden Sie sie dort nie.

## In Vorbereitung

Diese Datenbanken kann eine Website im Betrieb noch nicht verwenden, mit keiner Version. Die Tabelle zeigt, was schon zu Linie 6
gehört.

| Datenbank | Was da ist | Was fehlt |
| --- | --- | --- |
| [SQL Server](database-sqlserver.md) | Der Treiber, in `se7enxweb/doctrine-schema`: Verwenden Sie 6.0.0.6 oder neuer. Die Änderungen am Kern, für eine neue Installation ab Version 6.0.0.9. Die Tests von beiden laufen auf SQL Server 2022 | Tests einer Website mit Demo-Inhalten, mit Exponential Platform Layouts oder der Edition Nexus |
| [Oracle](database-oracle.md) | Der Treiber, in `se7enxweb/doctrine-schema`: Verwenden Sie 6.0.0.6 oder neuer. Getestet mit Oracle 18c XE und Oracle AI Database 26ai Free (23.26.4). Die Änderungen am Kern, ab Version 6.0.0.9. Der Kern ist mit Oracle AI Database 26ai Free (23.26.4) getestet | Tests einer Website mit Demo-Inhalten, mit Exponential Platform Layouts oder der Edition Nexus |
| [MongoDB](mongodb.md) | Eine Testversion: die Speicherung von Inhalten, Benutzern, URLs und Sprachen, die Suche und die Installation. Sie braucht eine neuere Version als 6.0.0.6. Die vollständigen Tests laufen mit MongoDB 8.0. Mit 5.0 sind die Speicherung, die Installation und vollständige Websites getestet | Einige Teile einer Website brauchen noch eine SQL-Datenbank, und [es gibt Grenzen](mongodb.md#grenzen) |

Ab Version 6.0.0.9 der Plattform lässt sich eine neue Website auf SQL Server und Oracle installieren. Sie braucht
`se7enxweb/user` ab Version 6.0.0.4 und `se7enxweb/messenger` ab Version 6.0.0.3. Getestet ist das auf SQL Server 2022
und Oracle AI Database 26ai Free (23.26.4), auch mit einer neuen gemeinsamen Datenbank für die Plattform und
Exponential. Eine gemeinsame Datenbank braucht den Hauptzweig (`main`) von Exponential. Das waren einzelne Tests. Die
Tests des Kerns, die bei jeder Änderung laufen, decken weniger ab: Sie führen die Migrationen des Kerns aus, nicht die
anderer Pakete.

## Andere Linien

| Datenbank | Linie 5: Versionen in den Tests | Linie 4.6: Versionen in den Tests |
| --- | --- | --- |
| MySQL | 8.0, 8.4 | 8.0, 8.4 |
| MariaDB | keine | 11.4, nur für eine gemeinsame Datenbank mit Exponential |
| PostgreSQL | 14, 18 | 14 |
| SQLite | die mit PHP gelieferte | die mit PHP gelieferte |
| Eine Datenbank mit Exponential | nein | ja, getestet mit SQLite, MySQL 8.4, MariaDB 11.4 und PostgreSQL 14 |

SQL Server, Oracle und MongoDB gibt es nur in Linie 6. Die Anleitungen beschreiben Linie 6. Wo die
anderen Linien abweichen, hat die Anleitung einen Abschnitt „Linien 5 und 4.6“.

## Welche Sie wählen sollten

- **Eine neue Website:** MySQL, MariaDB oder PostgreSQL.
- **Eine kleine Website auf einem Server, eine Demo oder die Entwicklung:** SQLite. Sie braucht keinen Server.
- **Eine Website neben einer vorhandenen Exponential-Installation:** die Datenbank, die Exponential schon verwendet, wenn
  sie in der ersten Tabelle steht. Siehe
  [Die Datenbank einer Exponential-Installation verwenden](exponential-database-adopt.md).

Eine vorhandene Website der Linie 6 zieht der Befehl `exponential:database:switch` zwischen MySQL, MariaDB, PostgreSQL
und SQLite um. Er kopiert die Datenbank in eine andere, leere, vergleicht beide und liest die alte nur:

1. Sichern Sie die Datenbank und legen Sie eine leere neue an.
2. Schreiben Sie deren Adresse in die Umgebungsvariable `TARGET_DATABASE_URL`, in derselben Form wie `DATABASE_URL`.
3. Führen Sie `php bin/console exponential:database:switch --dry-run` aus. Dabei wird nichts geschrieben. Der Befehl
   nennt Werte, die nicht passen würden.
4. Schalten Sie die Website in die Wartung und führen Sie den Befehl ohne `--dry-run` aus. Am Ende nennt er die
   Einstellungen, die zu ändern sind.

Prüfregeln (Check Constraints) und die absteigende Reihenfolge von Indizes werden nicht kopiert. Die Tabellen der
Plattform haben keine, Tabellen Ihres eigenen Projekts vielleicht schon. Neuere Versionen als 6.0.0.7 nennen die
Prüfregeln in der Ausgabe.

Für MySQL, MariaDB und SQL Server sind „a“ und „A“ normalerweise dasselbe, für PostgreSQL, SQLite und Oracle nicht.
Enthält ein eindeutiger Index der alten Datenbank beide, hält das Kopieren an und nennt die Tabelle. Die neue Datenbank wird dann
nicht verwendet. Berichtigen Sie die Werte in der alten und führen Sie den Befehl mit `--resume` noch einmal aus.

MongoDB lehnt der Befehl ab. In den Linien 5 und 4.6 gibt es ihn nicht.

### Von und nach SQL Server

Neuere Versionen als 6.0.0.7 kopieren auch von und nach SQL Server, als Testversion. Nicht für eine öffentliche Website.
Bis 6.0.0.7 lehnt der Befehl SQL Server ab.

- **Nach SQL Server:** Schalten Sie in der neuen Datenbank `READ_COMMITTED_SNAPSHOT` ein. Sonst wartet jeder, der eine
  Seite liest, während jemand speichert:

  ```sql
  CREATE DATABASE site;
  ALTER DATABASE site SET READ_COMMITTED_SNAPSHOT ON;
  ```

  Ein langer Text, der zu einem Index gehört, fasst dort 840 Zeichen. Der Probelauf (`--dry-run`) nennt längere.
- **Von SQL Server:** Erlauben Sie zuerst Momentaufnahmen, mit `ALTER DATABASE site SET ALLOW_SNAPSHOT_ISOLATION ON`. Der
  Befehl liest dann alle Tabellen so, wie sie zu einem Zeitpunkt waren. Sonst weist er darauf hin, dass eine Änderung
  während des Kopierens nur zur Hälfte enthalten sein kann.
- **Von SQL Server in eine andere Datenbank:** Bruchteile von Sekunden in Datumswerten werden abgeschnitten, weil die
  Plattform sie nur auf SQL Server speichert.
- **Indizes:** Die Bedingung eines Index, seine absteigende Reihenfolge und mit `INCLUDE` hinzugefügte Spalten werden
  nicht kopiert. Der Befehl nennt sie.
- **Mit Exponential:** Neuere Versionen als 6.0.0.8 kopieren auch eine gemeinsam mit Exponential genutzte Datenbank, mit
  der Option `--with-exponential`. Die Tests benutzen auf der Kopie die Plattform, nicht Exponential selbst: Probieren Sie
  Exponential auf der Kopie aus, bevor Sie wechseln. Bis 6.0.0.8 lehnt der Befehl eine solche Datenbank ab.

### Von und nach Oracle

Neuere Versionen als 6.0.0.8 kopieren auch von und nach Oracle, als Testversion. Nicht für eine öffentliche Website. Bis
6.0.0.8 lehnt der Befehl Oracle ab. Er braucht `se7enxweb/doctrine-schema` neuer als 6.0.0.5, die PHP-Erweiterung `oci8`
und eine Adresse, die mit `oci8://` beginnt. Eine Datenbank ist dort ein Benutzer mit seinen Tabellen.

- **Nach Oracle:** Zuerst legt ein Administrator den Benutzer an, in einer Datenbank mit dem Zeichensatz `AL32UTF8`:

  ```sql
  CREATE USER site IDENTIFIED BY "..." DEFAULT TABLESPACE users QUOTA UNLIMITED ON users;
  GRANT CREATE SESSION, CREATE TABLE, CREATE SEQUENCE TO site;
  ```

- **Leere Texte:** Ein leerer Text ist für Oracle dasselbe wie kein Wert (`NULL`). Der Befehl sagt, wie viele es gibt.
  Einen leeren Wert in einem Primärschlüssel nennt er und kopiert ihn nicht. In einem eindeutigen Index über mehrere
  Spalten lehnt Oracle auch zwei Zeilen ab, die bis auf einen fehlenden Wert gleich sind.
- **Längen:** Ein langer Text, der zu einem Index gehört, fasst dort 3000 Bytes, jeder andere Text mit einer Länge 4000.
  Der Probelauf nennt längere.
- **Von Oracle:** Die Zähler für neue IDs gehen bis zu 20 höher weiter, weil Oracle IDs in Portionen vergibt. Keine ID
  wird zweimal verwendet. Bruchteile von Sekunden, Sichten (Views), eigene Sequenzen und Indizes auf eine Berechnung
  werden nicht kopiert. Der Befehl nennt sie.
- **Lange Kopien von Oracle:** Oracle bewahrt die alten Werte geänderter Zeilen nur eine begrenzte Zeit auf. Speichern
  andere Benutzer derselben Datenbank währenddessen viel, hält das Kopieren mit dem Fehler ORA-01555 an. Führen Sie den
  Befehl mit `--resume` noch einmal aus, wenn weniger gespeichert wird, oder lassen Sie einen Administrator
  `UNDO_RETENTION` und die Größe des Undo-Tablespace erhöhen.
- **Nicht mit Exponential:** Eine gemeinsam mit Exponential genutzte Datenbank kopiert der Befehl weder nach noch von
  Oracle.
- **Nicht mit Triggern, die Zeilen nummerieren:** Nummerieren auf Oracle ein Trigger und eine Sequenz eine Tabelle Ihres
  Projekts, hält der Befehl vor dem Kopieren an und nennt die Tabelle. Eine Option, Tabellen auszulassen, hat er nicht: Die
  Website bleibt vorerst auf Oracle. Tabellen mit einer Identity-Spalte werden mit ihrem Zähler kopiert.

## Tabellen des eigenen Projekts

Ein Projekt kann eigene Entitäten haben, mit Tabellen neben denen der Plattform. Drei Befehle von Doctrine vergleichen die
ganze Datenbank mit diesen Entitäten: `doctrine:migrations:diff`, `doctrine:schema:update` und `doctrine:schema:validate`.
Die Tabellen der Plattform beschreibt keine Entität. Deshalb können sie im Ergebnis stehen, bis hin zu `DROP TABLE`.

In Versionen nach 6.0.0.8 lässt diese Einstellung sie weg. Für neue Projekte empfehlen wir sie:

```yaml
# config/packages/ibexa.yaml
ibexa:
    orm:
        hide_platform_tables: true
```

- **Ohne die Einstellung** arbeiten die Befehle wie bisher. Werden Tabellen der Plattform verglichen, steht eine Warnung in
  der Fehlerausgabe. Ergebnis und Rückgabewert bleiben gleich.
- **Alle anderen Befehle** sehen jede Tabelle, mit und ohne die Einstellung. Ausgenommen sind die beiden, die die Tabellen
  der Plattform vergleichen, siehe unten.
- **Die Tabelle der Warteschlange,** `ibexa_messenger_messages`, fehlt wie die anderen im Vergleich. Darin stehen Aufträge,
  die noch warten.
- **Eine Tabelle der Plattform, die eine Entität des Projekts beschreibt,** bleibt im Vergleich.
- **Eine Tabelle des Projekts ohne Entität** wird behandelt wie bisher: Doctrine löscht sie oder schreibt eine Migration,
  die das tut. Geben Sie ihr eine Entität, oder nehmen Sie sie mit `schema_filter` in den Einstellungen von Doctrine aus.
- **`--filter-expression`** von `doctrine:migrations:diff` ersetzt die Einstellung. Passt der Ausdruck auf Tabellen der
  Plattform, sagt das eine Warnung.
- **Auf einer Datenbank, die Exponential mitbenutzt,** laufen `doctrine:migrations:diff` und `doctrine:schema:update` gar
  nicht.

Lesen Sie jede Migration, bevor Sie sie ausführen. Ein `DROP TABLE` oder `ALTER TABLE` für eine Tabelle, deren Name mit
`ibexa_` oder `ez` beginnt, gehört nicht in eine Migration des Projekts.

Zwei Befehle der Plattform vergleichen deren eigene Tabellen mit der Datenbank: `ibexa:doctrine:migrations:diff` und
`ibexa:doctrine:schema:dump-sql --compare`. In Versionen nach 6.0.0.8 lassen sie alle anderen Tabellen weg, mit und ohne
die Einstellung. **Bis 6.0.0.8 kann ihr Ergebnis `DROP TABLE` für die Tabellen Ihres Projekts enthalten und für
`doctrine_migration_versions` und `ibexa_doctrine_migration_versions`, in denen die Migrationen verzeichnet sind:
Entfernen Sie diese Zeilen, bevor Sie es ausführen.** Auch hier ersetzt die Option `--filter-expression` von
`ibexa:doctrine:migrations:diff` diese Auswahl. Passt der Ausdruck auf andere Tabellen, sagt das eine Warnung.

Auch eine Tabelle, die nur eine ältere Version der Plattform hatte, fehlt im Vergleich. Diese Befehle schlagen also nicht
vor, sie zu löschen. Darum kümmern sich die Migrationen der Plattform. Bisher benennen sie Tabellen um und löschen keine.

`doctrine:schema:drop` löscht die Tabellen Ihrer Entitäten, in Versionen nach 6.0.0.8 mit und ohne die Einstellung. **Bis
6.0.0.8 löscht der Befehl auch die Tabellen der Plattform, mit allen Inhalten.**

- **Er löscht auch `ibexa_messenger_messages`, die Tabelle der Warteschlange.** Symfony fügt sie den Tabellen der
  Entitäten hinzu. Darin können Aufträge stehen, die noch warten. Lassen Sie diese zuerst abarbeiten.
- **Sollen absichtlich alle Tabellen weg,** führen Sie `php bin/console doctrine:schema:drop --full-database --force`
  aus. Hat der Entity Manager keine Entitäten, löscht Doctrine auch mit dieser Option nichts.

## Die Adresse der Datenbank

Alle Anleitungen setzen die Adresse in `DATABASE_URL`, in der Datei `.env.local` des Projekts:

```dotenv
DATABASE_URL="mysql://user:password@127.0.0.1:3306/database?serverVersion=8.4.0&charset=utf8mb4"
```

Kodieren Sie Sonderzeichen im Benutzernamen und im Passwort wie in jeder URL: `@` ist `%40`, `/` ist `%2F`, `#` ist
`%23`. Die Projekte der Plattform lesen die Adresse mit `%env(resolve:DATABASE_URL)%`. Dort hat das Prozentzeichen eine
eigene Bedeutung. Schreiben Sie es dort doppelt: `%%40` statt `%40`.
