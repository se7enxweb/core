<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

/**
 * What {@see SqlStructureReader} finds in a statement. Every position is the number of a token.
 *
 * @internal
 */
final class SqlStructure
{
    /** @var array<int, string> position => table of the platform */
    public array $tables = [];

    /** @var list<array{int, SqlScope, string}> position, query and name of a table before the point of a column */
    public array $qualifiers = [];

    /**
     * @var list<array{int, SqlScope, string, string|null, bool}> position, query, name, table or alias before the
     *                                                            point, and whether it is selected without an alias
     */
    public array $columns = [];

    /** @var list<SqlScope> the first query of every statement */
    public array $outermost = [];
}
