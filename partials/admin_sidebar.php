<?php
// admin_sidebar.php - Single Source of Truth for the Admin Sidebar

// Short Code para Logo, Empresa e Itens Ocultos do Menu Lateral
$__sidebarHiddenItems = [];
if (isset($pdo)) {
    try {
        try {
            $st = $pdo->query("SELECT `key`, `value` FROM app_settings WHERE `key` IN ('company_name', 'company_logo', 'sidebar_hidden_items')");
            $s = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $eCol) {
            $st = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('company_name', 'company_logo', 'sidebar_hidden_items')");
            $s = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        if (!isset($companyName) || $companyName === '') $companyName = !empty($s['company_name']) ? $s['company_name'] : 'SINTETICA Solutions';
        if (!isset($companyLogo) || $companyLogo === '') $companyLogo = !empty($s['company_logo']) ? $s['company_logo'] : 'assets/brand/sintetica-branco.svg';
        if (!empty($s['sidebar_hidden_items'])) {
            $decHidden = json_decode($s['sidebar_hidden_items'], true);
            if (is_array($decHidden)) $__sidebarHiddenItems = $decHidden;
        }
    } catch (Exception $e) {}
}

$logo = !empty($companyLogo) ? $companyLogo : 'assets/brand/sintetica-branco.svg';
$name = !empty($companyName) ? $companyName : 'SINTETICA Solutions';
$initial = strtoupper(mb_substr($name, 0, 1)); // UTF-8 safe

if (!isset($activeMenu)) $activeMenu = '';

// Helper functions (Tema SINTETICA Dark + Violeta)
if (!function_exists('menuClass')) {
    function menuClass($key, $activeMenu) {
        return $key === $activeMenu
            ? 'bg-gradient-to-r from-violet-600 to-purple-600 text-white shadow-sm shadow-purple-500/20'
            : 'text-zinc-400 hover:bg-white/5 hover:text-white';
    }
}
if (!function_exists('isSidebarItemHidden')) {
    function isSidebarItemHidden($key) {
        global $__sidebarHiddenItems;
        return in_array($key, $__sidebarHiddenItems ?? [], true);
    }
}
if (!function_exists('canShowMenu')) {
    function canShowMenu($key) {
        if (isSidebarItemHidden($key)) return false;
        if (function_exists('userHasPermission')) return userHasPermission($key);
        return true;
    }
}
// Esconde Briefing Templates / Documentos pra quem tem a restrição marcada
// (ver helpers/permission_restrictions.php). O sidebar é incluído por telas
// que nem sempre já carregaram esse helper, então garante aqui também.
if (!function_exists('sidebarHideBriefingDocumentos')) {
    function sidebarHideBriefingDocumentos() {
        try {
            if (!function_exists('getUserAccess')) {
                $permFile = __DIR__ . '/../config/permissions.php';
                if (file_exists($permFile)) require_once $permFile;
            }
            if (!function_exists('userMustHideBriefingDocumentos')) {
                $helperFile = __DIR__ . '/../helpers/permission_restrictions.php';
                if (file_exists($helperFile)) require_once $helperFile;
            }
            return function_exists('userMustHideBriefingDocumentos') ? userMustHideBriefingDocumentos() : false;
        } catch (Throwable $e) {
            return false;
        }
    }
}
// Versão genérica da checagem acima, pros outros submenus (Projetos avulso,
// Nova Cobrança/Histórico do Financeiro, Fila de Envio do E-mail Mkt).
if (!function_exists('sidebarHideSubmenu')) {
    function sidebarHideSubmenu($restrictionKey) {
        try {
            if (!function_exists('getUserAccess')) {
                $permFile = __DIR__ . '/../config/permissions.php';
                if (file_exists($permFile)) require_once $permFile;
            }
            if (!function_exists('userMustHideSubmenuItem')) {
                $helperFile = __DIR__ . '/../helpers/permission_restrictions.php';
                if (file_exists($helperFile)) require_once $helperFile;
            }
            return function_exists('userMustHideSubmenuItem') ? userMustHideSubmenuItem($restrictionKey) : false;
        } catch (Throwable $e) {
            return false;
        }
    }
}
?>

<!-- CSS Específico do Sidebar + Garantia de Tema SINTETICA em páginas standalone -->
<script>
(function() {
    if (document.body && !document.body.classList.contains('sintetica-dark')) {
        document.body.classList.add('sintetica-dark');
        document.body.style.backgroundColor = '#000000';
        document.body.style.color = '#f4f4f5';
    }
    var customLink = document.querySelector('link[href*="css/custom.css"]');
    if (!customLink) {
        var l = document.createElement('link');
        l.rel = 'stylesheet';
        l.href = 'css/custom.css?v=sintetica3';
        document.head.appendChild(l);
    } else if (customLink.getAttribute('href').indexOf('v=sintetica3') === -1) {
        customLink.setAttribute('href', 'css/custom.css?v=sintetica3');
    }
    if (!document.querySelector('link[href*="Archivo"]')) {
        var f = document.createElement('link');
        f.rel = 'stylesheet';
        f.href = 'https://fonts.googleapis.com/css2?family=Archivo:wght@300;400;500;600;700;800&display=swap';
        document.head.appendChild(f);
    }
    if (!document.querySelector('link[rel="icon"]')) {
        var ic = document.createElement('link');
        ic.rel = 'icon';
        ic.href = 'assets/brand/favicon.ico';
        document.head.appendChild(ic);
    }
})();
</script>
<style>
    /* Transições Suaves */
    #sidebar {
        transition: width 0.3s ease, transform 0.3s ease;
    }
    
    .sidebar-text, .menu-chevron {
        transition: opacity 0.2s ease, width 0.2s ease;
        white-space: nowrap;
        overflow: hidden;
    }

    /* Submenus: Fechados por padrão, abertos se tiver a classe .open */
    .menu-group-children {
        display: none; /* Fechado por padrão */
        overflow: hidden;
    }
    .menu-group.open .menu-group-children {
        display: block; /* Aberto */
        animation: slideDown 0.2s ease-out;
    }

    /* Rotação da seta do submenu */
    .menu-chevron {
        transition: transform 0.2s ease;
    }
    .menu-group.open .menu-chevron {
        transform: rotate(180deg);
    }

    /* --- ESTADO COLAPSADO (Desktop) --- */
    body.sidebar-collapsed #sidebar {
        width: 5rem; /* ~80px (w-20) */
    }

    /* Esconde textos e setas no modo colapsado */
    body.sidebar-collapsed .sidebar-text,
    body.sidebar-collapsed .menu-chevron,
    body.sidebar-collapsed .group-label {
        display: none !important;
        opacity: 0;
        width: 0;
    }

    /* Centraliza ícones no modo colapsado */
    body.sidebar-collapsed .menu-item,
    body.sidebar-collapsed .menu-group-toggle {
        justify-content: center;
        padding-left: 0;
        padding-right: 0;
    }
    
    body.sidebar-collapsed .menu-item i,
    body.sidebar-collapsed .menu-group-toggle i.fa-fw {
        margin-right: 0;
        font-size: 1.25rem;
    }

    /* Esconde submenus no modo colapsado para não quebrar layout */
    body.sidebar-collapsed .menu-group-children {
        display: none !important;
    }

    /* Ajuste do botão de collapse */
    body.sidebar-collapsed #btn-collapse-desktop i {
        transform: rotate(180deg);
    }
    
    /* Ajuste da logo centralizada */
    body.sidebar-collapsed .logo-container {
        padding: 0 !important;
        justify-content: center;
    }
    
    #sidebar-overlay {
        z-index: 9998; /* Altíssima prioridade */
    }

    @keyframes slideDown {
        from { opacity: 0; transform: translateY(-5px); }
        to { opacity: 1; transform: translateY(0); }
    }
    
    /* Z-Index Mobile Fix */
    @media (max-width: 1024px) {
        #sidebar { 
            position: fixed;
            height: 100vh;
            z-index: 9999 !important; /* Acima de tudo */
            width: 80%; /* Mais largo no mobile para ser usável */
            max-width: 300px;
        }
    }
