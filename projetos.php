<?php
// projetos.php - Página independente de Gestão de Projetos
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/helpers/permission_restrictions.php';

session_start();
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit;
}

// Era 'projetos' — permissão que não existe em nenhum Tipo de Usuário (nem
// aparece na tela de Usuários > Tipos de Usuário), então SEMPRE redirecionava
// de volta pro dashboard pra qualquer usuário restrito. "Projetos" é o mesmo
// módulo de "Clientes" (é um submenu dele no sidebar).
if (!userHasPermission('clientes')) {
    header('Location: admin.php');
    exit;
}
if (userMustHideSubmenuItem('clientes_ocultar_projetos_standalone')) {
    header('Location: admin.php?section=clientes');
    exit;
}

$activeMenu = 'projetos';
$pageTitle = 'Projetos';
$isFullAdmin = !empty(getUserRestrictions()['full_admin']);

// Include Layout Start
include __DIR__ . '/partials/admin_layout_start.php';
?>

<!-- Conteúdo da Página -->
<div class="w-full">
    <header class="bg-white border-b border-gray-200 px-4 md:px-8 py-4">
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
            <div>
                <h1 class="text-xl md:text-2xl font-bold text-gray-900">Projetos</h1>
                <p class="text-xs md:text-sm text-gray-500 mt-0.5">Gerencie o ciclo de vida e andamento dos projetos</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <!-- Seletor de Modo de Visualização (Tabela vs Kanban) -->
                <div class="flex items-center bg-gray-100 p-1 rounded-lg border border-gray-200">
                    <button type="button" onclick="window.switchView('table')" id="btnViewTable" class="px-3 py-1.5 text-xs md:text-sm font-semibold rounded-md transition-all flex items-center gap-1.5 bg-white text-blue-600 shadow-sm">
                        <i class="fas fa-list"></i> Tabela
                    </button>
                    <button type="button" onclick="window.switchView('kanban')" id="btnViewKanban" class="px-3 py-1.5 text-xs md:text-sm font-medium rounded-md transition-all flex items-center gap-1.5 text-gray-600 hover:text-gray-900">
                        <i class="fas fa-columns"></i> Kanban
                    </button>
                </div>

                <?php if ($isFullAdmin): ?>
                <a href="relatorio_portfolio.php" class="px-3 py-2 bg-white border border-gray-200 text-gray-700 rounded-lg hover:border-indigo-500 hover:text-indigo-600 transition text-xs md:text-sm font-medium flex items-center gap-1.5">
                    <i class="fas fa-file-pdf"></i> Relatório / Portfólio
                </a>
                <button onclick="window.showModalNovoProjeto()" class="px-3 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition text-xs md:text-sm font-medium flex items-center shadow-lg shadow-blue-500/30">
                    <i class="fas fa-plus mr-1.5"></i>Novo Projeto
                </button>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <div class="p-4 md:p-8 space-y-6">
        <!-- Cards de Métricas -->
        <div class="grid grid-cols-1 md:grid-cols-4 gap-6">
            <div class="bg-white p-5 rounded-xl border border-gray-200 shadow-sm relative overflow-hidden group hover:border-blue-300 transition-colors">
                <div class="flex items-center justify-between mb-4">
                    <p class="text-sm font-semibold text-gray-500 uppercase tracking-wider">Total</p>
                    <span class="p-2 bg-blue-50 text-blue-600 rounded-lg group-hover:scale-110 transition-transform"><i class="fas fa-folder"></i></span>
                </div>
                <p class="text-3xl font-bold text-gray-900" id="statTotal">--</p>
                <div class="absolute bottom-0 left-0 w-full h-1 bg-blue-500 transform scale-x-0 group-hover:scale-x-100 transition-transform origin-left"></div>
            </div>
            
            <div class="bg-white p-5 rounded-xl border border-gray-200 shadow-sm relative overflow-hidden group hover:border-emerald-300 transition-colors">
                <div class="flex items-center justify-between mb-4">
                    <p class="text-sm font-semibold text-gray-500 uppercase tracking-wider">Projetos Ativos</p>
                    <span class="p-2 bg-emerald-50 text-emerald-600 rounded-lg group-hover:scale-110 transition-transform"><i class="fas fa-rocket"></i></span>
                </div>
                <div class="flex items-end gap-2">
                    <p class="text-3xl font-bold text-emerald-600" id="statOngoing">--</p>
                    <p class="text-xs text-gray-400 mb-1 font-medium">Em andamento / Planejado</p>
                </div>
                <div class="absolute bottom-0 left-0 w-full h-1 bg-emerald-500 transform scale-x-0 group-hover:scale-x-100 transition-transform origin-left"></div>
            </div>

            <div class="bg-white p-5 rounded-xl border border-gray-200 shadow-sm relative overflow-hidden group hover:border-red-300 transition-colors">
                <div class="flex items-center justify-between mb-4">
                    <p class="text-sm font-semibold text-gray-500 uppercase tracking-wider">Cancelados</p>
                    <span class="p-2 bg-red-50 text-red-600 rounded-lg group-hover:scale-110 transition-transform"><i class="fas fa-ban"></i></span>
                </div>
                <p class="text-3xl font-bold text-red-600" id="statCompleted">--</p>
                <div class="absolute bottom-0 left-0 w-full h-1 bg-red-500 transform scale-x-0 group-hover:scale-x-100 transition-transform origin-left"></div>
            </div>

            <div class="bg-white p-5 rounded-xl border border-gray-200 shadow-sm relative overflow-hidden group hover:border-purple-300 transition-colors">
                <div class="flex items-center justify-between mb-4">
                    <p class="text-sm font-semibold text-gray-500 uppercase tracking-wider">Recorrentes</p>
                    <span class="p-2 bg-purple-50 text-purple-600 rounded-lg group-hover:scale-110 transition-transform"><i class="fas fa-sync"></i></span>
                </div>
                <div class="flex items-end gap-2">
                    <p class="text-3xl font-bold text-purple-600" id="statRecurring">--</p>
                    <p class="text-xs text-gray-400 mb-1 font-medium">Assinatura Asaas</p>
                </div>
                <div class="absolute bottom-0 left-0 w-full h-1 bg-purple-500 transform scale-x-0 group-hover:scale-x-100 transition-transform origin-left"></div>
            </div>
        </div>

        <!-- Filtros e Busca -->
        <div class="bg-white rounded-xl border border-gray-200 p-5 shadow-sm">
            <div class="grid grid-cols-1 md:grid-cols-5 gap-4 items-end">
                <div class="md:col-span-1">
                    <label class="block text-xs font-semibold text-gray-500 uppercase mb-1">Buscar</label>
                    <div class="relative">
                        <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                        <input type="text" id="filterSearch" placeholder="Nome, domínio, plano..." 
                               class="w-full pl-10 pr-4 py-2 border border-gray-200 rounded-lg text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500 outline-none">
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-500 uppercase mb-1">Fase</label>
                    <select id="filterLifecycle" class="w-full px-4 py-2 border border-gray-200 rounded-lg text-sm focus:border-blue-500 outline-none bg-white">
                        <option value="">Todas</option>
                        <option value="IN_PROGRESS">Em andamento</option>
                        <option value="PENDING_APPROVAL">Em aprovação</option>
                        <option value="PLANNED">Planejado</option>
                        <option value="COMPLETED">Concluído</option>
                        <option value="ON_HOLD">Pausado</option>
                        <option value="CANCELED">Cancelado</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-500 uppercase mb-1">Recorrência</label>
                    <select id="filterRecurring" class="w-full px-4 py-2 border border-gray-200 rounded-lg text-sm focus:border-blue-500 outline-none bg-white">
                        <option value="">Todos</option>
                        <option value="YES">Recorrentes (Asaas)</option>
                        <option value="NO">Avulsos/Não Recorrentes</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-500 uppercase mb-1">Status</label>
                    <select id="filterStatus" class="w-full px-4 py-2 border border-gray-200 rounded-lg text-sm focus:border-blue-500 outline-none bg-white">
                        <option value="">Todos</option>
                        <option value="active">Ativo</option>
                        <option value="suspended">Suspenso</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-500 uppercase mb-1">Tipo</label>
                    <select id="filterType" class="w-full px-4 py-2 border border-gray-200 rounded-lg text-sm focus:border-blue-500 outline-none bg-white">
                        <option value="">Todos</option>
                        <option value="WEBSITE">Site / Sistema Web</option>
                        <option value="LANDING_PAGE">Landing Page</option>
                        <option value="ECOMMERCE">E-commerce</option>
                        <option value="SOCIAL_MEDIA">Social Media</option>
                        <option value="ADS_TRAFEGO">Tráfego Pago</option>
                        <option value="GRAFICO">Projeto Gráfico</option>
                        <option value="REVISTA">Revista</option>
                        <option value="OUTRO">Outro</option>
                    </select>
                </div>
            </div>
        </div>

        <!-- Tabela de Projetos -->
        <div id="viewTable" class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead class="bg-gray-50 border-b border-gray-200">
                        <tr>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Projeto</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Cliente</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Fase</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Financeiro</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Valor</th>
                            <th class="px-6 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Ações</th>
                        </tr>
                    </thead>
                    <tbody id="projectsTableBody" class="divide-y divide-gray-100">
                        <tr>
                            <td colspan="6" class="py-12 text-center text-gray-500">
                                <i class="fas fa-circle-notch fa-spin text-3xl mb-3 text-blue-500"></i>
                                <p>Carregando projetos...</p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <!-- Paginação simples -->
            <div class="px-6 py-4 border-t border-gray-200 flex items-center justify-between text-sm text-gray-500 bg-gray-50">
                <span id="showingText">Mostrando 0 projetos</span>
            </div>
        </div>

        <!-- Visualização Kanban -->
        <div id="viewKanban" class="hidden">
            <div class="flex gap-4 overflow-x-auto pb-6 items-start min-h-[580px] scrollbar-thin select-none" id="kanbanBoard">
                <div class="w-full py-16 text-center text-gray-500">
                    <i class="fas fa-circle-notch fa-spin text-3xl mb-3 text-blue-500"></i>
                    <p>Carregando quadro kanban...</p>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Footer/Scripts -->
