<!-- Modal Extrato e Relatório de Horas do Projeto -->
<div id="modalProjectTimesheet" class="hidden fixed inset-0 z-50 overflow-y-auto bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-3 sm:p-5">
    <div class="bg-white rounded-2xl shadow-2xl border border-gray-100 w-full max-w-5xl max-h-[92vh] flex flex-col overflow-hidden animate-fade-in print:max-h-none print:shadow-none print:border-none print:rounded-none">
        
        <!-- Cabeçalho do Modal (Oculto ou Adaptado para Impressão) -->
        <div class="px-6 py-4 bg-slate-900 text-white flex items-center justify-between shrink-0 print:bg-white print:text-black print:border-b-2 print:border-black print:px-0">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-blue-500/20 border border-blue-400/30 text-blue-400 flex items-center justify-center text-lg print:hidden">
                    <i class="fas fa-clock"></i>
                </div>
                <div>
                    <div class="flex items-center gap-2">
                        <span class="text-[11px] font-black uppercase tracking-wider text-blue-400 print:text-gray-500">3 Pixel Designer • Extrato de Horas</span>
                        <span id="tsProjectStatusBadge" class="text-[10px] px-2 py-0.5 rounded-full font-bold bg-slate-800 text-slate-300 border border-slate-700 print:hidden">Ativo</span>
                    </div>
                    <h2 class="text-lg sm:text-xl font-bold text-white print:text-2xl print:text-black" id="tsProjectTitle">Nome do Projeto</h2>
                    <p class="text-xs text-slate-400 print:text-sm print:text-gray-600">Cliente: <span id="tsClientTitle" class="text-slate-200 font-semibold print:text-black">-</span></p>
                </div>
            </div>

            <!-- Botões de Ação do Topo -->
            <div class="flex items-center gap-2 print:hidden">
                <button type="button" id="btnTimesheetBatchRate" onclick="promptBatchSetHourlyRate()" class="hidden px-3 py-1.5 bg-emerald-600 hover:bg-emerald-500 text-white rounded-lg text-xs font-semibold shadow-sm transition flex items-center gap-1.5" title="Definir taxa por hora retroativa para tarefas sem valor">
                    <i class="fas fa-coins"></i> <span>Definir Taxa/h</span>
                </button>
                <button type="button" onclick="printProjectTimesheet()" class="px-3 py-1.5 bg-blue-600 hover:bg-blue-500 text-white rounded-lg text-xs font-semibold shadow-sm transition flex items-center gap-1.5" title="Imprimir ou Salvar em PDF">
                    <i class="fas fa-print"></i> <span>Imprimir / PDF</span>
                </button>
                <button type="button" onclick="exportProjectTimesheetCSV()" class="px-3 py-1.5 bg-slate-800 hover:bg-slate-700 text-slate-200 rounded-lg text-xs font-semibold border border-slate-700 transition flex items-center gap-1.5" title="Exportar para Excel / CSV">
                    <i class="fas fa-file-csv"></i> <span>CSV</span>
                </button>
                <button type="button" onclick="closeProjectTimesheetModal()" class="w-8 h-8 rounded-lg hover:bg-slate-800 text-slate-400 hover:text-white flex items-center justify-center transition ml-1" title="Fechar">
                    <i class="fas fa-times text-base"></i>
                </button>
            </div>
        </div>

        <!-- Barra de Filtros (Oculta na Impressão) -->
        <div class="p-4 bg-gray-50 border-b border-gray-200 shrink-0 print:hidden">
            <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-12 gap-2.5 items-end">
                
                <!-- Período -->
                <div class="md:col-span-3">
                    <label class="block text-[11px] font-bold text-gray-500 uppercase tracking-wider mb-1">Período</label>
                    <select id="tsFilterPeriod" onchange="onTimesheetPeriodChange()" class="w-full text-xs rounded-lg border-gray-300 focus:ring-blue-500 focus:border-blue-500 bg-white py-1.5">
                        <option value="all">Todo o Projeto</option>
                        <option value="this_month">Este Mês</option>
                        <option value="last_month">Mês Anterior</option>
                        <option value="last_30">Últimos 30 Dias</option>
                        <option value="custom">Personalizado (De / Até)</option>
                    </select>
                </div>

                <!-- Datas Personalizadas (Exibidas se período = custom) -->
                <div class="md:col-span-3 hidden flex items-center gap-1.5" id="tsCustomDateBox">
                    <div class="flex-1">
                        <label class="block text-[10px] text-gray-500 mb-0.5">De</label>
                        <input type="date" id="tsFilterStartDate" onchange="fetchProjectTimesheetData()" class="w-full text-xs rounded-lg border-gray-300 py-1">
                    </div>
                    <div class="flex-1">
                        <label class="block text-[10px] text-gray-500 mb-0.5">Até</label>
                        <input type="date" id="tsFilterEndDate" onchange="fetchProjectTimesheetData()" class="w-full text-xs rounded-lg border-gray-300 py-1">
                    </div>
                </div>

                <!-- Colaborador -->
                <div class="md:col-span-3" id="tsCollabFilterCol">
                    <label class="block text-[11px] font-bold text-gray-500 uppercase tracking-wider mb-1">Colaborador</label>
                    <select id="tsFilterUser" onchange="fetchProjectTimesheetData()" class="w-full text-xs rounded-lg border-gray-300 focus:ring-blue-500 focus:border-blue-500 bg-white py-1.5">
                        <option value="">Todos os Colaboradores</option>
                    </select>
                </div>

                <!-- Busca por Tarefa / Descrição -->
                <div class="md:col-span-3">
                    <label class="block text-[11px] font-bold text-gray-500 uppercase tracking-wider mb-1">Buscar</label>
                    <div class="relative">
                        <i class="fas fa-search absolute left-2.5 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                        <input type="text" id="tsFilterSearch" oninput="applyTimesheetClientFilter()" placeholder="Buscar tarefa ou nota..." class="w-full pl-7 pr-2 text-xs rounded-lg border-gray-300 focus:ring-blue-500 focus:border-blue-500 py-1.5">
                    </div>
                </div>

                <!-- Botão Limpar / Atualizar -->
                <div class="md:col-span-3 flex items-center gap-1.5">
                    <button type="button" onclick="resetTimesheetFilters()" class="px-3 py-1.5 text-xs text-gray-600 hover:text-gray-900 bg-white border border-gray-200 rounded-lg hover:bg-gray-100 transition font-medium">
                        Limpar Filtros
                    </button>
                    <button type="button" onclick="fetchProjectTimesheetData()" class="px-3 py-1.5 text-xs text-blue-600 hover:text-blue-800 bg-blue-50 border border-blue-200 rounded-lg hover:bg-blue-100 transition font-medium flex items-center gap-1">
                        <i class="fas fa-sync-alt"></i> Atualizar
                    </button>
                </div>

            </div>
        </div>

        <!-- Banner com KPIs Resumo do Filtro -->
        <div class="px-6 py-3 bg-gradient-to-r from-blue-50/70 via-indigo-50/50 to-white border-b border-gray-200 grid grid-cols-2 sm:grid-cols-4 gap-3 shrink-0 print:bg-white print:border-b print:py-2">
            <div>
                <span class="text-[10px] font-bold uppercase tracking-wider text-gray-500">Horas no Período</span>
                <div class="text-xl font-black text-blue-700 flex items-baseline gap-1" id="tsKpiHours">
                    00h00
                    <span class="text-xs font-normal text-gray-500" id="tsKpiDecimal">0.0h</span>
                </div>
            </div>

            <div>
                <span class="text-[10px] font-bold uppercase tracking-wider text-gray-500">Lançamentos</span>
                <div class="text-xl font-black text-gray-800" id="tsKpiCount">
                    0 sessões
                </div>
            </div>

            <div id="tsKpiValueContainer" class="hidden">
                <span class="text-[10px] font-bold uppercase tracking-wider text-gray-500">Valor Apurado</span>
                <div class="text-xl font-black text-emerald-600" id="tsKpiValue">
                    R$ 0,00
                </div>
            </div>

            <div>
                <span class="text-[10px] font-bold uppercase tracking-wider text-gray-500">Período Selecionado</span>
                <div class="text-xs font-semibold text-gray-700 mt-1" id="tsKpiPeriodText">
                    Todo o projeto
                </div>
            </div>
        </div>

        <!-- Corpo com a Tabela de Registros -->
        <div class="flex-1 overflow-y-auto p-4 sm:p-6 print:overflow-visible print:p-0">
            <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white print:border-none">
                <table class="w-full text-left text-xs border-collapse">
                    <thead class="bg-gray-50 border-b border-gray-200 text-gray-600 uppercase text-[10px] font-bold tracking-wider print:bg-gray-100">
                        <tr>
                            <th class="px-4 py-3">Data / Início</th>
                            <th class="px-4 py-3">Tarefa / Demanda</th>
                            <th class="px-4 py-3">Colaborador</th>
                            <th class="px-4 py-3 text-center">Tipo</th>
                            <th class="px-4 py-3 text-right">Duração</th>
                            <th class="px-4 py-3 text-right hidden" id="thTimesheetValue">Valor</th>
                            <th class="px-4 py-3">Descrição / O que foi feito</th>
                        </tr>
                    </thead>
                    <tbody id="tsTableBody" class="divide-y divide-gray-100 text-gray-700">
                        <!-- Linhas geradas via JavaScript -->
                    </tbody>
                </table>
            </div>

            <!-- Estado Vazio -->
            <div id="tsEmptyState" class="hidden py-12 text-center text-gray-400">
                <div class="w-12 h-12 mx-auto rounded-full bg-gray-100 flex items-center justify-center text-gray-400 text-lg mb-2">
                    <i class="fas fa-calendar-times"></i>
                </div>
                <p class="font-bold text-gray-600 text-sm">Nenhum registro de horas encontrado</p>
                <p class="text-xs text-gray-400 mt-0.5">Tente alterar os filtros de período ou colaborador acima.</p>
            </div>
        </div>

        <!-- Rodapé do Modal (Oculto na Impressão) -->
        <div class="px-6 py-3 bg-gray-50 border-t border-gray-200 flex items-center justify-between shrink-0 print:hidden text-xs text-gray-500">
            <span id="tsFooterSummary">Exibindo todos os registros apurados</span>
            <button type="button" onclick="closeProjectTimesheetModal()" class="px-4 py-1.5 bg-gray-200 hover:bg-gray-300 text-gray-700 rounded-lg font-semibold transition">
                Fechar
            </button>
        </div>

        <!-- Rodapé Timbrado Exclusivo de Impressão -->
        <div class="hidden print:block border-t border-gray-300 pt-4 mt-6 text-[10px] text-gray-500">
            <div class="flex justify-between items-center mb-6">
                <span>Relatório gerado em <strong id="tsPrintDate">-</strong> pelo Painel 3 Pixel Designer</span>
                <span>Página 1 de 1</span>
            </div>
            <div class="grid grid-cols-2 gap-8 text-center pt-8 border-t border-dashed border-gray-300">
                <div>
                    <div class="border-t border-gray-400 w-48 mx-auto mb-1"></div>
                    <span class="font-semibold text-gray-700">3 Pixel Designer</span>
                    <p class="text-[9px] text-gray-400">Responsável Técnico</p>
                </div>
                <div>
                    <div class="border-t border-gray-400 w-48 mx-auto mb-1"></div>
                    <span class="font-semibold text-gray-700" id="tsPrintClientSignature">Cliente</span>
                    <p class="text-[9px] text-gray-400">De acordo com as horas executadas</p>
                </div>
            </div>
        </div>

    </div>
