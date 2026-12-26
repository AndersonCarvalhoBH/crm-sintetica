<?php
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
require_once __DIR__ . '/config/recaptcha.php';

$appSettings = [];
try {
   $pdoSet = Database::getInstance()->getConnection();
   try {
       $stmtSet = $pdoSet->query("SELECT `key`, `value` FROM app_settings");
       while($row = $stmtSet->fetch(PDO::FETCH_ASSOC)){
           $appSettings[$row['key']] = $row['value'];
       }
   } catch (Throwable $eCol) {
       $stmtSet = $pdoSet->query("SELECT setting_key, setting_value FROM app_settings");
       while($row = $stmtSet->fetch(PDO::FETCH_ASSOC)){
           $appSettings[$row['setting_key']] = $row['setting_value'];
       }
   }
} catch(Exception $e){}
$companyLogo = !empty($appSettings['company_logo']) ? $appSettings['company_logo'] : 'assets/brand/sintetica-branco.svg';
$companyName = !empty($appSettings['company_name']) ? $appSettings['company_name'] : 'SINTETICA Solutions';

$erro = '';
$sucesso = '';


$recaptchaConfig = loadRecaptchaConfig();
if (!empty($appSettings['recaptcha.site_key']) && !empty($appSettings['recaptcha.secret_key'])) {
    $recaptchaConfig['site_key'] = trim($appSettings['recaptcha.site_key']);
    $recaptchaConfig['secret_key'] = trim($appSettings['recaptcha.secret_key']);
    if (!empty($appSettings['recaptcha.version'])) {
        $recaptchaConfig['version'] = trim($appSettings['recaptcha.version']);
    }
}
$recaptchaEnabled = !empty($recaptchaConfig['site_key']) && !empty($recaptchaConfig['secret_key']);

// Processar login
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $senha = $_POST['password'] ?? '';
    
    if (empty($email) || empty($senha)) {
        $erro = 'Por favor, preencha todos os campos';
    } else {
        if ($recaptchaEnabled) {
            $token = $_POST['recaptcha_token'] ?? ($_POST['g-recaptcha-response'] ?? '');
            $check = validateRecaptcha($recaptchaConfig, $token, 'login');
            if (!$check['ok']) {
                $erro = 'Falha na verificacao do reCAPTCHA.';
            }
        }

        if ($erro === '') {
        try {
            $pdo = Database::getInstance()->getConnection();
            
            $stmt = $pdo->prepare("SELECT id, name, email, password, role FROM users WHERE email = ? LIMIT 1");
            $stmt->execute([$email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$user) {
                $erro = 'Usuário não encontrado. Verifique o e-mail digitado.';
            } else {
                // Verificar senha
                if (password_verify($senha, $user['password'])) {
                    // BLOQUEIO DE CLIENTES (Área interna apenas)
                    if ($user['role'] === 'client') {
                        $erro = 'Acesso negado. Clientes devem acessar pela <a href="login_cliente" class="underline font-bold hover:text-red-800">Área do Cliente</a>.';
                    } else {
                        // Login bem-sucedido: Admin, Suporte, etc.
                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['user_name'] = $user['name'];
                        $_SESSION['user_email'] = $user['email'];
                        $_SESSION['role'] = $user['role'];
                        $_SESSION['last_activity'] = time();

                        // LOG LOGIN
                        try {
                            require_once __DIR__ . '/classes/Logger.php';
                            $logger = new Logger($pdo);
                            $typeLog = ($user['role'] === 'admin' || $user['role'] === 'support') ? 'LOGIN_TEAM' : 'LOGIN_CLIENT';
                            $logger->log('success', $typeLog, 'Login realizado com sucesso', ['email' => $email, 'role' => $user['role']], $user['id'], $user['name']);
                        } catch (Exception $e) {}
                        
                        // Redirecionar baseado no role
                        if ($user['role'] === 'admin') {
                            header('Location: admin');
                            exit;
                        } else {
                            // Outros users internos
                            header('Location: dashboard_cliente');
                            exit;
                        }
                    }
                } else {
                    $erro = 'Senha incorreta. Tente novamente.';
                    // LOG FAIL
                    try {
                        require_once __DIR__ . '/classes/Logger.php';
                        $logger = new Logger($pdo);
                        $logger->log('warning', 'LOGIN_FAIL', 'Tentativa de login falhou (Senha incorreta)', ['email' => $email]);
                    } catch (Exception $e) {}
                }
            }
        } catch (PDOException $e) {
            $erro = 'Erro de conexão com o banco de dados.';
            error_log($e->getMessage());
        } catch (Exception $e) {
            $erro = 'Erro ao processar login.';
            error_log($e->getMessage());
        }
        }
    }
}

