<?php

declare(strict_types=1);

$db = new PDO('sqlite:' . $argv[1]);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE z_measured (id INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT, parent_id INTEGER, name VARCHAR(255), body CLOB, price NUMERIC(10, 2), created DATETIME)');
$db->beginTransaction();
$statement = $db->prepare('INSERT INTO z_measured (parent_id, name, body, price, created) VALUES (?, ?, ?, ?, ?)');
for ($i = 1; $i <= 100000; ++$i) {
    $statement->execute([$i % 1000, "Row number $i", str_repeat("Some text $i ", 20), $i / 100, '2026-01-01 10:20:30']);
}
$db->commit();
