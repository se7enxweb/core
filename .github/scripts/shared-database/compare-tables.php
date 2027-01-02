<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

// Two lists of tables with their number of rows: the adoption adds tables and one note to the site data, nothing else
$read = static function (string $file): array {
    $rows = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        [$name, $number] = explode(' ', $line);
        $rows[$name] = (int)$number;
    }

    return $rows;
};
$before = $read($argv[1]);
$after = $read($argv[2]);

if (count($before) < 100) {
    exit('Only ' . count($before) . " tables before the adoption\n");
}
echo 'ok     ', count($before), ' tables before, ', count($after), " after\n";

$noted = array_key_exists('ibexa_site_data', $before) ? 'ibexa_site_data' : 'ezsite_data';
$before[$noted] = ($before[$noted] ?? 0) + 1;
$changed = array_diff_assoc($before, $after);
if ($changed) {
    exit('Lost or changed: ' . json_encode($changed) . ', after it: ' . json_encode(array_intersect_key($after, $changed)) . "\n");
}
echo "ok     only the note of the adoption is new in them\nCHECKS 2\n";
