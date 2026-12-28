<?php
header('Content-Type: text/html; charset=UTF-8');
session_start();

if (!isset($_SESSION['user_id']) || (($_SESSION['role'] ?? '') !== 'admin')) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/helpers/permission_restrictions.php';
require_once __DIR__ . '/config/whm.php';

// Faltava esta checagem: qualquer admin conseguia abrir qualquer projeto de
// qualquer cliente, mesmo sem a permissão de módulo 'clientes'.
if (!userHasPermission('clientes')) {
    header('Location: admin.php');
    exit;
}

function tableExists(PDO $pdo, $table) {
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
        return false;
    }
    $quoted = $pdo->quote($table);
    $stmt = $pdo->query("SHOW TABLES LIKE {$quoted}");
    return $stmt ? (bool)$stmt->fetchColumn() : false;
}

function columnExists(PDO $pdo, $table, $column) {
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table) || !preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
        return false;
    }
    $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($column));
    return $stmt ? (bool)$stmt->fetchColumn() : false;
}

function getPlanValueColumn(PDO $pdo) {
    if (columnExists($pdo, 'plans', 'price')) {
        return 'price';
    }
    if (columnExists($pdo, 'plans', 'monthly_value')) {
        return 'monthly_value';
    }
    if (columnExists($pdo, 'plans', 'monthly_price')) {
        return 'monthly_price';
    }
    return 'price';
}

function getPlanActiveColumn(PDO $pdo) {
    if (columnExists($pdo, 'plans', 'active')) {
        return 'active';
    }
    if (columnExists($pdo, 'plans', 'is_active')) {
        return 'is_active';
    }
    return null;
}

$projectId = isset($_GET['project_id']) ? (int)$_GET['project_id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
if ($projectId <= 0) {
    header('Location: admin.php?section=clientes');
    exit;
}

$hideClientValues = userMustHideClientValues();
$hideProjectRoi = userMustHideProjectRoi();
$hideChangePlan = userMustHideProjectChangePlan();

$allProjectTabKeys = ['overview', 'training', 'tasks', 'tickets', 'comments', 'files', 'notes', 'briefing', 'contracts', 'proposals', 'invoices', 'checklists'];
$hiddenTabsMap = [];
$allowedTabs = [];
foreach ($allProjectTabKeys as $tk) {
    $isTabHidden = userMustHideProjectTab($tk);
    $hiddenTabsMap[$tk] = $isTabHidden;
    if (!$isTabHidden) {
        $allowedTabs[] = $tk;
    }
}
$hideContracts = !empty($hiddenTabsMap['contracts']);
$hideProposals = !empty($hiddenTabsMap['proposals']);
$hideInvoices  = !empty($hiddenTabsMap['invoices']);

$defaultProjectTab = $allowedTabs[0] ?? 'overview';
$initialTab = strtolower(trim($_GET['tab'] ?? $defaultProjectTab));
if (!in_array($initialTab, $allowedTabs, true)) {
    $initialTab = $defaultProjectTab;
}

try {
    $pdo = Database::getInstance()->getConnection();

    $planValueColumn = getPlanValueColumn($pdo);
    $hasProjectBilling = tableExists($pdo, 'project_billing');

    if ($hasProjectBilling) {
        $sql = "
            SELECT
                p.*,
                c.name AS client_name,
                c.email AS client_email,
                c.asaas_subscription_id,
                pb.mode AS billing_mode,
                pb.plan_id AS billing_plan_id,
                pb.manual_amount,
                pb.billing_cycle,
                pb.next_billing_date,
                pb.grace_period_days,
                pb.is_active AS billing_active,
                pl.name AS plan_name,
                pl.price AS plan_price
            FROM projects p
            INNER JOIN clients c ON c.id = p.client_id
            LEFT JOIN project_billing pb ON pb.project_id = p.id
            LEFT JOIN plans pl ON pl.id = COALESCE(pb.plan_id, p.plan_id)
            WHERE p.id = :id AND p.deleted_at IS NULL
            LIMIT 1
        ";
    } else {
        $sql = "
            SELECT
                p.*,
                c.name AS client_name,
                c.email AS client_email,
                c.asaas_subscription_id,
                pl.name AS plan_name,
                pl.price AS plan_price
            FROM projects p
            INNER JOIN clients c ON c.id = p.client_id
            LEFT JOIN plans pl ON pl.id = p.plan_id
            WHERE p.id = :id AND p.deleted_at IS NULL
            LIMIT 1
        ";
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute(['id' => $projectId]);
    $project = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$project) {
        header('Location: admin.php?section=clientes');
        exit;
    }

    $clientId = (int)$project['client_id'];

    // Restrição "ver só alocados": bloqueia acesso direto pela URL a um projeto
    // em que o usuário não está em project_members.
    if (userMustScopeToAllocatedProjects()) {
        $allocatedProjectIds = getAllocatedProjectIds($pdo, $_SESSION['user_id']);
        if (!in_array($projectId, $allocatedProjectIds, true)) {
            header('Location: admin.php?section=clientes');
            exit;
        }
    }

    // Restrição "ocultar valores financeiros": usada no HTML abaixo pra
    // esconder o painel de Valor do Projeto, a lista de planos com preço, etc.
    $hideClientValues = userMustHideClientValues();

    // VISIBLE TABS INIT
    $visibleTabs = json_decode($project['visible_tabs'] ?? '[]', true);
    if ($project['visible_tabs'] === null) {
        // Default: Todas visíveis
        $visibleTabs = ['overview', 'training', 'tasks', 'comments', 'files', 'notes', 'briefing', 'contracts', 'proposals', 'invoices'];
    }

    $plans = [];
    try {
        $activeColumn = getPlanActiveColumn($pdo);
        if ($activeColumn) {
            $stmt = $pdo->query("SELECT * FROM plans WHERE {$activeColumn} = 1 ORDER BY {$planValueColumn} ASC");
        } else {
            $stmt = $pdo->query("SELECT * FROM plans ORDER BY {$planValueColumn} ASC");
        }
        $plans = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable $e) {
        $plans = [];
    }

    // O array $plans vira JSON (planOptions) mais abaixo pro JS montar o select
    // de "Mudar de Plano" — se o perfil oculta valores, o preço não pode nem
    // chegar no HTML/JS (não é só uma questão de não exibir na tela).
    if ($hideClientValues) {
        foreach ($plans as &$planRow) {
            unset($planRow['price'], $planRow['monthly_value'], $planRow['monthly_price']);
        }
        unset($planRow);
    }

    $internalUsers = [];
    try {
        $hasStatus = columnExists($pdo, 'users', 'status');
        if ($hasStatus) {
            $stmt = $pdo->query("SELECT id, name, email FROM users WHERE role <> 'client' AND status = 'active' ORDER BY name ASC");
        } else {
            $stmt = $pdo->query("SELECT id, name, email FROM users WHERE role <> 'client' ORDER BY name ASC");
        }
        $internalUsers = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable $e) {
        $internalUsers = [];
    }

    $memberIds = [];
    if (tableExists($pdo, 'project_members')) {
        try {
            $stmt = $pdo->prepare("SELECT user_id FROM project_members WHERE project_id = :id");
            $stmt->execute(['id' => $projectId]);
            $memberIds = array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'user_id'));
        } catch (Throwable $e) {
            $memberIds = [];
        }
    }

    $whmServers = [];
    if (tableExists($pdo, 'whm_servers')) {
        try {
            $stmt = $pdo->query("SELECT id, name, api_base_url FROM whm_servers WHERE is_active = 1 ORDER BY name ASC");
            $whmServers = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable $e) {
            $whmServers = [];
        }
    }

    $whmAccounts = [];
    if (tableExists($pdo, 'hosting_accounts')) {
        try {
            $stmt = $pdo->query("SELECT username, domain FROM hosting_accounts ORDER BY username ASC LIMIT 500");
            $whmAccounts = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable $e) {
            $whmAccounts = [];
        }
    }

} catch (Throwable $e) {
    error_log('Erro ao carregar projeto: ' . $e->getMessage());
    header('Location: admin.php?section=clientes');
    exit;
}

