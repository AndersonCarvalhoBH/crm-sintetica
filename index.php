<?php
session_start();

require_once __DIR__ . '/config/database.php';
$appSettings = [];
try {
   $pdoSet = Database::getInstance()->getConnection();
   $stmtSet = $pdoSet->query("SELECT setting_key, setting_value FROM app_settings");
   while($row = $stmtSet->fetch(PDO::FETCH_ASSOC)){
       $appSettings[$row['setting_key']] = $row['setting_value'];
   }
} catch(Throwable $e){
   try {
       $stmtSet = $pdoSet->query("SELECT `key`, `value` FROM app_settings");
       while($row = $stmtSet->fetch(PDO::FETCH_ASSOC)){
           $appSettings[$row['key']] = $row['value'];
       }
   } catch(Throwable $e2){}
}
$companyLogo = !empty($appSettings['company_logo']) ? $appSettings['company_logo'] : 'assets/brand/sintetica-branco.svg';
$companyName = !empty($appSettings['company_name']) ? $appSettings['company_name'] : 'SINTETICA Solutions';
$footerText = !empty($appSettings['company_footer_text']) ? $appSettings['company_footer_text'] : '© '.date('Y').' SINTETICA Solutions. Todos os direitos reservados.';

// Se j? est? logado, redireciona para o dashboard correto
if (isset($_SESSION['user_id'])) {
    if ($_SESSION['role'] === 'admin') {
        header('Location: admin');
    } else {
        header('Location: dashboard_cliente');
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($companyName) ?> - CRM</title>
    <link rel="icon" href="assets/brand/favicon.ico" type="image/x-icon">
    <meta name="theme-color" content="#000000">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Archivo', system-ui, sans-serif; background-color: #000000; }
        .gradient-bg {
            background-color: #000000;
            background-image:
                radial-gradient(ellipse 70% 50% at 50% -10%, rgba(168, 85, 247, 0.22), transparent 70%),
                radial-gradient(ellipse 50% 40% at 85% 90%, rgba(124, 58, 237, 0.12), transparent 70%);
        }
        .card-hover {
            transition: all 0.3s cubic-bezier(0.16, 1, 0.3, 1);
        }
        .card-hover:hover {
            transform: translateY(-4px);
            border-color: rgba(168, 85, 247, 0.45);
            box-shadow: 0 20px 40px rgba(168, 85, 247, 0.12);
        }
    </style>
</head>
<body class="gradient-bg min-h-screen flex items-center justify-center p-4 text-white">
    <div class="w-full max-w-4xl">
        <!-- Header -->
        <div class="text-center mb-12">
            <div class="inline-flex items-center justify-center mx-auto mb-5 h-14">
                <?php if(!empty($companyLogo)): ?>
                    <img src="<?= htmlspecialchars($companyLogo) ?>" class="h-full max-w-xs object-contain" alt="<?= htmlspecialchars($companyName) ?>">
                <?php else: ?>
                    <span class="text-3xl font-bold text-purple-400">S</span>
                <?php endif; ?>
            </div>
            <p class="text-sm uppercase tracking-[0.2em] text-purple-400 font-semibold">Automation Studio • CRM</p>
        </div>

        <!-- Cards de Login -->
        <div class="grid md:grid-cols-2 gap-8">
            <!-- Card Admin -->
            <div class="bg-[#111114] border border-white/10 rounded-2xl shadow-2xl p-8 card-hover">
                <div class="text-center mb-6">
                    <div class="w-16 h-16 bg-purple-500/15 border border-purple-500/30 rounded-full flex items-center justify-center mx-auto mb-4">
                        <i class="fas fa-shield-alt text-purple-400 text-2xl"></i>
                    </div>
                    <h2 class="text-2xl font-bold text-white mb-2">Administrador</h2>
                    <p class="text-zinc-400">Acesso completo ao sistema</p>
                </div>

                <div class="space-y-4 mb-6">
                    <div class="flex items-center text-sm text-zinc-300">
                        <i class="fas fa-check text-emerald-400 mr-3"></i>
                        Gerenciar clientes
                    </div>
                    <div class="flex items-center text-sm text-zinc-300">
                        <i class="fas fa-check text-emerald-400 mr-3"></i>
                        Controlar planos e assinaturas
                    </div>
                    <div class="flex items-center text-sm text-zinc-300">
                        <i class="fas fa-check text-emerald-400 mr-3"></i>
                        Visualizar financeiro
                    </div>
                    <div class="flex items-center text-sm text-zinc-300">
                        <i class="fas fa-check text-emerald-400 mr-3"></i>
                        Relatórios completos
                    </div>
                </div>

                <a href="login"
                   class="w-full bg-gradient-to-r from-violet-600 to-purple-600 text-white py-3 rounded-lg hover:from-violet-500 hover:to-purple-500 transition font-medium text-center block shadow-lg shadow-purple-500/20">
                    <i class="fas fa-sign-in-alt mr-2"></i>Entrar como Admin
                </a>
            </div>

            <!-- Card Cliente -->
            <div class="bg-[#111114] border border-white/10 rounded-2xl shadow-2xl p-8 card-hover">
                <div class="text-center mb-6">
                    <div class="w-16 h-16 bg-violet-500/15 border border-violet-500/30 rounded-full flex items-center justify-center mx-auto mb-4">
                        <i class="fas fa-user text-violet-400 text-2xl"></i>
                    </div>
                    <h2 class="text-2xl font-bold text-white mb-2">Cliente</h2>
                    <p class="text-zinc-400">Acesso à sua conta pessoal</p>
                </div>

                <div class="space-y-4 mb-6">
                    <div class="flex items-center text-sm text-zinc-300">
                        <i class="fas fa-check text-emerald-400 mr-3"></i>
                        Ver dados cadastrais
                    </div>
                    <div class="flex items-center text-sm text-zinc-300">
                        <i class="fas fa-check text-emerald-400 mr-3"></i>
                        Consultar pagamentos
                    </div>
                    <div class="flex items-center text-sm text-zinc-300">
                        <i class="fas fa-check text-emerald-400 mr-3"></i>
                        Baixar boletos
                    </div>
                    <div class="flex items-center text-sm text-zinc-300">
                        <i class="fas fa-check text-emerald-400 mr-3"></i>
                        Status da assinatura
                    </div>
                </div>

                <a href="login_cliente"
                   class="w-full bg-white/10 border border-white/15 text-white py-3 rounded-lg hover:bg-purple-600 hover:border-purple-500 transition font-medium text-center block">
                    <i class="fas fa-sign-in-alt mr-2"></i>Entrar como Cliente
                </a>
            </div>
        </div>

        <!-- Footer -->
        <div class="text-center mt-12">
            <p class="text-zinc-500 text-sm">
                <?= htmlspecialchars($footerText) ?>
            </p>
            <div class="mt-4 flex justify-center space-x-6">
                <a href="https://www.sinteticasolutions.com.br" target="_blank" class="text-zinc-400 hover:text-purple-400 text-sm transition">
                    <i class="fas fa-globe mr-2"></i>sinteticasolutions.com.br
                </a>
                <a href="mailto:contato@sinteticasolutions.com.br" class="text-zinc-400 hover:text-purple-400 text-sm transition">
                    <i class="fas fa-envelope mr-2"></i>Contato
                </a>
            </div>
        </div>
    </div>
</body>
</html>

