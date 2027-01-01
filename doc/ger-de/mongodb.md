# Inhalte auf MongoDB

English: [Content on MongoDB](../mongodb.md)

Die Plattform kann ihre Inhalte in MongoDB speichern. **Das ist eine Testversion. Verwenden Sie sie noch nicht für eine
Website im Betrieb.** Sie brauchen dafür eine neuere Version als 6.0.0.6 oder den Branch `6.x`.

Eine Website, deren `DATABASE_URL` mit `mongodb://` beginnt, speichert Inhalte, Benutzer, URLs und Sprachen in MongoDB und
sucht dort. `exponential:install exponential-oss` richtet in einer leeren Datenbank eine neue Website ein. Hat die
Datenbank schon Inhalte, behält das Installationsprogramm sie, legt nur fehlende Collections und Indizes an und ändert
weder das Passwort noch den Suchindex.

`exponential:install exponential-media` richtet die Demo der Media-Site mit ihren Layouts ein. Das braucht eine leere
Datenbank und die PHP-Erweiterung `pdo_sqlite`, weil die Demo aus einer SQLite-Datei gelesen wird. Hat die Datenbank
Inhalte, bricht der Befehl ab und ändert nichts.

Layouts und Schlagwörter brauchen Versionen ihrer Pakete, die MongoDB verwenden können. Ein Teil, der noch eine
SQL-Datenbank braucht, bricht mit dieser Meldung ab: „This site stores its content in MongoDB, there is no SQL database to
ask.“

Diese Seite ist für alle, die die Testversion ausprobieren oder mit ihr planen. Datenbanken, die eine Website im Betrieb
verwenden kann, finden Sie unter [Datenbanken](databases.md).

## Voraussetzungen

- MongoDB als Replica Set, siehe den nächsten Abschnitt. Die vollständigen Tests laufen mit MongoDB 8.0. Mit 5.0 sind die
  Speicherung, die Installation und vollständige Websites getestet.
- Die PHP-Erweiterung `mongodb`.
- Wenn Exponential dieselbe Datenbank verwendet: die PHP-Bibliothek `mongodb/mongodb`. Sie installieren sie mit
  `composer require mongodb/mongodb`. Ohne sie schlagen die Seiten von Exponential fehl; die der Plattform funktionieren.
- `se7enxweb/doctrine-schema` ab Version 6.0.0.3. Ältere Versionen haben keinen Treiber für MongoDB, und die Website
  bricht mit der Meldung „The given driver "mongodb" is unknown“ ab, sobald sie die Datenbank öffnet. So aktualisieren
  Sie das Paket:

  ```bash
  composer update se7enxweb/doctrine-schema
  ```

## MongoDB muss ein Replica Set sein

Die Plattform braucht Transaktionen, und die hat MongoDB nur in einem Replica Set. Sie sorgen dafür, dass eine Änderung
ganz oder gar nicht gespeichert wird und dass zusammengehörige Abfragen, etwa eine Richtlinie und ihre Einschränkungen,
die Datenbank in ein und demselben Augenblick sehen. Ohne Replica Set wird das Speichern abgelehnt, ebenso das Anmelden,
das Prüfen von Berechtigungen, das Suchen und das Laden von Inhalten.

Das Lesen in ein und demselben Augenblick kostet etwas Zeit. In zwei Vergleichen auf ausgelasteten Testservern brauchte
eine Seite mit Prüfung der Berechtigungen bei leerem Cache ein Drittel bis die Hälfte länger (34 % und 47 %) und bei
gefülltem 13 % bis 20 %, eine Suche bei leerem Cache 10 % und 11 % und bei gefülltem 5 % und 18 %, das Anmelden bei leerem
Cache 22 % und 39 % und bei gefülltem nicht länger.

Ein Server genügt: Starten Sie ihn als Replica Set mit einem Mitglied.

1. Setzen Sie `replication.replSetName` in `mongod.conf`, zum Beispiel auf `rs0`.
2. Verlangt der Server ein Passwort, setzen Sie auch `security.keyFile`. Damit weisen sich die Mitglieder eines Replica
   Sets untereinander aus.
3. Starten Sie den Server neu und führen Sie in `mongosh` einmal `rs.initiate()` aus.

