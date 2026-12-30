<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core;

use DOMDocument;
use DOMElement;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every test has to run somewhere: the suites are lists of folders, files and exclusions in phpunit*.xml,
 * and a file that is left out of all of them is not missed by any run.
 *
 * @coversNothing
 */
final class TestSuitesTest extends TestCase
{
    /**
     * Test files no suite runs, each with the reason.
     *
     * @var array<string, string>
     */
    private const WITHOUT_SUITE = [];

    private const ROOT = __DIR__ . '/../../';

    /** @var array<string>|null */
    private static $files;

    public function testEveryTestFileIsInASuite(): void
    {
        $missing = array_diff($this->getTestFiles(), $this->getFilesOfAllSuites());

        self::assertSame(array_keys(self::WITHOUT_SUITE), array_values($missing));
    }

    /**
     * PHPUnit leaves out every path that starts with the excluded one, so "Service" also excludes "ServiceTest.php".
     */
    public function testExclusionsLeaveOutOnlyWhatTheyName(): void
    {
        $tooMuch = [];
        foreach ($this->getSuites() as $suite) {
            foreach ($this->getPaths($suite, 'exclude') as $excluded) {
                self::assertFileExists(self::ROOT . $excluded);
                foreach ($this->getTestFiles() as $file) {
                    if (
                        $file !== $excluded
                        && strpos($file, $excluded) === 0
                        && strpos($file, $excluded . '/') !== 0
                    ) {
                        $tooMuch[] = $excluded . ' also excludes ' . $file;
                    }
                }
            }
        }

        self::assertSame([], $tooMuch);
    }

    /**
     * PHPUnit takes only files with this ending from a folder.
     */
    public function testFilesWithTestsAreNamedAsTests(): void
    {
        $wrong = [];
        foreach ($this->getFiles() as $file) {
            $code = (string)file_get_contents(self::ROOT . $file);
            if (
                substr($file, -8) !== 'Test.php'
                && preg_match('/^(?:final )?class \w+ extends \w*Test(?:Case)?\b/m', $code) === 1
                && preg_match('/^    public function test\w+\(/m', $code) === 1
            ) {
                $wrong[] = $file;
            }
        }

        self::assertSame([], $wrong);
    }

    /**
     * @return array<string>
     */
    private function getFilesOfAllSuites(): array
    {
        $files = [];
        foreach ($this->getSuites() as $suite) {
            $excluded = $this->getPaths($suite, 'exclude');
            foreach ($this->getPaths($suite, 'directory') as $directory) {
                foreach ($this->getTestFiles() as $file) {
                    if (strpos($file, $directory . '/') === 0 && !$this->startsWithOneOf($file, $excluded)) {
                        $files[] = $file;
                    }
                }
            }
            foreach ($this->getPaths($suite, 'file') as $file) {
                self::assertFileExists(self::ROOT . $file);
                $files[] = $file;
            }
        }

        return array_unique($files);
    }

    /**
     * @param array<string> $starts
     */
    private function startsWithOneOf(
        string $file,
        array $starts
    ): bool {
        foreach ($starts as $start) {
            if (strpos($file, $start) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<DOMElement>
     */
    private function getSuites(): array
    {
        $suites = [];
        foreach (glob(self::ROOT . 'phpunit*.xml') ?: [] as $configuration) {
            $document = new DOMDocument();
            self::assertTrue($document->load($configuration));
            foreach ($document->getElementsByTagName('testsuite') as $suite) {
                $suites[] = $suite;
            }
        }
        self::assertNotEmpty($suites);

        return $suites;
    }

    /**
     * @return array<string>
     */
    private function getPaths(
        DOMElement $suite,
        string $type
    ): array {
        $paths = [];
        foreach ($suite->getElementsByTagName($type) as $element) {
            // PHPUnit drops the slash at the end as well
            $paths[] = rtrim(trim($element->textContent), '/');
        }

        return $paths;
    }

    /**
     * @return array<string>
     */
    private function getTestFiles(): array
    {
        return array_values(array_filter(
            $this->getFiles(),
            static function (string $file): bool {
                return substr($file, -8) === 'Test.php';
            }
        ));
    }

    /**
     * @return array<string> relative to the root of the package
     */
    private function getFiles(): array
    {
        if (self::$files === null) {
            $files = [];
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(self::ROOT . 'tests', FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                    $files[] = substr($file->getPathname(), strlen(self::ROOT));
                }
            }
            sort($files);
            self::$files = $files;
        }

        return self::$files;
    }
}