</div>

<style>
@media print {
    body * {
        visibility: hidden !important;
    }
    #modalProjectTimesheet, #modalProjectTimesheet * {
        visibility: visible !important;
    }
    #modalProjectTimesheet {
        position: absolute !important;
        left: 0 !important;
        top: 0 !important;
        width: 100% !important;
        background: white !important;
        padding: 0 !important;
        margin: 0 !important;
    }
}
</style>

<script>
// Estado do Modal de Extrato de Horas
const ProjectTimesheetState = {
    projectId: null,
    projectName: '',
    clientName: '',
    rawLogs: [],
    filteredLogs: [],
    hasBillableValue: false,
    canSeeFinancial: false
};

async function openProjectTimesheetModal(projId = null) {
    const targetProjId = projId || (typeof projectId !== 'undefined' ? projectId : null);
    if (!targetProjId) return;

    ProjectTimesheetState.projectId = targetProjId;
    const modal = document.getElementById('modalProjectTimesheet');
    if (modal) {
        modal.classList.remove('hidden');
        document.body.classList.add('overflow-hidden');
    }

    // Configurar datas padrão
    initTimesheetDates();

    // Carregar dados da API
    await fetchProjectTimesheetData();
}

function closeProjectTimesheetModal() {
    const modal = document.getElementById('modalProjectTimesheet');
    if (modal) {
        modal.classList.add('hidden');
        document.body.classList.remove('overflow-hidden');
    }
}

