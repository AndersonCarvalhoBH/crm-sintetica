<?php
require_once __DIR__ . '/config/database.php';
header('Content-Type: text/plain');

$pdo = Database::getInstance()->getConnection();
$tables = ['clients', 'projects', 'project_tasks', 'support_tickets', 'subscriptions'];

foreach ($tables as $t) {
    try {
        $stmt = $pdo->query("DESCRIBE `$t`");
        $cols = $stmt->fetchAll(PDO::FETCH_COLUMN);
        echo "=== TABLE {$t} ===\n";
        foreach ($cols as $c) {
            echo " - $c\n";
        }
        echo "\n";
    } catch (Exception $e) {
        echo "=== TABLE {$t} === ERR " . $e->getMessage() . "\n\n";
    }
}