$pageTitle = 'Projeto - ' . ($project['name'] ?? ('#' . $projectId));
$activeMenu = 'clientes';
include __DIR__ . '/partials/admin_layout_start.php';
?>
<div class="min-h-screen">
    <header class="bg-white border-b border-gray-200 px-6 py-4">
        <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
            <div class="flex items-center gap-3">
                <a href="ficha_cliente.php?id=<?= (int)$clientId ?>" class="text-gray-600 hover:text-gray-900 text-sm font-medium">
                    <i class="fas fa-arrow-left mr-2"></i>Voltar para cliente
                </a>
                <span class="text-gray-300">|</span>
                <a href="admin.php?section=clientes" class="text-gray-600 hover:text-gray-900 text-sm font-medium">Clientes</a>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" onclick="deleteProjectFromPage()" class="px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-red-700 text-sm font-medium">
                    <i class="fas fa-trash mr-2"></i>Excluir
                </button>
            </div>
        </div>
        <div class="mt-3 flex items-center justify-between">
            <div>
                <div class="flex items-center gap-3">
                    <h1 class="text-2xl font-bold text-gray-900"><?= htmlspecialchars($project['name'] ?? ('Projeto #' . $projectId)) ?></h1>
                    <?php if (!$hideInvoices): ?>
                    <span id="projectNfeHeaderBadge" class="ml-2"></span>
                    <?php endif; ?>
                    <span id="projectRecurrenceBadge">
                    <?php 
                    $projectPlanVal = 0.0;
                    if (($project['billing_mode'] ?? '') === 'MANUAL') {
                        $projectPlanVal = (float)($project['manual_amount'] ?? 0);
                    } elseif (($project['billing_mode'] ?? '') === 'NONE') {
                        $projectPlanVal = 0.0;
                    } else {
                        $projectPlanVal = (float)($project['plan_price'] ?? 0);
                    }
                    $hasRecurrence = (!empty($project['plan_name']) || !empty($project['plan_id']) || !empty($project['billing_plan_id']) || $projectPlanVal > 0);
                    
                    if ($hasRecurrence && !empty($project['asaas_subscription_id']) && ($project['status'] ?? '') === 'active'): 
                    ?>
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-purple-100 text-purple-800 border border-purple-200 shadow-sm">
                            <i class="fas fa-sync-alt mr-1.5 animate-spin-slow"></i>
                            Recorrência Ativa (Asaas)
                        </span>
                    <?php elseif ($hasRecurrence && ($project['status'] ?? '') === 'active'): ?>
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-emerald-100 text-emerald-800 border border-emerald-200 shadow-sm">
                            <i class="fas fa-sync-alt mr-1.5"></i>
                            Recorrência Ativa
                        </span>
                    <?php elseif (!$hasRecurrence): ?>
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-700 border border-blue-200 shadow-sm">
                            <i class="fas fa-cube mr-1.5"></i>
                            Avulso
                        </span>
                    <?php endif; ?>
                    </span>
                </div>
                <p class="text-sm text-gray-500 mt-1">Cliente: <?= htmlspecialchars($project['client_name'] ?? '-') ?></p>
            </div>
        </div>
    </header>

    <div class="p-6 space-y-6">
        <section class="bg-white rounded-xl border border-gray-200 p-5">
            <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-3 text-sm">
                    <div>
                        <p class="text-gray-500">Status</p>
                        <p class="font-semibold text-gray-900" id="projectStatusLabel"><?= htmlspecialchars($project['status'] ?? '-') ?></p>
                    </div>
                    <?php if (!$hideChangePlan || !$hideClientValues): ?>
                    <div>
                        <p class="text-gray-500">Plano</p>
                        <p class="font-semibold text-gray-900" id="projectPlanLabel"><?= htmlspecialchars($project['plan_name'] ?? '-') ?></p>
                    </div>
                    <?php endif; ?>
                    <?php if (!$hideClientValues): ?>
                    <div>
                        <p class="text-gray-500">Valor</p>
                        <p class="font-semibold text-gray-900" id="projectValueLabel">R$ <?= number_format($project['plan_price'] ?? 0, 2, ',', '.') ?></p>
                    </div>
                    <?php endif; ?>
                    <div class="cursor-pointer group/hours" onclick="openProjectTimesheetModal()" title="Clique para ver o extrato completo de horas deste projeto">
                        <p class="text-gray-500 flex items-center gap-1 text-xs">
                            <i class="fas fa-clock text-blue-500 text-[11px]"></i> Horas Investidas
                        </p>
                        <div class="flex items-center gap-1.5 mt-0.5">
                            <span class="font-bold text-blue-600 text-sm group-hover/hours:underline" id="headerProjectTotalHours">--h--</span>
                            <span id="headerProjectHoursValue" class="hidden text-xs font-bold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200" title="Valor apurado das horas trabalhadas"></span>
                        </div>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" onclick="openProjectTimesheetModal()" class="px-3.5 py-2 bg-white hover:bg-gray-50 text-gray-700 border border-gray-200 rounded-lg text-sm font-semibold shadow-xs transition flex items-center gap-1.5" title="Relatório e Extrato de Horas">
                        <i class="fas fa-clock text-blue-600"></i> Relatório de Horas
                    </button>
                    <button type="button" onclick="openProjectOnboardingModal()" class="px-3.5 py-2 bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-700 hover:to-indigo-700 text-white rounded-lg text-sm font-bold shadow-sm transition flex items-center gap-1.5">
                        <i class="fas fa-rocket"></i> Disparar Onboarding
                    </button>
                </div>
            </div>
        </section>

        <section class="bg-white rounded-xl border border-gray-200">
            <div class="border-b border-gray-200 px-4 py-3">
                <div class="tabs-scrollable gap-2" id="projectTabs">
                    <?php 
                    $tabsDefinition = [
                        'overview' => 'Visao geral',
                        'training' => 'Treinamento',
                        'tasks' => 'Tarefas',
                        'tickets' => 'Chamados',
                        'comments' => 'Comentarios',
                        'files' => 'Arquivos',
                        'notes' => 'Notas',
                        'briefing' => 'Briefing',
                        'contracts' => 'Contratos',
                        'proposals' => 'Propostas',
                        'invoices' => 'Notas Fiscais',
                        'checklists' => 'Checklist'
                    ];
                    foreach ($tabsDefinition as $tKey => $_tLbl) {
                        if (!empty($hiddenTabsMap[$tKey])) {
                            unset($tabsDefinition[$tKey]);
                        }
                    }
                    
                    foreach ($tabsDefinition as $key => $label): 
                        $isVisible = in_array($key, $visibleTabs);
                    ?>
                        <button class="project-tab px-4 py-2 rounded-lg text-sm font-medium bg-gray-100 text-gray-700 relative pr-9 transition-all group border border-transparent" data-tab="<?= $key ?>">
                            <?= $label ?>
                            <span onclick="toggleTabVisibility(event, '<?= $key ?>')" 
                                  class="absolute right-1 top-1/2 -translate-y-1/2 p-1.5 rounded-md hover:bg-gray-200 transition-colors z-20" 
                                  title="<?= $isVisible ? 'Visivel para o cliente' : 'Oculto para o cliente' ?>">
                                <i class="fas <?= $isVisible ? 'fa-eye text-green-500' : 'fa-eye-slash text-red-500' ?> text-xs"></i>
                            </span>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="p-5 space-y-6">
                <?php if (empty($hiddenTabsMap['overview'])): ?>
                <div id="tab-overview" class="project-tab-panel">
                    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
                        <!-- Coluna Principal (Formulário) - 8 colunas -->
                        <div class="lg:col-span-8">
                    <form id="projectOverviewForm" class="grid grid-cols-1 md:grid-cols-2 gap-4" onsubmit="saveProjectOverview(event)">
                        <div class="md:col-span-2">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Nome do projeto</label>
                            <input type="text" id="projectName" class="w-full px-3 py-2 border border-gray-300 rounded-lg" value="<?= htmlspecialchars($project['name'] ?? '') ?>" required>
                        </div>
                        <div class="md:col-span-2">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Tipo de Projeto</label>
                            <select id="projectTypeSelect" onchange="toggleWebFieldsByType()" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                                <?php $currentType = $project['project_type'] ?? 'WEBSITE'; ?>
                                <option value="WEBSITE" <?= $currentType === 'WEBSITE' ? 'selected' : '' ?>>Site / Sistema Web</option>
                                <option value="LANDING_PAGE" <?= $currentType === 'LANDING_PAGE' ? 'selected' : '' ?>>Landing Page de Alta Conversão</option>
                                <option value="ECOMMERCE" <?= $currentType === 'ECOMMERCE' ? 'selected' : '' ?>>Loja Virtual / E-commerce</option>
                                <option value="SOCIAL_MEDIA" <?= $currentType === 'SOCIAL_MEDIA' ? 'selected' : '' ?>>Social Media & Conteúdo</option>
                                <option value="ADS_TRAFEGO" <?= $currentType === 'ADS_TRAFEGO' ? 'selected' : '' ?>>Tráfego Pago (Google & Meta Ads)</option>
                                <option value="GRAFICO" <?= $currentType === 'GRAFICO' ? 'selected' : '' ?>>Identidade Visual / Projeto Gráfico</option>
                                <option value="REVISTA" <?= $currentType === 'REVISTA' ? 'selected' : '' ?>>Revista / Editorial</option>
                                <option value="OUTRO" <?= $currentType === 'OUTRO' ? 'selected' : '' ?>>Outro</option>
                            </select>
                            <p class="text-xs text-gray-500 mt-1">Campos de domínio, URL, repositório e WHM aparecem apenas para projetos Web (Site, Landing Page ou E-commerce).</p>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Status</label>
                            <select id="projectStatus" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                                <option value="active" <?= ($project['status'] ?? '') === 'active' ? 'selected' : '' ?>>Ativo</option>
                                <option value="inactive" <?= ($project['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inativo</option>
                                <option value="suspended" <?= ($project['status'] ?? '') === 'suspended' ? 'selected' : '' ?>>Suspenso</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Lifecycle</label>
                            <select id="projectLifecycle" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                                <option value="IN_PROGRESS" <?= ($project['lifecycle_status'] ?? '') === 'IN_PROGRESS' ? 'selected' : '' ?>>Em andamento</option>
                                <option value="PENDING_APPROVAL" <?= ($project['lifecycle_status'] ?? '') === 'PENDING_APPROVAL' ? 'selected' : '' ?>>Em aprovação</option>
                                <option value="PLANNED" <?= ($project['lifecycle_status'] ?? '') === 'PLANNED' ? 'selected' : '' ?>>Planejado</option>
                                <option value="ON_HOLD" <?= ($project['lifecycle_status'] ?? '') === 'ON_HOLD' ? 'selected' : '' ?>>Pausado</option>
                                <option value="COMPLETED" <?= ($project['lifecycle_status'] ?? '') === 'COMPLETED' ? 'selected' : '' ?>>Concluido</option>
                                <option value="CANCELED" <?= ($project['lifecycle_status'] ?? '') === 'CANCELED' ? 'selected' : '' ?>>Cancelado</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Data de inicio</label>
                            <input type="date" id="projectStartDate" class="w-full px-3 py-2 border border-gray-300 rounded-lg" value="<?= htmlspecialchars($project['start_date'] ?? '') ?>">
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Prazo</label>
                            <input type="date" id="projectDueDate" class="w-full px-3 py-2 border border-gray-300 rounded-lg" value="<?= htmlspecialchars($project['due_date'] ?? '') ?>">
                        </div>
                        <div class="web-only-field">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Dominio</label>
                            <input type="text" id="projectDomain" class="w-full px-3 py-2 border border-gray-300 rounded-lg" placeholder="ex: meusite.com.br" value="<?= htmlspecialchars($project['domain'] ?? '') ?>">
                        </div>
                        <div class="web-only-field">
                            <label class="block text-sm font-medium text-gray-700 mb-1">URL principal</label>
                            <input type="url" id="projectMainUrl" class="w-full px-3 py-2 border border-gray-300 rounded-lg" placeholder="https://site.com.br" value="<?= htmlspecialchars($project['main_url'] ?? '') ?>">
                        </div>
                        <div class="web-only-field">
                            <div class="flex items-center justify-between mb-1">
                                <label class="block text-sm font-medium text-gray-700">Repositorio Git</label>
                                <button type="button" onclick="openCreateGithubRepoModal()" class="text-xs text-blue-600 hover:text-blue-800 font-medium flex items-center gap-1">
                                    <i class="fab fa-github"></i> Criar no GitHub
                                </button>
                            </div>
                            <div class="relative">
                                <input type="url" id="projectRepository" onchange="fetchGithubRepoCard()" class="w-full pl-3 pr-24 py-2 border border-gray-300 rounded-lg text-sm" placeholder="https://github.com/..." value="<?= htmlspecialchars($project['repository_url'] ?? '') ?>">
                                <button type="button" onclick="fetchGithubRepoCard(true)" class="absolute right-1.5 top-1/2 -translate-y-1/2 px-2.5 py-1 text-xs bg-gray-100 hover:bg-gray-200 text-gray-700 rounded font-medium transition" title="Consultar no GitHub">
                                    <i class="fas fa-sync-alt text-xs mr-1"></i> Verificar
                                </button>
                            </div>
                        </div>
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block text-sm font-medium text-gray-700">Pasta Google Drive</label>
                                <a id="projectDriveBtn" href="#" target="_blank" class="text-xs text-amber-600 hover:text-amber-800 font-medium items-center gap-1" style="display: none;">
                                    <i class="fab fa-google-drive"></i> Abrir no Drive
                                </a>
                            </div>
                            <div class="relative">
                                <input type="url" id="projectDriveUrl" onchange="updateDriveFolderUI(this.value.trim())" class="w-full pl-3 pr-20 py-2 border border-gray-300 rounded-lg text-sm" placeholder="https://drive.google.com/drive/folders/..." value="<?= htmlspecialchars($project['drive_folder_url'] ?? '') ?>">
                                <button type="button" onclick="openDriveFolderLink()" class="absolute right-1.5 top-1/2 -translate-y-1/2 px-2.5 py-1 text-xs bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-200 rounded font-medium transition" title="Abrir pasta no Google Drive">
                                    <i class="fab fa-google-drive text-xs mr-1 text-amber-600"></i> Abrir
                                </button>
                            </div>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Plano de manutencao</label>
                            <select id="projectMaintenance" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                                <option value="NONE" <?= ($project['maintenance_plan_type'] ?? '') === 'NONE' ? 'selected' : '' ?>>Sem manutencao</option>
                                <option value="MONTHLY" <?= ($project['maintenance_plan_type'] ?? '') === 'MONTHLY' ? 'selected' : '' ?>>Mensal</option>
                                <option value="QUARTERLY" <?= ($project['maintenance_plan_type'] ?? '') === 'QUARTERLY' ? 'selected' : '' ?>>Trimestral</option>
                                <option value="ADHOC" <?= ($project['maintenance_plan_type'] ?? '') === 'ADHOC' ? 'selected' : '' ?>>Avulso</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">SLA prioridade</label>
                            <select id="projectSla" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                                <option value="P1" <?= ($project['sla_priority'] ?? '') === 'P1' ? 'selected' : '' ?>>P1</option>
                                <option value="P2" <?= ($project['sla_priority'] ?? '') === 'P2' ? 'selected' : '' ?>>P2</option>
                                <option value="P3" <?= ($project['sla_priority'] ?? '') === 'P3' ? 'selected' : '' ?>>P3</option>
                                <option value="P4" <?= ($project['sla_priority'] ?? '') === 'P4' ? 'selected' : '' ?>>P4</option>
                            </select>
                        </div>
                        <div class="md:col-span-2">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Descricao</label>
                            <textarea id="projectDescription" rows="4" class="w-full px-3 py-2 border border-gray-300 rounded-lg"><?= htmlspecialchars($project['description'] ?? '') ?></textarea>
                        </div>
                        <div class="<?= (function_exists('isModuleEnabled') && isModuleEnabled('hospedagem')) ? '' : 'hidden ' ?>md:col-span-2 border-t border-gray-200 pt-4 mt-2 web-only-field">
                            <h3 class="text-sm font-semibold text-gray-900 mb-3">WHM / Hosting</h3>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">WHM account</label>
                                    <input type="text" id="projectWhmAccount" list="projectWhmAccounts" class="w-full px-3 py-2 border border-gray-300 rounded-lg" placeholder="ex: cliente123" value="<?= htmlspecialchars($project['whm_account_ref'] ?? '') ?>">
                                    <datalist id="projectWhmAccounts">
                                        <?php foreach ($whmAccounts as $acc): ?>
                                            <option value="<?= htmlspecialchars($acc['username']) ?>"><?= htmlspecialchars(($acc['username'] ?? '') . ' - ' . ($acc['domain'] ?? '')) ?></option>
                                        <?php endforeach; ?>
                                    </datalist>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Servidor WHM</label>
                                    <select id="projectWhmServer" class="w-full px-3 py-2 border border-gray-300 rounded-lg" onchange="loadWhmPackages()">
                                        <option value="">Usar configuracao global</option>
                                        <?php foreach ($whmServers as $server): ?>
                                            <option value="<?= (int)$server['id'] ?>" <?= ($project['whm_server_id'] ?? '') == $server['id'] ? 'selected' : '' ?>><?= htmlspecialchars(($server['name'] ?? '') . ' - ' . ($server['api_base_url'] ?? '')) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="md:col-span-2">
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Plano WHM</label>
                                    <select id="projectWhmPlan" class="w-full px-3 py-2 border border-gray-300 rounded-lg" data-initial="<?= htmlspecialchars($project['whm_plan'] ?? '') ?>">
                                        <option value="">Selecione um plano</option>
                                    </select>
                                    <p class="text-xs text-gray-500 mt-1">A lista vem do WHM quando configurado.</p>
                                </div>
                            </div>
                        </div>

                        <div class="md:col-span-2 border-t border-gray-200 pt-4 mt-2">
                            <div class="flex items-center justify-between mb-2">
                                <label class="block text-sm font-semibold text-gray-900">Membros da Equipe</label>
                                <span id="projectMembersCountBadge" class="text-xs font-semibold px-2 py-0.5 rounded-full bg-gray-100 text-gray-600 border border-gray-200">
                                    0 selecionado(s)
                                </span>
                            </div>

                            <!-- Badges dos Membros Selecionados -->
                            <div id="projectMembersBadges" class="flex flex-wrap gap-1.5 mb-2 empty:hidden"></div>

                            <!-- Dropdown Combobox Relativo -->
                            <div class="relative" id="projectMembersDropdownContainer">
                                <div class="relative cursor-pointer" onclick="toggleMembersDropdown(true)">
                                    <input type="text" id="projectMembersSearch" 
                                           class="w-full pl-9 pr-9 py-2 border border-gray-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-blue-500 focus:border-blue-500 cursor-pointer" 
                                           placeholder="Clique para adicionar ou buscar membros..."
                                           autocomplete="off">
                                    <div class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none">
                                        <i class="fas fa-search text-xs"></i>
                                    </div>
                                    <div class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none transition-transform duration-200" id="projectMembersDropdownArrow">
                                        <i class="fas fa-chevron-down text-xs"></i>
                                    </div>
                                </div>

                                <!-- Lista flutuante suspensa que só abre ao clicar no campo -->
                                <div id="projectMembersDropdown" class="hidden absolute left-0 right-0 top-full mt-1.5 bg-white border border-gray-200 rounded-xl shadow-2xl z-30 max-h-60 overflow-y-auto p-1.5 space-y-1">
                                    <div id="projectMembers" class="space-y-0.5">
                                        <?php foreach ($internalUsers as $user): ?>
                                            <label class="flex items-center justify-between gap-3 px-3 py-2 rounded-lg hover:bg-gray-50 cursor-pointer transition text-sm select-none" data-member-row data-user-name="<?= htmlspecialchars($user['name'] ?? '') ?>" data-user-email="<?= htmlspecialchars($user['email'] ?? '') ?>" data-user-id="<?= (int)$user['id'] ?>">
                                                <div class="flex items-center gap-2.5 min-w-0">
                                                    <div class="w-7 h-7 rounded-full bg-blue-100 text-blue-700 font-bold text-xs flex items-center justify-center shrink-0">
                                                        <?= strtoupper(mb_substr($user['name'] ?? 'U', 0, 1)) ?>
                                                    </div>
                                                    <div class="truncate">
                                                        <p class="font-medium text-gray-800 text-xs truncate"><?= htmlspecialchars($user['name'] ?? 'Usuario') ?></p>
                                                        <p class="text-[11px] text-gray-400 truncate"><?= htmlspecialchars($user['email'] ?? '-') ?></p>
                                                    </div>
                                                </div>
                                                <input type="checkbox" class="project-member-checkbox rounded border-gray-300 text-blue-600 focus:ring-blue-500 w-4 h-4 cursor-pointer" value="<?= (int)$user['id'] ?>" <?= in_array((int)$user['id'], $memberIds, true) ? 'checked' : '' ?> onchange="renderSelectedMemberBadges()">
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                    <div id="projectMembersEmptyMsg" class="hidden text-center py-4 text-xs text-gray-400">
                                        <i class="fas fa-user-slash text-base mb-1 block text-gray-300"></i>
                                        Nenhum membro encontrado com este nome.
                                    </div>
                                </div>
                            </div>
                            <p class="text-[11px] text-gray-500 mt-1.5">Clique no campo para abrir a lista e marcar ou desmarcar membros.</p>
                        </div>

                        <div class="md:col-span-2 flex items-center justify-end">
                            <button type="submit" class="px-5 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 text-sm font-medium">
                                <i class="fas fa-save mr-2"></i>Salvar alteracoes
                            </button>
                        </div>
                    </form>
                        </div>

                        <!-- Coluna Lateral (Ações) - 4 colunas -->
                        <div class="lg:col-span-4 space-y-4">
                            <?php if (!$hideProjectRoi): ?>
                            <!-- Secao Lucratividade Real & ROI -->
                            <div id="profitabilitySection" class="border border-gray-200 rounded-lg p-4 bg-white shadow-sm space-y-3">
                                <div class="flex items-center justify-between border-b border-gray-100 pb-2">
                                    <div class="flex items-center gap-2">
                                        <div class="w-7 h-7 bg-emerald-600 text-white rounded-lg flex items-center justify-center text-sm shadow-xs">
                                            <i class="fas fa-chart-line"></i>
                                        </div>
                                        <h3 class="text-sm font-bold text-gray-900">Lucro Real & Retorno (ROI)</h3>
                                    </div>
                                    <span id="roiBadge" class="text-[10px] font-bold px-2 py-0.5 rounded bg-gray-100 text-gray-600">Calculando...</span>
                                </div>

                                <div class="grid grid-cols-2 gap-2.5 pt-1">
                                    <div class="p-2.5 bg-gray-50 rounded-lg border border-gray-100">
                                        <div class="text-[10px] uppercase font-bold text-gray-400">Valor Cobrado</div>
                                        <div id="roiDevValue" class="text-sm font-bold text-gray-900 mt-0.5">R$ 0,00</div>
                                    </div>
                                    <div class="p-2.5 bg-gray-50 rounded-lg border border-gray-100">
                                        <div class="text-[10px] uppercase font-bold text-gray-400">Horas Gastas</div>
                                        <div id="roiTotalHours" class="text-sm font-bold text-gray-900 mt-0.5">0h 00m</div>
                                    </div>
                                </div>

                                <div class="p-3 rounded-lg border border-gray-200 bg-gradient-to-br from-gray-50 to-emerald-50/40">
                                    <div class="flex items-center justify-between text-xs text-gray-500 mb-1">
                                        <span class="font-medium text-gray-700">Retorno Real por Hora</span>
                                        <span id="roiTasksCount" class="text-[11px] font-medium text-gray-500">0 tarefas</span>
                                    </div>
                                    <div class="flex items-baseline gap-1">
                                        <span id="roiRatePerHour" class="text-2xl font-black text-gray-900">R$ 0,00</span>
                                        <span class="text-xs text-gray-500 font-medium">/ hora</span>
                                    </div>
                                    <div id="roiProgressMessage" class="text-[11px] text-gray-500 mt-2 flex items-center gap-1.5">
                                        <i class="fas fa-info-circle text-gray-400"></i>
                                        <span>Use o play/timer nas tarefas do Kanban para apurar o lucro exato.</span>
                                    </div>
                                </div>

                                <div class="pt-1">
                                    <button type="button" onclick="document.querySelector('[data-tab=tasks]')?.click()" class="w-full text-center py-1.5 px-3 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded text-xs font-semibold transition flex items-center justify-center gap-1.5">
                                        <i class="fas fa-tasks text-xs"></i> Ver Tarefas no Kanban
                                    </button>
                                </div>
                            </div>
                            <?php endif; ?>
                            <!-- Secao Repositorio GitHub -->
                            <div id="githubRepoSection" class="border border-gray-200 rounded-lg p-4 bg-white shadow-sm space-y-3 web-only-field">
                                <div class="flex items-center justify-between border-b border-gray-100 pb-2">
                                    <div class="flex items-center gap-2">
                                        <div class="w-7 h-7 bg-gray-900 text-white rounded-lg flex items-center justify-center text-sm">
                                            <i class="fab fa-github"></i>
                                        </div>
                                        <h3 class="text-sm font-bold text-gray-900">Repositorio GitHub</h3>
                                    </div>
                                    <button type="button" onclick="fetchGithubRepoCard(true)" class="text-xs text-gray-400 hover:text-gray-600 p-1" title="Atualizar dados do GitHub">
                                        <i class="fas fa-sync-alt" id="ghSyncIcon"></i>
                                    </button>
                                </div>

                                <!-- Empty state -->
                                <div id="ghEmptyState" class="text-center py-4 text-xs text-gray-500">
                                    <i class="fab fa-github text-3xl text-gray-300 mb-2 block"></i>
                                    <span>Nenhum repositorio GitHub vinculado.</span>
                                    <button type="button" onclick="openCreateGithubRepoModal()" class="mt-2.5 block mx-auto px-3 py-1.5 bg-gray-900 hover:bg-black text-white rounded-md text-xs font-semibold transition">
                                        <i class="fas fa-plus mr-1"></i> Criar Repositorio
                                    </button>
                                </div>

                                <!-- Loaded Repo Info & Last Commit -->
                                <div id="ghContentState" class="space-y-3" style="display: none;">
                                    <!-- Repo Header & Badges -->
                                    <div>
                                        <div class="flex items-center justify-between gap-2">
                                            <a id="ghRepoLink" href="#" target="_blank" class="font-bold text-sm text-blue-600 hover:underline truncate max-w-[190px]"></a>
                                            <span id="ghVisibilityBadge" class="px-2 py-0.5 rounded text-[10px] font-bold"></span>
                                        </div>
                                        <div class="flex items-center gap-3 text-xs text-gray-500 mt-1">
                                            <span><i class="fas fa-code-branch text-gray-400 mr-1"></i><span id="ghDefaultBranch">main</span></span>
                                            <span><i class="fas fa-circle text-[8px] text-yellow-500 mr-1"></i><span id="ghLanguage">PHP</span></span>
                                        </div>
                                    </div>

                                    <!-- Latest Commit Box -->
                                    <div class="bg-gray-50 border border-gray-200 rounded-lg p-2.5">
                                        <div class="text-[10px] uppercase font-bold text-gray-400 tracking-wider mb-1 flex items-center justify-between">
                                            <span>Ultimo Commit</span>
                                            <span id="ghCommitTime" class="text-gray-500 font-normal"></span>
                                        </div>
                                        <p id="ghCommitMessage" class="text-xs font-medium text-gray-800 line-clamp-2 mb-2"></p>
                                        <div class="flex items-center justify-between text-xs text-gray-500 pt-1 border-t border-gray-100">
                                            <div class="flex items-center gap-1.5 truncate max-w-[150px]">
                                                <img id="ghAuthorAvatar" src="" class="w-4 h-4 rounded-full bg-gray-200">
                                                <span id="ghAuthorName" class="font-medium text-gray-700 truncate"></span>
                                            </div>
                                            <a id="ghCommitSha" href="#" target="_blank" class="font-mono text-[11px] text-blue-600 hover:underline bg-white px-1.5 py-0.5 rounded border border-gray-200"></a>
                                        </div>
                                    </div>

                                    <!-- Action Buttons -->
                                    <div class="pt-1 flex gap-2">
                                        <a id="ghOpenBtn" href="#" target="_blank" class="flex-1 text-center py-1.5 px-3 bg-gray-900 hover:bg-black text-white rounded text-xs font-medium transition flex items-center justify-center gap-1.5">
                                            <i class="fab fa-github"></i> Abrir no GitHub
                                        </a>
                                    </div>
                                </div>
                            </div>
                            <!-- Seção Gerenciar Hospedagem WHM -->
                            <?php $whmProjEnabled = function_exists('isModuleEnabled') ? isModuleEnabled('hospedagem') : false; ?>
                            <div id="whmManagementSection" class="<?= $whmProjEnabled ? '' : 'hidden ' ?>border border-gray-200 rounded-lg p-4 bg-gray-50" style="<?= ($whmProjEnabled && !empty($project['whm_account_ref'])) ? '' : 'display: none;' ?>">
                                <h3 class="text-sm font-semibold text-gray-900 mb-3 flex items-center">
                                    <i class="fas fa-server text-blue-600 mr-2"></i>
                                    Gerenciar Hospedagem
                                </h3>
                                <div class="space-y-2">
                                    <button id="whmSuspendBtn" onclick="whmSuspendProjectAdmin()" class="w-full px-4 py-2.5 bg-red-600 text-white rounded-lg hover:bg-red-700 transition font-medium text-sm" style="display: none;">
                                        <i class="fas fa-pause mr-2"></i>Suspender Conta
                                    </button>
                                    <button id="whmUnsuspendBtn" onclick="whmUnsuspendProjectAdmin()" class="w-full px-4 py-2.5 bg-green-600 text-white rounded-lg hover:bg-green-700 transition font-medium text-sm" style="display: none;">
                                        <i class="fas fa-play mr-2"></i>Reativar Conta
                                    </button>
                                </div>
                                <p class="text-xs text-gray-500 mt-2">Suspender/reativar no servidor WHM</p>
                            </div>

                            <?php if (!$hideChangePlan): ?>
                            <!-- Seção Mudar de Plano -->
                            <div class="border border-gray-200 rounded-lg p-4 bg-gray-50">
                                <h3 class="text-sm font-semibold text-gray-900 mb-3 flex items-center">
                                    <i class="fas fa-exchange-alt text-purple-600 mr-2"></i>
                                    Mudar de Plano
                                </h3>
                                <div class="space-y-3">
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">Novo Plano</label>
                                        <select id="changePlanSelect" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 text-sm">
                                            <option value="">Selecione um novo plano...</option>
                                            <?php foreach ($plans as $plan): ?>
                                                <option value="<?= (int)$plan['id'] ?>">
                                                    <?= htmlspecialchars($plan['name']) ?>
                                                    <?php if (!$hideClientValues): ?>
                                                    (R$ <?= number_format($plan['price'] ?? $plan['monthly_value'] ?? 0, 2, ',', '.') ?>)
                                                    <?php endif; ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <button onclick="changeProjectPlanAdmin()" class="w-full px-4 py-2.5 bg-purple-600 text-white rounded-lg hover:bg-purple-700 transition font-medium text-sm">
                                        <i class="fas fa-sync-alt mr-2"></i>Atualizar Plano e Assinatura
                                    </button>
                                    <p class="text-xs text-gray-500">A assinatura no Asaas será atualizada automaticamente</p>
                                </div>
                            </div>
                            <?php endif; ?>

                            <!-- Seção Valor do Projeto (desenvolvimento avulso, separado da mensalidade) -->
                            <?php if (!$hideClientValues): ?>
                            <div class="border border-gray-200 rounded-lg p-4 bg-gray-50">
                                <h3 class="text-sm font-semibold text-gray-900 mb-3 flex items-center">
                                    <i class="fas fa-file-invoice-dollar text-emerald-600 mr-2"></i>
                                    Valor do Projeto
                                </h3>
                                <div class="space-y-3">
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">Valor total (desenvolvimento)</label>
                                        <div class="flex gap-2">
                                            <input type="number" id="devValueInput" step="0.01" min="0" placeholder="0,00"
                                                   value="<?= $project['development_value'] !== null ? number_format((float)$project['development_value'], 2, '.', '') : '' ?>"
                                                   class="flex-1 px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 text-sm">
                                            <button onclick="saveDevelopmentValue()" class="px-3 py-2 bg-gray-700 text-white rounded-lg hover:bg-gray-800 text-sm" title="Salvar valor">
                                                <i class="fas fa-save"></i>
                                            </button>
                                        </div>
                                        <p class="text-xs text-gray-500 mt-1">Separado do plano de manutenção mensal — pra cobrança fechada de desenvolvimento.</p>
                                    </div>

                                    <div class="grid grid-cols-2 gap-2 text-center">
                                        <div class="bg-white rounded-lg border border-gray-200 p-2">
                                            <p class="text-[10px] text-gray-500 uppercase font-semibold">Recebido</p>
                                            <p id="devValuePaid" class="text-sm font-bold text-emerald-600">R$ 0,00</p>
                                        </div>
                                        <div class="bg-white rounded-lg border border-gray-200 p-2">
                                            <p class="text-[10px] text-gray-500 uppercase font-semibold">Saldo devedor</p>
                                            <p id="devValueBalance" class="text-sm font-bold text-red-600">R$ 0,00</p>
                                        </div>
                                    </div>

                                    <div>
                                        <p class="text-[10px] text-gray-500 uppercase font-semibold mb-1">Pagamentos / Cobranças</p>
                                        <div id="devChargesList" class="space-y-1 max-h-48 overflow-y-auto">
                                            <p class="text-gray-400 text-xs text-center py-2">Carregando...</p>
                                        </div>
                                    </div>

                                    <div class="grid grid-cols-2 gap-2">
                                        <button onclick="showRegisterManualPaymentModal()" class="px-3 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 text-xs font-medium">
                                            <i class="fas fa-hand-holding-usd mr-1"></i>Registrar Recebido
                                        </button>
                                        <button onclick="showGenerateChargeModal()" class="px-3 py-2 bg-purple-600 text-white rounded-lg hover:bg-purple-700 text-xs font-medium">
                                            <i class="fas fa-file-invoice mr-1"></i>Gerar Cobrança
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (empty($hiddenTabsMap['training'])): ?>
                <div id="tab-training" class="project-tab-panel hidden space-y-4">
                    <div class="flex justify-between items-center mb-4 bg-gray-50 p-4 rounded-lg border border-gray-200">
                        <div>
                            <h3 class="text-lg font-semibold text-gray-900">Treinamento do Projeto</h3>
                            <p class="text-sm text-gray-500">Adicione vídeos do YouTube para treinamento do cliente.</p>
                        </div>
                        <button onclick="showAddVideoModal()" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 text-sm font-medium flex items-center gap-2">
                            <i class="fas fa-plus"></i> Adicionar Vídeo
                        </button>
                    </div>
                    
                    <div id="trainingVideosList" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                        <!-- Vídeos serão inseridos aqui -->
                        <div class="col-span-full py-12 text-center text-gray-400">
                             <i class="fas fa-video text-4xl mb-3 opacity-20"></i>
                             <p>Nenhum vídeo de treinamento adicionado ainda.</p>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (empty($hiddenTabsMap['tasks'])): ?>
                <!-- Aba Tarefas (Kanban) -->
                <div id="tab-tasks" class="project-tab-panel hidden">
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-gray-900">Quadro de Tarefas</h3>
                        <button onclick="openRunrunCreateModal({ project_id: projectId })" class="px-4 py-2 bg-blue-600 text-white rounded-xl hover:bg-blue-700 text-sm font-semibold shadow-sm hover:shadow transition flex items-center gap-2">
                            <i class="fas fa-plus"></i> Nova Tarefa
                        </button>
                    </div>
                    
                    <!-- Barra de Resumo Executivo de Horas do Projeto -->
                    <div class="mb-5 bg-gradient-to-r from-slate-50 via-blue-50/40 to-slate-50 border border-slate-200/80 rounded-2xl p-4 shadow-2xs">
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 items-center" id="projBarGridContainer">
                            
                            <!-- KPI 1: Horas Investidas -->
                            <div class="flex items-center gap-3.5 bg-white p-3 rounded-xl border border-gray-100 shadow-2xs">
                                <div class="w-10 h-10 rounded-xl bg-blue-100 text-blue-600 flex items-center justify-center text-lg shrink-0">
                                    <i class="fas fa-hourglass-half"></i>
                                </div>
                                <div class="min-w-0">
                                    <div class="text-[11px] font-bold uppercase tracking-wider text-gray-400">Horas Investidas</div>
                                    <div class="text-lg font-black text-gray-900 flex items-center gap-1.5 leading-tight">
                                        <span id="projBarTotalHours">00h00</span>
                                        <span class="text-[11px] font-semibold text-blue-600 bg-blue-50 px-1.5 py-0.5 rounded-full" id="projBarTasksCount">0 tarefas</span>
                                    </div>
                                </div>
                            </div>

                            <!-- KPI 2: Estimativa vs Realizado -->
                            <div class="bg-white p-3 rounded-xl border border-gray-100 shadow-2xs">
                                <div class="flex justify-between items-center text-[11px] mb-1">
                                    <span class="font-bold uppercase tracking-wider text-gray-400">Estimado vs Realizado</span>
                                    <span class="font-bold text-gray-700" id="projBarEstHours">00h / 00h</span>
                                </div>
                                <div class="w-full bg-gray-100 rounded-full h-2 overflow-hidden">
                                    <div id="projBarProgressBar" class="bg-blue-600 h-2 rounded-full transition-all duration-500" style="width: 0%"></div>
                                </div>
                                <div class="flex justify-between items-center text-[10px] text-gray-400 mt-1">
                                    <span id="projBarPercentText">0% consumido</span>
                                    <span id="projBarCompletedRatio">0/0 concluídas</span>
                                </div>
                            </div>

                            <!-- KPI 3: Valor Apurado das Horas (Visível somente para Super Admin quando houver valor) -->
                            <div id="projBarCardValue" class="hidden bg-white p-3 rounded-xl border border-emerald-100 shadow-2xs">
                                <div class="flex items-center justify-between text-[11px] mb-0.5">
                                    <span class="font-bold uppercase tracking-wider text-gray-400">Valor Apurado</span>
                                    <span class="text-[10px] font-bold text-emerald-700 bg-emerald-50 px-1.5 py-0.2 rounded border border-emerald-200">Horas</span>
                                </div>
                                <div class="text-lg font-black text-emerald-600 leading-tight" id="projBarValueAmount">
                                    R$ 0,00
                                </div>
                                <div class="text-[10px] text-gray-400 mt-1 truncate">
                                    Cálculo das horas trabalhadas
                                </div>
                            </div>

                            <!-- KPI 4: Ações e Equipe -->
                            <div class="flex flex-col justify-center gap-2 bg-white p-3 rounded-xl border border-gray-100 shadow-2xs">
                                <button type="button" onclick="openProjectTimesheetModal()" class="w-full py-2 px-3 bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 rounded-xl text-xs font-bold transition flex items-center justify-center gap-2 group">
                                    <i class="fas fa-file-invoice text-blue-600 group-hover:scale-110 transition-transform"></i>
                                    <span>Extrato & Relatório de Horas</span>
                                </button>
                                <div class="flex items-center justify-between text-[11px] text-gray-500 px-1" id="projBarCollabsStack">
                                    <span class="text-gray-400">Equipe:</span>
                                    <div class="flex items-center -space-x-1.5 overflow-hidden" id="projBarCollabsAvatars">
                                        <!-- Avatares -->
                                    </div>
                                </div>
                            </div>

                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-5 gap-4" id="kanbanBoard">
                        <!-- Não Iniciado -->
                        <div class="bg-gray-50 rounded-lg p-3">
                            <h4 class="font-semibold text-sm text-gray-700 mb-3 flex items-center">
                                <span class="w-3 h-3 bg-gray-400 rounded-full mr-2"></span>
                                Não Iniciado
                            </h4>
                            <div class="space-y-2 min-h-[200px]" id="kanban-not_started" data-status="not_started">
                                <!-- Cards de tarefas serão inseridos aqui -->
                            </div>
                        </div>
                        
                        <!-- Em Progresso -->
                        <div class="bg-blue-50 rounded-lg p-3">
                            <h4 class="font-semibold text-sm text-blue-700 mb-3 flex items-center">
                                <span class="w-3 h-3 bg-blue-500 rounded-full mr-2"></span>
                                Em Progresso
                            </h4>
                            <div class="space-y-2 min-h-[200px]" id="kanban-in_progress" data-status="in_progress">
                                <!-- Cards de tarefas serão inseridos aqui -->
                            </div>
                        </div>
                        
                        <!-- Em Teste -->
                        <div class="bg-yellow-50 rounded-lg p-3">
                            <h4 class="font-semibold text-sm text-yellow-700 mb-3 flex items-center">
                                <span class="w-3 h-3 bg-yellow-500 rounded-full mr-2"></span>
                                Em Teste
                            </h4>
                            <div class="space-y-2 min-h-[200px]" id="kanban-testing" data-status="testing">
                                <!-- Cards de tarefas serão inseridos aqui -->
                            </div>
                        </div>
                        
                        <!-- Aguardando Feedback -->
                        <div class="bg-purple-50 rounded-lg p-3">
                            <h4 class="font-semibold text-sm text-purple-700 mb-3 flex items-center">
                                <span class="w-3 h-3 bg-purple-500 rounded-full mr-2"></span>
                                Aguardando Feedback
                            </h4>
                            <div class="space-y-2 min-h-[200px]" id="kanban-awaiting_feedback" data-status="awaiting_feedback">
                                <!-- Cards de tarefas serão inseridos aqui -->
                            </div>
                        </div>
                        
                        <!-- Completo -->
                        <div class="bg-green-50 rounded-lg p-3">
                            <h4 class="font-semibold text-sm text-green-700 mb-3 flex items-center">
                                <span class="w-3 h-3 bg-green-500 rounded-full mr-2"></span>
                                Completo
                            </h4>
                            <div class="space-y-2 min-h-[200px]" id="kanban-completed" data-status="completed">
                                <!-- Cards de tarefas serão inseridos aqui -->
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (empty($hiddenTabsMap['tickets'])): ?>
                <!-- Aba Tickets (Chamados) -->
                <div id="tab-tickets" class="project-tab-panel hidden space-y-4">
                    <div class="flex flex-col md:flex-row justify-between items-center bg-gray-50 p-4 rounded-lg border border-gray-200 gap-4">
                        <div>
                            <h3 class="text-lg font-semibold text-gray-900">Chamados do Projeto</h3>
                            <p class="text-sm text-gray-500">Gerencie solicitações de suporte vinculadas a este projeto.</p>
                        </div>
                        <button type="button" onclick="openCreateProjectTicket()" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 text-sm font-medium flex items-center gap-2 transition shadow-sm">
                             <i class="fas fa-plus"></i> Abrir Chamado
                        </button>
                    </div>

                    <div class="overflow-hidden border border-gray-200 rounded-xl bg-white shadow-sm">
                        <table class="w-full text-sm">
                            <thead class="bg-gray-50 text-gray-600 border-b border-gray-200">
                                <tr>
                                    <th class="text-left px-4 py-3 font-medium uppercase text-xs tracking-wider">Assunto</th>
                                    <th class="text-left px-4 py-3 font-medium uppercase text-xs tracking-wider">Status</th>
                                    <th class="text-left px-4 py-3 font-medium uppercase text-xs tracking-wider">Prioridade</th>
                                    <th class="text-left px-4 py-3 font-medium uppercase text-xs tracking-wider">Serviço</th>
                                    <th class="text-left px-4 py-3 font-medium uppercase text-xs tracking-wider">Última Atualização</th>
                                    <th class="text-right px-4 py-3 font-medium uppercase text-xs tracking-wider">Ações</th>
                                </tr>
                            </thead>
                            <tbody id="projectTicketsList" class="divide-y divide-gray-100">
                                <tr><td colspan="6" class="p-8 text-center text-gray-400">
                                    <i class="fas fa-spinner fa-spin mr-2"></i>Carregando chamados...
                                </td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (empty($hiddenTabsMap['notes'])): ?>
                <!-- Aba Notas -->
                <div id="tab-notes" class="project-tab-panel hidden">
                    <div class="mb-4">
                        <h3 class="text-lg font-semibold text-gray-900 mb-3">Notas</h3>
                        <p class="text-sm text-gray-600 mb-4">Anotações internas do projeto com editor de texto completo.</p>
                        
                        <button onclick="addNote()" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 text-sm font-medium">
                            <i class="fas fa-sticky-note mr-2"></i>
                            Nova Nota
                        </button>
                    </div>
                    
                    <div class="space-y-3" id="notesList">
                        <!-- Notas serão inseridas aqui -->
                    </div>
                </div>
                <?php endif; ?>

                <?php if (empty($hiddenTabsMap['comments'])): ?>
                <!-- Aba Comentários -->
                <div id="tab-comments" class="project-tab-panel hidden">
                    <div class="mb-4">
                        <h3 class="text-lg font-semibold text-gray-900 mb-3">Comentários do Projeto</h3>
                        <p class="text-sm text-gray-600 mb-4">Converse com a equipe e o cliente sobre o andamento do projeto.</p>
                        
                        <!-- Formulário de novo comentário -->
                        <div class="bg-gray-50 border border-gray-200 rounded-lg p-4 mb-4">
                            <textarea id="newCommentText" rows="3" class="w-full px-3 py-2 border border-gray-300 rounded-lg mb-2" placeholder="Digite seu comentário..."></textarea>
                            <div class="flex items-center justify-between">
                                <label class="flex items-center text-sm text-gray-700">
                                    <input type="checkbox" id="commentIsInternal" class="mr-2">
                                    <span>Comentário interno (apenas equipe)</span>
                                </label>
                                <button onclick="addComment()" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 text-sm font-medium">
                                    <i class="fas fa-paper-plane mr-2"></i>Enviar
                                </button>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Lista de comentários -->
                    <div class="space-y-3" id="commentsList">
                        <!-- Comentários serão inseridas aqui -->
                    </div>
                </div>
                <?php endif; ?>

                <?php if (empty($hiddenTabsMap['files'])): ?>
                <!-- Aba Arquivos -->
                <div id="tab-files" class="project-tab-panel hidden">
                    <!-- Banner Google Drive do Projeto -->
                    <div class="mb-5 bg-gradient-to-r from-amber-50 to-orange-50 border border-amber-200 rounded-xl p-4 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
                        <div class="flex items-center gap-3">
                            <div class="w-11 h-11 bg-white rounded-xl shadow-xs border border-amber-200 flex items-center justify-center flex-shrink-0">
                                <i class="fab fa-google-drive text-amber-600 text-2xl"></i>
                            </div>
                            <div>
                                <h4 class="text-sm font-bold text-gray-900 flex items-center gap-2">
                                    Pasta Oficial no Google Drive
                                    <span id="driveBadgeStatus" class="text-[10px] px-2 py-0.5 rounded-full font-semibold bg-gray-200 text-gray-700">Não vinculada</span>
                                </h4>
                                <p class="text-xs text-gray-600 mt-0.5" id="driveTextStatus">Centralize fotos em alta, arquivos do Illustrator/Photoshop e vídeos pesados.</p>
                            </div>
                        </div>
                        <div class="flex items-center gap-2 w-full sm:w-auto">
                            <button type="button" onclick="openDriveFolderLink()" id="btnOpenDriveFolder" class="flex-1 sm:flex-none px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold rounded-lg transition flex items-center justify-center gap-1.5 shadow-sm">
                                <i class="fab fa-google-drive"></i> Abrir no Drive
                            </button>
                            <button type="button" onclick="editDriveFolderLink()" class="px-3 py-2 bg-white hover:bg-gray-100 text-gray-700 border border-gray-300 text-xs font-medium rounded-lg transition" title="Editar Link da Pasta">
                                <i class="fas fa-edit"></i>
                            </button>
                        </div>
                    </div>
                    <div class="mb-4">
                        <h3 class="text-lg font-semibold text-gray-900 mb-3">Arquivos do Projeto</h3>
                        <p class="text-sm text-gray-600 mb-4">Faça upload de arquivos relacionados ao projeto. Arraste e solte ou clique para selecionar.</p>
                        
                        <!-- Área de upload drag & drop -->
                        <div id="dropZone" class="border-2 border-dashed border-gray-300 rounded-lg p-8 text-center bg-gray-50 hover:bg-gray-100 transition cursor-pointer mb-4">
                            <i class="fas fa-cloud-upload-alt text-4xl text-gray-400 mb-3"></i>
                            <p class="text-gray-700 font-medium mb-1">Arraste arquivos aqui ou clique para selecionar</p>
                            <p class="text-sm text-gray-500">Tamanho máximo: 50MB por arquivo</p>
                            <input type="file" id="fileInput" class="hidden" multiple>
                        </div>
                        
                        <!-- Opções de upload -->
                        <div class="bg-gray-50 border border-gray-200 rounded-lg p-3 mb-4 hidden" id="uploadOptions">
                            <div class="flex items-center justify-between">
                                <label class="flex items-center text-sm text-gray-700">
                                    <input type="checkbox" id="fileIsPublic" checked class="mr-2">
                                    <span>Visível para o cliente</span>
                                </label>
                                <button onclick="uploadFiles()" class="px-4 py-2 bg-green-600 text-white rounded-lg hover:bg-green-700 text-sm font-medium">
                                    <i class="fas fa-upload mr-2"></i>Fazer Upload
                                </button>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Lista de arquivos -->
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4" id="filesList">
                        <!-- Arquivos serão inseridos aqui -->
                    </div>
                </div>
                <?php endif; ?>

                <?php if (empty($hiddenTabsMap['briefing'])): ?>
                <!-- Aba Briefings -->
                <div id="tab-briefing" class="project-tab-panel hidden">
                    <div class="mb-4 flex items-center justify-between">
                        <div>
                            <h3 class="text-lg font-semibold text-gray-900 mb-1">Entrevistas de Briefing com IA</h3>
                            <p class="text-sm text-gray-600">Conversas fluidas conduzidas pelo Agente IA (texto, áudio e anexos) de acordo com as respostas do cliente</p>
                        </div>
                        <?php if ($userRole !== 'client'): ?>
                        <?php $agency360ProjEnabled = function_exists('isModuleEnabled') ? (isModuleEnabled('agencia_360_social') || isModuleEnabled('agencia_360_auditor')) : false; ?>
                        <div class="flex flex-wrap items-center gap-2">
                            <?php if ($agency360ProjEnabled): ?>
                            <a href="social_studio_admin.php?project_id=<?= (int)$projectId ?>" class="px-3.5 py-2 bg-pink-50 hover:bg-pink-100 text-pink-700 border border-pink-200 rounded-lg transition text-sm font-semibold">
                                <i class="fas fa-photo-film mr-1.5"></i>Social Studio
                            </a>
                            <button onclick="openGenerateWebPreviewModal()" class="px-4 py-2 bg-gradient-to-r from-blue-600 to-indigo-600 text-white rounded-lg hover:from-blue-700 hover:to-indigo-700 transition text-sm font-semibold shadow-sm">
                                <i class="fas fa-rocket mr-1.5"></i>Gerar Prévia do Site
                            </button>
                            <?php endif; ?>
                            <button onclick="showNewBriefingModal()" class="px-4 py-2 bg-purple-600 text-white rounded-lg hover:bg-purple-700 transition text-sm font-medium shadow-sm">
                                <i class="fas fa-comments mr-2"></i>Nova Entrevista IA
                            </button>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Lista de Briefings -->
                    <div id="briefingsList" class="space-y-4">
                        <div class="text-center py-8 text-gray-500">
                            <i class="fas fa-spinner fa-spin text-2xl mb-2"></i>
                            <p>Carregando briefings...</p>
                        </div>
                    </div>

                    <?php if (function_exists('isModuleEnabled') && (isModuleEnabled('agencia_360_social') || isModuleEnabled('agencia_360_auditor'))): ?>
                    <?php include __DIR__ . '/partials/project_web_previews.php'; ?>
                    <?php include __DIR__ . '/partials/project_briefing_dossier.php'; ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if (!$hideContracts): ?>
                <!-- Aba Contratos Renovada -->
                <div id="tab-contracts" class="project-tab-panel hidden space-y-4">
                    <div class="flex justify-between items-center bg-gray-50 p-4 rounded-lg border border-gray-200">
                        <div>
                            <h3 class="text-lg font-semibold text-gray-900">Contratos do Projeto</h3>
                            <p class="text-sm text-gray-500">Gerencie e gere contratos automáticos para este projeto.</p>
                        </div>
                        <button onclick="openProjectDocModal('CONTRACT')" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 text-sm font-medium flex items-center gap-2">
                             <i class="fas fa-plus"></i> Novo Contrato
                        </button>
                    </div>

                    <div class="overflow-x-auto border border-gray-200 rounded-lg">
                        <table class="w-full text-sm bg-white">
                            <thead class="bg-gray-50 text-gray-600 border-b border-gray-200">
                                <tr>
                                    <th class="text-left px-4 py-3 font-medium">Título</th>
                                    <th class="text-left px-4 py-3 font-medium">Status</th>
                                    <th class="text-left px-4 py-3 font-medium">Criado em</th>
                                    <th class="text-left px-4 py-3 font-medium">Link Público</th>
                                    <th class="text-right px-4 py-3 font-medium">Ações</th>
                                </tr>
                            </thead>
                            <tbody id="projectContractsList">
                                <tr><td colspan="5" class="p-4 text-center text-gray-400">Carregando...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!$hideProposals): ?>
                <!-- Aba Propostas Renovada -->
                <div id="tab-proposals" class="project-tab-panel hidden space-y-4">
                    <div class="flex justify-between items-center bg-gray-50 p-4 rounded-lg border border-gray-200">
                        <div>
                            <h3 class="text-lg font-semibold text-gray-900">Propostas Comerciais</h3>
                            <p class="text-sm text-gray-500">Envie propostas detalhadas e acompanhe o aceite.</p>
                        </div>
                        <button onclick="openProjectDocModal('PROPOSAL')" class="px-4 py-2 bg-purple-600 text-white rounded-lg hover:bg-purple-700 text-sm font-medium flex items-center gap-2">
                             <i class="fas fa-plus"></i> Nova Proposta
                        </button>
                    </div>

                    <div class="overflow-x-auto border border-gray-200 rounded-lg">
                        <table class="w-full text-sm bg-white">
                            <thead class="bg-gray-50 text-gray-600 border-b border-gray-200">
                                <tr>
                                    <th class="text-left px-4 py-3 font-medium">Título</th>
                                    <th class="text-left px-4 py-3 font-medium">Status</th>
                                    <th class="text-left px-4 py-3 font-medium">Criado em</th>
                                    <th class="text-left px-4 py-3 font-medium">Link Público</th>
                                    <th class="text-right px-4 py-3 font-medium">Ações</th>
                                </tr>
                            </thead>
                            <tbody id="projectProposalsList">
                                <tr><td colspan="5" class="p-4 text-center text-gray-400">Carregando...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (empty($hiddenTabsMap['checklists'])): ?>
                <!-- Aba Checklists -->
                <div id="tab-checklists" class="project-tab-panel hidden space-y-4">
                    <div class="flex justify-between items-center bg-gray-50 p-4 rounded-lg border border-gray-200">
                        <div>
                            <h3 class="text-lg font-semibold text-gray-900">Checklists do Projeto</h3>
                            <p class="text-sm text-gray-500">Acompanhe tarefas de entrega vinculadas a este projeto usando um modelo de checklist.</p>
                        </div>
                        <button onclick="openProjectDocModal('CHECKLIST')" class="px-4 py-2 bg-green-600 text-white rounded-lg hover:bg-green-700 text-sm font-medium flex items-center gap-2">
                             <i class="fas fa-plus"></i> Novo Checklist
                        </button>
                    </div>

                    <div class="overflow-x-auto border border-gray-200 rounded-lg">
                        <table class="w-full text-sm bg-white">
                            <thead class="bg-gray-50 text-gray-600 border-b border-gray-200">
                                <tr>
                                    <th class="text-left px-4 py-3 font-medium">Título</th>
                                    <th class="text-left px-4 py-3 font-medium">Status</th>
                                    <th class="text-left px-4 py-3 font-medium">Criado em</th>
                                    <th class="text-left px-4 py-3 font-medium">Link Público</th>
                                    <th class="text-right px-4 py-3 font-medium">Ações</th>
                                </tr>
                            </thead>
                            <tbody id="projectChecklistsList">
                                <tr><td colspan="5" class="p-4 text-center text-gray-400">Carregando...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!$hideInvoices): ?>
                <!-- Aba Notas Fiscais -->
                <div id="tab-invoices" class="project-tab-panel hidden space-y-4">
                    <div class="mb-4">
                        <h3 class="text-lg font-semibold text-gray-900 mb-3">Notas Fiscais do Projeto</h3>
                        <p class="text-sm text-gray-600 mb-4">Faça upload de notas fiscais em PDF para o cliente visualizar.</p>
                    </div>

                    <!-- Formulário de Upload -->
                    <!-- Card de Emissão Automática de NFS-e (Asaas) -->
                    <div class="bg-gradient-to-r from-emerald-50 via-teal-50 to-green-50 border border-emerald-200 rounded-xl p-5 mb-5 shadow-sm">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                            <div class="flex items-start gap-3.5">
                                <div class="w-10 h-10 rounded-xl bg-emerald-600 text-white flex items-center justify-center text-lg shrink-0 shadow-sm">
                                    <i class="fas fa-file-invoice"></i>
                                </div>
                                <div>
                                    <div class="flex items-center gap-2">
                                        <h4 class="font-bold text-gray-900 text-base">Emissão Automática de NFS-e (Asaas)</h4>
                                        <span id="projectNfeBadgeStatus" class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-gray-100 text-gray-600">
                                            Inativo
                                        </span>
                                    </div>
                                    <p class="text-xs text-gray-600 mt-1 max-w-xl">
                                        Controle por projeto: você pode emitir nota fiscal para este projeto específico e não emitir para outros do mesmo cliente. As notas são geradas pelo Asaas e enviadas automaticamente.
                                    </p>
                                </div>
                            </div>
                            <label class="relative inline-flex items-center cursor-pointer shrink-0">
                                <input type="checkbox" id="projectNfeAuto" class="sr-only peer" onchange="toggleProjectNfeUI(this.checked)">
                                <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-emerald-600"></div>
                                <span class="ml-2 text-sm font-semibold text-gray-800" id="projectNfeToggleLabel">Ativar</span>
                            </label>
                        </div>

                        <!-- Opções detalhadas de NFS-e -->
                        <div id="projectNfeOptionsBox" class="mt-4 pt-4 border-t border-emerald-200 grid grid-cols-1 md:grid-cols-2 gap-4 hidden">
                            <div>
                                <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1.5">
                                    <i class="fas fa-clock mr-1 text-emerald-600"></i>Momento da Emissão
                                </label>
                                <select id="projectNfeTrigger" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500">
                                    <option value="on_payment">Ao Confirmar Pagamento (Recomendado p/ MEI - sem risco de inadimplência)</option>
                                    <option value="on_creation">Ao Gerar Cobrança (Para empresas/CNPJ que exigem nota para agendar)</option>
                                </select>
                                <p class="text-[11px] text-gray-500 mt-1">Define quando a NFS-e é enviada para a prefeitura e anexada à fatura/recibo.</p>
                            </div>

                            <div>
                                <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1.5">
                                    <i class="fas fa-align-left mr-1 text-emerald-600"></i>Descrição do Serviço na NFS-e
                                </label>
                                <input type="text" id="projectNfeDescription" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500" placeholder="Ex: Prestação de serviços de desenvolvimento e manutenção de website">
                                <p class="text-[11px] text-gray-500 mt-1">Se em branco, usará a descrição padrão do projeto ou plano.</p>
                            </div>

                            <div class="md:col-span-2 flex items-center justify-between pt-2">
                                <div class="text-xs text-emerald-800 flex items-center gap-1.5">
                                    <i class="fas fa-shield-alt text-emerald-600"></i>
                                    <span>Integração nativa com Certificado Digital A1 no Asaas. Isenção de ISS aplicada para MEI.</span>
                                </div>
                                <button type="button" onclick="saveProjectNfeConfig()" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-bold transition flex items-center gap-2 shadow-sm">
                                    <i class="fas fa-save"></i>
                                    <span>Salvar Regra de Nota Fiscal</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <form id="invoiceUploadForm" class="bg-gray-50 border border-gray-200 rounded-lg p-4 mb-4" onsubmit="uploadInvoice(event)">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Número da NF</label>
                                <input type="text" id="invoiceNumber" class="w-full px-3 py-2 border border-gray-300 rounded-lg" placeholder="Ex: 12345">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Data de Emissão</label>
                                <input type="date" id="invoiceIssueDate" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Valor (R$)</label>
                                <input type="number" step="0.01" min="0" id="invoiceAmount" class="w-full px-3 py-2 border border-gray-300 rounded-lg" placeholder="0.00">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Arquivo PDF <span class="text-red-500">*</span></label>
                                <input type="file" id="invoiceFile" accept=".pdf" required onchange="autoParsePdfInvoice(this, false)" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                                <div id="pdfParseStatus" class="hidden"></div>
                            </div>
                            <div class="md:col-span-2">
                                <label class="block text-sm font-medium text-gray-700 mb-1">Observações</label>
                                <textarea id="invoiceNotes" rows="2" class="w-full px-3 py-2 border border-gray-300 rounded-lg" placeholder="Observações adicionais..."></textarea>
                            </div>
                        </div>
                        <div class="flex justify-end">
                            <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 text-sm font-medium">
                                <i class="fas fa-upload mr-2"></i>Enviar Nota Fiscal
                            </button>
                        </div>
                    </form>

                    <!-- Lista de Notas Fiscais -->
                    <div class="border border-gray-200 rounded-lg overflow-hidden">
                        <table class="w-full text-sm">
                            <thead class="bg-gray-50 text-gray-600">
                                <tr>
                                    <th class="text-left px-3 py-2">Arquivo</th>
                                    <th class="text-left px-3 py-2">Número NF</th>
                                    <th class="text-left px-3 py-2">Data Emissão</th>
                                    <th class="text-left px-3 py-2">Valor</th>
                                    <th class="text-left px-3 py-2">Upload</th>
                                    <th class="text-right px-3 py-2">Ações</th>
                                </tr>
                            </thead>
                            <tbody id="invoicesList">
                                <tr>
                                    <td colspan="6" class="text-center py-4 text-gray-500">
                                        <i class="fas fa-spinner fa-spin mr-2"></i>Carregando...
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>

