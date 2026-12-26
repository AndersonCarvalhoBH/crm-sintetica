<?php
// tarefas.php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';

session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$activeMenu = 'tarefas';
$pageTitle = 'Gestão de Tarefas';

include __DIR__ . '/partials/admin_layout_start.php';
?>

<div class="p-4 md:p-6 space-y-4 md:space-y-6">
    <!-- Header e Ações -->
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div>
            <h1 class="text-xl md:text-2xl font-bold text-gray-900">Gestão de Tarefas</h1>
            <p class="text-xs md:text-sm text-gray-600 mt-0.5">Gerencie chamados, bugs e tarefas do projeto</p>
        </div>
        <div class="flex items-center gap-2 flex-wrap shrink-0">
            <div class="flex items-center gap-1 bg-white p-1 rounded-xl border border-gray-200 shadow-xs">
                <button onclick="setViewMode('list')" id="btnViewList" class="px-3 py-1.5 text-xs md:text-sm font-semibold rounded-lg transition-colors text-blue-600 bg-blue-50">
                    <i class="fas fa-list mr-1.5"></i>Lista
                </button>
                <button onclick="setViewMode('kanban')" id="btnViewKanban" class="px-3 py-1.5 text-xs md:text-sm font-semibold rounded-lg transition-colors text-gray-600 hover:bg-gray-50">
                    <i class="fas fa-columns mr-1.5"></i>Kanban
                </button>
            </div>
            <button onclick="openKanbanColumnsModal()" class="px-3 py-2 bg-white border border-gray-200 text-gray-700 hover:text-blue-600 hover:bg-gray-50 rounded-xl text-xs md:text-sm font-medium shadow-xs transition flex items-center justify-center" title="Gerenciar colunas do Kanban">
                <i class="fas fa-sliders-h mr-1.5 text-gray-400"></i>Colunas
            </button>
            <button onclick="openRunrunCreateModal()" class="px-4 py-2 bg-blue-600 text-white rounded-xl hover:bg-blue-700 font-semibold text-xs md:text-sm shadow-sm transition-all hover:shadow-md flex items-center justify-center">
                <i class="fas fa-plus mr-1.5"></i>Nova Tarefa
            </button>
        </div>
    </div>

    <!-- Stats Cards -->
    <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
        <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm cursor-pointer hover:bg-orange-50 transition group" onclick="setQuickFilter('not_started')">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-sm font-medium text-gray-500">Pendentes</p>
                    <p class="text-2xl font-bold text-gray-900" id="statPending">0</p>
                </div>
                <div class="w-10 h-10 bg-orange-100 rounded-lg flex items-center justify-center text-orange-600 group-hover:scale-110 transition">
                    <i class="fas fa-clock"></i>
                </div>
            </div>
        </div>
        <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm cursor-pointer hover:bg-blue-50 transition group" onclick="setQuickFilter('in_progress')">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-sm font-medium text-gray-500">Em Progresso</p>
                    <p class="text-2xl font-bold text-gray-900" id="statInProgress">0</p>
                </div>
                <div class="w-10 h-10 bg-blue-100 rounded-lg flex items-center justify-center text-blue-600 group-hover:scale-110 transition">
                    <i class="fas fa-spinner"></i>
                </div>
            </div>
        </div>
        <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm cursor-pointer hover:bg-green-50 transition group" onclick="setQuickFilter('completed')">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-sm font-medium text-gray-500">Concluídas (Mês)</p>
                    <p class="text-2xl font-bold text-gray-900" id="statCompleted">0</p>
                </div>
                <div class="w-10 h-10 bg-green-100 rounded-lg flex items-center justify-center text-green-600 group-hover:scale-110 transition">
                    <i class="fas fa-check-circle"></i>
                </div>
            </div>
        </div>
        <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm cursor-pointer hover:bg-red-50 transition group" onclick="setQuickFilter('overdue')">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-sm font-medium text-gray-500">Atrasadas</p>
                    <p class="text-2xl font-bold text-red-600" id="statOverdue">0</p>
                </div>
                <div class="w-10 h-10 bg-red-100 rounded-lg flex items-center justify-center text-red-600 group-hover:scale-110 transition">
                    <i class="fas fa-exclamation-triangle"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Filtros -->
    <div class="bg-white rounded-xl border border-gray-200 p-4 shadow-sm space-y-3">
        <!-- Linha 1: Filtros Principais -->
        <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3">
            <div>
                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wider mb-1">Buscar</label>
                <div class="relative">
                    <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                    <input type="text" id="searchTasks" class="w-full pl-8 pr-3 py-2 border border-gray-300 rounded-lg text-xs focus:ring-2 focus:ring-blue-500 focus:border-blue-500" placeholder="Título, ID, texto..." oninput="debounce(filterTasks, 300)()">
                </div>
            </div>
            <div>
                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wider mb-1">Cliente</label>
                <select id="filterClient" class="w-full px-2.5 py-2 border border-gray-300 rounded-lg text-xs focus:ring-2 focus:ring-blue-500 bg-white" onchange="onClientFilterChange()">
                    <option value="">Todos os Clientes</option>
                    <!-- Preenchido via JS -->
                </select>
            </div>
            <div>
                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wider mb-1">Projeto</label>
                <select id="filterProject" class="w-full px-2.5 py-2 border border-gray-300 rounded-lg text-xs focus:ring-2 focus:ring-blue-500 bg-white" onchange="filterTasks()">
                    <option value="">Todos os Projetos</option>
                    <!-- Preenchido via JS -->
                </select>
            </div>
            <div>
                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wider mb-1">Status</label>
                <select id="filterStatus" class="w-full px-2.5 py-2 border border-gray-300 rounded-lg text-xs focus:ring-2 focus:ring-blue-500 bg-white" onchange="state.filters.isOverdue = false; filterTasks()">
                    <option value="">Todas (menos concluídas)</option>
                    <option value="all">Todas (inclusive concluídas)</option>
                    <option value="not_started">A Fazer</option>
                    <option value="in_progress">Em Progresso</option>
                    <option value="testing">Em Teste</option>
                    <option value="awaiting_feedback">Aguardando Feedback</option>
                    <option value="completed">Concluído</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wider mb-1">Prioridade</label>
                <select id="filterPriority" class="w-full px-2.5 py-2 border border-gray-300 rounded-lg text-xs focus:ring-2 focus:ring-blue-500 bg-white" onchange="filterTasks()">
                    <option value="">Todas</option>
                    <option value="urgent">Urgente</option>
                    <option value="high">Alta</option>
                    <option value="medium">Média</option>
                    <option value="low">Baixa</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wider mb-1">Responsável</label>
                <select id="filterAssignee" class="w-full px-2.5 py-2 border border-gray-300 rounded-lg text-xs focus:ring-2 focus:ring-blue-500 bg-white" onchange="filterTasks()">
                    <option value="">Todos os Responsáveis</option>
                    <!-- Preenchido via JS -->
                </select>
            </div>
        </div>

        <!-- Linha 2: Filtros de Datas (Entrega / Criação) -->
        <div class="pt-3 border-t border-gray-100 flex flex-wrap items-center justify-between gap-3 text-xs">
            <div class="flex flex-wrap items-center gap-2">
                <div class="flex items-center gap-1.5 font-bold text-gray-700 bg-gray-50 px-2.5 py-1.5 rounded-lg border border-gray-200 shrink-0">
                    <i class="far fa-calendar-alt text-blue-600"></i>
                    <span>Filtrar por Data:</span>
                </div>

                <!-- Campo de Data (Entrega vs Criação vs Conclusão) -->
                <select id="filterDateType" class="px-2.5 py-1.5 border border-gray-300 rounded-lg text-xs focus:ring-2 focus:ring-blue-500 bg-white font-medium text-gray-700" onchange="onDateTypeChange()">
                    <option value="due_date" selected>📅 Data de Entrega (Prazo)</option>
                    <option value="created_at">✨ Data de Criação</option>
                    <option value="completed_at">✅ Data de Conclusão</option>
                </select>

                <!-- Atalhos de Período -->
                <select id="filterDatePreset" class="px-2.5 py-1.5 border border-gray-300 rounded-lg text-xs focus:ring-2 focus:ring-blue-500 bg-white font-medium text-gray-700" onchange="onDatePresetChange()">
                    <option value="">Qualquer Período</option>
                    <option value="today">Hoje</option>
                    <option value="yesterday">Ontem</option>
                    <option value="this_week">Esta Semana</option>
                    <option value="last_week">Semana Passada</option>
                    <option value="this_month">Este Mês</option>
                    <option value="last_month">Mês Passado</option>
                    <option value="next_7_days">Próximos 7 Dias</option>
                    <option value="next_30_days">Próximos 30 Dias</option>
                    <option value="custom">Personalizado (De / Até)</option>
                </select>

                <!-- Intervalo Personalizado De / Até -->
                <div class="flex items-center gap-1 bg-gray-50 px-2 py-1 rounded-lg border border-gray-200">
                    <span class="text-[11px] font-semibold text-gray-500">De:</span>
                    <input type="date" id="filterDateStart" class="px-1.5 py-0.5 border border-gray-300 rounded text-xs focus:ring-2 focus:ring-blue-500 bg-white" onchange="onCustomDateChange()">
                    <span class="text-[11px] font-semibold text-gray-500 ml-1">Até:</span>
                    <input type="date" id="filterDateEnd" class="px-1.5 py-0.5 border border-gray-300 rounded text-xs focus:ring-2 focus:ring-blue-500 bg-white" onchange="onCustomDateChange()">
                </div>

                <!-- Botão Limpar Filtro de Data -->
                <button type="button" id="btnClearDateFilter" onclick="clearDateFilter()" class="hidden px-2.5 py-1 text-xs text-red-600 hover:text-red-700 hover:bg-red-50 rounded-lg transition items-center gap-1 font-semibold border border-red-200" title="Remover filtro de datas">
                    <i class="fas fa-times"></i> Limpar Data
                </button>
            </div>

            <!-- Badge Indicativo de Filtro Ativo -->
            <div id="filterDateBadge" class="hidden text-xs bg-blue-50 text-blue-700 px-3 py-1 rounded-full font-semibold border border-blue-200 items-center gap-1.5 shrink-0">
                <i class="fas fa-filter text-blue-500"></i>
                <span id="filterDateBadgeText">Filtro de data ativo</span>
            </div>
        </div>
    </div>

    <!-- Visualização Lista -->
    <div id="viewList" class="bg-white rounded-xl border border-gray-200 overflow-hidden shadow-sm">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead class="bg-gray-50 border-b border-gray-200">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Tarefa</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Status / Prioridade</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Responsável</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Projeto / Cliente</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Vencimento</th>
                        <th class="px-6 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Ações</th>
                    </tr>
                </thead>
                <tbody id="tasksTableBody" class="divide-y divide-gray-200">
                    <!-- Conteúdo via JS -->
                </tbody>
            </table>
        </div>
        
        <!-- Paginação (Simplificada por enquanto) -->
        <div class="bg-gray-50 px-6 py-3 border-t border-gray-200 flex items-center justify-between">
            <div class="text-sm text-gray-500" id="paginationInfo">Mostrando 0 tarefas</div>
        </div>
    </div>

    <!-- Visualização Kanban -->
    <div id="viewKanban" class="hidden overflow-x-auto pb-6">
        <div class="flex gap-4 sm:gap-6 min-w-max pb-2 items-start" id="kanbanColumnsContainer">
            <!-- Colunas dinâmicas renderizadas via JS -->
            <div class="p-8 text-center text-gray-400 text-xs flex items-center gap-2">
                <i class="fas fa-spinner fa-spin text-sm text-blue-500"></i> Carregando quadro Kanban...
            </div>
        </div>
    </div>
