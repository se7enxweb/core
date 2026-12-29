<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Opaque;

use Ibexa\Core\FieldType\Value as BaseValue;
use Ibexa\Core\MVC\Symfony\FieldType\Opaque\StoredDataParameterProvider;

/**
 * Value of a field type the platform has no implementation of.
 *
 * It carries what the database stores, unread, so that a new version of the content item gets the same. The value does
 * not offer it for display: the stored data can be confidential (a sign-in secret, for example). For the few field types
 * that are shown, a parameter provider reads it ({@see StoredDataParameterProvider}).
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
     * Gives the stored data to the field type only: a template can call every public method.
     *
     * @internal for the field type and its storage
     *
     * @return array<string, mixed>|null
     */
    public function getStoredData(?Type $fieldType = null): ?array
    {
        return $fieldType !== null ? $this->storedData : null;
    }

    /**
     * @param string $property
     */
    public function __isset($property): bool
    {
        return false;
    }

    /**
     * A dump, in a template, a log or the profiler, does not show the stored data either.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        // The full name of the private property: VarDumper replaces the value it read itself
        return ["\0" . self::class . "\0storedData" => 'not shown'];
    }

    public function __toString(): string
    {
        return '';
    }
}