// Logout
if (isset($_GET['logout'])) {
    session_destroy();
    $sucesso = 'Logout realizado com sucesso!';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - <?= htmlspecialchars($companyName) ?></title>
    <link rel="icon" href="assets/brand/favicon.ico" type="image/x-icon">
    <meta name="theme-color" content="#000000">
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body {
            font-family: 'Archivo', system-ui, sans-serif;
            background-color: #000000;
            background-image:
                radial-gradient(ellipse 70% 50% at 50% -10%, rgba(168, 85, 247, 0.22), transparent 70%),
                radial-gradient(ellipse 50% 40% at 85% 95%, rgba(124, 58, 237, 0.12), transparent 70%);
        }
    </style>
</head>
<body class="min-h-screen flex items-center justify-center p-4 text-white">
    <div class="bg-[#111114] rounded-2xl shadow-2xl border border-white/10 w-full max-w-md p-8">
        <!-- Logo -->
        <div class="text-center mb-8">
            <div class="inline-flex items-center justify-center mb-4 overflow-hidden px-2" style="width: 15rem; height: 4.5rem;">
                <?php if(!empty($companyLogo)): ?>
                    <img src="<?= htmlspecialchars($companyLogo) ?>" class="w-full h-full object-contain" alt="<?= htmlspecialchars($companyName) ?>">
                <?php else: ?>
                    <div class="w-full h-full bg-gradient-to-br from-violet-600 to-purple-600 flex items-center justify-center rounded-xl">
                        <i class="fas fa-bolt text-white text-4xl"></i>
                    </div>
                <?php endif; ?>
            </div>
            <p class="text-purple-400 text-xs uppercase tracking-[0.18em] font-semibold mt-1">Painel CRM • Acesso Administrativo</p>
        </div>

        <!-- Mensagem de Sucesso -->
        <?php if ($sucesso): ?>
            <div class="bg-green-50 border-l-4 border-green-500 text-green-700 px-4 py-3 rounded-lg mb-6" role="alert">
                <div class="flex items-center">
                    <i class="fas fa-check-circle mr-3 text-green-500"></i>
                    <span><?= htmlspecialchars($sucesso) ?></span>
                </div>
            </div>
        <?php endif; ?>

        <!-- Mensagem de Erro -->
        <?php if ($erro): ?>
            <div class="bg-red-50 border-l-4 border-red-500 text-red-700 px-4 py-3 rounded-lg mb-6" role="alert">
                <div class="flex items-start">
                    <i class="fas fa-exclamation-circle mr-3 text-red-500 mt-0.5"></i>
                    <div class="flex-1">
                        <p class="font-semibold mb-1">Erro no Login</p>
                        <p class="text-sm"><?= $erro /* Allowed HTML for link */ ?></p>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- Formulário -->
        <form method="POST" class="space-y-5">
            <input type="hidden" name="recaptcha_token" id="recaptcha_token">
            <div>
                <label for="email" class="block text-xs font-semibold uppercase tracking-wider text-zinc-400 mb-2">
                    <i class="fas fa-envelope text-purple-400 mr-2"></i>E-mail
                </label>
                <input 
                    type="email" 
                    id="email" 
                    name="email" 
                    required
                    autocomplete="email"
                    class="w-full px-4 py-3 bg-[#17171c] border border-white/10 text-white placeholder-zinc-500 rounded-lg focus:ring-2 focus:ring-purple-500 focus:border-purple-500 outline-none transition"
                    placeholder="seu@email.com"
                    value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
                >
            </div>

            <div>
                <label for="password" class="block text-xs font-semibold uppercase tracking-wider text-zinc-400 mb-2">
                    <i class="fas fa-lock text-purple-400 mr-2"></i>Senha
                </label>
                <div class="relative">
                    <input 
                        type="password" 
                        id="password" 
                        name="password" 
                        required
                        autocomplete="current-password"
                        class="w-full px-4 py-3 bg-[#17171c] border border-white/10 text-white placeholder-zinc-500 rounded-lg focus:ring-2 focus:ring-purple-500 focus:border-purple-500 outline-none transition pr-12"
                        placeholder="••••••••"
                    >
                    <button 
                        type="button" 
                        onclick="togglePassword()"
                        class="absolute right-3 top-1/2 -translate-y-1/2 text-zinc-400 hover:text-purple-400 transition"
                        title="Mostrar/Ocultar senha"
                    >
                        <i class="fas fa-eye" id="toggleIcon"></i>
                    </button>
                </div>
            </div>

            <!-- Lembrar-me e Esqueci senha -->
            <div class="flex items-center justify-between">
                <label class="flex items-center cursor-pointer">
                    <input type="checkbox" name="remember" class="w-4 h-4 accent-purple-500 bg-[#17171c] border-white/20 rounded focus:ring-purple-500">
                    <span class="ml-2 text-sm text-zinc-400">Salvar senha</span>
                </label>
                <a href="forgot_password" class="text-sm text-purple-400 hover:text-purple-300 hover:underline">
                    Esqueci minha senha
                </a>
            </div>


            <?php if ($recaptchaEnabled && $recaptchaConfig['version'] !== 'v3'): ?>
                <div class="pt-2">
                    <div id="recaptcha-container" class="g-recaptcha" data-sitekey="<?= htmlspecialchars($recaptchaConfig['site_key']) ?>"<?= $recaptchaConfig['version'] === 'v2-invisible' ? ' data-size="invisible"' : '' ?>></div>
                </div>
            <?php endif; ?>

            <button 
                type="submit"
                class="w-full bg-gradient-to-r from-violet-600 to-purple-600 text-white font-semibold py-3 rounded-lg hover:from-violet-500 hover:to-purple-500 transition duration-200 shadow-lg shadow-purple-500/25"
            >
                <i class="fas fa-sign-in-alt mr-2"></i>Entrar no Sistema
            </button>
        </form>

        <!-- Footer -->
        <div class="mt-6 text-center">
            <p class="text-xs text-zinc-500">
                <i class="fas fa-shield-alt mr-1 text-purple-400"></i><?= htmlspecialchars($companyName) ?> &bull; Criptografia SSL
            </p>
        </div>
    </div>


    <?php if ($recaptchaEnabled): ?>
        <?php if ($recaptchaConfig['version'] === 'v3'): ?>
            <script src="https://www.google.com/recaptcha/api.js?render=<?= htmlspecialchars($recaptchaConfig['site_key']) ?>"></script>
        <?php else: ?>
            <script src="https://www.google.com/recaptcha/api.js" async defer></script>
        <?php endif; ?>
    <?php endif; ?>

    <script>
        const recaptchaEnabled = <?= $recaptchaEnabled ? 'true' : 'false' ?>;
        const recaptchaVersion = "<?= htmlspecialchars($recaptchaConfig['version']) ?>";
        const recaptchaSiteKey = "<?= htmlspecialchars($recaptchaConfig['site_key']) ?>";
        const loginForm = document.querySelector('form');

        function handleRecaptchaSubmit(event) {
            if (!recaptchaEnabled) {
                return;
            }

            if (recaptchaVersion === 'v3' && window.grecaptcha) {
                event.preventDefault();
                grecaptcha.execute(recaptchaSiteKey, { action: 'login' }).then(function(token) {
                    const input = document.getElementById('recaptcha_token');
                    if (input) input.value = token;
                    loginForm.submit();
                });
            } else if (recaptchaVersion === 'v2-invisible' && window.grecaptcha) {
                event.preventDefault();
                grecaptcha.execute();
            }
        }

        if (loginForm) {
            loginForm.addEventListener('submit', handleRecaptchaSubmit);
        }
    </script>

    <script>
        function togglePassword() {
            const passwordInput = document.getElementById('password');
            const toggleIcon = document.getElementById('toggleIcon');
            
            if (passwordInput.type === 'password') {
                passwordInput.type = 'text';
                toggleIcon.classList.remove('fa-eye');
                toggleIcon.classList.add('fa-eye-slash');
            } else {
                passwordInput.type = 'password';
                toggleIcon.classList.remove('fa-eye-slash');
                toggleIcon.classList.add('fa-eye');
            }
        }
    </script>
</body>
</html>
