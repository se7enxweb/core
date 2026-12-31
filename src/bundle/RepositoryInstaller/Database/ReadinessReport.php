<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

final readonly class ReadinessReport
{
    /**
     * @param DatabaseDescription|null $database null when there is no check for the configured database
     * @param list<CheckResult> $results
     */
    public function __construct(
        public ?DatabaseDescription $database,
        public array $results
    ) {}

    /**
     * True without errors. Warnings do not keep the platform from working.
     */
    public function isReady(): bool
    {
        return $this->getErrors() === [];
    }

    public function isDatabaseMissing(): bool
    {
        foreach ($this->results as $result) {
            if ($result->name === CheckResult::MISSING_DATABASE) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<CheckResult>
     */
    public function getErrors(): array
    {
        return $this->getByStatus(CheckStatus::Error);
    }

    /**
     * @return list<CheckResult>
     */
    public function getWarnings(): array
    {
        return $this->getByStatus(CheckStatus::Warning);
    }

    /**
     * @return array{
     *     ready: bool,
     *     database: array{product: string, version: string|null, level: string}|null,
     *     checks: list<array{name: string, status: string, message: string, remedy: string|null, details: list<string>}>
     * }
     */
    public function toArray(): array
    {
        return [
            'ready' => $this->isReady(),
            'database' => $this->database === null ? null : [
                'product' => $this->database->product,
                'version' => $this->database->version,
                'level' => $this->database->level->value,
            ],
            'checks' => array_map(
                static fn (CheckResult $result): array => [
                    'name' => $result->name,
                    'status' => $result->status->value,
                    'message' => $result->message,
                    'remedy' => $result->remedy,
                    'details' => $result->details,
                ],
                $this->results
            ),
        ];
    }

    /**
     * @return list<CheckResult>
     */
    private function getByStatus(CheckStatus $status): array
    {
        return array_values(array_filter(
            $this->results,
            static fn (CheckResult $result): bool => $result->status === $status
        ));
    }
}