</style>

<!-- Overlay para Mobile -->
<div id="sidebar-overlay" onclick="window.toggleSidebar()" class="fixed inset-0 bg-black bg-opacity-75 z-[9998] hidden lg:hidden transition-opacity opacity-0 backdrop-blur-sm shadow-2xl"></div>

<!-- Sidebar Principal (SINTETICA Dark) -->
<aside id="sidebar" class="bg-[#0a0a0c] border-r border-white/10 text-zinc-300 flex flex-col h-full fixed lg:static top-0 left-0 bottom-0 w-64 transform -translate-x-full lg:translate-x-0 shadow-2xl lg:shadow-none z-[9999]">
    
    <!-- 1. Header: Logo e Botão Collapse -->
    <div class="h-16 flex items-center justify-between px-4 border-b border-white/10 shrink-0 relative logo-container bg-[#0a0a0c]">
        
        <!-- Logo Area (Centralizada, Short Code) -->
        <div class="flex items-center justify-center w-full h-full overflow-hidden px-2">
            <?php if($logo): ?>
                <img src="<?= htmlspecialchars($logo) ?>" class="max-h-9 max-w-full object-contain transition-all duration-300 pointer-events-none" alt="<?= htmlspecialchars($name) ?>">
            <?php else: ?>
                <div class="w-10 h-10 bg-violet-600 rounded-lg flex items-center justify-center text-white font-bold text-xl shadow-md pointer-events-none shrink-0">
                    <?= $initial ?>
                </div>
            <?php endif; ?>
        </div>
        
        <!-- Botão Fechar (Mobile) -->
        <button onclick="window.toggleSidebar()" class="lg:hidden absolute right-4 top-1/2 -translate-y-1/2 z-10 p-2 text-zinc-400 hover:text-red-400 hover:bg-white/5 rounded-full transition-colors flex items-center justify-center w-10 h-10">
            <i class="fas fa-times text-xl"></i>
        </button>

        <!-- Botão Collapse (Desktop) -->
        <button id="btn-collapse-desktop" onclick="window.toggleSidebarDesktop()" class="hidden lg:flex items-center justify-center w-6 h-6 bg-[#17171c] border border-white/15 shadow-sm rounded-full absolute -right-3 top-3 z-20 hover:text-purple-400 transition-colors cursor-pointer group hover:border-purple-500/40">
            <i class="fas fa-chevron-left text-xs text-zinc-400 group-hover:text-purple-400"></i>
        </button>
    </div>

    <!-- 2. Navegação -->
    <nav class="flex-1 px-3 py-4 space-y-1 overflow-y-auto overflow-x-hidden custom-scrollbar bg-[#0a0a0c]">
        
        <!-- Dashboard -->
        <?php if (canShowMenu('dashboard')): ?>
        <a href="admin" class="menu-item flex items-center px-3 py-2.5 rounded-lg group transition-all duration-200 <?= menuClass('dashboard', $activeMenu) ?>" title="Dashboard">
            <i class="fas fa-chart-line fa-fw text-lg w-6 <?= $activeMenu === 'dashboard' ? 'text-white' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
            <span class="ml-3 font-medium sidebar-text">Dashboard</span>
        </a>
        <?php endif; ?>