<?php include __DIR__ . '/partials/admin_layout_end.php'; ?>

<!-- Estilos adicionais para o Kanban -->
<style>
    .kanban-column-body::-webkit-scrollbar {
        width: 6px;
    }
    .kanban-column-body::-webkit-scrollbar-thumb {
        background-color: rgba(203, 213, 225, 0.7);
        border-radius: 9999px;
    }
    .kanban-column-body::-webkit-scrollbar-track {
        background: transparent;
    }
    .kanban-drop-hover {
        background-color: rgba(239, 246, 255, 0.9) !important;
        border-color: #3b82f6 !important;
        box-shadow: inset 0 0 0 2px #3b82f6 !important;
    }
    .kanban-card.is-dragging {
        opacity: 0.35 !important;
        transform: scale(0.97) rotate(1deg) !important;
    }
</style>

<!-- Script Específico da Página -->
<script>
    (function() {
        let allProjects = [];
        let currentViewMode = localStorage.getItem('projetos_view_mode') || 'table';
        let draggedProjectId = null;

        const filterSearch = document.getElementById('filterSearch');
        const filterLifecycle = document.getElementById('filterLifecycle');
        const filterStatus = document.getElementById('filterStatus');
        const filterRecurring = document.getElementById('filterRecurring');
        const filterType = document.getElementById('filterType');

        if(filterSearch) filterSearch.addEventListener('input', applyFilters);
        if(filterLifecycle) filterLifecycle.addEventListener('change', applyFilters);
        if(filterStatus) filterStatus.addEventListener('change', applyFilters);
        if(filterRecurring) filterRecurring.addEventListener('change', applyFilters);
        if(filterType) filterType.addEventListener('change', applyFilters);

        // Tipos de projeto
        const PROJECT_TYPE_MAP = {
            WEBSITE: { label: 'Site / Sistema', icon: 'fa-globe', cls: 'bg-blue-100 text-blue-700' },
            LANDING_PAGE: { label: 'Landing Page', icon: 'fa-bullseye', cls: 'bg-indigo-100 text-indigo-700' },
            ECOMMERCE: { label: 'E-commerce', icon: 'fa-shopping-cart', cls: 'bg-emerald-100 text-emerald-700' },
            SOCIAL_MEDIA: { label: 'Social Media', icon: 'fa-share-alt', cls: 'bg-purple-100 text-purple-700' },
            ADS_TRAFEGO: { label: 'Tráfego Pago', icon: 'fa-chart-line', cls: 'bg-orange-100 text-orange-700' },
            REVISTA: { label: 'Revista', icon: 'fa-book-open', cls: 'bg-pink-100 text-pink-700' },
            GRAFICO: { label: 'Projeto Gráfico', icon: 'fa-palette', cls: 'bg-amber-100 text-amber-700' },
            OUTRO: { label: 'Outro', icon: 'fa-tag', cls: 'bg-gray-100 text-gray-700' }
        };

        const LIFECYCLE_MAP = {
            'PLANNED':          { label: 'Planejado',     cls: 'bg-slate-100 text-slate-700 border-slate-200' },
            'IN_PROGRESS':      { label: 'Em andamento',  cls: 'bg-blue-100 text-blue-700 border-blue-200' },
            'PENDING_APPROVAL': { label: 'Em aprovação',  cls: 'bg-purple-100 text-purple-700 border-purple-200' },
            'ON_HOLD':          { label: 'Pausado',       cls: 'bg-orange-100 text-orange-700 border-orange-200' },
            'COMPLETED':        { label: 'Concluído',     cls: 'bg-emerald-100 text-emerald-700 border-emerald-200' },
            'CANCELED':         { label: 'Cancelado',     cls: 'bg-red-100 text-red-700 border-red-200' },
        };

        const KANBAN_COLUMNS = [
            { 
                key: 'PLANNED', 
                label: 'Planejado', 
                dot: 'bg-slate-400', 
                icon: 'fa-clipboard-list', 
                iconColor: 'text-slate-500', 
                badge: 'bg-slate-100 text-slate-700 border border-slate-200' 
            },
            { 
                key: 'IN_PROGRESS', 
                label: 'Em andamento', 
                dot: 'bg-blue-500', 
                icon: 'fa-spinner fa-spin-slow', 
                iconColor: 'text-blue-500', 
                badge: 'bg-blue-100 text-blue-700 border border-blue-200' 
            },
            { 
                key: 'PENDING_APPROVAL', 
                label: 'Em aprovação', 
                dot: 'bg-purple-500', 
                icon: 'fa-clock', 
                iconColor: 'text-purple-500', 
                badge: 'bg-purple-100 text-purple-700 border border-purple-200' 
            },
            { 
                key: 'ON_HOLD', 
                label: 'Pausado', 
                dot: 'bg-amber-500', 
                icon: 'fa-pause-circle', 
                iconColor: 'text-amber-500', 
                badge: 'bg-amber-100 text-amber-700 border border-amber-200' 
            },
            { 
                key: 'COMPLETED', 
                label: 'Concluído', 
                dot: 'bg-emerald-500', 
                icon: 'fa-check-circle', 
                iconColor: 'text-emerald-500', 
                badge: 'bg-emerald-100 text-emerald-700 border border-emerald-200' 
            },
            { 
                key: 'CANCELED', 
                label: 'Cancelado', 
                dot: 'bg-rose-500', 
                icon: 'fa-ban', 
                iconColor: 'text-rose-500', 
                badge: 'bg-rose-100 text-rose-700 border border-rose-200' 
            }
        ];

        // Alternar visualização (Tabela <-> Kanban)
        window.switchView = function(mode) {
            currentViewMode = mode;
            localStorage.setItem('projetos_view_mode', mode);
            updateViewUI();
        };

        function updateViewUI() {
            const btnTable = document.getElementById('btnViewTable');
            const btnKanban = document.getElementById('btnViewKanban');
            const viewTable = document.getElementById('viewTable');
            const viewKanban = document.getElementById('viewKanban');

            if (currentViewMode === 'kanban') {
                if (btnTable) btnTable.className = 'px-3 py-1.5 text-xs md:text-sm font-medium rounded-md transition-all flex items-center gap-1.5 text-gray-600 hover:text-gray-900';
                if (btnKanban) btnKanban.className = 'px-3 py-1.5 text-xs md:text-sm font-semibold rounded-md transition-all flex items-center gap-1.5 bg-white text-blue-600 shadow-sm';
                if (viewTable) viewTable.classList.add('hidden');
                if (viewKanban) viewKanban.classList.remove('hidden');
            } else {
                if (btnTable) btnTable.className = 'px-3 py-1.5 text-xs md:text-sm font-semibold rounded-md transition-all flex items-center gap-1.5 bg-white text-blue-600 shadow-sm';
                if (btnKanban) btnKanban.className = 'px-3 py-1.5 text-xs md:text-sm font-medium rounded-md transition-all flex items-center gap-1.5 text-gray-600 hover:text-gray-900';
                if (viewTable) viewTable.classList.remove('hidden');
                if (viewKanban) viewKanban.classList.add('hidden');
            }
        }

        // Inicializar
        updateViewUI();
        loadProjects();

        async function loadProjects() {
            try {
                const response = await fetch('api_projects.php?action=list_all');
                const data = await response.json();

                if (data.success) {
                    allProjects = data.projects;
                    updateStats(allProjects);
                    applyFilters();
                } else {
                    console.error('Erro API:', data);
                    Swal.fire('Erro', 'Falha ao carregar projetos: ' + (data.message || 'Erro desconhecido'), 'error');
                }
            } catch (error) {
                console.error(error);
                Swal.fire('Erro', 'Erro de conexão.', 'error');
            }
        }

        function getBillingCycleLabel(cycle) {
            if (!cycle) return '/mês';
            const c = String(cycle).toUpperCase().trim();
            if (c === 'YEARLY' || c === 'ANNUAL') return '/ano';
            if (c === 'SEMIANNUALLY' || c === 'SEMIANNUAL') return '/semestre';
            if (c === 'QUARTERLY') return '/trimestre';
            if (c === 'BIWEEKLY') return '/quinzena';
            if (c === 'WEEKLY') return '/semana';
            return '/mês';
        }

        function updateStats(projects) {
            const statTotal = document.getElementById('statTotal');
            if(statTotal) {
                statTotal.innerText = projects.length;
                
                const canceledCount = projects.filter(p =>
                    (p.lifecycle_status || '').toUpperCase() === 'CANCELED'
                ).length;

                const activeCount = projects.filter(p => {
                    const s = (p.lifecycle_status || '').toUpperCase();
                    return s !== 'CANCELED' && s !== 'COMPLETED';
                }).length;

                const recurringCount = projects.filter(p => {
                    const planVal = parseFloat(p.monthly_value || p.plan_price || 0);
                    const hasPlan = Boolean((p.plan_name || '').trim()) || planVal > 0;
                    return hasPlan && p.status === 'active';
                }).length;

                document.getElementById('statOngoing').innerText = activeCount;
                document.getElementById('statCompleted').innerText = canceledCount;
                if(document.getElementById('statRecurring')) {
                    document.getElementById('statRecurring').innerText = recurringCount;
                }
            }
        }

        function applyFilters() {
            const search = (document.getElementById('filterSearch').value || '').toLowerCase();
            const lifecycle = (document.getElementById('filterLifecycle').value || '').toUpperCase();
            const status = document.getElementById('filterStatus').value;
            const recurring = document.getElementById('filterRecurring').value;
            const type = document.getElementById('filterType') ? document.getElementById('filterType').value : '';

            const filtered = allProjects.filter(p => {
                const pName = (p.name || '').toLowerCase();
                const pDomain = (p.domain || '').toLowerCase();
                const pClient = (p.client_name || '').toLowerCase();
                const pPlan = (p.plan_name || '').toLowerCase();

                const matchesSearch = pName.includes(search) || pDomain.includes(search) || pClient.includes(search) || pPlan.includes(search);

                const pLifecycle = (p.lifecycle_status || 'PLANNED').toUpperCase();
                let matchesLifecycle = true;
                if (lifecycle) matchesLifecycle = pLifecycle === lifecycle;

                const matchesStatus = status ? p.status === status : true;

                let matchesRecurring = true;
                const planVal = parseFloat(p.monthly_value || p.plan_price || 0);
                const isRec = Boolean((p.plan_name || '').trim()) || planVal > 0;
                if (recurring === 'YES') matchesRecurring = isRec;
                if (recurring === 'NO') matchesRecurring = !isRec;

                const matchesType = type ? (p.project_type || 'WEBSITE') === type : true;

                return matchesSearch && matchesLifecycle && matchesStatus && matchesRecurring && matchesType;
            });

            renderTable(filtered);
            renderKanban(filtered);
        }

        function formatDate(dateStr) {
            if(!dateStr) return '';
            const parts = dateStr.split(' ')[0].split('-');
            if(parts.length !== 3) return dateStr;
            return `${parts[2]}/${parts[1]}/${parts[0]}`;
        }

        function formatCurrency(val) {
            return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(parseFloat(val) || 0);
        }

        function escapeHtml(str) {
            if (!str) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function escapeJs(str) {
            if (!str) return '';
            return String(str).replace(/\\/g, '\\\\').replace(/'/g, "\\'").replace(/"/g, '&quot;');
        }

        function renderTable(projects) {
            const tbody = document.getElementById('projectsTableBody');
            if(!tbody) return;

            document.getElementById('showingText').innerText = `Mostrando ${projects.length} projetos`;

            if (projects.length === 0) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="6" class="py-12 text-center text-gray-500">
                            <i class="fas fa-folder-open text-4xl mb-3 text-gray-300"></i>
                            <p>Nenhum projeto encontrado.</p>
                        </td>
                    </tr>
                `;
                return;
            }

            tbody.innerHTML = projects.map(p => {
                const typeInfo = PROJECT_TYPE_MAP[p.project_type] || PROJECT_TYPE_MAP.WEBSITE;
                const isWeb = ['WEBSITE', 'LANDING_PAGE', 'ECOMMERCE'].includes(p.project_type || 'WEBSITE');

                const devVal = parseFloat(p.development_value || 0);
                const devPaid = parseFloat(p.paid_amount || 0);
                const planVal = parseFloat(p.monthly_value || p.plan_price || 0);
                const planName = (p.plan_name || '').trim();
                const hasRec = Boolean(planName || planVal > 0);
                const hasDev = Boolean(devVal > 0 || devPaid > 0);
                const cycle = getBillingCycleLabel(p.billing_cycle);

                let valorHtml = '';
                if (hasDev && hasRec) {
                    valorHtml = `
                        <div class="flex items-center gap-1.5">
                            <span class="text-[10px] font-bold text-gray-400 uppercase tracking-wider">Projeto:</span>
                            <span class="text-sm font-bold text-gray-900">${formatCurrency(devVal)}</span>
                        </div>
                        <div class="flex items-center gap-1.5 mt-1">
                            <span class="inline-flex items-center gap-1 text-[11px] font-bold text-purple-700 bg-purple-50 px-2 py-0.5 rounded-md border border-purple-100">
                                <i class="fas fa-sync-alt text-[9px]"></i> ${escapeHtml(planName || 'Recorrência')}: ${formatCurrency(planVal)}<span class="text-[10px] text-purple-500 font-semibold">${cycle}</span>
                            </span>
                        </div>
                    `;
                } else if (hasDev) {
                    valorHtml = `
                        <div class="flex items-center gap-1.5">
                            <span class="text-[10px] font-bold text-gray-400 uppercase tracking-wider">Projeto:</span>
                            <span class="text-sm font-bold text-gray-900">${formatCurrency(devVal)}</span>
                        </div>
                        <div class="text-[10px] text-gray-400 font-medium mt-0.5">Avulso / Sem recorrência</div>
                    `;
                } else if (hasRec) {
                    valorHtml = `
                        <div class="flex items-center gap-1.5">
                            <span class="text-[10px] font-bold text-purple-600 uppercase tracking-wider flex items-center gap-1"><i class="fas fa-sync-alt text-[9px]"></i>Recorrência:</span>
                            <span class="text-sm font-bold text-purple-900">${formatCurrency(planVal)}<span class="text-[10px] font-semibold text-purple-600">${cycle}</span></span>
                        </div>
                        <div class="text-xs text-gray-500 mt-0.5 font-medium">${escapeHtml(planName || 'Plano Recorrente')}</div>
                    `;
                } else {
                    valorHtml = `<span class="text-xs text-gray-400 italic">A definir</span>`;
                }

                const dueInfo = p.next_billing_date 
                    ? `<div class="text-[10px] text-purple-600 font-semibold mt-1 flex items-center gap-1" title="Próxima fatura"><i class="fas fa-sync-alt text-[9px]"></i>Vence: ${formatDate(p.next_billing_date)}</div>`
                    : (p.next_one_time_due 
                        ? `<div class="text-[10px] text-amber-600 font-semibold mt-1 flex items-center gap-1" title="Próximo vencimento avulso"><i class="far fa-calendar-alt text-[9px]"></i>Vence: ${formatDate(p.next_one_time_due)}</div>`
                        : '');

                return `
                <tr onclick="window.location.href='project_admin.php?id=${p.id}'" class="cursor-pointer hover:bg-blue-50 transition duration-150 group border-b border-gray-100 last:border-0 relative">
                    <td class="px-6 py-4">
                        <div class="flex items-center">
                            <div class="w-10 h-10 rounded-lg bg-blue-50 flex items-center justify-center text-blue-600 mr-3 shrink-0">
                                <i class="fas ${typeInfo.icon}"></i>
                            </div>
                            <div>
                                <div class="flex items-center gap-2 flex-wrap">
                                    <span class="font-medium text-gray-900">${escapeHtml(p.name)}</span>
                                    <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-medium ${typeInfo.cls}">${typeInfo.label}</span>
                                    ${hasRec
                                        ? `<span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-bold bg-purple-100 text-purple-800 border border-purple-200" title="Assinatura/Plano Recorrente: ${escapeHtml(planName || 'Ativo')}"><i class="fas fa-sync-alt text-[8px]"></i>RECORRENTE</span>`
                                        : ''}
                                </div>
                                <div class="text-xs text-gray-500">
                                    ${isWeb ? (p.domain ? `<a href="https://${escapeHtml(p.domain)}" target="_blank" class="hover:text-blue-600" onclick="event.stopPropagation()">${escapeHtml(p.domain)} <i class="fas fa-external-link-alt text-[10px]"></i></a>` : 'Sem domínio') : ''}
                                </div>
                            </div>
                        </div>
                    </td>
                    <td class="px-6 py-4">
                        <div class="text-sm font-medium text-gray-700">${escapeHtml(p.client_name || 'Desconhecido')}</div>
                    </td>
                    <td class="px-6 py-4">
                        ${renderLifecycleBadge(p.lifecycle_status)}
                    </td>
                    <td class="px-6 py-4">
                        ${renderStatusBadge(p.status)}
                    </td>
                    <td class="px-6 py-4">
                        ${valorHtml}
                        ${dueInfo}
                    </td>
                    <td class="px-6 py-4 text-right relative z-10" onclick="event.stopPropagation()">
                        <div class="flex items-center justify-end gap-2 opacity-0 group-hover:opacity-100 transition duration-200">
                            <button onclick="window.transferProject(${p.id}, '${escapeJs(p.name)}')" class="p-2 text-amber-600 hover:bg-amber-100 rounded-lg" title="Transferir Cliente">
                                <i class="fas fa-exchange-alt text-sm"></i>
                            </button>
                            <a href="project_admin.php?id=${p.id}" class="p-2 text-blue-600 hover:bg-blue-100 rounded-lg" title="Gerenciar Projeto">
                                <i class="fas fa-cog text-sm"></i>
                            </a>
                            <button onclick="window.deleteProject(${p.id}, '${escapeJs(p.name)}')" class="p-2 text-red-500 hover:bg-red-100 rounded-lg" title="Excluir Projeto">
                                <i class="fas fa-trash text-sm"></i>
                            </button>
                        </div>
                    </td>
                </tr>
            `;
            }).join('');
        }

        // Renderização do Quadro Kanban
        function renderKanban(projects) {
            const board = document.getElementById('kanbanBoard');
            if (!board) return;

            // Agrupar projetos por fase
            const grouped = {};
            KANBAN_COLUMNS.forEach(col => {
                grouped[col.key] = [];
            });

            projects.forEach(p => {
                let key = (p.lifecycle_status || 'PLANNED').toUpperCase();
                if (!grouped[key]) key = 'PLANNED';
                grouped[key].push(p);
            });

            board.innerHTML = KANBAN_COLUMNS.map(col => {
                const list = grouped[col.key] || [];
                const subDev = list.reduce((acc, curr) => acc + (parseFloat(curr.development_value) || 0), 0);
                const subRec = list.reduce((acc, curr) => acc + (parseFloat(curr.monthly_value || curr.plan_price) || 0), 0);

                let subtotalText = formatCurrency(subDev);
                if (subDev > 0 && subRec > 0) {
                    subtotalText = `${formatCurrency(subDev)} <span class="text-[10px] text-purple-600 font-semibold">(+ ${formatCurrency(subRec)}/mês)</span>`;
                } else if (subRec > 0) {
                    subtotalText = `<span class="text-purple-700">${formatCurrency(subRec)}/mês</span>`;
                }

                let cardsHtml = '';
                if (list.length === 0) {
                    cardsHtml = `
                        <div class="h-32 flex flex-col items-center justify-center border-2 border-dashed border-gray-200 rounded-xl text-gray-400 text-xs text-center p-3">
                            <i class="fas fa-inbox text-2xl mb-1 text-gray-300"></i>
                            <span>Nenhum projeto</span>
                            <span class="text-[10px] text-gray-400 mt-0.5">Arraste para cá</span>
                        </div>
                    `;
                } else {
                    cardsHtml = list.map(p => {
                        const typeInfo = PROJECT_TYPE_MAP[p.project_type] || PROJECT_TYPE_MAP.WEBSITE;
                        const isWeb = (p.project_type || 'WEBSITE') === 'WEBSITE';

                        const devVal = parseFloat(p.development_value || 0);
                        const devPaid = parseFloat(p.paid_amount || 0);
                        const planVal = parseFloat(p.monthly_value || p.plan_price || 0);
                        const planName = (p.plan_name || '').trim();
                        const hasRec = Boolean(planName || planVal > 0);
                        const hasDev = Boolean(devVal > 0 || devPaid > 0);
                        const cycle = getBillingCycleLabel(p.billing_cycle);

                        const nextDueBadge = p.next_billing_date 
                            ? `<span class="text-[10px] text-purple-600 font-bold block" title="Próxima fatura"><i class="fas fa-sync-alt mr-0.5"></i>${formatDate(p.next_billing_date)}</span>`
                            : (p.next_one_time_due 
                                ? `<span class="text-[10px] text-amber-600 font-bold block" title="Próximo vencimento"><i class="far fa-calendar-alt mr-0.5"></i>${formatDate(p.next_one_time_due)}</span>`
                                : '');

                        let kanbanFinanceHtml = '';
                        if (hasDev && hasRec) {
                            kanbanFinanceHtml = `
                                <div class="pt-2 border-t border-gray-100 space-y-1.5 text-xs mt-2">
                                    <div class="flex items-center justify-between">
                                        <span class="text-[10px] font-bold text-gray-400 uppercase tracking-wider">Projeto:</span>
                                        <span class="font-bold text-gray-900">${formatCurrency(devVal)}</span>
                                    </div>
                                    <div class="flex items-center justify-between bg-purple-50/80 px-2 py-1 rounded-lg border border-purple-100">
                                        <span class="text-[10px] font-bold text-purple-700 truncate pr-1" title="${escapeHtml(planName || 'Recorrência')}"><i class="fas fa-sync-alt text-[9px] mr-1"></i>${escapeHtml(planName || 'Recorrência')}</span>
                                        <span class="text-xs font-black text-purple-900 shrink-0">${formatCurrency(planVal)}<span class="text-[9px] font-semibold text-purple-600">${cycle}</span></span>
                                    </div>
                                    ${nextDueBadge ? `<div class="text-right pt-0.5">${nextDueBadge}</div>` : ''}
                                </div>
                            `;
                        } else if (hasDev) {
                            kanbanFinanceHtml = `
                                <div class="pt-2 border-t border-gray-100 flex items-center justify-between text-xs mt-2">
                                    <div>
                                        <span class="text-[10px] text-gray-400 uppercase font-bold block">Valor do Projeto</span>
                                        <span class="font-bold text-gray-900 text-sm">${formatCurrency(devVal)}</span>
                                    </div>
                                    <div class="text-right">
                                        ${nextDueBadge}
                                    </div>
                                </div>
                            `;
                        } else if (hasRec) {
                            kanbanFinanceHtml = `
                                <div class="pt-2 border-t border-gray-100 flex items-center justify-between text-xs mt-2">
                                    <div>
                                        <span class="font-bold text-purple-900 text-sm">${formatCurrency(planVal)}<span class="text-[10px] font-semibold text-purple-600">${cycle}</span></span>
                                        <span class="text-[10px] text-purple-700 font-semibold block truncate max-w-[130px]" title="${escapeHtml(planName || 'Recorrente')}"><i class="fas fa-sync-alt text-[9px] mr-0.5"></i>${escapeHtml(planName || 'Recorrente')}</span>
                                    </div>
                                    <div class="text-right">
                                        ${nextDueBadge}
                                    </div>
                                </div>
                            `;
                        } else {
                            kanbanFinanceHtml = `
                                <div class="pt-2 border-t border-gray-100 flex items-center justify-between text-xs mt-2">
                                    <span class="text-xs text-gray-400 italic">A definir</span>
                                    <div class="text-right">
                                        ${nextDueBadge}
                                    </div>
                                </div>
                            `;
                        }

                        return `
                            <div draggable="true"
                                 data-id="${p.id}"
                                 ondragstart="window.handleKanbanDragStart(event, ${p.id})"
                                 ondragend="window.handleKanbanDragEnd(event)"
                                 onclick="window.location.href='project_admin.php?id=${p.id}'"
                                 class="kanban-card bg-white rounded-xl p-3.5 border border-gray-200 shadow-sm hover:shadow-md hover:border-blue-400 transition-all cursor-grab active:cursor-grabbing group relative">
                                
                                <!-- Top Tags -->
                                <div class="flex items-center justify-between gap-1 mb-2">
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-semibold ${typeInfo.cls}">
                                        <i class="fas ${typeInfo.icon}"></i> ${typeInfo.label}
                                    </span>
                                    <div class="flex items-center gap-1">
                                        ${hasRec ? '<span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold bg-purple-100 text-purple-800 border border-purple-200" title="Assinatura Recorrente"><i class="fas fa-sync-alt mr-1"></i>REC</span>' : ''}
                                        ${renderStatusBadge(p.status)}
                                    </div>
                                </div>

                                <!-- Nome do Projeto -->
                                <h4 class="text-sm font-bold text-gray-900 group-hover:text-blue-600 transition-colors line-clamp-2 mb-1.5 leading-snug">
                                    ${escapeHtml(p.name)}
                                </h4>

                                <!-- Cliente -->
                                <div class="text-xs text-gray-600 flex items-center gap-1.5 mb-1.5 truncate" title="${escapeHtml(p.client_name || 'Desconhecido')}">
                                    <i class="far fa-user text-gray-400 text-[11px] shrink-0"></i>
                                    <span class="truncate font-medium">${escapeHtml(p.client_name || 'Desconhecido')}</span>
                                </div>

                                <!-- Domínio (se houver) -->
                                ${isWeb && p.domain ? `
                                <div class="text-xs text-gray-500 mb-2 truncate">
                                    <a href="https://${escapeHtml(p.domain)}" target="_blank" onclick="event.stopPropagation()" class="text-blue-500 hover:text-blue-700 hover:underline inline-flex items-center gap-1 max-w-full truncate">
                                        <i class="fas fa-globe text-[10px] shrink-0"></i>
                                        <span class="truncate">${escapeHtml(p.domain)}</span>
                                        <i class="fas fa-external-link-alt text-[9px] shrink-0"></i>
                                    </a>
                                </div>` : ''}

                                <!-- Informações Financeiras e Vencimento -->
                                ${kanbanFinanceHtml}

                                <!-- Ações rápidas e indicador de arrasto -->
                                <div class="mt-2.5 pt-2 border-t border-gray-100 flex items-center justify-between text-gray-400 text-xs">
                                    <span class="text-[10px] text-gray-400 flex items-center gap-1 group-hover:text-blue-500 transition-colors">
                                        <i class="fas fa-grip-vertical text-gray-300 group-hover:text-blue-400"></i> Arraste p/ mover
                                    </span>
                                    <div class="flex items-center gap-1" onclick="event.stopPropagation()">
                                        <button onclick="window.transferProject(${p.id}, '${escapeJs(p.name)}')" class="p-1.5 text-gray-400 hover:text-amber-600 hover:bg-amber-50 rounded" title="Transferir Cliente">
                                            <i class="fas fa-exchange-alt"></i>
                                        </button>
                                        <a href="project_admin.php?id=${p.id}" class="p-1.5 text-gray-400 hover:text-blue-600 hover:bg-blue-50 rounded" title="Gerenciar Projeto">
                                            <i class="fas fa-cog"></i>
                                        </a>
                                        <button onclick="window.deleteProject(${p.id}, '${escapeJs(p.name)}')" class="p-1.5 text-gray-400 hover:text-red-500 hover:bg-red-50 rounded" title="Excluir">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        `;
                    }).join('');
                }

                return `
                    <div class="w-80 flex-shrink-0 flex flex-col bg-gray-50/80 border border-gray-200 rounded-2xl max-h-[calc(100vh-220px)] shadow-sm">
                        <!-- Cabeçalho da Coluna -->
                        <div class="p-3.5 border-b border-gray-200/80 bg-white rounded-t-2xl sticky top-0 z-10">
                            <div class="flex items-center justify-between">
                                <h3 class="font-bold text-sm text-gray-800 flex items-center gap-2">
                                    <span class="w-2.5 h-2.5 rounded-full ${col.dot}"></span>
                                    <i class="fas ${col.icon} ${col.iconColor} text-xs"></i>
                                    <span>${col.label}</span>
                                </h3>
                                <span class="px-2 py-0.5 rounded-full text-xs font-semibold ${col.badge}">
                                    ${list.length}
                                </span>
                            </div>
                            <div class="mt-1 flex items-center justify-between text-[11px] text-gray-500">
                                <span>Subtotal:</span>
                                <span class="font-medium text-gray-700">${subtotalText}</span>
                            </div>
                        </div>

                        <!-- Área de Drop -->
                        <div class="p-3 flex-1 overflow-y-auto space-y-3 kanban-column-body min-h-[220px] transition-all duration-150 rounded-b-2xl"
                             data-lifecycle="${col.key}"
                             ondrop="window.handleKanbanDrop(event, '${col.key}')"
                             ondragover="window.handleKanbanDragOver(event)"
                             ondragleave="window.handleKanbanDragLeave(event)">
                            ${cardsHtml}
                        </div>
                    </div>
                `;
            }).join('');
        }

        // Drag and Drop Handlers
        window.handleKanbanDragStart = function(e, projectId) {
            draggedProjectId = projectId;
            e.dataTransfer.setData('text/plain', String(projectId));
            e.dataTransfer.effectAllowed = 'move';
            e.currentTarget.classList.add('is-dragging');
        };

        window.handleKanbanDragEnd = function(e) {
            draggedProjectId = null;
            e.currentTarget.classList.remove('is-dragging');
            document.querySelectorAll('.kanban-column-body').forEach(col => {
                col.classList.remove('kanban-drop-hover');
            });
        };

        window.handleKanbanDragOver = function(e) {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            const col = e.currentTarget;
            if (!col.classList.contains('kanban-drop-hover')) {
                col.classList.add('kanban-drop-hover');
            }
        };

        window.handleKanbanDragLeave = function(e) {
            const col = e.currentTarget;
            if (!col.contains(e.relatedTarget)) {
                col.classList.remove('kanban-drop-hover');
            }
        };

        window.handleKanbanDrop = async function(e, newStatus) {
            e.preventDefault();
            const col = e.currentTarget;
            col.classList.remove('kanban-drop-hover');

            const projectId = draggedProjectId || e.dataTransfer.getData('text/plain');
            if (!projectId) return;

            const proj = allProjects.find(p => String(p.id) === String(projectId));
            if (!proj) return;

            const currentStatus = (proj.lifecycle_status || 'PLANNED').toUpperCase();
            if (currentStatus === newStatus) return;

            const oldStatus = proj.lifecycle_status;
            
            // Atualização otimista na interface
            proj.lifecycle_status = newStatus;
            updateStats(allProjects);
            applyFilters();

            try {
                const response = await fetch('api_projects.php?action=update', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        id: proj.id,
                        lifecycle_status: newStatus
                    })
                });
                const data = await response.json();

                if (data.success) {
                    const Toast = Swal.mixin({
                        toast: true,
                        position: 'top-end',
                        showConfirmButton: false,
                        timer: 2200,
                        timerProgressBar: true
                    });
                    Toast.fire({
                        icon: 'success',
                        title: `Fase alterada para "${LIFECYCLE_MAP[newStatus]?.label || newStatus}"`
                    });
                } else {
                    // Reverte se a API retornar erro
                    proj.lifecycle_status = oldStatus;
                    updateStats(allProjects);
                    applyFilters();
                    Swal.fire('Erro', data.message || 'Falha ao atualizar fase do projeto.', 'error');
                }
            } catch (err) {
                console.error(err);
                proj.lifecycle_status = oldStatus;
                updateStats(allProjects);
                applyFilters();
                Swal.fire('Erro', 'Erro de conexão ao atualizar fase.', 'error');
            }
        };

        function renderLifecycleBadge(lifecycle) {
            const key = (lifecycle || '').toUpperCase();
            const info = LIFECYCLE_MAP[key] || { label: lifecycle || 'Planejado', cls: 'bg-gray-100 text-gray-700 border-gray-200' };
            return `<span class="px-2 py-1 rounded-full text-xs font-medium border ${info.cls}">${info.label}</span>`;
        }

        function renderStatusBadge(status) {
            const styles = {
                'active': 'text-emerald-600',
                'pending': 'text-yellow-600',
                'suspended': 'text-red-600',
                'completed': 'text-blue-600',
                'cancelled': 'text-gray-600'
            };
            const labels = {
                'active': 'Ativo',
                'pending': 'Pendente',
                'suspended': 'Suspenso',
                'completed': 'Pago',
                'cancelled': 'Cancelado'
            };
            const s = status || 'pending';
            return `<span class="text-xs font-medium ${styles[s] || styles['pending']}">
                <i class="fas fa-circle text-[8px] mr-1"></i> ${labels[s] || s}
            </span>`;
        }

        window.showModalNovoProjeto = function() {
            Swal.fire('Novo Projeto', 'Para criar um projeto, vá até a ficha do cliente > Aba Projetos > Novo Projeto.', 'info');
        };

        window.deleteProject = async function(id, name) {
            const { value: confirm } = await Swal.fire({
                title: 'Excluir Projeto',
                text: `Deseja realmente excluir o projeto "${name}"? Esta ação não pode ser desfeita se não houver cobranças.`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Sim, excluir',
                cancelButtonText: 'Cancelar'
            });

            if (confirm) {
                try {
                    const response = await fetch('api_projects.php?action=delete', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ id: id })
                    });
                    const data = await response.json();

                    if (data.success) {
                        Swal.fire('Excluído!', 'O projeto foi excluído com sucesso.', 'success');
                        loadProjects();
                    } else {
                        Swal.fire('Erro', data.message || 'Falha ao excluir.', 'error');
                    }
                } catch (error) {
                    console.error(error);
                    Swal.fire('Erro', 'Falha na conexão.', 'error');
                }
            }
        };

        window.transferProject = async function(id, name) {
            Swal.fire({
                title: 'Carregando clientes...',
                allowOutsideClick: false,
                didOpen: () => { Swal.showLoading(); }
            });

            try {
                const response = await fetch('api_clientes.php?action=list');
                const data = await response.json();
                Swal.close();

                if (!data.success) throw new Exception(data.message);

                const clients = data.clients || [];
                const clientOptions = {};
                clients.forEach(c => {
                    clientOptions[c.id] = c.name;
                });

                const { value: targetClientId } = await Swal.fire({
                    title: 'Transferir Projeto',
                    text: `Selecione o novo cliente para o projeto "${name}":`,
                    input: 'select',
                    inputOptions: clientOptions,
                    inputPlaceholder: 'Selecione um cliente',
                    showCancelButton: true,
                    confirmButtonText: 'Transferir',
                    cancelButtonText: 'Cancelar',
                    inputValidator: (value) => {
                        if (!value) return 'Você precisa selecionar um cliente!';
                    }
                });

                if (targetClientId) {
                    const sendTransfer = async (forceWithCharges = false) => {
                        const result = await fetch('api_projects.php?action=transfer', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({
                                id: id,
                                target_client_id: targetClientId,
                                force_with_charges: forceWithCharges
                            })
                        });
                        return result.json();
                    };

                    let resData = await sendTransfer(false);

                    if (!resData.success && resData.requires_confirmation) {
                        const confirmRes = await Swal.fire({
                            title: 'Projeto possui cobranças',
                            text: resData.message,
                            icon: 'warning',
                            showCancelButton: true,
                            confirmButtonColor: '#d97706',
                            confirmButtonText: 'Sim, transferir tudo',
                            cancelButtonText: 'Cancelar'
                        });
                        if (!confirmRes.isConfirmed) return;
                        resData = await sendTransfer(true);
                    }

                    if (resData.success) {
                        Swal.fire('Transferido!', 'Projeto transferido com sucesso.', 'success');
                        loadProjects();
                    } else {
                        Swal.fire('Erro', resData.message || 'Falha ao transferir.', 'error');
                    }
                }
            } catch (error) {
                console.error(error);
                Swal.fire('Erro', 'Falha ao carregar clientes ou transferir.', 'error');
            }
        };
    })();
</script>
