# Die Datenbank einer Exponential-Installation verwenden

English: [Using the database of an Exponential installation](../exponential-database-adopt.md)

`exponential:database:adopt` bereitet die Datenbank einer vorhandenen Installation von Exponential 6 vor, damit die
Plattform sie zusammen mit Exponential verwenden kann. Beide zeigen und bearbeiten dann dieselben Inhalte.

Der Befehl ergänzt die Tabellen, Spalten und Indizes, die die Plattform braucht und Exponential nicht hat. Er löscht,
ändert und benennt nichts um, was schon da ist, und schreibt keine Inhalte. Exponential arbeitet auf der Datenbank weiter.

Die Tabellen behalten die Namen von Exponential. Diese Linie der Plattform hat für viele davon andere Namen
(`ibexa_content` statt `ezcontentobject`). Deshalb müssen Sie ihr sagen, dass die Datenbank die Namen von Exponential hat:

```yaml
# config/packages/ibexa.yaml
ibexa:
    shared_database:
        names: exponential
```

[`exponential_root`](exponential-settings.md) setzt das ebenfalls. Die Plattform übersetzt dann die Namen von Tabellen,
Spalten und Feldtypen in jeder Anweisung. Anweisungen in Ihrem eigenen Code können beide Namen verwenden.

Die Migrationen, die diese Tabellen umbenennen, laufen auf der Datenbank einer Exponential-Installation nicht, ob die
Einstellung gesetzt ist oder nicht. Exponential würde sonst nicht mehr funktionieren.

