<?php
/**
 * install.php — Assistente de Instalação Limpa (Estilo WordPress)
 *
 * Cria o arquivo .env, importa a estrutura limpa do banco (database/schema.sql + Agency360Schema),
 * registra a empresa e o Administrador inicial e trava o instalador após concluir.
 */

header('Content-Type: text/html; charset=utf-8');
ini_set('default_charset', 'UTF-8');
@set_time_limit(180);

$rootDir = __DIR__;
$envPath = $rootDir . '/.env';
$lockPath = $rootDir . '/config/.installed.lock';
$schemaPath = $rootDir . '/database/schema.sql';

/**
 * Verifica se o sistema já está instalado e travado
 */
function isAlreadyInstalled(string $envPath, string $lockPath): bool {
    if (file_exists($lockPath)) {
        return true;
    }
    if (!file_exists($envPath)) {
        return false;
    }
    try {
        require_once __DIR__ . '/config/database.php';
        $pdo = Database::getInstance()->getConnection();
        $cnt = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
        return $cnt > 0;
    } catch (Throwable $e) {
        return false;
    }
}

// Endpoint AJAX: Testar conexão com MySQL antes de instalar
if (($_GET['action'] ?? '') === 'test_db' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (isAlreadyInstalled($envPath, $lockPath)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Sistema já instalado.']);
        exit;
    }
    $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $host = trim((string)($input['db_host'] ?? 'localhost'));
    $port = trim((string)($input['db_port'] ?? '3306')) ?: '3306';
    $name = trim((string)($input['db_name'] ?? ''));
    $user = trim((string)($input['db_user'] ?? ''));
    $pass = (string)($input['db_pass'] ?? '');

    if ($host === '' || $name === '' || $user === '') {
        echo json_encode(['success' => false, 'message' => 'Preencha Host, Nome do Banco e Usuário.']);
        exit;
    }
    try {
        $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
        $pdoTest = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 6
        ]);
        $tablesCount = (int)$pdoTest->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " . $pdoTest->quote($name))->fetchColumn();
        echo json_encode([
            'success' => true,
            'message' => $tablesCount > 0
                ? "Conexão OK! Atenção: este banco já possui {$tablesCount} tabela(s)."
                : 'Conexão estabelecida com sucesso! Banco vazio pronto para instalar.'
        ]);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => 'Falha ao conectar: ' . $e->getMessage()]);
    }
    exit;
}

$alreadyInstalled = isAlreadyInstalled($envPath, $lockPath);

// Verificações de ambiente
$checks = [
    'php' => [
        'label' => 'PHP 8.0 ou superior (Atual: ' . PHP_VERSION . ')',
        'ok'    => version_compare(PHP_VERSION, '8.0.0', '>=')
    ],
    'extensions' => [
        'label' => 'Extensões PHP (pdo_mysql, curl, json, mbstring, openssl, fileinfo)',
        'ok'    => extension_loaded('pdo_mysql') && extension_loaded('curl') && extension_loaded('json') && extension_loaded('mbstring') && extension_loaded('openssl') && extension_loaded('fileinfo')
    ],
    'write_root' => [
        'label' => 'Permissão de escrita na pasta raiz (para gerar o .env)',
        'ok'    => is_writable($rootDir)
    ],
    'schema_sql' => [
        'label' => 'Estrutura do banco encontrada (database/schema.sql)',
        'ok'    => file_exists($schemaPath) && filesize($schemaPath) > 500
    ]
];