</div>

<!-- Modal de Tarefa Runrun.it -->
<?php include __DIR__ . '/modal_task_runrun.php'; ?>

<!-- Modal Gerenciar Colunas do Kanban -->
<div id="modalKanbanColumns" class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900 bg-opacity-50 hidden transition-opacity">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg mx-4 p-6 relative max-h-[90vh] flex flex-col">
        <div class="flex items-center justify-between pb-4 border-b border-gray-100">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center font-bold">
                    <i class="fas fa-sliders-h text-lg"></i>
                </div>
                <div>
                    <h3 class="text-base font-bold text-gray-900">Gerenciar Colunas do Kanban</h3>
                    <p class="text-xs text-gray-500">Exiba, oculte, crie ou exclua etapas de trabalho</p>
                </div>
            </div>
            <button onclick="closeKanbanColumnsModal()" class="text-gray-400 hover:text-gray-600 p-2">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <!-- Lista de Colunas -->
        <div class="flex-1 overflow-y-auto py-4 space-y-2.5" id="kanbanColumnsList">
            <!-- Renderizado via JS -->
        </div>

        <!-- Formulário Adicionar / Editar Coluna -->
        <div class="pt-4 border-t border-gray-100">
            <h4 class="text-xs font-bold text-gray-700 uppercase tracking-wider mb-2" id="columnFormTitle">Criar Nova Coluna</h4>
            <form id="formKanbanColumn" onsubmit="saveKanbanColumn(event)" class="space-y-3">
                <input type="hidden" id="columnFormKey" value="">
                
                <div class="flex gap-2">
                    <input type="text" id="columnFormLabel" required placeholder="Nome da coluna (ex: Revisão, Bloqueado...)" class="flex-1 px-3 py-2 text-xs border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 outline-none">
                    
                    <button type="submit" id="btnSaveColumn" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-xs font-semibold shadow-xs transition flex items-center gap-1.5 shrink-0">
                        <i class="fas fa-plus"></i> <span id="btnSaveColumnText">Adicionar</span>
                    </button>
                    <button type="button" id="btnCancelEditColumn" onclick="resetColumnForm()" class="hidden px-3 py-2 bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-lg text-xs font-medium transition shrink-0">
                        Cancelar
                    </button>
                </div>

                <!-- Seletor de Cores -->
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="text-[11px] text-gray-500 font-medium">Cor:</span>
                    <input type="hidden" id="columnFormColor" value="blue">
                    <div class="flex items-center gap-1.5" id="columnColorPicker">
                        <button type="button" onclick="selectColumnColor('blue')" data-color="blue" class="color-btn w-6 h-6 rounded-full bg-blue-500 ring-2 ring-blue-500 ring-offset-2 transition" title="Azul"></button>
                        <button type="button" onclick="selectColumnColor('emerald')" data-color="emerald" class="color-btn w-6 h-6 rounded-full bg-emerald-500 transition" title="Verde"></button>
                        <button type="button" onclick="selectColumnColor('amber')" data-color="amber" class="color-btn w-6 h-6 rounded-full bg-amber-400 transition" title="Amarelo / Laranja"></button>
                        <button type="button" onclick="selectColumnColor('purple')" data-color="purple" class="color-btn w-6 h-6 rounded-full bg-purple-500 transition" title="Roxo"></button>
                        <button type="button" onclick="selectColumnColor('rose')" data-color="rose" class="color-btn w-6 h-6 rounded-full bg-rose-500 transition" title="Rosa / Vermelho"></button>
                        <button type="button" onclick="selectColumnColor('cyan')" data-color="cyan" class="color-btn w-6 h-6 rounded-full bg-cyan-500 transition" title="Ciano"></button>
                        <button type="button" onclick="selectColumnColor('indigo')" data-color="indigo" class="color-btn w-6 h-6 rounded-full bg-indigo-500 transition" title="Índigo"></button>
                        <button type="button" onclick="selectColumnColor('slate')" data-color="slate" class="color-btn w-6 h-6 rounded-full bg-slate-400 transition" title="Cinza"></button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<style>
    /* Estilos Específicos para o Kanban e UI Moderna */
    .kanban-column::-webkit-scrollbar {
        width: 4px;
    }
    .kanban-column::-webkit-scrollbar-thumb {
        background-color: #cbd5e1;
        border-radius: 4px;
    }
    .task-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
    }
    .badge-urgent { @apply bg-red-100 text-red-800 border-red-200; }
    .badge-high { @apply bg-orange-100 text-orange-800 border-orange-200; }
    .badge-medium { @apply bg-blue-100 text-blue-800 border-blue-200; }
    .badge-low { @apply bg-gray-100 text-gray-800 border-gray-200; }

    .kanban-column.drag-over {
        background-color: #f0f9ff;
        border: 2px dashed #3b82f6;
    }
    .task-card.dragging {
        opacity: 0.5;
        transform: scale(0.95);
    }
</style>

<?php include __DIR__ . '/partials/admin_layout_end.php'; ?>

<script>
window.currentUserId = <?= (int)$_SESSION['user_id'] ?>;

function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

// Estado Global
let state = {
    tasks: [],
    viewMode: localStorage.getItem('tarefas_view_mode') || 'list',
    kanbanColumns: [],
    filters: {
        search: '',
        client: '',
        project: '',
        status: '',
        priority: '',
        assignee: '',
        dateType: 'due_date',
        dateStart: '',
        dateEnd: '',
        datePreset: ''
    },
    meta: {
        users: [],
        clients: [],
        projects: []
    }
};

// Inicialização Global
window.state = state; // Expor state

(async function initTasks() {
    const savedMode = localStorage.getItem('tarefas_view_mode');
    if (savedMode) state.viewMode = savedMode;
    if (state.viewMode === 'kanban') {
        document.getElementById('btnViewList')?.classList.remove('bg-blue-50', 'text-blue-600');
        document.getElementById('btnViewKanban')?.classList.add('bg-blue-50', 'text-blue-600');
        document.getElementById('viewList')?.classList.add('hidden');
        document.getElementById('viewKanban')?.classList.remove('hidden');
    }
    await loadMetadata();
    await fetchTasks();
    setInterval(updateTimersUI, 1000);
})();

function debounce(func, wait) {
    let timeout;
    return function executedFunction(...args) {
        const later = () => {
            clearTimeout(timeout);
            func(...args);
        };
        clearTimeout(timeout);
        timeout = setTimeout(later, wait);
    };
}

// Carregamento de Dados
async function loadMetadata() {
    try {
        // Carrega usuários, projetos e clientes em paralelo
        const [usersReq, projectsReq, metaReq] = await Promise.all([
            fetch('api_users.php?action=list'),
            fetch('api_projects.php?action=list_all'),
            fetch('api_tasks.php?action=meta_clients_projects')
        ]);
        
        const usersData = await usersReq.json();
        const projectsData = await projectsReq.json();
        let metaData = { success: false };
        try {
            metaData = await metaReq.json();
        } catch (e) {}
        
        state.meta.users = usersData.success ? usersData.users : [];
        state.meta.projects = projectsData.success ? projectsData.projects : [];
        
        // Clientes
        if (metaData.success && Array.isArray(metaData.clients) && metaData.clients.length > 0) {
            state.meta.clients = metaData.clients;
        } else {
            const clientMap = new Map();
            (state.meta.projects || []).forEach(p => {
                if (p.client_id && p.client_name && !clientMap.has(p.client_id)) {
                    clientMap.set(p.client_id, { id: p.client_id, name: p.client_name });
                }
            });
            state.meta.clients = Array.from(clientMap.values()).sort((a,b) => a.name.localeCompare(b.name));
        }
        
        populateSelects();
    } catch (error) {
        console.error('Erro ao carregar metadados:', error);
        alert('Erro ao carregar dados do sistema. Recarregue a página.');
    }
}

