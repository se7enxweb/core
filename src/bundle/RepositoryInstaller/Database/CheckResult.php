<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

/**
 * One thing a check looked at. The texts are shown to administrators: they never hold a password.
 */
final readonly class CheckResult
{
    /** Name of the result for a server that answers, but does not have the configured database */
    public const string MISSING_DATABASE = 'missing database';

    /**
     * @param string $name what was looked at, the same in every release so that scripts can rely on it
     * @param string|null $remedy what to do about it
     * @param list<string> $details for example the names of all tables the message is about
     */
    public function __construct(
        public string $name,
        public CheckStatus $status,
        public string $message,
        public ?string $remedy = null,
        public array $details = []
    ) {}

    /**
     * @param list<string> $details
     */
    public static function ok(
        string $name,
        string $message,
        array $details = []
    ): self {
        return new self($name, CheckStatus::Ok, $message, null, $details);
    }

    /**
     * @param list<string> $details
     */
    public static function warning(
        string $name,
        string $message,
        ?string $remedy = null,
        array $details = []
    ): self {
        return new self($name, CheckStatus::Warning, $message, $remedy, $details);
    }

    /**
     * @param list<string> $details
     */
    public static function error(
        string $name,
        string $message,
        ?string $remedy = null,
        array $details = []
    ): self {
        return new self($name, CheckStatus::Error, $message, $remedy, $details);
    }
}
