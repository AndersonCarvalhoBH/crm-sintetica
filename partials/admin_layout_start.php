<?php
if (!headers_sent()) { header('Content-Type: text/html; charset=utf-8'); }
ini_set('default_charset', 'UTF-8');
if (!isset($pageTitle)) $pageTitle = 'Painel CRM';
if (!isset($activeMenu)) $activeMenu = 'dashboard';

// Ensure PDO is available for settings
if (!isset($pdo)) {
    try {
        require_once __DIR__ . '/../config/database.php';
        $pdo = Database::getInstance()->getConnection();
    } catch (Exception $e) {
        // Fail silently or handle error
    }
}

// Carregar Configurações Básicas da Logo
if (!isset($companyLogo) && isset($pdo)) {
    try {
        try {
            $stmtSet = $pdo->query("SELECT `key`, `value` FROM app_settings WHERE `key` IN ('company_name', 'company_logo')");
            $s = $stmtSet->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $eCol) {
            $stmtSet = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('company_name', 'company_logo')");
            $s = $stmtSet->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        $companyName = !empty($s['company_name']) ? $s['company_name'] : 'SINTETICA Solutions';
        $companyLogo = !empty($s['company_logo']) ? $s['company_logo'] : 'assets/brand/sintetica-branco.svg';
    } catch (Exception $e) {
        $companyName = 'SINTETICA Solutions';
        $companyLogo = 'assets/brand/sintetica-branco.svg';
    }
}

// Auto-Backup Diário Automático (Verifica a cada 1 hora se o último backup tem mais de 24h)
if (isset($pdo) && (empty($_SESSION['last_autobackup_check']) || (time() - $_SESSION['last_autobackup_check']) > 3600)) {
    $_SESSION['last_autobackup_check'] = time();
    $backupDir = __DIR__ . '/../backups';
    if (is_dir($backupDir)) {
        $files = glob($backupDir . '/backup_*.zip') ?: [];
        $lastBackupTime = 0;
        foreach ($files as $f) {
            $mtime = filemtime($f);
            if ($mtime > $lastBackupTime) {
                $lastBackupTime = $mtime;
            }
        }
        // Se o último backup tiver mais de 24h (86400s), cria backup automático silencioso
        if ((time() - $lastBackupTime) >= 86400) {
            try {
                require_once __DIR__ . '/../classes/BackupManager.php';
                $manager = new BackupManager($pdo, dirname(__DIR__), $backupDir, 10);
                $manager->createBackup();
            } catch (Throwable $e) {}
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0, user-scalable=yes">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    
    <!-- Configuração PWA / Mobile & Favicon -->
    <link rel="icon" href="assets/brand/favicon.ico" type="image/x-icon">
    <meta name="theme-color" content="#0a0a0c">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">

    <!-- Fonts (SINTETICA Solutions: Archivo & JetBrains Mono) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    
    <!-- Tailwind CSS (v3 via CDN) + Configuração de Marca SINTETICA -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { 
                        sans: ['Archivo', 'system-ui', 'sans-serif'],
                        mono: ['JetBrains Mono', 'ui-monospace', 'monospace']
                    },
                    colors: {
                        brand: { 
                            50:  '#faf5ff',
                            100: '#f3e8ff',
                            200: '#e9d5ff',
                            400: '#c084fc',
                            500: '#a855f7', // Violeta Neon SINTETICA
                            600: '#7c3aed', // Violeta Principal
                            700: '#6d28d9', // Violeta Escuro (Hover)
                            900: '#3a2354', // Violeta Sutil Escuro
                            950: '#1b1027'
                        }
                    },
                    boxShadow: {
                        'card': '0 4px 20px rgba(0,0,0,0.05)',
                        'floating': '0 10px 30px rgba(0,0,0,0.08)'
                    }
                }
            }
        }
    </script>
    
    <!-- Ícones e Bibliotecas -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script>
        if (window.Chart) {
            Chart.defaults.color = '#a1a1aa';
            Chart.defaults.borderColor = 'rgba(255, 255, 255, 0.08)';
        }
    </script>

    <!-- Custom CSS -->
    <link rel="stylesheet" href="css/custom.css?v=sintetica3">

    <style>
        * { font-family: 'Archivo', system-ui, sans-serif; }
        body { 
            background-color: #000000; 
            color: #f4f4f5;
            font-family: 'Archivo', system-ui, sans-serif;
        }
        code, pre, .font-mono { font-family: 'JetBrains Mono', ui-monospace, monospace !important; }

        /* Scrollbar */
        ::-webkit-scrollbar { width: 6px; height: 6px; }
        ::-webkit-scrollbar-track { background: #0a0a0c; }
        ::-webkit-scrollbar-thumb { background: #27272a; border-radius: 3px; }
        ::-webkit-scrollbar-thumb:hover { background: #7c3aed; }

        /* Card Hover */
        .card-hover {
            transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .card-hover:hover { 
            transform: translateY(-3px); 
            box-shadow: 0 10px 25px rgba(0,0,0,0.08); 
        }

        /* Spin Slow */
        @keyframes spin-slow {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }
        .animate-spin-slow {
            animation: spin-slow 8s linear infinite;
        }

        /* Force Sticky Sidebar on Desktop for Native Scroll Layout */
        @media (min-width: 1024px) {
            #sidebar {
                position: -webkit-sticky;
                position: sticky;
                top: 0;
                height: 100vh;
                overflow-y: auto;
            }
        }
    </style>
</head>
<body class="sintetica-dark flex min-h-screen bg-[#000000] text-zinc-100">
    
    <!-- Sidebar (Include centralizado) -->
    <?php include __DIR__ . '/admin_sidebar.php'; ?>

    <!-- Main Content Wrapper -->
    <div class="flex-1 flex flex-col min-w-0">
        
        <?php if (!empty($_SESSION['_impersonating'])): ?>
        <!-- BANNER DE IMPERSONAÇÃO -->
        <div id="impersonation-bar" class="w-full bg-gradient-to-r from-amber-500 via-orange-500 to-amber-600 text-white text-xs md:text-sm font-medium px-4 py-2.5 flex flex-wrap items-center justify-between gap-3 shadow-md z-30 sticky top-0 border-b border-amber-600">
            <div class="flex items-center gap-2 truncate">
                <span class="bg-black/25 text-amber-100 rounded-md px-2 py-0.5 font-bold text-[11px] tracking-wide uppercase flex items-center gap-1.5 shrink-0 border border-white/20">
                    <i class="fas fa-user-secret"></i> Modo Impersonação
                </span>
                <span class="truncate text-white">
                    Navegando como <strong><?= htmlspecialchars($_SESSION['user_name'] ?? '') ?></strong>
                    <?php if (!empty($_SESSION['_target_role_title'])): ?>
                        <span class="opacity-90 font-normal">(<?= htmlspecialchars($_SESSION['_target_role_title']) ?>)</span>
                    <?php endif; ?>
                    &bull; <span class="text-amber-100 text-xs">Super Admin: <strong><?= htmlspecialchars($_SESSION['_impersonated_by'] ?? 'Admin') ?></strong></span>
                </span>
            </div>
            <a href="admin_impersonate.php?stop=1"
               class="bg-white/20 hover:bg-white/30 text-white font-bold px-3 py-1.5 rounded-lg text-xs border border-white/30 flex items-center gap-1.5 transition-all shadow-sm shrink-0 hover:scale-105"
               title="Sair e voltar para sua conta de Super Admin">
                <i class="fas fa-arrow-left"></i>
                <span>Voltar para Super Admin</span>
            </a>
        </div>
        <?php endif; ?>

        <!-- Mobile Header (Hamburger Menu) - Tema SINTETICA -->
        <header class="lg:hidden bg-[#0a0a0c] border-b border-white/10 h-16 flex items-center justify-between px-4 shrink-0 top-0 sticky z-20">
            <button onclick="window.toggleSidebar()" class="text-zinc-400 hover:text-white focus:outline-none p-2 rounded-md">
                <i class="fas fa-bars text-xl"></i>
            </button>
            
            <div class="flex items-center justify-center flex-1 mx-4 overflow-hidden h-7">
                <?php if(!empty($companyLogo)): ?>
                    <img src="<?= htmlspecialchars($companyLogo) ?>" class="h-full object-contain" alt="SINTETICA Solutions">
                <?php else: ?>
                    <span class="font-bold text-white truncate"><?= htmlspecialchars($pageTitle) ?></span>
                <?php endif; ?>
            </div>

            <div class="w-8 h-8 flex-shrink-0">
                <?php if(isset($_SESSION['user_name'])): ?>
                <div class="w-8 h-8 bg-purple-500/20 text-purple-300 border border-purple-500/30 rounded-full flex items-center justify-center font-bold text-xs">
                    <?= strtoupper(substr($_SESSION['user_name'], 0, 2)) ?>
                </div>
                <?php endif; ?>
            </div>
        </header>

        <!-- Main Content Area -->
        <main class="flex-1 w-full p-0 bg-[#000000] pb-8">