function populateSelects() {
    // 1. Assignee (Responsável)
    const assigneeOptions = state.meta.users.map(u => `<option value="${u.id}">${escapeHtml(u.name)}</option>`).join('');
    const filterAssignee = document.getElementById('filterAssignee');
    if (filterAssignee) {
        const currentVal = filterAssignee.value;
        filterAssignee.innerHTML = '<option value="">Todos os Responsáveis</option>' + assigneeOptions;
        filterAssignee.value = currentVal;
    }
    
    // 2. Clientes
    const clientOptions = (state.meta.clients || []).map(c => `<option value="${c.id}">${escapeHtml(c.name)}</option>`).join('');
    const filterClient = document.getElementById('filterClient');
    if (filterClient) {
        const currentVal = filterClient.value;
        filterClient.innerHTML = '<option value="">Todos os Clientes</option>' + clientOptions;
        filterClient.value = currentVal;
    }
    
    // 3. Projetos (atualizado com base no cliente selecionado)
    updateProjectFilterOptions();
    
    // Modal Assignee (compatibilidade modal legado se existir)
    const taskAssignedTo = document.getElementById('taskAssignedTo');
    if (taskAssignedTo) {
        taskAssignedTo.innerHTML = '<option value="">Ninguém</option>' + assigneeOptions;
    }
    
    // Modal Projects (compatibilidade modal legado se existir)
    const taskProject = document.getElementById('taskProject');
    if (taskProject) {
        const projectOptions = state.meta.projects.map(p => 
            `<option value="${p.id}">${escapeHtml(p.name)} (${escapeHtml(p.client_name || 'Sem cliente')})</option>`
        ).join('');
        taskProject.innerHTML = '<option value="">Selecione um projeto...</option>' + projectOptions;
    }
}

function updateProjectFilterOptions() {
    const filterProject = document.getElementById('filterProject');
    if (!filterProject) return;

    const selectedClient = document.getElementById('filterClient')?.value || '';
    const currentProjectVal = filterProject.value;

    let availableProjects = state.meta.projects || [];
    if (selectedClient) {
        availableProjects = availableProjects.filter(p => p.client_id == selectedClient);
    }

    const projectOptions = availableProjects.map(p => {
        const label = selectedClient ? p.name : `${p.name} (${p.client_name || 'Sem cliente'})`;
        return `<option value="${p.id}">${escapeHtml(label)}</option>`;
    }).join('');

    filterProject.innerHTML = '<option value="">Todos os Projetos</option>' + projectOptions;

    if (currentProjectVal && availableProjects.some(p => p.id == currentProjectVal)) {
        filterProject.value = currentProjectVal;
    } else {
        filterProject.value = '';
    }
}

function onClientFilterChange() {
    updateProjectFilterOptions();
    filterTasks();
}

async function fetchTasks() {
    try {
        const response = await fetch('api_tasks.php?action=list_all');
        const data = await response.json();
        
        if (data.success) {
            state.tasks = data.tasks;
            if (data.kanban_columns && Array.isArray(data.kanban_columns)) {
                state.kanbanColumns = data.kanban_columns;
                populateStatusOptions();
            }
            renderAll();
            updateStats();
        } else {
            console.error('Erro na API:', data.message);
        }
    } catch (error) {
        console.error('Erro ao buscar tarefas:', error);
    }
}

// Renderização
function renderAll() {
    updateDateFilterUI();
    filterTasksLogic(); // Aplica filtros
    if (state.viewMode === 'list') {
        renderListView();
    } else {
        renderKanbanView();
    }
}

function filterTasksLogic() {
    return; 
}

function getFilteredTasks() {
    state.filters.status = document.getElementById('filterStatus')?.value || '';
    state.filters.priority = document.getElementById('filterPriority')?.value || '';
    state.filters.assignee = document.getElementById('filterAssignee')?.value || '';
    state.filters.client = document.getElementById('filterClient')?.value || '';
    state.filters.project = document.getElementById('filterProject')?.value || '';
    state.filters.search = document.getElementById('searchTasks')?.value.toLowerCase().trim() || '';
    state.filters.dateType = document.getElementById('filterDateType')?.value || 'due_date';
    state.filters.dateStart = document.getElementById('filterDateStart')?.value || '';
    state.filters.dateEnd = document.getElementById('filterDateEnd')?.value || '';

    return state.tasks.filter(t => {
        const status = state.filters.status;
        const isOverdueFilter = state.filters.isOverdue;

        // Se não houver filtro de status nem de atraso, esconde concluídas por padrão
        if (!status && !isOverdueFilter && t.status === 'completed') return false;

        // Filtro de status (se for 'all', ignora esta verificação e mostra tudo)
        if (status && status !== 'all' && t.status !== status) return false;
        
        // Filtro de atraso
        if (isOverdueFilter) {
            const now = new Date();
            const isOverdue = t.due_date && new Date(t.due_date) < now && t.status !== 'completed';
            if (!isOverdue) return false;
        }

        if (state.filters.priority && t.priority !== state.filters.priority) return false;
        if (state.filters.assignee) {
            const fId = parseInt(state.filters.assignee);
            const assignedIds = Array.isArray(t.assigned_users) && t.assigned_users.length > 0
                ? t.assigned_users.map(Number)
                : (Array.isArray(t.assignees) && t.assignees.length > 0
                    ? t.assignees.map(a => Number(a.id))
                    : (t.assigned_to ? [Number(t.assigned_to)] : []));
            if (!assignedIds.includes(fId)) return false;
        }

        // Filtro de Cliente
        if (state.filters.client) {
            let taskClientId = t.client_id;
            if (!taskClientId && t.project_id) {
                const p = (state.meta.projects || []).find(proj => proj.id == t.project_id);
                if (p) taskClientId = p.client_id;
            }
            if (taskClientId != state.filters.client) return false;
        }

        // Filtro de Projeto
        if (state.filters.project && t.project_id != state.filters.project) return false;

        // Filtro de Datas (Entrega / Prazo, Criação ou Conclusão)
        const dateStart = state.filters.dateStart;
        const dateEnd = state.filters.dateEnd;
        if (dateStart || dateEnd) {
            let rawDate = null;
            if (state.filters.dateType === 'created_at') {
                rawDate = t.created_at;
            } else if (state.filters.dateType === 'completed_at') {
                rawDate = t.completed_at;
            } else { // due_date (padrão)
                rawDate = t.due_date || t.desired_due;
            }

            if (!rawDate) return false; // Sem data associada ao campo selecionado

            const taskDateStr = String(rawDate).substring(0, 10);
            if (dateStart && taskDateStr < dateStart) return false;
            if (dateEnd && taskDateStr > dateEnd) return false;
        }

        if (state.filters.search) {
            const term = state.filters.search;
            const titleMatch = t.title && t.title.toLowerCase().includes(term);
            const descMatch = t.description && t.description.toLowerCase().includes(term);
            const clientMatch = t.client_name && t.client_name.toLowerCase().includes(term);
            const projMatch = t.project_name && t.project_name.toLowerCase().includes(term);
            const idMatch = String(t.id).includes(term);
            return titleMatch || descMatch || clientMatch || projMatch || idMatch;
        }
        return true;
    });
}

function renderListView() {
    const tasks = getFilteredTasks();
    const tbody = document.getElementById('tasksTableBody');
    document.getElementById('paginationInfo').innerText = `Mostrando ${tasks.length} tarefas`;
    
    if (tasks.length === 0) {
        tbody.innerHTML = `<tr><td colspan="6" class="px-6 py-10 text-center text-gray-500 bg-gray-50 rounded-lg border-2 border-dashed border-gray-200 m-4">
            <div class="flex flex-col items-center">
                <i class="fas fa-search text-3xl mb-3 text-gray-300"></i>
                <p>Nenhuma tarefa encontrada com os filtros atuais.</p>
            </div>
        </td></tr>`;
        return;
    }
    
    tbody.innerHTML = tasks.map(t => {
        const priorityClass = getPriorityBadgeClass(t.priority);
        const statusLabel = getStatusLabel(t.status);
        const project = state.meta.projects.find(p => p.id == t.project_id);
        const projectName = project ? project.name : 'Geral';
        const clientName = project ? project.client_name : '-';

        // Múltiplos colaboradores alocados
        const assignees = (Array.isArray(t.assignees) && t.assignees.length > 0)
            ? t.assignees
            : (t.assigned_name ? [{ id: t.assigned_to, name: t.assigned_name, avatar_url: t.assigned_avatar }] : []);
        
        // Timer logic
        const isRunning = !!t.current_timer_start;
        const timerBtnClass = isRunning
            ? 'bg-red-100 text-red-600 hover:bg-red-200'
            : 'bg-blue-100 text-blue-600 hover:bg-blue-200';
        const timerBtnIcon = isRunning ? 'fa-pause' : 'fa-play';
        const runningUser = isRunning ? (state.meta.users.find(u => u.id == t.current_timer_user_id)?.name || '') : '';
        const timeDisplay = formatTrackedTime(t.time_tracked);

        return `
            <tr class="hover:bg-gray-50 transition-colors group">
                <td class="px-6 py-4">
                    <div class="flex items-center">
                        <div class="flex-shrink-0 h-10 w-10 bg-indigo-100 rounded-full flex items-center justify-center text-indigo-600 font-bold text-sm">
                           ${projectName.substring(0,2).toUpperCase()}
                        </div>
                        <div class="ml-4">
                            <div class="text-sm font-bold text-gray-900 cursor-pointer hover:text-blue-600 flex items-center gap-2" onclick="openRunrunDetailModal(${t.id})">
                                <span>${t.title}</span>
                                ${t.comments_count > 0 ? `<span class="text-[10px] bg-blue-100 text-blue-700 px-1.5 py-0.2 rounded-full font-semibold"><i class="far fa-comment"></i> ${t.comments_count}</span>` : ''}
                            </div>
                            <div class="text-xs text-gray-500 truncate max-w-xs">${t.description ? t.description.replace(/<[^>]*>/g, '').substring(0, 50) + '...' : ''}</div>
                        </div>
                    </div>
                </td>
                <td class="px-6 py-4">
                    <div class="flex flex-col gap-1">
                        <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-gray-100 text-gray-800">
                            ${statusLabel}
                        </span>
                        <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full ${priorityClass}">
                            ${getPriorityLabel(t.priority)}
                        </span>
                    </div>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                    <div class="flex items-center gap-1.5">
                        ${assignees.length === 0 ? '<span class="text-xs text-gray-400"><i class="fas fa-user-slash mr-1"></i> Ninguém</span>' : 
                          (assignees.length === 1 ? `
                            <img class="h-6 w-6 rounded-full object-cover mr-1" src="${assignees[0].avatar_url || 'https://ui-avatars.com/api/?name=' + encodeURIComponent(assignees[0].name || 'User') + '&background=random'}" alt="">
                            <span>${escapeHtml(assignees[0].name)}</span>
                          ` : `
                            <div class="flex items-center -space-x-1.5 overflow-hidden mr-1">
                                ${assignees.slice(0, 3).map(u => `<img class="h-6 w-6 rounded-full object-cover ring-2 ring-white" src="${u.avatar_url || 'https://ui-avatars.com/api/?name=' + encodeURIComponent(u.name || 'User') + '&background=random'}" title="${escapeHtml(u.name)}">`).join('')}
                                ${assignees.length > 3 ? `<span class="inline-flex items-center justify-center h-6 w-6 rounded-full bg-blue-100 text-blue-700 font-bold text-[10px] ring-2 ring-white">+${assignees.length - 3}</span>` : ''}
                            </div>
                            <span class="text-xs text-gray-600 font-medium">${assignees.length} alocados</span>
                          `)
                        }
                    </div>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                    <div class="font-medium text-gray-900">${projectName}</div>
                    <div class="text-xs text-gray-400">${clientName}</div>
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                    ${(() => {
                        const taskDue = t.due_date || t.desired_due;
                        const dueClean = taskDue ? taskDue.substring(0, 10).split('-').reverse().join('/') : '-';
                        const createdClean = t.created_at ? t.created_at.substring(0, 10).split('-').reverse().join('/') : '';
                        const todayStr = new Date().toISOString().substring(0, 10);
                        const isOverdue = taskDue && t.status !== 'completed' && taskDue.substring(0, 10) < todayStr;
                        return `
                            <div class="${isOverdue ? 'font-bold text-red-600 flex items-center gap-1' : 'font-medium text-gray-900'}">
                                ${isOverdue ? '<i class="fas fa-exclamation-circle text-xs" title="Prazo vencido"></i> ' : ''}${dueClean}
                            </div>
                            ${createdClean ? `<div class="text-[11px] text-gray-400">Criada: ${createdClean}</div>` : ''}
                        `;
                    })()}
                </td>
                <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                    <div class="flex items-center justify-end gap-2">
                        <div class="flex items-center gap-1.5" title="${runningUser ? 'Timer ativo com ' + runningUser : ''}">
                            <button onclick="toggleTaskTimer(${t.id})" id="timerBtn-${t.id}" class="w-7 h-7 flex items-center justify-center rounded-full transition-colors ${timerBtnClass}">
                                <i class="fas ${timerBtnIcon} text-xs"></i>
                            </button>
                            <span id="timerDisplay-${t.id}" class="font-mono text-xs text-gray-500 w-14 text-left">${timeDisplay}</span>
                        </div>
                        <button onclick="editTask(${t.id})" class="text-blue-600 hover:text-blue-900 px-2 py-1 hover:bg-blue-50 rounded"><i class="fas fa-edit"></i></button>
                        <button onclick="deleteTask(${t.id})" class="text-red-600 hover:text-red-900 px-2 py-1 hover:bg-red-50 rounded"><i class="fas fa-trash"></i></button>
                    </div>
                </td>
            </tr>
        `;
    }).join('');
}

