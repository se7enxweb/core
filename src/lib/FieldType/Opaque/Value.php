<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Opaque;

use Ibexa\Core\FieldType\Value as BaseValue;

/**
 * Value of a field type the platform has no implementation of.
 *
 * It carries what the database stores, unread, so that a new version of the content item gets the same. Nothing
 * offers it for display: the stored data can be confidential (a sign-in secret, for example).
 */
final class Value extends BaseValue
{
    /** @var array<string, mixed>|null */
    private ?array $storedData;

    /**
     * @param array<string, mixed>|null $storedData
     */
    public function __construct(?array $storedData = null)
    {
        parent::__construct();

        $this->storedData = $storedData;
    }

    /**
     * @internal for the field type and its storage
     *
     * @return array<string, mixed>|null
     */
    public function getStoredData(): ?array
    {
        return $this->storedData;
    }

    public function __toString(): string
    {
        return '';
    }
}
