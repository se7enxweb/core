# one distribution: a = present release from the lock file, b = the replacement. T26, T23, T25
R=$PWD; T=$R/tool/check; bad=0; mkdir -p out; export COMPOSER_PROCESS_TIMEOUT=2400 COMPOSER_MEMORY_LIMIT=-1 COMPOSER_NO_INTERACTION=1
P=ibexa:doctrine:migrations; N=se7enxweb/doctrine-migrations
say(){ echo "$*"; }; bad(){ echo "DIFFERENT $*"; bad=1; }
con(){ (cd $R/$S; php -d memory_limit=-1 bin/console "$@" --no-ansi -n 2>&1); }
setdb(){ DB=$1; export DB; case $1 in sqlite) :;; mysql) URL='mysql://root:root@127.0.0.1:3306/%s?serverVersion=8.4.0&charset=utf8mb4';; mariadb) URL="mysql://root:root@127.0.0.1:3306/%s?serverVersion=$([ $LINE = 4.6 ] && echo mariadb-11.4.0 || echo 11.4.0-MariaDB)&charset=utf8mb4";; postgres) URL='postgresql://postgres:postgres@127.0.0.1:5432/%s?serverVersion=16&charset=utf8';; esac; export URL; }
addr(){ if [ $DB = sqlite ]; then echo "sqlite:////tmp/$1.db"; else printf "$URL\n" $1; fi; }
use(){ bash $T/db.sh new $1; [ $DB != sqlite ] || touch /tmp/$1.db; export DATABASE_URL="$(addr $1)"; }
schema(){ grep -E '^[SIC] ' $1; }
# --- T26
setdb sqlite; use first; export SECOND_URL="$DATABASE_URL"
(cd site && composer install --no-scripts --no-progress > $R/out/install.txt 2>&1) || { tail -30 out/install.txt; say "FAIL install from the lock file"; exit 1; }
grep -A1 "\"name\": \".*/doctrine-migrations\"" site/composer.lock; grep -q IbexaDoctrineMigrationsBundle site/config/bundles.php && REG=1 || REG=0; say "bundle registered: $REG"
cp -a site a; cp -a site b
(cd a; composer run-script post-install-cmd > $R/out/scripts-a.txt 2>&1); say "a: scripts of the site exit=$?"; tail -3 out/scripts-a.txt | cut -c1-200
NAME=$(grep -oE '"name": "[a-z0-9]+/doctrine-migrations"' site/composer.lock | cut -d'"' -f4)
(cd b; composer config repositories.replacement "{\"type\":\"path\",\"url\":\"$R/package-b\",\"options\":{\"symlink\":false,\"versions\":{\"$N\":\"$VERSION\"}}}"; composer update $NAME --no-progress > $R/out/update-b.txt 2>&1); say "b: composer update $NAME exit=$?"; grep -E "^  - |Upgrading|Installing|Problem|requires|blocked" out/update-b.txt | sort -u | head -20; tail -3 out/update-b.txt | cut -c1-200
l(){ php -r 'foreach(["packages","packages-dev"] as $k) foreach(json_decode(file_get_contents($argv[1]),true)[$k] as $p) echo $p["name"]," ",$p["version"],"\n";' $1/composer.lock | sort; }
say "changed packages:"; diff <(l a) <(l b)
diff a/config/bundles.php b/config/bundles.php && diff site/config/bundles.php b/config/bundles.php && say "PASS bundles.php is unchanged" || bad "bundles.php"
say "changed files besides composer.*:"; diff <(git -C a status --porcelain) <(git -C b status --porcelain); (cd b; diff -rq config ../site/config); diff -q b/symfony.lock site/symfony.lock
[ -d b/vendor/$N/src ] && diff -rq package-b/src b/vendor/$N/src && say "PASS b has the replacement"
for S in a b; do con about > out/about-$S.txt; say "$S: container exit=$?"; con list ibexa:doctrine | grep -c 'ibexa:doctrine:migrations' ; done
site_install(){ # side, name of the database, type
 S=$1; use $2; con exponential:install $3 > out/install-$2-$DB.txt; e=$?; [ $e = 0 ] || { con ibexa:install $3 > out/install-$2-$DB.txt; e=$?; }; [ $e = 0 ] || { tail -8 out/install-$2-$DB.txt | cut -c1-300; }; php $T/dump.php $2 > out/dump-$2-$DB.txt; return $e; }
both(){ # label, type
 site_install a $1_a $2; ea=$?; site_install b $1_b $2; eb=$?; say "$DB $1 $2: a exit=$ea, b exit=$eb, tables $(grep -c '^D' out/dump-$1_a-$DB.txt) and $(grep -c '^D' out/dump-$1_b-$DB.txt)"
 [ $ea = $eb ] || bad "$DB $1 exit"; diff <(schema out/dump-$1_a-$DB.txt) <(schema out/dump-$1_b-$DB.txt) > out/schema-$1-$DB.txt && say "PASS $DB $1 $2: same schema" || { bad "$DB $1 schema"; head -10 out/schema-$1-$DB.txt; }
 diff <(grep '^D' out/dump-$1_a-$DB.txt) <(grep '^D' out/dump-$1_b-$DB.txt) > out/data-$1-$DB.txt && say "PASS $DB $1 $2: same content" || { say "content differs in:"; head -10 out/data-$1-$DB.txt; }; }
