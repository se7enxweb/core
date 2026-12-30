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

## In Vorbereitung

Diese Datenbanken kann eine Website noch nicht verwenden, mit keiner Version. Die Tabelle zeigt, was schon zu Linie 6
gehört.

| Datenbank | Was da ist | Was fehlt |
| --- | --- | --- |
| SQL Server | Der Treiber, in `se7enxweb/doctrine-schema`. Seine eigenen Tests laufen auf SQL Server 2022 | Die Installation und die Änderungen am Kern stehen im offenen Pull Request [#162](https://github.com/se7enxweb/core/pull/162). Es gibt keine veröffentlichte Version mit dem Treiber |
| Oracle | Der Treiber, in `se7enxweb/doctrine-schema`. Seine eigenen Tests laufen auf Oracle 18c XE und 23ai Free | Die Tests des Kerns stehen im offenen Pull Request [#163](https://github.com/se7enxweb/core/pull/163), der #162 braucht. Es gibt keine veröffentlichte Version mit dem Treiber |
| [MongoDB](mongodb.md) | Die Speicherung von Inhalten, Benutzern, URLs und Sprachen und die Suche. Getestet mit MongoDB 5.0 und 8.0 | Die Speicherung ist noch nicht an eine Website angeschlossen, und es gibt keine Installation |

`exponential:install` funktioniert auf keiner von ihnen.

## Andere Linien

| Datenbank | Linie 5: Versionen in den Tests | Linie 4.6: Versionen in den Tests |
| --- | --- | --- |
| MySQL | 8.0, 8.4 | 8.0, 8.4 |
| MariaDB | keine | keine |
| PostgreSQL | 14, 18 | 14 |
| SQLite | die mit PHP gelieferte | die mit PHP gelieferte |
| Eine Datenbank mit Exponential | kein Befehl dafür | ja, mit `exponential:database:adopt` |

SQL Server, Oracle und MongoDB gibt es nur in Linie 6. Die Anleitungen beschreiben Linie 6. Einstellungen und Befehle der
anderen Linien können abweichen.

## Welche Sie wählen sollten

- **Eine neue Website:** MySQL, MariaDB oder PostgreSQL.
- **Eine kleine Website auf einem Server, eine Demo oder die Entwicklung:** SQLite. Sie braucht keinen Server.
- **Eine Website neben einer vorhandenen Exponential-Installation:** die Datenbank, die Exponential schon verwendet, wenn
  sie in der ersten Tabelle steht. Siehe
  [Using the database of an Exponential installation](../exponential-database-adopt.md) (englisch).

Einen Befehl, der eine Website von einer Datenbank auf eine andere umzieht, gibt es nicht.

## Die Adresse der Datenbank

Alle Anleitungen setzen die Adresse in `DATABASE_URL`, in der Datei `.env.local` des Projekts:

```dotenv
DATABASE_URL="mysql://user:password@127.0.0.1:3306/database?serverVersion=8.4.0&charset=utf8mb4"
```

Kodieren Sie Sonderzeichen im Benutzernamen und im Passwort wie in jeder URL: `@` ist `%40`, `/` ist `%2F`, `#` ist
`%23`. Die Projekte der Plattform lesen die Adresse mit `%env(resolve:DATABASE_URL)%`. Dort hat das Prozentzeichen eine
eigene Bedeutung. Schreiben Sie es dort doppelt: `%%40` statt `%40`.