<!-- Leads -->
        <?php if (canShowMenu('leads')): ?>
        <a href="leads" class="menu-item flex items-center px-3 py-2.5 rounded-lg group transition-all duration-200 <?= menuClass('leads', $activeMenu) ?>" title="Leads">
            <i class="fas fa-funnel-dollar fa-fw text-lg w-6 <?= $activeMenu === 'leads' ? 'text-white' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
            <span class="ml-3 font-medium sidebar-text">Leads</span>
        </a>
        <?php endif; ?>

        <!-- Propostas -->
        <?php if (!isSidebarItemHidden('proposals') && canShowMenu('leads')): ?>
        <a href="proposals" class="menu-item flex items-center px-3 py-2.5 rounded-lg group transition-all duration-200 <?= menuClass('proposals', $activeMenu) ?>" title="Propostas">
            <i class="fas fa-file-contract fa-fw text-lg w-6 <?= $activeMenu === 'proposals' ? 'text-white' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
            <span class="ml-3 font-medium sidebar-text">Propostas</span>
        </a>
        <?php endif; ?>

        <!-- Agência 360 IA (Grupo Modular) -->
        <?php if (canShowMenu('agencia_360_auditor') || canShowMenu('agencia_360_social')): ?>
        <div class="menu-group <?= in_array($activeMenu, ['site_auditor', 'agency_deliverables', 'social_studio', 'ads_manager']) ? 'open' : '' ?>" data-menu-group="agency360">
            <button type="button" onclick="window.toggleMenuGroup('agency360')" class="menu-group-toggle w-full flex items-center justify-between px-3 py-2.5 rounded-lg group transition-all duration-200 <?= in_array($activeMenu, ['site_auditor', 'agency_deliverables', 'social_studio', 'ads_manager']) ? 'text-purple-400 bg-purple-500/15' : 'text-zinc-400 hover:bg-white/5 hover:text-white' ?>">
                <div class="flex items-center">
                    <i class="fas fa-wand-magic-sparkles fa-fw text-lg w-6 <?= in_array($activeMenu, ['site_auditor', 'agency_deliverables', 'social_studio', 'ads_manager']) ? 'text-purple-400' : 'text-indigo-500 group-hover:text-blue-600' ?>"></i>
                    <span class="ml-3 font-semibold sidebar-text">Agência 360 IA</span>
                </div>
                <i class="fas fa-chevron-down text-xs menu-chevron opacity-50"></i>
            </button>
            <div class="menu-group-children pl-10 mt-1 space-y-1">
                <?php if (canShowMenu('agencia_360_auditor')): ?>
                <a href="site_auditor_admin" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'site_auditor' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?> flex items-center justify-between">
                    <span>Auditor de Sites</span>
                </a>
                <?php endif; ?>
                <?php if (canShowMenu('agencia_360_social')): ?>
                <a href="social_studio_admin" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'social_studio' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?> flex items-center justify-between">
                    <span>Social Media Studio</span>
                    <span class="text-[9px] bg-purple-600 text-white font-bold px-1.5 py-0.5 rounded-full uppercase">Novo</span>
                </a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Clientes (Grupo) -->
        <?php
        $showCliTodos = !isSidebarItemHidden('todos_clientes');
        $showCliProj  = !isSidebarItemHidden('projetos') && !sidebarHideSubmenu('clientes_ocultar_projetos_standalone');
        $showCliDocs  = !isSidebarItemHidden('documents') && !sidebarHideBriefingDocumentos();
        if (canShowMenu('clientes') && ($showCliTodos || $showCliProj || $showCliDocs)):
        ?>
        <div class="menu-group <?= in_array($activeMenu, ['clientes', 'projetos', 'documents']) ? 'open' : '' ?>" data-menu-group="clientes">
            <button type="button" onclick="window.toggleMenuGroup('clientes')" class="menu-group-toggle w-full flex items-center justify-between px-3 py-2.5 rounded-lg group transition-all duration-200 <?= in_array($activeMenu, ['clientes', 'projetos', 'documents']) ? 'text-purple-400 bg-purple-500/15' : 'text-zinc-400 hover:bg-white/5 hover:text-white' ?>">
                <div class="flex items-center">
                    <i class="fas fa-users fa-fw text-lg w-6 <?= in_array($activeMenu, ['clientes', 'projetos', 'documents']) ? 'text-purple-400' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
                    <span class="ml-3 font-medium sidebar-text">Clientes</span>
                </div>
                <i class="fas fa-chevron-down text-xs menu-chevron opacity-50"></i>
            </button>
            <div class="menu-group-children pl-10 mt-1 space-y-1">
                <?php if ($showCliTodos): ?>
                <a href="todos_clientes" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'clientes' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Todos os Clientes</a>
                <?php endif; ?>
                <?php if ($showCliProj): ?>
                <a href="projetos" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'projetos' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Projetos</a>
                <?php endif; ?>
                <?php if ($showCliDocs): ?>
                <a href="document_templates" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'documents' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Documentos</a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Tarefas -->
        <?php if (canShowMenu('tarefas')): ?>
        <a href="tarefas" class="menu-item flex items-center px-3 py-2.5 rounded-lg group transition-all duration-200 <?= menuClass('tarefas', $activeMenu) ?>" title="Tarefas">
            <i class="fas fa-tasks fa-fw text-lg w-6 <?= $activeMenu === 'tarefas' ? 'text-white' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
            <span class="ml-3 font-medium sidebar-text">Tarefas</span>
        </a>
        <?php endif; ?>

        <!-- Reuniões (Grupo com Minha Agenda) -->
        <?php if (canShowMenu('meetings') || canShowMenu('minha_agenda')): ?>
        <div class="menu-group <?= in_array($activeMenu, ['meetings', 'minha_agenda']) ? 'open' : '' ?>" data-menu-group="meetings">
            <button type="button" onclick="window.toggleMenuGroup('meetings')" class="menu-group-toggle w-full flex items-center justify-between px-3 py-2.5 rounded-lg group transition-all duration-200 <?= in_array($activeMenu, ['meetings', 'minha_agenda']) ? 'text-purple-400 bg-purple-500/15' : 'text-zinc-400 hover:bg-white/5 hover:text-white' ?>">
                <div class="flex items-center">
                    <i class="fas fa-video fa-fw text-lg w-6 <?= in_array($activeMenu, ['meetings', 'minha_agenda']) ? 'text-purple-400' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
                    <span class="ml-3 font-medium sidebar-text">Reuniões</span>
                </div>
                <i class="fas fa-chevron-down text-xs menu-chevron opacity-50"></i>
            </button>
            <div class="menu-group-children pl-10 mt-1 space-y-1">
                <?php if (canShowMenu('meetings')): ?>
                <a href="meetings" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'meetings' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Todas as Reuniões</a>
                <?php endif; ?>
                <?php if (canShowMenu('minha_agenda')): ?>
                <a href="minha_agenda" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'minha_agenda' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Minha Agenda</a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Usuários -->
        <?php if (canShowMenu('usuarios')): ?>
        <a href="usuarios" class="menu-item flex items-center px-3 py-2.5 rounded-lg group transition-all duration-200 <?= menuClass('usuarios', $activeMenu) ?>" title="Usuários">
            <i class="fas fa-user-shield fa-fw text-lg w-6 <?= $activeMenu === 'usuarios' ? 'text-white' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
            <span class="ml-3 font-medium sidebar-text">Usuários</span>
        </a>
        <?php endif; ?>

        <!-- Planos & Financeiro -->
        <div class="my-2 border-t border-white/10 sidebar-text"></div>
        <p class="px-3 text-xs font-semibold text-zinc-500 uppercase tracking-wider mb-2 sidebar-text group-label">Gestão</p>

        <?php if (canShowMenu('planos')): ?>
        <!-- Planos e Cupons -->
        <a href="planos" class="menu-item flex items-center px-3 py-2.5 rounded-lg group transition-all duration-200 <?= menuClass('planos', $activeMenu) ?>" title="Planos">
            <i class="fas fa-box fa-fw text-lg w-6 <?= $activeMenu === 'planos' ? 'text-white' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
            <span class="ml-3 font-medium sidebar-text">Planos</span>
        </a>
        <?php endif; ?>

        <?php if (canShowMenu('hospedagem')): ?>
        <!-- Hospedagem WHM -->
        <a href="hospedagem" class="menu-item flex items-center px-3 py-2.5 rounded-lg group transition-all duration-200 <?= menuClass('hospedagem', $activeMenu) ?>" title="Hospedagens">
            <i class="fas fa-server fa-fw text-lg w-6 <?= $activeMenu === 'hospedagem' ? 'text-white' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
            <span class="ml-3 font-medium sidebar-text">Hospedagens</span>
        </a>
        <?php endif; ?>

        <?php if (canShowMenu('financeiro')): ?>
        <div class="menu-group <?= in_array($activeMenu, ['financeiro', 'financeiro-criar', 'financeiro-historico']) ? 'open' : '' ?>" data-menu-group="financeiro">
            <button type="button" onclick="window.toggleMenuGroup('financeiro')" class="menu-group-toggle w-full flex items-center justify-between px-3 py-2.5 rounded-lg group transition-all duration-200 <?= in_array($activeMenu, ['financeiro', 'financeiro-criar', 'financeiro-historico']) ? 'text-purple-400 bg-purple-500/15' : 'text-zinc-400 hover:bg-white/5 hover:text-white' ?>">
                <div class="flex items-center">
                    <i class="fas fa-wallet fa-fw text-lg w-6 <?= in_array($activeMenu, ['financeiro', 'financeiro-criar', 'financeiro-historico']) ? 'text-purple-400' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
                    <span class="ml-3 font-medium sidebar-text">Financeiro</span>
                </div>
                <i class="fas fa-chevron-down text-xs menu-chevron opacity-50"></i>
            </button>
            <div class="menu-group-children pl-10 mt-1 space-y-1">
                <a href="financeiro" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'financeiro' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Visão Geral</a>
                <?php if (!sidebarHideSubmenu('financeiro_ocultar_nova_cobranca')): ?>
                <a href="financeiro_criar_cobranca" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'financeiro-criar' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Nova Cobrança</a>
                <?php endif; ?>
                <?php if (!sidebarHideSubmenu('financeiro_ocultar_historico')): ?>
                <a href="financeiro_historico_cobrancas" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'financeiro-historico' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Histórico</a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Chamados e Relatórios -->
        <?php if (canShowMenu('chamados')): ?>
        <a href="tickets_admin" class="menu-item flex items-center px-3 py-2.5 rounded-lg group transition-all duration-200 <?= menuClass('tickets', $activeMenu) ?>" title="Chamados">
            <i class="fas fa-headset fa-fw text-lg w-6 <?= $activeMenu === 'tickets' ? 'text-white' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
            <span class="ml-3 font-medium sidebar-text">Chamados</span>
        </a>
        <?php endif; ?>

        <?php if (canShowMenu('relatorios')): ?>
        <a href="relatorios" class="menu-item flex items-center px-3 py-2.5 rounded-lg group transition-all duration-200 <?= menuClass('relatorios', $activeMenu) ?>" title="Relatórios">
            <i class="fas fa-file-invoice-dollar fa-fw text-lg w-6 <?= $activeMenu === 'relatorios' ? 'text-white' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
            <span class="ml-3 font-medium sidebar-text">Relatórios</span>
        </a>
        <?php endif; ?>

        <!-- Configurações (Sempre por último) -->
        <div class="mt-auto"></div>
        <div class="my-2 border-t border-white/10 sidebar-text"></div>
        
        <?php if (canShowMenu('configuracoes') || canShowMenu('emails')): ?>
        <div class="menu-group <?= in_array($activeMenu, ['configuracoes', 'config-integracoes', 'config-departamentos', 'config-financeiro', 'config-logs', 'config-bancos', 'backup', 'ai_agents', 'emails', 'emails-queue', 'emails-notifications', 'emails-settings']) ? 'open' : '' ?>" data-menu-group="config">
            <button type="button" onclick="window.toggleMenuGroup('config')" class="menu-group-toggle w-full flex items-center justify-between px-3 py-2.5 rounded-lg group transition-all duration-200 <?= in_array($activeMenu, ['configuracoes', 'config-integracoes', 'config-departamentos', 'config-financeiro', 'config-logs', 'config-bancos', 'backup', 'ai_agents', 'emails', 'emails-queue', 'emails-notifications', 'emails-settings']) ? 'text-purple-400 bg-purple-500/15' : 'text-zinc-400 hover:bg-white/5 hover:text-white' ?>">
                <div class="flex items-center">
                    <i class="fas fa-cog fa-fw text-lg w-6 <?= in_array($activeMenu, ['configuracoes', 'config-integracoes', 'config-departamentos', 'config-financeiro', 'config-logs', 'config-bancos', 'backup', 'ai_agents', 'emails', 'emails-queue', 'emails-notifications', 'emails-settings']) ? 'text-purple-400' : 'text-zinc-500 group-hover:text-purple-400' ?>"></i>
                    <span class="ml-3 font-medium sidebar-text">Configurações</span>
                </div>
                <i class="fas fa-chevron-down text-xs menu-chevron opacity-50"></i>
            </button>
            <div class="menu-group-children pl-10 mt-1 space-y-1">
                <a href="config_geral" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'configuracoes' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Geral</a>
                <?php if (!isSidebarItemHidden('config_service_types')): ?>
                <a href="config_service_types" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'config-service-types' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Tipos de Serviço</a>
                <?php endif; ?>
                <?php if (!isSidebarItemHidden('config_integracoes')): ?>
                <a href="config_integracoes" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'config-integracoes' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Integrações</a>
                <?php endif; ?>
                <?php if (!isSidebarItemHidden('ai_agents')): ?>
                <a href="ai_agents_admin" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'ai_agents' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?> flex items-center justify-between">
                    <span>Agentes de IA</span>
                    <span class="text-[9px] bg-gradient-to-r from-purple-600 to-violet-600 text-white font-bold px-1.5 py-0.5 rounded-full uppercase shadow-xs">IA</span>
                </a>
                <?php endif; ?>
                <?php if (!isSidebarItemHidden('config_departamentos')): ?>
                <a href="config_departamentos" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'config-departamentos' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Departamentos</a>
                <?php endif; ?>
                <?php if (!isSidebarItemHidden('config_financeiro')): ?>
                <a href="config_financeiro" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'config-financeiro' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Financeiro</a>
                <?php endif; ?>
                <?php if (!isSidebarItemHidden('config_bancos')): ?>
                <a href="config_bancos" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'config-bancos' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Contas Bancarias</a>
                <?php endif; ?>
                <?php if (canShowMenu('emails')): ?>
                <a href="emails" class="block px-3 py-2 rounded-lg text-sm transition <?= in_array($activeMenu, ['emails', 'emails-queue', 'emails-notifications', 'emails-settings']) ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">E-mail Marketing</a>
                <?php endif; ?>
                <?php if (!isSidebarItemHidden('config_logs')): ?>
                <a href="config_logs" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'config-logs' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Logs</a>
                <?php endif; ?>
                <?php if (!isSidebarItemHidden('backup')): ?>
                <a href="backup" class="block px-3 py-2 rounded-lg text-sm transition <?= $activeMenu === 'backup' ? 'text-purple-400 font-medium bg-purple-500/15' : 'text-zinc-400 hover:text-white hover:bg-white/5' ?>">Backup</a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

    </nav>

    <!-- 3. User Footer -->
    <div class="border-t border-white/10 p-4 shrink-0 bg-[#0a0a0c]">
        <div class="flex items-center gap-3">
            <div class="w-9 h-9 rounded-full bg-gradient-to-br from-purple-500 to-violet-700 flex items-center justify-center text-white font-bold shadow-sm shrink-0">
                <?= strtoupper(substr($_SESSION['user_name'] ?? 'A', 0, 1)) ?>
            </div>
            <div class="flex-1 min-w-0 sidebar-text">
                <p class="text-sm font-semibold text-white truncate"><?= htmlspecialchars($_SESSION['user_name'] ?? 'Admin') ?></p>
                <?php if (!empty($_SESSION['_impersonating'])): ?>
                    <p class="text-[11px] text-amber-400 font-bold truncate flex items-center gap-1" title="Em modo de impersonação">
                        <i class="fas fa-user-secret text-[10px]"></i> <?= htmlspecialchars($_SESSION['_target_role_title'] ?? 'Staff') ?>
                    </p>
                <?php else: ?>
                    <p class="text-xs text-zinc-400 truncate"><?= htmlspecialchars(($_SESSION['role'] ?? '') === 'admin' ? 'Administrador' : 'Equipe') ?></p>
                <?php endif; ?>
            </div>
            <?php if (!empty($_SESSION['_impersonating'])): ?>
            <a href="admin_impersonate.php?stop=1" class="text-amber-400 hover:text-amber-300 transition sidebar-text font-bold text-xs" title="Voltar ao Super Admin">
                <i class="fas fa-undo-alt text-base"></i>
            </a>
            <?php else: ?>
            <a href="login?logout=1" class="text-zinc-400 hover:text-red-400 transition sidebar-text" title="Sair do Sistema">
                <i class="fas fa-sign-out-alt"></i>
            </a>
            <?php endif; ?>
        </div>
    </div>