for d in $DBS; do setdb $d; case $d in mysql) bash $T/db.sh start mysql:8.4 >/dev/null;; mariadb) bash $T/db.sh start mariadb:11.4 >/dev/null;; postgres) bash $T/db.sh start postgres:16 >/dev/null;; esac
 say "=== $d, as delivered"; both plain exponential-oss
 for S in a b; do export DATABASE_URL="$(addr plain_$S)"; [ $REG = 0 ] || { con $P:up-to-date; say "$S up-to-date exit=$?"; con $P:migrate | tail -4; say "$S migrate exit=${PIPESTATUS[0]}"; con $P:up-to-date > /dev/null; say "$S up-to-date after migrate exit=$?"; php $T/dump.php plain_$S > out/dump-after_$S-$d.txt; }; done
 [ $REG = 0 ] || { diff out/dump-after_a-$d.txt out/dump-after_b-$d.txt > out/after-$d.txt && say "PASS $d migrate on the installed site: same" || { bad "$d after migrate"; head out/after-$d.txt; }; }
 [ $d != sqlite ] || both media exponential-media
 if [ $d = sqlite ]; then for S in a b; do export DATABASE_URL="$(addr plain_$S)"; (cd $S; php -d memory_limit=-1 -S 127.0.0.1:80$([ $S = a ] && echo 81 || echo 82) -t public > $R/out/server-$S.txt 2>&1 & echo $! > $R/pid-$S); sleep 3
  for u in / /admin/login /api/ibexa/v2/ /site/api/ibexa/v2/; do c=$(curl -s -m 180 -o out/page-$S.html -w '%{http_code} %{size_download}' http://127.0.0.1:80$([ $S = a ] && echo 81 || echo 82)$u); say "$S answers $u: $c $(grep -oiE '<title>[^<]*' out/page-$S.html | head -1 | cut -c1-160)"; done; kill $(cat pid-$S); done; fi
 [ $d = sqlite ] || [ "$d" = "${DBS##* }" ] || :
 # --- T23 with the setting, T25
 if [ $FULL = 1 ]; then for S in a b; do cp $S/config/bundles.php out/bundles-$S.php; [ $REG = 1 ] || php -r '$f=$argv[1]; $s=file_get_contents($f); file_put_contents($f,substr_replace($s,"    Ibexa\\Bundle\\DoctrineMigrations\\IbexaDoctrineMigrationsBundle::class => [\"all\" => true],\n",strrpos($s,"];"),0));' $S/config/bundles.php
   { [ $LINE = 6 ] || printf 'ibexa:\n    installer:\n        doctrine_migrations: true\n'; } > $S/config/packages/zz_check.yaml; con cache:clear > out/cc-$S.txt; say "$S: container with the bundle and the setting exit=$?"; [ -s out/cc-$S.txt ] && tail -4 out/cc-$S.txt | cut -c1-300; done
  say "=== $d, installed by migrations"; both set exponential-oss
  for S in a b; do export DATABASE_URL="$(addr set_$S)"; con $P:up-to-date; say "$S up-to-date after the install exit=$?"; done
  say "schema by the classic installer against by migrations: $(diff <(schema out/dump-plain_b-$d.txt) <(schema out/dump-set_b-$d.txt) | grep -c '^[<>]') lines"
  say "=== $d, two repositories"
  for S in a b; do cat > $S/config/packages/zz_second.yaml <<'Y'
doctrine:
    dbal:
        default_connection: default
        connections:
            second:
                url: '%env(resolve:SECOND_URL)%'
ibexa:
    repositories:
        second:
            storage:
                engine: legacy
                connection: second
            search:
                engine: legacy
                connection: second
    siteaccess:
        list: [second_sa]
        groups:
            second_group: [second_sa]
    system:
        second_group:
            repository: second
            languages: [eng-GB]
Y
   use one_$S; bash $T/db.sh new two_$S; [ $d != sqlite ] || touch /tmp/two_$S.db; export SECOND_URL="$(addr two_$S)"; con cache:clear > out/cc2-$S.txt; say "$S container with two repositories exit=$?"
   con $P:migrate --siteaccess=second_sa > out/two-$S-$d.txt; say "$S migrate --siteaccess=second_sa exit=$?"; tail -3 out/two-$S-$d.txt
   php $T/dump.php one_$S > out/one-1-$S-$d.txt; php $T/dump.php two_$S > out/two-1-$S-$d.txt; say "$S tables: first $(grep -c '^D' out/one-1-$S-$d.txt), second $(grep -c '^D' out/two-1-$S-$d.txt)"; schema out/one-1-$S-$d.txt | cut -c1-200 | head -5
   con $P:up-to-date --siteaccess=second_sa > /dev/null; say "$S up-to-date second exit=$?"; con $P:up-to-date > /dev/null; say "$S up-to-date first exit=$?"
   con $P:migrate > out/one-$S-$d.txt; say "$S migrate exit=$?"; php $T/dump.php one_$S > out/one-2-$S-$d.txt; php $T/dump.php two_$S > out/two-2-$S-$d.txt; say "$S tables: first $(grep -c '^D' out/one-2-$S-$d.txt), second $(grep -c '^D' out/two-2-$S-$d.txt)"
   diff out/two-1-$S-$d.txt out/two-2-$S-$d.txt > /dev/null && say "PASS $S the second database did not change"; diff out/one-2-$S-$d.txt out/two-2-$S-$d.txt > /dev/null && say "PASS $S both databases are the same at the end"; done
  for f in one-1 two-1 one-2 two-2; do diff out/$f-a-$d.txt out/$f-b-$d.txt > /dev/null || bad "$d two repositories: $f"; done
  for S in a b; do mv $S/config/packages/zz_second.yaml out/second-$S.yaml; mv $S/config/packages/zz_check.yaml out/check-$S.yaml; cp out/bundles-$S.php $S/config/bundles.php; con cache:clear > /dev/null; done; fi
 [ $d = sqlite ] || docker rm -f db > /dev/null; done
exit $bad
