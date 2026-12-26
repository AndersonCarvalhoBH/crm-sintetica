<?php
// Login Cliente - Enhanced for Stability (12h session)
ini_set('session.gc_maxlifetime', '43200');
session_set_cookie_params([
    'lifetime' => 43200,
    'path'     => '/',
    'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'httponly' => true,
    'samesite' => 'Lax'
]);
session_start();

require_once __DIR__ . '/config/database.php';

/**
 * Dispara client.login_new na primeira vez que um dispositivo (cookie de longa duração,
 * não IP) é visto para este usuário. Cria a tabela na primeira execução se necessário.
 */
function checkAndNotifyNewDevice(PDO $pdo, array $user) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS client_known_devices (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        device_token CHAR(64) NOT NULL,
        first_seen_at DATETIME NOT NULL,
        last_seen_at DATETIME NOT NULL,
        UNIQUE KEY uniq_user_device (user_id, device_token),
        INDEX idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $cookieName = 'cdid';
    $token = $_COOKIE[$cookieName] ?? '';

    if ($token) {
        $stmt = $pdo->prepare("SELECT id FROM client_known_devices WHERE user_id = ? AND device_token = ?");
        $stmt->execute([$user['id'], $token]);
        if ($stmt->fetchColumn()) {
            $pdo->prepare("UPDATE client_known_devices SET last_seen_at = NOW() WHERE user_id = ? AND device_token = ?")
                ->execute([$user['id'], $token]);
            return;
        }
    }

    // Dispositivo novo (ou nunca visto para este usuário): registra e avisa o cliente
    $token = bin2hex(random_bytes(32));
    setcookie($cookieName, $token, [
        'expires' => time() + 60 * 60 * 24 * 365,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    $pdo->prepare("INSERT INTO client_known_devices (user_id, device_token, first_seen_at, last_seen_at) VALUES (?, ?, NOW(), NOW())")
        ->execute([$user['id'], $token]);

    if (!empty($user['email'])) {
        require_once __DIR__ . '/helpers/automation_helper.php';
        if (function_exists('triggerAutomation')) {
            triggerAutomation('client.login_new', [
                'client' => ['id' => $user['client_id'] ?? null, 'name' => $user['client_name'] ?? $user['name'], 'email' => $user['email']],
                'email' => $user['email'],
                'data_login' => date('d/m/Y H:i')
            ]);
        }
    }
}

// Load Settings
$appSettings = [];
try {
   $pdoSet = Database::getInstance()->getConnection();
   $stmtSet = $pdoSet->query("SELECT setting_key, setting_value FROM app_settings");
   while($row = $stmtSet->fetch(PDO::FETCH_ASSOC)){
       $appSettings[$row['setting_key']] = $row['setting_value'];
   }
} catch(Exception $e){}
$companyLogo = $appSettings['company_logo'] ?? '';
$companyName = $appSettings['company_name'] ?? '3 Pixel Design';

// Logout Logic
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: login_cliente');
    exit;
}

// Redirect if already logged in
if (isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === 'client') {
    header('Location: dashboard_cliente_enhanced');
    exit;
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    
    if (empty($email) || empty($password)) {
        $error = 'Por favor, preencha todos os campos';
    } else {
        try {
            $pdo = Database::getInstance()->getConnection();
            
            // Explicit Connection Check
            if (!$pdo) {
                throw new Exception("Falha na conexão com banco de dados");
            }
            
            // Buscar usuário por email
            $stmt = $pdo->prepare("
                SELECT u.*, c.id as client_id, c.name as client_name, c.merged_into_client_id 
                FROM users u
                LEFT JOIN clients c ON c.user_id = u.id
                WHERE u.email = ? AND u.role = 'client'
                LIMIT 1
            ");
            $stmt->execute([$email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
            $authenticated = false;
            if ($user && password_verify($password, $user['password'])) {
                $authenticated = true;
            } else {
                // Tentar autenticar via client_users (sub-usuários e contatos)
                try {
                    $stmtCu = $pdo->prepare("
                        SELECT cu.*, c.name as client_name, c.merged_into_client_id 
                        FROM client_users cu
                        INNER JOIN clients c ON c.id = cu.client_id
                        WHERE cu.email = ? AND cu.is_active = 1
                        LIMIT 1
                    ");
                    $stmtCu->execute([$email]);
                    $cuUser = $stmtCu->fetch(PDO::FETCH_ASSOC);

                    if ($cuUser && password_verify($password, $cuUser['password'])) {
                        $authenticated = true;
                        $user = [
                            'id' => !empty($user['id']) ? $user['id'] : $cuUser['id'],
                            'name' => $cuUser['name'],
                            'email' => $cuUser['email'],
                            'client_id' => $cuUser['client_id'],
                            'client_name' => $cuUser['client_name'],
                            'client_role' => $cuUser['role'] ?? 'principal',
                            'merged_into_client_id' => $cuUser['merged_into_client_id'] ?? null
                        ];
                        try {
                            $pdo->prepare("UPDATE client_users SET last_login = NOW() WHERE id = ?")->execute([$cuUser['id']]);
                        } catch (Exception $e) {}
                    }
                } catch (Exception $e) {
                    // Ignora falha de verificação em client_users
                }
            }

            if ($authenticated && !empty($user)) {
                // Login bem-sucedido
                session_regenerate_id(true); // Prevents session fixation
                
                $resolvedClientId = !empty($user['merged_into_client_id']) ? (int)$user['merged_into_client_id'] : (int)$user['client_id'];
                $clientName = $user['client_name'];
                if (!empty($user['merged_into_client_id'])) {
                    $stmtM = $pdo->prepare("SELECT name FROM clients WHERE id = ?");
                    $stmtM->execute([$resolvedClientId]);
                    $clientName = $stmtM->fetchColumn() ?: $clientName;
                }

                $_SESSION['user_id'] = $user['id'];
                $_SESSION['role'] = 'client';
                $_SESSION['client_role'] = strtolower(trim($user['client_role'] ?? 'principal'));
                $_SESSION['client_id'] = $resolvedClientId;
                $_SESSION['client_name'] = $clientName;
                $_SESSION['user_name'] = $user['name'];
                $_SESSION['user_email'] = $user['email'];
                
                // Atualizar último login
                try {
                    $stmt = $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?");
                    $stmt->execute([$user['id']]);

                    // Log Login Event
                    require_once __DIR__ . '/classes/Logger.php';
                    $logger = new Logger($pdo);
                    $logger->log('success', 'LOGIN_CLIENT', 'Cliente realizou login com sucesso', ['email' => $email], $user['id'], $user['name']);

                } catch (Exception $e) { /* Ignore benign error */ }

                // Detecção de novo dispositivo (por cookie, não por IP — IP residencial muda o
                // tempo todo e dispararia o aviso em quase todo login).
                try {
                    checkAndNotifyNewDevice($pdo, $user);
                } catch (Exception $e) { /* Ignore benign error */ }

                header('Location: dashboard_cliente_enhanced');
                exit;
            } else {
                $error = 'Email ou senha incorretos';
                // Log Failed Login
                try {
                    require_once __DIR__ . '/classes/Logger.php';
                    $logger = new Logger($pdo);
                    $logger->log('warning', 'LOGIN_CLIENT', 'Tentativa de login falhou', ['email' => $email]);
                } catch(Exception $e){}
            }
        } catch (Exception $e) {
            $error = 'Erro ao processar login. Tente novamente.';
            error_log('Login Error: ' . $e->getMessage());
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Portal do Cliente | <?= htmlspecialchars($companyName) ?></title>
    <link rel="icon" href="assets/brand/favicon.ico" type="image/x-icon">
    <meta name="theme-color" content="#000000">
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Archivo', system-ui, sans-serif; }
        .gradient-bg {
            background-color: #000000;
            background-image:
                radial-gradient(ellipse 70% 50% at 50% -10%, rgba(168, 85, 247, 0.22), transparent 70%),
                radial-gradient(ellipse 50% 40% at 85% 95%, rgba(124, 58, 237, 0.12), transparent 70%);
        }
        .glass-effect { background: #111114; backdrop-filter: blur(12px); }
    </style>
</head>
<body class="gradient-bg min-h-screen flex items-center justify-center p-4 font-sans text-white">
    
    <div class="w-full max-w-md animate-fade-in-down">
        <!-- Card -->
        <div class="glass-effect rounded-3xl shadow-2xl p-8 border border-white/10">
            <!-- Logo Inside Card -->
            <div class="text-center mb-6">
                <div class="inline-flex items-center justify-center mb-3 overflow-hidden px-2" style="max-width: 15rem; height: 4.5rem;">
                    <?php $clientLoginLogo = !empty($companyLogo) ? $companyLogo : 'assets/brand/sintetica-branco.svg'; ?>
                    <img src="<?= htmlspecialchars($clientLoginLogo) ?>" class="w-full h-full object-contain" alt="<?= htmlspecialchars($companyName ?: 'SINTETICA Solutions') ?>">
                </div>
                <p class="text-purple-400 text-xs uppercase tracking-[0.18em] font-semibold">Portal do Cliente</p>
                <p class="text-zinc-400 text-sm mt-1">Bem-vindo de volta ao seu portal</p>
            </div>
            
            <?php if ($error): ?>
                <div class="bg-red-500/10 border border-red-500/30 text-red-300 px-4 py-3 rounded-xl mb-6 flex items-center shadow-sm text-sm font-medium">
                    <i class="fas fa-exclamation-circle mr-2 text-lg text-red-400"></i>
                    <span><?= htmlspecialchars($error) ?></span>
                </div>
            <?php endif; ?>
            
            <form method="POST" action="login_cliente.php" class="space-y-5">
                <div>
                    <label class="block text-xs font-bold text-zinc-400 uppercase mb-2 ml-1">Email</label>
                    <div class="relative">
                        <div class="absolute inset-y-0 left-0 pl-4 flex items-center pointer-events-none">
                            <i class="fas fa-envelope text-purple-400"></i>
                        </div>
                        <input type="email" name="email" required 
                           class="w-full pl-11 pr-4 py-3 bg-[#17171c] border border-white/10 rounded-xl focus:ring-2 focus:ring-purple-500 focus:border-purple-500 outline-none transition text-white placeholder-zinc-500"
                           placeholder="seu@email.com"
                           value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-zinc-400 uppercase mb-2 ml-1">Senha</label>
                    <div class="relative">
                        <div class="absolute inset-y-0 left-0 pl-4 flex items-center pointer-events-none">
                            <i class="fas fa-lock text-purple-400"></i>
                        </div>
                        <input type="password" id="password" name="password" required 
                           class="w-full pl-11 pr-12 py-3 bg-[#17171c] border border-white/10 rounded-xl focus:ring-2 focus:ring-purple-500 focus:border-purple-500 outline-none transition text-white placeholder-zinc-500"
                           placeholder="••••••••">
                        <button type="button" onclick="togglePassword()" class="absolute right-4 top-3.5 text-zinc-400 hover:text-purple-400 transition">
                            <i class="fas fa-eye" id="toggleIcon"></i>
                        </button>
                    </div>
                </div>

                <div class="flex items-center justify-between pt-2">
                    <label class="flex items-center cursor-pointer">
                        <input type="checkbox" name="remember" class="w-4 h-4 accent-purple-500 bg-[#17171c] border-white/20 rounded focus:ring-purple-500">
                        <span class="ml-2 text-sm text-zinc-400">Lembrar-me</span>
                    </label>
                    <a href="forgot_password_cliente" class="text-sm text-purple-400 hover:text-purple-300 font-bold">Esqueceu a senha?</a>
                </div>

                <button type="submit" class="w-full bg-gradient-to-r from-violet-600 to-purple-600 text-white py-4 rounded-xl font-bold hover:from-violet-500 hover:to-purple-500 transition shadow-lg shadow-purple-500/25 transform hover:-translate-y-0.5 duration-200 text-base">
                    Entrar na Plataforma
                </button>
                
                <p class="text-center mt-6 text-sm text-zinc-400">
                    Ainda não tem conta? <a href="cadastro" class="text-purple-400 font-bold hover:underline">Registre-se agora</a>
                </p>
            </form>
            
            <!-- Rodapé dentro do card -->
            <p class="text-center mt-6 text-zinc-500 text-xs">
                &copy; <?= date('Y') ?> <?= htmlspecialchars($companyName ?: 'SINTETICA Solutions') ?>
            </p>
        </div>
    </div>

    <script>
        function togglePassword() {
            const input = document.getElementById('password');
            const icon = document.getElementById('toggleIcon');
            if (input.type === 'password') {
                input.type = 'text';
                icon.className = 'fas fa-eye-slash';
            } else {
                input.type = 'password';
                icon.className = 'fas fa-eye';
            }
        }
    </script>
</body>
</html>