function renderKanbanView() {
    const container = document.getElementById('kanbanColumnsContainer');
    if (!container) return;

    const tasks = getFilteredTasks();
    const columns = state.kanbanColumns && state.kanbanColumns.length > 0 
        ? state.kanbanColumns 
        : [
            { key_name: 'not_started', label: 'A Fazer', color: 'gray', is_system: 1, is_visible: 1 },
            { key_name: 'in_progress', label: 'Em Progresso', color: 'blue', is_system: 1, is_visible: 1 },
            { key_name: 'testing', label: 'Em Teste', color: 'yellow', is_system: 1, is_visible: 1 },
            { key_name: 'awaiting_feedback', label: 'Aguardando', color: 'purple', is_system: 1, is_visible: 1 },
            { key_name: 'completed', label: 'Concluído', color: 'green', is_system: 1, is_visible: 1 }
        ];

    const visibleCols = columns.filter(c => c.is_visible == 1);

    const colorClasses = {
        gray: { dot: 'bg-slate-400', border: 'border-slate-200' },
        slate: { dot: 'bg-slate-400', border: 'border-slate-200' },
        blue: { dot: 'bg-blue-500', border: 'border-blue-200' },
        indigo: { dot: 'bg-indigo-500', border: 'border-indigo-200' },
        yellow: { dot: 'bg-amber-400', border: 'border-amber-200' },
        amber: { dot: 'bg-amber-400', border: 'border-amber-200' },
        purple: { dot: 'bg-purple-500', border: 'border-purple-200' },
        green: { dot: 'bg-emerald-500', border: 'border-emerald-200' },
        emerald: { dot: 'bg-emerald-500', border: 'border-emerald-200' },
        red: { dot: 'bg-rose-500', border: 'border-rose-200' },
        rose: { dot: 'bg-rose-500', border: 'border-rose-200' },
        cyan: { dot: 'bg-cyan-500', border: 'border-cyan-200' },
        orange: { dot: 'bg-orange-500', border: 'border-orange-200' }
    };

    if (visibleCols.length === 0) {
        container.innerHTML = `
            <div class="w-full p-12 text-center bg-white rounded-2xl border border-dashed border-gray-300">
                <i class="fas fa-columns text-3xl text-gray-300 mb-3"></i>
                <h4 class="text-sm font-bold text-gray-700">Todas as colunas estão ocultas</h4>
                <p class="text-xs text-gray-500 mt-1">Clique em "Colunas" no topo para reexibir suas etapas de trabalho.</p>
                <button type="button" onclick="openKanbanColumnsModal()" class="mt-4 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-semibold shadow-xs">
                    Gerenciar Colunas
                </button>
            </div>
        `;
        return;
    }

    let html = '';

    visibleCols.forEach(col => {
        const colTasks = tasks.filter(t => t.status === col.key_name);
        const count = colTasks.length;
        const colStyle = colorClasses[col.color] || colorClasses.blue;

        html += `
            <div class="w-[82vw] sm:w-80 flex-shrink-0 flex flex-col bg-gray-100 rounded-xl max-h-[calc(100vh-220px)] border border-gray-200/80 shadow-xs" id="col-wrapper-${col.key_name}">
                <div class="p-3.5 border-b border-gray-200 bg-white rounded-t-xl sticky top-0 z-10">
                    <div class="flex items-center justify-between">
                        <h3 class="font-bold text-gray-800 text-xs md:text-sm flex items-center gap-2 truncate" title="${escapeHtml(col.label)}">
                            <span class="w-2.5 h-2.5 rounded-full ${colStyle.dot} shrink-0"></span>
                            <span class="truncate">${escapeHtml(col.label)}</span>
                        </h3>
                        <div class="flex items-center gap-1.5">
                            <span class="bg-gray-100 text-gray-700 px-2 py-0.5 rounded-full text-xs font-bold count-badge" data-status="${col.key_name}">${count}</span>
                            
                            <div class="relative dropdown">
                                <button type="button" onclick="toggleColumnMenu(event, '${col.key_name}')" class="p-1 text-gray-400 hover:text-gray-700 rounded hover:bg-gray-50 transition" title="Opções da coluna">
                                    <i class="fas fa-ellipsis-v text-xs"></i>
                                </button>
                                <div id="menu-col-${col.key_name}" class="hidden absolute right-0 mt-1 w-44 bg-white rounded-xl shadow-lg border border-gray-200 py-1 z-30 text-xs">
                                    <button type="button" onclick="quickHideColumn('${col.key_name}')" class="w-full text-left px-3 py-2 text-gray-700 hover:bg-gray-50 flex items-center gap-2">
                                        <i class="fas fa-eye-slash text-gray-400"></i> Ocultar Coluna
                                    </button>
                                    ${!col.is_system ? `
                                        <button type="button" onclick="openEditColumnModal('${col.key_name}', '${escapeHtml(col.label).replace(/'/g, "\\'")}', '${col.color}')" class="w-full text-left px-3 py-2 text-gray-700 hover:bg-gray-50 flex items-center gap-2">
                                            <i class="fas fa-pencil-alt text-gray-400"></i> Editar Coluna
                                        </button>
                                        <div class="border-t border-gray-100 my-1"></div>
                                        <button type="button" onclick="promptDeleteColumn('${col.key_name}', '${escapeHtml(col.label).replace(/'/g, "\\'")}', ${count})" class="w-full text-left px-3 py-2 text-red-600 hover:bg-red-50 flex items-center gap-2">
                                            <i class="fas fa-trash-alt text-red-400"></i> Excluir Coluna
                                        </button>
                                    ` : ''}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="p-3 flex-1 overflow-y-auto space-y-3 kanban-column min-h-[160px] transition-colors duration-200" 
                     id="kanban-${col.key_name}" 
                     data-status="${col.key_name}"
                     ondrop="window.drop(event)" 
                     ondragover="window.allowDrop(event)"
                     ondragleave="window.dragLeave(event)">
                    ${colTasks.map(t => createKanbanCard(t)).join('')}
                </div>
            </div>
        `;
    });

    // Botão "+ Nova Coluna" no final do Kanban
    html += `
        <div class="w-72 flex-shrink-0 flex items-center justify-center p-2">
            <button type="button" onclick="openNewColumnModal()" class="w-full h-28 border-2 border-dashed border-gray-300 hover:border-blue-500 rounded-xl flex flex-col items-center justify-center text-gray-500 hover:text-blue-600 hover:bg-blue-50/40 transition gap-2 group">
                <div class="w-9 h-9 rounded-full bg-gray-100 group-hover:bg-blue-100 flex items-center justify-center text-gray-500 group-hover:text-blue-600 transition">
                    <i class="fas fa-plus text-sm"></i>
                </div>
                <span class="text-xs font-bold uppercase tracking-wider">Nova Coluna</span>
            </button>
        </div>
    `;

    container.innerHTML = html;
}

