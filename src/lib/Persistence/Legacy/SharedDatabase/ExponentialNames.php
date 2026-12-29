<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;

/**
 * The names of the platform and those of Exponential for the same data.
 *
 * Version 5.0 of the platform renamed the tables, some columns and the identifiers of the field types that both had
 * in common. A database used together with an Exponential installation keeps the names of Exponential.
 *
 * "Platform" is the name this version of the platform uses ("ibexa_content"), "stored" is the name in the database of
 * Exponential ("ezcontentobject"). A name without a counterpart is returned as it is, in both directions.
 *
 * This class knows no database and no SQL. Every storage engine takes the names from here: the SQL ones through
 * {@see NamesMiddleware}, others for their collections and keys.
 */
final class ExponentialNames
{
    /** @var array<string, string> platform name => stored name */
    private const TABLES = [
        'ibexa_binary_file' => 'ezbinaryfile',
        'ibexa_content' => 'ezcontentobject',
        'ibexa_content_bookmark' => 'ezcontentbrowsebookmark',
        'ibexa_content_field' => 'ezcontentobject_attribute',
        'ibexa_content_language' => 'ezcontent_language',
        'ibexa_content_name' => 'ezcontentobject_name',
        'ibexa_content_relation' => 'ezcontentobject_link',
        'ibexa_content_trash' => 'ezcontentobject_trash',
        'ibexa_content_tree' => 'ezcontentobject_tree',
        'ibexa_content_type' => 'ezcontentclass',
        'ibexa_content_type_field_definition' => 'ezcontentclass_attribute',
        'ibexa_content_type_field_definition_ml' => 'ezcontentclass_attribute_ml',
        'ibexa_content_type_group' => 'ezcontentclassgroup',
        'ibexa_content_type_group_assignment' => 'ezcontentclass_classgroup',
        'ibexa_content_type_name' => 'ezcontentclass_name',
        'ibexa_content_version' => 'ezcontentobject_version',
        'ibexa_dfs_file' => 'ezdfsfile',
        'ibexa_image_file' => 'ezimagefile',
        'ibexa_keyword' => 'ezkeyword',
        'ibexa_keyword_field_link' => 'ezkeyword_attribute_link',
        'ibexa_map_location' => 'ezgmaplocation',
        'ibexa_media' => 'ezmedia',
        'ibexa_node_assignment' => 'eznode_assignment',
        'ibexa_notification' => 'eznotification',
        'ibexa_object_state' => 'ezcobj_state',
        'ibexa_object_state_group' => 'ezcobj_state_group',
        'ibexa_object_state_group_language' => 'ezcobj_state_group_language',
        'ibexa_object_state_language' => 'ezcobj_state_language',
        'ibexa_object_state_link' => 'ezcobj_state_link',
        'ibexa_package' => 'ezpackage',
        'ibexa_policy' => 'ezpolicy',
        'ibexa_policy_limitation' => 'ezpolicy_limitation',
        'ibexa_policy_limitation_value' => 'ezpolicy_limitation_value',
        'ibexa_role' => 'ezrole',
        'ibexa_search_object_word_link' => 'ezsearch_object_word_link',
        'ibexa_search_word' => 'ezsearch_word',
        'ibexa_section' => 'ezsection',
        'ibexa_site_data' => 'ezsite_data',
        'ibexa_url' => 'ezurl',
        'ibexa_url_alias' => 'ezurlalias',
        'ibexa_url_alias_ml' => 'ezurlalias_ml',
        'ibexa_url_alias_ml_incr' => 'ezurlalias_ml_incr',
        'ibexa_url_content_link' => 'ezurl_object_link',
        'ibexa_url_wildcard' => 'ezurlwildcard',
        'ibexa_user' => 'ezuser',
        'ibexa_user_accountkey' => 'ezuser_accountkey',
        'ibexa_user_preference' => 'ezpreferences',
        'ibexa_user_role' => 'ezuser_role',
        'ibexa_user_setting' => 'ezuser_setting',
    ];

    /** @var array<string, array<string, string>> platform table => (platform column => stored column) */
    private const COLUMNS = [
        'ibexa_content' => [
            'content_type_id' => 'contentclass_id',
        ],
        'ibexa_content_field' => [
            'content_type_field_definition_id' => 'contentclassattribute_id',
        ],
        'ibexa_content_relation' => [
            'content_type_field_definition_id' => 'contentclassattribute_id',
        ],
        'ibexa_content_type' => [
            'status' => 'version',
        ],
        'ibexa_content_type_field_definition' => [
            'content_type_id' => 'contentclass_id',
            'status' => 'version',
        ],
        'ibexa_content_type_field_definition_ml' => [
            'content_type_field_definition_id' => 'contentclass_attribute_id',
            'status' => 'version',
        ],
        'ibexa_content_type_group_assignment' => [
            'content_type_id' => 'contentclass_id',
            'content_type_status' => 'contentclass_version',
        ],
        'ibexa_content_type_name' => [
            'content_type_id' => 'contentclass_id',
            'content_type_status' => 'contentclass_version',
        ],
        'ibexa_search_object_word_link' => [
            'content_type_field_definition_id' => 'contentclass_attribute_id',
            'content_type_id' => 'contentclass_id',
        ],
    ];

