<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

/*
 * The long integration suite, phpunit-integration-legacy.xml, in parts that run side by side.
 *
 *   php .github/scripts/long-suite.php split
 *       writes phpunit-integration-legacy.part1.xml and so on. A new test file is in the last part
 *       unless one of the patterns below takes it.
 *   php .github/scripts/long-suite.php check <list> <junit.xml>...
 *       compares the results of all parts with the output of
 *       "phpunit -c phpunit-integration-legacy.xml --list-tests", and the number of skipped tests with SKIPPED
 *   long-suite.php skipped <suite> <junit.xml>   compares the number of skipped tests of another suite with SKIPPED
 *
 * LONG_SUITE=phpunit-integration-legacy-solr does the same with the suite for Solr.
 */

define('SUITE', getenv('LONG_SUITE') ?: 'phpunit-integration-legacy');

/** Files below tests/integration, about 11 to 16 minutes each on SQL Server, without the setup. */
const PARTS = [
    '~^Core/Repository/((Content|ContentType|Location|ObjectState|Role|Trash|User)Service(Authorization)?|NonRedundantFieldSet)Test\.php$~',
    '~^Core/Repository/(Search(Service|EngineIndexing)[A-Za-z]*Test\.php$|Filtering/)~',
    '~^Core/Repository/(FieldType/[A-I]|Regression/)~',
    '~^Core/Repository/FieldType/~',
];

/**
 * So many tests do not apply, most of them searches a field type cannot do. If a number grows, look at the new ones
 * before you change it: a skipped test proves nothing.
 */
const SKIPPED = [
    'phpunit-integration-legacy.xml' => 5262,
    // Searches in fields with several values, about 1,230, are skipped here too: the condition for them was made for the
    // search in the database and also applies to Solr. So they say nothing about Solr yet. Most of the others are searches in
    // binary files, media, images and addresses.
    'phpunit-integration-legacy-solr.xml' => 3250,
    'phpunit-integration-new-installation.xml' => 0,
    // One of them needs MySQL or MariaDB: only these refuse to compare texts with different collations
    'phpunit-integration.xml' => 27,
];

function checkSkipped(string $suite, int $skipped): void
{
    $known = SKIPPED[$suite] ?? fail("No number of skipped tests is known for $suite");
    echo "$skipped tests were skipped. Known are $known.", PHP_EOL;
    if ($skipped > $known) {
        fail('More tests were skipped than are known');
    }
}

function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

function getPart(string $path): int
{
    foreach (PARTS as $index => $pattern) {
        if (preg_match($pattern, $path) === 1) {
            return $index + 1;
        }
    }

    return count(PARTS) + 1;
}

/**
 * @return list<string> the files PHPUnit takes for this suite
 */
function getFiles(DOMElement $suite): array
{
    $excluded = [];
    foreach ($suite->getElementsByTagName('exclude') as $element) {
        $excluded[] = trim($element->textContent);
    }

    $files = [];
    foreach ($suite->getElementsByTagName('directory') as $element) {
        $directory = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(trim($element->textContent), FilesystemIterator::SKIP_DOTS)
        );
        foreach ($directory as $file) {
            $path = $file->getPathname();
            if (!str_ends_with($path, 'Test.php')) {
                continue;
            }
            foreach ($excluded as $start) {
                // as PHPUnit does it: an excluded path is the start of a path, not a whole name
                if (str_starts_with($path, $start)) {
                    continue 2;
                }
            }
            $files[] = $path;
        }
    }
    sort($files);

    return $files;
}

function splitSuite(): void
{
    $numberOfParts = count(PARTS) + 1;
    $partByClass = [];
    for ($part = 1; $part <= $numberOfParts; ++$part) {
        $document = new DOMDocument();
        if (!$document->load(SUITE . '.xml')) {
            fail('Cannot read ' . SUITE . '.xml');
        }

        $number = 0;
        foreach (iterator_to_array($document->getElementsByTagName('testsuite')) as $suite) {
            $files = array_filter(
                getFiles($suite),
                static fn (string $path): bool => getPart(substr($path, strlen('tests/integration/'))) === $part
            );
            while ($suite->firstChild !== null) {
                $suite->removeChild($suite->firstChild);
            }
            foreach ($files as $path) {
                $suite->appendChild($document->createElement('file', $path));
                $partByClass[basename($path, '.php')][$path] = $part;
            }
            if ($files === []) {
                $suite->parentNode?->removeChild($suite);
            }
            $number += count($files);
        }
        if ($number === 0) {
            fail("Part $part has no test");
        }

        $document->save(SUITE . ".part$part.xml");
        echo "Part $part: $number files", PHP_EOL;
    }

    // A test that depends on one of another part would be skipped
    $isBroken = false;
    foreach ($partByClass as $paths) {
        foreach ($paths as $path => $part) {
            preg_match_all(
                '~#\[Depends(?:External|OnClass)\w*\(\\\\?(?:\w+\\\\)*(\w+)::class~',
                (string)file_get_contents($path),
                $matches
            );
            foreach (array_unique($matches[1]) as $class) {
                if (isset($partByClass[$class]) && !in_array($part, $partByClass[$class], true)) {
                    fwrite(STDERR, "$path is in part $part and depends on $class in another one" . PHP_EOL);
                    $isBroken = true;
                }
            }
        }
    }
    if ($isBroken) {
        exit(1);
    }
}

/**
 * @param list<string> $reports
 */
function check(string $list, array $reports): void
{
    if (count($reports) !== count(PARTS) + 1) {
        fail(sprintf('%d results instead of %d', count($reports), count(PARTS) + 1));
    }

    $expected = preg_match_all('~^ - ~m', (string)file_get_contents($list));
    $total = 0;
    $skipped = 0;
    $partByClass = [];
    foreach ($reports as $report) {
        $document = new DOMDocument();
        if (!$document->load($report)) {
            fail("Cannot read $report");
        }
        $tests = $document->getElementsByTagName('testcase');
        foreach ($tests as $test) {
            $class = $test->getAttribute('class');
            if (($partByClass[$class] ??= $report) !== $report) {
                fail("$class is in $partByClass[$class] and in $report");
            }
        }
        $total += $tests->length;
        $skipped += $document->getElementsByTagName('skipped')->length;
        echo "$report: $tests->length tests", PHP_EOL;
    }

    echo "Together $total tests. The undivided suite has $expected.", PHP_EOL;
    if ($total === 0 || $total !== $expected) {
        fail('The parts are not the whole suite');
    }

    checkSkipped(SUITE . '.xml', $skipped);
}

function countSkipped(string $report): int
{
    $document = new DOMDocument();
    if (!$document->load($report)) {
        fail("Cannot read $report");
    }

    return $document->getElementsByTagName('skipped')->length;
}

match ($argv[1] ?? '') {
    'split' => splitSuite(),
    'check' => check($argv[2] ?? '', array_slice($argv, 3)),
    'skipped' => checkSkipped($argv[2] ?? '', countSkipped($argv[3] ?? '')),
    default => fail('Usage: long-suite.php split | check <list> <junit.xml>... | skipped <suite> <junit.xml>'),
};
