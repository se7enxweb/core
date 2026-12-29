<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Doctrine\DBAL\Connection\StaticServerVersionProvider;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\SqlLexicalRules;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use SensitiveParameter;

/**
 * @internal
 */
final class NamesDriver extends AbstractDriverMiddleware
{
    private ?SqlTranslator $translator = null;

    public function __construct(
        Driver $driver,
        private readonly ExponentialNames $names
    ) {
        parent::__construct($driver);
    }

    public function connect(
        #[SensitiveParameter]
        array $params
    ): DriverConnection {
        $connection = parent::connect($params);
        $serverVersion = $params['serverVersion'] ?? $params['primary']['serverVersion'] ?? null;

        return new NamesConnection(
            $connection,
            fn (): SqlTranslator => $this->translator ??= $this->createTranslator(
                is_string($serverVersion) ? new StaticServerVersionProvider($serverVersion) : $connection
            )
        );
    }

    private function createTranslator(StaticServerVersionProvider | DriverConnection $versionProvider): SqlTranslator
    {
        $capabilities = DatabaseCapabilitiesResolver::find($this->getDatabasePlatform($versionProvider));

        return new SqlTranslator($this->names, $capabilities?->getSqlLexicalRules() ?? new SqlLexicalRules());
    }
}