<?php include __DIR__ . '/partials/modal_create_ticket.php'; ?>

<script>
    const PROJECT_ID = <?= json_encode($projectId) ?>;
    const CLIENT_ID = <?= json_encode($clientId) ?>;

    function openCreateProjectTicket() {
        console.log('openCreateProjectTicket called');
        console.log('CLIENT_ID:', CLIENT_ID, 'PROJECT_ID:', PROJECT_ID);
        // Usa a função global do partial, passando IDs para pre-seleção
        if (typeof openCreateModal === 'function') {
            openCreateModal(CLIENT_ID, PROJECT_ID)
                .then(() => console.log('Modal opened'))
                .catch(e => console.error('Error opening modal:', e));
        } else {
            console.error('Modal function openCreateModal not found');
        }
    }

    // Carregar Tickets
    async function loadProjectTickets() {
        const tbody = document.getElementById('projectTicketsList');
        // Se a aba não estiver visível, talvez não carregar? 
        // Mas vamos carregar sempre que chamar para garantir
        
        try {
            // Reusing api_tickets logic assuming it supports filtering by project_id in list
            // Se não suportar, teremos que ajustar api_tickets.php
            // Vou assumir que api_tickets?action=list&project_id=X funciona ou vou implementar.
            // O endpoint atual de tickets lista TODOS. 
            // Vou tentar filtrar no front ou passar parametro.
            
            const res = await fetch(`api_tickets.php?action=list&project_id=${PROJECT_ID}`);
            const data = await res.json();
            
            if (data.success && data.tickets.length > 0) {
                tbody.innerHTML = data.tickets.map(t => {
                    // Status style
                    let statusClass = 'bg-gray-100 text-gray-700';
                    let statusLabel = t.status;
                    if(t.status==='open') { statusClass='bg-blue-100 text-blue-700'; statusLabel='Aberto'; }
                    else if(t.status==='in_progress') { statusClass='bg-yellow-100 text-yellow-700'; statusLabel='Em Andamento'; }
                    else if(t.status==='resolved') { statusClass='bg-green-100 text-green-700'; statusLabel='Resolvido'; }
                    
                    // Priority style
                    let prioIcon = '';
                    if(t.priority==='urgent') prioIcon = '<i class="fas fa-fire text-red-500 mr-1" title="Urgente"></i>';
                    else if(t.priority==='high') prioIcon = '<i class="fas fa-exclamation-circle text-orange-500 mr-1" title="Alta"></i>';

                    return `
                        <tr class="hover:bg-gray-50 transition cursor-pointer" onclick="window.location.href='admin.php?section=tickets&view=${t.id}'"> <!-- Redireciona para gestão de tickets -->
                            <td class="px-4 py-3">
                                <p class="font-medium text-gray-900">${t.subject}</p>
                                <p class="text-xs text-gray-500">dept: ${t.department || '-'}</p>
                            </td>
                            <td class="px-4 py-3"><span class="px-2 py-1 rounded-full text-xs font-medium ${statusClass}">${statusLabel}</span></td>
                            <td class="px-4 py-3 text-gray-600 text-sm">${prioIcon} ${t.priority}</td>
                            <td class="px-4 py-3 text-sm text-gray-600">${t.service || '-'}</td>
                             <td class="px-4 py-3 text-sm text-gray-500">${new Date(t.updated_at).toLocaleDateString()}</td>
                            <td class="px-4 py-3 text-right">
                                <button class="text-blue-600 hover:text-blue-800 p-1"><i class="fas fa-eye"></i></button>
                            </td>
                        </tr>
                    `;
                }).join('');
            } else {
                tbody.innerHTML = '<tr><td colspan="6" class="p-8 text-center text-gray-500">Nenhum chamado encontrado para este projeto.</td></tr>';
            }
        } catch(e) {
            console.error(e);
            tbody.innerHTML = '<tr><td colspan="6" class="p-4 text-center text-red-500">Erro ao carregar chamados.</td></tr>';
        }
    }

    // Hook into tab switching to load tickets
    document.addEventListener('DOMContentLoaded', () => {
        // Se a aba inicial for tickets, carregar
        if (new URLSearchParams(window.location.search).get('tab') === 'tickets') {
            loadProjectTickets();
        }
        
        // Adicionar listener nos botões de aba
        document.querySelectorAll('.project-tab').forEach(btn => {
            btn.addEventListener('click', () => {
                if (btn.dataset.tab === 'tickets') loadProjectTickets();
            });
        });
    });
</script>

<script src="https://cdn.tailwindcss.com"></script>

    <!-- Modal de Notas com WYSIWYG -->
    <div id="noteModal" class="hidden fixed inset-0 bg-black bg-opacity-50 z-50 flex items-center justify-center p-4">
        <div class="bg-white rounded-lg max-w-3xl w-full max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between p-4 border-b border-gray-200">
                <h2 class="text-lg font-semibold text-gray-900" id="noteModalTitle">Nova Nota</h2>
                <button onclick="closeNoteModal()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>
            
            <form id="noteForm" class="p-4 space-y-4" onsubmit="saveNote(event)">
                <input type="hidden" id="noteId">
                
                <!-- Título -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">
                        Título <span class="text-red-500">*</span>
                    </label>
                    <input type="text" id="noteTitle" required class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                </div>
                
                <!-- Conteúdo com WYSIWYG -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Conteúdo</label>
                    <textarea id="noteContent" class="w-full px-3 py-2 border border-gray-300 rounded-lg" rows="8"></textarea>
                </div>
                
                <!-- Botões -->
                <div class="flex items-center justify-end gap-2 pt-4 border-t border-gray-200">
                    <button type="button" onclick="closeNoteModal()" class="px-4 py-2 text-gray-700 hover:bg-gray-100 rounded-lg">
                        Cancelar
                    </button>
                    <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700">
                        Salvar Nota
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal de Tarefa Runrun.it -->
    <?php include __DIR__ . '/modal_task_runrun.php'; ?>

    <!-- Modal Editar Nota Fiscal -->
    <div id="editInvoiceModal" class="hidden fixed inset-0 bg-black bg-opacity-50 z-50 flex items-center justify-center p-4">
        <div class="bg-white rounded-lg max-w-2xl w-full max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between p-4 border-b border-gray-200">
                <h2 class="text-lg font-semibold text-gray-900">Editar Nota Fiscal</h2>
                <button onclick="closeEditInvoiceModal()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>
            
            <form id="editInvoiceForm" class="p-4 space-y-4" onsubmit="saveInvoiceEdit(event)">
                <input type="hidden" id="editInvoiceId">
                <input type="hidden" id="editInvoiceProjectId" value="<?= $projectId ?>">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Número da NF</label>
                        <input type="text" id="editInvoiceNumber" class="w-full px-3 py-2 border border-gray-300 rounded-lg" placeholder="Ex: 12345">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Data de Emissão</label>
                        <input type="date" id="editInvoiceIssueDate" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Valor (R$)</label>
                        <input type="number" step="0.01" min="0" id="editInvoiceAmount" class="w-full px-3 py-2 border border-gray-300 rounded-lg" placeholder="0.00">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Arquivo PDF <span class="text-gray-400 text-xs">(Opcional)</span></label>
                        <input type="file" id="editInvoiceFile" accept=".pdf" onchange="autoParsePdfInvoice(this, true)" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                        <div id="editPdfParseStatus" class="hidden"></div>
                        <p class="text-xs text-gray-500 mt-1">Deixe em branco para manter o arquivo atual.</p>
                    </div>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Observações</label>
                    <textarea id="editInvoiceNotes" rows="3" class="w-full px-3 py-2 border border-gray-300 rounded-lg"></textarea>
                </div>
                
                <div class="flex items-center justify-end gap-2 pt-4 border-t border-gray-200">
                    <button type="button" onclick="closeEditInvoiceModal()" class="px-4 py-2 text-gray-700 hover:bg-gray-100 rounded-lg">Cancelar</button>
                    <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700">Salvar Alterações</button>
                </div>
            </form>
        </div>
    </div>

<script src="https://cdn.ckeditor.com/4.25.1-lts/standard/ckeditor.js"></script>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<script src="js/ajax-helper.js"></script>

