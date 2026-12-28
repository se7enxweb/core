#!/usr/bin/env python3
"""Compares the tests of two runs by name: which were skipped or missing in one of them only, and why.

compare_skipped_tests.py <directory of the SQL run> <directory of the MongoDB run>
Each directory holds <suite>.xml (JUnit) and <suite>.log (output with --display-skipped).
Fails when a test that ran on SQL was skipped or missing on MongoDB and its reason is not a known one.
"""
import collections
import pathlib
import re
import sys
import xml.etree.ElementTree as ElementTree

# Part of the reason => why the test cannot run on MongoDB
KNOWN_REASONS = {
    'The sort clause is written with Doctrine':
        'MongoDB refuses such a clause with a message, testDoctrineSortClauseIsRefusedOnMongoDb checks it',
}


def read(directory, suite):
    ran, skipped = set(), set()
    for case in ElementTree.parse(directory / f'{suite}.xml').iter('testcase'):
        name = f"{case.get('class')}::{case.get('name')}"
        (skipped if case.find('skipped') is not None else ran).add(name)
    reasons, lines = {}, (directory / f'{suite}.log').read_text(errors='replace').split('\n')
    for i, line in enumerate(lines):
        match = re.match(r'^\d+\) (\S+::.*)$', line)
        if match:
            reasons.setdefault(match[1].strip(), lines[i + 1].strip() if i + 1 < len(lines) else '')
    return ran, skipped, reasons


def main():
    sql, mongodb = map(pathlib.Path, sys.argv[1:3])
    failed = False
    for log in sorted(sql.glob('*.xml')):
        suite = log.stem
        if not (mongodb / log.name).is_file():
            print(f'::error::{suite}: no result of MongoDB')
            failed = True
            continue
        sql_ran, sql_skipped, _ = read(sql, suite)
        ran, skipped, reasons = read(mongodb, suite)
        print(f'== {suite}: SQL ran {len(sql_ran)}, skipped {len(sql_skipped)};'
              f' MongoDB ran {len(ran)}, skipped {len(skipped)}; skipped on both {len(skipped & sql_skipped)}')
        groups = collections.defaultdict(list)
        for name in sorted(sql_ran - ran):
            reason = reasons.get(name, 'skipped, no reason found') if name in skipped else 'not in the run'
            groups[reason].append(name)
        for reason, names in sorted(groups.items(), key=lambda group: -len(group[1])):
            known = next((why for part, why in KNOWN_REASONS.items() if part in reason), None)
            failed = failed or known is None
            print(f'-- ran on SQL only: {len(names)}: {reason}' + (f' (known: {known})' if known else ''))
            print('\n'.join('   ' + name for name in names))
        only_mongodb = sorted(ran - sql_ran)
        print(f'-- ran on MongoDB only: {len(only_mongodb)}')
        print('\n'.join('   ' + name for name in only_mongodb))
    sys.exit(1 if failed else 0)


main()
