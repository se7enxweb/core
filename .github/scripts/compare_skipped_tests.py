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

# Class, or class::method => (why it cannot run on MongoDB, the test that proves the same behavior there)
TESTS = r'Ibexa\Tests\Integration\Core'
MONGODB = r'Ibexa\Tests\Core\Persistence\Legacy\MongoDb'
SCHEMA = r'Ibexa\Tests\DoctrineSchema'
SQL_ONLY = {
    TESTS + r'\Repository\Filtering\LegacyContentFilteringTest::testLegacyLocationSortClause': (
        'the sort clause is written with Doctrine, MongoDB refuses it with a message',
        [TESTS + r'\Repository\Filtering\LegacyContentFilteringTest::testDoctrineSortClauseIsRefusedOnMongoDb'],
    ),
    TESTS + r'\IO\ClusterTableTest': (
        'reads an SQL table as Exponential creates it',
        [MONGODB + r'\FileClusterTest::testFileThatExponentialDeletedIsGoneUntilItIsWrittenAgain'],
    ),
    TESTS + r'\Repository\Parallel\ContentServiceTest::testPublishMultipleVersions': (
        'waits for a row lock of SQL; MongoDB refuses at once',
        [TESTS + r'\Persistence\MongoDb\ParallelChangesTest::testAPublicationAtTheSameTimeIsRefusedAndTheDraftStays'],
    ),
    TESTS + r'\SchemaAlignmentTest': (
        'compares SQL tables with the SQL migrations; MongoDB has the collections of Exponential',
        [SCHEMA + r'\MongoDb\ExponentialSchemaTest', SCHEMA + r'\MongoDb\SchemaInstallerTest'],
    ),
    TESTS + r'\Doctrine\SchemaBuilderTablesSchemaListenerTest': (
        'Doctrine may not drop SQL tables it does not know; on MongoDB it gets no schema at all',
        [SCHEMA + r'\Database\MongoDb\MongoDbConnectionFactoryTest::testSqlIsRefusedAndTheCallerNamed'],
    ),
    TESTS + r'\Persistence\Legacy\UrlAliasGatewayTest': (
        'an address that exists already must not end the SQL transaction; MongoDB ends it, so publishing is repeated',
        [TESTS + r'\Persistence\MongoDb\ParallelChangesTest::testContentsWithTheSameNameGetTheirOwnAddress'],
    ),
    TESTS + r'\Persistence\Search\Content\IndexerGatewayTest': (
        'asks the SQL class; the one for MongoDB is compared with it call by call',
        [
            MONGODB + r'\MaintenanceTest::testListOfContentForTheIndex',
            MONGODB + r'\MaintenanceTest::testContentWithTwoLocationsIsListedOnce',
        ],
    ),
    TESTS + r'\Persistence\Legacy\Content\Gateway\DoctrineDatabaseTest': (
        'tests the row lock of SQL that gives every draft its own version number',
        [TESTS + r'\Persistence\MongoDb\ParallelChangesTest::testDraftsCreatedAtTheSameTimeGetTheirOwnVersion'],
    ),
    r'Ibexa\Tests\Integration\Installer\RepositoryInstaller\CoreInstallerTest': (
        'runs the SQL migrations of a new installation; MongoDB has an installer of its own',
        [MONGODB + r'\InstallerTest'],
    ),
}


def get_reason(name):
    test = name.split(' with data set')[0]
    return SQL_ONLY.get(test) or SQL_ONLY.get(test.split('::')[0])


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
    all_ran = set()
    for result in mongodb.glob('*.xml'):
        all_ran |= read(mongodb, result.stem)[0]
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
            print(f'-- ran on SQL only: {len(names)}: {reason}')
            for name in names:
                known = get_reason(name)
                failed = failed or known is None
                print('   ' + name)
                print('      ' + (f'{known[0]}. Proved by: {", ".join(known[1])}' if known else '::error::no reason known'))
                # A proof of the same run has to have run; the others are in the job "Tests on MongoDB"
                for proof in known[1] if known else []:
                    if proof.startswith(TESTS) and not any(test.startswith(proof) for test in all_ran):
                        print(f'::error::{proof} did not run on MongoDB')
                        failed = True
        only_mongodb = sorted(ran - sql_ran)
        print(f'-- ran on MongoDB only: {len(only_mongodb)}')
        print('\n'.join('   ' + name for name in only_mongodb))
    sys.exit(1 if failed else 0)


main()
