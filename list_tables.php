<?php
header('Content-Type: text/plain; charset=utf-8');
require_once __DIR__ . '/config.php';
try {
    $stmt = $pdo->query("SHOW TABLES");
    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
    echo "TABELAS ENCONTRADAS NO BANCO:\n";
    print_r($tables);
} catch (Exception $e) {
    echo "Erro: " . $e->getMessage();
}
