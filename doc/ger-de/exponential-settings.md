# Einstellungen einer Exponential-Installation übernehmen

English: [Settings from an Exponential installation](../exponential-settings.md)

Ein Projekt der Plattform, das die Datenbank einer Installation von Exponential 6 verwendet, kann die Einstellungen lesen,
die diese Installation schon hat. Sie müssen sie dann nicht wiederholen:

```yaml
ibexa:
    shared_database:
        exponential_root: /var/www/exponential
```

Ohne `exponential_root` wird nichts gelesen, und nichts ändert sich. In die Installation wird nie geschrieben, außer den
Dateien, die hochgeladen werden (siehe [Speicherort](#speicherort)). So sehen Sie, was gelesen wurde, was das Projekt
überschreibt und was ausgelassen wurde:

```bash
php bin/console exponential:settings:show
```

Ein Pfad, der leer ist, nicht existiert, nicht gelesen werden kann oder keine Exponential-Installation ist, ergibt einen
Fehler, der die Einstellung nennt. Der Benutzer, unter dem die Plattform läuft, braucht Leserechte auf `settings/`, die
Verzeichnisse der Erweiterungen und `config.env.php`.

Das alles braucht eine Version von Linie 6, die **neuer als 6.0.0.6** ist. Für die anderen Linien siehe
[Linien 5 und 4.6](#linien-5-und-46).

## Was gelesen wird

| Exponential | Plattform |
| --- | --- |
| `site.ini`: `AvailableSiteAccessList`, `DefaultAccess` | Siteaccess `list`, `default_siteaccess`, Gruppe `exponential` |
| `site.ini`: `MatchOrder` und die Einstellungen von `uri`, `host`, `host_uri`, `port` | Siteaccess `match` |
| `site.ini`: `SiteLanguageList` oder `ContentObjectLocale` | `languages` |
| `site.ini`: `IndexPage`, `PathPrefixExclude`; `content.ini`: `RootNode` | `content.tree_root` |
| `site.ini`: `VarDir`, `StorageDir`, `StorageFilePermissions`, `StorageDirPermissions` | Speicherverzeichnis und Rechte |
| `image.ini`: `AliasList`, `Reference`, `Filters` | `image_variations` |
| `content.ini`: `AvailableDataTypes` | `shared_database.opaque_field_types`, für Typen, die die Plattform nicht hat oder anders speichert (`ezmatrix`) |

`shared_database.node_or_subtree_policies` wird eingeschaltet, und `shared_database.names` wird auf `exponential` gesetzt:
Die Plattform arbeitet auf den Tabellen von Exponential (`ezcontentobject`), ohne sie umzubenennen. Liegen Ihre Inhalte in
den Tabellen der Plattform (`ibexa_content`)? Dann lesen Sie zuerst
[diesen Abschnitt](#inhalte-in-den-tabellen-der-plattform).

Wie in Exponential hat ein Inhalt unterhalb der Wurzel des Baums seine Adresse mit und ohne den Pfad der Wurzel: Mit dem
Präfix `site-a` zeigt `/site-a/news` dieselbe Seite wie `/news`, und `/site-a` die Startseite. Links werden ohne das Präfix
geschrieben.

Es sind die Werte, die Exponential selbst verwendet, in seiner eigenen Reihenfolge: die Voreinstellungen, Erweiterungen des
Siteaccess, der Siteaccess, aktive Erweiterungen, `settings/override` und die zusätzlichen Dateien seiner Umgebung
(`EXP_ENV`). Einstellungen, die Exponential als Umgebungsvariablen `EXP_INI__...` oder in PHP-Code bekommt, werden nicht
gesehen. Behalten werden nur die Einstellungen dieser Tabelle und die, die man braucht, um sie zu finden. Zugangsdaten der
Datenbank, Passwörter und Schlüssel werden nie behalten oder gezeigt.

## Inhalte in den Tabellen der Plattform

Ein Projekt, das neu auf einer SQL-Datenbank installiert wurde, hat seine Inhalte in den Tabellen der Plattform
(`ibexa_content`), auch wenn es ein eigenes Exponential mitbringt. Wenn Sie dort `exponential_root` setzen, zum Beispiel um
die Einstellungen dieses Exponential zu übernehmen, setzen Sie daneben `names: platform`:

```yaml
ibexa:
    shared_database:
        exponential_root: '%kernel.project_dir%/ezpublish_legacy'
        names: platform
```

Ohne diese Zeile sucht die Plattform die Inhalte in den Tabellen von Exponential, und dort sind keine. Die Website
funktioniert dann nicht: Ihre Seiten antworten mit einem Fehler oder führen zur Anmeldung.

| Wo die Inhalte liegen | `names` |
| --- | --- |
| Tabellen einer Exponential-Installation (`ezcontentobject`) | Nicht nötig, `exponential_root` setzt `exponential` |
| Tabellen der Plattform (`ibexa_content`) | `platform` |
| MongoDB | Nicht nötig, beide verwenden dieselben Collections |

Hat die Datenbank beide Tabellen, zählt die mit Ihren Inhalten:

```sql
SELECT COUNT(*) FROM ibexa_content;
SELECT COUNT(*) FROM ezcontentobject;
```

Leeren Sie nach der Änderung den Cache mit `php bin/console cache:clear`.

## Das Projekt hat Vorrang

Einen Wert, den das Projekt selbst einstellt, ersetzt die Plattform nicht. Dabei ist es gleich, ob er für den Siteaccess,
eine seiner Gruppen, `default` oder `global` gesetzt ist. Die Listen der Siteaccesses werden verbunden, und die Matcher des
Projekts kommen zuerst.

Auch ein Wert aus der Projektvorlage zählt. Die Vorlagen der Plattform setzen das Speicherverzeichnis:

```yaml
ibexa:
    system:
        default:
            var_dir: var/site
```

Mit dieser Zeile werden Bilder und Dateien **nicht** geteilt: Entfernen Sie sie. `exponential:settings:show` und
`exponential:database:adopt` nennen die Einstellung, solange sie da ist.

Dasselbe gilt für `languages`. Nennt das Projekt Sprachen, die kein Siteaccess von Exponential verwendet, listet
`exponential:settings:show` sie auf, mit der Einstellung, aus der sie kommen. Liegen die Inhalte nicht in diesen Sprachen
vor, werden ihre Seiten nicht gefunden, und die Administration zeigt keine Inhalte. Ohne die Einstellung übernimmt die
Plattform die Sprachen von Exponential.

Auch zu wenige Sprachen im Projekt zählen. Die Projektvorlage kann `languages: [eng-GB]` für den Siteaccess `site`
setzen, während Exponential dort `eng-GB` und `eng-US` verwendet. Inhalte, die es nur in `eng-US` gibt und die nicht
immer verfügbar sind, antworten dann mit dem Status 404, auch die Startseite. Entfernen Sie die Zeile, oder ergänzen Sie
die Sprache. `exponential:settings:show` und `exponential:database:adopt` nennen die fehlenden Sprachen.

## Siteaccesses, die ausgelassen werden

- **Mit einer Anmeldung geschützt** (`RequireUserLogin`, die Voreinstellung von Exponential). Die Plattform verlangt keine
  Anmeldung, bevor sie einen Siteaccess zeigt, also wären diese offen.
- **Administrationen und Oberflächen für Redakteure**, erkannt an `SiteAccessType` oder an einem Design mit dem Namen
  `admin...` oder `...editor...`.
- **Nicht erreichbar**: Sie stehen in `AvailableSiteAccessList`, aber keine Zuordnung, die die Plattform kennt, führt zu
  ihnen.

Um einen aus den ersten beiden Gruppen zu verwenden, nennen Sie ihn in `ibexa.siteaccess.list`. Er ist dann offen für alle,
die seine Inhalte lesen dürfen; `exponential:settings:show` weist darauf hin. Hat ein Projekt einen Siteaccess mit demselben
Namen wie einer von Exponential, etwa `admin`, gilt er damit als genannt.

## Wann eine Änderung wirkt

Die Einstellungen werden Teil des Containers.

- **Entwicklung** (`debug` eingeschaltet): mit der nächsten Anfrage. Neue, geänderte und entfernte Einstellungsdateien
  werden bemerkt.
- **Produktion**: nach `php bin/console cache:clear`. Bis dahin warnt `exponential:settings:show`, dass sich die
  Einstellungen geändert haben. Nehmen Sie den Befehl in das auf, was nach der Änderung einer INI-Datei von Exponential
  ausgeführt wird.

## Speicherort

Bilder und Dateien werden wie die Datenbank geteilt: **Was in der Plattform hochgeladen wird, landet im Verzeichnis der
Exponential-Installation**, `<exponential_root>/<VarDir>/<StorageDir>`. Neue Dateien und Verzeichnisse bekommen die Rechte,
die Exponential für seine eigenen angibt. Beide Anwendungen müssen sie lesen, ersetzen und entfernen können. Lassen Sie sie
deshalb unter demselben Benutzer laufen oder unter Benutzern einer Gruppe mit `StorageFilePermissions=0664` und
`StorageDirPermissions=0775`. Damit neue Verzeichnisse die gemeinsame Gruppe bekommen, setzen Sie einmal das setgid-Bit auf
dem Speicherverzeichnis.

Bewahrt Exponential seine Dateien in einem Cluster auf (`file.ini`, `FileHandler`), werden nur die Namen der Verzeichnisse
übernommen. Setzen Sie `io.metadata_handler` und `io.binarydata_handler` auf denselben Speicher.

Beide können eine gemeinsame Cluster-Tabelle verwenden, `ezdfsfile`. Mit `ibexa.shared_database.names: exponential` hat die
Verbindung des Clusters die Namen von Exponential, wie die der Repositorys. Fehlt die Tabelle, legt
`exponential:database:adopt` sie so an, dass beide in sie schreiben können. Auf PostgreSQL hat eine Tabelle, die die
Plattform früher angelegt hat, eine boolesche Spalte `expired`, in die Exponential nicht schreiben kann. Der Befehl listet
sie auf und ändert sie nicht.

Eine Verbindung, die das Projekt selbst definiert, wird nicht übersetzt, weil sie zu einer anderen Datenbank führen kann. Um
die Namen für eine solche einzuschalten, definieren Sie einen Dienst für sie:

```yaml
services:
    app.exponential_names.reports:
        class: Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware
        arguments: ['@Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames']
        tags:
            - { name: doctrine.middleware, connection: reports, priority: -1000 }
```

### Die Bilder ausliefern

Die Plattform liefert Bilder selbst aus dem Speicher aus, wenn der Webserver für die Anfrage keine Datei hat. Dafür müssen
Sie nichts einrichten, aber jedes Bild startet PHP. Lassen Sie den Webserver bei einer viel besuchten Website **nur die
Bildverzeichnisse** lesen.

Apache:

```apache
Alias "/var/site/storage/images" "/var/www/exponential/var/site/storage/images"
<Directory "/var/www/exponential/var/site/storage/images">
    Options None
    AllowOverride None
    Require all granted
    <FilesMatch "\.(php\d?|phtml|phar)$">
        Require all denied
    </FilesMatch>
</Directory>
```

nginx:

```nginx
location ^~ /var/site/storage/images/ {
    root /var/www/exponential;
    try_files $uri /index.php$is_args$args;
}
```

Exponential zeigt auch Bilder aus `storage/original/image`, zum Beispiel SVG-Bilder, und seine eigenen Serverregeln liefern
sie an alle aus. Die Plattform tut dasselbe für die Siteaccesses, die den Speicher teilen: für Namen unterhalb von
`storage/original/image/`, die auf `.png`, `.jpg`, `.jpeg`, `.gif`, `.webp` oder `.svg` enden, in Kleinbuchstaben.
SVG-Bilder bekommen die Header, die Exponential sendet, damit sie nichts ausführen und nichts laden, wenn sie direkt
geöffnet werden. Um das auszuschalten, setzen Sie den Parameter
`ibexa.site_access.config.<Siteaccess oder Gruppe>.io.serve_original_images` auf `false`.

Soll der Webserver das übernehmen, veröffentlichen Sie nur diese Namen. Apache, mit `mod_headers`:

```apache
AliasMatch "^/var/site/storage/original/image/(.+\.(png|jpe?g|gif|webp|svg))$" "/var/www/exponential/var/site/storage/original/image/$1"
<Directory "/var/www/exponential/var/site/storage/original/image">
    Options None
    AllowOverride None
    Require all denied
    <FilesMatch "\.(png|jpe?g|gif|webp|svg)$">
        Require all granted
        SetHandler none
    </FilesMatch>
    <FilesMatch "\.svg$">
        Header always set Content-Security-Policy "sandbox; default-src 'none'; style-src 'unsafe-inline'"
        Header always set X-Content-Type-Options "nosniff"
    </FilesMatch>
</Directory>
```

nginx:

```nginx
location ~ ^/var/site/storage/original/image/.+\.svg$ {
    root /var/www/exponential;
    add_header Content-Security-Policy "sandbox; default-src 'none'; style-src 'unsafe-inline'" always;
    add_header X-Content-Type-Options "nosniff" always;
    try_files $uri =404;
}
location ~ ^/var/site/storage/original/image/.+\.(png|jpe?g|gif|webp)$ {
    root /var/www/exponential;
    try_files $uri =404;
}
```

Veröffentlichen Sie nie etwas anderes aus `storage/original`: Darin liegen die Dateien der Dateifelder, und die Plattform
und Exponential prüfen vor einem Download, ob sie gelesen werden dürfen. Veröffentlichen Sie auch nie `var/cache` oder
`var/log`. Legen Sie aus demselben Grund keinen symbolischen Link auf das ganze Verzeichnis `var`.

## Schlagwörter für Besucher

Exponential zeigt Schlagwörter (Tags) allen, die Plattform nur Benutzern mit der Richtlinie `tags/read` (`tags/view` reicht
nicht). Ohne sie sind Listen nach Thema für Besucher leer. `exponential:settings:show` und `exponential:database:adopt`
sagen das, wenn die Datenbank die Tabellen der Schlagwörter hat und keine Rolle des anonymen Benutzers die Richtlinie
enthält. Ergänzen Sie sie in der Administration von Exponential unter *Rollen und Richtlinien*. Die Befehle ändern nie
Rollen.

## Änderungen in Exponential

Was in Exponential geändert wird, erscheint in der Plattform, ohne dass Sie einen Cache leeren. Die Plattform sucht in der
gemeinsamen Datenbank nach Änderungen, mit jedem Kernel von Exponential 6. Dort muss nichts installiert werden, und es
braucht keinen Cronjob. Jeder Server der Plattform tut das für sich.

```yaml
ibexa:
    shared_database:
        exponential_root: /var/www/exponential
        change_check_interval: 2     # Sekunden, 0 schaltet die Prüfung aus
        content_check_interval: 30   # Sekunden, 0 schaltet die Prüfung aus
```

| In Exponential geändert | Erscheint mit der ersten Anfrage nach |
| --- | --- |
| Inhalte veröffentlicht, verschoben, verborgen, eingeblendet, sortiert, vertauscht, in den Papierkorb verschoben oder gelöscht; Orte ergänzt oder entfernt | 2 Sekunden |
| Rollen, Richtlinien und ihre Zuweisungen | 2 Sekunden |
| Sektionen, Objektstatus, Sprachen, Inhaltstypen und Schlagwörter selbst | 2 Sekunden |
| Passwörter und Benutzer, die aktiviert oder deaktiviert wurden | 2 Sekunden |
| Inhaltssprachen ab der 63., sobald Exponential sie eingeschaltet hat, und die Namen von Objektstatus in ihnen | 2 Sekunden |
| **Andere Sektion, anderer Objektstatus oder anderer Hauptort für vorhandene Inhalte** | **30 Sekunden** |

> **Sektionen und Objektstatus entscheiden, wer Inhalte sehen darf.** Exponential hinterlässt keine Spur, wenn es sie
> zuweist. Deshalb muss die Plattform ganze Tabellen vergleichen, alle 30 Sekunden. Bis dahin zeigt sie den Inhalt weiter
> auch Besuchern, die ihn nicht mehr sehen dürfen. Um Besuchern einen Inhalt sofort zu entziehen, verbergen Sie ihn.

Dass Inhaltssprachen ab der 63. eingeschaltet wurden, wird innerhalb von sechs Minuten bemerkt; so lange wartet der Befehl
von Exponential. Leeren Sie ohne diese Prüfung (`change_check_interval: 0` oder kein `exponential_root`) den Cache, nachdem
Sie in Exponential eine Sprache oder einen Objektstatus ergänzt, umbenannt oder entfernt haben, gleich welche Nummer die
Sprache hat: `php bin/console cache:pool:clear cache.global_clearer`.

Auf einer großen Website läuft die zweite Prüfung seltener: Sie nimmt höchstens 1 % der Zeit in Anspruch. Dauert ein
Vergleich eine Sekunde, läuft er also alle 100 Sekunden. Er läuft, nachdem die Antwort gesendet wurde. Für eine kürzere
Verzögerung setzen Sie `content_check_interval` niedriger.

Eine Änderung an einem Inhalt leert, was zu ihm gehört, seine Relationen und seine Orte. Die anderen Änderungen sind selten
und leeren den ganzen Persistenz- und HTTP-Cache. Auch eine Löschung kann das einmal tun, mit der zweiten Prüfung.
Änderungen aus der Plattform sehen für die Prüfung genauso aus und werden ein paar Sekunden später noch einmal geleert.

### Mit einem Proxy davor

Eine Seite, die Varnish oder der eingebaute HTTP-Cache gespeichert hat, erreicht die Prüfung nicht. Sobald irgendeine andere
Anfrage sie erreicht, werden die betroffenen Seiten verworfen. Kommt auf einer Website fast alles aus dem Proxy, lassen Sie
etwas diese Adresse abfragen. Sie wird nie gespeichert und antwortet mit dem Status 204:

```
/exponential/check-changes
```

Mit Varnish ist die Zustandsprüfung des Backends der einfachste Weg:

```vcl
backend platform {
    .host = "127.0.0.1";
    .port = "8080";
    .probe = {
        .url = "/exponential/check-changes";
        .expected_response = 204;
        .interval = 2s;
    }
}
```

Die Adresse sucht nicht öfter nach Änderungen, als das Intervall es vorgibt, auch wenn sie öfter aufgerufen wird. Ist der
Siteaccess Teil der Adresse, stellen Sie ihn nur voran, wenn die Adresse ohne ihn nicht funktioniert. Mit dem eingebauten
HTTP-Cache erfüllt jede Überwachung, die die Adresse aufruft, denselben Zweck.

### Grenzen

- Die Uhren der Server dürfen höchstens zwei Minuten voneinander abweichen.
- Eine Änderung in Exponential, bei der zwischen dem ersten und dem letzten Schreiben mehr als zwei Minuten liegen (ein
  großer Import in einer Transaktion), kann übersehen werden. Leeren Sie danach den Cache-Pool `ibexa.cache_pool`.
- Ein URL-Alias, der nur entfernt wird, ohne eine Änderung am Inhalt, funktioniert, bis der Cache abläuft.
- Solr: Eine Bearbeitung in Exponential aktualisiert den Suchindex der Plattform nicht. Die Suche in der Datenbank, die
  Voreinstellung, braucht das nicht.
- Scheitert die Prüfung, zum Beispiel weil `var/cache` nicht beschreibbar ist, wird einmal ein Fehler protokolliert, und die
  Seiten werden wie ohne die Prüfung ausgeliefert.

## Änderungen in der Plattform

Exponential speichert Seiten und Teile davon in seinem Cache. Es sieht nicht, was die Plattform ändert, und zeigt weiter den
alten Inhalt, auch wenn er verborgen oder gelöscht wurde. Lassen Sie es sich von der Plattform sagen, mit je einer
Einstellung auf beiden Seiten:

```yaml
ibexa:
    shared_database:
        announce_changes: true   # Standard: false
```

```ini
# settings/override/site.ini.append.php von Exponential
[ContentSettings]
SharedWithPlatform=enabled
```

Ein Exponential, in dessen `settings/site.ini` `SharedWithPlatform` nicht vorkommt, kann das noch nicht. Leeren Sie dann nach
Änderungen in der Plattform seine Inhalts-Caches: `php bin/php/ezcache.php --clear-tag=content`. Ein Projekt mit dem Kernel
von Exponential in der Plattform und der Legacy Bridge braucht die Einstellung nicht: Die Bridge leert diese Caches selbst.

Nach jeder Änderung an Inhalten, Orten, Papierkorb, Sektionen, Objektstatus, Inhaltstypen, Sprachen, URL-Aliasen, Benutzern
oder Rollen schreibt die Plattform einen neuen zufälligen Wert in den Eintrag `exp-platform-changes` der Tabelle
`ezsite_data`. Exponential sieht höchstens alle zwei Sekunden nach und lässt dann alles verfallen, was es vom Inhalt
gespeichert hat. Entwürfe zählen nicht. `exponential_root` ist dafür nicht nötig.

- Geschrieben wird einmal je Transaktion, nachdem sie gespeichert ist, und nicht nach einem Abbruch.
- Kann der Wert nicht geschrieben werden, bleibt die Änderung gespeichert, und es wird einmal ein Fehler protokolliert. Die
  Plattform versucht es am Ende der Anfrage und mit der nächsten Änderung wieder.
- Jede Änderung leert die Inhalts-Caches von Exponential ganz. Arbeiten Redakteure den ganzen Tag in der Plattform, werden
  seine Seiten öfter neu erzeugt.
- Änderungen an den Schlagwörtern selbst (TagsBundle) werden noch nicht gemeldet: Ihre Namen und Seiten können in
  Exponential alt bleiben, bis sich ein Inhalt ändert oder seine Inhalts-Caches geleert werden.
- Seiten, die vor Exponential gespeichert sind (statische Seiten, ein Proxy, ein Antwort-Cache), brauchen zusätzlich den Teil
  `platformchanges` seiner Cronjobs.
- Mit Kopien der Datenbank (Replikaten) muss Exponential diesen Eintrag und den Inhalt vom selben Server lesen. Sonst kann es
  den alten Inhalt noch einmal speichern.

## Entwürfe aus Exponential

Ein Entwurf aus Exponential enthält nur die Sprache, die bearbeitet wird. Veröffentlicht die Plattform einen solchen
Entwurf, zum Beispiel über REST oder GraphQL, ergänzt sie die übrigen Sprachen der veröffentlichten Version, wie es
Exponential selbst tut. Eine Sprache, die in einem Entwurf der Plattform absichtlich entfernt wurde, bleibt entfernt.
Ist der Entwurf für eine Übersetzung, bekommt ein nicht übersetzbares Feld in allen Sprachen den Wert der
veröffentlichten Version. Ist dieser Wert leer und das Feld ein Pflichtfeld, bekommt es den Standardwert des Inhaltstyps
oder den Wert aus dem Entwurf.

Bis 6.0.0.8 kann die Plattform einen Entwurf für eine Übersetzung nicht veröffentlichen, wenn der Inhaltstyp ein nicht
übersetzbares Feld hat, wie der Ordner. Sie bricht mit einem Fehler ab, und nichts wird gespeichert. Veröffentlichen Sie
einen solchen Entwurf in Exponential.

Die Plattform erkennt den Entwurf an den Orten, die Exponential mit ihm speichert. Inhalte ohne Ort haben keine.
Veröffentlichen Sie einen Entwurf solcher Inhalte deshalb in Exponential, oder geben Sie beim Veröffentlichen durch die
Plattform die Sprachen an.

## Was Exponential nicht behält

Exponential 6.0.14 und früher kennen drei Dinge nicht, die die Plattform speichert. Wenn Sie in Exponential speichern:

- verliert eine neue Version des Inhalts die Stichwörter, die die Plattform in ihren Stichwort-Feldern (`ezkeyword`)
  gespeichert hatte
- wird die Markierung für das Vorschaubild-Feld eines Inhaltstyps ausgeschaltet
- wird das Datum einer Passwortänderung nicht aktualisiert

Im Hauptzweig (`main`) von Exponential ist das ab dem Commit `eeb5148414c8` korrigiert. Bis Ihr Exponential die Korrektur
enthält, bearbeiten Sie Inhalte mit Stichwort-Feldern nur auf einer Seite.

Versionen, die ihre Stichwörter verloren haben, können sie zurückbekommen. Führen Sie das einmal aus, direkt nach dem
Wechsel zu einem Exponential mit der Korrektur und bevor Redakteure dort Stichwörter entfernen. Ein Feld, das in Exponential
absichtlich geleert wurde, sieht in der Datenbank genauso aus und bekäme seine Stichwörter ebenfalls zurück.

1. `php bin/console exponential:database:repair-keywords` listet die Versionen auf und ändert nichts.
2. Sichern Sie die Datenbank.
3. `php bin/console exponential:database:repair-keywords --apply` verknüpft die Stichwörter der vorherigen Version mit ihnen.
   Der Befehl leert auch den Inhalts-Cache der Plattform, die ersten Seiten danach brauchen deshalb länger.
4. Mit `php bin/console exponential:reindex` werden die Inhalte wieder über diese Stichwörter gefunden.

Versionen, die nach dem Verlust in der Plattform ohne Stichwörter gespeichert wurden, werden nur aufgelistet. Prüfen Sie sie
und geben Sie fehlende Stichwörter wieder ein. Der Befehl ist nicht für MongoDB.

Gesehen wurde es auf PostgreSQL, MySQL 8.4, MariaDB 11.4, SQL Server 2022 und Oracle AI Database 26ai Free. Die
Korrektur lief in den Tests auf MySQL, PostgreSQL und MongoDB, nicht auf MariaDB, SQL Server und Oracle.

## Was keine Entsprechung hat

`exponential:settings:show` listet es auf: Host-Zuordnung über einen Teil des Namens (`HostMatchMethod` anders als `strict`)
oder mit einem Port, `host_uri` mit mehr als einem Pfadelement, ein `PathPrefix` ohne Wurzel des Baums und Bildvarianten mit
Filtern, die die Plattform nicht hat, oder die eine andere Variante mit einem solchen Filter verwenden.

## Linien 5 und 4.6

**Linie 5** hat diese Funktion nicht. Verwenden Sie Linie 5 nicht auf einer Datenbank von Exponential, siehe
[Datenbanken](databases.md#eine-datenbank-mit-exponential-nur-mit-der-richtigen-version).

**Linie 4.6** hat sie ab 4.6.33.5. Unterschiede zu Linie 6:

- `ibexa.shared_database.names` gibt es nicht, und es ist nicht nötig: Linie 4.6 verwendet selbst die Tabellennamen von
  Exponential. Auch einen Dienst, der die Namen für eine Verbindung einschaltet, gibt es nicht.
- Lassen Sie auf PostgreSQL die Cluster-Tabelle `ezdfsfile` von Exponential anlegen, und zwar vor
  `exponential:database:adopt`, wenn sie in derselben Datenbank liegt. In der Tabelle, die die Plattform anlegt, ist
  `expired` ein boolescher Wert, den Exponential nicht schreiben kann.
- Inhaltssprachen ab der 63. werden nicht unterstützt. Ab 4.6.33.8 hält das Speichern von Inhalten auf einer solchen
  Datenbank an, mit `Nothing was saved. This website uses more than 62 languages, ...`. Ältere Versionen haben diese Prüfung
  nicht. Machen Sie die Änderungen in Exponential.