$allChecksOk = true;
foreach ($checks as $chk) {
    if (!$chk['ok']) {
        $allChecksOk = false;
        break;
    }
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$defaultAppUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');

$installError = '';
$installSuccess = false;

/**
 * Executa arquivo SQL completo via PDO dividindo statements com segurança
 */
function importSqlSchema(PDO $pdo, string $sqlFile, string $mode = 'all'): void {
    $sql = file_get_contents($sqlFile);
    if ($sql === false || trim($sql) === '') {
        throw new Exception('Arquivo SQL está vazio: ' . basename($sqlFile));
    }

    // Remove BOM e comentários de linha (-- e #)
    $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql);
    $lines = explode("\n", str_replace("\r\n", "\n", $sql));
    $cleanLines = [];
    foreach ($lines as $line) {
        $t = ltrim($line);
        if (strpos($t, '--') === 0 || strpos($t, '#') === 0) {
            continue;
        }
        $cleanLines[] = $line;
    }
    $cleanSql = implode("\n", $cleanLines);
    // Remove comentários de bloco /* ... */ (preservando condicionais /*! ... */ do mysqldump)
    $cleanSql = preg_replace('/\/\*(?!\!).*?\*\//s', '', $cleanSql);

    // Extrai blocos DELIMITER // ... DELIMITER ; para executar triggers inteiros sem quebrar por ;
    $delimiterBlocks = [];
    $cleanSql = preg_replace_callback('/^\s*DELIMITER\s+(\S+)\s*\n(.*?)^\s*DELIMITER\s+;\s*$/ims', function ($m) use (&$delimiterBlocks) {
        $delim = $m[1];
        $chunks = explode($delim, $m[2]);
        foreach ($chunks as $ch) {
            $ch = trim($ch);
            if ($ch !== '') {
                $delimiterBlocks[] = $ch;
            }
        }
        return '';
    }, $cleanSql);

    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    $pdo->exec("SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'");

    $execStmt = function (string $stmt) use ($pdo, $mode) {
        $trimmed = trim($stmt);
        if ($trimmed === '') return;
        $isCreateTable = (bool)preg_match('/^CREATE\s+(?:TEMPORARY\s+)?TABLE\b/i', $trimmed);
        $isAlterTable  = (bool)preg_match('/^ALTER\s+TABLE\b/i', $trimmed);
        if ($mode === 'tables_only' && !$isCreateTable) return;
        if ($mode === 'alters_only' && !$isAlterTable) return;
        if ($mode === 'rest' && ($isCreateTable || $isAlterTable)) return;

        $trimmed = preg_replace('/\b((?:ADD\s+(?:COLUMN|INDEX|KEY|UNIQUE\s+KEY|UNIQUE\s+INDEX|CONSTRAINT)?|CREATE\s+(?:UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?INDEX|CREATE\s+TRIGGER)\s+)IF\s+NOT\s+EXISTS\b/i', '$1', $trimmed);
        // Triggers/Functions com BEGIN ... END; não devem ser quebrados pelo parser simples
        if (preg_match('/^CREATE\s+(?:DEFINER=\S+\s+)?(?:TRIGGER|PROCEDURE|FUNCTION)\b/i', $trimmed) && !preg_match('/\bEND\s*;?\s*$/i', $trimmed)) {
            return;
        }
        if (preg_match('/^(?:UPDATE|SET|DECLARE|IF|END\s*;?$)/i', $trimmed) && $mode === 'rest' && stripos($trimmed, 'END') === 0) {
            return;
        }
        try {
            $pdo->exec($trimmed);
        } catch (PDOException $eSql) {
            $code = (int)($eSql->errorInfo[1] ?? 0);
            // Ignora erros idempotentes (tabela/coluna/índice já existe) ou migrações de dados legados
            if (!in_array($code, [1050, 1054, 1060, 1061, 1062, 1072, 1091, 1146], true)) {
                throw $eSql;
            }
        }
    };

    // Divide por ; fora de aspas simples/duplas
    $statement = '';
    $inSingle = false;
    $inDouble = false;
    $len = strlen($cleanSql);

    for ($i = 0; $i < $len; $i++) {
        $ch = $cleanSql[$i];
        $prev = $i > 0 ? $cleanSql[$i - 1] : '';

        if ($ch === "'" && !$inDouble && $prev !== '\\') {
            $inSingle = !$inSingle;
        } elseif ($ch === '"' && !$inSingle && $prev !== '\\') {
            $inDouble = !$inDouble;
        }

        if ($ch === ';' && !$inSingle && !$inDouble) {
            $execStmt($statement);
            $statement = '';
        } else {
            $statement .= $ch;
        }
    }
    if (trim($statement) !== '') {
        $execStmt($statement);
    }

    if ($mode === 'all' || $mode === 'rest') {
        foreach ($delimiterBlocks as $blk) {
            $execStmt($blk);
        }
    }

    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
}

