R=$PWD; T=$R/tool/check; bad=0
for c in $(cd a; ls phpunit*.xml phpunit*.xml.dist 2>/dev/null | grep -vE 'solr|baseline'); do case $c in *integration*) E="0 1";; *) E=0;; esac; for e in $E; do n=${c%%.xml*}-$e; echo "== $c, IBEXA_TEST_SCHEMA_BUILDER_EVENT_ENABLED=$e"
 for S in a b; do D=$R/suite-tmp/$S; mkdir -p $D
  (cd $S; TMPDIR=$D IBEXA_TEST_SCHEMA_BUILDER_EVENT_ENABLED=$e timeout 3000 php -d variables_order=EGPCS -d memory_limit=-1 vendor/bin/phpunit -c $c --colors=never --log-junit $R/out/$n-$S.xml > $R/out/$n-$S.txt 2>&1; echo "$S exit=$? $(grep -aE '^(OK|Tests:|No tests)' $R/out/$n-$S.txt | tail -1)"); done
 php $T/junit.php out/$n-a.xml out/$n-b.xml || { bad=1; tail -c 1500 out/$n-b.txt; }; done; done
exit $bad
