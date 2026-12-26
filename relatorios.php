<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';

session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (!userHasPermission('relatorios')) {
    header('Location: admin.php');
    exit;
}

$pageTitle = 'Relatórios e Inteligência';
$activeMenu = 'relatorios';
include __DIR__ . '/partials/admin_layout_start.php';

require_once __DIR__ . '/config/reports_manifest.php';
$reportManifest = getReportManifest();

// Extrair listas para popular filtros dinamicamente
$pdo = Database::getInstance()->getConnection();

// Planos
$planos = [];
try {
    $planosSt = $pdo->query("SELECT id as value, name as label FROM plans ORDER BY name ASC");
    $planos = $planosSt ? $planosSt->fetchAll(PDO::FETCH_ASSOC) : [];
} catch (Throwable $e) {}

// Categorias financeiras
$categorias = [];
try {
    $catsSt = $pdo->query("SELECT id as value, name as label FROM expense_categories ORDER BY name ASC");
    $categorias = $catsSt ? $catsSt->fetchAll(PDO::FETCH_ASSOC) : [];
} catch (Throwable $e) {}

// Responsáveis (Usuários / Admin)
$usuarios = [];
try {
    $usersSt = $pdo->query("SELECT id as value, name as label FROM users ORDER BY name ASC");
    $usuarios = $usersSt ? $usersSt->fetchAll(PDO::FETCH_ASSOC) : [];
} catch (Throwable $e) {}

// Projetos
$projetos = [];
try {
    $projSt = $pdo->query("SELECT id as value, name as label FROM projects ORDER BY name ASC LIMIT 200");
    $projetos = $projSt ? $projSt->fetchAll(PDO::FETCH_ASSOC) : [];
} catch (Throwable $e) {}

// Servidores WHM
$servidoresWhm = [];
try {
    $serversSt = $pdo->query("SELECT id as value, name as label FROM whm_servers ORDER BY name ASC");
    $servidoresWhm = $serversSt ? $serversSt->fetchAll(PDO::FETCH_ASSOC) : [];
} catch (Throwable $e) {}

?>

<script>
    window.REPORT_MANIFEST = <?php echo json_encode($reportManifest, JSON_UNESCAPED_UNICODE); ?>;
    window.REPORT_SELECT_DATA = {
        'plano_id': <?php echo json_encode($planos, JSON_UNESCAPED_UNICODE); ?>,
        'categoria_id': <?php echo json_encode($categorias, JSON_UNESCAPED_UNICODE); ?>,
        'responsavel_id': <?php echo json_encode($usuarios, JSON_UNESCAPED_UNICODE); ?>,
        'projeto_id': <?php echo json_encode($projetos, JSON_UNESCAPED_UNICODE); ?>,
        'whm_server_id': <?php echo json_encode($servidoresWhm, JSON_UNESCAPED_UNICODE); ?>
    };
</script>