function createKanbanCard(t) {
    const priorityClass = getPriorityBadgeClass(t.priority);
    const project = state.meta.projects.find(p => p.id == t.project_id);
    const projectName = project ? project.name : 'Geral';
    const taskType = t.task_type || 'Ajustes no site';
    const commentsCount = parseInt(t.comments_count || 0);
    const subtasksCount = parseInt(t.subtasks_count || 0);
    const subtasksCompleted = parseInt(t.subtasks_completed || 0);
    const trackedSec = parseInt(t.time_tracked || 0);
    const trackedFormatted = formatTrackedTime(trackedSec);

    // Indicador e cálculo em tempo real se o timer estiver em andamento
    const isRunning = Boolean(t.current_timer_start);
    let liveSec = trackedSec;
    if (isRunning) {
        const startMs = mysqlDatetimeToMs(t.current_timer_start);
        if (startMs) {
            const elapsed = Math.max(0, Math.floor((Date.now() - startMs) / 1000));
            liveSec += elapsed;
        }
    }
    const timerDisplayStr = isRunning ? formatTrackedTimeLive(liveSec) : trackedFormatted;
    const runningUser = isRunning ? (state.meta.users.find(u => u.id == t.current_timer_user_id)?.name || 'Colaborador') : '';

    // Múltiplos colaboradores alocados
    const assignees = (Array.isArray(t.assignees) && t.assignees.length > 0)
        ? t.assignees
        : (t.assigned_name ? [{ id: t.assigned_to, name: t.assigned_name, avatar_url: t.assigned_avatar }] : []);

    let avatarsHtml = '';
    if (assignees.length === 0) {
        avatarsHtml = `<span title="Sem responsável" class="w-5 h-5 rounded-full ring-1 ring-gray-200 bg-gray-50 flex items-center justify-center text-gray-400 text-[9px]"><i class="fas fa-user"></i></span>`;
    } else if (assignees.length === 1) {
        const u = assignees[0];
        const avatar = u.avatar_url || `https://ui-avatars.com/api/?name=${encodeURIComponent(u.name || 'User')}&background=0284c7&color=fff&size=24`;
        avatarsHtml = `<img class="w-5 h-5 rounded-full ring-1 ring-gray-200 object-cover" src="${avatar}" title="${escapeHtml(u.name || 'Colaborador')}" alt="">`;
    } else {
        const maxShow = 3;
        const slice = assignees.slice(0, maxShow);
        avatarsHtml = `<div class="flex items-center -space-x-1.5 overflow-hidden">`;
        slice.forEach(u => {
            const avatar = u.avatar_url || `https://ui-avatars.com/api/?name=${encodeURIComponent(u.name || 'User')}&background=0284c7&color=fff&size=24`;
            avatarsHtml += `<img class="w-5 h-5 rounded-full ring-1 ring-white object-cover shadow-2xs" src="${avatar}" title="${escapeHtml(u.name || 'Colaborador')}" alt="">`;
        });
        if (assignees.length > maxShow) {
            const rem = assignees.length - maxShow;
            avatarsHtml += `<span class="inline-flex items-center justify-center w-5 h-5 rounded-full ring-1 ring-white bg-blue-100 text-blue-700 font-bold text-[9px] shadow-2xs">+${rem}</span>`;
        }
        avatarsHtml += `</div>`;
    }
    
    const cardClasses = isRunning
        ? 'bg-gradient-to-br from-emerald-50/70 via-white to-white border-2 border-emerald-400 shadow-md ring-2 ring-emerald-300/80 border-l-4 border-l-emerald-500'
        : 'bg-white border border-gray-200/80 shadow-xs hover:border-blue-400 hover:shadow-md';

    const runningBadgeHtml = isRunning ? `
        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[9px] font-extrabold bg-emerald-100 text-emerald-800 border border-emerald-300 shadow-2xs animate-pulse" title="Timer em andamento (${escapeHtml(runningUser)})">
            <span class="relative flex h-2 w-2">
                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
            </span>
            <span>EM ANDAMENTO</span>
        </span>
    ` : '';

    // Badge de Data de Entrega / Prazo ou Criação
    let dueDateBadgeHtml = '';
    const taskDue = t.due_date || t.desired_due;
    if (taskDue) {
        const dueClean = taskDue.substring(0, 10);
        const parts = dueClean.split('-');
        const dueFormatted = parts.length === 3 ? `${parts[2]}/${parts[1]}` : dueClean;
        const todayStr = new Date().toISOString().substring(0, 10);
        const isOverdue = t.status !== 'completed' && dueClean < todayStr;
        if (isOverdue) {
            dueDateBadgeHtml = `<span class="inline-flex items-center gap-1 text-[10px] text-red-600 font-bold bg-red-50 border border-red-200 px-1.5 py-0.5 rounded shrink-0 ml-1.5" title="Prazo vencido: ${dueFormatted}"><i class="fas fa-exclamation-circle text-[9px]"></i> ${dueFormatted}</span>`;
        } else {
            dueDateBadgeHtml = `<span class="inline-flex items-center gap-1 text-[10px] text-gray-500 bg-gray-50 border border-gray-100 px-1.5 py-0.5 rounded shrink-0 ml-1.5" title="Prazo de entrega: ${dueFormatted}"><i class="far fa-calendar-alt text-gray-400 text-[9px]"></i> ${dueFormatted}</span>`;
        }
    } else if (t.created_at) {
        const createdClean = t.created_at.substring(0, 10);
        const parts = createdClean.split('-');
        const createdFormatted = parts.length === 3 ? `${parts[2]}/${parts[1]}` : createdClean;
        dueDateBadgeHtml = `<span class="inline-flex items-center gap-1 text-[10px] text-gray-400 px-1 py-0.5 shrink-0 ml-1.5" title="Criada em: ${createdFormatted}"><i class="far fa-clock text-[9px]"></i> ${createdFormatted}</span>`;
    }

    return `
        <div class="${cardClasses} p-3.5 rounded-xl transition-all duration-200 cursor-pointer group relative" 
             onclick="if(window.isDragging) return; openRunrunDetailModal(${t.id})"
             draggable="true" 
             ondragstart="window.drag(event)" 
             ondragend="window.dragEnd(event)"
             id="task-card-${t.id}"
             data-task-id="${t.id}">
            
            <div class="flex justify-between items-center mb-2 gap-1 flex-wrap">
                <div class="flex items-center gap-1.5 min-w-0">
                    <span class="text-[10px] font-bold px-2 py-0.5 rounded-md bg-blue-50 text-blue-700 border border-blue-100 truncate max-w-[130px]">${escapeHtml(taskType)}</span>
                    ${runningBadgeHtml}
                </div>
                <span class="text-[10px] font-semibold px-1.5 py-0.5 rounded ${priorityClass} shrink-0">${getPriorityLabel(t.priority)}</span>
            </div>
            
            <h4 class="text-xs md:text-sm font-semibold text-gray-900 mb-1.5 leading-snug group-hover:text-blue-600 transition">
                <span class="text-gray-400 font-mono text-[11px] mr-1">#${t.id}</span>${escapeHtml(t.title)}
            </h4>
            
            <div class="flex items-center justify-between text-[11px] text-gray-400 mb-2 gap-1">
                <div class="flex items-center truncate min-w-0" title="${projectName}">
                    <i class="fas fa-folder text-gray-300 mr-1 text-[10px] shrink-0"></i> <span class="truncate">${projectName}</span>
                </div>
                ${dueDateBadgeHtml}
            </div>

            <div class="flex items-center justify-between pt-2 border-t border-gray-100 text-[11px] text-gray-500">
                <div class="flex items-center gap-2">
                    <!-- Timer -->
                    <button type="button" 
                            onclick="event.stopPropagation(); toggleTaskTimer(${t.id})" 
                            id="kanbanTimerBtn-${t.id}"
                            title="${isRunning ? 'Timer em andamento (' + escapeHtml(runningUser) + ') - Clique para pausar' : 'Iniciar cronômetro'}" 
                            class="inline-flex items-center gap-1.5 font-mono text-[11px] px-2 py-0.5 rounded-lg transition group/btn ${
                                isRunning 
                                    ? 'font-black bg-emerald-100 hover:bg-emerald-200 text-emerald-800 border border-emerald-300 shadow-2xs' 
                                    : (trackedSec > 0 
                                        ? 'font-bold text-blue-700 bg-blue-50/80 hover:bg-blue-100 border border-blue-200/70' 
                                        : 'text-gray-400 hover:text-blue-600 hover:bg-gray-100 border border-transparent')
                            }">
                        <span class="${isRunning ? 'relative flex h-2 w-2' : 'hidden'}">
                            <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                            <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                        </span>
                        <i class="fas ${isRunning ? 'fa-pause text-emerald-700' : 'fa-play ' + (trackedSec > 0 ? 'text-blue-500' : 'text-gray-300')} text-[9px]"></i>
                        <span id="kanbanTimerDisplay-${t.id}">${timerDisplayStr}</span>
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

                <div class="flex items-center">
                    ${avatarsHtml}
                </div>
            </div>
        </div>
    `;
}

// Stats e Gráficos
function updateStats() {
    const tasks = state.tasks;
    document.getElementById('statPending').innerText = tasks.filter(t => t.status === 'not_started').length;
    document.getElementById('statInProgress').innerText = tasks.filter(t => t.status === 'in_progress').length;
    document.getElementById('statCompleted').innerText = tasks.filter(t => t.status === 'completed').length;
    
    const overdue = tasks.filter(t => t.due_date && new Date(t.due_date) < new Date() && t.status !== 'completed').length;
    document.getElementById('statOverdue').innerText = overdue;
}


// Helpers de UI
function getPriorityBadgeClass(p) {
    switch(p) {
        case 'urgent': return 'badge-urgent bg-red-100 text-red-800';
        case 'high': return 'badge-high bg-orange-100 text-orange-800';
        case 'medium': return 'badge-medium bg-blue-100 text-blue-800';
        default: return 'badge-low bg-gray-100 text-gray-800';
    }
}

function getPriorityLabel(p) {
    switch(p) {
        case 'urgent': return 'Urgente';
        case 'high': return 'Alta';
        case 'medium': return 'Média';
        default: return 'Baixa';
    }
}

function getStatusLabel(s) {
    const col = (state.kanbanColumns || []).find(c => c.key_name === s);
    if (col) return col.label;
    switch(s) {
        case 'not_started': return 'A Fazer';
        case 'in_progress': return 'Em Progresso';
        case 'testing': return 'Em Teste';
        case 'awaiting_feedback': return 'Aguardando';
        case 'completed': return 'Concluído';
        default: return s;
    }
}

