<?php
require_once __DIR__ . '/config/database.php';
header('Content-Type: application/json');

$pdo = Database::getInstance()->getConnection();
$tables = ['clients', 'projects', 'project_tasks', 'support_tickets', 'subscriptions'];
$out = [];

foreach ($tables as $t) {
    try {
        $stmt = $pdo->query("DESCRIBE `$t`");
        $cols = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $out[$t] = $cols;
    } catch (Exception $e) {
        $out[$t] = 'ERR: ' . $e->getMessage();
    }
}

echo json_encode($out, JSON_PRETTY_PRINT);