function initTimesheetDates() {
    const sel = document.getElementById('tsFilterPeriod');
    if (sel) sel.value = 'all';
    const customBox = document.getElementById('tsCustomDateBox');
    if (customBox) customBox.classList.add('hidden');
}

function onTimesheetPeriodChange() {
    const period = document.getElementById('tsFilterPeriod').value;
    const customBox = document.getElementById('tsCustomDateBox');
    const startInput = document.getElementById('tsFilterStartDate');
    const endInput = document.getElementById('tsFilterEndDate');

    const now = new Date();
    const todayStr = now.toISOString().split('T')[0];

    if (period === 'custom') {
        if (customBox) customBox.classList.remove('hidden');
        return;
    } else {
        if (customBox) customBox.classList.add('hidden');
    }

    if (period === 'this_month') {
        const firstDay = new Date(now.getFullYear(), now.getMonth(), 1).toISOString().split('T')[0];
        if (startInput) startInput.value = firstDay;
        if (endInput) endInput.value = todayStr;
    } else if (period === 'last_month') {
        const firstDayLast = new Date(now.getFullYear(), now.getMonth() - 1, 1).toISOString().split('T')[0];
        const lastDayLast = new Date(now.getFullYear(), now.getMonth(), 0).toISOString().split('T')[0];
        if (startInput) startInput.value = firstDayLast;
        if (endInput) endInput.value = lastDayLast;
    } else if (period === 'last_30') {
        const d30 = new Date();
        d30.setDate(d30.getDate() - 30);
        if (startInput) startInput.value = d30.toISOString().split('T')[0];
        if (endInput) endInput.value = todayStr;
    } else {
        // all
        if (startInput) startInput.value = '';
        if (endInput) endInput.value = '';
    }

    fetchProjectTimesheetData();
}