function setViewMode(mode) {
    state.viewMode = mode;
    localStorage.setItem('tarefas_view_mode', mode);
    
    // UI update buttons
    if (mode === 'list') {
        document.getElementById('btnViewList')?.classList.add('bg-blue-50', 'text-blue-600');
        document.getElementById('btnViewList')?.classList.remove('text-gray-600');
        document.getElementById('btnViewKanban')?.classList.remove('bg-blue-50', 'text-blue-600');
        document.getElementById('btnViewKanban')?.classList.add('text-gray-600');
        
        document.getElementById('viewList')?.classList.remove('hidden');
        document.getElementById('viewKanban')?.classList.add('hidden');
    } else {
        document.getElementById('btnViewList')?.classList.remove('bg-blue-50', 'text-blue-600');
        document.getElementById('btnViewKanban')?.classList.add('bg-blue-50', 'text-blue-600');
        
        document.getElementById('viewList')?.classList.add('hidden');
        document.getElementById('viewKanban')?.classList.remove('hidden');
    }
    
    renderAll();
}

function filterTasks() {
    updateDateFilterUI();
    renderAll();
}

function onDateTypeChange() {
    filterTasks();
}

function onDatePresetChange() {
    const preset = document.getElementById('filterDatePreset')?.value || '';
    if (!preset || preset === 'custom') {
        if (!preset) {
            if (document.getElementById('filterDateStart')) document.getElementById('filterDateStart').value = '';
            if (document.getElementById('filterDateEnd')) document.getElementById('filterDateEnd').value = '';
        }
        filterTasks();
        return;
    }
    const range = getDatePresetRange(preset);
    if (document.getElementById('filterDateStart')) document.getElementById('filterDateStart').value = range.start;
    if (document.getElementById('filterDateEnd')) document.getElementById('filterDateEnd').value = range.end;
    filterTasks();
}

function onCustomDateChange() {
    const start = document.getElementById('filterDateStart')?.value || '';
    const end = document.getElementById('filterDateEnd')?.value || '';
    const presetSelect = document.getElementById('filterDatePreset');
    if (presetSelect) {
        presetSelect.value = (start || end) ? 'custom' : '';
    }
    filterTasks();
}

function clearDateFilter() {
    if (document.getElementById('filterDatePreset')) document.getElementById('filterDatePreset').value = '';
    if (document.getElementById('filterDateStart')) document.getElementById('filterDateStart').value = '';
    if (document.getElementById('filterDateEnd')) document.getElementById('filterDateEnd').value = '';
    filterTasks();
}

function getDatePresetRange(preset) {
    const now = new Date();
    const pad = n => String(n).padStart(2, '0');
    const toYMD = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

    if (!preset) return { start: '', end: '' };

    if (preset === 'today') {
        const todayStr = toYMD(now);
        return { start: todayStr, end: todayStr };
    }

    if (preset === 'yesterday') {
        const y = new Date(now);
        y.setDate(y.getDate() - 1);
        const yStr = toYMD(y);
        return { start: yStr, end: yStr };
    }

    if (preset === 'this_week') {
        const d = new Date(now);
        const day = d.getDay();
        const diffToMon = d.getDate() - day + (day === 0 ? -6 : 1);
        const monday = new Date(new Date(d).setDate(diffToMon));
        const sunday = new Date(new Date(monday).setDate(monday.getDate() + 6));
        return { start: toYMD(monday), end: toYMD(sunday) };
    }

    if (preset === 'last_week') {
        const d = new Date(now);
        const day = d.getDay();
        const diffToMon = d.getDate() - day + (day === 0 ? -6 : 1) - 7;
        const monday = new Date(new Date(d).setDate(diffToMon));
        const sunday = new Date(new Date(monday).setDate(monday.getDate() + 6));
        return { start: toYMD(monday), end: toYMD(sunday) };
    }

    if (preset === 'this_month') {
        const firstDay = new Date(now.getFullYear(), now.getMonth(), 1);
        const lastDay = new Date(now.getFullYear(), now.getMonth() + 1, 0);
        return { start: toYMD(firstDay), end: toYMD(lastDay) };
    }

    if (preset === 'last_month') {
        const firstDay = new Date(now.getFullYear(), now.getMonth() - 1, 1);
        const lastDay = new Date(now.getFullYear(), now.getMonth(), 0);
        return { start: toYMD(firstDay), end: toYMD(lastDay) };
    }

    if (preset === 'next_7_days') {
        const todayStr = toYMD(now);
        const next7 = new Date(now);
        next7.setDate(next7.getDate() + 7);
        return { start: todayStr, end: toYMD(next7) };
    }

    if (preset === 'next_30_days') {
        const todayStr = toYMD(now);
        const next30 = new Date(now);
        next30.setDate(next30.getDate() + 30);
        return { start: todayStr, end: toYMD(next30) };
    }

    return { start: '', end: '' };
}

function updateDateFilterUI() {
    const dateStart = document.getElementById('filterDateStart')?.value || '';
    const dateEnd = document.getElementById('filterDateEnd')?.value || '';
    const dateType = document.getElementById('filterDateType')?.value || 'due_date';
    const btnClear = document.getElementById('btnClearDateFilter');
    const badge = document.getElementById('filterDateBadge');
    const badgeText = document.getElementById('filterDateBadgeText');

    const hasFilter = Boolean(dateStart || dateEnd);

    if (btnClear) {
        if (hasFilter) {
            btnClear.classList.remove('hidden');
            btnClear.classList.add('inline-flex');
        } else {
            btnClear.classList.add('hidden');
            btnClear.classList.remove('inline-flex');
        }
    }

    if (badge && badgeText) {
        if (hasFilter) {
            const typeLabels = {
                'due_date': '📅 Entrega',
                'created_at': '✨ Criação',
                'completed_at': '✅ Conclusão'
            };
            const label = typeLabels[dateType] || '📅 Data';
            
            const toBR = s => s ? s.split('-').reverse().join('/') : '';
            let rangeText = '';
            if (dateStart && dateEnd) {
                rangeText = dateStart === dateEnd ? toBR(dateStart) : `${toBR(dateStart)} até ${toBR(dateEnd)}`;
            } else if (dateStart) {
                rangeText = `A partir de ${toBR(dateStart)}`;
            } else if (dateEnd) {
                rangeText = `Até ${toBR(dateEnd)}`;
            }

            badgeText.textContent = `${label}: ${rangeText}`;
            badge.classList.remove('hidden');
            badge.classList.add('inline-flex');
        } else {
            badge.classList.add('hidden');
            badge.classList.remove('inline-flex');
        }
    }
}

function setQuickFilter(status) {
    const statusSelect = document.getElementById('filterStatus');
    if (status === 'overdue') {
        statusSelect.value = ''; // Reset select
        state.filters.isOverdue = true;
    } else {
        statusSelect.value = status;
        state.filters.isOverdue = false;
    }
    renderAll();
}

// Ações de Modal e CRUD Runrun.it
function openNewTaskModal() {
    openRunrunCreateModal();
}

function editTask(id) {
    openRunrunDetailModal(id);
}

function closeTaskModal() {
    closeRunrunDetailModal();
    closeRunrunCreateModal();
}
window.loadTasks = fetchTasks;

