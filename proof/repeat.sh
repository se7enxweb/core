#!/usr/bin/env bash
# The user without further privileges, as in exponential-ci.yaml
export DATABASE_URL="${DATABASE_URL/root:test/mysql:mysql}" DATABASE="${DATABASE/root:test/mysql:mysql}"
dir=tests/integration/Core/Repository/Parallel
run() { vendor/bin/phpunit -c phpunit-integration-legacy.xml --filter 'Parallel.ContentServiceTest' > out.txt 2>&1; code=$?; grep -qE '^(OK \(1 test|Tests: 1, Assertions: [1-9])' out.txt || code=1; ! grep -q 'Skipped: ' out.txt || code=1; return $code; }
series() {
    local ok=0 bad=0
    for i in $(seq "$2"); do if run; then ok=$((ok+1)); else bad=$((bad+1)); [ $bad -le 2 ] && tail -25 out.txt; fi; done
    echo "RESULT $1: $ok passed, $bad failed"
    result=$bad
}
late() { python3 - "$dir/ContentServiceTest.php" <<'PY'
import sys
p = sys.argv[1]; s = open(p).read()
for a in ('$contentService->publishVersion($version2->versionInfo);', '$contentService->publishVersion($version->versionInfo);'):
    if a in s:
        d = 'sleep(3);' if '$version2' in a else 'sleep($version->versionInfo->versionNo === 3 ? 3 : 0);'
        s = s.replace(a, d + ' ' + a)
open(p, 'w').write(s)
PY
grep -c 'sleep(' $dir/ContentServiceTest.php; }
fail=0
series 'new test' 25; [ "$result" = 0 ] || fail=1
late; series 'new test, second process 3 seconds late' 25; [ "$result" = 0 ] || fail=1
cp proof/OldContentServiceTest.php.txt $dir/ContentServiceTest.php; cp proof/OldBaseParallelTestCase.php.txt $dir/BaseParallelTestCase.php
late; series 'old test, second process 3 seconds late (has to fail)' 3; [ "$result" = 3 ] || fail=1
exit $fail
