<?php
/**
 * scripts/db_backup.php — Backup pré-migração para rollback seguro (sem expor credenciais)
 */
declare(strict_types=1);

$host = getenv('DEPLOY_DB_HOST') ?: '';
$port = getenv('DEPLOY_DB_PORT') ?: '3306';
$db   = getenv('DEPLOY_DB_NAME') ?: '';
$user = getenv('DEPLOY_DB_USER') ?: '';
$pass = getenv('DEPLOY_DB_PASS') ?: '';

if (!$host || !$db || !$user) {
    fwrite(STDERR, "[BACKUP] Erro: variáveis DEPLOY_DB_* não configuradas.\n");
    exit(1);
}

$rootDir = dirname(__DIR__);
$backupDir = $rootDir . '/backups';
if (!is_dir($backupDir)) {
    mkdir($backupDir, 0755, true);
}

$timestamp = date('Ymd_His');
$outFile = $backupDir . "/pre_migrate_{$timestamp}.sql.gz";

try {
    $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 20,
    ]);

    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $gz = gzopen($outFile, 'wb9');
    if (!$gz) {
        throw new RuntimeException("Não foi possível criar arquivo de backup.");
    }

    gzwrite($gz, "-- Pre-migration backup ({$db}) at " . date('Y-m-d H:i:s') . "\n");
    gzwrite($gz, "SET FOREIGN_KEY_CHECKS=0;\n\n");

    foreach ($tables as $table) {
        $createRow = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_ASSOC);
        $createSql = $createRow['Create Table'] ?? '';
        if ($createSql) {
            gzwrite($gz, "DROP TABLE IF EXISTS `{$table}`;\n{$createSql};\n\n");
        }

        $rows = $pdo->query("SELECT * FROM `{$table}`", PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $cols = array_map(fn($c) => "`{$c}`", array_keys($row));
            $vals = array_map(function ($v) use ($pdo) {
                if ($v === null) return 'NULL';
                return $pdo->quote((string)$v);
            }, array_values($row));
            gzwrite($gz, "INSERT INTO `{$table}` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ");\n");
        }
        gzwrite($gz, "\n");
    }

    gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
    gzclose($gz);

    $sizeKb = round(filesize($outFile) / 1024, 1);
    echo "[BACKUP] Concluído (" . count($tables) . " tabelas, {$sizeKb} KB): backups/" . basename($outFile) . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "[BACKUP] Falha ao gerar backup: " . $e->getMessage() . "\n");
    exit(1);
}
