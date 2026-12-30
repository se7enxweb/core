BAD=0; T=/tmp/table; : > $T; BASE=dc7a574bc44d781b90d8699dbc2a2ebc950916b5
U=tests/bundle/RepositoryInstaller/Command/InstallPlatformCommandTest.php
I=tests/integration/RepositoryInstaller/Installer/RepeatedLegacySchemaImportTest.php
# t <without|with> <name> <expected text without the change> <phpunit arguments...>
t(){ local w=$1 n=$2 e=$3 o c r=ok; shift 3; o=/tmp/$w-$n.txt; export TMPDIR=/tmp/k-$w-$n; mkdir -p $TMPDIR; vendor/bin/phpunit "$@" > $o 2>&1; c=$?
if [ $w = without ]; then { [ $c != 0 ] && grep -qE "$e" $o; } || r=BAD; else { [ $c = 0 ] && grep -q '^OK' $o; } || r=BAD; fi
[ $r = ok ] || BAD=1; printf '%-4s %-8s %-10s exit %s  %s\n' $r $w $n $c "$(grep -E '^(OK|Tests:)' $o | tail -1)" >> $T; echo "::group::$w $n"; tail -60 $o; echo "::endgroup::"; }
all(){ unset DATABASE_URL DATABASE; t $1 text 'keeps them|deletes them' -c phpunit.xml $U
t $1 sqlite 'already exists' -c phpunit-integration-legacy.xml $I
export DATABASE_URL="mysql://root:mysql@127.0.0.1:3306/testdb?serverVersion=8.4.0" DATABASE="mysql://root:mysql@127.0.0.1:3306/testdb?serverVersion=8.4.0"; t $1 mysql 'Duplicate key name' -c phpunit-integration-legacy.xml $I
export DATABASE_URL="mysql://root:mysql@127.0.0.1:3307/testdb?serverVersion=11.4.8-MariaDB" DATABASE="mysql://root:mysql@127.0.0.1:3307/testdb?serverVersion=11.4.8-MariaDB"; t $1 mariadb 'Duplicate key name' -c phpunit-integration-legacy.xml $I
export DATABASE_URL="pgsql://postgres:postgres@localhost:5432/testdb?serverVersion=16" DATABASE="pgsql://postgres:postgres@localhost:5432/testdb"; t $1 pgsql 'already exists' -c phpunit-integration-legacy.xml $I; }
all with
git checkout -q $BASE -- src/bundle/RepositoryInstaller || exit 1; git diff --stat HEAD -- src | cat
all without
echo SUMMARY; cat $T; exit $BAD
