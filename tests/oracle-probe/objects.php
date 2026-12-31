<?php

// objects.php USER PASSWORD: what a user of Oracle has
[, $user, $password] = $argv;
$c = oci_connect($user, $password, '127.0.0.1:31521/FREEPDB1', 'AL32UTF8') ?: exit("no connection\n");
$q = static function (string $sql) use ($c): array {
    $s = oci_parse($c, $sql);
    if (!@oci_execute($s)) { return [[oci_error($s)['message']]]; }
    $rows = [];
    while (($r = oci_fetch_array($s, OCI_NUM | OCI_RETURN_NULLS | OCI_RETURN_LOBS)) !== false) { $rows[] = $r; }
    return $rows;
};
$show = static function (string $title, array $rows, int $limit = 400): void {
    echo "== $title (", count($rows), ")\n";
    foreach (array_slice($rows, 0, $limit) as $r) { echo '  ', implode(' | ', array_map(static fn ($v) => preg_replace('/\s+/', ' ', (string)($v ?? '-')), $r)), "\n"; }
};
$show("objects of $user", $q('SELECT OBJECT_TYPE, STATUS, COUNT(*) FROM USER_OBJECTS GROUP BY OBJECT_TYPE, STATUS ORDER BY 1'));
$show('not tables, indexes, sequences, triggers', $q("SELECT OBJECT_TYPE, OBJECT_NAME FROM USER_OBJECTS WHERE OBJECT_TYPE NOT IN ('TABLE','INDEX','SEQUENCE','TRIGGER') ORDER BY 1, 2"));
$show('numbering by identity', $q("SELECT TABLE_NAME, COLUMN_NAME, SEQUENCE_NAME FROM USER_TAB_IDENTITY_COLS WHERE TABLE_NAME NOT LIKE 'BIN$%' ORDER BY 1"));
$show('triggers', $q("SELECT T.TABLE_NAME, T.TRIGGER_NAME, T.STATUS, D.REFERENCED_NAME, S.LAST_NUMBER, S.CACHE_SIZE FROM USER_TRIGGERS T LEFT JOIN USER_DEPENDENCIES D ON D.NAME = T.TRIGGER_NAME AND D.REFERENCED_TYPE = 'SEQUENCE' LEFT JOIN USER_SEQUENCES S ON S.SEQUENCE_NAME = D.REFERENCED_NAME ORDER BY 1"));
$show('column types', $q("SELECT DATA_TYPE, DATA_PRECISION, DATA_SCALE, CHAR_USED, NULLABLE, COUNT(*) FROM USER_TAB_COLUMNS WHERE TABLE_NAME NOT LIKE 'BIN$%' GROUP BY DATA_TYPE, DATA_PRECISION, DATA_SCALE, CHAR_USED, NULLABLE ORDER BY 1, 2, 3"));
$show('names in small letters', $q("SELECT TABLE_NAME, COLUMN_NAME FROM USER_TAB_COLUMNS WHERE TABLE_NAME <> UPPER(TABLE_NAME) OR COLUMN_NAME <> UPPER(COLUMN_NAME)"));
$show('text columns that need a value', $q("SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE FROM USER_TAB_COLUMNS WHERE NULLABLE = 'N' AND (DATA_TYPE LIKE '%CHAR%' OR DATA_TYPE LIKE '%LOB') AND TABLE_NAME NOT LIKE 'BIN$%' ORDER BY 1, 2"));
$counts = [];
foreach ($q("SELECT TABLE_NAME FROM USER_TABLES ORDER BY 1") as [$t]) { $n = (int)$q("SELECT COUNT(*) FROM \"$t\"")[0][0]; if ($n > 0) { $counts[] = [$t, $n]; } }
$show('tables with rows', $counts);