MongoDB beschreibt das unter
[Convert a Standalone mongod to a Replica Set](https://www.mongodb.com/docs/manual/tutorial/convert-standalone-to-replica-set/).
Ein einzelnes Mitglied schützt nicht vor dem Ausfall des Servers; dafür braucht es weitere Mitglieder.

## Grenzen

Diese Seite beschreibt vier Grenzen: wie groß eine Kopie sein darf, wie viele Inhalte eine Suche durchgehen kann, was
eigene Kriterien und Sortierungen brauchen und dass sich eigene Doctrine-Entitäten nicht speichern lassen.

Die Tests vollständiger Websites öffnen die Seiten der Website und der Administration. Sie liefen mit `APP_ENV=dev` auf
MongoDB 5.0.33 und 8.0 und mit `APP_ENV=prod` auf MongoDB 8.0. Auf 5.0.33 sind mit `APP_ENV=prod` nur die Installation und
das Leeren des Caches getestet, nicht die Seiten.

## Große Teilbäume kopieren

Das Kopieren eines Teilbaums ist eine einzige Transaktion: Entweder wird alles kopiert oder nichts. MongoDB beendet eine
Transaktion, die länger dauert, als die Servereinstellung `transactionLifetimeLimitSeconds` erlaubt. Voreingestellt sind
60 Sekunden.

### Wie viele Locations passen

Rechnen Sie mit der Voreinstellung mit bis zu etwa 500 Locations je Kopie. Es können auch mehr sein. Das hängt davon ab,

- wie schnell der Server antwortet. Das zählt am meisten, weil eine Kopie den Server für jeden Inhalt viele Male fragt.
  In einem Test blieb eine Kopie von etwa 1.000 Locations auf einem nahen Server unter der Grenze und überschritt sie,
  als jede Antwort eine Millisekunde länger brauchte.
- wie groß die Inhalte sind: wie viele Felder, Sprachen und Beziehungen sie haben.
- was der Server gleichzeitig sonst noch tut.

Der Suchindex wird nach der Transaktion geschrieben und zählt nicht mit.

### Was die Meldung sagt

Eine Kopie, die zu lange dauert, wird abgelehnt. Die Meldung ist englisch:

> Argument '$subtree' has a bad state: the subtree with 5000 Locations was not copied, copy smaller parts of it.
> MongoDB ended the transaction after 61 seconds, nothing was saved. The server setting
> transactionLifetimeLimitSeconds allows 60 seconds.

Sie nennt die Zahl der Locations und die Grenze Ihres Servers. Darf das Konto der Website die Einstellung nicht lesen,
steht dort „60 seconds unless it was changed“ (60 Sekunden, falls nicht geändert). Von der Kopie bleibt nichts zurück.

### Was zu tun ist

Als Redakteur kopieren Sie in Teilen: erst die oberste Location ohne das, was darunter liegt, dann die Teilbäume darunter
nacheinander an die neue Stelle.

Als Administrator des Servers erlauben Sie mehr Zeit. Die Plattform ändert diese Einstellung nie selbst:

```javascript
db.adminCommand({ setParameter: 1, transactionLifetimeLimitSeconds: 300 })
```

- Führen Sie das auf jedem Mitglied des Replica Sets aus, damit die Grenze gleich bleibt, wenn ein anderes Mitglied zum
  Primary wird.
- Es gilt bis zum Neustart des Servers. Damit es bleibt, starten Sie den Server mit
  `--setParameter transactionLifetimeLimitSeconds=300` oder tragen es in seine Konfigurationsdatei ein.
- Setzen Sie in einem Sharded Cluster denselben Wert auf allen Mitgliedern der Shards und der Config-Server.
- MongoDB Atlas hat dafür eine
  [eigene Einstellung](https://www.mongodb.com/docs/atlas/cluster-additional-settings/#set-transaction-lifetime).

Erhöhen Sie den Wert nur so weit wie nötig. Bis eine Transaktion endet, können andere dieselben Inhalte nicht ändern, und
der Server hält ihre Daten im Speicher. Wird ein Programm beim Speichern abgebrochen, kann seine Transaktion Änderungen
an denselben Inhalten blockieren, bis die Grenze erreicht ist.

MongoDB beschreibt die Einstellung in
[seiner Dokumentation](https://www.mongodb.com/docs/manual/reference/parameters/#mongodb-parameter-param.transactionLifetimeLimitSeconds).

## Große Teilbäume entfernen

Wird das Entfernen eines großen Teilbaums unterbrochen, kann ein eigener Suchserver wie Solr noch Inhalte auflisten, die
es schon nicht mehr gibt. Wiederholen Sie das Entfernen, oder bauen Sie den Index mit `exponential:reindex` neu auf.

## Suche auf sehr großen Websites

Die Suche auf MongoDB ist für bis zu etwa 50.000 Inhalte gedacht. Verwenden Sie für größere Websites Solr.

Manche Kriterien, zum Beispiel für Felder, Objektzustände oder Benutzergruppen, lesen zuerst die Ids aller passenden
Inhalte. Diese Ids werden zu einer Liste in der nächsten Abfrage, und MongoDB lehnt eine Abfrage von mehr als 16 MB ab.
Die Plattform erlaubt deshalb 1.000.000 Ids in einer Abfrage. Eine Suche, die mehr braucht, wird abgelehnt:

> The query needs a list of 1200000 ids, MongoDB takes up to 1000000 in one query. Use narrower criteria, or Solr as
> the search engine.

Die Meldung rät zu engeren Kriterien oder zu Solr als Suchmaschine.

PHP kann seine eigene Grenze früher erreichen: Eine solche Liste braucht beim Lesen je 100.000 Inhalte einige Dutzend
Megabyte. Bricht PHP bei einer Suche mit „Allowed memory size exhausted“ ab, sind die Auswege dieselben.

## Eigene Doctrine-Entitäten

Eigene Doctrine-Entitäten eines Projekts, zum Beispiel die in `src/Entity`, lassen sich nicht in MongoDB speichern.
Doctrine ORM arbeitet nur mit SQL-Datenbanken. Die Website selbst läuft, aber Code, der eine solche Entität liest oder
speichert, bricht mit einem Fehler ab.

Braucht Ihr Projekt eigene Entitäten, verwenden Sie für die Website eine SQL-Datenbank.

## Eigene Kriterien und Sortierungen

Die Kriterien und Sortierungen (Criteria und Sort Clauses) der Plattform funktionieren auf MongoDB. Handler, die Sie
selbst oder ein Paket mit Doctrine geschrieben haben, bauen SQL und funktionieren deshalb nur auf SQL-Datenbanken. Das
betrifft Handler der Suche, Query Builder für das Filtern und Handler für Feldwerte.

Eine Suche, die einen solchen Handler braucht, wird auf MongoDB abgelehnt, statt ein falsches Ergebnis zu liefern:

> "App\Search\ByDepth" has no handler for MongoDB, the database of this site. "App\Search\ByDepthHandler" works with SQL
> only. Write a class that implements "Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler" and tag its
> service "ibexa.mongodb.search.sort_clause_handler".

Es gibt zwei Auswege:

- Verwenden Sie Kriterien und Sortierungen der Plattform, wenn sich damit dasselbe ausdrücken lässt.
- Schreiben Sie einen zweiten Handler für MongoDB. Der für SQL kann bleiben; die Datenbank der Website entscheidet,
  welcher verwendet wird.

### Eine Sortierung

```php
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortKey;

final class ByDepthOnMongoDb implements SortClauseHandler
{
    public function getSortKey(
        SortClause $sortClause,
        Context $context
    ): ?SortKey {
        if (!$sortClause instanceof ByDepth) {
            return null; // ein anderer Handler kennt sie
        }

        return SortKey::location('depth', $sortClause->direction === Query::SORT_ASC ? 1 : -1);
    }
}
```

```yaml
services:
    App\Search\ByDepthOnMongoDb:
        tags: [{ name: ibexa.mongodb.search.sort_clause_handler, priority: 10 }]
```

`SortKey::content()` sortiert nach einer Spalte des Inhalts, `SortKey::location()` nach einer der Location und
`SortKey::values()` nach Werten, die der Handler selbst liest.

### Ein Kriterium

Implementieren Sie `Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler`, geben Sie eine `Condition` zurück und
versehen Sie den Service mit dem Tag `ibexa.mongodb.search.criterion_handler`:

```php
return new Condition(['section_id' => 3]);          // eine Spalte des Inhalts
return new Condition([], ['depth' => ['gt' => 2]]); // eine Spalte der Location
```

Geben Sie für das Kriterium eines anderen Handlers `null` zurück.