async function fetchProjectTimesheetData() {
    if (!ProjectTimesheetState.projectId) return;

    const period = document.getElementById('tsFilterPeriod')?.value || 'all';
    let start = '';
    let end = '';

    if (period === 'custom') {
        start = document.getElementById('tsFilterStartDate')?.value || '';
        end = document.getElementById('tsFilterEndDate')?.value || '';
    } else if (period !== 'all') {
        start = document.getElementById('tsFilterStartDate')?.value || '';
        end = document.getElementById('tsFilterEndDate')?.value || '';
    }

    const userId = document.getElementById('tsFilterUser')?.value || '';

    let url = `api_projects.php?action=get_project_timesheet&project_id=${ProjectTimesheetState.projectId}`;
    if (start) url += `&start_date=${encodeURIComponent(start)}`;
    if (end) url += `&end_date=${encodeURIComponent(end)}`;
    if (userId) url += `&user_id=${encodeURIComponent(userId)}`;

    try {
        const resp = await fetch(url);
        const data = await resp.json();

        if (data.success) {
            ProjectTimesheetState.rawLogs = data.logs || [];
            ProjectTimesheetState.canSeeFinancial = !!data.can_see_financial;
            ProjectTimesheetState.hasBillableValue = !!data.has_value;

            // Mostrar botão de taxa em lote se for Super Admin
            const btnBatch = document.getElementById('btnTimesheetBatchRate');
            if (btnBatch) {
                if (ProjectTimesheetState.canSeeFinancial) btnBatch.classList.remove('hidden');
                else btnBatch.classList.add('hidden');
            }

            // Popular select de colaboradores se estiver vazio
            populateTimesheetUsers(data.logs || []);

            // Renderizar tabela e totais
            applyTimesheetClientFilter();
        } else {
            console.error('Erro ao buscar timesheet:', data.message);
        }
    } catch (e) {
        console.error('Falha de rede ao buscar timesheet:', e);
    }
}

