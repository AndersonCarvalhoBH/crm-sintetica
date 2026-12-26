<?php
require_once __DIR__ . '/config/database.php';

try {
    $pdo = Database::getInstance()->getConnection();
    
    echo "=== document_templates ===\n";
    $stmt = $pdo->query("SELECT id, type, name, is_active, created_at FROM document_templates");
    $docs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    print_r($docs);

    echo "\n=== briefing_templates ===\n";
    $stmt = $pdo->query("SELECT id, title, is_active, created_at FROM briefing_templates");
    $briefings = $stmt->fetchAll(PDO::FETCH_ASSOC);
    print_r($briefings);
    
    echo "\n=== tables like %template% or %checklist% ===\n";
    $stmt = $pdo->query("SHOW TABLES LIKE '%template%'");
    print_r($stmt->fetchAll(PDO::FETCH_COLUMN));
    
    $stmt = $pdo->query("SHOW TABLES LIKE '%checklist%'");
    print_r($stmt->fetchAll(PDO::FETCH_COLUMN));

} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
