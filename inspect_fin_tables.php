<?php
require_once __DIR__ . '/config/database.php';
header('Content-Type: application/json');
try {
    $pdo = Database::getInstance()->getConnection();
    
    $result = [];
    $tables = ['billing_events', 'one_time_charges', 'manual_payments', 'expenses', 'clients', 'projects', 'project_tasks', 'support_tickets', 'subscriptions'];
    foreach ($tables as $tbl) {
        try {
            $stmt = $pdo->query("SELECT COUNT(*) FROM `{$tbl}`");
            $cnt = (int)$stmt->fetchColumn();
            $result[$tbl] = $cnt;
        } catch (Exception $ex) {
            $result[$tbl] = -1;
        }
    }
    echo json_encode($result);
} catch (Exception $e) {
    echo json_encode(['error' => $e->getMessage()]);
}