function populateTimesheetUsers(logs) {
    const sel = document.getElementById('tsFilterUser');
    if (!sel || sel.options.length > 1) return;

    const usersMap = new Map();
    logs.forEach(l => {
        if (l.user_id && l.user_name) {
            usersMap.set(Number(l.user_id), l.user_name);
        }
    });

    usersMap.forEach((name, id) => {
        const opt = document.createElement('option');
        opt.value = id;
        opt.textContent = name;
        sel.appendChild(opt);
    });
}

function applyTimesheetClientFilter() {
    const search = (document.getElementById('tsFilterSearch')?.value || '').toLowerCase().trim();
    const logs = ProjectTimesheetState.rawLogs || [];

    const filtered = logs.filter(l => {
        if (!search) return true;
        const taskTitle = (l.task_title || '').toLowerCase();
        const notes = (l.notes || '').toLowerCase();
        const userName = (l.user_name || '').toLowerCase();
        return taskTitle.includes(search) || notes.includes(search) || userName.includes(search);
    });

    ProjectTimesheetState.filteredLogs = filtered;
    renderTimesheetTable(filtered);
}

function renderTimesheetTable(logs) {
    const tbody = document.getElementById('tsTableBody');
    const emptyState = document.getElementById('tsEmptyState');
    const thVal = document.getElementById('thTimesheetValue');
    if (!tbody) return;

    const showFinancial = ProjectTimesheetState.canSeeFinancial && ProjectTimesheetState.hasBillableValue;
    if (thVal) {
        if (showFinancial) thVal.classList.remove('hidden');
        else thVal.classList.add('hidden');
    }

    if (logs.length === 0) {
        tbody.innerHTML = '';
        if (emptyState) emptyState.classList.remove('hidden');
        updateTimesheetKPIs(0, 0, 0);
        return;
    }

    if (emptyState) emptyState.classList.add('hidden');

    let totalSec = 0;
    let totalVal = 0;

    let html = '';
    logs.forEach(l => {
        const durSec = parseInt(l.duration_seconds || 0);
        totalSec += durSec;
        const durFormatted = l.duration_formatted || formatSecondsToBR(durSec);
        const val = parseFloat(l.value_calculated || 0);
        totalVal += val;

        const dateStr = l.start_time ? formatTimesheetDateTime(l.start_time) : '-';
        const uName = l.user_name || 'N/A';
        const uAvatar = l.user_avatar || `https://ui-avatars.com/api/?name=${encodeURIComponent(uName)}&background=0284c7&color=fff&size=24`;
        const entryBadge = l.entry_type === 'timer'
            ? '<span class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200">Timer</span>'
            : '<span class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">Manual</span>';

        const ratePerHour = parseFloat(l.hourly_rate || 0);
        const rateFormatted = ratePerHour > 0
            ? `<div>R$ ${val.toLocaleString('pt-BR', { minimumFractionDigits: 2 })}</div><div class="text-[9px] text-gray-400 font-normal">R$ ${ratePerHour.toFixed(2)}/h</div>`
            : `<span class="text-amber-600 font-normal text-[11px]" title="Tarefa sem taxa por hora definida">R$ 0,00</span>`;

        html += `
            <tr class="hover:bg-blue-50/40 transition">
                <td class="px-4 py-2.5 whitespace-nowrap text-gray-600 font-mono text-[11px]">${dateStr}</td>
                <td class="px-4 py-2.5">
                    <div class="font-semibold text-gray-900 flex items-center gap-1.5 cursor-pointer hover:text-blue-600 transition" onclick="openTimesheetTaskDetail(${l.task_id})" title="Clique para abrir detalhes da tarefa">
                        <span class="text-gray-400 font-mono text-[10px]">#${l.task_id}</span>
                        <span>${escapeHtml(l.task_title || 'Sem título')}</span>
                        <i class="fas fa-external-link-alt text-[9px] text-gray-300"></i>
                    </div>
                    <div class="text-[10px] text-gray-400 truncate">${escapeHtml(l.task_type || 'Ajustes')}</div>
                </td>
                <td class="px-4 py-2.5 whitespace-nowrap">
                    <div class="flex items-center gap-1.5">
                        <img src="${uAvatar}" class="w-5 h-5 rounded-full object-cover shrink-0" alt="">
                        <span class="font-medium text-gray-800">${escapeHtml(uName)}</span>
                    </div>
                </td>
                <td class="px-4 py-2.5 text-center whitespace-nowrap">${entryBadge}</td>
                <td class="px-4 py-2.5 text-right font-mono font-bold text-gray-900 whitespace-nowrap">${durFormatted}</td>
                ${showFinancial ? `<td class="px-4 py-2.5 text-right font-semibold text-emerald-600 whitespace-nowrap">${rateFormatted}</td>` : ''}
                <td class="px-4 py-2.5 text-gray-500 max-w-xs truncate" title="${escapeHtml(l.notes || '')}">
                    ${escapeHtml(l.notes || '-')}
                </td>
            </tr>
        `;
    });

    tbody.innerHTML = html;
    updateTimesheetKPIs(totalSec, logs.length, totalVal);
}