</aside>

<!-- Scripts de Controle -->
<script>
    document.addEventListener('DOMContentLoaded', () => {
        // Restaurar estado do sidebar
        const sidebarState = localStorage.getItem('sidebarState');
        const body = document.body;
        
        if (sidebarState === 'collapsed') {
            body.classList.add('sidebar-collapsed');
            // Fechar submenus ao iniciar colapsado
            document.querySelectorAll('.menu-group.open').forEach(el => el.classList.remove('open'));
        }
        
        // Listener Global para botões hamburger legado/mobile
        // Garante que qualquer botão que se pareça com toggleSidebar funcione
        document.body.addEventListener('click', function(e) {
            const btn = e.target.closest('button');
            if(btn && (
               btn.onclick === null && 
               (btn.innerHTML.includes('fa-bars') || btn.getAttribute('aria-label') === 'Menu')
            )) {
                // Se for um botão de menu sem ação, atribuir toggleSidebar
                window.toggleSidebar();
            }
        });
    });

    // Função UNIFICADA para Mobile e Desktop
    // Exposta globalmente através de window
    window.toggleSidebarDesktop = function() {
        // Se estiver no mobile, usa a lógica mobile
        if(window.innerWidth <= 1024) {
            window.toggleSidebar();
            return;
        }

        const body = document.body;
        const isCollapsed = body.classList.toggle('sidebar-collapsed');
        localStorage.setItem('sidebarState', isCollapsed ? 'collapsed' : 'expanded');
        if (isCollapsed) {
            document.querySelectorAll('.menu-group.open').forEach(el => el.classList.remove('open'));
        }
    };

    window.toggleSidebar = function() {
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('sidebar-overlay');
        
        if (!sidebar || !overlay) {
            console.error('Sidebar elements not found');
            return;
        }
        
        // Mobile Toggle Logic
        // Verifica classe de ocultação (Tailwind -translate-x-full)
        if (sidebar.classList.contains('-translate-x-full')) {
            // ABRIR
            sidebar.classList.remove('-translate-x-full');
            overlay.classList.remove('hidden');
            // Timeout para transição suave de opacidade
            setTimeout(() => {
                overlay.classList.remove('opacity-0');
            }, 10);
            document.body.classList.add('overflow-hidden'); // Previne scroll do fundo
        } else {
            // FECHAR
            sidebar.classList.add('-translate-x-full');
            overlay.classList.add('opacity-0');
            setTimeout(() => {
                overlay.classList.add('hidden');
                document.body.classList.remove('overflow-hidden');
            }, 300);
        }
    };

    window.toggleMenuGroup = function(groupName) {
        if (document.body.classList.contains('sidebar-collapsed') && window.innerWidth > 1024) {
            window.toggleSidebarDesktop();
            setTimeout(() => {
                const group = document.querySelector(`[data-menu-group="${groupName}"]`);
                if (group) group.classList.add('open');
            }, 300);
            return;
        }

        const group = document.querySelector(`[data-menu-group="${groupName}"]`);
        if (group) {
            group.classList.toggle('open');
        }
    };

    // Keep-Alive de Sessão (12 Horas — evita queda prematura de 15-24 min no cPanel)
    (function initSessionKeepAlive12h() {
        let userInteractedSinceLastPing = true;
        ['click', 'keydown', 'mousemove', 'scroll', 'touchstart'].forEach(evt => {
            window.addEventListener(evt, () => { userInteractedSinceLastPing = true; }, { passive: true });
        });

        async function pingSession() {
            try {
                const fd = new FormData();
                fd.append('keep_alive', '1');
                if (userInteractedSinceLastPing) {
                    fd.append('user_active', '1');
                }
                userInteractedSinceLastPing = false;
                const res = await fetch('session_timeout.php', { method: 'POST', body: fd, credentials: 'same-origin' });
                const data = await res.json();
                if (data && data.status === 'timeout') {
                    window.location.href = 'login.php?timeout=1';
                }
            } catch (e) {}
        }

        // Renova o cookie de 12h logo ao abrir e toca a sessão a cada 4 minutos
        setTimeout(pingSession, 3000);
        setInterval(pingSession, 4 * 60 * 1000);
    })();
</script>
