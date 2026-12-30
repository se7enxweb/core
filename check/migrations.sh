# migrate, up-to-date and diff on a new database with both versions; then by hand, one migration in each SQL file, with b
R=$PWD; T=$R/tool/check; P=ibexa:doctrine:migrations; export IBEXA_TEST_SCHEMA_BUILDER_EVENT_ENABLED=0; bad=0
c(){ (cd $R/$S; TMPDIR=$R/tmp-$S php -d variables_order=EGPCS -d memory_limit=-1 $T/console.php $P:"$@" --no-ansi -n 2>&1); }
db(){ bash $T/db.sh new $1; export DATABASE_URL="$(bash $T/db.sh url $1)"; export DATABASE=$DATABASE_URL; }
for S in a b; do mkdir -p $R/tmp-$S; db plain_$S; c migrate > out/migrate-$S.txt; echo "$S: migrate exit=$?"; tail -4 out/migrate-$S.txt; c up-to-date; echo "$S: up-to-date exit=$?"
 touch mark; c diff > out/diff-$S.txt; echo "$S: diff exit=$?"; f=$(find $S tmp-$S -newer mark -name 'Version*.php' -not -path '*/vendor/*' | head -1); [ -z "$f" ] || { grep -o 'addSql(.*' $f > out/diff-sql-$S.txt; mv $f out/generated-$S.txt; }; head -c 1500 out/diff-$S.txt; cat out/diff-sql-$S.txt 2>/dev/null
 php $T/dump.php plain_$S > out/dump-$S.txt; grep -c '^S' out/dump-$S.txt; done
diff out/dump-a.txt out/dump-b.txt && echo "PASS same schema and content after migrate" || { echo "DIFFERENT after migrate"; bad=1; }
touch out/diff-sql-a.txt out/diff-sql-b.txt; diff out/diff-sql-a.txt out/diff-sql-b.txt && echo "PASS diff finds the same: $(wc -l < out/diff-sql-b.txt) statements" || { echo "DIFFERENT result of diff"; bad=1; }
S=b; db byhand; F=$R/out/next.sql; mkdir -p out/files
for i in $(seq 40); do c up-to-date > /dev/null && break; [ ! -e $F ] || mv $F out/files/$i.sql; c migrate next --dry-run --write-sql=$F > out/next.log || { cat out/next.log; bad=1; break; }; v=$(sed -n 's/^-- Version //p' $F 2>/dev/null)
 if [ -n "$v" ]; then bash $T/db.sh file byhand $F || { echo "FAIL the file of $v does not run"; bad=1; break; }; c version --add "$v" > out/next.log || { cat out/next.log; bad=1; break; }; echo "file: $v"; else c migrate next > out/next.log || { cat out/next.log; bad=1; break; }; echo "nothing to do, recorded with migrate next"; fi; done
c up-to-date; php $T/dump.php byhand > out/dump-byhand.txt
diff out/dump-b.txt out/dump-byhand.txt && echo "PASS by hand, one migration in each file: same schema and content" || { echo "DIFFERENT by hand"; bad=1; }
# one SQL file for all migrations on an empty database, then "migrate"
for S in a b; do db whole_$S; mkdir -p out/whole-$S; c migrate --dry-run --write-sql=$R/out/whole-$S/all.sql > out/whole-$S/dry-run.txt; echo "$S whole file: written exit=$?"; f=$(find out/whole-$S -name '*.sql*' | head -1)
 [ -n "$f" ] || { echo "  no file"; tail -5 out/whole-$S/dry-run.txt; continue; }; bash $T/db.sh file whole_$S $R/$f > out/whole-$S/run.txt 2>&1 && echo "  the file runs" || { echo "  the file does not run"; tail -3 out/whole-$S/run.txt | cut -c1-300; }
 c version --add --all > out/whole-$S/add.txt; echo "  version --add --all exit=$?"; c migrate > out/whole-$S/migrate.txt; echo "  migrate exit=$?"; php $T/dump.php whole_$S > out/dump-whole-$S.txt
 echo "  rows after migrate: $(grep -E '^D (ibexa_content|ezcontentobject) ' out/dump-$S.txt), with one file: $(grep -E '^D (ibexa_content|ezcontentobject) ' out/dump-whole-$S.txt)"; diff out/dump-$S.txt out/dump-whole-$S.txt > out/whole-$S/diff.txt && echo "  the same as after migrate" || echo "  $(grep -c '^[<>]' out/whole-$S/diff.txt) lines differ from migrate"; done
exit $bad