function updateTimesheetKPIs(totalSec, count, totalVal) {
    const hours = Math.floor(totalSec / 3600);
    const mins = Math.floor((totalSec % 3600) / 60);
    const decHours = (totalSec / 3600).toFixed(1);

    const kpiH = document.getElementById('tsKpiHours');
    if (kpiH) {
        kpiH.innerHTML = `${String(hours).padStart(2, '0')}h${String(mins).padStart(2, '0')} <span class="text-xs font-normal text-gray-500">${decHours}h</span>`;
    }

    const kpiCount = document.getElementById('tsKpiCount');
    if (kpiCount) kpiCount.textContent = `${count} ${count === 1 ? 'sessão' : 'sessões'}`;

    const kpiVal = document.getElementById('tsKpiValue');
    const kpiValCont = document.getElementById('tsKpiValueContainer');

    const showFinancial = ProjectTimesheetState.canSeeFinancial && ProjectTimesheetState.hasBillableValue;
    if (showFinancial && totalVal > 0) {
        if (kpiVal) kpiVal.textContent = 'R$ ' + totalVal.toLocaleString('pt-BR', { minimumFractionDigits: 2 });
        if (kpiValCont) kpiValCont.classList.remove('hidden');
    } else {
        if (kpiVal) kpiVal.textContent = 'R$ 0,00';
        if (kpiValCont) kpiValCont.classList.add('hidden');
    }

    const periodSel = document.getElementById('tsFilterPeriod');
    const periodText = document.getElementById('tsKpiPeriodText');
    if (periodText && periodSel) {
        periodText.textContent = periodSel.options[periodSel.selectedIndex]?.text || 'Período';
    }

    const footer = document.getElementById('tsFooterSummary');
    if (footer) {
        footer.textContent = `Total de ${count} lançamentos • ${hours}h ${mins}m registradas`;
    }
}

function resetTimesheetFilters() {
    initTimesheetDates();
    const userSel = document.getElementById('tsFilterUser');
    if (userSel) userSel.value = '';
    const search = document.getElementById('tsFilterSearch');
    if (search) search.value = '';
    fetchProjectTimesheetData();
}

function formatTimesheetDateTime(dtStr) {
    if (!dtStr) return '-';
    const parts = dtStr.split(/[- :]/);
    if (parts.length >= 5) {
        return `${parts[2]}/${parts[1]}/${parts[0]} ${parts[3]}:${parts[4]}`;
    }
    return dtStr;
}

function formatSecondsToBR(sec) {
    const h = Math.floor(sec / 3600);
    const m = Math.floor((sec % 3600) / 60);
    return `${String(h).padStart(2, '0')}h${String(m).padStart(2, '0')}`;
}

function printProjectTimesheet() {
    const pDate = document.getElementById('tsPrintDate');
    if (pDate) {
        pDate.textContent = new Date().toLocaleString('pt-BR');
    }
    const clientTitle = document.getElementById('tsClientTitle')?.textContent || '';
    const signClient = document.getElementById('tsPrintClientSignature');
    if (signClient) signClient.textContent = clientTitle || 'Cliente';

    window.print();
}

