<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Command;

use Ibexa\Bundle\Core\Command\UpdateTimestampsToUTCCommand;
use Ibexa\Core\Persistence\Legacy\Content\Gateway;
use Ibexa\Core\Persistence\Legacy\Maintenance\Gateway as MaintenanceGateway;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(UpdateTimestampsToUTCCommand::class)]
final class UpdateTimestampsToUTCCommandTest extends AbstractCommandLockTestCase
{
    // five hours behind UTC, without summer time on the dates used here
    private const TIMEZONE = 'America/Bogota';
    private const SHIFT = -18000;

    // seven dates, two on a page
    private const DATES = [1700000000, 1700100000, 1700200000, 1700300000, 1700400000, 1700500000, 1700600000];

    /** @var mixed */
    private $script;

    protected function setUp(): void
    {
        parent::setUp();

        $this->script = $_SERVER['argv'][0] ?? null;
        $_SERVER['argv'][0] = __DIR__ . '/_fixtures/update_timestamps_console.php';
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'][0] = $this->script;

        parent::tearDown();
    }

    public function testEveryDateIsShiftedOnce(): void
    {
        $this->storeDates(self::DATES);

        // On PostgreSQL the rows that have just been changed come last when nothing sorts them
        self::assertStringContainsString('Done: 7', $this->executeCommand());
        self::assertSame($this->shift(self::DATES), $this->fetchDates());
    }

    public function testADateThatIsNoLongerFoundDoesNotHideAnotherOne(): void
    {
        // an hour after the start of 1970 is before it when it has been shifted
        $dates = array_replace(self::DATES, [0 => 3600, 3 => 18000]);
        $this->storeDates($dates);

        self::assertStringContainsString('Done: 7', $this->executeCommand());
        self::assertSame($this->shift($dates), $this->fetchDates());
    }

    public function testADryRunChangesNothing(): void
    {
        $this->storeDates(self::DATES);

        self::assertStringContainsString('Done: 7', $this->executeCommand(['--dry-run' => true]));
        self::assertSame(self::DATES, $this->fetchDates());
    }

    public function testOnlyVersionsOfTheGivenTimeAreShifted(): void
    {
        $this->storeDates(self::DATES);
        $rows = $this->getRows();
        foreach ($rows->find(Gateway::CONTENT_VERSION_TABLE) as $version) {
            $rows->update(Gateway::CONTENT_VERSION_TABLE, ['id' => (int)$version['id']], ['modified' => 1000000000]);
        }

        self::assertStringContainsString('Nothing to process', $this->executeCommand(['--from' => '-1 day']));
        self::assertStringContainsString('Nothing to process', $this->executeCommand(['--to' => '2001-09-08']));
        self::assertSame(self::DATES, $this->fetchDates());

        self::assertStringContainsString(
            'Done: 7',
            $this->executeCommand(['--from' => '2001-09-08', '--to' => 'yesterday'])
        );
        self::assertSame($this->shift(self::DATES), $this->fetchDates());
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function executeCommand(array $options = []): string
    {
        $gateway = self::getContainer()->get(MaintenanceGateway::class);
        self::assertInstanceOf(MaintenanceGateway::class, $gateway);
        $command = new UpdateTimestampsToUTCCommand(self::getDoctrineConnection(), null, $gateway);
        $command->setHelperSet(new HelperSet([new QuestionHelper()]));
        $tester = new CommandTester($command);
        $tester->setInputs(['yes']);

        self::assertSame(0, $tester->execute(
            $options + ['timezone' => self::TIMEZONE, '--iteration-count' => '2']
        ));

        return $tester->getDisplay();
    }

    /**
     * Gives the first fields of the fixtures these dates and leaves no other date.
     *
     * @param int[] $dates
     */
    private function storeDates(array $dates): void
    {
        $rows = $this->getRows();
        foreach ($this->findDateFields() as $field) {
            $rows->update(Gateway::CONTENT_FIELD_TABLE, $this->getKey($field), ['data_int' => null]);
        }
        $versions = [];
        foreach ($rows->find(Gateway::CONTENT_VERSION_TABLE) as $version) {
            $versions[$version['contentobject_id'] . '-' . $version['version']] = true;
        }
        $fields = array_values(array_filter(
            $this->sortFields($rows->find(Gateway::CONTENT_FIELD_TABLE)),
            static fn (array $field): bool => isset($versions[$field['contentobject_id'] . '-' . $field['version']])
        ));
        self::assertGreaterThanOrEqual(count($dates), count($fields));

        foreach ($dates as $i => $date) {
            $rows->update(
                Gateway::CONTENT_FIELD_TABLE,
                $this->getKey($fields[$i]),
                ['data_type_string' => 'ibexa_date', 'data_int' => $date, 'sort_key_int' => $date]
            );
        }
        self::assertSame($dates, $this->fetchDates());
    }

    /**
     * @return int[]
     */
    private function fetchDates(): array
    {
        $fields = array_filter(
            $this->sortFields($this->findDateFields()),
            static fn (array $field): bool => $field['data_int'] !== null
        );
        $dates = array_map('intval', array_column($fields, 'data_int'));
        self::assertSame($dates, array_map('intval', array_column($fields, 'sort_key_int')));

        return $dates;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findDateFields(): array
    {
        $rows = $this->getRows();

        return [
            ...$rows->find(Gateway::CONTENT_FIELD_TABLE, ['data_type_string' => 'ibexa_date']),
            ...$rows->find(Gateway::CONTENT_FIELD_TABLE, ['data_type_string' => 'ibexa_datetime']),
        ];
    }

    /**
     * @param list<array<string, mixed>> $fields
     *
     * @return list<array<string, mixed>> in the order in which the command reads them
     */
    private function sortFields(array $fields): array
    {
        usort($fields, fn (array $a, array $b): int => array_values($this->getKey($a)) <=> array_values($this->getKey($b)));

        return $fields;
    }

    /**
     * @param array<string, mixed> $field
     *
     * @return array{id: int, version: int}
     */
    private function getKey(array $field): array
    {
        return ['id' => (int)$field['id'], 'version' => (int)$field['version']];
    }

    /**
     * @param int[] $dates
     *
     * @return int[]
     */
    private function shift(array $dates): array
    {
        return array_map(static function (int $date): int {
            return $date + self::SHIFT;
        }, $dates);
    }
}
