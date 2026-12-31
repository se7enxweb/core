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
 *       "phpunit -c phpunit-integration-legacy.xml --list-tests", and the skipped tests with the allowed ones
 *   php .github/scripts/long-suite.php skipped <junit.xml>...
 *       fails when a test was skipped that skipped-tests.txt does not name
 */

const SUITE = 'phpunit-integration-legacy';

/** Files below tests/integration. The first part holds the tests that depend on one another. */
const PARTS = [
    '~^Core/Repository/((Content|ContentType|Language|Location|ObjectState|Role|Trash|User)Service(Authorization)?|LanguageServiceMaximumSupportedLanguages|SearchService(Authorization|Location)?|NonRedundantFieldSet)Test\.php$~',
    '~^Core/Repository/(Search(Service|EngineIndexing)[A-Za-z]*Test\.php$|Filtering/)~',
    '~^Core/Repository/(FieldType/[A-I]|Regression/)~',
    '~^Core/Repository/FieldType/~',
];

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
                '~@depends\s+(?:!?(?:clone|shallowClone)\s+)?\\\\?(?:\w+\\\\)*(\w+)::~',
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
 * PHPUnit writes a test that depends on a skipped one without its class and its file, only the name has them.
 */
function getClass(DOMElement $test): string
{
    $class = $test->getAttribute('class') ?: (string)strstr($test->getAttribute('name'), '::', true);
    if ($class === '') {
        fail('A test has no class: ' . $test->getAttribute('name'));
    }

    return $class;
}

/**
 * The file below tests/integration that declares the method. PHPUnit 9 names the one of the class that inherits it.
 */
function getDeclaringFile(
    string $class,
    string $method
): string {
    $namespace = 'Ibexa\\Tests\\Integration\\';
    $parent = $class;
    while (str_starts_with($parent, $namespace)) {
        $file = strtr(substr($parent, strlen($namespace)), '\\', '/') . '.php';
        $code = (string)file_get_contents('tests/integration/' . $file);
        if (preg_match('~\bfunction ' . preg_quote($method, '~') . '\(~', $code) === 1) {
            return $file;
        }
        if (preg_match('~^(?:abstract |final )*class \w+ extends (\w+)~m', $code, $matches) !== 1) {
            break;
        }
        $name = $matches[1];
        $parent = preg_match('~^use ([\w\\\\]+\\\\' . $name . '|[\w\\\\]+ as ' . $name . ');~m', $code, $matches) === 1
            ? explode(' as ', $matches[1])[0]
            : substr($parent, 0, (int)strrpos($parent, '\\') + 1) . $name;
    }

    return strtr(substr($class, strlen($namespace)), '\\', '/') . '.php';
}

/**
 * A skipped test looks like a passed one in the number of tests.
 *
 * @param list<string> $reports
 */
function checkSkipped(array $reports): void
{
    $allowed = [];
    foreach (file(__DIR__ . '/skipped-tests.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if ($line[0] !== '#') {
            [$number, $name] = explode(' ', $line, 2);
            $allowed[$name] = (int)$number;
        }
    }

    $skipped = [];
    foreach ($reports as $report) {
        $document = new DOMDocument();
        if (!$document->load($report)) {
            fail("Cannot read $report");
        }
        foreach ($document->getElementsByTagName('skipped') as $element) {
            $test = $element->parentNode;
            if (!$test instanceof DOMElement) {
                continue;
            }
            $class = getClass($test);
            $method = explode(' with ', $test->getAttribute('name'))[0];
            if (str_starts_with($method, $class . '::')) {
                $method = substr($method, strlen($class) + 2);
            }
            $name = getDeclaringFile($class, $method) . '::' . $method;
            $skipped[$name] = ($skipped[$name] ?? 0) + 1;
        }
    }

    $isWrong = false;
    foreach ($skipped as $name => $number) {
        if ($number > ($allowed[$name] ?? 0)) {
            fwrite(STDERR, sprintf('Skipped %d times, %d allowed: %s', $number, $allowed[$name] ?? 0, $name) . PHP_EOL);
            $isWrong = true;
        }
    }
    echo array_sum($skipped), ' skipped tests', PHP_EOL;
    if ($isWrong) {
        exit(1);
    }
}

/**
 * @param list<string> $reports
 */
function check(
    string $list,
    array $reports
): void {
    if (count($reports) !== count(PARTS) + 1) {
        fail(sprintf('%d results instead of %d', count($reports), count(PARTS) + 1));
    }

    $expected = preg_match_all('~^ - ~m', (string)file_get_contents($list));
    $total = 0;
    $partByClass = [];
    foreach ($reports as $report) {
        $document = new DOMDocument();
        if (!$document->load($report)) {
            fail("Cannot read $report");
        }
        $tests = $document->getElementsByTagName('testcase');
        foreach ($tests as $test) {
            $class = getClass($test);
            if (($partByClass[$class] ??= $report) !== $report) {
                fail("$class is in $partByClass[$class] and in $report");
            }
        }
        $total += $tests->length;
        echo "$report: $tests->length tests", PHP_EOL;
    }

    echo "Together $total tests. The undivided suite has $expected.", PHP_EOL;
    if ($total === 0 || $total !== $expected) {
        fail('The parts are not the whole suite');
    }
    checkSkipped($reports);
}

match ($argv[1] ?? '') {
    'split' => splitSuite(),
    'check' => check($argv[2] ?? '', array_slice($argv, 3)),
    'skipped' => checkSkipped(array_slice($argv, 2)),
    default => fail('Usage: long-suite.php split | check <list> <junit.xml>... | skipped <junit.xml>...'),
};