async function saveTask(e) {
    if (e && e.preventDefault) e.preventDefault();
    
    const taskEl = document.getElementById('taskId');
    if (!taskEl) return;
    const id = taskEl.value;
    const isNew = !id;
    
    const originalTask = state.tasks.find(t => t.id == id) || {};
    
    // Merge original task data to prevent erasing fields not in this form (like checklist, tags, etc.)
    const payload = {
        ...originalTask,
        id: id ? id : undefined,
        title: document.getElementById('taskTitle')?.value || '',
        project_id: document.getElementById('taskProject')?.value || null,
        status: document.getElementById('taskStatus')?.value || 'not_started',
        priority: document.getElementById('taskPriority')?.value || 'medium',
        assigned_to: document.getElementById('taskAssignedTo')?.value || null,
        due_date: document.getElementById('taskDueDate')?.value || null,
        description: document.getElementById('taskDescription')?.value || '',
        time_tracked: document.getElementById('taskTimeTracked')?.value || 0,
        attachments: JSON.stringify(window.currentAttachments || [])
    };
    
    const action = isNew ? 'create' : 'update';
    
    try {
        const res = await fetch(`api_tasks.php?action=${action}`, {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        
        if (data.success) {
            closeTaskModal();
            fetchTasks(); // Reload global
            // Mostrar notificação toast
        } else {
            alert('Erro ao salvar: ' + data.message);
        }
    } catch (err) {
        console.error(err);
        alert('Erro de conexão ao salvar tarefa.');
    }
}

async function deleteTask(id) {
    if (!confirm('Tem certeza que deseja excluir esta tarefa?')) return;
    
    try {
        const res = await fetch('api_tasks.php?action=delete', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({id: id})
        });
        
        if ((await res.json()).success) {
            fetchTasks();
        } else {
            alert('Erro ao excluir.');
        }
    } catch (err) {
        alert('Erro ao excluir.');
    }
}

// === Timer (play/pause) de tarefas ===
function formatTrackedTime(totalSeconds) {
    const s = Math.max(0, parseInt(totalSeconds) || 0);
    const hours = Math.floor(s / 3600);
    const mins = Math.floor((s % 3600) / 60);
    return `${hours}h ${mins}m`;
}

function formatTrackedTimeLive(totalSeconds) {
    const s = Math.max(0, parseInt(totalSeconds) || 0);
    const hours = Math.floor(s / 3600);
    const mins = Math.floor((s % 3600) / 60);
    const secs = s % 60;
    if (hours > 0) {
        return `${hours}h ${String(mins).padStart(2, '0')}m ${String(secs).padStart(2, '0')}s`;
    }
    return `${mins}m ${String(secs).padStart(2, '0')}s`;
}

// Converte 'YYYY-MM-DD HH:MM:SS' (vindo do MySQL) em milissegundos, tratando como horário local
function mysqlDatetimeToMs(str) {
    if (!str) return null;
    return new Date(str.replace(' ', 'T')).getTime();
}

async function toggleTaskTimer(id) {
    const task = state.tasks.find(t => t.id == id);
    if (!task) return;

    const isRunning = !!task.current_timer_start;
    const action = isRunning ? 'pause' : 'start';

    try {
        const res = await fetch(`api_task_timer.php?action=${action}`, {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({task_id: id})
        });
        const data = await res.json();

        if (!data.success) {
            Swal.fire({icon: 'warning', title: 'Timer', text: data.message});
            return;
        }

        if (isRunning) {
            task.time_tracked = data.total_time;
            task.current_timer_start = null;
            task.current_timer_user_id = null;
        } else {
            task.time_tracked = data.total_time;
            task.current_timer_start = data.start_time;
            task.current_timer_user_id = window.currentUserId;
        }

        renderAll();
        if (document.getElementById('taskId') && document.getElementById('taskId').value == id) syncModalTimerUI(task);
    } catch (err) {
        console.error('Erro no timer:', err);
        Swal.fire({icon: 'error', title: 'Erro', text: 'Erro de conexão com o timer.'});
    }
}
window.toggleTaskTimer = toggleTaskTimer;

// Atualiza os contadores das tarefas com timer ativo a cada segundo (sem precisar recarregar do servidor)
function updateTimersUI() {
    state.tasks.forEach(t => {
        if (!t.current_timer_start) return;

        const startMs = mysqlDatetimeToMs(t.current_timer_start);
        if (!startMs) return;
        const elapsed = Math.max(0, Math.floor((Date.now() - startMs) / 1000));
        const liveTotal = (parseInt(t.time_tracked) || 0) + elapsed;
        const liveText = formatTrackedTimeLive(liveTotal);

        const rowDisplay = document.getElementById(`timerDisplay-${t.id}`);
        if (rowDisplay) rowDisplay.textContent = liveText;

        const kanbanDisplay = document.getElementById(`kanbanTimerDisplay-${t.id}`);
        if (kanbanDisplay) kanbanDisplay.textContent = liveText;

        const taskIdInput = document.getElementById('taskId');
        if (taskIdInput && taskIdInput.value == t.id) {
            const modalDisplay = document.getElementById('taskDetailTimerDisplay');
            if (modalDisplay) modalDisplay.textContent = liveText;
        }
    });
}

// Sincroniza o botão/texto do timer dentro do modal de edição com o estado atual da tarefa
function syncModalTimerUI(task) {
    const btn = document.getElementById('taskDetailTimer');
    const display = document.getElementById('taskDetailTimerDisplay');
    const input = document.getElementById('taskTimeTracked');
    if (!btn || !task) return;

    const isRunning = !!task.current_timer_start;

    btn.innerHTML = `<i class="fas ${isRunning ? 'fa-pause' : 'fa-play'} text-sm"></i>`;
    btn.classList.toggle('bg-red-600', isRunning);
    btn.classList.toggle('hover:bg-red-700', isRunning);
    btn.classList.toggle('bg-blue-600', !isRunning);
    btn.classList.toggle('hover:bg-blue-700', !isRunning);

    if (input) {
        input.disabled = isRunning;
        input.value = task.time_tracked || 0;
    }
    if (display) display.textContent = formatTrackedTime(task.time_tracked);
}
window.syncModalTimerUI = syncModalTimerUI;

// Drag and Drop Logic Global
window.isDragging = false;
window.drag = function(ev) {
    window.isDragging = true;
    window.draggedItem = ev.target;
    ev.dataTransfer.setData("text/plain", ev.target.dataset.taskId);
    ev.dataTransfer.effectAllowed = "move";
    setTimeout(() => ev.target.classList.add('dragging'), 0);
}

window.dragEnd = function(ev) {
    ev.target.classList.remove('dragging');
    document.querySelectorAll('.kanban-column').forEach(col => col.classList.remove('drag-over'));
    setTimeout(() => {
        window.isDragging = false;
        window.draggedItem = null;
    }, 150);
}

window.allowDrop = function(ev) {
    ev.preventDefault();
    const col = ev.target.closest('.kanban-column');
    if (col) col.classList.add('drag-over');
}

window.dragLeave = function(ev) {
    const col = ev.target.closest('.kanban-column');
    if (col && ev.relatedTarget && !col.contains(ev.relatedTarget)) {
        col.classList.remove('drag-over');
    }
}

window.drop = async function(ev) {
    ev.preventDefault();
    const col = ev.target.closest('.kanban-column');
    if (!col) return;
    
    col.classList.remove('drag-over');
    const taskId = ev.dataTransfer.getData("text/plain");
    const newStatus = col.dataset.status;
    
    if (window.draggedItem) {
        col.appendChild(window.draggedItem);
        
        const task = state.tasks.find(t => t.id == taskId);
        if (task && task.status !== newStatus) {
            const oldStatus = task.status;
            task.status = newStatus;

            // Se movida para Concluído, para o timer na interface imediatamente
            const isCompleted = (newStatus === 'completed' || (newStatus && newStatus.toLowerCase().includes('concluid')));
            if (isCompleted && task.current_timer_start) {
                task.current_timer_start = null;
                task.current_timer_user_id = null;
            }

            updateStats(); 
            
            try {
                const res = await fetch('api_tasks.php?action=move', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({id: taskId, status: newStatus, position: 0})
                });
                const data = await res.json();
                if (!data.success) throw new Error(data.message);

                // Recarrega do servidor para sincronizar tempo total consolidado
                if (isCompleted) {
                    fetchTasks();
                }
            } catch (err) {
                console.error(err);
                alert('Erro ao mover tarefa.');
                task.status = oldStatus; 
                renderAll(); 
            }
        }
        updateColumnCounters();
    }
}

function updateColumnCounters() {
    const tasks = getFilteredTasks();
    document.querySelectorAll('.count-badge[data-status]').forEach(badge => {
        const st = badge.dataset.status;
        const cnt = tasks.filter(t => t.status === st).length;
        badge.innerText = cnt;
    });
}

function populateStatusOptions() {
    const filterStatus = document.getElementById('filterStatus');
    const createStatus = document.getElementById('createTaskStatus');
    const detailStatus = document.getElementById('detailTaskStatus');

    const columns = state.kanbanColumns || [];
    if (columns.length === 0) return;

    if (filterStatus) {
        const curVal = filterStatus.value;
        let html = `
            <option value="">Todas (menos concluídas)</option>
            <option value="all">Todas (inclusive concluídas)</option>
        `;
        columns.forEach(col => {
            html += `<option value="${col.key_name}">${escapeHtml(col.label)}</option>`;
        });
        filterStatus.innerHTML = html;
        if (curVal) filterStatus.value = curVal;
    }

    if (createStatus) {
        const curVal = createStatus.value;
        createStatus.innerHTML = columns.map(col => `<option value="${col.key_name}">${escapeHtml(col.label)}</option>`).join('');
        if (curVal && columns.some(c => c.key_name === curVal)) {
            createStatus.value = curVal;
        }
    }

    if (detailStatus) {
        const curVal = detailStatus.value;
        detailStatus.innerHTML = columns.map(col => `<option value="${col.key_name}">${escapeHtml(col.label)}</option>`).join('');
        if (curVal && columns.some(c => c.key_name === curVal)) {
            detailStatus.value = curVal;
        }
    }
}

function openKanbanColumnsModal() {
    renderKanbanColumnsManagerList();
    resetColumnForm();
    document.getElementById('modalKanbanColumns').classList.remove('hidden');
}

function closeKanbanColumnsModal() {
    document.getElementById('modalKanbanColumns').classList.add('hidden');
}

function renderKanbanColumnsManagerList() {
    const list = document.getElementById('kanbanColumnsList');
    if (!list) return;

    const colorDots = {
        gray: 'bg-slate-400',
        slate: 'bg-slate-400',
        blue: 'bg-blue-500',
        emerald: 'bg-emerald-500',
        green: 'bg-emerald-500',
        amber: 'bg-amber-400',
        yellow: 'bg-amber-400',
        purple: 'bg-purple-500',
        rose: 'bg-rose-500',
        red: 'bg-rose-500',
        cyan: 'bg-cyan-500',
        indigo: 'bg-indigo-500',
        orange: 'bg-orange-500'
    };

    const columns = state.kanbanColumns || [];
    if (columns.length === 0) {
        list.innerHTML = '<p class="text-xs text-gray-500 text-center py-4">Nenhuma coluna configurada.</p>';
        return;
    }

    list.innerHTML = columns.map(col => {
        const dot = colorDots[col.color] || 'bg-blue-500';
        const isVisible = col.is_visible == 1;
        const taskCount = (state.tasks || []).filter(t => t.status === col.key_name).length;

        return `
            <div class="flex items-center justify-between p-2.5 rounded-xl border ${isVisible ? 'border-gray-200 bg-white shadow-2xs' : 'border-gray-100 bg-gray-50 opacity-60'} hover:border-blue-300 transition gap-3">
                <div class="flex items-center gap-2.5 min-w-0">
                    <span class="w-3 h-3 rounded-full ${dot} shrink-0"></span>
                    <div class="min-w-0">
                        <span class="text-xs font-bold text-gray-800 truncate block">${escapeHtml(col.label)}</span>
                        <span class="text-[10px] text-gray-400">${taskCount} tarefa(s) • ${col.is_system ? 'Etapa padrão' : 'Personalizada'}</span>
                    </div>
                </div>

                <div class="flex items-center gap-2.5 shrink-0">
                    <label class="inline-flex items-center cursor-pointer" title="${isVisible ? 'Clique para ocultar esta coluna' : 'Clique para exibir esta coluna'}">
                        <input type="checkbox" ${isVisible ? 'checked' : ''} onchange="toggleColumnVisibility('${col.key_name}', this.checked)" class="sr-only peer">
                        <div class="w-8 h-4 bg-gray-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-3 after:w-3 after:transition-all peer-checked:bg-blue-600 relative"></div>
                        <span class="ml-1.5 text-[11px] font-medium text-gray-600 select-none">${isVisible ? 'Visível' : 'Oculta'}</span>
                    </label>

                    ${!col.is_system ? `
                        <button type="button" onclick="editColumnInForm('${col.key_name}', '${escapeHtml(col.label).replace(/'/g, "\\'")}', '${col.color}')" class="p-1.5 text-gray-400 hover:text-blue-600 rounded-lg hover:bg-gray-100 transition" title="Editar nome/cor">
                            <i class="fas fa-pencil-alt text-xs"></i>
                        </button>
                        <button type="button" onclick="promptDeleteColumn('${col.key_name}', '${escapeHtml(col.label).replace(/'/g, "\\'")}', ${taskCount})" class="p-1.5 text-gray-400 hover:text-red-600 rounded-lg hover:bg-red-50 transition" title="Excluir coluna">
                            <i class="fas fa-trash-alt text-xs"></i>
                        </button>
                    ` : ''}
                </div>
            </div>
        `;
    }).join('');
}