<script>
    const projectId = <?= (int)$projectId ?>;
    const clientId = <?= (int)$clientId ?>;
    const initialTab = <?= json_encode($initialTab) ?>;
    const planOptions = <?= json_encode($plans, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    // Perfil sem acesso a valores financeiros (permissão 'clientes_ocultar_valores') —
    // usado pro JS não tentar re-renderizar preço em cima de dados que o servidor
    // já mandou mascarados/sem esses campos.
    const hideClientValues = <?= $hideClientValues ? 'true' : 'false' ?>;

    let projectCache = null;
    let contractsLoaded = false;
    let proposalsLoaded = false;
    let briefingLoaded = false;
    let checklistsLoaded = false;
    let invoicesLoaded = false;
    let billingLoaded = false;
    let tasksLoaded = false;
    let commentsLoaded = false;
    let filesLoaded = false;
    let notesLoaded = false;

    function formatCurrency(value) {
        const number = Number(value || 0);
        return number.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, (char) => {
            const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
            return map[char] || char;
        });
    }

    async function fetchJsonSafe(url, options = {}) {
        const response = await fetch(url, options);
        const text = await response.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (e) {
            throw new Error(text || 'Resposta invalida do servidor');
        }
        if (!response.ok || data.success === false) {
            throw new Error(data.message || 'Erro ao processar a solicitacao');
        }
        return data;
    }

    function setTab(tab, updateUrl = true) {
        document.querySelectorAll('.project-tab-panel').forEach((panel) => panel.classList.add('hidden'));
        const target = document.getElementById('tab-' + tab);
        if (target) {
            target.classList.remove('hidden');
        }

        document.querySelectorAll('.project-tab').forEach((btn) => {
            const isActive = btn.dataset.tab === tab;
            btn.classList.toggle('bg-blue-600', isActive);
            btn.classList.toggle('text-white', isActive);
            btn.classList.toggle('bg-gray-100', !isActive);
            btn.classList.toggle('text-gray-700', !isActive);
        });

        if (updateUrl) {
            const url = new URL(window.location.href);
            url.searchParams.set('project_id', String(projectId));
            url.searchParams.set('tab', tab);
            window.history.replaceState({}, '', url.toString());
        }

        if (tab === 'billing' && !billingLoaded) {
            loadBilling();
        }
        if (tab === 'tasks' && !tasksLoaded) {
            loadTasks();
        }
        if (tab === 'comments' && !commentsLoaded) {
            loadComments();
        }
        if (tab === 'files' && !filesLoaded) {
            loadFiles();
        }
        if (tab === 'notes' && !notesLoaded) {
            loadNotes();
        }
        if (tab === 'briefing') {
            loadBriefings();
        }
        if (tab === 'contracts' && !contractsLoaded) {
            loadContracts();
        }
        if (tab === 'proposals' && !proposalsLoaded) {
            loadProposals();
        }
        if (tab === 'checklists' && !checklistsLoaded) {
            loadChecklists();
        }
        if (tab === 'training' && typeof loadTrainingVideos === 'function') {
            loadTrainingVideos();
        }
        if (tab === 'tickets' && typeof loadProjectTickets === 'function') {
            loadProjectTickets();
        }
    }

    function initTabs() {
        document.querySelectorAll('.project-tab').forEach((btn) => {
            btn.addEventListener('click', () => setTab(btn.dataset.tab || 'overview'));
        });
        setTab(initialTab || 'overview', false);
    }

    function fillPlanSelect(selectId, selectedId = null) {
        const select = document.getElementById(selectId);
        if (!select) return;
        select.innerHTML = '<option value="">Selecione um plano</option>';
        (planOptions || []).forEach((plan) => {
            const option = document.createElement('option');
            option.value = plan.id;
            option.textContent = hideClientValues ? plan.name : `${plan.name} - ${formatCurrency(plan.price)}`;
            if (selectedId && String(plan.id) === String(selectedId)) {
                option.selected = true;
            }
            select.appendChild(option);
        });
    }

    function toggleBillingFields() {
        const mode = (document.getElementById('billingMode')?.value || 'PLAN').toUpperCase();
        const planWrapper = document.getElementById('billingPlanWrapper');
        const manualWrapper = document.getElementById('billingManualWrapper');
        const cycleWrapper = document.getElementById('billingCycleWrapper');

        if (planWrapper) planWrapper.classList.toggle('hidden', mode !== 'PLAN');
        if (manualWrapper) manualWrapper.classList.toggle('hidden', mode !== 'MANUAL');
        if (cycleWrapper) cycleWrapper.classList.toggle('hidden', mode !== 'MANUAL');
    }

    async function loadProject() {
        const data = await fetchJsonSafe(`api_projects.php?action=get&project_id=${projectId}`);
        projectCache = data.project || null;
        if (!projectCache) return;

        const setElVal = (id, val) => { const el = document.getElementById(id); if (el) el.value = val; };
        setElVal('projectName', projectCache.name || '');
        setElVal('projectStatus', projectCache.status || 'active');
        setElVal('projectLifecycle', projectCache.lifecycle_status || 'IN_PROGRESS');
        setElVal('projectStartDate', projectCache.start_date || '');
        setElVal('projectDueDate', projectCache.due_date || '');
        setElVal('projectDomain', projectCache.domain || '');
        setElVal('projectMainUrl', projectCache.main_url || '');
        setElVal('projectRepository', projectCache.repository_url || '');
        setElVal('projectDriveUrl', projectCache.drive_folder_url || '');
        if (typeof updateDriveFolderUI === 'function') {
            updateDriveFolderUI(projectCache.drive_folder_url || '');
        }
        setElVal('projectMaintenance', projectCache.maintenance_plan_type || 'NONE');
        setElVal('projectSla', projectCache.sla_priority || 'P3');
        setElVal('projectDescription', projectCache.description || '');
        setElVal('projectWhmAccount', projectCache.whm_account_ref || '');
        setElVal('projectWhmServer', projectCache.whm_server_id || '');

        updateProjectHeader(projectCache);

        const members = Array.isArray(projectCache.members)
            ? projectCache.members.map((m) => String(m.user_id || m.id)).filter(Boolean)
            : [];
        document.querySelectorAll('#projectMembers .project-member-checkbox').forEach((cb) => {
            cb.checked = members.includes(cb.value);
        });
        if (typeof renderSelectedMemberBadges === 'function') {
            renderSelectedMemberBadges();
        }

        await loadWhmPackages();
        if (projectCache.whm_plan) {
            const whmPlan = document.getElementById('projectWhmPlan');
            if (whmPlan && !Array.from(whmPlan.options).some((opt) => opt.value === projectCache.whm_plan)) {
                const option = document.createElement('option');
                option.value = projectCache.whm_plan;
                option.textContent = projectCache.whm_plan;
                whmPlan.appendChild(option);
            }
            if (whmPlan) whmPlan.value = projectCache.whm_plan;
        }

        // Controlar visibilidade dos botões WHM
        const whmSection = document.getElementById('whmManagementSection');
        const whmSuspendBtn = document.getElementById('whmSuspendBtn');
        const whmUnsuspendBtn = document.getElementById('whmUnsuspendBtn');
        
        if (whmSection) {
            if (projectCache.whm_account_ref) {
                whmSection.style.display = 'block';
                if (projectCache.status === 'suspended') {
                    if (whmSuspendBtn) whmSuspendBtn.style.display = 'none';
                    if (whmUnsuspendBtn) whmUnsuspendBtn.style.display = 'block';
                } else {
                    if (whmSuspendBtn) whmSuspendBtn.style.display = 'block';
                    if (whmUnsuspendBtn) whmUnsuspendBtn.style.display = 'none';
                }
            } else {
                whmSection.style.display = 'none';
            }
        }

        // Preencher select de mudança de plano
        fillPlanSelect('changePlanSelect', projectCache.plan_id);
        if (typeof fetchGithubRepoCard === 'function') { fetchGithubRepoCard(); }
        if (typeof loadProfitability === 'function') { loadProfitability(); }
    }

    async function whmSuspendProjectAdmin() {
        if (!confirm('Deseja suspender a conta WHM deste projeto?\n\nIsso irá desativar o acesso ao cPanel/site.')) {
            return;
        }
        try {
            await fetchJsonSafe('api_projects.php?action=whm_suspend', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ project_id: projectId })
            });
            alert('Conta WHM suspensa com sucesso!');
            await loadProject();
        } catch (err) {
            alert('Erro ao suspender conta WHM: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function whmUnsuspendProjectAdmin() {
        if (!confirm('Deseja reativar a conta WHM deste projeto?')) {
            return;
        }
        try {
            await fetchJsonSafe('api_projects.php?action=whm_unsuspend', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ project_id: projectId })
            });
            alert('Conta WHM reativada com sucesso!');
            await loadProject();
        } catch (err) {
            alert('Erro ao reativar conta WHM: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function changeProjectPlanAdmin() {
        const newPlanId = document.getElementById('changePlanSelect').value;
        if (!newPlanId) {
            alert('Selecione um plano');
            return;
        }
        if (!confirm('Deseja mudar o plano deste projeto?\n\nA assinatura no Asaas será atualizada automaticamente com o novo valor.')) {
            return;
        }
        try {
            await fetchJsonSafe('api_projects.php?action=change_plan', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ project_id: projectId, new_plan_id: newPlanId })
            });
            alert('Plano alterado e assinatura Asaas atualizada com sucesso!');
            await loadProject();
        } catch (err) {
            alert('Erro ao mudar plano: ' + (err.message || 'Falha inesperada'));
        }
    }

    // ─── Valor do Projeto (desenvolvimento avulso, separado da mensalidade) ───

    function saveDevelopmentValue() {
        const raw = document.getElementById('devValueInput').value;
        const value = raw === '' ? null : parseFloat(raw);
        if (value !== null && (isNaN(value) || value < 0)) {
            alert('Valor inválido');
            return;
        }
        fetchJsonSafe('api_projects.php?action=update', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: projectId, development_value: value })
        }).then(() => {
            loadProjectValueSummary();
        }).catch((err) => {
            alert('Erro ao salvar valor do projeto: ' + (err.message || 'Falha inesperada'));
        });
    }

    const DEV_CHARGE_STATUS_STYLE = {
        paid: { label: 'Pago', cls: 'bg-emerald-100 text-emerald-700' },
        pending: { label: 'Pendente', cls: 'bg-yellow-100 text-yellow-700' },
        overdue: { label: 'Vencido', cls: 'bg-red-100 text-red-700' },
        cancelled: { label: 'Cancelado', cls: 'bg-gray-100 text-gray-500' },
        draft: { label: 'Rascunho', cls: 'bg-gray-100 text-gray-500' }
    };

    async function loadProjectValueSummary() {
        const listEl = document.getElementById('devChargesList');
        const paidEl = document.getElementById('devValuePaid');
        const balanceEl = document.getElementById('devValueBalance');
        if (!listEl) return;

        try {
            const data = await fetchJsonSafe(`api_charges.php?action=list&project_id=${projectId}`);
            const charges = data.charges || [];
            const paidAmount = data.stats?.paid_amount || 0;
            const devValue = parseFloat(document.getElementById('devValueInput').value || 0);

            if (paidEl) paidEl.textContent = formatCurrency(paidAmount);
            if (balanceEl) balanceEl.textContent = formatCurrency(Math.max(0, devValue - paidAmount));

            if (charges.length === 0) {
                listEl.innerHTML = '<p class="text-gray-400 text-xs text-center py-2">Nenhum pagamento registrado ainda.</p>';
                return;
            }

            listEl.innerHTML = charges.map((c) => {
                const style = DEV_CHARGE_STATUS_STYLE[c.status] || DEV_CHARGE_STATUS_STYLE.pending;
                const dateStr = c.paid_at ? c.paid_at.substring(0, 10).split('-').reverse().join('/')
                    : (c.due_date ? c.due_date.split('-').reverse().join('/') : '');
                return `
                    <div class="flex items-center justify-between bg-white border border-gray-200 rounded-lg px-2 py-1.5">
                        <div class="min-w-0">
                            <p class="text-xs font-medium text-gray-800 truncate" title="${escapeHtml(c.description || '')}">${escapeHtml(c.description || '-')}</p>
                            <p class="text-[10px] text-gray-400">${dateStr}</p>
                        </div>
                        <div class="text-right flex items-center gap-2 shrink-0">
                            <span class="text-xs font-semibold text-gray-700">${formatCurrency(c.total_amount)}</span>
                            <span class="px-1.5 py-0.5 rounded text-[9px] font-bold ${style.cls}">${style.label}</span>
                        </div>
                    </div>
                `;
            }).join('');
        } catch (err) {
            listEl.innerHTML = `<p class="text-red-500 text-xs text-center py-2">Erro ao carregar: ${escapeHtml(err.message || '')}</p>`;
        }
    }

    async function showRegisterManualPaymentModal() {
        const { value: formValues } = await Swal.fire({
            title: 'Registrar Pagamento Recebido',
            html: `
                <p class="text-xs text-gray-500 mb-3 text-left">Pra quando o cliente já pagou por fora (PIX direto, dinheiro...). Não gera nenhuma cobrança no Asaas, é só pra controle.</p>
                <input id="swal-desc" class="swal2-input" placeholder="Descrição (ex: Entrada, Parcela 2)">
                <input id="swal-amount" type="number" step="0.01" min="0.01" class="swal2-input" placeholder="Valor recebido (R$)">
                <input id="swal-date" type="date" class="swal2-input" value="${new Date().toISOString().substring(0,10)}">
                <select id="swal-method" class="swal2-input">
                    <option value="PIX">PIX</option>
                    <option value="BOLETO">Boleto</option>
                    <option value="CREDIT_CARD">Cartão</option>
                    <option value="UNDEFINED">Dinheiro/Outro</option>
                </select>
            `,
            focusConfirm: false,
            showCancelButton: true,
            confirmButtonText: 'Registrar',
            cancelButtonText: 'Cancelar',
            preConfirm: () => {
                const description = document.getElementById('swal-desc').value.trim();
                const amount = parseFloat(document.getElementById('swal-amount').value);
                const paidAt = document.getElementById('swal-date').value;
                const method = document.getElementById('swal-method').value;
                if (!description) { Swal.showValidationMessage('Descrição é obrigatória'); return false; }
                if (!amount || amount <= 0) { Swal.showValidationMessage('Informe um valor válido'); return false; }
                if (!paidAt) { Swal.showValidationMessage('Informe a data'); return false; }
                return { description, amount, paidAt, method };
            }
        });

        if (!formValues) return;

        try {
            const fd = new FormData();
            fd.append('client_id', clientId);
            fd.append('project_id', projectId);
            fd.append('description', formValues.description);
            fd.append('amount', formValues.amount);
            fd.append('paid_at', formValues.paidAt);
            fd.append('payment_method', formValues.method);

            await fetchJsonSafe('api_charges.php?action=register_manual', { method: 'POST', body: fd });
            Swal.fire('Registrado!', 'Pagamento registrado com sucesso.', 'success');
            loadProjectValueSummary();
        } catch (err) {
            Swal.fire('Erro', err.message || 'Falha ao registrar pagamento', 'error');
        }
    }

    async function showGenerateChargeModal() {
        const { value: formValues } = await Swal.fire({
            title: 'Gerar Cobrança no Asaas',
            html: `
                <p class="text-xs text-gray-500 mb-3 text-left">Cria um boleto/PIX de verdade no Asaas pro cliente pagar. O status é atualizado sozinho quando ele pagar.</p>
                <input id="swal-desc" class="swal2-input" placeholder="Descrição (ex: Entrada, Parcela 2)">
                <input id="swal-amount" type="number" step="0.01" min="0.01" class="swal2-input" placeholder="Valor (R$)">
                <input id="swal-due" type="date" class="swal2-input" placeholder="Vencimento">
                <select id="swal-method" class="swal2-input">
                    <option value="UNDEFINED">Boleto ou PIX</option>
                    <option value="BOLETO">Somente Boleto</option>
                    <option value="PIX">Somente PIX</option>
                </select>
            `,
            focusConfirm: false,
            showCancelButton: true,
            confirmButtonText: 'Gerar Cobrança',
            cancelButtonText: 'Cancelar',
            preConfirm: () => {
                const description = document.getElementById('swal-desc').value.trim();
                const amount = parseFloat(document.getElementById('swal-amount').value);
                const dueDate = document.getElementById('swal-due').value;
                const method = document.getElementById('swal-method').value;
                if (!description) { Swal.showValidationMessage('Descrição é obrigatória'); return false; }
                if (!amount || amount <= 0) { Swal.showValidationMessage('Informe um valor válido'); return false; }
                if (!dueDate) { Swal.showValidationMessage('Informe o vencimento'); return false; }
                return { description, amount, dueDate, method };
            }
        });

        if (!formValues) return;

        try {
            const fd = new FormData();
            fd.append('charge_type', 'client_project');
            fd.append('client_id', clientId);
            fd.append('project_id', projectId);
            fd.append('description', formValues.description);
            fd.append('due_date', formValues.dueDate);
            fd.append('payment_method', formValues.method);
            fd.append('items[0][description]', formValues.description);
            fd.append('items[0][quantity]', '1');
            fd.append('items[0][unit_price]', formValues.amount);

            const result = await fetchJsonSafe('api_charges.php?action=create', { method: 'POST', body: fd });
            const invoiceUrl = result.invoice_url || result.bankslip_url || '';
            await Swal.fire({
                title: 'Cobrança gerada!',
                html: invoiceUrl
                    ? `<p class="text-sm text-gray-600 mb-2">A cobrança foi criada no Asaas.</p><a href="${invoiceUrl}" target="_blank" class="text-blue-600 underline text-sm">Ver fatura / enviar ao cliente</a>`
                    : '<p class="text-sm text-gray-600">A cobrança foi criada no Asaas.</p>',
                icon: 'success'
            });
            loadProjectValueSummary();
        } catch (err) {
            Swal.fire('Erro', err.message || 'Falha ao gerar cobrança no Asaas', 'error');
        }
    }

    function updateProjectHeader(project) {
        const statusLabel = document.getElementById('projectStatusLabel');
        const planLabel = document.getElementById('projectPlanLabel');
        const valueLabel = document.getElementById('projectValueLabel');
        if (statusLabel) statusLabel.textContent = project.status || '-';
        if (planLabel) planLabel.textContent = project.plan_name || '-';

        if (hideClientValues) {
            // api_projects.php (action=get) já vem sem plan_price/manual_amount pra
            // esse perfil — não recalcular "0" em cima disso, senão parece que o
            // projeto não tem cobrança.
            if (valueLabel) valueLabel.textContent = '•••';
            return;
        }

        let value = project.plan_price || project.price;
        if ((project.billing_mode || '').toUpperCase() === 'MANUAL') {
            value = project.manual_amount;
        }
        if ((project.billing_mode || '').toUpperCase() === 'NONE') {
            value = 0;
        }
        if (valueLabel) valueLabel.textContent = formatCurrency(value || 0);

        const badgeEl = document.getElementById('projectRecurrenceBadge');
        if (badgeEl) {
            let val = parseFloat(value || 0);
            const hasRec = Boolean((project.plan_name && project.plan_name.trim() !== '') || project.plan_id || project.billing_plan_id || val > 0);
            if (hasRec && project.asaas_subscription_id && project.status === 'active') {
                badgeEl.innerHTML = '<span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-purple-100 text-purple-800 border border-purple-200 shadow-sm"><i class="fas fa-sync-alt mr-1.5 animate-spin-slow"></i>Recorrência Ativa (Asaas)</span>';
            } else if (hasRec && project.status === 'active') {
                badgeEl.innerHTML = '<span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-emerald-100 text-emerald-800 border border-emerald-200 shadow-sm"><i class="fas fa-sync-alt mr-1.5"></i>Recorrência Ativa</span>';
            } else if (!hasRec) {
                badgeEl.innerHTML = '<span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-700 border border-blue-200 shadow-sm"><i class="fas fa-cube mr-1.5"></i>Avulso</span>';
            } else {
                badgeEl.innerHTML = '';
            }
        }
    }

    async function loadWhmPackages() {
        const serverId = document.getElementById('projectWhmServer')?.value || '';
        const planSelect = document.getElementById('projectWhmPlan');
        if (!planSelect) return;
        planSelect.innerHTML = '<option value="">Carregando planos...</option>';
        try {
            const params = new URLSearchParams();
            if (serverId) params.set('server_id', serverId);
            const data = await fetchJsonSafe('api_hosting.php?action=packages&' + params.toString());
            const packages = data.packages || [];
            planSelect.innerHTML = '<option value="">Selecione um plano</option>';
            packages.forEach((pkg) => {
                const option = document.createElement('option');
                option.value = pkg.name;
                option.textContent = pkg.disk ? `${pkg.name} - disco ${pkg.disk}` : pkg.name;
                planSelect.appendChild(option);
            });
        } catch (err) {
            planSelect.innerHTML = '<option value="">Nao foi possivel carregar</option>';
        }
    }

    // Tipos de projeto que nao sao site/sistema web nao precisam de dominio/URL/repositorio/WHM.
    function toggleWebFieldsByType() {
        const select = document.getElementById('projectTypeSelect');
        const isWeb = !select || ['WEBSITE', 'LANDING_PAGE', 'ECOMMERCE'].includes(select.value);
        document.querySelectorAll('#projectOverviewForm .web-only-field').forEach((el) => {
            el.classList.toggle('hidden', !isWeb);
        });
    }
    toggleWebFieldsByType();

    async function saveProjectOverview(event) {
        event.preventDefault();
        const members = Array.from(document.querySelectorAll('#projectMembers .project-member-checkbox:checked'))
            .map((cb) => Number(cb.value))
            .filter(Boolean);
        const payload = {
            id: projectId,
            name: document.getElementById('projectName')?.value.trim(),
            project_type: document.getElementById('projectTypeSelect')?.value || 'WEBSITE',
            status: document.getElementById('projectStatus')?.value,
            lifecycle_status: document.getElementById('projectLifecycle')?.value,
            start_date: document.getElementById('projectStartDate')?.value || null,
            due_date: document.getElementById('projectDueDate')?.value || null,
            domain: document.getElementById('projectDomain')?.value.trim(),
            main_url: document.getElementById('projectMainUrl')?.value.trim(),
            repository_url: document.getElementById('projectRepository')?.value.trim(),
            drive_folder_url: document.getElementById('projectDriveUrl')?.value.trim(),
            maintenance_plan_type: document.getElementById('projectMaintenance')?.value,
            sla_priority: document.getElementById('projectSla')?.value,
            description: document.getElementById('projectDescription')?.value,
            whm_account_ref: document.getElementById('projectWhmAccount')?.value.trim(),
            whm_server_id: document.getElementById('projectWhmServer')?.value || null,
            whm_plan: document.getElementById('projectWhmPlan')?.value || null,
            members: members
        };

        try {
            await fetchJsonSafe('api_projects.php?action=update', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            await loadProject();
            alert('Projeto atualizado com sucesso.');
        } catch (err) {
            alert('Erro ao atualizar projeto: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function loadBilling() {
        billingLoaded = true;
        fillPlanSelect('billingPlanId');
        try {
            const data = await fetchJsonSafe(`api_projects.php?action=get_billing&project_id=${projectId}`);
            const billing = data.billing || {};
            document.getElementById('billingMode').value = billing.mode || 'PLAN';
            document.getElementById('billingPlanId').value = billing.plan_id || '';
            document.getElementById('billingManualAmount').value = billing.manual_amount || '';
            document.getElementById('billingCycle').value = billing.billing_cycle || 'MONTHLY';
            document.getElementById('billingNextDate').value = billing.next_billing_date || '';
            document.getElementById('billingGraceDays').value = billing.grace_period_days || 0;
            document.getElementById('billingActive').checked = billing.is_active === undefined
                ? true
                : Boolean(Number(billing.is_active));
        } catch (err) {
            document.getElementById('billingMode').value = (projectCache?.billing_mode || 'PLAN').toUpperCase();
            document.getElementById('billingPlanId').value = projectCache?.billing_plan_id || projectCache?.plan_id || '';
            document.getElementById('billingManualAmount').value = projectCache?.manual_amount || '';
            document.getElementById('billingCycle').value = projectCache?.billing_cycle || 'MONTHLY';
            document.getElementById('billingNextDate').value = projectCache?.next_billing_date || '';
            document.getElementById('billingGraceDays').value = projectCache?.grace_period_days || 0;
            document.getElementById('billingActive').checked = projectCache?.billing_active === undefined
                ? true
                : Boolean(Number(projectCache.billing_active));
        }
        toggleBillingFields();
    }

    async function saveProjectBilling(event) {
        event.preventDefault();
        const payload = {
            project_id: projectId,
            mode: (document.getElementById('billingMode')?.value || 'PLAN').toUpperCase(),
            plan_id: document.getElementById('billingPlanId')?.value || null,
            manual_amount: document.getElementById('billingManualAmount')?.value
                ? Number(document.getElementById('billingManualAmount').value)
                : null,
            billing_cycle: document.getElementById('billingCycle')?.value || null,
            next_billing_date: document.getElementById('billingNextDate')?.value || null,
            grace_period_days: Number(document.getElementById('billingGraceDays')?.value || 0),
            is_active: document.getElementById('billingActive')?.checked ? 1 : 0
        };
        try {
            await fetchJsonSafe('api_projects.php?action=update_billing', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            await loadProject();
            alert('Cobranca atualizada com sucesso.');
        } catch (err) {
            alert('Erro ao atualizar cobranca: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function loadBriefing() {
        briefingLoaded = true;
        try {
            const data = await fetchJsonSafe(`api_project_briefing.php?action=get&project_id=${projectId}`);
            const briefing = data.briefing || {};
            let content = '';
            if (briefing.content_json) {
                try {
                    content = JSON.stringify(JSON.parse(briefing.content_json), null, 2);
                } catch (e) {
                    content = briefing.content_json;
                }
            }
            document.getElementById('briefingContent').value = content;
            document.getElementById('briefingNotes').value = briefing.notes || '';
        } catch (err) {
            document.getElementById('briefingContent').value = '';
            document.getElementById('briefingNotes').value = '';
        }
    }

    async function saveBriefing() {
        const raw = document.getElementById('briefingContent')?.value || '';
        let content = raw;
        try {
            content = JSON.parse(raw);
        } catch (e) {
            content = raw;
        }
        const notes = document.getElementById('briefingNotes')?.value || '';
        try {
            await fetchJsonSafe('api_project_briefing.php?action=save', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ project_id: projectId, content_json: content, notes })
            });
            alert('Briefing salvo com sucesso.');
        } catch (err) {
            alert('Erro ao salvar briefing: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function submitBriefing() {
        try {
            await fetchJsonSafe('api_project_briefing.php?action=submit', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ project_id: projectId })
            });
            alert('Briefing enviado.');
        } catch (err) {
            alert('Erro ao enviar briefing: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function approveBriefing() {
        try {
            await fetchJsonSafe('api_project_briefing.php?action=approve', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ project_id: projectId })
            });
            alert('Briefing aprovado.');
        } catch (err) {
            alert('Erro ao aprovar briefing: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function loadContracts() {
        contractsLoaded = true;
        const tbody = document.getElementById('contractsList');
        if (!tbody) return;
        tbody.innerHTML = '<tr><td colspan="4" class="px-3 py-4 text-center text-gray-500">Carregando...</td></tr>';
        try {
            const data = await fetchJsonSafe(`api_project_contracts.php?action=list&project_id=${projectId}`);
            const rows = data.contracts || [];
            tbody.innerHTML = rows.map((row) => {
                const fileLink = row.file_url
                    ? `<a href="${row.file_url}" target="_blank" class="text-blue-600">Arquivo</a>`
                    : '-';
                return `<tr>
                    <td class="px-3 py-2">${escapeHtml(row.title)}</td>
                    <td class="px-3 py-2">${escapeHtml(row.status)}</td>
                    <td class="px-3 py-2">${fileLink}</td>
                    <td class="px-3 py-2 text-right">
                        <button onclick="deleteContract(${row.id})" class="text-red-600 hover:text-red-700">Excluir</button>
                    </td>
                </tr>`;
            }).join('') || '<tr><td colspan="4" class="px-3 py-4 text-center text-gray-500">Nenhum contrato</td></tr>';
        } catch (err) {
            tbody.innerHTML = `<tr><td colspan="4" class="px-3 py-4 text-center text-red-600">Erro: ${escapeHtml(err.message || 'falha')}</td></tr>`;
        }
    }

    async function createContract(event) {
        event.preventDefault();
        const form = event.target;
        const formData = new FormData(form);
        formData.set('project_id', String(projectId));
        try {
            await fetchJsonSafe('api_project_contracts.php?action=create', {
                method: 'POST',
                body: formData
            });
            form.reset();
            await loadContracts();
        } catch (err) {
            alert('Erro ao criar contrato: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function deleteContract(id) {
        if (!confirm('Deseja excluir este contrato?')) return;
        try {
            await fetchJsonSafe(`api_project_contracts.php?action=delete&id=${id}`);
            await loadContracts();
        } catch (err) {
            alert('Erro ao excluir contrato: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function loadProposals() {
        proposalsLoaded = true;
        const tbody = document.getElementById('proposalsList');
        if (!tbody) return;
        tbody.innerHTML = '<tr><td colspan="4" class="px-3 py-4 text-center text-gray-500">Carregando...</td></tr>';
        try {
            const data = await fetchJsonSafe(`api_project_proposals.php?action=list&project_id=${projectId}`);
            const rows = data.proposals || [];
            tbody.innerHTML = rows.map((row) => {
                const fileLink = row.file_url
                    ? `<a href="${row.file_url}" target="_blank" class="text-blue-600">Arquivo</a>`
                    : '-';
                return `<tr>
                    <td class="px-3 py-2">${escapeHtml(row.title)}</td>
                    <td class="px-3 py-2">${escapeHtml(row.status)}</td>
                    <td class="px-3 py-2">${fileLink}</td>
                    <td class="px-3 py-2 text-right">
                        <button onclick="deleteProposal(${row.id})" class="text-red-600 hover:text-red-700">Excluir</button>
                    </td>
                </tr>`;
            }).join('') || '<tr><td colspan="4" class="px-3 py-4 text-center text-gray-500">Nenhuma proposta</td></tr>';
        } catch (err) {
            tbody.innerHTML = `<tr><td colspan="4" class="px-3 py-4 text-center text-red-600">Erro: ${escapeHtml(err.message || 'falha')}</td></tr>`;
        }
    }

    async function createProposal(event) {
        event.preventDefault();
        const form = event.target;
        const formData = new FormData(form);
        formData.set('project_id', String(projectId));
        try {
            await fetchJsonSafe('api_project_proposals.php?action=create', {
                method: 'POST',
                body: formData
            });
            form.reset();
            await loadProposals();
        } catch (err) {
            alert('Erro ao criar proposta: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function deleteProposal(id) {
        if (!confirm('Deseja excluir esta proposta?')) return;
        try {
            await fetchJsonSafe(`api_project_proposals.php?action=delete&id=${id}`);
            await loadProposals();
        } catch (err) {
            alert('Erro ao excluir proposta: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function loadChecklists() {
        checklistsLoaded = true;
        const tbody = document.getElementById('projectChecklistsList');
        if (!tbody) return;
        tbody.innerHTML = '<tr><td colspan="5" class="px-3 py-4 text-center text-gray-500">Carregando...</td></tr>';
        try {
            const data = await fetchJsonSafe(`api_client_documents.php?action=list&project_id=${projectId}&type=CHECKLIST`);
            const rows = data.documents || [];
            tbody.innerHTML = rows.map((row) => {
                const publicLink = row.hash 
                    ? `<a href="view_document.php?h=${row.hash}" target="_blank" class="text-blue-600 hover:underline"><i class="fas fa-external-link-alt mr-1"></i>Acessar</a>`
                    : '-';
                    
                let statusBadge = '';
                switch (row.status) {
                    case 'DRAFT': statusBadge = '<span class="px-2 py-1 text-xs font-medium bg-gray-100 text-gray-800 rounded-full">Rascunho</span>'; break;
                    case 'SENT': statusBadge = '<span class="px-2 py-1 text-xs font-medium bg-blue-100 text-blue-800 rounded-full">Enviado</span>'; break;
                    case 'REJECTED': statusBadge = '<span class="px-2 py-1 text-xs font-medium bg-red-100 text-red-800 rounded-full">Recusado</span>'; break;
                    case 'ACCEPTED': statusBadge = '<span class="px-2 py-1 text-xs font-medium bg-green-100 text-green-800 rounded-full">Aceito</span>'; break;
                    default: statusBadge = `<span class="px-2 py-1 text-xs font-medium bg-gray-100 text-gray-800 rounded-full">${row.status}</span>`;
                }
                
                return `<tr>
                    <td class="px-4 py-3 font-medium text-gray-900">${escapeHtml(row.title)}</td>
                    <td class="px-4 py-3">${statusBadge}</td>
                    <td class="px-4 py-3 text-gray-500">${new Date(row.created_at).toLocaleDateString()}</td>
                    <td class="px-4 py-3">${publicLink}</td>
                    <td class="px-4 py-3 text-right">
                        <a href="document_editor.php?id=${row.id}&type=CHECKLIST" class="text-blue-600 hover:text-blue-800 mr-3" title="Editar"><i class="fas fa-edit"></i></a>
                        <button onclick="deleteChecklist(${row.id})" class="text-red-500 hover:text-red-700" title="Excluir"><i class="fas fa-trash"></i></button>
                    </td>
                </tr>`;
            }).join('') || '<tr><td colspan="5" class="px-3 py-4 text-center text-gray-500">Nenhum checklist criado.</td></tr>';
        } catch (err) {
            tbody.innerHTML = `<tr><td colspan="5" class="px-3 py-4 text-center text-red-600">Erro: ${escapeHtml(err.message || 'falha')}</td></tr>`;
        }
    }

    async function deleteChecklist(id) {
        if (!confirm('Deseja excluir este Checklist?')) return;
        try {
            await fetchJsonSafe(`api_client_documents.php?action=delete`, {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({id: id, type: 'CHECKLIST'})
            });
            await loadChecklists();
        } catch (err) {
            alert('Erro ao excluir checklist: ' + (err.message || 'Falha inesperada'));
        }
    }

    function openProjectDocModal(type) {
        if (typeof openClientDocModal === 'function') {
            openClientDocModal(type, projectId);
        } else {
             window.location.href = `ficha_cliente.php?id=${clientId}&tab=documents&create=${type}&project_id=${projectId}`;
        }
    }

    async function activateProject() {
        try {
            await fetchJsonSafe('api_projects.php?action=activate', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: projectId })
            });
            await loadProject();
            alert('Projeto ativado.');
        } catch (err) {
            alert('Erro ao ativar projeto: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function deactivateProject() {
        try {
            await fetchJsonSafe('api_projects.php?action=deactivate', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: projectId })
            });
            await loadProject();
            alert('Projeto desativado.');
        } catch (err) {
            alert('Erro ao desativar projeto: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function markProjectPaid() {
        try {
            await fetchJsonSafe('api_projects.php?action=mark_paid', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ project_id: projectId, client_id: clientId })
            });
            alert('Pagamento regularizado.');
        } catch (err) {
            alert('Erro ao regularizar pagamento: ' + (err.message || 'Falha inesperada'));
        }
    }

    async function deleteProjectFromPage() {
        if (!confirm('Deseja excluir este projeto?')) return;
        try {
            await fetchJsonSafe('api_projects.php?action=delete', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: projectId })
            });
            window.location.href = `ficha_cliente.php?id=${clientId}`;
        } catch (err) {
            alert('Erro ao excluir projeto: ' + (err.message || 'Falha inesperada'));
        }
    }

    function toggleMembersDropdown(show = null) {
        const dd = document.getElementById('projectMembersDropdown');
        const arrow = document.getElementById('projectMembersDropdownArrow');
        if (!dd) return;
        const willShow = show !== null ? show : dd.classList.contains('hidden');
        if (willShow) {
            dd.classList.remove('hidden');
            if (arrow) arrow.style.transform = 'rotate(180deg)';
        } else {
            dd.classList.add('hidden');
            if (arrow) arrow.style.transform = 'rotate(0deg)';
        }
    }

    function renderSelectedMemberBadges() {
        const container = document.getElementById('projectMembersBadges');
        const countBadge = document.getElementById('projectMembersCountBadge');
        if (!container) return;

        const checkedBoxes = Array.from(document.querySelectorAll('#projectMembers .project-member-checkbox:checked'));
        if (countBadge) {
            countBadge.textContent = `${checkedBoxes.length} selecionado(s)`;
            countBadge.className = checkedBoxes.length > 0 
                ? 'text-xs font-semibold px-2 py-0.5 rounded-full bg-blue-100 text-blue-800 border border-blue-200'
                : 'text-xs font-semibold px-2 py-0.5 rounded-full bg-gray-100 text-gray-600 border border-gray-200';
        }

        container.innerHTML = checkedBoxes.map((cb) => {
            const row = cb.closest('[data-member-row]');
            const name = row?.dataset?.userName || cb.nextElementSibling?.textContent || `Membro #${cb.value}`;
            return `
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-semibold bg-blue-50 text-blue-700 border border-blue-200 shadow-sm transition">
                    <span class="w-4 h-4 rounded-full bg-blue-600 text-white text-[9px] flex items-center justify-center font-bold">
                        ${name.charAt(0).toUpperCase()}
                    </span>
                    <span>${escapeHtml(name)}</span>
                    <button type="button" onclick="removeMemberBadge(${cb.value})" class="text-blue-400 hover:text-blue-700 ml-0.5 transition" title="Remover membro">
                        <i class="fas fa-times text-[10px]"></i>
                    </button>
                </span>
            `;
        }).join('');
    }

    function removeMemberBadge(userId) {
        const cb = document.querySelector(`#projectMembers .project-member-checkbox[value="${userId}"]`);
        if (cb) {
            cb.checked = false;
            renderSelectedMemberBadges();
        }
    }

    function initMembersSearch() {
        const search = document.getElementById('projectMembersSearch');
        const list = document.getElementById('projectMembers');
        const emptyMsg = document.getElementById('projectMembersEmptyMsg');
        const container = document.getElementById('projectMembersDropdownContainer');

        if (!search || !list) return;

        search.addEventListener('focus', () => toggleMembersDropdown(true));
        search.addEventListener('click', () => toggleMembersDropdown(true));

        search.addEventListener('input', () => {
            toggleMembersDropdown(true);
            const term = search.value.trim().toLowerCase();
            let visibleCount = 0;
            Array.from(list.querySelectorAll('[data-member-row]')).forEach((row) => {
                const text = (row.textContent || '').toLowerCase();
                const matches = term ? text.includes(term) : true;
                row.hidden = !matches;
                if (matches) visibleCount++;
            });
            if (emptyMsg) {
                emptyMsg.classList.toggle('hidden', visibleCount > 0);
            }
        });

        document.addEventListener('click', (e) => {
            if (container && !container.contains(e.target)) {
                toggleMembersDropdown(false);
            }
        });

        renderSelectedMemberBadges();
    }

    // ========== FUNÇÕES DE TAREFAS (KANBAN) ==========
    
    let tasksCache = [];
    
    async function loadTasks() {
        if (tasksLoaded) return;
        try {
            const data = await fetchJsonSafe(`api_tasks.php?action=list&project_id=${projectId}`);
            tasksCache = data.tasks || [];
            renderKanban();
            loadProjectHoursSummary();
            tasksLoaded = true;
        } catch (err) {
            console.error('Erro ao carregar tarefas:', err);
        }
    }
    
    function renderKanban() {
        const statuses = ['not_started', 'in_progress', 'testing', 'awaiting_feedback', 'completed'];
        statuses.forEach(status => {
            const column = document.getElementById(`kanban-${status}`);
            if (!column) return;
            
            const tasks = tasksCache.filter(t => t.status === status);
            column.innerHTML = tasks.length === 0 
                ? '<p class="text-xs text-gray-400 text-center py-4">Nenhuma tarefa</p>'
                : tasks.map(task => renderTaskCard(task)).join('');
        });
    }
    
    function renderTaskCard(task) {
        const priorityColors = {
            low: 'bg-emerald-50 text-emerald-700 border-emerald-200',
            medium: 'bg-amber-50 text-amber-700 border-amber-200',
            high: 'bg-orange-50 text-orange-700 border-orange-200',
            urgent: 'bg-rose-50 text-rose-700 border-rose-200'
        };
        const priorityLabels = {
            low: 'Baixa',
            medium: 'Média',
            high: 'Alta',
            urgent: 'Urgente'
        };
        
        const trackedSeconds = parseInt(task.time_tracked || 0);
        const hasTimer = trackedSeconds > 0;
        const taskType = task.task_type || 'Ajustes';
        const commentsCount = parseInt(task.comments_count || 0);
        const subtasksCount = parseInt(task.subtasks_count || 0);
        const subtasksCompleted = parseInt(task.subtasks_completed || 0);

        // Indicador e cálculo em tempo real se o timer estiver em andamento
        const isRunning = Boolean(task.current_timer_start);
        let liveSeconds = trackedSeconds;
        if (isRunning) {
            const startMs = mysqlDatetimeToMs(task.current_timer_start);
            if (startMs) {
                const elapsed = Math.max(0, Math.floor((Date.now() - startMs) / 1000));
                liveSeconds += elapsed;
            }
        }
        const timerDisplayStr = isRunning 
            ? (typeof formatSecondsToHoursMinutesLive === 'function' ? formatSecondsToHoursMinutesLive(liveSeconds) : `${Math.floor(liveSeconds/3600)}h ${Math.floor((liveSeconds%3600)/60)}m ${liveSeconds%60}s`)
            : formatSecondsToHoursMinutes(trackedSeconds);

        const avatarUrl = task.assigned_avatar || (task.assigned_name 
            ? `https://ui-avatars.com/api/?name=${encodeURIComponent(task.assigned_name)}&background=0284c7&color=fff` 
            : null);

        const cardClasses = isRunning
            ? 'bg-gradient-to-br from-emerald-50/70 via-white to-white border-2 border-emerald-400 shadow-md ring-2 ring-emerald-300/80 border-l-4 border-l-emerald-500'
            : 'bg-white border border-gray-200/80 shadow-xs hover:border-blue-400 hover:shadow-md';

        const runningBadgeHtml = isRunning ? `
            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[9px] font-extrabold bg-emerald-100 text-emerald-800 border border-emerald-300 shadow-2xs animate-pulse" title="Timer em andamento">
                <span class="relative flex h-2 w-2">
                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                    <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                </span>
                <span>EM ANDAMENTO</span>
            </span>
        ` : '';

        return `
            <div class="${cardClasses} rounded-xl p-3.5 transition-all duration-200 cursor-pointer group relative" 
                 draggable="true" ondragstart="handleDragStart(event, ${task.id})" data-task-id="${task.id}"
                 onclick="openRunrunDetailModal(${task.id})">
                
                <!-- Topo: Tipo / Tag e Prioridade -->
                <div class="flex items-center justify-between gap-1 mb-2 flex-wrap">
                    <div class="flex items-center gap-1.5 min-w-0">
                        <span class="text-[10px] font-bold px-2 py-0.5 rounded-md bg-blue-50 text-blue-700 border border-blue-100 truncate max-w-[130px]">
                            ${escapeHtml(taskType)}
                        </span>
                        ${runningBadgeHtml}
                    </div>
                    <span class="text-[10px] font-semibold px-1.5 py-0.5 rounded border ${priorityColors[task.priority] || priorityColors.medium} shrink-0">
                        ${priorityLabels[task.priority] || 'Média'}
                    </span>
                </div>

                <!-- Título e ID -->
                <div class="mb-2.5">
                    <h5 class="font-semibold text-xs md:text-sm text-gray-900 leading-snug group-hover:text-blue-600 transition">
                        <span class="text-gray-400 font-mono text-[11px] mr-1">#${task.id}</span>${escapeHtml(task.title)}
                    </h5>
                    ${task.description ? `<p class="text-[11px] text-gray-500 line-clamp-2 mt-1 leading-relaxed">${escapeHtml(task.description.replace(/<[^>]*>/g, '')).substring(0, 90)}</p>` : ''}
                </div>

                <!-- Barra de Rodapé do Card: Timer, Comentários, Subtarefas e Avatar -->
                <div class="flex items-center justify-between pt-2 border-t border-gray-100 text-[11px] text-gray-500">
                    <div class="flex items-center gap-2">
                        <!-- Timer Runrun.it -->
                        <button type="button" 
                                onclick="event.stopPropagation(); toggleProjectTaskTimer(event, ${task.id})" 
                                id="kanbanTimerBtn-${task.id}"
                                title="${isRunning ? 'Timer em andamento - Clique para pausar' : 'Iniciar cronômetro'}" 
                                class="inline-flex items-center gap-1.5 font-mono text-[11px] px-2 py-0.5 rounded-lg transition group/btn ${
                                    isRunning 
                                        ? 'font-black bg-emerald-100 hover:bg-emerald-200 text-emerald-800 border border-emerald-300 shadow-2xs' 
                                        : (hasTimer 
                                            ? 'font-bold text-blue-700 bg-blue-50/80 hover:bg-blue-100 border border-blue-200/70' 
                                            : 'text-gray-400 hover:text-blue-600 hover:bg-gray-100 border border-transparent')
                                }">
                            <span class="${isRunning ? 'relative flex h-2 w-2' : 'hidden'}">
                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                                <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                            </span>
                            <i class="fas ${isRunning ? 'fa-pause text-emerald-700' : 'fa-play ' + (hasTimer ? 'text-blue-500' : 'text-gray-300')} text-[9px]"></i>
                            <span id="kanbanTimerDisplay-${task.id}">${timerDisplayStr}</span>
                        </button>

                        <!-- Comentários -->
                        ${commentsCount > 0 ? `
                            <span class="inline-flex items-center gap-1 text-gray-500" title="${commentsCount} comentários">
                                <i class="far fa-comment text-[10px]"></i> ${commentsCount}
                            </span>
                        ` : ''}

                        <!-- Subtarefas -->
                        ${subtasksCount > 0 ? `
                            <span class="inline-flex items-center gap-1 text-gray-500" title="${subtasksCompleted} de ${subtasksCount} subtarefas">
                                <i class="fas fa-check-square text-[10px] text-emerald-500"></i> ${subtasksCompleted}/${subtasksCount}
                            </span>
                        ` : ''}
                    </div>

                    <!-- Responsável Avatar -->
                    <div>
                        ${avatarUrl ? `
                            <img src="${avatarUrl}" class="w-5 h-5 rounded-full object-cover ring-1 ring-gray-200" title="${escapeHtml(task.assigned_name)}" alt="${escapeHtml(task.assigned_name)}">
                        ` : `
                            <span class="w-5 h-5 rounded-full bg-gray-100 text-gray-400 flex items-center justify-center text-[10px]" title="Sem responsável"><i class="fas fa-user"></i></span>
                        `}
                    </div>
                </div>
            </div>
        `;
    }

    function mysqlDatetimeToMs(str) {
        if (!str) return null;
        return new Date(str.replace(' ', 'T')).getTime();
    }

    async function toggleProjectTaskTimer(e, taskId) {
        if (e) e.stopPropagation();
        const task = tasksCache.find(t => t.id == taskId);
        if (!task) return;

        const isRunning = Boolean(task.current_timer_start);
        const action = isRunning ? 'pause' : 'start';

        try {
            const res = await fetch(`api_task_timer.php?action=${action}`, {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({task_id: taskId})
            });
            const data = await res.json();

            if (!data.success) {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({icon: 'warning', title: 'Timer', text: data.message});
                } else {
                    alert(data.message);
                }
                return;
            }

            if (isRunning) {
                task.time_tracked = data.total_time;
                task.current_timer_start = null;
                task.current_timer_user_id = null;
            } else {
                task.time_tracked = data.total_time;
                task.current_timer_start = data.start_time;
                task.current_timer_user_id = window.currentUserId || null;
            }

            renderKanban();
            if (typeof loadProjectHoursSummary === 'function') loadProjectHoursSummary();
        } catch (err) {
            console.error('Erro no timer:', err);
        }
    }
    window.toggleProjectTaskTimer = toggleProjectTaskTimer;

    function updateProjectAdminTimersUI() {
        if (!Array.isArray(tasksCache)) return;
        tasksCache.forEach(t => {
            if (!t.current_timer_start) return;

            const startMs = mysqlDatetimeToMs(t.current_timer_start);
            if (!startMs) return;
            const elapsed = Math.max(0, Math.floor((Date.now() - startMs) / 1000));
            const liveTotal = (parseInt(t.time_tracked) || 0) + elapsed;
            const liveText = (typeof formatSecondsToHoursMinutesLive === 'function')
                ? formatSecondsToHoursMinutesLive(liveTotal)
                : `${Math.floor(liveTotal / 3600)}h ${Math.floor((liveTotal % 3600) / 60)}m ${liveTotal % 60}s`;

            const kanbanDisplay = document.getElementById(`kanbanTimerDisplay-${t.id}`);
            if (kanbanDisplay) kanbanDisplay.textContent = liveText;
        });
    }
    setInterval(updateProjectAdminTimersUI, 1000);
    
    function handleDragStart(event, taskId) {
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('taskId', taskId);
    }
    
    // Adicionar event listeners para drag and drop nas colunas
    document.addEventListener('DOMContentLoaded', () => {
        const columns = document.querySelectorAll('[id^="kanban-"]');
        columns.forEach(column => {
            column.addEventListener('dragover', (e) => {
                e.preventDefault();
                e.dataTransfer.dropEffect = 'move';
            });
            
            column.addEventListener('drop', async (e) => {
                e.preventDefault();
                const taskId = e.dataTransfer.getData('taskId');
                const newStatus = column.dataset.status;
                await moveTask(taskId, newStatus);
            });
        });
    });
    
    async function moveTask(taskId, newStatus) {
        try {
            await fetchJsonSafe('api_tasks.php?action=move', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: taskId, status: newStatus })
            });
            
            const task = tasksCache.find(t => t.id == taskId);
            if (task) task.status = newStatus;
            renderKanban();
        } catch (err) {
            alert('Erro ao mover tarefa: ' + err.message);
        }
    }
    
    async function showNewTaskModal() {
        openRunrunCreateModal({ project_id: projectId });
    }
    
    function showTaskDetails(taskId) {
        openRunrunDetailModal(taskId);
    }
    
    async function editTask(taskId) {
        openRunrunDetailModal(taskId);
    }
    
    function closeTaskModal() {
        closeRunrunCreateModal();
        closeRunrunDetailModal();
    }
    
    async function deleteTask(taskId) {
        try {
            await fetchJsonSafe('api_tasks.php?action=delete', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: taskId })
            });
            
            tasksCache = tasksCache.filter(t => t.id != taskId);
            renderKanban();
            alert('Tarefa deletada com sucesso!');
        } catch (err) {
            alert('Erro ao deletar tarefa: ' + err.message);
        }
    }
    
    // ========== FUNÇÕES DE NOTAS & SENHAS ==========
    
    let notesCache = [];
    
    async function loadNotes() {
        if (notesLoaded) return;
        try {
            const data = await fetchJsonSafe(`api_notes.php?action=list&project_id=${projectId}`);
            notesCache = data.notes || [];
            renderNotes();
            notesLoaded = true;
        } catch (err) {
            console.error('Erro ao carregar notas:', err);
        }
    }
    
    function renderNotes() {
        const notesList = document.getElementById('notesList');
        if (!notesList) return;
        
        const notes = notesCache.filter(n => n.type === 'note');
        
        if (notes.length === 0) {
            notesList.innerHTML = '<p class="text-sm text-gray-400 text-center py-8">Nenhuma anotação ainda. Crie sua primeira nota!</p>';
        } else {
            notesList.innerHTML = notes.map(note => renderNoteCard(note, false)).join('');
        }
    }
    
    function renderNoteCard(note, isPassword = false) {
        const icon = isPassword ? 'fa-key' : 'fa-sticky-note';
        const color = isPassword ? 'purple' : 'blue';
        
        return `
            <div class="bg-white border border-gray-200 rounded-lg p-4 shadow-sm hover:shadow-md transition">
                <div class="flex items-start justify-between mb-2">
                    <h5 class="font-medium text-sm text-gray-900 flex items-center">
                        <i class="fas ${icon} text-${color}-600 mr-2"></i>
                        ${escapeHtml(note.title)}
                    </h5>
                    <div class="flex items-center gap-2">
                        <button onclick="editNote(${note.id})" class="text-blue-500 hover:text-blue-700">
                            <i class="fas fa-edit text-xs"></i>
                        </button>
                        <button onclick="deleteNote(${note.id})" class="text-red-500 hover:text-red-700">
                            <i class="fas fa-trash text-xs"></i>
                        </button>
                    </div>
                </div>
                ${note.content ? `<div class="text-sm text-gray-700 prose prose-sm max-w-none">${note.content}</div>` : ''}
                <p class="text-xs text-gray-400 mt-2">Por ${note.created_by_name || 'Desconhecido'} em ${note.created_at}</p>
            </div>
        `;
    }
    
    let noteEditor = null;
    
    function addNote() {
        document.getElementById('noteModalTitle').textContent = 'Nova Nota';
        document.getElementById('noteForm').reset();
        document.getElementById('noteId').value = '';
        
        // Inicializar CKEditor se ainda não estiver inicializado
        initNoteEditor();
        if (noteEditor) noteEditor.setData('');
        
        document.getElementById('noteModal').classList.remove('hidden');
    }

    function initNoteEditor() {
        if (!CKEDITOR.instances['noteContent']) {
            noteEditor = CKEDITOR.replace('noteContent', {
                height: 300,
                autoUpdateElement: true, // Sincroniza automaticamente com o textarea
                toolbar: [
                    { name: 'basicstyles', items: ['Bold', 'Italic', 'Underline', 'Strike'] },
                    { name: 'paragraph', items: ['NumberedList', 'BulletedList', '-', 'Outdent', 'Indent'] },
                    { name: 'links', items: ['Link', 'Unlink'] },
                    { name: 'insert', items: ['Table', 'HorizontalRule'] },
                    { name: 'styles', items: ['Format', 'Font', 'FontSize'] },
                    { name: 'colors', items: ['TextColor', 'BGColor'] },
                    { name: 'tools', items: ['Maximize'] }
                ]
            });
        } else {
            noteEditor = CKEDITOR.instances['noteContent'];
        }
    }

    function editNote(id) {
        const note = notesCache.find(n => n.id == id);
        if (!note) return;

        document.getElementById('noteModalTitle').textContent = 'Editar Nota';
        document.getElementById('noteId').value = note.id;
        document.getElementById('noteTitle').value = note.title;
        
        initNoteEditor();
        
        const setEditorData = () => {
             const inst = CKEDITOR.instances['noteContent'];
             if (inst) inst.setData(note.content || '');
        };

        if (CKEDITOR.instances['noteContent'] && CKEDITOR.instances['noteContent'].status === 'ready') {
            setEditorData();
        } else {
            CKEDITOR.on('instanceReady', function(evt) {
                if (evt.editor.name === 'noteContent') {
                    setEditorData();
                }
            });
        }
        
        document.getElementById('noteModal').classList.remove('hidden');
    }
    
    function closeNoteModal() {
        document.getElementById('noteModal').classList.add('hidden');
        if (noteEditor) {
            noteEditor.setData('');
        }
    }
    
    async function saveNote(event) {
        event.preventDefault();
        
        // Garantir que o CKEditor sincronize com o textarea (opcional se usar getData)
        if (CKEDITOR.instances['noteContent']) {
            CKEDITOR.instances['noteContent'].updateElement();
        }

        const id = document.getElementById('noteId').value;
        const title = document.getElementById('noteTitle').value.trim();
        const content = CKEDITOR.instances['noteContent'] ? CKEDITOR.instances['noteContent'].getData() : document.getElementById('noteContent').value;
        
        if (!title) {
            alert('Digite um título para a nota');
            return;
        }
        
        const action = id ? 'update' : 'create';
        
        try {
            const params = new URLSearchParams();
            params.append('id', id);
            params.append('project_id', projectId);
            params.append('title', title);
            params.append('content', content);
            params.append('type', 'note');

            await fetchJsonSafe(`api_notes.php?action=${action}`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: params.toString()
            });
            
            closeNoteModal();
            notesLoaded = false;
            await loadNotes();
            alert(id ? 'Nota atualizada com sucesso!' : 'Nota criada com sucesso!');
        } catch (err) {
            alert('Erro ao salvar nota: ' + err.message);
        }
    }
    
    async function deleteNote(noteId) {
        if (!confirm('Deseja realmente deletar?')) return;
        
        try {
            await fetchJsonSafe('api_notes.php?action=delete', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: noteId })
            });
            
            notesCache = notesCache.filter(n => n.id != noteId);
            renderNotes();
            alert('Deletado com sucesso!');
        } catch (err) {
            alert('Erro ao deletar: ' + err.message);
        }
    }
    
    // ========== FUNÇÕES DE COMENTÁRIOS ==========
    
    let commentsCache = [];
    
    async function loadComments() {
        if (commentsLoaded) return;
        try {
            const data = await fetchJsonSafe(`api_comments.php?action=list&project_id=${projectId}`);
            commentsCache = data.comments || [];
            renderComments();
            commentsLoaded = true;
        } catch (err) {
            console.error('Erro ao carregar comentários:', err);
        }
    }
    
    function renderComments() {
        const commentsList = document.getElementById('commentsList');
        if (!commentsList) return;
        
        if (commentsCache.length === 0) {
            commentsList.innerHTML = '<p class="text-sm text-gray-400 text-center py-8">Nenhum comentário ainda. Seja o primeiro a comentar!</p>';
            return;
        }
        
        commentsList.innerHTML = commentsCache.map(comment => renderCommentCard(comment)).join('');
    }
    
    function renderCommentCard(comment) {
        const isInternal = comment.is_internal == 1;
        const borderColor = isInternal ? 'border-orange-200 bg-orange-50' : 'border-gray-200 bg-white';
        
        return `
            <div class="border ${borderColor} rounded-lg p-4">
                <div class="flex items-start justify-between mb-2">
                    <div class="flex items-center">
                        <div class="w-8 h-8 bg-blue-600 text-white rounded-full flex items-center justify-center text-sm font-semibold mr-3">
                            ${(comment.user_name || 'U').charAt(0).toUpperCase()}
                        </div>
                        <div>
                            <p class="font-medium text-sm text-gray-900">${escapeHtml(comment.user_name || 'Usuário')}</p>
                            <p class="text-xs text-gray-500">${comment.created_at}</p>
                        </div>
                    </div>
                    ${isInternal ? '<span class="text-xs px-2 py-1 bg-orange-100 text-orange-700 rounded">Interno</span>' : ''}
                </div>
                <p class="text-sm text-gray-700 whitespace-pre-wrap">${escapeHtml(comment.comment)}</p>
            </div>
        `;
    }
    
    async function addComment() {
        const textarea = document.getElementById('newCommentText');
        const isInternalCheckbox = document.getElementById('commentIsInternal');
        
        const comment = textarea.value.trim();
        if (!comment) {
            alert('Digite um comentário');
            return;
        }
        
        try {
            await fetchJsonSafe('api_comments.php?action=create', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    project_id: projectId,
                    comment: comment,
                    is_internal: isInternalCheckbox.checked
                })
            });
            
            textarea.value = '';
            isInternalCheckbox.checked = false;
            commentsLoaded = false;
            await loadComments();
        } catch (err) {
            alert('Erro ao adicionar comentário: ' + err.message);
        }
    }
    
    // ========== FUNÇÕES DE ARQUIVOS ==========
    
    let filesCache = [];
    let selectedFiles = [];
    
    async function loadFiles() {
        if (filesLoaded) return;
        try {
            const data = await fetchJsonSafe(`api_files.php?action=list&project_id=${projectId}`);
            filesCache = data.files || [];
            renderFiles();
            filesLoaded = true;
        } catch (err) {
            console.error('Erro ao carregar arquivos:', err);
        }
    }
    
    function renderFiles() {
        const filesList = document.getElementById('filesList');
        if (!filesList) return;
        
        if (filesCache.length === 0) {
            filesList.innerHTML = '<div class="col-span-full text-sm text-gray-400 text-center py-8">Nenhum arquivo enviado ainda.</div>';
            return;
        }
        
        filesList.innerHTML = filesCache.map(file => renderFileCard(file)).join('');
    }
    
    function renderFileCard(file) {
        const fileIcon = getFileIcon(file.mime_type);
        const fileSize = formatFileSize(file.file_size);
        const isPublic = file.is_public == 1;
        
        return `
            <div class="border border-gray-200 rounded-lg p-4 bg-white hover:shadow-md transition">
                <div class="flex items-start justify-between mb-3">
                    <i class="fas ${fileIcon} text-3xl text-blue-600"></i>
                    <button onclick="deleteFile(${file.id})" class="text-red-500 hover:text-red-700">
                        <i class="fas fa-trash text-sm"></i>
                    </button>
                </div>
                <h5 class="font-medium text-sm text-gray-900 mb-1 truncate" title="${escapeHtml(file.original_filename)}">
                    ${escapeHtml(file.original_filename)}
                </h5>
                <p class="text-xs text-gray-500 mb-2">${fileSize}</p>
                <div class="flex items-center justify-between">
                    <span class="text-xs px-2 py-1 rounded ${isPublic ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-700'}">
                        ${isPublic ? 'Público' : 'Privado'}
                    </span>
                    <a href="${file.file_path}" download="${escapeHtml(file.original_filename)}" class="text-blue-600 hover:text-blue-700 text-xs">
                        <i class="fas fa-download mr-1"></i>Baixar
                    </a>
                </div>
            </div>
        `;
    }
    
    function getFileIcon(mimeType) {
        if (!mimeType) return 'fa-file';
        if (mimeType.includes('image')) return 'fa-file-image';
        if (mimeType.includes('pdf')) return 'fa-file-pdf';
        if (mimeType.includes('word') || mimeType.includes('document')) return 'fa-file-word';
        if (mimeType.includes('excel') || mimeType.includes('spreadsheet')) return 'fa-file-excel';
        if (mimeType.includes('zip') || mimeType.includes('rar')) return 'fa-file-archive';
        if (mimeType.includes('video')) return 'fa-file-video';
        return 'fa-file';
    }
    
    function formatFileSize(bytes) {
        if (bytes === 0) return '0 Bytes';
        const k = 1024;
        const sizes = ['Bytes', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return Math.round(bytes / Math.pow(k, i) * 100) / 100 + ' ' + sizes[i];
    }
    
    // Configurar drag & drop
    document.addEventListener('DOMContentLoaded', () => {
        const dropZone = document.getElementById('dropZone');
        const fileInput = document.getElementById('fileInput');
        const uploadOptions = document.getElementById('uploadOptions');
        
        if (!dropZone || !fileInput) return;
        
        dropZone.addEventListener('click', () => fileInput.click());
        
        dropZone.addEventListener('dragover', (e) => {
            e.preventDefault();
            dropZone.classList.add('border-blue-500', 'bg-blue-50');
        });
        
        dropZone.addEventListener('dragleave', () => {
            dropZone.classList.remove('border-blue-500', 'bg-blue-50');
        });
        
        dropZone.addEventListener('drop', (e) => {
            e.preventDefault();
            dropZone.classList.remove('border-blue-500', 'bg-blue-50');
            selectedFiles = Array.from(e.dataTransfer.files);
            showUploadOptions();
        });
        
        fileInput.addEventListener('change', (e) => {
            selectedFiles = Array.from(e.target.files);
            showUploadOptions();
        });
    });
    
    function showUploadOptions() {
        const uploadOptions = document.getElementById('uploadOptions');
        if (selectedFiles.length > 0 && uploadOptions) {
            uploadOptions.classList.remove('hidden');
        }
    }
    
    async function uploadFiles() {
        if (selectedFiles.length === 0) {
            alert('Selecione arquivos para upload');
            return;
        }
        
        const isPublic = document.getElementById('fileIsPublic').checked;
        
        for (const file of selectedFiles) {
            const formData = new FormData();
            formData.append('file', file);
            formData.append('project_id', projectId);
            formData.append('is_public', isPublic ? '1' : '0');
            
            try {
                const response = await fetch('api_files.php?action=upload', {
                    method: 'POST',
                    body: formData
                });
                
                const data = await response.json();
                if (!data.success) {
                    throw new Error(data.message || 'Erro no upload');
                }
            } catch (err) {
                alert('Erro ao enviar ' + file.name + ': ' + err.message);
            }
        }
        
        selectedFiles = [];
        document.getElementById('fileInput').value = '';
        document.getElementById('uploadOptions').classList.add('hidden');
        filesLoaded = false;
        await loadFiles();
        alert('Arquivos enviados com sucesso!');
    }
    
    async function deleteFile(fileId) {
        if (!confirm('Deseja realmente deletar este arquivo?')) return;
        
        try {
            await fetchJsonSafe('api_files.php?action=delete', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: fileId })
            });
            
            filesCache = filesCache.filter(f => f.id != fileId);
            renderFiles();
            alert('Arquivo deletado com sucesso!');
        } catch (err) {
            alert('Erro ao deletar arquivo: ' + err.message);
        }
    }

    // ========================================
    // FUNÇÕES DE BRIEFING
    // ========================================
    
    // Global variables populated from PHP
    const projectName = <?= json_encode($project['name'] ?? '') ?>;
    const currentUserName = <?= json_encode($_SESSION['name'] ?? $_SESSION['user_name'] ?? 'Usuário') ?>;
    
    let currentBriefingTemplate = null;
    let currentBriefingId = null;
    
    async function loadBriefings() {
        const projectId = <?= $projectId ?>;
        try {
            const response = await fetch(`api_briefings.php?action=list&project_id=${projectId}`);
            const data = await response.json();
            
            if (data.success) {
                renderBriefings(data.briefings);
            } else {
                throw new Error(data.message);
            }
        } catch (err) {
            document.getElementById('briefingsList').innerHTML = `
                <div class="text-center py-8 text-red-500">
                    <i class="fas fa-exclamation-triangle text-2xl mb-2"></i>
                    <p>Erro ao carregar briefings: ${err.message}</p>
                </div>
            `;
        }
    }
    
    function renderBriefings(briefings) {
        const container = document.getElementById('briefingsList');
        const isClient = <?= json_encode(($_SESSION['role'] ?? '') === 'client') ?>;
        
        if (!briefings || briefings.length === 0) {
            container.innerHTML = `
                <div class="text-center py-12 text-gray-500">
                    <i class="fas fa-clipboard-list text-5xl mb-3"></i>
                    <p class="text-lg font-medium">Nenhum briefing criado ainda</p>
                    ${!isClient ? '<p class="text-sm mt-2">Clique em "Novo Briefing" para começar</p>' : ''}
                </div>
            `;
            return;
        }
        
        container.innerHTML = '';
        
        briefings.forEach(briefing => {
            const statusColors = {
                draft: 'bg-gray-100 text-gray-700',
                sent: 'bg-blue-100 text-blue-700',
                completed: 'bg-green-100 text-green-700',
                approved: 'bg-purple-100 text-purple-700'
            };
            
            const statusLabels = {
                draft: 'Rascunho',
                sent: 'Enviado',
                completed: 'Concluído',
                approved: 'Aprovado'
            };
            
            // Parsear template_snapshot se for string
            let templateSnapshot = briefing.template_snapshot;
            if (typeof templateSnapshot === 'string') {
                try {
                    templateSnapshot = JSON.parse(templateSnapshot);
                } catch(e) {
                    templateSnapshot = { fields: [] };
                }
            }
            const convArr = Array.isArray(briefing.conversation) ? briefing.conversation : [];
            const userMsgsCount = convArr.filter(m => m.role === 'user').length;
            const attachArr = Array.isArray(briefing.attachments) ? briefing.attachments : [];
            const progressPct = Number(briefing.progress_percent || 0);
            const isConversational = templateSnapshot?.mode === 'conversational_ai' || convArr.length > 0 || Boolean(briefing.interview_goal);
            const fieldsCount = templateSnapshot?.fields?.length || 0;
            const titleDisplay = briefing.template_name || templateSnapshot?.template_name || 'Briefing Inteligente';
            const badgeText = (briefing.status === 'sent' && userMsgsCount > 0)
                ? `Em conversa • ${progressPct}%`
                : (statusLabels[briefing.status] || briefing.status);
            
            const card = document.createElement('div');
            card.className = 'bg-white border border-gray-200 rounded-xl p-4 hover:shadow-md transition';
            card.innerHTML = `
                <div class="flex items-start justify-between mb-3">
                    <div class="flex items-center gap-3">
                        <div class="w-12 h-12 bg-purple-100 rounded-xl flex items-center justify-center shrink-0">
                            <i class="fas ${isConversational ? 'fa-comments' : 'fa-clipboard-list'} text-purple-600 text-xl"></i>
                        </div>
                        <div>
                            <h4 class="font-semibold text-gray-900">${titleDisplay}</h4>
                            <p class="text-xs text-gray-500">Criado por ${briefing.created_by_name || 'Sistema'} • ${new Date(briefing.created_at).toLocaleDateString('pt-BR')}</p>
                        </div>
                    </div>
                    <span class="px-2.5 py-1 ${statusColors[briefing.status] || 'bg-gray-100 text-gray-700'} rounded-full text-xs font-semibold">
                        ${badgeText}
                    </span>
                </div>

                ${briefing.agent_instructions ? `
                <div class="mb-3 px-3 py-2 bg-amber-50/70 border border-amber-200/80 rounded-lg text-xs text-amber-900">
                    <i class="fas fa-compass text-amber-600 mr-1"></i><strong>Instrução ao Agente:</strong> ${briefing.agent_instructions}
                </div>
                ` : ''}
                
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-gray-600 mb-3">
                    <div class="flex flex-wrap items-center gap-2">
                        ${isConversational
                            ? `<span class="px-2 py-0.5 bg-blue-50 text-blue-700 rounded-full font-medium"><i class="far fa-comment-dots mr-1"></i>${userMsgsCount} resposta(s) do cliente</span>`
                            : `<span><i class="fas fa-list mr-1"></i>${fieldsCount} campos</span>`}
                        ${briefing.audio_path ? `<span class="px-2 py-0.5 bg-purple-100 text-purple-700 rounded-full font-medium"><i class="fas fa-microphone mr-1"></i>Com Áudio</span>` : ''}
                        ${attachArr.length > 0 ? `<span class="px-2 py-0.5 bg-emerald-100 text-emerald-700 rounded-full font-medium"><i class="fas fa-paperclip mr-1"></i>${attachArr.length} anexo(s)</span>` : ''}
                    </div>
                </div>
                ${briefing.audio_path ? `
                <div class="mb-3 p-2.5 bg-purple-50/70 border border-purple-100 rounded-lg">
                    <p class="text-[11px] font-semibold text-purple-800 mb-1"><i class="fas fa-headphones mr-1"></i>Último áudio enviado pelo cliente:</p>
                    <audio controls preload="none" src="${briefing.audio_path}" class="w-full h-8"></audio>
                </div>
                ` : ''}
                
                <div class="flex items-center gap-2">
                    <button onclick="viewBriefing(${briefing.id})" class="flex-1 px-3 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 text-sm font-medium">
                        <i class="fas fa-eye mr-1"></i>Ver Conversa & Resumo
                    </button>
                    ${!isClient ? `
                        <button onclick="triggerAiBriefingArchitect(${briefing.id})" class="px-3 py-2 bg-gradient-to-r from-purple-600 to-indigo-600 text-white rounded-lg hover:from-purple-700 hover:to-indigo-700 text-sm font-medium shadow-sm" title="Processar Briefing com IA (Gerar Copywriting e Tarefas)">
                            <i class="fas fa-robot mr-1"></i> IA Copy & Kanban
                        </button>
                        <button onclick="generateBriefingLink(${briefing.id})" class="px-3 py-2 bg-green-100 text-green-700 rounded-lg hover:bg-green-200 text-sm font-medium" title="Link e Disparo WhatsApp/E-mail">
                            <i class="fas fa-link mr-1"></i>Link
                        </button>
                        <button onclick="editBriefing(${briefing.id})" class="px-3 py-2 bg-gray-100 text-gray-700 rounded-lg hover:bg-gray-200 text-sm" title="Editar objetivo e instruções do Agente">
                            <i class="fas fa-sliders-h"></i>
                        </button>
                        <button onclick="deleteBriefing(${briefing.id})" class="px-3 py-2 bg-red-100 text-red-700 rounded-lg hover:bg-red-200 text-sm" title="Excluir">
                            <i class="fas fa-trash"></i>
                        </button>
                    ` : ''}
                </div>
            `;
            container.appendChild(card);
        });
    }

    let briefingGoalsCatalog = null;

    async function ensureBriefingGoalsLoaded() {
        if (briefingGoalsCatalog) return briefingGoalsCatalog;
        try {
            const res = await fetch('api_brand_brain.php?action=get_goals_catalog');
            const data = await res.json();
            if (data && data.success && Array.isArray(data.goals)) {
                briefingGoalsCatalog = data.goals;
            }
        } catch (e) {
            console.error(e);
        }
        return briefingGoalsCatalog || [];
    }

    function updateConversationalGoalPillarsPreview() {
        const goalSelect = document.getElementById('convBriefingGoalSelect');
        const listEl = document.getElementById('convBriefingPillarsPreview');
        if (!goalSelect || !listEl || !briefingGoalsCatalog) return;
        const found = briefingGoalsCatalog.find(g => g.key === goalSelect.value) || briefingGoalsCatalog[0];
        if (!found) return;
        listEl.innerHTML = (found.pillars || []).map(p => `
            <li class="flex items-start gap-2 text-xs text-slate-700">
                <i class="fas fa-check-circle text-purple-600 mt-0.5 shrink-0"></i>
                <span>${p}</span>
            </li>
        `).join('');
    }
    
    async function showNewBriefingModal() {
        currentBriefingId = null;
        document.getElementById('briefingId').value = '';
        document.getElementById('briefingModalTitle').textContent = 'Nova Entrevista de Briefing com IA';
        document.getElementById('convBriefingTitleInput').value = '';
        document.getElementById('convBriefingInstructions').value = '';
        document.getElementById('convSendWa').checked = false;
        document.getElementById('convSendEmail').checked = false;
        document.getElementById('convDispatchWrapper').classList.remove('hidden');

        const goals = await ensureBriefingGoalsLoaded();
        const select = document.getElementById('convBriefingGoalSelect');
        if (select) {
            select.innerHTML = goals.map(g => `<option value="${g.key}">${g.title}</option>`).join('');
            const currentProjType = document.getElementById('projectTypeSelect')?.value || '<?= htmlspecialchars($project['project_type'] ?? 'WEBSITE') ?>';
            if (goals.some(g => g.key === currentProjType)) {
                select.value = currentProjType;
            }
        }
        updateConversationalGoalPillarsPreview();
        document.getElementById('briefingModal').classList.remove('hidden');
    }
    
    async function loadTemplateFields() {
        const templateId = document.getElementById('briefingTemplateSelect').value;
        const formContainer = document.getElementById('briefingFieldsContainer');
        const jsonContainer = document.getElementById('briefingJsonContainer');

        if (!templateId) {
            formContainer.classList.add('hidden');
            jsonContainer.classList.add('hidden');
            formContainer.innerHTML = '';
            document.getElementById('templateInfoSidebar').style.display = 'none';
            return;
        }
        
        try {
            const response = await fetch('api_briefing.php?action=get_template&id=' + templateId);
            const data = await response.json();
            
            if (data.success && data.template) {
                const template = data.template;
                
                // Parse fields
                let fields = [];
                if (typeof template.structure_json === 'string') {
                    try { fields = JSON.parse(template.structure_json); } catch(e) {}
                } else if (template.fields) {
                    fields = template.fields; // sometimes it returns .fields
                }

                currentBriefingTemplate = { ...template, fields: fields };
                currentBriefingTemplateSnapshot = currentBriefingTemplate; // In case we need it for new
                
                // Update Sidebar
                document.getElementById('briefingTemplateName').textContent = template.title || template.name;
                document.getElementById('templateInfoSidebar').style.display = 'block';

                document.getElementById('briefingJsonEditor').value = JSON.stringify(fields, null, 4);
                jsonContainer.classList.remove('hidden');
                
                // We keep the fields container hidden in JSON mode
                formContainer.classList.add('hidden');
            }
        } catch (err) {
            alert('Erro ao carregar campos do template: ' + err.message);
        }
    }
    
    function renderBriefingForm(template) {
        const container = document.getElementById('briefingFieldsContainer');
        container.innerHTML = '';
        
        template.fields.forEach(field => {
            const fieldDiv = document.createElement('div');
            
            const label = document.createElement('label');
            label.className = 'block text-sm font-medium text-gray-700 mb-1';
            label.innerHTML = `${field.label} ${field.required ? '<span class="text-red-500">*</span>' : ''}`;
            
            let input;
            
            switch (field.type) {
                case 'textarea':
                    input = document.createElement('textarea');
                    input.rows = 4;
                    input.className = 'w-full px-3 py-2 border border-gray-300 rounded-lg';
                    break;
                    
                case 'select':
                    input = document.createElement('select');
                    input.className = 'w-full px-3 py-2 border border-gray-300 rounded-lg';
                    const emptyOption = document.createElement('option');
                    emptyOption.value = '';
                    emptyOption.textContent = 'Selecione...';
                    input.appendChild(emptyOption);
                    
                    if (field.options) {
                        field.options.forEach(opt => {
                            const option = document.createElement('option');
                            option.value = opt;
                            option.textContent = opt;
                            input.appendChild(option);
                        });
                    }
                    break;
                    
                case 'radio':
                    input = document.createElement('div');
                    input.className = 'space-y-2';
                    if (field.options) {
                        field.options.forEach(opt => {
                            const radioDiv = document.createElement('label');
                            radioDiv.className = 'flex items-center';
                            radioDiv.innerHTML = `
                                <input type="radio" name="${field.field_key}" value="${opt}" class="mr-2" ${field.required ? 'required' : ''}>
                                <span class="text-sm text-gray-700">${opt}</span>
                            `;
                            input.appendChild(radioDiv);
                        });
                    }
                    break;
                    
                case 'checkbox':
                    input = document.createElement('div');
                    input.className = 'space-y-2';
                    if (field.options) {
                        field.options.forEach(opt => {
                            const checkDiv = document.createElement('label');
                            checkDiv.className = 'flex items-center';
                            checkDiv.innerHTML = `
                                <input type="checkbox" name="${field.field_key}[]" value="${opt}" class="mr-2">
                                <span class="text-sm text-gray-700">${opt}</span>
                            `;
                            input.appendChild(checkDiv);
                        });
                    }
                    break;
                    
                case 'number':
                    input = document.createElement('input');
                    input.type = 'number';
                    input.className = 'w-full px-3 py-2 border border-gray-300 rounded-lg';
                    break;
                    
                case 'date':
                    input = document.createElement('input');
                    input.type = 'date';
                    input.className = 'w-full px-3 py-2 border border-gray-300 rounded-lg';
                    break;
                    
                case 'email':
                    input = document.createElement('input');
                    input.type = 'email';
                    input.className = 'w-full px-3 py-2 border border-gray-300 rounded-lg';
                    break;
                    
                case 'url':
                    input = document.createElement('input');
                    input.type = 'url';
                    input.className = 'w-full px-3 py-2 border border-gray-300 rounded-lg';
                    break;
                    
                default: // text
                    input = document.createElement('input');
                    input.type = 'text';
                    input.className = 'w-full px-3 py-2 border border-gray-300 rounded-lg';
            }
            
            if (input.tagName !== 'DIV') {
                input.id = `field_${field.field_key}`;
                input.name = field.field_key;
                if (field.placeholder) input.placeholder = field.placeholder;
                if (field.required && field.type !== 'checkbox') input.required = true;
            }
            
            fieldDiv.appendChild(label);
            fieldDiv.appendChild(input);
            container.appendChild(fieldDiv);
        });
    }
    
    async function saveBriefingWithStatus(status) {
        const id = document.getElementById('briefingId').value;
        const statusFromSidebar = document.getElementById('briefingStatus').value;
        const templateId = document.getElementById('briefingTemplateSelect').value;
        const jsonText = document.getElementById('briefingJsonEditor').value;
        const projectId = <?= $projectId ?>;
        
        if (!templateId && !id) {
            alert('Selecione um template');
            return;
        }
        
        let fieldsArray = [];
        try {
            fieldsArray = JSON.parse(jsonText);
        } catch(e) {
            alert('Formato JSON Inválido!');
            return;
        }

        const snapshot = currentBriefingTemplateSnapshot || {};
        snapshot.fields = fieldsArray;
        
        const action = id ? 'update' : 'create';
        const payload = {
            project_id: projectId,
            template_id: templateId,
            status: status || statusFromSidebar,
            template_snapshot: JSON.stringify(snapshot)
        };
        if (id) payload.id = id;
        
        try {
            const response = await fetch(`api_briefings.php?action=${action}`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            
            const data = await response.json();
            
            if (data.success) {
                closeBriefingModal();
                await loadBriefings();
                alert('Briefing salvo com sucesso!');
            } else {
                alert('Erro: ' + data.message);
            }
        } catch (err) {
            alert('Erro ao salvar briefing: ' + err.message);
        }
    }
    
    function saveBriefingFromModal(event) {
        event.preventDefault();
        saveBriefingWithStatus('draft'); // Or 'sent' if desired
    }
    
    async function duplicateBriefing() {
        if (!currentBriefingId) {
            alert('Nenhum briefing selecionado');
            return;
        }
        
        if (!confirm('Deseja duplicar este briefing?')) {
            return;
        }
        
        try {
            const response = await fetch('api_briefings.php?action=duplicate', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: currentBriefingId })
            });
            
            const data = await response.json();
            
            if (data.success) {
                alert('Briefing duplicado com sucesso!');
                loadBriefings();
            } else {
                alert('Erro ao duplicar: ' + data.message);
            }
        } catch (err) {
            alert('Erro ao duplicar: ' + err.message);
        }
    }
    
    async function saveConversationalBriefingFromModal(event) {
        if (event) event.preventDefault();
        const editingId = document.getElementById('briefingId')?.value || '';
        const goal = document.getElementById('convBriefingGoalSelect')?.value || 'WEBSITE';
        const title = document.getElementById('convBriefingTitleInput')?.value?.trim() || '';
        const instructions = document.getElementById('convBriefingInstructions')?.value?.trim() || '';
        const sendWa = Boolean(document.getElementById('convSendWa')?.checked);
        const sendEmail = Boolean(document.getElementById('convSendEmail')?.checked);
        const btn = document.getElementById('btnSubmitConvBriefing');
        const orig = btn ? btn.innerHTML : '';

        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i>Salvando...';
        }

        try {
            if (editingId) {
                const res = await fetch('api_brand_brain.php?action=update_briefing_instructions', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        briefing_id: Number(editingId),
                        interview_goal: goal,
                        title: title,
                        agent_instructions: instructions
                    })
                });
                const data = await res.json();
                if (!data || !data.success) throw new Error(data?.message || 'Erro ao atualizar entrevista');
                closeBriefingModal();
                await loadBriefings();
            } else {
                const res = await fetch('api_brand_brain.php?action=create_conversational_briefing', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        project_id: <?= (int)$projectId ?>,
                        interview_goal: goal,
                        title: title,
                        agent_instructions: instructions,
                        send_whatsapp: sendWa,
                        send_email: sendEmail
                    })
                });
                const data = await res.json();
                if (!data || !data.success) throw new Error(data?.message || 'Erro ao criar entrevista');
                closeBriefingModal();
                await loadBriefings();
                if (data.briefing_id && !sendWa && !sendEmail) {
                    await generateBriefingLink(data.briefing_id);
                } else if (sendWa || sendEmail) {
                    alert('Entrevista criada! Link enviado ao cliente.');
                }
            }
        } catch (err) {
            alert('Erro: ' + err.message);
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = orig;
            }
        }
    }

    async function generateBriefingLink(briefingId) {
        try {
            const response = await fetch('api_brand_brain.php?action=send_briefing_link', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    briefing_id: briefingId,
                    send_whatsapp: false,
                    send_email: false
                })
            });
            const data = await response.json();
            
            if (data.success && data.briefing_url) {
                const link = data.briefing_url;
                
                // Criar modal com link + disparo WhatsApp / E-mail
                const modal = document.createElement('div');
                modal.className = 'fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50';
                modal.innerHTML = `
                    <div class="bg-white rounded-xl p-6 max-w-2xl w-full mx-4 shadow-2xl">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-xl font-bold text-gray-900"><i class="fas fa-comments text-purple-600 mr-2"></i>Link da Entrevista Fluida para o Cliente</h3>
                            <button onclick="this.closest('.fixed').remove()" class="text-gray-400 hover:text-gray-600"><i class="fas fa-times text-lg"></i></button>
                        </div>
                        <p class="text-sm text-gray-600 mb-3">Ao abrir este link, o <strong>Consultor IA da 3 Pixel</strong> conduzirá uma conversa fluida (1 pergunta por vez, por texto, áudio ou anexos) adaptada às respostas do cliente:</p>
                        <div class="bg-gray-50 p-4 rounded-lg mb-4 border border-gray-200">
                            <code class="text-sm break-all text-blue-600">${link}</code>
                        </div>
                        <div id="briefingDispatchFeedback" class="hidden mb-4 p-3 rounded-lg text-xs font-medium"></div>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2 mb-3">
                            <button onclick="navigator.clipboard.writeText('${link}').then(() => alert('Link copiado para área de transferência!'))" class="px-4 py-2.5 bg-blue-600 text-white rounded-lg hover:bg-blue-700 text-sm font-medium flex items-center justify-center gap-2">
                                <i class="fas fa-copy"></i>Copiar Link
                            </button>
                            <button onclick="dispatchBriefingToClient(${briefingId}, true, false, this)" class="px-4 py-2.5 bg-emerald-600 text-white rounded-lg hover:bg-emerald-700 text-sm font-medium flex items-center justify-center gap-2">
                                <i class="fab fa-whatsapp"></i>Disparar WhatsApp
                            </button>
                            <button onclick="dispatchBriefingToClient(${briefingId}, false, true, this)" class="px-4 py-2.5 bg-indigo-600 text-white rounded-lg hover:bg-indigo-700 text-sm font-medium flex items-center justify-center gap-2">
                                <i class="fas fa-envelope"></i>Enviar por E-mail
                            </button>
                        </div>
                        <div class="flex items-center justify-between pt-3 border-t border-gray-100">
                            <a href="https://wa.me/?text=${encodeURIComponent('Olá! Segue o link do Briefing do seu projeto (você pode responder por texto ou gravando áudio): ' + link)}" target="_blank" rel="noopener" class="text-xs font-semibold text-emerald-700 hover:underline">
                                <i class="fas fa-external-link-alt mr-1"></i>Abrir no WhatsApp Web manualmente
                            </a>
                            <button onclick="this.closest('.fixed').remove()" class="px-4 py-2 bg-gray-200 text-gray-700 rounded-lg hover:bg-gray-300 text-sm font-medium">
                                Fechar
                            </button>
                        </div>
                    </div>
                `;
                document.body.appendChild(modal);
            } else {
                alert('Erro ao gerar link: ' + data.message);
            }
        } catch (err) {
            alert('Erro ao gerar link: ' + err.message);
        }
    }
    
    async function generateClientLink() {
        if (!currentBriefingId) {
            alert('Nenhum briefing selecionado');
            return;
        }
        
        await generateBriefingLink(currentBriefingId);
    }
    
    function closeBriefingModal() {
        const modal = document.getElementById('briefingModal');
        if (modal) modal.classList.add('hidden');
        currentBriefingTemplate = null;
    }
    
    async function dispatchBriefingToClient(briefingId, sendWa, sendEmail, btnEl) {
        const orig = btnEl ? btnEl.innerHTML : '';
        const fb = document.getElementById('briefingDispatchFeedback');
        if (btnEl) {
            btnEl.disabled = true;
            btnEl.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Enviando...';
        }
        try {
            const res = await fetch('api_brand_brain.php?action=send_briefing_link', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    briefing_id: briefingId,
                    send_whatsapp: Boolean(sendWa),
                    send_email: Boolean(sendEmail)
                })
            });
            const data = await res.json();
            if (!data || !data.success) {
                throw new Error((data && data.message) || 'Falha ao disparar link');
            }
            if (fb) {
                const ok = (sendWa && data.whatsapp_sent) || (sendEmail && data.email_sent);
                fb.className = ok
                    ? 'mb-4 p-3 rounded-lg text-xs font-medium bg-emerald-50 text-emerald-800 border border-emerald-200'
                    : 'mb-4 p-3 rounded-lg text-xs font-medium bg-amber-50 text-amber-800 border border-amber-200';
                fb.innerHTML = ok
                    ? `<i class="fas fa-check-circle mr-1"></i>Link enviado com sucesso para o cliente!`
                    : `<i class="fas fa-exclamation-triangle mr-1"></i>Não foi possível confirmar o disparo automático (verifique telefone/e-mail do cliente ou use o WhatsApp Web abaixo).`;
                fb.classList.remove('hidden');
            }
            await loadBriefings();
        } catch (err) {
            if (fb) {
                fb.className = 'mb-4 p-3 rounded-lg text-xs font-medium bg-red-50 text-red-800 border border-red-200';
                fb.textContent = 'Erro: ' + err.message;
                fb.classList.remove('hidden');
            } else {
                alert('Erro: ' + err.message);
            }
        } finally {
            if (btnEl) {
                btnEl.disabled = false;
                btnEl.innerHTML = orig;
            }
        }
    }

    async function viewBriefing(id) {
        try {
            const response = await fetch(`api_briefings.php?action=get&id=${id}`);
            const data = await response.json();
            
            if (data.success) {
                const briefing = data.briefing;
                const esc = (s) => String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                const fmtMd = (s) => esc(s).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
                document.getElementById('viewBriefingTitle').textContent = briefing.template_name || 'Briefing do Projeto';

                const conv = Array.isArray(briefing.conversation) ? briefing.conversation : [];
                const summary = briefing.summary || {};
                const attachments = Array.isArray(briefing.attachments) ? briefing.attachments : [];
                const answersObj = briefing.answers || {};

                let html = `
                    <div class="space-y-6">
                        <div class="flex flex-wrap items-center justify-between gap-3 bg-slate-50 p-4 rounded-xl border border-slate-200">
                            <div>
                                <p class="text-sm text-gray-600">Projeto: <strong>${esc(briefing.project_name)}</strong></p>
                                <p class="text-xs text-gray-500 mt-0.5">Criado em ${new Date(briefing.created_at).toLocaleDateString('pt-BR')} por ${esc(briefing.created_by_name || 'Sistema')}</p>
                            </div>
                            <span class="px-3 py-1 bg-purple-100 text-purple-800 rounded-full text-xs font-bold">
                                ${briefing.status === 'draft' ? 'Rascunho' : briefing.status === 'sent' ? ('Em andamento • ' + (briefing.progress_percent || 0) + '%') : briefing.status === 'completed' ? 'Concluído' : 'Aprovado'}
                            </span>
                        </div>
                `;

                if (briefing.agent_instructions) {
                    html += `
                        <div class="bg-amber-50 border border-amber-200 rounded-xl p-3.5 text-xs text-amber-950">
                            <strong><i class="fas fa-compass mr-1"></i>Instrução configurada para o Agente:</strong> ${esc(briefing.agent_instructions)}
                        </div>
                    `;
                }

                // 1. Síntese Estratégica / Tópicos Extraídos
                const answerKeys = Object.keys(answersObj);
                if (summary.executive_summary || answerKeys.length > 0) {
                    html += `<div class="space-y-3">
                        <h4 class="text-xs font-extrabold uppercase tracking-wider text-purple-700"><i class="fas fa-sparkles mr-1"></i>Resumo Extraído pela IA</h4>`;
                    if (summary.executive_summary) {
                        html += `<div class="bg-purple-50/60 border border-purple-100 rounded-xl p-4 text-sm text-slate-800">${esc(summary.executive_summary)}</div>`;
                    }
                    const fields = briefing.template_snapshot?.fields || [];
                    if (fields.length > 0) {
                        fields.forEach(field => {
                            const ans = answersObj[field.field_key] || '-';
                            const disp = Array.isArray(ans) ? ans.join(', ') : ans;
                            html += `<div class="bg-white border border-gray-200 rounded-xl p-3.5">
                                <p class="text-xs font-bold text-gray-500 uppercase mb-1">${esc(field.label)}</p>
                                <p class="text-sm text-gray-900 whitespace-pre-wrap">${esc(disp)}</p>
                            </div>`;
                        });
                    } else {
                        answerKeys.forEach(k => {
                            const v = answersObj[k];
                            const disp = Array.isArray(v) ? v.join(', ') : v;
                            html += `<div class="bg-white border border-gray-200 rounded-xl p-3.5">
                                <p class="text-xs font-bold text-gray-500 uppercase mb-1">${esc(k)}</p>
                                <p class="text-sm text-gray-900 whitespace-pre-wrap">${esc(disp)}</p>
                            </div>`;
                        });
                    }
                    html += `</div>`;
                }

                // 2. Arquivos / Logos Enviados pelo Cliente
                if (attachments.length > 0) {
                    html += `<div>
                        <h4 class="text-xs font-extrabold uppercase tracking-wider text-emerald-700 mb-2"><i class="fas fa-paperclip mr-1"></i>Arquivos & Referências Enviados (${attachments.length})</h4>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">` +
                        attachments.map(att => att.is_image
                            ? `<a href="${esc(att.url)}" target="_blank" class="block border border-gray-200 rounded-xl p-2 hover:border-blue-400 transition bg-gray-50">
                                <img src="${esc(att.url)}" class="w-full h-24 object-contain rounded mb-1">
                                <p class="text-[11px] text-gray-600 truncate">${esc(att.name)}</p>
                               </a>`
                            : `<a href="${esc(att.url)}" target="_blank" class="flex items-center gap-2 border border-gray-200 rounded-xl p-3 hover:border-blue-400 transition bg-gray-50 text-xs text-blue-700 font-medium">
                                <i class="fas fa-file-alt"></i><span class="truncate">${esc(att.name)}</span>
                               </a>`
                        ).join('') + `</div></div>`;
                }

                // 3. Histórico Completo da Conversa Fluida (com Players de Áudio)
                if (conv.length > 0) {
                    html += `<div>
                        <h4 class="text-xs font-extrabold uppercase tracking-wider text-blue-700 mb-3"><i class="fas fa-comments mr-1"></i>Histórico Completo do Bate-Papo (${conv.length} mensagens)</h4>
                        <div class="bg-slate-100 rounded-2xl p-4 space-y-3 max-h-[420px] overflow-y-auto border border-slate-200">`;
                    conv.forEach(m => {
                        if (m.role === 'assistant') {
                            html += `<div class="flex justify-start">
                                <div class="max-w-[85%] bg-white border border-slate-200 rounded-2xl rounded-tl-sm px-4 py-2.5 text-sm text-slate-800 shadow-sm">
                                    <p class="text-[10px] font-bold text-purple-600 uppercase mb-0.5">Consultor IA 3 Pixel</p>
                                    <div class="whitespace-pre-wrap">${fmtMd(m.text)}</div>
                                </div>
                            </div>`;
                        } else {
                            html += `<div class="flex justify-end">
                                <div class="max-w-[85%] bg-blue-600 text-white rounded-2xl rounded-tr-sm px-4 py-2.5 text-sm shadow-sm">
                                    <p class="text-[10px] font-bold text-blue-200 uppercase mb-0.5">Cliente</p>
                                    ${m.audio_url ? `<div class="my-1.5 bg-white/15 p-2 rounded-lg"><audio controls preload="none" src="${esc(m.audio_url)}" class="w-64 h-8"></audio>${m.transcript ? `<p class="text-xs text-blue-100 italic mt-1">"${esc(m.transcript)}"</p>` : ''}</div>` : ''}
                                    ${m.text ? `<div class="whitespace-pre-wrap">${fmtMd(m.text)}</div>` : ''}
                                </div>
                            </div>`;
                        }
                    });
                    html += `</div></div>`;
                }

                html += `</div>`;
                
                document.getElementById('viewBriefingContent').innerHTML = html;
                document.getElementById('viewBriefingModal').classList.remove('hidden');
                currentBriefingId = id;
            }
        } catch (err) {
            alert('Erro ao carregar briefing: ' + err.message);
        }
    }
    
    function closeViewBriefingModal() {
        document.getElementById('viewBriefingModal').classList.add('hidden');
        currentBriefingId = null;
    }
    
    async function editBriefing(id) {
        alert('Funcionalidade de edição em desenvolvimento.\n\nPor enquanto, crie um novo briefing.');
    }
    
    async function deleteBriefing(id) {
        if (!confirm('Deseja realmente excluir este briefing?')) return;
        
        try {
            const response = await fetch('api_briefings.php?action=delete', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: id })
            });
            
            const data = await response.json();
            
            if (data.success) {
                alert('Briefing excluído com sucesso!');
                await loadBriefings();
            } else {
                alert('Erro ao excluir: ' + data.message);
            }
        } catch (err) {
            alert('Erro ao excluir briefing: ' + err.message);
        }
    }
    
    async function exportBriefingPDF() {
        if (!currentBriefingId) {
            alert('Nenhum briefing selecionado');
            return;
        }
        window.open(`briefing_pdf.php?id=${currentBriefingId}&download=1`, '_blank');
    }

    document.addEventListener('DOMContentLoaded', async () => {
        initTabs();
        initMembersSearch();
        fillPlanSelect('billingPlanId');
        try {
            await loadProject();
        } catch (err) {
            alert('Erro ao carregar projeto: ' + (err.message || 'Falha inesperada'));
        }
        if (initialTab && initialTab !== 'overview') {
            setTab(initialTab, false);
        }
        if (initialTab === 'training') {
            loadTrainingVideos();
        }
        loadProjectValueSummary();
    });
