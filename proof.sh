#!/usr/bin/env bash
# Runs the new tests without the fixes, with the first one and with both, and compares each result with the expected one.
failed=0
run() { # <expected: pass|fail> <name> <command...>
    local expected=$1 name=$2 result=pass
    shift 2
    echo "::group::$name"
    "$@" || result=fail
    echo "::endgroup::"
    if [ "$result" = "$expected" ]; then echo "AS EXPECTED  $name: $result"; else echo "UNEXPECTED   $name: $result, expected $expected"; failed=1; fi
}
round() { # <name> <written again> <PostgreSQL>
    run "$2" "$1, file written again (SQLite)" vendor/bin/phpunit -c phpunit.xml --testdox --filter LegacyDFSClusterDatabaseTest
    run pass "$1, table of Exponential (SQLite)" vendor/bin/phpunit -c phpunit-integration.xml --testdox --filter ClusterTableTest
    run "$3" "$1, table of Exponential (PostgreSQL)" env DATABASE_URL="$PG" vendor/bin/phpunit -c phpunit-integration.xml --testdox --filter ClusterTableTest
}
git apply --index .check/5.0-tests.patch || exit 1
round 'without the fixes' fail fail
git apply --index .check/5.0-fix1.patch || exit 1
round 'with the first fix' pass fail
git apply --index .check/5.0-fix2.patch || exit 1
round 'with both fixes' pass pass
exit $failed