<!-- Header Principal -->
<div class="bg-white border-b border-gray-200 px-6 sm:px-8 py-5">
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2">
                <span class="px-2.5 py-1 bg-blue-100 text-blue-700 rounded-lg text-xs font-bold uppercase tracking-wider">Módulo BI & Analytics</span>
                <span class="text-xs text-gray-400">• Painel Executivo</span>
            </div>
            <h1 class="text-2xl font-black text-gray-900 tracking-tight mt-1">Relatórios e Inteligência de Negócios</h1>
            <p class="text-xs sm:text-sm text-gray-500 mt-0.5">Visão estratégica em tempo real, inteligência financeira e performance operacional</p>
        </div>
        <div class="flex items-center gap-2 shrink-0">
            <button onclick="window.print()" class="px-3.5 py-2 bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 rounded-xl transition text-xs font-semibold flex items-center gap-2 shadow-sm">
                <i class="fas fa-print"></i>
                <span class="hidden sm:inline">Imprimir</span>
            </button>
            <button id="btn-exportar-pdf" class="px-3.5 py-2 bg-red-600 hover:bg-red-700 text-white rounded-xl transition text-xs font-semibold flex items-center gap-2 shadow-sm">
                <i class="fas fa-file-pdf"></i>
                <span>PDF</span>
            </button>
            <button id="btn-exportar-excel" class="px-3.5 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl transition text-xs font-semibold flex items-center gap-2 shadow-sm">
                <i class="fas fa-file-excel"></i>
                <span>Excel</span>
            </button>
        </div>
    </div>

    <!-- Navegação de Abas Rápidas por Tipo de Relatório -->
    <div class="flex items-center gap-2 mt-6 overflow-x-auto pb-1 no-scrollbar border-t border-gray-100 pt-4" id="report-type-tabs">
        <button data-type="financeiro" class="report-tab active flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold transition-all shadow-sm bg-blue-600 text-white shrink-0">
            <i class="fas fa-wallet"></i>
            <span>Financeiro</span>
        </button>
        <button data-type="clientes" class="report-tab flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold transition-all text-gray-600 hover:bg-gray-100 bg-white border border-gray-200 shrink-0">
            <i class="fas fa-users"></i>
            <span>Clientes</span>
        </button>
        <button data-type="projetos" class="report-tab flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold transition-all text-gray-600 hover:bg-gray-100 bg-white border border-gray-200 shrink-0">
            <i class="fas fa-project-diagram"></i>
            <span>Projetos</span>
        </button>
        <button data-type="tarefas" class="report-tab flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold transition-all text-gray-600 hover:bg-gray-100 bg-white border border-gray-200 shrink-0">
            <i class="fas fa-tasks"></i>
            <span>Tarefas</span>
        </button>
        <button data-type="chamados" class="report-tab flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold transition-all text-gray-600 hover:bg-gray-100 bg-white border border-gray-200 shrink-0">
            <i class="fas fa-headset"></i>
            <span>Chamados</span>
        </button>
        <button data-type="assinaturas" class="report-tab flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold transition-all text-gray-600 hover:bg-gray-100 bg-white border border-gray-200 shrink-0">
            <i class="fas fa-repeat"></i>
            <span>Assinaturas / MRR</span>
        </button>
        <button data-type="hospedagem" class="report-tab flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold transition-all text-gray-600 hover:bg-gray-100 bg-white border border-gray-200 shrink-0">
            <i class="fas fa-server"></i>
            <span>Hospedagens (WHM)</span>
        </button>
    </div>
</div>

