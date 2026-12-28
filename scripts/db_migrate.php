<?php
/**
 * scripts/db_migrate.php — Executor idempotente de migrações com tabela de controle schema_migrations
 */
declare(strict_types=1);

$host = getenv('DEPLOY_DB_HOST') ?: '';
$port = getenv('DEPLOY_DB_PORT') ?: '3306';
$db   = getenv('DEPLOY_DB_NAME') ?: '';
$user = getenv('DEPLOY_DB_USER') ?: '';
$pass = getenv('DEPLOY_DB_PASS') ?: '';

if (!$host || !$db || !$user) {
    fwrite(STDERR, "[MIGRATE] Erro: variáveis DEPLOY_DB_* não configuradas.\n");
    exit(1);
}

$rootDir = dirname(__DIR__);

function splitSqlStatements(string $sql): array {
    // Remove comentários de linha -- e /* ... */ simples fora de strings
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    $stmts = [];
    $buffer = '';
    $inSingle = false;
    $inDouble = false;
    $len = strlen($sql);

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $prev = $i > 0 ? $sql[$i - 1] : '';

        if ($ch === "'" && !$inDouble && $prev !== '\\') {
            $inSingle = !$inSingle;
        } elseif ($ch === '"' && !$inSingle && $prev !== '\\') {
            $inDouble = !$inDouble;
        }

        if ($ch === ';' && !$inSingle && !$inDouble) {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $stmts[] = $trimmed;
            }
            $buffer = '';
        } else {
            $buffer .= $ch;
        }
    }
    $trimmed = trim($buffer);
    if ($trimmed !== '') {
        $stmts[] = $trimmed;
    }
    return $stmts;
}

function isBenignMigrationError(PDOException $e): bool {
    $msg = $e->getMessage();
    // 1050: Table already exists | 1060: Duplicate column | 1061: Duplicate key | 1062: Duplicate entry | 1091: Can't DROP
    return preg_match('/\b(1050|1060|1061|1062|1091)\b/', $msg) === 1;
}

try {
    $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 20,
    ]);

    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        migration VARCHAR(255) NOT NULL UNIQUE,
        batch INT NOT NULL DEFAULT 1,
        executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $applied = $pdo->query("SELECT migration FROM schema_migrations")->fetchAll(PDO::FETCH_COLUMN);
    $appliedSet = array_flip($applied);
    $nextBatch = (int)$pdo->query("SELECT COALESCE(MAX(batch), 0) + 1 FROM schema_migrations")->fetchColumn();

    $queue = [];

    // 1. Base tables se ainda não aplicada e banco sem tabela users
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $baseSql = $rootDir . '/database/base_tables.sql';
    if (!isset($appliedSet['000_base_tables.sql']) && file_exists($baseSql)) {
        if (!in_array('users', $tables, true)) {
            $queue['000_base_tables.sql'] = $baseSql;
        } else {
            // Banco já existente: registra baseline sem sobrescrever
            $st = $pdo->prepare("INSERT IGNORE INTO schema_migrations (migration, batch) VALUES (?, ?)");
            $st->execute(['000_base_tables.sql', $nextBatch]);
            $appliedSet['000_base_tables.sql'] = true;
            echo "[MIGRATE] Baseline 000_base_tables.sql registrado.\n";
        }
    }

    // 2. Arquivos em /migrations/*.sql
    $migFiles = glob($rootDir . '/migrations/*.sql') ?: [];
    sort($migFiles, SORT_STRING);
    foreach ($migFiles as $f) {
        $name = basename($f);
        if (!isset($appliedSet[$name])) {
            $queue[$name] = $f;
        }
    }

    if (empty($queue)) {
        echo "[MIGRATE] Nenhuma migração pendente.\n";
    } else {
        $stIns = $pdo->prepare("INSERT INTO schema_migrations (migration, batch) VALUES (?, ?)");
        foreach ($queue as $name => $path) {
            echo "[MIGRATE] Executando {$name}...\n";
            $sql = file_get_contents($path);
            if ($sql === false) {
                throw new RuntimeException("Não foi possível ler {$name}");
            }
            $statements = splitSqlStatements($sql);
            $pdo->exec("SET FOREIGN_KEY_CHECKS=0;");
            try {
                foreach ($statements as $stmtSql) {
                    try {
                        $pdo->exec($stmtSql);
                    } catch (PDOException $e) {
                        if (isBenignMigrationError($e)) {
                            continue;
                        }
                        throw new RuntimeException("Erro em {$name}: " . $e->getMessage(), 0, $e);
                    }
                }
            } finally {
                $pdo->exec("SET FOREIGN_KEY_CHECKS=1;");
            }
            $stIns->execute([$name, $nextBatch]);
            echo "[MIGRATE] OK: {$name}\n";
        }
    }

    // 3. Garantias idempotentes de colunas evolutivas de comunicação
    $colsTpl = $pdo->query("SHOW COLUMNS FROM email_templates")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('channel', $colsTpl, true)) {
        $pdo->exec("ALTER TABLE email_templates ADD COLUMN channel VARCHAR(20) NOT NULL DEFAULT 'email' AFTER name");
    }
    if (!in_array('whatsapp_text', $colsTpl, true)) {
        $pdo->exec("ALTER TABLE email_templates ADD COLUMN whatsapp_text MEDIUMTEXT NULL AFTER body_text");
    }
    $colsLog = $pdo->query("SHOW COLUMNS FROM email_logs")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('opened_at', $colsLog, true)) {
        $pdo->exec("ALTER TABLE email_logs ADD COLUMN opened_at DATETIME NULL AFTER sent_at");
    }

    echo "[MIGRATE] Migrações finalizadas com sucesso.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "[MIGRATE] FALHA CRÍTICA: " . $e->getMessage() . "\n");
    exit(1);
}
