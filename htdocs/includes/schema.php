<?php
// Explicit maintenance only. Normal page requests never change the schema.
function reservaSchemaPlan(PDO $pdo): array {
    $sql = file_get_contents(__DIR__ . '/../reserva_db.sql');
    if ($sql === false) throw new RuntimeException('The database schema file is missing.');
    preg_match_all('/CREATE TABLE IF NOT EXISTS (reserva_\w+) \((.*?)\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/s', $sql, $tables, PREG_SET_ORDER);
    if (count($tables) !== 22) throw new RuntimeException('The schema file is incomplete. Upload the full reserva_db.sql file.');
    $existing = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $plan = [];
    foreach ($tables as $table) {
        $name = $table[1];
        if (!in_array($name, $existing, true)) {
            $plan[] = ['label' => "Create $name", 'sql' => $table[0]];
            continue;
        }
        $columns = [];
        foreach ($pdo->query("SHOW COLUMNS FROM `$name`")->fetchAll() as $column) $columns[$column['Field']] = $column;
        foreach (explode("\n", $table[2]) as $line) {
            $line = rtrim(trim($line), ',');
            if (!preg_match('/^(\w+)\s+((?:BIGINT|INT|TINYINT|VARCHAR|CHAR|TEXT|LONGTEXT|DECIMAL|DATE|DATETIME|TIMESTAMP|ENUM)\b.*)$/i', $line, $match)) continue;
            [$unused, $column, $definition] = $match;
            if (!isset($columns[$column])) {
                $plan[] = ['label' => "Add $name.$column", 'sql' => "ALTER TABLE `$name` ADD COLUMN `$column` $definition"];
            } elseif (preg_match('/^ENUM\(([^)]+)\)/i', $definition, $wanted) && preg_match('/^enum\(([^)]+)\)/i', $columns[$column]['Type'], $have)) {
                // Expand enums without removing any values present on an older installation.
                $missing = array_diff(str_getcsv($wanted[1], ',', "'", '\\'), str_getcsv($have[1], ',', "'", '\\'));
                if ($missing) {
                    $values = array_unique(array_merge(str_getcsv($have[1], ',', "'", '\\'), str_getcsv($wanted[1], ',', "'", '\\')));
                    $enum = 'ENUM(' . implode(',', array_map([$pdo, 'quote'], $values)) . ')';
                    $definition = preg_replace('/^ENUM\([^)]+\)/i', $enum, $definition);
                    $plan[] = ['label' => "Expand $name.$column", 'sql' => "ALTER TABLE `$name` MODIFY COLUMN `$column` $definition"];
                }
            } elseif ($name === 'reserva_notifications' && $column === 'type' && str_starts_with($columns[$column]['Type'], 'enum(')) {
                $plan[] = ['label' => 'Support all notification types', 'sql' => "ALTER TABLE reserva_notifications MODIFY COLUMN type VARCHAR(50) DEFAULT 'confirmation'"];
            }
        }
    }
    return $plan;
}

function reservaRepairSchema(PDO $pdo): array {
    $changes = [];
    foreach (reservaSchemaPlan($pdo) as $change) {
        $pdo->exec($change['sql']);
        $changes[] = $change['label'];
    }
    return $changes;
}