    /** @var array<string, string> platform identifier => stored identifier */
    private const FIELD_TYPES = [
        'ibexa_author' => 'ezauthor',
        'ibexa_binaryfile' => 'ezbinaryfile',
        'ibexa_boolean' => 'ezboolean',
        'ibexa_country' => 'ezcountry',
        'ibexa_date' => 'ezdate',
        'ibexa_datetime' => 'ezdatetime',
        'ibexa_email' => 'ezemail',
        'ibexa_float' => 'ezfloat',
        'ibexa_gmap_location' => 'ezgmaplocation',
        'ibexa_image' => 'ezimage',
        'ibexa_image_asset' => 'ezimageasset',
        'ibexa_integer' => 'ezinteger',
        'ibexa_isbn' => 'ezisbn',
        'ibexa_keyword' => 'ezkeyword',
        'ibexa_matrix' => 'ezmatrix',
        'ibexa_media' => 'ezmedia',
        'ibexa_object_relation' => 'ezobjectrelation',
        'ibexa_object_relation_list' => 'ezobjectrelationlist',
        'ibexa_richtext' => 'ezrichtext',
        'ibexa_selection' => 'ezselection',
        'ibexa_string' => 'ezstring',
        'ibexa_text' => 'eztext',
        'ibexa_time' => 'eztime',
        'ibexa_url' => 'ezurl',
        'ibexa_user' => 'ezuser',
    ];

    /** @var array<string, string> platform identifier => stored identifier */
    private const OBJECT_STATE_GROUPS = [
        'ibexa_lock' => 'ez_lock',
    ];

    /** @var array<string, string> */
    private readonly array $fieldTypes;

    /**
     * @param array<string, string> $fieldTypes platform identifier => stored identifier, of field types this class
     *                                          does not know: those of other packages with a "legacy_alias"
     */
    public function __construct(array $fieldTypes = [])
    {
        $this->fieldTypes = $fieldTypes + self::FIELD_TYPES;
    }

    /**
     * @return array<string, string> platform name => stored name
     */
    public function getTables(): array
    {
        return self::TABLES;
    }

    public function getStoredTable(string $platformTable): string
    {
        return self::TABLES[$platformTable] ?? $platformTable;
    }

    public function getPlatformTable(string $storedTable): string
    {
        return self::find(self::TABLES, $storedTable);
    }

    /**
     * The columns of a table that have another name in the database.
     *
     * @return array<string, string> platform name => stored name
     */
    public function getRenamedColumns(string $platformTable): array
    {
        return self::COLUMNS[$platformTable] ?? [];
    }

    /**
     * @param string $platformTable the platform's name of the table, in both directions
     */
    public function getStoredColumn(
        string $platformTable,
        string $platformColumn
    ): string {
        return self::COLUMNS[$platformTable][$platformColumn] ?? $platformColumn;
    }

    /**
     * @param string $platformTable the platform's name of the table, in both directions
     */
    public function getPlatformColumn(
        string $platformTable,
        string $storedColumn
    ): string {
        return self::find(self::COLUMNS[$platformTable] ?? [], $storedColumn);
    }

    /**
     * @return array<string, string> platform identifier => stored identifier
     */
    public function getFieldTypes(): array
    {
        return $this->fieldTypes;
    }

    /**
     * The identifier to write to and to look for in the columns "data_type_string".
     */
    public function getStoredFieldType(string $platformIdentifier): string
    {
        return $this->fieldTypes[$platformIdentifier] ?? $platformIdentifier;
    }

    public function getPlatformFieldType(string $storedIdentifier): string
    {
        return self::find($this->fieldTypes, $storedIdentifier);
    }

    public function getStoredObjectStateGroup(string $platformIdentifier): string
    {
        return self::OBJECT_STATE_GROUPS[$platformIdentifier] ?? $platformIdentifier;
    }

    public function getPlatformObjectStateGroup(string $storedIdentifier): string
    {
        return self::find(self::OBJECT_STATE_GROUPS, $storedIdentifier);
    }

    /**
     * @param array<string, string> $names
     */
    private static function find(
        array $names,
        string $storedName
    ): string {
        $platformName = array_search($storedName, $names, true);

        return $platformName === false ? $storedName : $platformName;
    }
}