</script>

<!-- Modal Nova Entrevista de Briefing Conversacional IA -->
<div id="briefingModal" class="hidden fixed inset-0 bg-black bg-opacity-50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl w-full max-w-2xl max-h-[90vh] flex flex-col overflow-hidden shadow-2xl">
        <div class="flex items-center justify-between px-6 py-4 bg-gradient-to-r from-slate-900 via-purple-950 to-slate-900 text-white">
            <div class="flex items-center gap-2.5">
                <i class="fas fa-comments text-purple-300 text-lg"></i>
                <h2 class="text-base font-bold" id="briefingModalTitle">Nova Entrevista de Briefing com IA</h2>
            </div>
            <button onclick="closeBriefingModal()" class="text-white/70 hover:text-white">
                <i class="fas fa-times text-lg"></i>
            </button>
        </div>

        <form id="briefingForm" onsubmit="saveConversationalBriefingFromModal(event)" class="flex-1 overflow-y-auto p-6 space-y-5">
            <input type="hidden" id="briefingId" name="id">
            <input type="hidden" id="briefingProjectId" name="project_id" value="<?= (int)$projectId ?>">

            <div>
                <label class="block text-sm font-semibold text-gray-800 mb-1.5">
                    1. Qual é o objetivo desta entrevista?
                </label>
                <select id="convBriefingGoalSelect" onchange="updateConversationalGoalPillarsPreview()" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-purple-500 outline-none bg-white" required>
                </select>
                <p class="text-xs text-gray-500 mt-1">O Agente IA não usará perguntas engessadas — ele conduzirá um bate-papo fluido adaptando cada pergunta ao que o cliente responder.</p>
            </div>

            <div class="bg-purple-50/70 border border-purple-100 rounded-xl p-4">
                <p class="text-xs font-bold uppercase tracking-wider text-purple-900 mb-2">
                    <i class="fas fa-route mr-1"></i>Pilares que o Agente vai descobrir naturalmente na conversa:
                </p>
                <ul id="convBriefingPillarsPreview" class="space-y-1.5"></ul>
            </div>

            <div>
                <label class="block text-sm font-semibold text-gray-800 mb-1.5">
                    2. Instruções / Contexto extra para o Agente neste projeto <span class="text-xs font-normal text-gray-400">(Opcional)</span>
                </label>
                <textarea id="convBriefingInstructions" rows="3" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-purple-500 outline-none" placeholder="Ex: Cliente é clínica médica de alto padrão; pergunte quais procedimentos têm maior margem, se já possuem fotos profissionais da equipe e peça o número do CRM para o rodapé."></textarea>
            </div>

            <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">
                    Título de identificação <span class="font-normal text-gray-400">(Opcional — preenchido automaticamente se deixar em branco)</span>
                </label>
                <input type="text" id="convBriefingTitleInput" class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-purple-500 outline-none" placeholder="Ex: Briefing Inicial do Novo Site">
            </div>

            <div id="convDispatchWrapper" class="bg-gray-50 border border-gray-200 rounded-xl p-4 space-y-2">
                <p class="text-xs font-bold text-gray-700 uppercase tracking-wider">Disparo imediato ao criar (Opcional)</p>
                <div class="flex flex-wrap items-center gap-5">
                    <label class="inline-flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
                        <input type="checkbox" id="convSendWa" class="rounded border-gray-300 text-emerald-600">
                        <span><i class="fab fa-whatsapp text-emerald-600 mr-1"></i>Já enviar link no WhatsApp do cliente</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
                        <input type="checkbox" id="convSendEmail" class="rounded border-gray-300 text-blue-600">
                        <span><i class="fas fa-envelope text-blue-600 mr-1"></i>Já enviar por E-mail</span>
                    </label>
                </div>
            </div>

            <div id="briefingFormActions" class="flex items-center justify-end gap-2 pt-3 border-t border-gray-200">
                <button type="button" onclick="closeBriefingModal()" class="px-4 py-2.5 text-sm font-medium text-gray-700 hover:bg-gray-100 rounded-xl">
                    Cancelar
                </button>
                <button type="submit" id="btnSubmitConvBriefing" class="px-5 py-2.5 text-sm font-semibold bg-purple-600 text-white rounded-xl hover:bg-purple-700 shadow-sm transition">
                    <i class="fas fa-paper-plane mr-1.5"></i>Criar Entrevista & Gerar Link
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    // VISIBLE TABS LOGIC
    let visibleTabs = <?= json_encode($visibleTabs ?? []) ?>;
    
    async function toggleTabVisibility(event, tabName) {
        event.preventDefault();
        event.stopPropagation();
        
        const btn = event.currentTarget;
        const icon = btn.querySelector('i');
        const isVisible = icon.classList.contains('fa-eye');
        
        // Toggle UI localmente
        if (isVisible) {
            icon.classList.remove('fa-eye', 'text-green-400');
            icon.classList.add('fa-eye-slash', 'text-red-400');
            visibleTabs = visibleTabs.filter(t => t !== tabName);
        } else {
            icon.classList.remove('fa-eye-slash', 'text-red-400');
            icon.classList.add('fa-eye', 'text-green-400');
            if (!visibleTabs.includes(tabName)) visibleTabs.push(tabName);
        }
        
        // Salvar via AJAX
        try {
            const formData = new FormData();
            formData.append('project_id', projectId);
            formData.append('action', 'update_visible_tabs');
            formData.append('tabs', JSON.stringify(visibleTabs));
            
            await fetch('api_project_settings.php', {
                method: 'POST',
                body: formData
            });
            
            // Feedback discreto (opcional)
        } catch (e) {
            console.error('Erro ao salvar visibilidade:', e);
            alert('Erro ao salvar configuração de abas.');
            // Reverter UI (opcional)
        }
    }
    
    <?php if (!$hideInvoices) { include __DIR__ . '/js/project_invoices_admin.js.php'; } ?>
    
    // TRAINING VIDEOS LOGIC
    async function loadTrainingVideos() {
        const list = document.getElementById('trainingVideosList');
        try {
            const res = await fetch(`api_project_training.php?action=list&project_id=${projectId}`);
            const data = await res.json();
            
            if (data.success && data.videos.length > 0) {
                list.innerHTML = data.videos.map(v => {
                    const videoId = getYouTubeID(v.video_url);
                    const thumb = videoId ? `https://img.youtube.com/vi/${videoId}/mqdefault.jpg` : '';
                    
                    return `
                        <div class="bg-white border border-gray-200 rounded-xl overflow-hidden shadow-sm hover:shadow-md transition group">
                            <div class="aspect-video bg-gray-100 relative">
                                ${thumb ? `<img src="${thumb}" class="w-full h-full object-cover">` : '<div class="w-full h-full flex items-center justify-center text-gray-400"><i class="fas fa-video fa-2x"></i></div>'}
                                <div class="absolute inset-0 bg-black bg-opacity-0 group-hover:bg-opacity-40 transition flex items-center justify-center">
                                    <a href="${v.video_url}" target="_blank" class="w-12 h-12 bg-white rounded-full flex items-center justify-center text-red-600 opacity-0 group-hover:opacity-100 transition transform scale-75 group-hover:scale-100">
                                        <i class="fas fa-play"></i>
                                    </a>
                                </div>
                            </div>
                            <div class="p-4">
                                <h4 class="font-bold text-gray-900 mb-1 truncate" title="${v.title}">${v.title}</h4>
                                <p class="text-xs text-gray-500 mb-4 line-clamp-2 h-8">${v.description || 'Sem descrição'}</p>
                                <div class="flex justify-between items-center">
                                    <span class="text-[10px] text-gray-400 font-medium">${new Date(v.created_at).toLocaleDateString('pt-BR')}</span>
                                    <button onclick="deleteTrainingVideo(${v.id})" class="text-red-500 hover:text-red-700 text-sm">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                    `;
                }).join('');
            } else {
                list.innerHTML = '<div class="col-span-full py-12 text-center text-gray-400"><i class="fas fa-video text-4xl mb-3 opacity-20"></i><p>Nenhum vídeo de treinamento adicionado ainda.</p></div>';
            }
        } catch (e) {
            console.error(e);
            list.innerHTML = '<div class="col-span-full py-12 text-center text-red-400"><p>Erro ao carregar vídeos.</p></div>';
        }
    }

    function getYouTubeID(url) {
        const regExp = /^.*(youtu.be\/|v\/|u\/\w\/|embed\/|watch\?v=|\&v=)([^#\&\?]*).*/;
        const match = url.match(regExp);
        return (match && match[2].length === 11) ? match[2] : null;
    }

    function showAddVideoModal() {
        document.getElementById('addVideoModal').classList.remove('hidden');
    }

    function closeAddVideoModal() {
        document.getElementById('addVideoModal').classList.add('hidden');
        document.getElementById('addVideoForm').reset();
    }

    async function saveTrainingVideo(e) {
        e.preventDefault();
        const btn = e.target.querySelector('button[type="submit"]');
        const originalText = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i>Salvando...';

        const payload = {
            project_id: projectId,
            title: document.getElementById('videoTitle').value,
            video_url: document.getElementById('videoUrl').value,
            description: document.getElementById('videoDescription').value
        };

        try {
            const res = await fetch('api_project_training.php?action=create', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (data.success) {
                closeAddVideoModal();
                loadTrainingVideos();
                Swal.fire('Sucesso', 'Vídeo adicionado com sucesso', 'success');
            } else {
                throw new Error(data.message);
            }
        } catch (err) {
            alert('Erro ao salvar vídeo: ' + err.message);
        } finally {
            btn.disabled = false;
            btn.innerHTML = originalText;
        }
    }

    async function deleteTrainingVideo(id) {
        if (!confirm('Tem certeza que deseja excluir este vídeo?')) return;
        
        try {
            const res = await fetch('api_project_training.php?action=delete', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({id})
            });
            const data = await res.json();
            if (data.success) {
                loadTrainingVideos();
                Swal.fire('Sucesso', 'Vídeo excluído!', 'success');
            } else {
                throw new Error(data.message);
            }
        } catch (err) {
            alert('Erro ao excluir: ' + err.message);
        }
    }
</script>


<!-- MODAL: Criar Documento (Projeto) -->
<div id="modalProjectCreateDoc" class="fixed inset-0 z-50 hidden overflow-y-auto" aria-labelledby="modal-title" role="dialog" aria-modal="true">
    <div class="flex items-end justify-center min-h-screen pt-4 px-4 pb-20 text-center sm:block sm:p-0">
        <div class="fixed inset-0 bg-gray-500 bg-opacity-75 transition-opacity" aria-hidden="true" onclick="closeProjectDocModal()"></div>
        <span class="hidden sm:inline-block sm:align-middle sm:h-screen" aria-hidden="true">&#8203;</span>
        <div class="inline-block align-bottom bg-white rounded-lg text-left overflow-hidden shadow-xl transform transition-all sm:my-8 sm:align-middle sm:max-w-lg w-full">
            <div class="bg-white px-4 pt-5 pb-4 sm:p-6 sm:pb-4">
                <div class="sm:flex sm:items-start">
                    <div class="mt-3 text-center sm:mt-0 sm:ml-4 sm:text-left w-full">
                        <h3 class="text-lg leading-6 font-medium text-gray-900" id="modalProjectDocTitle">Novo Documento</h3>
                        <div class="mt-4">
                            <form id="formProjectCreateDoc" onsubmit="generateProjectDocument(event)">
                                <input type="hidden" id="projDocType" name="type">
                                <input type="hidden" id="projDocProjectId" name="project_id" value="<?= $projectId ?>">
                                <input type="hidden" id="projDocClientId" name="client_id" value="<?= $project['client_id'] ?>">

                                <div class="mb-4">
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Modelo (Template) *</label>
                                    <select id="projDocTemplateId" name="template_id" required class="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500 p-2 border">
                                        <option value="">Carregando modelos...</option>
                                    </select>
                                </div>

                                <div class="mb-4">
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Título do Documento *</label>
                                    <input type="text" name="title" required class="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500 p-2 border" placeholder="Ex: Contrato Site Institucional">
                                </div>
                                
                                <div id="projDocDynamicFields" class="space-y-3 bg-gray-50 p-3 rounded-md border border-gray-200">
                                    <p class="text-xs text-gray-500 font-medium uppercase mb-2">Dados Variáveis</p>
                                    <div class="grid grid-cols-2 gap-3">
                                        <div>
                                            <label class="text-xs text-gray-600 block">Valor (R$)</label>
                                            <input type="number" step="0.01" name="amount" class="w-full text-sm border-gray-300 rounded p-1">
                                        </div>
                                        <div>
                                            <label class="text-xs text-gray-600 block">Validade/Fim</label>
                                            <input type="date" name="valid_until" class="w-full text-sm border-gray-300 rounded p-1">
                                        </div>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
            <div class="bg-gray-50 px-4 py-3 sm:px-6 sm:flex sm:flex-row-reverse">
                <button type="button" onclick="generateProjectDocument()" class="w-full inline-flex justify-center rounded-md border border-transparent shadow-sm px-4 py-2 bg-blue-600 text-base font-medium text-white hover:bg-blue-700 focus:outline-none sm:ml-3 sm:w-auto sm:text-sm">
                    Gerar Documento
                </button>
                <button type="button" onclick="closeProjectDocModal()" class="mt-3 w-full inline-flex justify-center rounded-md border border-gray-300 shadow-sm px-4 py-2 bg-white text-base font-medium text-gray-700 hover:bg-gray-50 focus:outline-none sm:mt-0 sm:ml-3 sm:w-auto sm:text-sm">
                    Cancelar
                </button>
            </div>
        </div>
    </div>
</div>

<script>
// --- Project Documents Logic ---
function loadProjectDocuments() {
    console.log('Carregando documentos do projeto <?= $projectId ?>...');
    // Carregar Contratos e Propostas
    fetch(`api_client_documents.php?project_id=<?= $projectId ?>&client_id=<?= $project['client_id'] ?>`)
    .then(r => r.json())
    .then(data => {
        if(data.success) {
            const contracts = data.documents.filter(d => d.type === 'CONTRACT');
            const proposals = data.documents.filter(d => d.type === 'PROPOSAL');
            const checklists = data.documents.filter(d => d.type === 'CHECKLIST');
            
            renderProjectDocsTable('projectContractsList', contracts);
            renderProjectDocsTable('projectProposalsList', proposals);
            renderProjectDocsTable('projectChecklistsList', checklists);
        }
    })
    .catch(err => console.error('Error loading docs:', err));
}

function renderProjectDocsTable(containerId, docs) {
    const tbody = document.getElementById(containerId);
    if(!tbody) return;

    if(docs.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" class="p-4 text-center text-gray-400">Nenhum documento encontrado.</td></tr>';
        return;
    }

    tbody.innerHTML = docs.map(doc => `
        <tr class="hover:bg-gray-50 border-b border-gray-100 last:border-0">
            <td class="px-4 py-3 text-gray-900 font-medium">${doc.title}</td>
            <td class="px-4 py-3"><span class="px-2 py-0.5 rounded text-xs font-semibold ${getStatusColor(doc.status)}">${doc.status_label}</span></td>
            <td class="px-4 py-3 text-gray-500">${doc.created_at_formatted}</td>
            <td class="px-4 py-3">
                <div class="flex items-center gap-2">
                    <input type="text" readonly value="${window.location.origin}/view_document.php?h=${doc.hash}" class="text-xs bg-gray-50 border border-gray-200 rounded px-2 py-1 w-32 truncate select-all">
                    <button onclick="copyToClipboard('${window.location.origin}/view_document.php?h=${doc.hash}')" class="text-gray-400 hover:text-blue-600" title="Copiar"><i class="fas fa-copy"></i></button>
                </div>
            </td>
            <td class="px-4 py-3 text-right">
                <a href="view_document.php?h=${doc.hash}" target="_blank" class="text-blue-600 hover:text-blue-800 text-sm font-medium"><i class="fas fa-external-link-alt mr-1"></i> Abrir</a>
            </td>
        </tr>
    `).join('');
}

function getStatusColor(status) {
    const map = {
        'DRAFT': 'bg-gray-200 text-gray-700',
        'SENT': 'bg-yellow-100 text-yellow-800',
        'SIGNED': 'bg-green-100 text-green-800',
        'ACCEPTED': 'bg-green-100 text-green-800',
        'REJECTED': 'bg-red-100 text-red-800'
    };
    return map[status] || 'bg-gray-100';
}

function openProjectDocModal(type) {
    const modal = document.getElementById('modalProjectCreateDoc');
    modal.classList.remove('hidden');
    document.getElementById('projDocType').value = type;
    document.getElementById('modalProjectDocTitle').innerText = 
        type === 'CONTRACT' ? 'Novo Contrato' : 
        type === 'PROPOSAL' ? 'Nova Proposta' : 'Novo Checklist';
        
    const dynamicFields = document.getElementById('projDocDynamicFields');
    if (dynamicFields) {
        if (type === 'CHECKLIST') {
            dynamicFields.style.display = 'none';
        } else {
            dynamicFields.style.display = 'block';
        }
    }
    
    // Reset Form
    document.querySelector('input[name="title"]').value = '';
    
    // Load Templates
    const select = document.getElementById('projDocTemplateId');
    select.innerHTML = '<option>Carregando...</option>';
    
    fetch(`api_document_templates.php?action=list&type=${type}`)
        .then(r => r.json())
        .then(data => {
            if(data.success) {
                select.innerHTML = '<option value="">Selecione um modelo...</option>' + 
                data.templates.map(t => `<option value="${t.id}">${t.name}</option>`).join('');
            } else {
                select.innerHTML = '<option>Erro ao carregar</option>';
            }
        });
}

function closeProjectDocModal() {
    document.getElementById('modalProjectCreateDoc').classList.add('hidden');
}

function generateProjectDocument(e) {
    if(e) e.preventDefault();
    
    const form = document.getElementById('formProjectCreateDoc');
    const formData = new FormData(form);
    const jsonData = Object.fromEntries(formData.entries());

    const btn = document.querySelector('#modalProjectCreateDoc button[onclick="generateProjectDocument()"]');
    const originalText = btn.innerText;
    btn.disabled = true;
    btn.innerText = 'Gerando...';

    fetch('api_client_documents.php?action=create', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify(jsonData)
    })
    .then(r => r.json())
    .then(data => {
        if(data.success) {
            Swal.fire('Sucesso!', 'Documento gerado com sucesso.', 'success');
            closeProjectDocModal();
            loadProjectDocuments(); // Refresh tables
        } else {
            Swal.fire('Erro', data.message || 'Erro desconhecido', 'error');
        }
    })
    .catch(err => {
        console.error(err);
        Swal.fire('Erro', 'Falha na requisição', 'error');
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerText = originalText;
    });
}

function copyToClipboard(text) {
    navigator.clipboard.writeText(text).then(() => {
        const Toast = Swal.mixin({
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 3000
        });
        Toast.fire({ icon: 'success', title: 'Link copiado!' });
    });
}

// Inicializar carregamento ao abrir a página
document.addEventListener('DOMContentLoaded', () => {
    loadProjectDocuments();
});
</script>
<!-- Modal de Visualização de Briefing -->
<div id="viewBriefingModal" class="hidden fixed inset-0 bg-black bg-opacity-50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-lg w-full max-w-4xl max-h-[90vh] flex flex-col">
        <div class="flex items-center justify-between p-4 border-b border-gray-200">
            <h2 class="text-lg font-semibold text-gray-900" id="viewBriefingTitle">Visualizar Briefing</h2>
            <button onclick="closeViewBriefingModal()" class="text-gray-400 hover:text-gray-600">
                <i class="fas fa-times text-xl"></i>
            </button>
        </div>
        <div class="flex-1 overflow-y-auto p-6" id="viewBriefingContent">
            <!-- Content -->
        </div>
        <div class="p-4 border-t border-gray-200 flex justify-end gap-2">
            <button onclick="exportBriefingPDF()" class="px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-red-700">
                <i class="fas fa-file-pdf mr-1"></i>Exportar PDF
            </button>
            <button onclick="closeViewBriefingModal()" class="px-4 py-2 text-gray-700 hover:bg-gray-100 rounded-lg">
                Fechar
            </button>
        </div>
    </div>
</div>

<script>
    // EDIT BRIEFING LOGIC (Conversational Goal + Agent Instructions)
    async function editBriefing(id) {
        try {
            const response = await fetch(`api_briefings.php?action=get&id=${id}`);
            const data = await response.json();
            if (!data.success) {
                alert('Erro ao carregar dados: ' + data.message);
                return;
            }
            const briefing = data.briefing;
            currentBriefingId = briefing.id;
            document.getElementById('briefingId').value = briefing.id;
            document.getElementById('briefingModalTitle').textContent = 'Configurar Objetivo & Instruções do Agente';

            const goals = await ensureBriefingGoalsLoaded();
            const select = document.getElementById('convBriefingGoalSelect');
            if (select) {
                select.innerHTML = goals.map(g => `<option value="${g.key}">${g.title}</option>`).join('');
                const gKey = briefing.interview_goal || briefing.template_snapshot?.interview_goal || 'WEBSITE';
                if (goals.some(g => g.key === gKey)) select.value = gKey;
            }
            updateConversationalGoalPillarsPreview();

            document.getElementById('convBriefingTitleInput').value = briefing.template_name || '';
            document.getElementById('convBriefingInstructions').value = briefing.agent_instructions || briefing.template_snapshot?.agent_instructions || '';
            document.getElementById('convDispatchWrapper')?.classList.add('hidden');
            document.getElementById('briefingModal').classList.remove('hidden');
        } catch (e) {
            console.error(e);
            alert('Erro ao carregar edição: ' + e.message);
        }
    }

// Removing duplicate saveBriefingWithStatus function block as we've merged logic above
</script>

<div id="addVideoModal" class="hidden fixed inset-0 bg-black bg-opacity-50 z-[100] flex items-center justify-center p-4">
    <div class="bg-white rounded-xl w-full max-w-lg overflow-hidden shadow-2xl transform transition-all">
        <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center">
            <h3 class="font-bold text-lg text-gray-900">Novo Vídeo de Treinamento</h3>
            <button onclick="closeAddVideoModal()" class="text-gray-400 hover:text-gray-600 transition">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <form id="addVideoForm" onsubmit="saveTrainingVideo(event)" class="p-6 space-y-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Título</label>
                <input type="text" id="videoTitle" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 outline-none" required placeholder="Ex: Como gerenciar seus leads">
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">URL do YouTube</label>
                <input type="url" id="videoUrl" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 outline-none" required placeholder="https://www.youtube.com/watch?v=...">
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Descrição (opcional)</label>
                <textarea id="videoDescription" rows="3" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 outline-none" placeholder="Breve explicação sobre o que trata este vídeo..."></textarea>
            </div>
            <div class="flex justify-end gap-3 pt-4">
                <button type="button" onclick="closeAddVideoModal()" class="px-4 py-2 text-gray-600 hover:bg-gray-100 rounded-lg transition">Cancelar</button>
                <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition font-bold">Salvar Vídeo</button>
            </div>
        </form>
    </div>
</div>

<script>
    // Hook into tab switch to load videos
    const originalSetTab = setTab;
    window.setTab = function(tabName, pushState = true) {
        if (typeof originalSetTab === 'function') {
            originalSetTab(tabName, pushState);
        }
        if (tabName === 'training') {
            loadTrainingVideos();
        }
    };

    let currentArchitectProposal = null;

    async function triggerAiBriefingArchitect(briefingId) {
        Swal.fire({
            title: 'Gerando Resumo, Copy & Tarefas...',
            html: '<div class="text-sm text-gray-600"><i class="fas fa-spinner fa-spin mr-2"></i> O Arquiteto IA está lendo o briefing e montando uma proposta para você revisar e editar antes de aprovar...</div>',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        try {
            const res = await fetch('api_brand_brain.php?action=preview_architect_plan', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ briefing_id: briefingId })
            });
            const data = await res.json();
            if (!data || !data.success) {
                throw new Error((data && (data.message || data.error)) || 'Erro ao gerar proposta com IA');
            }
            Swal.close();
            openArchitectReviewModal(data);
        } catch (err) {
            Swal.fire('Falha na IA', err.message, 'error');
        }
    }

    function openArchitectReviewModal(proposal) {
        currentArchitectProposal = proposal;

        let modal = document.getElementById('aiArchitectReviewModal');
        if (!modal) {
            modal = document.createElement('div');
            modal.id = 'aiArchitectReviewModal';
            modal.className = 'fixed inset-0 bg-black/60 z-50 flex items-center justify-center p-4';
            document.body.appendChild(modal);
        }

        const esc = (s) => String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        const sitemapTags = (proposal.sitemap || []).map(s => `<span class="px-2.5 py-1 rounded-full bg-indigo-50 border border-indigo-200 text-xs font-semibold text-indigo-800">${esc(s)}</span>`).join('');

        modal.innerHTML = `
            <div class="bg-white rounded-2xl w-full max-w-5xl max-h-[92vh] flex flex-col overflow-hidden shadow-2xl">
                <!-- Header -->
                <div class="bg-gradient-to-r from-slate-900 via-indigo-950 to-purple-950 text-white px-6 py-4 flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-xl bg-purple-500/20 border border-purple-400/30 flex items-center justify-center">
                            <i class="fas fa-compass-drafting text-purple-300 text-lg"></i>
                        </div>
                        <div>
                            <h3 class="text-base font-bold">Revisar Plano do Projeto antes de Criar Tarefas</h3>
                            <p class="text-xs text-purple-200">Confira o resumo, ajuste ou remova tarefas e edite o copywriting antes de aprovar.</p>
                        </div>
                    </div>
                    <button type="button" onclick="document.getElementById('aiArchitectReviewModal').classList.add('hidden')" class="text-white/70 hover:text-white">
                        <i class="fas fa-times text-lg"></i>
                    </button>
                </div>

                <!-- Body -->
                <div class="flex-1 overflow-y-auto p-6 space-y-6 bg-slate-50/60">
                    <!-- 1. Resumo Executivo & Estrutura -->
                    <div class="bg-white border border-gray-200 rounded-xl p-5 space-y-4 shadow-sm">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h4 class="text-sm font-bold text-gray-900 flex items-center gap-2">
                                <i class="fas fa-bullseye text-purple-600"></i> 1. Resumo do Escopo & Direção Estratégica
                            </h4>
                            <div class="flex items-center gap-2">
                                <span class="text-xs text-gray-500">Tom de Voz:</span>
                                <input type="text" id="archToneInput" value="${esc(proposal.applied_tone_of_voice)}" class="px-2.5 py-1 border border-gray-300 rounded-lg text-xs font-medium text-purple-800 bg-purple-50/40 w-64">
                            </div>
                        </div>
                        <textarea id="archExecSummaryInput" rows="3" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm text-gray-800 focus:ring-2 focus:ring-purple-500 outline-none">${esc(proposal.executive_summary)}</textarea>
                        ${sitemapTags ? `<div><p class="text-xs font-semibold text-gray-500 uppercase mb-1.5">Estrutura / Entregáveis Mapeados:</p><div class="flex flex-wrap gap-1.5">${sitemapTags}</div></div>` : ''}
                    </div>

                    <!-- 2. Tarefas Sugeridas para o Kanban -->
                    <div class="bg-white border border-gray-200 rounded-xl p-5 space-y-4 shadow-sm">
                        <div class="flex items-center justify-between">
                            <div>
                                <h4 class="text-sm font-bold text-gray-900 flex items-center gap-2">
                                    <i class="fas fa-tasks text-blue-600"></i> 2. Tarefas que serão criadas no Kanban
                                </h4>
                                <p class="text-xs text-gray-500">Desmarque o que não quiser, edite títulos/descrições/horas ou adicione novas tarefas.</p>
                            </div>
                            <button type="button" onclick="addArchitectTaskRow()" class="px-3 py-1.5 bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 rounded-lg text-xs font-semibold transition">
                                <i class="fas fa-plus mr-1"></i>Adicionar Tarefa
                            </button>
                        </div>

                        <div id="archTasksList" class="space-y-3"></div>
                    </div>

                    <!-- 3. Copywriting / Roteiro Gerado -->
                    <div class="bg-white border border-gray-200 rounded-xl p-5 space-y-3 shadow-sm">
                        <div class="flex items-center justify-between">
                            <label class="inline-flex items-center gap-2 cursor-pointer">
                                <input type="checkbox" id="archSaveCopyCheck" class="rounded border-gray-300 text-purple-600" checked>
                                <span class="text-sm font-bold text-gray-900"><i class="fas fa-pen-nib text-indigo-600 mr-1"></i> 3. Salvar Copywriting / Roteiro na aba Notas do Projeto</span>
                            </label>
                        </div>
                        <textarea id="archCopywritingInput" rows="8" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-xs sm:text-sm font-mono text-gray-800 focus:ring-2 focus:ring-purple-500 outline-none">${esc(proposal.copywriting)}</textarea>
                    </div>

                    <!-- 4. Opção de Atualizar Dossiê -->
                    <label class="flex items-center gap-2.5 bg-purple-50 border border-purple-200 rounded-xl px-4 py-3 cursor-pointer">
                        <input type="checkbox" id="archUpdateDossierCheck" class="rounded border-purple-300 text-purple-600" checked>
                        <span class="text-xs sm:text-sm font-semibold text-purple-950">
                            <i class="fas fa-brain text-purple-600 mr-1"></i> Já preencher/atualizar também o <strong>Dossiê Estratégico IA deste Projeto</strong> com base neste briefing
                        </span>
                    </label>
                </div>

                <!-- Footer -->
                <div class="bg-white border-t border-gray-200 px-6 py-4 flex items-center justify-between gap-3 shrink-0">
                    <button type="button" onclick="document.getElementById('aiArchitectReviewModal').classList.add('hidden')" class="px-4 py-2.5 rounded-xl border border-gray-300 text-gray-700 hover:bg-gray-50 text-sm font-medium">
                        Cancelar
                    </button>
                    <button type="button" id="btnApproveArchitectPlan" onclick="approveAndApplyArchitectPlan()" class="px-6 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-bold shadow-lg shadow-emerald-600/20 transition flex items-center gap-2">
                        <i class="fas fa-check-circle"></i>
                        <span>Aprovar & Criar Tarefas no Projeto</span>
                    </button>
                </div>
            </div>
        `;

        modal.classList.remove('hidden');
        (proposal.tasks || []).forEach(t => addArchitectTaskRow(t));
    }

    function addArchitectTaskRow(task = null) {
        const container = document.getElementById('archTasksList');
        if (!container) return;
        const esc = (s) => String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        const prio = task?.priority || 'medium';
        const hours = task?.estimated_hours ?? 2;

        const row = document.createElement('div');
        row.className = 'arch-task-row bg-slate-50 border border-slate-200 rounded-xl p-3.5 flex items-start gap-3';
        row.innerHTML = `
            <input type="checkbox" class="arch-task-enabled mt-2 rounded border-gray-300 text-blue-600" checked>
            <div class="flex-1 grid grid-cols-1 md:grid-cols-12 gap-2.5">
                <div class="md:col-span-6">
                    <input type="text" class="arch-task-title w-full px-3 py-1.5 bg-white border border-gray-300 rounded-lg text-sm font-semibold text-gray-900" placeholder="Título da tarefa" value="${esc(task?.title || '')}">
                </div>
                <div class="md:col-span-3">
                    <select class="arch-task-priority w-full px-2.5 py-1.5 bg-white border border-gray-300 rounded-lg text-xs font-medium text-gray-700">
                        <option value="high" ${prio === 'high' ? 'selected' : ''}>🔴 Prioridade Alta</option>
                        <option value="medium" ${prio === 'medium' ? 'selected' : ''}>🟡 Prioridade Média</option>
                        <option value="low" ${prio === 'low' ? 'selected' : ''}>🟢 Prioridade Baixa</option>
                    </select>
                </div>
                <div class="md:col-span-3 flex items-center gap-1.5">
                    <input type="number" step="0.5" min="0.5" class="arch-task-hours w-full px-2.5 py-1.5 bg-white border border-gray-300 rounded-lg text-xs text-gray-700" value="${hours}">
                    <span class="text-xs text-gray-500 shrink-0">h</span>
                </div>
                <div class="md:col-span-12">
                    <textarea rows="2" class="arch-task-desc w-full px-3 py-1.5 bg-white border border-gray-300 rounded-lg text-xs text-gray-700" placeholder="Descrição detalhada da entrega...">${esc(task?.description || '')}</textarea>
                </div>
            </div>
            <button type="button" onclick="this.closest('.arch-task-row').remove()" class="text-gray-400 hover:text-rose-600 p-1" title="Remover tarefa">
                <i class="fas fa-trash-alt text-xs"></i>
            </button>
        `;
        container.appendChild(row);
    }

    async function approveAndApplyArchitectPlan() {
        if (!currentArchitectProposal) return;
        const btn = document.getElementById('btnApproveArchitectPlan');
        const orig = btn ? btn.innerHTML : '';

        const selectedTasks = [];
        document.querySelectorAll('#archTasksList .arch-task-row').forEach(row => {
            const enabled = row.querySelector('.arch-task-enabled')?.checked;
            const title = row.querySelector('.arch-task-title')?.value?.trim() || '';
            if (!enabled || !title) return;
            selectedTasks.push({
                title: title,
                description: row.querySelector('.arch-task-desc')?.value?.trim() || '',
                priority: row.querySelector('.arch-task-priority')?.value || 'medium',
                estimated_hours: parseFloat(row.querySelector('.arch-task-hours')?.value || '1') || 1
            });
        });

        if (selectedTasks.length === 0 && !document.getElementById('archSaveCopyCheck')?.checked) {
            alert('Selecione ao menos uma tarefa ou marque salvar o Copywriting.');
            return;
        }

        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Criando tarefas e atualizando projeto...';
        }

        try {
            const res = await fetch('api_brand_brain.php?action=apply_architect_plan', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    project_id: <?= (int)$projectId ?>,
                    briefing_id: currentArchitectProposal.briefing_id,
                    executive_summary: document.getElementById('archExecSummaryInput')?.value || '',
                    applied_tone_of_voice: document.getElementById('archToneInput')?.value || '',
                    copywriting: document.getElementById('archCopywritingInput')?.value || '',
                    save_copy: Boolean(document.getElementById('archSaveCopyCheck')?.checked),
                    update_dossier: Boolean(document.getElementById('archUpdateDossierCheck')?.checked),
                    tasks: selectedTasks
                })
            });
            const data = await res.json();
            if (!data || !data.success) {
                throw new Error((data && (data.message || data.error)) || 'Erro ao salvar plano aprovado');
            }

            document.getElementById('aiArchitectReviewModal')?.classList.add('hidden');
            tasksLoaded = false;
            notesLoaded = false;
            if (typeof loadProjectDossier === 'function') {
                loadProjectDossier();
            }

            Swal.fire({
                icon: 'success',
                title: 'Plano Aprovado e Criado!',
                html: `<div class="text-sm text-gray-700 space-y-1.5 text-left">
                    <p>✅ <strong>${data.created_tasks} tarefa(s)</strong> criada(s) no Kanban deste projeto.</p>
                    ${data.note_id ? '<p>✅ <strong>Escopo & Copywriting</strong> salvos na aba Notas.</p>' : ''}
                    ${data.dossier_updated ? '<p>✅ <strong>Dossiê Estratégico IA</strong> deste projeto atualizado.</p>' : ''}
                    <p class="pt-2 text-indigo-700 font-semibold">Deseja já gerar a Prévia Navegável do Site agora?</p>
                </div>`,
                confirmButtonText: '🚀 Gerar Prévia do Site Agora',
                showDenyButton: true,
                denyButtonText: 'Ver Tarefas no Kanban',
                showCancelButton: true,
                cancelButtonText: 'Fechar'
            }).then(r => {
                if (r.isConfirmed && typeof openGenerateWebPreviewModal === 'function') {
                    openGenerateWebPreviewModal();
                } else if (r.isDenied) {
                    setTab('tasks');
                }
            });
        } catch (err) {
            Swal.fire('Erro ao aplicar', err.message, 'error');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = orig;
            }
        }
    }

    // === INTEGRACAO GITHUB ===
    async function fetchGithubRepoCard(force = false) {
        const repoUrl = document.getElementById('projectRepository')?.value.trim() || '';
        const emptyState = document.getElementById('ghEmptyState');
        const contentState = document.getElementById('ghContentState');
        const syncIcon = document.getElementById('ghSyncIcon');

        if (!emptyState || !contentState) return;

        if (!repoUrl) {
            emptyState.style.display = 'block';
            contentState.style.display = 'none';
            return;
        }

        if (syncIcon) syncIcon.classList.add('fa-spin');

        try {
            const res = await fetch(`api_github.php?action=get_repo_info&project_id=${projectId}&repo_url=${encodeURIComponent(repoUrl)}`);
            const data = await res.json();

            if (syncIcon) syncIcon.classList.remove('fa-spin');

            if (!data.success || !data.repo) {
                emptyState.style.display = 'block';
                contentState.style.display = 'none';
                if (force && data.message) {
                    Swal.fire('GitHub', data.message, 'warning');
                }
                return;
            }

            emptyState.style.display = 'none';
            contentState.style.display = 'block';

            const repo = data.repo;
            const commits = data.commits || [];
            const lastCommit = commits[0] || null;

            const repoLink = document.getElementById('ghRepoLink');
            if (repoLink) {
                repoLink.href = repo.html_url;
                repoLink.textContent = repo.full_name || repo.name;
            }

            const openBtn = document.getElementById('ghOpenBtn');
            if (openBtn) openBtn.href = repo.html_url;

            const branch = document.getElementById('ghDefaultBranch');
            if (branch) branch.textContent = repo.default_branch || 'main';

            const lang = document.getElementById('ghLanguage');
            if (lang) lang.textContent = repo.language || 'N/A';

            const badge = document.getElementById('ghVisibilityBadge');
            if (badge) {
                if (repo.private) {
                    badge.className = 'px-2 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-800';
                    badge.innerHTML = '<i class="fas fa-lock mr-1"></i> Privado';
                } else {
                    badge.className = 'px-2 py-0.5 rounded text-[10px] font-bold bg-green-100 text-green-800';
                    badge.innerHTML = '<i class="fas fa-globe mr-1"></i> Publico';
                }
            }

            if (lastCommit) {
                document.getElementById('ghCommitMessage').textContent = lastCommit.message;
                document.getElementById('ghCommitTime').textContent = lastCommit.relative_time;
                document.getElementById('ghAuthorName').textContent = lastCommit.author_name;
                const avatar = document.getElementById('ghAuthorAvatar');
                if (avatar) {
                    if (lastCommit.author_avatar) {
                        avatar.src = lastCommit.author_avatar;
                        avatar.style.display = 'inline-block';
                    } else {
                        avatar.style.display = 'none';
                    }
                }
                const shaLink = document.getElementById('ghCommitSha');
                if (shaLink) {
                    shaLink.href = lastCommit.html_url || repo.html_url;
                    shaLink.textContent = '#' + lastCommit.short_sha;
                }
            } else {
                document.getElementById('ghCommitMessage').textContent = 'Nenhum commit encontrado no repositorio.';
                document.getElementById('ghCommitTime').textContent = '';
                document.getElementById('ghAuthorName').textContent = '-';
                document.getElementById('ghCommitSha').textContent = '';
            }
        } catch (err) {
            if (syncIcon) syncIcon.classList.remove('fa-spin');
            console.error('GitHub fetch error:', err);
        }
    }

    async function openCreateGithubRepoModal() {
        const projName = document.getElementById('projectName')?.value || '';
        const defaultSlug = projName.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');

        const { value: formValues } = await Swal.fire({
            title: '<i class="fab fa-github mr-2"></i> Criar Repositorio GitHub',
            html: `
                <div class="text-left text-sm space-y-3 pt-2">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Nome do Repositorio</label>
                        <input id="swal-repo-name" class="swal2-input !m-0 !w-full text-sm font-mono" placeholder="ex: ${defaultSlug || 'meu-projeto'}" value="${defaultSlug}">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Descricao</label>
                        <input id="swal-repo-desc" class="swal2-input !m-0 !w-full text-sm" placeholder="Projeto Web - 3 Pixel Design" value="Projeto ${projName} - 3 Pixel Design">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Visibilidade</label>
                        <select id="swal-repo-visibility" class="swal2-select !m-0 !w-full text-sm">
                            <option value="private" selected>🔒 Privado (Recomendado)</option>
                            <option value="public">🌐 Publico</option>
                        </select>
                    </div>
                </div>
            `,
            focusConfirm: false,
            showCancelButton: true,
            confirmButtonText: '<i class="fas fa-plus mr-1"></i> Criar no GitHub',
            cancelButtonText: 'Cancelar',
            confirmButtonColor: '#111827',
            preConfirm: () => {
                const name = document.getElementById('swal-repo-name').value.trim();
                const desc = document.getElementById('swal-repo-desc').value.trim();
                const isPrivate = document.getElementById('swal-repo-visibility').value === 'private';
                if (!name) {
                    Swal.showValidationMessage('O nome do repositorio e obrigatorio.');
                    return false;
                }
                return { name, description: desc, private: isPrivate };
            }
        });

        if (formValues) {
            Swal.fire({
                title: 'Criando repositorio...',
                html: 'Comunicando com a API do GitHub...',
                allowOutsideClick: false,
                didOpen: () => Swal.showLoading()
            });

            try {
                const res = await fetch('api_github.php?action=create_repo', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        project_id: projectId,
                        name: formValues.name,
                        description: formValues.description,
                        private: formValues.private
                    })
                });
                const data = await res.json();
                if (data.success) {
                    document.getElementById('projectRepository').value = data.repository_url;
                    Swal.fire({
                        icon: 'success',
                        title: 'Repositorio Criado!',
                        html: `Repositorio criado e vinculado com sucesso:<br><a href="${data.repository_url}" target="_blank" class="text-blue-600 font-bold underline">${data.repository_url}</a>`
                    });
                    fetchGithubRepoCard(true);
                } else {
                    throw new Error(data.message || 'Falha ao criar repositorio.');
                }
            } catch (err) {
                Swal.fire('Erro', err.message, 'error');
            }
        }
    }


    // === INTEGRACAO GOOGLE DRIVE ===
    function openDriveFolderLink() {
        const url = document.getElementById('projectDriveUrl')?.value.trim();
        if (!url) {
            editDriveFolderLink();
            return;
        }
        window.open(url, '_blank');
    }

    async function editDriveFolderLink() {
        const currentUrl = document.getElementById('projectDriveUrl')?.value.trim() || '';
        const { value: url } = await Swal.fire({
            title: '<i class="fab fa-google-drive text-amber-600 mr-2"></i> Pasta Google Drive',
            input: 'url',
            inputLabel: 'Cole o link compartilhado da pasta no Google Drive do cliente:',
            inputValue: currentUrl,
            inputPlaceholder: 'https://drive.google.com/drive/folders/...',
            showCancelButton: true,
            confirmButtonText: 'Salvar Link',
            cancelButtonText: 'Cancelar',
            confirmButtonColor: '#d97706',
            inputValidator: (value) => {
                if (value && !value.includes('drive.google.com')) {
                    return 'Insira um link valido do Google Drive!';
                }
            }
        });

        if (url !== undefined) {
            document.getElementById('projectDriveUrl').value = url;
            try {
                await fetchJsonSafe('api_projects.php?action=update', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        id: projectId,
                        drive_folder_url: url
                    })
                });
                updateDriveFolderUI(url);
                Swal.fire({
                    icon: 'success',
                    title: 'Pasta Vinculada!',
                    text: 'Link do Google Drive salvo no projeto.',
                    timer: 1500,
                    showConfirmButton: false
                });
            } catch (err) {
                Swal.fire('Erro', err.message, 'error');
            }
        }
    }

    function updateDriveFolderUI(url) {
        const badge = document.getElementById('driveBadgeStatus');
        const textStatus = document.getElementById('driveTextStatus');
        const btnOpen = document.getElementById('btnOpenDriveFolder');
        const headerBtn = document.getElementById('projectDriveBtn');

        if (url && url.includes('drive.google.com')) {
            if (badge) {
                badge.className = 'text-[10px] px-2 py-0.5 rounded-full font-semibold bg-emerald-100 text-emerald-800';
                badge.innerHTML = '<i class="fas fa-check-circle mr-1"></i> Conectada';
            }
            if (textStatus) {
                const shortUrl = url.length > 40 ? url.substring(0, 40) + '...' : url;
                textStatus.innerHTML = `Pasta ativa: <a href="${url}" target="_blank" class="text-blue-600 font-semibold hover:underline">${shortUrl}</a>`;
            }
            if (btnOpen) {
                btnOpen.className = 'flex-1 sm:flex-none px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold rounded-lg transition flex items-center justify-center gap-1.5 shadow-sm';
                btnOpen.innerHTML = '<i class="fab fa-google-drive"></i> Acessar Pasta no Drive';
            }
            if (headerBtn) {
                headerBtn.style.display = 'flex';
                headerBtn.href = url;
            }
        } else {
            if (badge) {
                badge.className = 'text-[10px] px-2 py-0.5 rounded-full font-semibold bg-gray-200 text-gray-700';
                badge.textContent = 'Nao vinculada';
            }
            if (textStatus) {
                textStatus.textContent = 'Centralize fotos em alta, arquivos do Illustrator/Photoshop e videos pesados.';
            }
            if (btnOpen) {
                btnOpen.className = 'flex-1 sm:flex-none px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold rounded-lg transition flex items-center justify-center gap-1.5 shadow-sm';
                btnOpen.innerHTML = '<i class="fas fa-plus"></i> Vincular Pasta do Drive';
            }
            if (headerBtn) {
                headerBtn.style.display = 'none';
            }
        }
    }


    // === ONBOARDING DO CLIENTE ===
    async function openProjectOnboardingModal() {
        Swal.fire({
            title: 'Gerando Kit de Onboarding...',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        try {
            const res = await fetch(`api_projects.php?action=get_onboarding_kit&project_id=${projectId}`);
            const data = await res.json();
            if (!data.success) throw new Error(data.message || 'Falha ao gerar kit de onboarding.');

            Swal.close();

            const phoneTarget = data.client_phone ? data.client_phone : '';

            const { value: actionResult } = await Swal.fire({
                title: '<i class="fas fa-rocket text-indigo-600 mr-2"></i> Kit de Boas-Vindas & Onboarding',
                width: '650px',
                html: `
                    <div class="text-left text-sm space-y-4 pt-2">
                        <p class="text-xs text-gray-500">
                            Envie este kit para o cliente <b>${escapeHtml(data.client_name)}</b> dar início ao projeto com briefing e materiais centralizados.
                        </p>

                        <div class="grid grid-cols-2 gap-2 text-xs">
                            <div class="p-2.5 bg-blue-50 border border-blue-200 rounded-lg">
                                <span class="font-bold text-blue-900 block"><i class="fas fa-file-alt mr-1"></i> Briefing do Projeto:</span>
                                <span class="text-blue-700 font-medium truncate block">${data.briefing_url ? 'Link Ativo' : 'Pendente'}</span>
                            </div>
                            <div class="p-2.5 bg-amber-50 border border-amber-200 rounded-lg">
                                <span class="font-bold text-amber-900 block"><i class="fab fa-google-drive mr-1 text-amber-600"></i> Google Drive:</span>
                                <span class="text-amber-700 font-medium truncate block">${data.drive_url ? 'Pasta Conectada' : 'Não vinculada'}</span>
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Mensagem de Boas-Vindas (Editável)</label>
                            <textarea id="onboardingMsgText" rows="10" class="w-full p-2.5 border border-gray-300 rounded-lg text-xs font-mono leading-relaxed bg-gray-50">${escapeHtml(data.message)}</textarea>
                        </div>

                        <div class="p-3 bg-gray-50 border border-gray-200 rounded-lg flex items-center justify-between text-xs">
                            <span class="text-gray-600">Destinatário: <b>${data.client_phone ? '+' + data.client_phone : 'Sem celular cadastrado'}</b></span>
                            <button type="button" onclick="navigator.clipboard.writeText(document.getElementById('onboardingMsgText').value); Swal.showValidationMessage('Mensagem copiada para a área de transferência!');" class="text-blue-600 font-bold hover:underline">
                                <i class="fas fa-copy mr-1"></i> Copiar Mensagem
                            </button>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: '<i class="fab fa-whatsapp mr-1 text-base"></i> Abrir no WhatsApp',
                cancelButtonText: 'Fechar',
                confirmButtonColor: '#25D366',
                preConfirm: () => {
                    const editedMsg = document.getElementById('onboardingMsgText').value;
                    return { message: editedMsg };
                }
            });

            if (actionResult && actionResult.message) {
                const finalLink = phoneTarget 
                    ? `https://api.whatsapp.com/send?phone=${phoneTarget}&text=${encodeURIComponent(actionResult.message)}`
                    : `https://api.whatsapp.com/send?text=${encodeURIComponent(actionResult.message)}`;
                window.open(finalLink, '_blank');
            }
        } catch (err) {
            Swal.fire('Erro', err.message, 'error');
        }
    }

    // === LUCRATIVIDADE REAL (ROI) ===
    async function loadProfitability() {
        const sec = document.getElementById('profitabilitySection');
        if (!sec) return;

        try {
            const res = await fetch(`api_projects.php?action=get_profitability&project_id=${projectId}`);
            const data = await res.json();
            if (!data.success) return;

            const devValElem = document.getElementById('roiDevValue');
            const hoursElem = document.getElementById('roiTotalHours');
            const rateElem = document.getElementById('roiRatePerHour');
            const tasksElem = document.getElementById('roiTasksCount');
            const badgeElem = document.getElementById('roiBadge');
            const msgElem = document.getElementById('roiProgressMessage');

            if (devValElem) {
                devValElem.textContent = 'R$ ' + Number(data.development_value || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2 });
            }

            const totalHours = Number(data.total_hours || 0);
            const hoursInt = Math.floor(totalHours);
            const minsInt = Math.round((totalHours - hoursInt) * 60);

            if (hoursElem) {
                hoursElem.textContent = `${hoursInt}h ${minsInt}m`;
            }

            if (rateElem) {
                rateElem.textContent = 'R$ ' + Number(data.rate_per_hour || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2 });
            }

            if (tasksElem) {
                tasksElem.textContent = `${data.completed_tasks}/${data.total_tasks} concluídas`;
            }

            if (badgeElem) {
                if (data.tier === 'green') {
                    badgeElem.className = 'text-[10px] font-bold px-2 py-0.5 rounded bg-emerald-100 text-emerald-800';
                    badgeElem.innerHTML = '<i class="fas fa-arrow-up mr-1"></i> Alta Margem';
                    if (rateElem) rateElem.className = 'text-2xl font-black text-emerald-600';
                } else if (data.tier === 'yellow') {
                    badgeElem.className = 'text-[10px] font-bold px-2 py-0.5 rounded bg-yellow-100 text-yellow-800';
                    badgeElem.innerHTML = '<i class="fas fa-minus mr-1"></i> Margem Média';
                    if (rateElem) rateElem.className = 'text-2xl font-black text-yellow-600';
                } else if (data.tier === 'red') {
                    badgeElem.className = 'text-[10px] font-bold px-2 py-0.5 rounded bg-red-100 text-red-800';
                    badgeElem.innerHTML = '<i class="fas fa-arrow-down mr-1"></i> Margem Baixa';
                    if (rateElem) rateElem.className = 'text-2xl font-black text-red-600';
                } else {
                    badgeElem.className = 'text-[10px] font-bold px-2 py-0.5 rounded bg-gray-100 text-gray-600';
                    badgeElem.textContent = 'Aguardando Horas';
                }
            }

            if (msgElem && totalHours > 0) {
                msgElem.innerHTML = `<i class="fas fa-check-circle text-emerald-500"></i> <span>Média apurada sobre <b>${totalHours}h</b> registradas no Kanban.</span>`;
            }
        } catch (err) {
            console.error('Profitability load error:', err);
        }
    }

    async function loadProjectHoursSummary() {
        if (!projectId) return;
        try {
            const resp = await fetch(`api_projects.php?action=get_project_hours_summary&project_id=${projectId}`);
            const data = await resp.json();
            if (!data.success) return;

            // Cabeçalho Geral do Projeto
            const elHeadHours = document.getElementById('headerProjectTotalHours');
            if (elHeadHours) elHeadHours.textContent = data.total_formatted || '00h00';

            const hasFinancial = !!data.can_see_financial && !!data.has_value && (parseFloat(data.billable_value || 0) > 0);
            const formattedVal = data.display_value_formatted || ('R$ ' + (parseFloat(data.billable_value || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2 })));

            const elHeadHoursVal = document.getElementById('headerProjectHoursValue');
            if (elHeadHoursVal) {
                if (hasFinancial) {
                    elHeadHoursVal.textContent = formattedVal;
                    elHeadHoursVal.classList.remove('hidden');
                } else {
                    elHeadHoursVal.classList.add('hidden');
                }
            }

            // Card de Valor Apurado na barra do Kanban
            const cardValue = document.getElementById('projBarCardValue');
            const valAmount = document.getElementById('projBarValueAmount');
            const gridCont = document.getElementById('projBarGridContainer');

            if (cardValue) {
                if (hasFinancial) {
                    if (valAmount) valAmount.textContent = formattedVal;
                    cardValue.classList.remove('hidden');
                    if (gridCont) {
                        gridCont.classList.remove('lg:grid-cols-3');
                        gridCont.classList.add('lg:grid-cols-4');
                    }
                } else {
                    cardValue.classList.add('hidden');
                    if (gridCont) {
                        gridCont.classList.remove('lg:grid-cols-4');
                        gridCont.classList.add('lg:grid-cols-3');
                    }
                }
            }

            // Título no modal de timesheet
            ProjectTimesheetState.projectName = data.project_name || '';
            ProjectTimesheetState.clientName = data.client_name || '';
            const titleEl = document.getElementById('tsProjectTitle');
            const clientEl = document.getElementById('tsClientTitle');
            if (titleEl) titleEl.textContent = data.project_name || '';
            if (clientEl) clientEl.textContent = data.client_name || '-';

            // Barra no topo do Kanban de Tarefas
            const barHours = document.getElementById('projBarTotalHours');
            const barTasks = document.getElementById('projBarTasksCount');
            const barEst = document.getElementById('projBarEstHours');
            const barProgress = document.getElementById('projBarProgressBar');
            const barPercent = document.getElementById('projBarPercentText');
            const barRatio = document.getElementById('projBarCompletedRatio');
            const barAvatars = document.getElementById('projBarCollabsAvatars');

            if (barHours) barHours.textContent = data.total_formatted || '00h00';
            if (barTasks) barTasks.textContent = `${data.total_tasks || 0} tarefas`;
            if (barEst) barEst.textContent = `${data.total_formatted} / ${data.estimated_formatted || '00h00'}`;
            if (barProgress) barProgress.style.width = `${data.progress_percent || 0}%`;
            if (barPercent) barPercent.textContent = `${data.progress_percent || 0}% consumido`;
            if (barRatio) barRatio.textContent = `${data.completed_tasks || 0}/${data.total_tasks || 0} concluídas`;

            // Avatares da equipe
            if (barAvatars && Array.isArray(data.collaborators)) {
                if (data.collaborators.length === 0) {
                    barAvatars.innerHTML = '<span class="text-[10px] text-gray-400">Nenhum</span>';
                } else {
                    barAvatars.innerHTML = data.collaborators.slice(0, 4).map(c => {
                        const avatar = c.avatar_url || `https://ui-avatars.com/api/?name=${encodeURIComponent(c.user_name || 'U')}&background=0284c7&color=fff&size=20`;
                        return `<img src="${avatar}" class="w-5 h-5 rounded-full object-cover ring-1 ring-white" title="${escapeHtml(c.user_name)}: ${c.formatted_time} (${c.percentage}%)" alt="">`;
                    }).join('');
                }
            }
        } catch (e) {
            console.error('Erro ao carregar resumo de horas do projeto:', e);
        }
    }

    // Disparar carregamento automático do GitHub, Lucratividade e Resumo de Horas
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            fetchGithubRepoCard();
            loadProfitability();
            loadProjectHoursSummary();
        });
    } else {
        fetchGithubRepoCard();
        loadProfitability();
        loadProjectHoursSummary();
    }

</script>
<script src="js_task_runrun.js?v=<?= filemtime(__DIR__ . '/js_task_runrun.js') ?>"></script>

<?php include __DIR__ . '/partials/modal_project_timesheet.php'; ?>
<?php include __DIR__ . '/partials/admin_layout_end.php'; ?>