/**
 * Garante colunas evolutivas essenciais em users, clients e projects que podem não constar nos .sql antigos
 */
function ensureCoreInstallerColumns(PDO $pdo): void {
    $tableCols = [
        'users' => [
            'phone'      => 'VARCHAR(50) NULL',
            'whatsapp'   => 'VARCHAR(50) NULL',
            'avatar_url' => 'VARCHAR(500) NULL',
        ],
        'clients' => [
            'manager_id'              => 'INT NULL',
            'merged_into_client_id'   => 'INT NULL',
            'plan_id'                 => 'INT NULL',
            'service_status'          => "VARCHAR(40) DEFAULT 'ACTIVE'",
            'delinquency_status'      => "VARCHAR(40) DEFAULT 'OK'",
            'suspension_reason'       => 'VARCHAR(255) NULL',
            'suspension_applied_at'   => 'DATETIME NULL',
            'unsuspended_at'          => 'DATETIME NULL',
            'whm_account_ref'         => 'VARCHAR(100) NULL',
            'whm_server_id'           => 'INT NULL',
            'billing_notify_email'    => 'TINYINT(1) DEFAULT 1',
            'billing_notify_whatsapp' => 'TINYINT(1) DEFAULT 1',
        ],
        'projects' => [
            'lifecycle_status'      => "VARCHAR(50) DEFAULT 'in_progress'",
            'price'                 => 'DECIMAL(10,2) DEFAULT 0.00',
            'development_value'     => 'DECIMAL(10,2) DEFAULT 0.00',
            'start_date'            => 'DATE NULL',
            'due_date'              => 'DATE NULL',
            'main_url'              => 'VARCHAR(500) NULL',
            'repository_url'        => 'VARCHAR(500) NULL',
            'drive_folder_url'      => 'VARCHAR(500) NULL',
            'maintenance_plan_type' => 'VARCHAR(50) NULL',
            'sla_priority'          => "VARCHAR(30) DEFAULT 'medium'",
            'whm_account_ref'       => 'VARCHAR(100) NULL',
            'whm_server_id'         => 'INT NULL',
            'whm_plan'              => 'VARCHAR(100) NULL',
            'deleted_at'            => 'DATETIME NULL',
        ],
    ];

    foreach ($tableCols as $table => $cols) {
        try {
            $existing = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($cols as $col => $def) {
                if (!in_array($col, $existing, true)) {
                    $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}");
                }
            }
        } catch (Throwable $e) {}
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$alreadyInstalled) {
    $dbHost = trim((string)($_POST['db_host'] ?? 'localhost'));
    $dbPort = trim((string)($_POST['db_port'] ?? '3306')) ?: '3306';
    $dbName = trim((string)($_POST['db_name'] ?? ''));
    $dbUser = trim((string)($_POST['db_user'] ?? ''));
    $dbPass = (string)($_POST['db_pass'] ?? '');
    $appUrl = rtrim(trim((string)($_POST['app_url'] ?? $defaultAppUrl)), '/');

    $companyName = trim((string)($_POST['company_name'] ?? 'Minha Agência'));
    $adminName   = trim((string)($_POST['admin_name'] ?? 'Administrador'));
    $adminEmail  = trim((string)($_POST['admin_email'] ?? ''));
    $adminPass   = (string)($_POST['admin_pass'] ?? '');

    if ($dbHost === '' || $dbName === '' || $dbUser === '' || $adminEmail === '' || strlen($adminPass) < 6) {
        $installError = 'Preencha todos os campos obrigatórios (senha do admin com mínimo de 6 caracteres).';
    } elseif (!file_exists($schemaPath)) {
        $installError = 'Arquivo database/schema.sql não encontrado. Exporte a estrutura limpa do banco para database/schema.sql antes de instalar.';
    } else {
        try {
            // 1. Conectar no banco informado
            $dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
            $pdo = new PDO($dsn, $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ]);
            $pdo->exec("SET NAMES utf8mb4");

            // 2. Importar estrutura base + módulos + migrations em 3 passadas
            // (1: CREATE TABLE; 2: ALTER TABLE; 3: CREATE INDEX, INSERT, seeds)
            importSqlSchema($pdo, $schemaPath, 'all');

            $extraSqlFiles = array_merge(
                glob($rootDir . '/database/*.sql') ?: [],
                glob($rootDir . '/migrations/*.sql') ?: []
            );
            sort($extraSqlFiles);
            foreach (['tables_only', 'alters_only', 'rest'] as $passMode) {
                foreach ($extraSqlFiles as $sqlFile) {
                    if (realpath($sqlFile) === realpath($schemaPath)) continue;
                    importSqlSchema($pdo, $sqlFile, $passMode);
                }
            }

            // 3. Garantir tabelas e agentes do Agência 360 IA + colunas evolutivas essenciais
            if (file_exists($rootDir . '/classes/Agency360Schema.php')) {
                require_once $rootDir . '/classes/Agency360Schema.php';
                Agency360Schema::ensure($pdo);
            }
            ensureCoreInstallerColumns($pdo);

            // 4. Criar diretórios necessários
            foreach (['uploads', 'logs', 'uploads/agency360', 'config'] as $dir) {
                $abs = $rootDir . '/' . $dir;
                if (!is_dir($abs)) {
                    @mkdir($abs, 0755, true);
                }
            }

            // 5. Configurar empresa em app_settings (se a tabela existir)
            try {
                $hasSettings = (bool)$pdo->query("SHOW TABLES LIKE 'app_settings'")->fetchColumn();
                if ($hasSettings) {
                    $stSet = $pdo->prepare("
                        INSERT INTO app_settings (setting_key, setting_value)
                        VALUES (?, ?)
                        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
                    ");
                    $stSet->execute(['company_name', $companyName]);
                    $stSet->execute(['company_email', $adminEmail]);
                }
            } catch (Throwable $eS) {}

            // 6. Criar Administrador inicial
            $hash = password_hash($adminPass, PASSWORD_DEFAULT);
            $stChk = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $stChk->execute([$adminEmail]);
            $existingId = $stChk->fetchColumn();
            if ($existingId) {
                $pdo->prepare("UPDATE users SET name = ?, password = ?, role = 'admin', status = 'active' WHERE id = ?")
                    ->execute([$adminName, $hash, $existingId]);
            } else {
                $pdo->prepare("INSERT INTO users (name, email, password, role, status, created_at) VALUES (?, ?, ?, 'admin', 'active', NOW())")
                    ->execute([$adminName, $adminEmail, $hash]);
            }

            // 7. Gerar .env limpo
            $appSecret = bin2hex(random_bytes(32));
            $envContent = "# Configuração gerada pelo instalador em " . date('Y-m-d H:i:s') . "\n"
                . "APP_ENV=production\n"
                . "APP_DEBUG=false\n"
                . "APP_URL={$appUrl}\n"
                . "APP_SECRET={$appSecret}\n"
                . "SESSION_LIFETIME=43200\n\n"
                . "DB_HOST={$dbHost}\n"
                . "DB_PORT={$dbPort}\n"
                . "DB_NAME={$dbName}\n"
                . "DB_USER={$dbUser}\n"
                . "DB_PASS={$dbPass}\n"
                . "DB_CHARSET=utf8mb4\n";

            if (@file_put_contents($envPath, $envContent) === false) {
                throw new Exception('Não foi possível gravar o arquivo .env na raiz. Verifique as permissões da pasta.');
            }

            // 8. Travar instalador
            @file_put_contents($lockPath, "Installed at " . date('c') . " by {$adminEmail}\n");
            $installSuccess = true;
        } catch (Throwable $e) {
            $installError = $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Instalação do Painel CRM & Agência 360</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-slate-950 min-h-screen flex items-center justify-center p-4 font-sans text-slate-900">

    <div class="w-full max-w-2xl bg-white rounded-3xl shadow-2xl overflow-hidden border border-slate-800/30">
        <!-- Header -->
        <div class="bg-gradient-to-r from-blue-900 via-indigo-900 to-purple-900 px-8 py-6 text-white flex items-center justify-between">
            <div>
                <span class="text-[11px] font-bold uppercase tracking-widest text-blue-200">Instalador Rápido</span>
                <h1 class="text-2xl font-extrabold mt-0.5">Painel CRM & Agência 360</h1>
                <p class="text-xs text-blue-100/80 mt-1">Configuração limpa em 1 passo — estilo WordPress</p>
            </div>
            <div class="w-12 h-12 rounded-2xl bg-white/10 border border-white/20 flex items-center justify-center text-2xl">
                <i class="fas fa-rocket text-blue-300"></i>
            </div>
        </div>

        <div class="p-8 space-y-6">
            <?php if ($installSuccess): ?>
                <div class="bg-emerald-50 border border-emerald-200 rounded-2xl p-6 text-center space-y-4">
                    <div class="w-16 h-16 rounded-full bg-emerald-500 text-white flex items-center justify-center text-2xl mx-auto shadow-lg">
                        <i class="fas fa-check"></i>
                    </div>
                    <h2 class="text-xl font-extrabold text-emerald-950">Instalação concluída com sucesso!</h2>
                    <p class="text-sm text-emerald-800">O banco de dados foi montado, o arquivo <code>.env</code> foi criado e o instalador já foi travado por segurança.</p>
                    <div class="pt-2 flex flex-col sm:flex-row gap-3 justify-center">
                        <a href="login.php" class="px-6 py-3 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-sm shadow transition">
                            <i class="fas fa-sign-in-alt mr-2"></i>Acessar o Painel (/login)
                        </a>
                    </div>
                    <p class="text-xs text-slate-500 pt-2">Dica de segurança: você também pode remover o arquivo <code>install.php</code> do servidor após o primeiro acesso.</p>
                </div>

            <?php elseif ($alreadyInstalled): ?>
                <div class="bg-amber-50 border border-amber-200 rounded-2xl p-6 text-center space-y-3">
                    <i class="fas fa-lock text-3xl text-amber-600"></i>
                    <h2 class="text-lg font-extrabold text-amber-950">Sistema já instalado</h2>
                    <p class="text-sm text-amber-800">Já existe uma instalação configurada neste servidor. Por segurança, o instalador está bloqueado.</p>
                    <a href="login.php" class="inline-block mt-2 px-6 py-2.5 rounded-xl bg-slate-900 hover:bg-black text-white font-bold text-sm transition">
                        Ir para o Login
                    </a>
                </div>

            <?php else: ?>
                <!-- Checklist de Requisitos -->
                <div class="bg-slate-50 border border-slate-200 rounded-2xl p-4 space-y-2">
                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-500 mb-2">1. Verificação do Servidor</h3>
                    <?php foreach ($checks as $chk): ?>
                        <div class="flex items-center justify-between text-xs py-1">
                            <span class="text-slate-700 font-medium"><?= htmlspecialchars($chk['label']) ?></span>
                            <?php if ($chk['ok']): ?>
                                <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 font-bold"><i class="fas fa-check mr-1"></i>OK</span>
                            <?php else: ?>
                                <span class="px-2 py-0.5 rounded-full bg-rose-100 text-rose-800 font-bold"><i class="fas fa-times mr-1"></i>Pendente</span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php if (!$checks['schema_sql']['ok']): ?>
                    <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 text-xs text-amber-900 space-y-1">
                        <p class="font-bold"><i class="fas fa-database mr-1"></i>Falta o arquivo <code>database/schema.sql</code></p>
                        <p>No phpMyAdmin do painel atual, acesse <strong>Exportar → Personalizado → Formato: SQL → Apenas estrutura</strong> e salve o arquivo em <code>database/schema.sql</code> antes de rodar a instalação.</p>
                    </div>
                <?php endif; ?>

                <?php if ($installError): ?>
                    <div class="bg-rose-50 border border-rose-200 rounded-xl p-4 text-xs text-rose-800 font-medium">
                        <strong>Erro na instalação:</strong> <?= htmlspecialchars($installError) ?>
                    </div>
                <?php endif; ?>

                <form method="POST" class="space-y-5">
                    <!-- Banco de Dados -->
                    <div class="space-y-3">
                        <div class="flex items-center justify-between">
                            <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-500">2. Conexão com o Banco MySQL</h3>
                            <button type="button" onclick="testarBanco()" class="px-3 py-1 rounded-lg bg-slate-200 hover:bg-slate-300 text-slate-800 text-xs font-bold transition">
                                <i class="fas fa-plug mr-1"></i>Testar Conexão
                            </button>
                        </div>
                        <div id="dbTestStatus" class="hidden text-xs rounded-lg px-3 py-2"></div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div class="sm:col-span-2">
                                <label class="block text-xs font-bold text-slate-700 mb-1">Host MySQL *</label>
                                <input type="text" name="db_host" id="db_host" value="<?= htmlspecialchars($_POST['db_host'] ?? 'localhost') ?>" required class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Porta</label>
                                <input type="text" name="db_port" id="db_port" value="<?= htmlspecialchars($_POST['db_port'] ?? '3306') ?>" class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm">
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Nome do Banco *</label>
                                <input type="text" name="db_name" id="db_name" value="<?= htmlspecialchars($_POST['db_name'] ?? '') ?>" placeholder="usuario_crm" required class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Usuário MySQL *</label>
                                <input type="text" name="db_user" id="db_user" value="<?= htmlspecialchars($_POST['db_user'] ?? '') ?>" placeholder="usuario_db" required class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Senha MySQL</label>
                                <input type="password" name="db_pass" id="db_pass" value="" class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm">
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1">URL do Sistema *</label>
                            <input type="url" name="app_url" value="<?= htmlspecialchars($_POST['app_url'] ?? $defaultAppUrl) ?>" required class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm font-mono">
                        </div>
                    </div>

                    <!-- Empresa & Admin -->
                    <div class="space-y-3 pt-4 border-t border-slate-200">
                        <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-500">3. Empresa & Administrador Inicial</h3>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Nome da Empresa / Agência *</label>
                                <input type="text" name="company_name" value="<?= htmlspecialchars($_POST['company_name'] ?? '') ?>" placeholder="Ex: Minha Agência Digital" required class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Nome do Administrador *</label>
                                <input type="text" name="admin_name" value="<?= htmlspecialchars($_POST['admin_name'] ?? '') ?>" placeholder="Seu nome" required class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">E-mail de Login *</label>
                                <input type="email" name="admin_email" value="<?= htmlspecialchars($_POST['admin_email'] ?? '') ?>" placeholder="admin@empresa.com.br" required class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Senha de Acesso * <span class="font-normal text-slate-400">(mín. 6)</span></label>
                                <input type="password" name="admin_pass" minlength="6" required class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm">
                            </div>
                        </div>
                    </div>

                    <button type="submit" <?= !$allChecksOk ? 'disabled' : '' ?>
                            class="w-full py-3.5 rounded-xl bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-500 hover:to-indigo-500 disabled:opacity-40 text-white font-extrabold text-sm shadow-lg transition">
                        <i class="fas fa-magic mr-2"></i>Instalar Sistema Agora
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <script>
        async function testarBanco() {
            const box = document.getElementById('dbTestStatus');
            box.className = 'text-xs rounded-lg px-3 py-2 bg-blue-50 text-blue-700 border border-blue-200';
            box.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i>Testando conexão...';
            box.classList.remove('hidden');

            try {
                const res = await fetch('install.php?action=test_db', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        db_host: document.getElementById('db_host').value,
                        db_port: document.getElementById('db_port').value,
                        db_name: document.getElementById('db_name').value,
                        db_user: document.getElementById('db_user').value,
                        db_pass: document.getElementById('db_pass').value
                    })
                });
                const data = await res.json();
                box.className = 'text-xs rounded-lg px-3 py-2 border ' + (data.success ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-rose-50 text-rose-800 border-rose-200');
                box.textContent = data.message;
            } catch (err) {
                box.className = 'text-xs rounded-lg px-3 py-2 bg-rose-50 text-rose-800 border border-rose-200';
                box.textContent = 'Erro de rede ao testar conexão.';
            }
        }
    </script>
</body>
</html>