async function toggleColumnVisibility(keyName, isVisible) {
    const col = (state.kanbanColumns || []).find(c => c.key_name === keyName);
    if (col) {
        col.is_visible = isVisible ? 1 : 0;
    }
    renderKanbanColumnsManagerList();
    renderKanbanView();

    try {
        await fetch('api_tasks.php?action=toggle_kanban_column_visibility', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ key_name: keyName, is_visible: isVisible ? 1 : 0 })
        });
    } catch (err) {
        console.error('Erro ao atualizar visibilidade:', err);
    }
}

async function quickHideColumn(keyName) {
    closeAllColumnMenus();
    const col = (state.kanbanColumns || []).find(c => c.key_name === keyName);
    if (!col) return;

    Swal.fire({
        title: 'Ocultar coluna?',
        text: `A coluna "${col.label}" será ocultada do Kanban. Você poderá reexibi-la quando quiser no botão "Colunas".`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#2563eb',
        cancelButtonColor: '#6b7280',
        confirmButtonText: 'Sim, ocultar',
        cancelButtonText: 'Cancelar'
    }).then(async (result) => {
        if (result.isConfirmed) {
            await toggleColumnVisibility(keyName, false);
            const Toast = Swal.mixin({
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 2000,
                timerProgressBar: true
            });
            Toast.fire({
                icon: 'info',
                title: `Coluna "${col.label}" ocultada`
            });
        }
    });
}

function openNewColumnModal() {
    openKanbanColumnsModal();
    document.getElementById('columnFormLabel').focus();
}

function openEditColumnModal(keyName, label, color) {
    closeAllColumnMenus();
    openKanbanColumnsModal();
    editColumnInForm(keyName, label, color);
}

function selectColumnColor(color) {
    document.getElementById('columnFormColor').value = color;
    document.querySelectorAll('.color-btn').forEach(btn => {
        if (btn.dataset.color === color) {
            btn.classList.add('ring-2', 'ring-blue-500', 'ring-offset-2');
        } else {
            btn.classList.remove('ring-2', 'ring-blue-500', 'ring-offset-2');
        }
    });
}

function editColumnInForm(keyName, label, color) {
    document.getElementById('columnFormKey').value = keyName;
    document.getElementById('columnFormLabel').value = label;
    document.getElementById('columnFormTitle').innerText = 'Editar Coluna';
    document.getElementById('btnSaveColumnText').innerText = 'Atualizar';
    document.getElementById('btnCancelEditColumn').classList.remove('hidden');
    selectColumnColor(color || 'blue');
    document.getElementById('columnFormLabel').focus();
}

function resetColumnForm() {
    document.getElementById('columnFormKey').value = '';
    document.getElementById('columnFormLabel').value = '';
    document.getElementById('columnFormTitle').innerText = 'Criar Nova Coluna';
    document.getElementById('btnSaveColumnText').innerText = 'Adicionar';
    document.getElementById('btnCancelEditColumn').classList.add('hidden');
    selectColumnColor('blue');
}

async function saveKanbanColumn(e) {
    e.preventDefault();
    const keyName = document.getElementById('columnFormKey').value.trim();
    const label = document.getElementById('columnFormLabel').value.trim();
    const color = document.getElementById('columnFormColor').value.trim() || 'blue';

    if (!label) return;

    const isEdit = !!keyName;
    const action = isEdit ? 'update_kanban_column' : 'create_kanban_column';
    const payload = isEdit ? { key_name: keyName, label, color } : { label, color };

    try {
        const res = await fetch(`api_tasks.php?action=${action}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.message || 'Erro ao salvar coluna');

        if (isEdit) {
            const col = (state.kanbanColumns || []).find(c => c.key_name === keyName);
            if (col) {
                col.label = label;
                col.color = color;
            }
        } else if (data.column) {
            state.kanbanColumns.push(data.column);
        }

        resetColumnForm();
        renderKanbanColumnsManagerList();
        populateStatusOptions();
        renderKanbanView();

        const Toast = Swal.mixin({
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 2000,
            timerProgressBar: true
        });
        Toast.fire({
            icon: 'success',
            title: isEdit ? 'Coluna atualizada!' : 'Nova coluna criada!'
        });
    } catch (err) {
        Swal.fire('Erro', err.message || 'Falha ao salvar coluna', 'error');
    }
}

async function promptDeleteColumn(keyName, label, taskCount) {
    closeAllColumnMenus();
    const otherColumns = (state.kanbanColumns || []).filter(c => c.key_name !== keyName);
    const fallbackOptions = otherColumns.map(c => `<option value="${c.key_name}">${escapeHtml(c.label)}</option>`).join('');

    let htmlMsg = `<p class="text-sm text-gray-600 mb-4">Tem certeza que deseja excluir a coluna <strong>"${label}"</strong>?</p>`;
    if (taskCount > 0) {
        htmlMsg += `
            <div class="p-3 bg-amber-50 rounded-xl border border-amber-200 text-left mb-3">
                <p class="text-xs font-semibold text-amber-800 mb-1"><i class="fas fa-exclamation-triangle mr-1"></i> Atenção: Existem ${taskCount} tarefa(s) nesta coluna.</p>
                <p class="text-xs text-amber-700">Para onde deseja mover essas tarefas antes de excluir?</p>
                <select id="swalFallbackStatus" class="mt-2 w-full px-3 py-1.5 text-xs border border-gray-300 rounded-lg bg-white">
                    ${fallbackOptions}
                </select>
            </div>
        `;
    }

    Swal.fire({
        title: 'Excluir Coluna?',
        html: htmlMsg,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#ef4444',
        cancelButtonColor: '#6b7280',
        confirmButtonText: 'Sim, excluir',
        cancelButtonText: 'Cancelar'
    }).then(async (result) => {
        if (result.isConfirmed) {
            const fallbackStatus = document.getElementById('swalFallbackStatus')?.value || 'not_started';
            try {
                const res = await fetch('api_tasks.php?action=delete_kanban_column', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ key_name: keyName, fallback_status: fallbackStatus })
                });
                const data = await res.json();
                if (!data.success) throw new Error(data.message || 'Erro ao excluir coluna');

                // Atualizar estado local
                state.kanbanColumns = state.kanbanColumns.filter(c => c.key_name !== keyName);
                if (taskCount > 0) {
                    state.tasks.forEach(t => {
                        if (t.status === keyName) t.status = fallbackStatus;
                    });
                }

                renderKanbanColumnsManagerList();
                populateStatusOptions();
                renderAll();
                updateStats();

                Swal.fire({
                    title: 'Excluída!',
                    text: `A coluna "${label}" foi removida com sucesso.`,
                    icon: 'success',
                    timer: 2000,
                    showConfirmButton: false
                });
            } catch (err) {
                Swal.fire('Erro', err.message || 'Falha ao excluir coluna', 'error');
            }
        }
    });
}

function toggleColumnMenu(e, keyName) {
    e.stopPropagation();
    const menu = document.getElementById(`menu-col-${keyName}`);
    const isHidden = menu ? menu.classList.contains('hidden') : true;
    closeAllColumnMenus();
    if (menu && isHidden) {
        menu.classList.remove('hidden');
    }
}

function closeAllColumnMenus() {
    document.querySelectorAll('[id^="menu-col-"]').forEach(el => el.classList.add('hidden'));
}

document.addEventListener('click', function(e) {
    if (!e.target.closest('.dropdown')) {
        closeAllColumnMenus();
    }
});

// Expose functions globally
window.editTask = editTask;
window.saveTask = saveTask;
window.deleteTask = deleteTask;
// === Attachment Logic ===
window.currentAttachments = [];

window.handleFileUpload = async function(input) {
    if (!input.files || input.files.length === 0) return;
    
    for (let i = 0; i < input.files.length; i++) {
        const file = input.files[i];
        const formData = new FormData();
        formData.append('file', file);
        
        try {
            const res = await fetch('api_upload.php', {
                method: 'POST',
                body: formData
            });
            const data = await res.json();
            
            if (data.success) {
                window.currentAttachments.push({
                    name: data.name,
                    url: data.url
                });
            } else {
                alert(`Erro ao enviar ${file.name}: ${data.message}`);
            }
        } catch (e) {
            console.error(e);
            alert(`Erro de conexão ao enviar ${file.name}`);
        }
    }
    
    window.renderAttachmentsList();
    input.value = ''; 
}

window.renderAttachmentsList = function() {
    const list = document.getElementById('attachmentsList');
    if (!list) return;
    if (!window.currentAttachments || !window.currentAttachments.length) {
        list.innerHTML = '<div class="text-xs text-gray-400 text-center py-2">Nenhum anexo</div>';
        return;
    }
    
    list.innerHTML = window.currentAttachments.map((att, index) => `
        <div class="flex items-center justify-between p-2 bg-gray-50 rounded border border-gray-200 mb-1">
            <div class="flex items-center overflow-hidden gap-2">
                <i class="fas fa-file text-gray-400"></i>
                <a href="${att.url}" target="_blank" class="text-xs text-blue-600 hover:underline truncate">${att.name}</a>
            </div>
            <button type="button" onclick="window.removeAttachment(${index})" class="text-red-400 hover:text-red-600 ml-2">
                <i class="fas fa-times"></i>
            </button>
        </div>
    `).join('');
}

window.removeAttachment = function(index) {
    if (confirm('Remover este anexo?')) {
        window.currentAttachments.splice(index, 1);
        window.renderAttachmentsList();
    }
}
</script>
<script src="js_task_runrun.js?v=<?= file_exists(__DIR__ . '/js_task_runrun.js') ? filemtime(__DIR__ . '/js_task_runrun.js') : time() ?>"></script>