Das alles braucht eine Version von Linie 6, die **neuer als 6.0.0.6** ist. Für die anderen Linien siehe
[Linien 5 und 4.6](#linien-5-und-46).

## Verwendung

Stellen Sie die Datenbank von Exponential als Datenbank der Plattform ein (`DATABASE_URL`) und setzen Sie die Namen wie
oben. Was auf den einzelnen Datenbanken zu beachten ist, sagen die Anleitungen für [SQLite](database-sqlite.md) und für
[MySQL, MariaDB und PostgreSQL](database-mysql-postgresql.md). Was getestet ist, steht unter [Datenbanken](databases.md).
Lassen Sie sich dann den Plan zeigen. Das ändert nichts:

```bash
php bin/console exponential:database:adopt
```

Sichern Sie die Datenbank und führen Sie den Plan aus:

```bash
php bin/console exponential:database:adopt --apply
```

| Option | Wirkung |
| --- | --- |
| keine | Zeigt den Plan und ändert nichts. |
| `--dump-sql` | Zeigt auch die SQL-Anweisungen des Plans. Lässt sich mit `--apply` verbinden. |
| `--apply` | Führt den Plan aus und fragt vorher, ob es eine Sicherung gibt. |
| `--backup-exists` | Bestätigt die Sicherung, damit nichts gefragt wird. In Skripten (`--no-interaction`) mit `--apply` notwendig. |

`ibexa:database:adopt` ist ein veralteter Name desselben Befehls.

| Rückgabewert | Bedeutung |
| --- | --- |
| `0` | Der Plan wurde gezeigt oder ausgeführt, es war nichts zu tun, oder die Frage wurde mit „nein“ beantwortet. |
| `1` | Die Datenbank kann nicht verwendet werden, siehe [Meldungen](#meldungen). |
| `2` | `--apply` in einem Skript ohne `--backup-exists`. Nichts wurde geändert. |

Für `--apply` braucht der Benutzer der Datenbank das Recht, Tabellen anzulegen und zu ändern.

Sie können den Befehl gefahrlos noch einmal ausführen, er ergänzt nur, was noch fehlt. MySQL und MariaDB speichern jede
Anweisung für sich: Bricht ein Lauf auf halbem Weg ab, führen Sie ihn noch einmal aus, um ihn abzuschließen. PostgreSQL und
SQLite nehmen den ganzen Lauf zurück.

## Was der Befehl zeigt

Jeder Teil erscheint nur, wenn es etwas zu sagen gibt.

| Teil | Bedeutung |
| --- | --- |
| Definitions that differ, left as they are | Spalten und Indizes, die beide kennen, aber verschieden definieren. Zur Information. Der Befehl ändert sie nicht. |
| Field types without an implementation in the platform | Inhalte mit einem solchen Feld lassen sich nicht laden, oder eine Bearbeitung in der Plattform würde das Feld leeren. Die Einstellung weiter unten verhindert beides. |
| Roles that give less access in the platform | Rollen mit einer Richtlinie, die eine Node- und eine Subtree-Einschränkung hat. Exponential verlangt eine von beiden, die Plattform beide. |
| Settings for config/packages/ibexa.yaml | Die Einstellungen für die beiden letzten Punkte. Mit [`exponential_root`](exponential-settings.md) sind sie nicht nötig, es deckt beide ab. |
| Missing tables, columns, indexes | Der Plan. |
| Migrations with nothing left to do | Migrationen der Plattform, die an dieser Datenbank nichts ändern würden. `--apply` trägt sie als ausgeführt ein. |
| Migrations left for you to run | Sie ändern Zeilen, die auch Exponential verwendet. Deshalb führt der Befehl sie nicht aus. Lesen Sie zuerst, was sie tun. |

Ein Beispiel, von einer Exponential-Installation mit Demo-Inhalten auf MariaDB:

```text
Missing tables
--------------

 * ibexa_user_invitations
 * ibexa_user_invitations_assignments
 * ezcontentclass_attribute_ml
 * ezdfsfile
 * eznotification
 * ibexa_setting
 * ibexa_token_type
 * ibexa_token

Missing columns
---------------

 * ezuser.password_updated_at
 * ezcontentclass_attribute.is_thumbnail
 * ezcontentclassgroup.is_system
 * ezcontentobject.is_hidden
 * ezkeyword_attribute_link.version
 * ezsearch_object_word_link.language_mask
```

## Meldungen

| Meldung | Was zu tun ist |
| --- | --- |
| The database is empty. | Prüfen Sie `DATABASE_URL`. Für eine neue Installation verwenden Sie `exponential:install`. |
| The database has tables, but no "ezcontentobject": it does not belong to an Exponential installation. | Prüfen Sie `DATABASE_URL`. |
| The database has no content items: its installation was not finished. | Schließen Sie zuerst die Installation von Exponential ab. |
| The database has the table names of the platform ("ibexa_content"): there is nothing to adopt. | Es ist die Datenbank einer Plattform. Entfernen Sie `ibexa.shared_database.names`, falls es gesetzt ist. |
| The database has the table names of Exponential ("ezcontentobject"), and the platform is not set to use them. | Setzen Sie `names` oder `exponential_root`, siehe oben. |
| Nothing was changed. These columns have no type, and the platform cannot read their tables | Nur auf SQLite. Legen Sie jede genannte Tabelle neu an, mit einem Typ für jede Spalte, und kopieren Sie ihre Zeilen. Tabellen, die die Plattform nicht verwendet, können bleiben, wie sie sind. |
| Nothing was changed. Add --backup-exists to confirm that a backup of the database exists. | Machen Sie die Sicherung und ergänzen Sie dann die Option. |
| Images and files are not shared with Exponential | Setzen Sie [`exponential_root`](exponential-settings.md) und entfernen Sie `var_dir` aus dem Projekt. |
| RemoveStateAssignLocationLimitationsMigration would let these roles assign object states in the whole content tree | Tragen Sie die Migration als ausgeführt ein, statt sie auszuführen: `ibexa:doctrine:migrations:version --add`. |

`exponential:install` lehnt die Datenbank einer Exponential-Installation ab und nennt diesen Befehl. Seine Option
`--delete-existing-content` würde die Inhalte von Exponential löschen: Verwenden Sie sie nie auf einer gemeinsamen
Datenbank.

## Befehle, die angehalten werden

Diese Befehle von Doctrine vergleichen die ganze Datenbank mit dem, was die Plattform und die Entitäten des Projekts
beschreiben. Den Rest entfernen sie, oder sie schreiben eine Migration, die das tut. Auf einer Datenbank, die Exponential
verwendet, halten sie mit einer Meldung an. Das gilt auch für ein Projekt, das Exponential enthält, mit der Legacy Bridge
oder mit `exponential_root`. Setzen Sie `exponential_root` auch dann, wenn Exponential außerhalb des Projekts läuft und die
Datenbank einen Versionseintrag der Plattform hat:

- `doctrine:migrations:diff` und `ibexa:doctrine:migrations:diff`
- `doctrine:schema:update` und `doctrine:schema:drop`

Schreiben Sie die Migrationen des Projekts von Hand: `doctrine:migrations:generate` legt eine leere an. Hat ein Projekt eine
eigene Datenbank, kann es die Befehle dort verwenden: `--em` wählt ihren Entity Manager. `doctrine:migrations:diff` beachtet
`--conn` nur, wenn `doctrine_migrations.connection` gesetzt ist, sonst nicht.

Sie halten auch an, wenn die Datenbank nicht gelesen werden kann. Dann ist nicht bekannt, ob Exponential sie verwendet.

Auf jeder anderen Datenbank laufen sie und schlagen auch vor, Tabellen zu entfernen, die Doctrine nicht kennt, etwa die von
Erweiterungen und Bundles oder Tabellen aus der Zeit vor einem Upgrade. Lesen Sie die erzeugte Migration, bevor Sie sie
ausführen, oder nehmen Sie die Tabellen mit `schema_filter` aus.

## Danach

- **In Exponential bearbeitete Inhalte.** Die Plattform behält Inhalte in ihrem Persistenz-Cache. Mit `exponential_root`
  (nächster Punkt) [bemerkt sie Änderungen aus Exponential](exponential-settings.md#änderungen-in-exponential) von selbst.
  Setzen Sie ohne diese Einstellung `CACHE_POOL=ibexa.cache_pool.none` in der Umgebung, um alle Inhalte aus der Datenbank zu
  lesen, oder leeren Sie nach solchen Änderungen den Cache-Pool `ibexa.cache_pool`.
- **Siteaccesses, Sprachen, Bilder und Dateien.** Setzen Sie
  [`ibexa.shared_database.exponential_root`](exponential-settings.md), um sie von Exponential zu übernehmen.
- **Zurück.** Verwenden Sie die Plattform nicht mehr. Was der Befehl ergänzt hat, stört Exponential nicht und kann bleiben.
  Wollen Sie es auch entfernen, spielen Sie die Sicherung zurück. Damit gehen alle Änderungen seither verloren.

## Linien 5 und 4.6

**Linie 5** hat den Befehl nicht. Verwenden Sie Linie 5 nicht auf einer Datenbank von Exponential, siehe
[Datenbanken](databases.md#eine-datenbank-mit-exponential-nur-mit-der-richtigen-version).

**Linie 4.6** hat den Befehl ab 4.6.33.5, mit denselben Optionen. Unterschiede zu Linie 6:

- `ibexa.shared_database.names` gibt es nicht, und es ist nicht nötig: Linie 4.6 verwendet selbst die Tabellennamen von
  Exponential. Die Meldungen zu den Namen erscheinen nicht.
- Bei der Datenbank einer neueren Plattform lautet die Meldung
  `The database has the table names of version 5.0 ("ibexa_content"), which this version cannot use.`
- Nach Spalten ohne Typ auf SQLite sucht der Befehl nicht.
- Die [Befehle von Doctrine](#befehle-die-angehalten-werden) werden ab 4.6.33.8 angehalten. Ältere Versionen führen sie
  aus, und sie können die Tabellen von Exponential entfernen.
- `doctrine:schema:update` wird nur mit `--complete` angehalten, oder wenn eine Entität des Projekts eine Tabelle
  beschreibt, deren Name mit `ez` oder `exp` beginnt.
