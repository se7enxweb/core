<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Command;

use Closure;
use Ibexa\Bundle\Core\Command\DeleteContentTranslationCommand;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Language;
use ReturnTypeWillChange;
use RuntimeException;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @covers \Ibexa\Bundle\Core\Command\DeleteContentTranslationCommand
 */
final class DeleteContentTranslationCommandTest extends AbstractCommandLockTestCase
{
    private const MAIN = 'eng-GB';
    private const OTHER = 'ger-DE';

    /**
     * @dataProvider provideDeletions
     *
     * @param list<string|bool> $answers
     */
    public function testNoChangesNothingAndNobodyWaitsForTheAnswer(
        string $languageCode,
        array $answers
    ): void {
        $content = $this->createContent();
        $before = $this->fetchContentRows($content);

        array_pop($answers);
        $answers[] = false;
        $tester = $this->runCommand($content, $languageCode, $answers, function (): void {
            $this->saveBesideTheCommand();
        });

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Nothing has been changed', $tester->getDisplay());
        self::assertSame($before, $this->fetchContentRows($content));
    }

    /**
     * @dataProvider provideDeletions
     *
     * @param list<string|bool> $answers
     */
    public function testTheTranslationIsDeleted(
        string $languageCode,
        array $answers,
        string $remaining
    ): void {
        $content = $this->createContent();
        $tester = $this->runCommand($content, $languageCode, $answers, function (): void {
            $this->saveBesideTheCommand();
        });

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Translation deleted', $tester->getDisplay());
        self::assertFalse(self::getDoctrineConnection()->isTransactionActive());

        $versionInfo = self::getContentService()->loadVersionInfoById($content->id);
        self::assertSame($remaining, $versionInfo->contentInfo->mainLanguageCode);
        self::assertSame([$remaining], $versionInfo->languageCodes);
    }

    /**
     * @return iterable<string, array{string, list<string|bool>, string}>
     */
    public static function provideDeletions(): iterable
    {
        yield 'another translation' => [self::OTHER, [true], self::MAIN];
        yield 'the main translation' => [self::MAIN, [self::OTHER, true], self::OTHER];
    }

    /**
     * @dataProvider provideDeletions
     *
     * @param list<string|bool> $answers
     */
    public function testNothingIsDeletedWhenTheContentHasChangedInTheMeantime(
        string $languageCode,
        array $answers
    ): void {
        $content = $this->createContent();
        $before = [];
        $questions = count($answers);

        try {
            $this->runCommand($content, $languageCode, $answers, function () use ($content, &$before, &$questions): void {
                if (--$questions > 0) {
                    return;
                }

                $contentService = self::getContentService();
                $draft = $contentService->createContentDraft($content->contentInfo);
                $struct = $contentService->newContentUpdateStruct();
                $struct->setField('name', 'Changed', self::OTHER);
                $contentService->publishVersion(
                    $contentService->updateContent($draft->getVersionInfo(), $struct)->getVersionInfo()
                );
                $before = $this->fetchContentRows($content);
            });
            self::fail('The command has deleted something it did not ask about.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('has been changed in the meantime', $e->getMessage());
        }

        self::assertFalse(self::getDoctrineConnection()->isTransactionActive());
        self::assertNotSame([], $before);
        self::assertSame($before, $this->fetchContentRows($content));
    }

    private function createContent(): Content
    {
        $contentService = self::getContentService();
        $struct = $contentService->newContentCreateStruct(
            self::getContentTypeService()->loadContentTypeByIdentifier('folder'),
            self::MAIN
        );
        $struct->setField('name', 'Main');
        $struct->setField('name', 'Other', self::OTHER);
        $draft = $contentService->createContent(
            $struct,
            [self::getLocationService()->newLocationCreateStruct(2)]
        );

        return $contentService->loadContent(
            $contentService->publishVersion($draft->getVersionInfo())->id,
            Language::ALL
        );
    }

    /**
     * @param list<string|bool> $answers
     * @param Closure(): void $whileAsking
     */
    private function runCommand(
        Content $content,
        string $languageCode,
        array $answers,
        Closure $whileAsking
    ): CommandTester {
        $helper = new class($answers, $whileAsking) extends QuestionHelper {
            /** @var list<string|bool> */
            private array $answers;

            /** @var Closure(): void */
            private Closure $whileAsking;

            /**
             * @param list<string|bool> $answers
             * @param Closure(): void $whileAsking
             */
            public function __construct(
                array $answers,
                Closure $whileAsking
            ) {
                $this->answers = $answers;
                $this->whileAsking = $whileAsking;
            }

            /**
             * @return string|bool|null
             */
            #[ReturnTypeWillChange]
            public function ask(
                InputInterface $input,
                OutputInterface $output,
                Question $question
            ) {
                ($this->whileAsking)();

                return array_shift($this->answers);
            }

            public function countAnswersLeft(): int
            {
                return count($this->answers);
            }
        };

        $command = new DeleteContentTranslationCommand(self::getRepository());
        $command->setHelperSet(new HelperSet(['question' => $helper]));
        $tester = new CommandTester($command);
        $tester->execute(['content-id' => $content->id, 'language-code' => $languageCode]);
        self::assertSame(0, $helper->countAnswersLeft(), 'Every question was asked.');

        return $tester;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function fetchContentRows(Content $content): array
    {
        return $this->fetchRows([
            "SELECT * FROM ezcontentobject WHERE id = {$content->id}",
            "SELECT * FROM ezcontentobject_version WHERE contentobject_id = {$content->id} ORDER BY id",
            "SELECT * FROM ezcontentobject_attribute WHERE contentobject_id = {$content->id} ORDER BY id, version",
            "SELECT * FROM ezcontentobject_name WHERE contentobject_id = {$content->id} ORDER BY content_version, content_translation",
        ]);
    }
}
