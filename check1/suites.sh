R=$PWD; T=$R/tool/check; bad=0
if [ $REPO = user ]; then L="phpunit.xml:0"; [ $DB = sqlite ] && L="$L phpunit.xml:1"; else L="phpunit-integration-legacy.xml:0 phpunit-integration.xml:0"; [ $DB = sqlite ] && L="phpunit.xml:0 $L phpunit-integration-legacy.xml:1 phpunit-integration.xml:1"; fi
for x in $L; do c=${x%:*}; e=${x#*:}; n=${c%.xml}-$e; echo "== $c, by $([ $e = 0 ] && echo migrations || echo event)"
 for S in a b; do D=$R/suite-tmp/$S; mkdir -p $D; bash $T/db.sh new testdb; U="$(bash $T/db.sh url testdb)"
  (cd $S; if [ $DB != sqlite ]; then export DATABASE_URL="$U" DATABASE="$U"; fi; TMPDIR=$D IBEXA_TEST_SCHEMA_BUILDER_EVENT_ENABLED=$e timeout 3000 php -d variables_order=EGPCS -d memory_limit=-1 vendor/bin/phpunit -c $c --colors=never --log-junit $R/out/$n-$S.xml > $R/out/$n-$S.txt 2>&1; echo "$S exit=$? $(grep -aE '^(OK|Tests:)' $R/out/$n-$S.txt | tail -1)"); done
 php $T/junit.php out/$n-a.xml out/$n-b.xml || { bad=1; tail -c 1500 out/$n-b.txt; }; done
exit $bad