function exportProjectTimesheetCSV() {
    const logs = ProjectTimesheetState.filteredLogs || [];
    if (logs.length === 0) {
        alert('Nenhum registro para exportar.');
        return;
    }

    const showFinancial = ProjectTimesheetState.canSeeFinancial && ProjectTimesheetState.hasBillableValue;
    let header = ["ID", "Data", "Tarefa ID", "Tarefa", "Tipo", "Colaborador", "Duracao Segundos", "Duracao Formatada"];
    if (showFinancial) header.push("Valor R$");
    header.push("Notas", "Origem");

    let csv = header.join(";") + "\n";

    logs.forEach(l => {
        const line = [
            l.id,
            `"${l.start_time || ''}"`,
            l.task_id,
            `"${(l.task_title || '').replace(/"/g, '""')}"`,
            `"${l.task_type || ''}"`,
            `"${l.user_name || ''}"`,
            l.duration_seconds || 0,
            `"${l.duration_formatted || ''}"`
        ];
        if (showFinancial) {
            line.push((l.value_calculated || 0).toFixed(2));
        }
        line.push(
            `"${(l.notes || '').replace(/"/g, '""')}"`,
            `"${l.entry_type || ''}"`
        );
        csv += line.join(";") + "\n";
    });

    const blob = new Blob(["\uFEFF" + csv], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement("a");
    const url = URL.createObjectURL(blob);
    link.setAttribute("href", url);
    link.setAttribute("download", `extrato_horas_projeto_${ProjectTimesheetState.projectId}.csv`);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

function openTimesheetTaskDetail(taskId) {
    if (!taskId) return;
    if (typeof openRunrunTaskModal === 'function') {
        openRunrunTaskModal(taskId);
    }
}

async function promptBatchSetHourlyRate() {
    if (!ProjectTimesheetState.projectId) return;

    if (typeof Swal === 'undefined') {
        const val = prompt('Informe a Taxa/Hora (R$) para aplicar nas tarefas sem valor deste projeto:');
        if (!val || isNaN(parseFloat(val))) return;
        executeBatchSetHourlyRate(parseFloat(val));
        return;
    }

    const { value: rate } = await Swal.fire({
        title: 'Definir Taxa/Hora nas Tarefas',
        text: 'Informe o valor por hora (R$) para calcular o custo de todas as tarefas deste projeto que estão sem valor definido:',
        input: 'number',
        inputValue: '150',
        inputAttributes: {
            step: '0.01',
            min: '1',
            placeholder: 'Ex: 150.00'
        },
        showCancelButton: true,
        confirmButtonText: 'Aplicar e Recalcular Horas',
        cancelButtonText: 'Cancelar',
        confirmButtonColor: '#059669',
        inputValidator: (value) => {
            if (!value || parseFloat(value) <= 0) {
                return 'Informe um valor válido por hora maior que zero.';
            }
        }
    });

    if (rate) {
        await executeBatchSetHourlyRate(parseFloat(rate));
    }
}

async function executeBatchSetHourlyRate(hourlyRate) {
    try {
        const resp = await fetch('api_projects.php?action=batch_set_project_hourly_rate', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                project_id: ProjectTimesheetState.projectId,
                hourly_rate: hourlyRate,
                only_empty: true
            })
        });
        const data = await resp.json();
        if (data.success) {
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    icon: 'success',
                    title: 'Horas Recalculadas!',
                    text: data.message,
                    timer: 2500,
                    showConfirmButton: false
                });
            } else {
                alert(data.message);
            }
            await fetchProjectTimesheetData();
            if (typeof loadProjectHoursSummary === 'function') {
                loadProjectHoursSummary();
            }
        } else {
            if (typeof Swal !== 'undefined') Swal.fire('Erro', data.message || 'Falha ao aplicar taxa', 'error');
            else alert(data.message || 'Falha ao aplicar taxa');
        }
    } catch (e) {
        if (typeof Swal !== 'undefined') Swal.fire('Erro', 'Falha de comunicação com o servidor', 'error');
        else alert('Falha de comunicação com o servidor');
    }
}
</script>