<div id="section-relatorios" class="p-6 sm:p-8 space-y-6">
    <!-- Card de Filtros Avançados -->
    <div id="reports-filters" class="bg-white rounded-2xl border border-gray-200 p-6 shadow-sm">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-5">
            <div>
                <h3 class="text-base font-bold text-gray-900 flex items-center gap-2">
                    <i class="fas fa-sliders text-blue-600"></i>
                    <span>Filtros e Recortes de Dados</span>
                </h3>
                <p class="text-xs text-gray-500 mt-0.5">Ajuste o período, clientes ou filtros específicos para recalcular os indicadores</p>
            </div>

            <!-- Botões Rápidos de Presets de Data -->
            <div class="flex items-center gap-1.5 bg-gray-100 p-1 rounded-xl shrink-0 overflow-x-auto">
                <button type="button" data-preset="today" class="btn-preset px-3 py-1 text-[11px] font-semibold text-gray-600 hover:text-gray-900 rounded-lg transition">Hoje</button>
                <button type="button" data-preset="last_7_days" class="btn-preset px-3 py-1 text-[11px] font-semibold text-gray-600 hover:text-gray-900 rounded-lg transition">7 Dias</button>
                <button type="button" data-preset="current_month" class="btn-preset active px-3 py-1 text-[11px] font-bold text-blue-600 bg-white shadow-sm rounded-lg transition">Este Mês</button>
                <button type="button" data-preset="last_month" class="btn-preset px-3 py-1 text-[11px] font-semibold text-gray-600 hover:text-gray-900 rounded-lg transition">Mês Passado</button>
                <button type="button" data-preset="current_year" class="btn-preset px-3 py-1 text-[11px] font-semibold text-gray-600 hover:text-gray-900 rounded-lg transition">Ano Atual</button>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
            <div>
                <label class="block text-[11px] font-bold text-gray-500 uppercase tracking-wider mb-1.5">Tipo de Relatório</label>
                <select id="relatorioTipo" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 transition-colors">
                    <?php foreach ($reportManifest as $key => $info): ?>
                        <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($info['label'] ?? ucfirst($key)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block text-[11px] font-bold text-gray-500 uppercase tracking-wider mb-1.5">Período de Análise</label>
                <div class="relative">
                    <input type="text" id="relatorioDateRange" class="w-full pl-9 pr-3 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 transition-colors bg-white cursor-pointer" placeholder="Selecione o período" readonly>
                    <i class="fas fa-calendar-alt absolute left-3 top-2.5 text-gray-400 text-sm"></i>
                </div>
                <input type="hidden" id="relatorioDataInicio">
                <input type="hidden" id="relatorioDataFim">
            </div>
            <div class="md:col-span-2">
                <label class="block text-[11px] font-bold text-gray-500 uppercase tracking-wider mb-1.5">Filtrar Cliente Específico</label>
                <div class="relative">
                    <input type="text" id="relatorioClienteId" class="w-full pl-9 pr-3 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 transition-colors" placeholder="Digite o nome, e-mail ou documento do cliente...">
                    <i class="fas fa-search absolute left-3 top-2.5 text-gray-400 text-sm"></i>
                </div>
            </div>
        </div>
        
        <!-- Filtros Específicos (Dinâmicos) -->
        <div id="reports-filtros-especificos" class="grid grid-cols-1 md:grid-cols-4 gap-4 mt-4 pt-4 border-t border-gray-100"></div>
        
        <!-- Ações -->
        <div class="flex items-center justify-between mt-6 pt-4 border-t border-gray-100">
            <div class="flex items-center gap-2">
                <button id="btn-gerar-relatorio" class="px-5 py-2.5 bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white rounded-xl transition text-xs font-bold flex items-center gap-2 shadow-sm">
                    <i class="fas fa-play"></i>
                    <span>Gerar / Atualizar Relatório</span>
                </button>
                <button id="btn-limpar-filtros" class="px-4 py-2.5 border border-gray-300 text-gray-700 hover:bg-gray-50 rounded-xl transition text-xs font-medium flex items-center gap-1.5">
                    <i class="fas fa-rotate-left"></i>
                    <span>Resetar Filtros</span>
                </button>
            </div>
            <div id="reports-loading" class="hidden">
                 <div class="flex items-center text-blue-600 text-xs font-semibold">
                    <div class="animate-spin rounded-full h-4 w-4 border-2 border-blue-600 border-t-transparent mr-2"></div>
                    <span>Processando dados...</span>
                 </div>
            </div>
        </div>
    </div>

    <!-- Smart Insights (IA / Inteligência) -->
    <div id="reports-insights-wrapper" class="bg-gradient-to-r from-slate-900 via-blue-950 to-indigo-900 text-white rounded-2xl p-6 shadow-md relative overflow-hidden border border-blue-800">
        <div class="absolute right-0 top-0 bottom-0 w-1/3 bg-gradient-to-l from-blue-600/20 to-transparent pointer-events-none"></div>
        <div class="flex items-start gap-4 relative z-10">
            <div class="w-12 h-12 rounded-2xl bg-blue-500/20 border border-blue-400/30 flex items-center justify-center shrink-0 text-blue-400 shadow-inner">
                <i class="fas fa-brain text-xl"></i>
            </div>
            <div class="space-y-1">
                <div class="flex items-center gap-2">
                    <h3 class="text-sm font-bold tracking-tight text-white flex items-center gap-2">
                        Resumo Inteligente & Insights de Desempenho
                    </h3>
                    <span class="px-2 py-0.5 rounded-full bg-blue-500/20 border border-blue-400/30 text-blue-300 text-[10px] font-semibold uppercase">Analítico BI</span>
                </div>
                <p id="smart-insight-text" class="text-xs sm:text-sm text-blue-100/90 leading-relaxed pt-1">
                    Carregando análise estratégica do período...
                </p>
            </div>
        </div>
    </div>

    <!-- KPIs de Resumo -->
    <div class="space-y-3">
        <div class="flex items-center justify-between">
            <h3 class="text-base font-bold text-gray-900 flex items-center gap-2">
                <i class="fas fa-chart-pie text-blue-600"></i>
                <span>Indicadores Chave de Desempenho (KPIs)</span>
            </h3>
        </div>
        <div id="reports-kpis" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <!-- Skeleton Inicial -->
            <div class="bg-white rounded-2xl border border-gray-200 p-5 animate-pulse space-y-3">
                <div class="h-3 bg-gray-200 rounded w-1/2"></div>
                <div class="h-7 bg-gray-300 rounded w-3/4"></div>
            </div>
            <div class="bg-white rounded-2xl border border-gray-200 p-5 animate-pulse space-y-3">
                <div class="h-3 bg-gray-200 rounded w-1/2"></div>
                <div class="h-7 bg-gray-300 rounded w-3/4"></div>
            </div>
            <div class="bg-white rounded-2xl border border-gray-200 p-5 animate-pulse space-y-3">
                <div class="h-3 bg-gray-200 rounded w-1/2"></div>
                <div class="h-7 bg-gray-300 rounded w-3/4"></div>
            </div>
            <div class="bg-white rounded-2xl border border-gray-200 p-5 animate-pulse space-y-3">
                <div class="h-3 bg-gray-200 rounded w-1/2"></div>
                <div class="h-7 bg-gray-300 rounded w-3/4"></div>
            </div>
        </div>
    </div>

    <!-- Gráficos -->
    <div id="reports-charts-container" class="bg-white rounded-2xl border border-gray-200 p-6 shadow-sm">
        <div class="flex items-center justify-between mb-6">
            <div>
                <h3 class="text-base font-bold text-gray-900 flex items-center gap-2">
                    <i class="fas fa-chart-line text-blue-600"></i>
                    <span>Análise Visual e Evolução Temporal</span>
                </h3>
                <p class="text-xs text-gray-500 mt-0.5">Distribuição das métricas ao longo do período selecionado</p>
            </div>
            <span class="text-xs font-semibold px-2.5 py-1 rounded-xl bg-gray-100 text-gray-600 border border-gray-200">Gráfico Interativo</span>
        </div>
        <div id="reports-charts" class="grid grid-cols-1 md:grid-cols-2 gap-6 min-h-[300px]"></div>
    </div>

    <!-- Tabela de Dados Detalhados -->
    <div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-200 bg-gray-50 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h3 class="text-base font-bold text-gray-900 flex items-center gap-2">
                    <i class="fas fa-table text-blue-600"></i>
                    <span>Detalhamento dos Registros</span>
                </h3>
                <p class="text-xs text-gray-500">Listagem analítica completa com opções de busca e ordenação</p>
            </div>
            <div class="flex items-center gap-3">
                <div class="relative w-full sm:w-64">
                    <input type="text" id="report-table-search" onkeyup="filterReportTable(this.value)" class="w-full pl-8 pr-3 py-1.5 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-blue-500 focus:border-blue-500 bg-white" placeholder="Filtrar nesta tabela...">
                    <i class="fas fa-search absolute left-2.5 top-2 text-gray-400 text-xs"></i>
                </div>
                <span id="rowCount" class="text-xs font-semibold text-gray-600 bg-white px-3 py-1 rounded-xl border border-gray-200 shrink-0">0 registros</span>
            </div>
        </div>
        
        <div id="reports-table" class="overflow-x-auto min-h-[350px]">
             <div class="flex flex-col items-center justify-center h-[350px] text-gray-400">
                 <i class="fas fa-table text-5xl mb-3 opacity-20"></i>
                 <p class="text-sm">Carregando dados detalhados...</p>
             </div>
        </div>
    </div>
</div>

<!-- Estilos e Dependências -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link rel="stylesheet" type="text/css" href="https://npmcdn.com/flatpickr/dist/themes/airbnb.css">

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="https://npmcdn.com/flatpickr/dist/l10n/pt.js"></script>

<link href="https://cdn.jsdelivr.net/npm/tom-select@2.2.2/dist/css/tom-select.default.min.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/tom-select@2.2.2/dist/js/tom-select.complete.min.js"></script>

<style>
.ts-control { border-radius: 0.75rem; border-color: #d1d5db; padding: 0.5rem 0.75rem; font-size: 0.875rem; min-height: 38px; }
.ts-control.focus { border-color: #2563eb; box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.2); }
.ts-dropdown { border-radius: 0.75rem; font-size: 0.875rem; border: 1px solid #e5e7eb; box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1); }
.ts-dropdown .option { padding: 8px 12px; }
.ts-dropdown .active { background-color: #eff6ff; color: #1d4ed8; }

.no-scrollbar::-webkit-scrollbar { display: none; }
.no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }

@media print {
    header, #sidebar, #reports-filters, #report-type-tabs, .no-print {
        display: none !important;
    }
    #section-relatorios {
        padding: 0 !important;
        margin: 0 !important;
    }
    body {
        background: white !important;
    }
}
</style>

<script>
function filterReportTable(query) {
    const q = query.toLowerCase().trim();
    const rows = document.querySelectorAll('#reports-table tbody tr');
    let visible = 0;
    rows.forEach(tr => {
        const text = tr.textContent.toLowerCase();
        if (!q || text.includes(q)) {
            tr.style.display = '';
            visible++;
        } else {
            tr.style.display = 'none';
        }
    });
    const countSpan = document.getElementById('rowCount');
    if (countSpan) {
        countSpan.innerText = `${visible} registros`;
    }
}
</script>

<script src="js/reports.js?v=<?= time() ?>"></script>

<?php include __DIR__ . '/partials/admin_layout_end.php'; ?>
