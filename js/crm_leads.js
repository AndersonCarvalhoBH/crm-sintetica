
// js/crm_leads.js

let kanbanColumns = [
    { key_name: 'new', label: 'Novo', color: 'blue', is_system: 1, is_visible: 1 },
    { key_name: 'contacted', label: 'Contatado', color: 'yellow', is_system: 1, is_visible: 1 },
    { key_name: 'qualified', label: 'Qualificado', color: 'purple', is_system: 1, is_visible: 1 },
    { key_name: 'proposal', label: 'Proposta', color: 'indigo', is_system: 1, is_visible: 1 },
    { key_name: 'negotiation', label: 'Negociação', color: 'orange', is_system: 1, is_visible: 1 },
    { key_name: 'won', label: 'Ganho', color: 'emerald', is_system: 1, is_visible: 1 },
    { key_name: 'lost', label: 'Perdido', color: 'rose', is_system: 1, is_visible: 1 }
];

const STATUS_LABELS = {
    'new': 'Novo',
    'contacted': 'Contatado',
    'qualified': 'Qualificado',
    'proposal': 'Proposta',
    'negotiation': 'Negociação',
    'won': 'Ganho (Convertido)',
    'lost': 'Perdido'
};

const STATUS_COLORS = {
    'new': 'bg-blue-100 text-blue-800 border-blue-200',
    'contacted': 'bg-yellow-100 text-yellow-800 border-yellow-200',
    'qualified': 'bg-purple-100 text-purple-800 border-purple-200',
    'proposal': 'bg-indigo-100 text-indigo-800 border-indigo-200',
    'negotiation': 'bg-orange-100 text-orange-800 border-orange-200',
    'won': 'bg-green-100 text-green-800 border-green-200',
    'lost': 'bg-red-100 text-red-800 border-red-200'
};

let leadsData = [];
let currentLeadId = null;

$(document).ready(function () {
    loadLeads();
    loadStats();
    initModals();

    $('#searchLead').on('keyup', function () {
        const term = $(this).val().toLowerCase();
        if (term.length > 2 || term.length === 0) {
            loadLeads(term);
        }
    });

    // Fechar menus de coluna ao clicar fora
    $(document).on('click', function (e) {
        if (!$(e.target).closest('.dropdown').length) {
            closeAllColumnMenus();
        }
    });

    $('.tab-btn').on('click', function () {
        // Handle visual tab switch
        const tab = $(this).data('tab');

        // Remove active class from all
        $('.tab-btn').removeClass('active-tab border-blue-500 text-blue-600').addClass('border-transparent text-gray-500');
        // Add to current
        $(this).addClass('active-tab border-blue-500 text-blue-600').removeClass('border-transparent text-gray-500');

        // Content
        $('.tab-content').addClass('hidden');
        $('#tab-' + tab).removeClass('hidden');

        // Load data if needed
        if (tab === 'proposals' && currentLeadId) loadLeadProposals(currentLeadId);
        if (tab === 'activity' && currentLeadId) loadLeadActivity(currentLeadId);
        if (tab === 'notes' && currentLeadId) loadLeadNotes(currentLeadId);
        if (tab === 'meetings' && currentLeadId) loadLeadMeetings(currentLeadId);
        if (tab === 'files' && currentLeadId) loadLeadFiles(currentLeadId);
    });
});

function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function loadLeads(search = '') {
    $.ajax({
        url: 'api_leads.php',
        method: 'GET',
        data: { action: 'list', search: search },
        dataType: 'json',
        success: function (response) {
            if (response.success) {
                leadsData = response.leads || [];
                if (response.kanban_columns && Array.isArray(response.kanban_columns) && response.kanban_columns.length > 0) {
                    kanbanColumns = response.kanban_columns;
                }
                populateStatusDropdowns();
                renderBoard(leadsData);
            }
        }
    });
}

function populateStatusDropdowns() {
    const sel = $('#newLeadStatus');
    if (!sel.length) return;
    const curVal = sel.val();
    const visibleCols = (kanbanColumns || []).filter(c => c.is_visible == 1);
    const colsToUse = visibleCols.length > 0 ? visibleCols : kanbanColumns;
    let html = '';
    colsToUse.forEach(c => {
        html += `<option value="${c.key_name}">${escapeHtml(c.label)}</option>`;
    });
    sel.html(html);
    if (curVal) sel.val(curVal);
}

function renderBoard(leads) {
    const board = $('#board');
    board.empty();

    const visibleCols = (kanbanColumns || []).filter(c => c.is_visible == 1);

    if (visibleCols.length === 0) {
        board.html(`
            <div class="w-full p-12 text-center bg-white rounded-2xl border border-dashed border-gray-300">
                <i class="fas fa-columns text-3xl text-gray-300 mb-3"></i>
                <h4 class="text-sm font-bold text-gray-700">Todas as colunas estão ocultas</h4>
                <p class="text-xs text-gray-500 mt-1">Clique em "Colunas" no topo para reexibir suas etapas do pipeline.</p>
                <button type="button" onclick="openLeadColumnsModal()" class="mt-4 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-semibold shadow-xs">
                    Gerenciar Colunas
                </button>
            </div>
        `);
        return;
    }

    visibleCols.forEach(col => {
        const colLeads = leads.filter(l => l.status === col.key_name);
        const count = colLeads.length;
        const dotColor = getStatusDotColor(col.color || col.key_name);

        const columnHtml = `
            <div class="flex flex-col h-full bg-gray-100 rounded-lg shrink-0 kanban-column border border-gray-200 shadow-sm overflow-hidden" data-status="${col.key_name}" id="col-wrapper-${col.key_name}">
                <div class="p-3 bg-white border-b border-gray-200 flex justify-between items-center sticky top-0 z-10">
                    <h3 class="font-bold text-gray-700 text-sm uppercase tracking-wider flex items-center min-w-0 pr-2">
                        <span class="w-2.5 h-2.5 rounded-full mr-2 ${dotColor} shrink-0"></span>
                        <span class="truncate" title="${escapeHtml(col.label)}">${escapeHtml(col.label)}</span>
                    </h3>
                    <div class="flex items-center gap-1.5 shrink-0">
                        <span class="bg-gray-100 text-gray-600 text-xs font-bold px-2 py-0.5 rounded-full count-badge">${count}</span>
                        
                        <div class="relative dropdown">
                            <button type="button" onclick="toggleColumnMenu(event, '${col.key_name}')" class="p-1 text-gray-400 hover:text-gray-700 rounded hover:bg-gray-50 transition" title="Opções da coluna">
                                <i class="fas fa-ellipsis-v text-xs"></i>
                            </button>
                            <div id="menu-col-${col.key_name}" class="hidden absolute right-0 mt-1 w-44 bg-white rounded-xl shadow-lg border border-gray-200 py-1 z-30 text-xs">
                                <button type="button" onclick="quickHideLeadColumn('${col.key_name}')" class="w-full text-left px-3 py-2 text-gray-700 hover:bg-gray-50 flex items-center gap-2">
                                    <i class="fas fa-eye-slash text-gray-400"></i> Ocultar Coluna
                                </button>
                                ${!col.is_system ? `
                                    <button type="button" onclick="openEditLeadColumnModal('${col.key_name}', '${escapeHtml(col.label).replace(/'/g, "\\'")}', '${col.color}')" class="w-full text-left px-3 py-2 text-gray-700 hover:bg-gray-50 flex items-center gap-2">
                                        <i class="fas fa-pencil-alt text-gray-400"></i> Editar Coluna
                                    </button>
                                    <div class="border-t border-gray-100 my-1"></div>
                                    <button type="button" onclick="promptDeleteLeadColumn('${col.key_name}', '${escapeHtml(col.label).replace(/'/g, "\\'")}', ${count})" class="w-full text-left px-3 py-2 text-red-600 hover:bg-red-50 flex items-center gap-2">
                                        <i class="fas fa-trash-alt text-red-400"></i> Excluir Coluna
                                    </button>
                                ` : ''}
                            </div>
                        </div>
                    </div>
                </div>
                <div class="flex-1 overflow-y-auto p-2 space-y-3 custom-scrollbar kanban-list" id="list-${col.key_name}" data-status="${col.key_name}">
                    ${colLeads.map(lead => renderCard(lead)).join('')}
                </div>
                <div class="p-2 border-t border-gray-200 bg-gray-50">
                    <button onclick="openNewLeadModal('${col.key_name}')" class="w-full py-1.5 text-xs font-medium text-gray-500 hover:text-blue-600 hover:bg-blue-50 rounded dashed border border-gray-300 hover:border-blue-300 transition-colors">
                        + Adicionar
                    </button>
                </div>
            </div>
        `;
        board.append(columnHtml);
    });

    initSortable();
}

function getStatusDotColor(val) {
    if (val === 'blue' || val === 'new') return 'bg-blue-500';
    if (val === 'yellow' || val === 'amber' || val === 'contacted') return 'bg-amber-400';
    if (val === 'purple' || val === 'qualified') return 'bg-purple-500';
    if (val === 'indigo' || val === 'proposal') return 'bg-indigo-500';
    if (val === 'orange' || val === 'negotiation') return 'bg-orange-500';
    if (val === 'green' || val === 'emerald' || val === 'won') return 'bg-emerald-500';
    if (val === 'red' || val === 'rose' || val === 'lost') return 'bg-rose-500';
    if (val === 'cyan') return 'bg-cyan-500';
    if (val === 'gray' || val === 'slate') return 'bg-slate-400';
    return 'bg-blue-500';
}

function getStatusLabel(status) {
    const col = (kanbanColumns || []).find(c => c.key_name === status);
    if (col) return col.label;
    return STATUS_LABELS[status] || status;
}

function renderCard(lead) {
    const valueFormatted = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(lead.value || 0);
    const dateFormatted = new Date(lead.created_at).toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' });
    const phone = lead.mobile_phone || lead.phone;
    let waLink = '';
    if (phone) {
        waLink = `https://wa.me/55${phone.replace(/\D/g, '')}`;
    }

    return `
        <div class="bg-white p-3 rounded-lg shadow-sm border border-gray-200 card-lead relative group" onclick="openLeadDetail(${lead.id})" data-id="${lead.id}">
            <div class="flex justify-between items-start mb-2">
                <span class="text-xs font-bold text-gray-500">#${lead.id}</span>
                <span class="text-xs text-gray-400">${dateFormatted}</span>
            </div>
            <h4 class="font-semibold text-gray-800 text-sm leading-tight mb-1 truncate">${lead.name}</h4>
            ${lead.company_name ? `<p class="text-xs text-gray-500 truncate mb-2"><i class="far fa-building mr-1"></i>${lead.company_name}</p>` : ''}
            <div class="flex items-center justify-between mt-3">
                <span class="text-xs font-medium text-gray-700 bg-gray-100 px-2 py-1 rounded">${valueFormatted}</span>
                <div class="flex items-center space-x-2">
                    ${waLink ? `<a href="${waLink}" target="_blank" onclick="event.stopPropagation()" class="text-green-500 hover:text-green-600 transition-colors transform hover:scale-110"><i class="fab fa-whatsapp text-lg"></i></a>` : ''}
                    ${lead.assigned_to_name ? `<div class="w-6 h-6 rounded-full bg-blue-100 text-blue-600 flex items-center justify-center text-xs font-bold">${lead.assigned_to_name.substring(0, 2).toUpperCase()}</div>` : ''}
                </div>
            </div>
        </div>
    `;
}

function initSortable() {
    const visibleCols = (kanbanColumns || []).filter(c => c.is_visible == 1);
    visibleCols.forEach(col => {
        const list = document.getElementById(`list-${col.key_name}`);
        if (list) {
            new Sortable(list, {
                group: 'leads',
                animation: 150,
                ghostClass: 'ghost-card',
                onEnd: function (evt) {
                    const itemEl = evt.item;
                    const newStatus = evt.to.getAttribute('data-status');
                    const oldStatus = evt.from.getAttribute('data-status');
                    const leadId = itemEl.getAttribute('data-id');
                    if (newStatus !== oldStatus) {
                        updateLeadStatus(leadId, newStatus);
                    }
                }
            });
        }
    });
}

function updateLeadStatus(id, newStatus) {
    if (newStatus === 'won') confirmConversion(id);
    $.ajax({
        url: 'api_leads.php?action=update',
        method: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({ id: id, status: newStatus }),
        success: function (response) {
            if (!response.success) loadLeads();
            else {
                const lead = leadsData.find(l => l.id == id);
                if (lead) lead.status = newStatus;
                loadLeads();
                loadStats();
            }
        }
    });
}

function openLeadDetail(id) {
    Swal.showLoading();
    $.ajax({
        url: 'api_leads.php',
        method: 'GET',
        data: { action: 'get', id: id },
        dataType: 'json',
        success: function (response) {
            Swal.close();
            if (response.success) {
                const lead = response.lead;
                currentLeadId = lead.id;
                populateViewModal(lead);
                $('#modalLeadDetail').removeClass('hidden');

                // Load default tab (Profile) data? already in populateViewModal
                // Switch to Profile Tab
                $('[data-tab="profile"]').click();
            }
        }
    });
}

function populateViewModal(lead) {
    $('#viewLeadName').text(lead.name);
    $('#viewLeadId').text('#' + lead.id);
    $('#viewLeadValue').text(new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(lead.value || 0));
    $('#viewLeadCreated').text(new Date(lead.created_at).toLocaleDateString('pt-BR'));
    $('#viewLeadStatusLabel').text(getStatusLabel(lead.status));
    $('#viewLeadStatusColor').attr('class', 'w-3 h-3 rounded-full mr-2 ' + getStatusDotColor(lead.status));

    // Fields
    $('#viewLeadNameTable').text(lead.name);
    $('#viewLeadCompany').text(lead.company_name || '--');
    $('#viewLeadEmail').text(lead.email || '--').attr('href', lead.email ? 'mailto:' + lead.email : '#');
    $('#viewLeadPhone').text(lead.phone || lead.mobile_phone || '--');
    $('#viewLeadWebsite').text(lead.website || '--').attr('href', lead.website ? (lead.website.startsWith('http') ? lead.website : 'http://' + lead.website) : '#');
    $('#viewLeadSource').text(lead.source || '--');
    $('#viewLeadAssigned').text(lead.assigned_to_name || '--');
    $('#viewLeadAddress').text(lead.address || '--');
    let loc = []; if (lead.city) loc.push(lead.city); if (lead.state) loc.push(lead.state);
    $('#viewLeadCityState').text(loc.length ? loc.join('/') : '--');
    $('#viewLeadDescription').text(lead.notes || '--');

    if (lead.files && lead.files.length > 0) {
        $('#filesCountBadge').text(lead.files.length).removeClass('hidden');
    } else {
        $('#filesCountBadge').addClass('hidden');
    }
}

// --- TAB LOADERS ---

function loadLeadProposals(id) {
    $('#viewLeadProposalsList').html('<p class="text-gray-500">Carregando...</p>');

    $.ajax({
        url: 'api_documents.php',
        method: 'GET',
        data: { action: 'list', type: 'proposal', lead_id: id },
        dataType: 'json',
        success: function (response) {
            if (response.success) {
                renderProposals(response.documents);
            } else {
                $('#viewLeadProposalsList').html('<p class="text-red-500">Erro ao carregar propostas.</p>');
            }
        }
    });
}

function renderProposals(docs) {
    const list = $('#viewLeadProposalsList');
    list.empty();

    if (!docs || docs.length === 0) {
        list.html('<div class="text-center py-8 text-gray-500">Nenhuma proposta encontrada.</div>');
        return;
    }

    docs.forEach(doc => {
        const date = new Date(doc.created_at).toLocaleDateString('pt-BR');
        const val = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(doc.value);
        let statusBadge = '<span class="px-2 py-1 bg-gray-100 text-gray-600 rounded text-xs">Rascunho</span>';
        if (doc.status == 'sent') statusBadge = '<span class="px-2 py-1 bg-blue-100 text-blue-600 rounded text-xs">Enviado</span>';
        if (doc.status == 'accepted') statusBadge = '<span class="px-2 py-1 bg-green-100 text-green-600 rounded text-xs">Aceito</span>';
        if (doc.status == 'rejected') statusBadge = '<span class="px-2 py-1 bg-red-100 text-red-600 rounded text-xs">Recusado</span>';

        const html = `
            <div class="bg-white p-4 rounded-lg border border-gray-200 shadow-sm flex justify-between items-center hover:bg-gray-50 transition-colors">
                <div>
                    <h4 class="font-bold text-gray-800 text-sm mb-1">${doc.title}</h4>
                    <div class="text-xs text-gray-500 flex items-center space-x-3">
                        <span><i class="far fa-calendar-alt mr-1"></i> ${date}</span>
                        <span><i class="fas fa-tag mr-1"></i> ${val}</span>
                    </div>
                </div>
                <div class="flex items-center space-x-4">
                    ${statusBadge}
                    <div class="flex items-center space-x-2">
                        <a href="document_edit.php?id=${doc.id}" class="text-blue-600 hover:text-blue-800 p-1" title="Editar"><i class="fas fa-edit"></i></a>
                        <a href="view_document.php?h=${doc.hash || ''}" target="_blank" class="text-gray-500 hover:text-gray-700 p-1" title="Visualizar Link Público"><i class="fas fa-external-link-alt"></i></a>
                        <button onclick="deleteProposal(${doc.id})" class="text-red-500 hover:text-red-700 p-1" title="Excluir"><i class="fas fa-trash-alt"></i></button>
                    </div>
                </div>
            </div>
        `;
        list.append(html);
    });
}

function deleteProposal(id) {
    Swal.fire({
        title: 'Excluir Proposta',
        text: 'Tem certeza que deseja excluir esta proposta? Esta ação não pode ser desfeita.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'Sim, excluir',
        cancelButtonText: 'Cancelar'
    }).then((result) => {
        if (result.isConfirmed) {
            $.ajax({
                url: 'api_documents.php?action=delete',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ id: id }),
                success: function (res) {
                    if (res.success) {
                        Swal.fire('Excluído!', 'A proposta foi removida.', 'success');
                        loadLeadProposals(currentLeadId);
                    } else {
                        Swal.fire('Erro', res.message, 'error');
                    }
                }
            });
        }
    });
}

function loadLeadMeetings(id) {
    const list = $('#viewLeadMeetingsList');
    list.html('<div class="text-center py-8"><i class="fas fa-spinner fa-spin text-gray-400 text-3xl"></i></div>');

    $.get('api_calendar.php', { action: 'get_meetings', lead_id: id }, function (res) {
        list.empty();
        if (res.success && res.meetings.length > 0) {
            res.meetings.forEach(meet => {
                const date = new Date(meet.start_time).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' });
                const end = new Date(meet.end_time).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });

                let badgeClass = 'bg-blue-100 text-blue-700';
                if (meet.status === 'completed') badgeClass = 'bg-green-100 text-green-700';
                if (meet.status === 'canceled') badgeClass = 'bg-red-100 text-red-700';

                const html = `
                    <div class="bg-gray-50 p-4 rounded-xl border border-gray-100 hover:border-blue-200 transition shadow-sm group">
                        <div class="flex justify-between items-start">
                            <div>
                                <h4 class="font-bold text-gray-800 mb-1">${meet.title}</h4>
                                <div class="text-sm text-gray-600 flex flex-wrap gap-x-4">
                                    <span><i class="far fa-calendar-alt mr-1"></i> ${date} - ${end}</span>
                                    <span><i class="far fa-user mr-1"></i> Por: ${meet.organizer_name}</span>
                                </div>
                            </div>
                            <span class="px-2 py-1 rounded-full text-xs font-bold ${badgeClass}">${meet.status.toUpperCase()}</span>
                        </div>
                        <div class="mt-4 flex gap-2">
                             <a href="${meet.meet_link}" target="_blank" class="flex-1 bg-red-600 hover:bg-red-700 text-white text-xs font-bold py-2 px-3 rounded-lg text-center transition">
                                <i class="fab fa-google mr-1"></i> ENTRAR NO MEET
                             </a>
                             <a href="https://calendar.google.com/calendar/r/eventedit/${meet.google_event_id}" target="_blank" class="bg-white border border-gray-200 hover:bg-gray-50 text-gray-600 text-xs font-bold py-2 px-3 rounded-lg transition" title="Ver no Google Calendar">
                                <i class="far fa-calendar-check"></i>
                             </a>
                        </div>
                    </div>
                `;
                list.append(html);
            });
        } else {
            list.html('<div class="text-center py-12 text-gray-500"><i class="fas fa-video-slash text-3xl mb-3 block opacity-20"></i>Nenhuma reunião agendada para este lead.</div>');
        }
    });
}
function loadLeadNotes(id) {
    // Re-fetch lead to get latest interactions
    $.get('api_leads.php', { action: 'get', id: id }, function (res) {
        if (res.success && res.lead.interactions) {
            renderNotes(res.lead.interactions);
        }
    }, 'json');
}

function renderNotes(list) {
    const container = $('#viewLeadNotesList');
    container.empty();
    const notes = list.filter(i => i.type === 'note');

    if (notes.length === 0) {
        container.html('<p class="text-gray-400 text-sm text-center">Nenhuma nota registrada.</p>');
        return;
    }

    notes.forEach(item => {
        const date = new Date(item.created_at).toLocaleString('pt-BR');
        const user = item.user_name || 'Sistema';
        container.append(`
            <div class="bg-white p-3 rounded shadow-sm border border-gray-100">
                <div class="flex justify-between items-center mb-1">
                    <span class="font-bold text-xs text-blue-600">${user}</span>
                    <span class="text-xs text-gray-400">${date}</span>
                </div>
                <p class="text-gray-700 text-sm whitespace-pre-wrap">${item.description}</p>
            </div>
        `);
    });
}

function loadLeadActivity(id) {
    $.get('api_leads.php', { action: 'get', id: id }, function (res) {
        if (res.success && res.lead.interactions) {
            renderActivity(res.lead.interactions);
        }
    }, 'json');
}

function renderActivity(list) {
    const container = $('#viewLeadActivityList');
    container.empty();

    if (list.length === 0) {
        container.html('<p class="text-gray-400 text-sm">Histórico vazio.</p>');
        return;
    }

    list.forEach(item => {
        const date = new Date(item.created_at).toLocaleString('pt-BR');
        const user = item.user_name || 'Sistema';
        let icon = '<i class="fas fa-sticky-note bg-blue-100 text-blue-600 p-1 rounded-full text-xs"></i>';
        if (item.type === 'status') icon = '<i class="fas fa-exchange-alt bg-purple-100 text-purple-600 p-1 rounded-full text-xs"></i>';

        container.append(`
            <div class="relative flex items-start space-x-3 pb-6 border-l-2 border-gray-100 last:border-0 pl-4" style="margin-left: -1px;">
                <div class="absolute -left-[9px] top-1 bg-white">
                    ${icon}
                </div>
                <div>
                     <p class="text-sm text-gray-800">${item.description}</p>
                     <div class="text-xs text-gray-400 mt-1">
                        ${user} - ${date}
                     </div>
                </div>
            </div>
        `);
    });
}

function addInteraction() {
    const desc = $('#newInteractionNote').val();
    if (!desc.trim()) return;

    $.ajax({
        url: 'api_leads.php?action=add_interaction',
        method: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({ lead_id: currentLeadId, description: desc, type: 'note' }),
        success: function (res) {
            if (res.success) {
                $('#newInteractionNote').val('');
                loadLeadNotes(currentLeadId);
                Swal.fire({ position: 'top-end', icon: 'success', title: 'Nota adicionada', showConfirmButton: false, timer: 1000, toast: true });
            }
        }
    });
}

function createNewProposalForLead() {
    $.get('api_documents.php', { action: 'list_templates', type: 'proposal' }, function (tplRes) {
        if (tplRes.success && tplRes.templates && tplRes.templates.length > 0) {
            let options = {};
            tplRes.templates.forEach(tpl => {
                options[tpl.id] = tpl.name;
            });

            Swal.fire({
                title: 'Selecione um Modelo',
                input: 'select',
                inputOptions: options,
                inputPlaceholder: 'Escolha o modelo da proposta',
                showCancelButton: true,
                confirmButtonText: 'Criar Proposta',
                cancelButtonText: 'Cancelar',
                inputValidator: (value) => {
                    return new Promise((resolve) => {
                        if (value) {
                            resolve();
                        } else {
                            resolve('Você precisa selecionar um modelo.');
                        }
                    });
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    createProposalAPI(result.value);
                }
            });
        } else {
            Swal.fire({
                title: 'Nenhum Modelo Encontrado',
                text: 'Não existem modelos de proposta cadastrados. Deseja criar uma proposta em branco?',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sim, criar em branco',
                cancelButtonText: 'Cancelar'
            }).then((result) => {
                if (result.isConfirmed) {
                    createProposalAPI(0);
                }
            });
        }
    }, 'json');
}

function createProposalAPI(templateId) {
    Swal.showLoading();
    $.ajax({
        url: 'api_documents.php?action=create',
        method: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({
            type: 'proposal',
            target_type: 'lead',
            target_id: currentLeadId,
            template_id: templateId
        }),
        success: function (res) {
            if (res.success) {
                window.location.href = 'document_edit.php?id=' + res.id;
            } else {
                Swal.fire('Erro', res.message, 'error');
            }
        },
        error: function () {
            Swal.fire('Erro', 'Falha ao criar proposta.', 'error');
        }
    });
}

// Global Exports
window.openNewLeadModal = openNewLeadModal;
window.openLeadDetail = openLeadDetail;
window.editLeadFromView = editLeadFromView;
window.convertLeadFromView = convertLeadFromView;
window.switchTab = switchTab;
window.addInteraction = addInteraction;
window.loadLeadProposals = loadLeadProposals;
window.loadLeadMeetings = loadLeadMeetings;
window.loadLeadActivity = loadLeadActivity;
window.loadLeadFiles = loadLeadFiles;
window.uploadFileToLead = uploadFileToLead;
window.deleteLeadFile = deleteLeadFile;
window.createNewProposalForLead = createNewProposalForLead;
window.deleteProposal = deleteProposal;
window.openMeetScheduleForLead = openMeetScheduleForLead;

function loadLeadFiles(id) {
    const list = $('#viewLeadFilesList');
    list.html('<div class="text-center py-6"><i class="fas fa-spinner fa-spin text-blue-500 text-2xl"></i><p class="text-xs text-gray-500 mt-2">Carregando arquivos...</p></div>');

    $.ajax({
        url: 'api_leads.php',
        method: 'GET',
        data: { action: 'list_files', lead_id: id },
        dataType: 'json',
        success: function (res) {
            if (res.success && res.files) {
                renderFilesList(res.files);
                if (res.files.length > 0) {
                    $('#filesCountBadge').text(res.files.length).removeClass('hidden');
                } else {
                    $('#filesCountBadge').addClass('hidden');
                }
            } else {
                list.html('<div class="text-center py-6 text-red-500 text-xs">Erro ao carregar arquivos.</div>');
            }
        },
        error: function () {
            list.html('<div class="text-center py-6 text-red-500 text-xs">Erro de conexão ao carregar arquivos.</div>');
        }
    });
}

function renderFilesList(files) {
    const list = $('#viewLeadFilesList');
    list.empty();

    if (!files || files.length === 0) {
        list.html('<div class="text-center py-8 text-gray-400 text-xs"><i class="fas fa-paperclip text-3xl mb-2 block opacity-30"></i>Nenhum arquivo anexado a este lead.</div>');
        return;
    }

    files.forEach(file => {
        const ext = file.original_filename.split('.').pop().toLowerCase();
        let iconHtml = '<i class="fas fa-file text-gray-400 text-2xl"></i>';
        
        if (['pdf'].includes(ext)) {
            iconHtml = '<i class="fas fa-file-pdf text-red-500 text-2xl"></i>';
        } else if (['doc', 'docx'].includes(ext)) {
            iconHtml = '<i class="fas fa-file-word text-blue-500 text-2xl"></i>';
        } else if (['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(ext)) {
            iconHtml = '<i class="fas fa-file-image text-green-500 text-2xl"></i>';
        } else if (['txt'].includes(ext)) {
            iconHtml = '<i class="fas fa-file-alt text-gray-500 text-2xl"></i>';
        } else if (['xls', 'xlsx', 'csv'].includes(ext)) {
            iconHtml = '<i class="fas fa-file-excel text-emerald-600 text-2xl"></i>';
        } else if (['zip', 'rar'].includes(ext)) {
            iconHtml = '<i class="fas fa-file-archive text-amber-500 text-2xl"></i>';
        }

        let sizeFormatted = file.file_size + ' B';
        if (file.file_size > 1024 * 1024) {
            sizeFormatted = (file.file_size / (1024 * 1024)).toFixed(2) + ' MB';
        } else if (file.file_size > 1024) {
            sizeFormatted = (file.file_size / 1024).toFixed(1) + ' KB';
        }

        const dateFormatted = new Date(file.created_at).toLocaleString('pt-BR');
        const author = file.uploaded_by_name || 'Usuário';

        const fileHtml = `
            <div class="bg-gray-50 p-3 rounded-lg border border-gray-200 flex items-center justify-between hover:bg-gray-100 transition-colors">
                <div class="flex items-center space-x-3 overflow-hidden">
                    <div class="shrink-0">${iconHtml}</div>
                    <div class="min-w-0">
                        <a href="${file.file_path}" target="_blank" class="font-semibold text-gray-800 text-xs hover:text-blue-600 truncate block" title="${file.original_filename}">${file.original_filename}</a>
                        <div class="text-[11px] text-gray-400 flex items-center space-x-2">
                            <span>${sizeFormatted}</span>
                            <span>•</span>
                            <span>${author}</span>
                            <span>•</span>
                            <span>${dateFormatted}</span>
                        </div>
                    </div>
                </div>
                <div class="flex items-center space-x-2 shrink-0">
                    <a href="${file.file_path}" target="_blank" download class="p-1.5 text-blue-600 hover:text-blue-800 rounded hover:bg-blue-50 transition-colors" title="Baixar">
                        <i class="fas fa-download"></i>
                    </a>
                    <button onclick="deleteLeadFile(${file.id})" class="p-1.5 text-red-500 hover:text-red-700 rounded hover:bg-red-50 transition-colors" title="Excluir">
                        <i class="fas fa-trash-alt"></i>
                    </button>
                </div>
            </div>
        `;
        list.append(fileHtml);
    });
}

function uploadFileToLead(e) {
    e.preventDefault();
    if (!currentLeadId) return;

    const input = document.getElementById('detailLeadFileInput');
    if (!input.files || input.files.length === 0) return;

    const btn = $('#btnUploadLeadFile');
    const originalText = btn.html();
    btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1.5"></i> Enviando...');

    const formData = new FormData();
    formData.append('lead_id', currentLeadId);
    for (let i = 0; i < input.files.length; i++) {
        formData.append('files[]', input.files[i]);
    }

    $.ajax({
        url: 'api_leads.php?action=upload_file',
        method: 'POST',
        data: formData,
        processData: false,
        contentType: false,
        dataType: 'json',
        success: function (res) {
            if (res.success) {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: res.message || 'Arquivo(s) enviado(s)!',
                    showConfirmButton: false,
                    timer: 1500
                });
                $('#formLeadUploadFile')[0].reset();
                loadLeadFiles(currentLeadId);
            } else {
                Swal.fire('Erro', res.message || 'Falha ao enviar arquivo', 'error');
            }
        },
        error: function () {
            Swal.fire('Erro', 'Erro de conexão ao enviar arquivo.', 'error');
        },
        complete: function () {
            btn.prop('disabled', false).html(originalText);
        }
    });
}

function deleteLeadFile(fileId) {
    Swal.fire({
        title: 'Excluir Arquivo',
        text: 'Tem certeza que deseja remover este anexo?',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'Sim, excluir',
        cancelButtonText: 'Cancelar'
    }).then((result) => {
        if (result.isConfirmed) {
            $.ajax({
                url: 'api_leads.php?action=delete_file',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ file_id: fileId }),
                dataType: 'json',
                success: function (res) {
                    if (res.success) {
                        Swal.fire({
                            toast: true,
                            position: 'top-end',
                            icon: 'success',
                            title: 'Arquivo excluído',
                            showConfirmButton: false,
                            timer: 1200
                        });
                        loadLeadFiles(currentLeadId);
                    } else {
                        Swal.fire('Erro', res.message, 'error');
                    }
                }
            });
        }
    });
}

function openMeetScheduleForLead() {
    if (!currentLeadId) return;
    const lead = leadsData.find(l => l.id == currentLeadId);
    let name = '';
    let email = '';

    if (lead) {
        name = lead.name;
        email = lead.email;
    } else {
        name = $('#viewLeadName').text();
        email = $('#viewLeadEmail').text();
    }

    if (typeof openScheduleMeetingModal === 'function') {
        openScheduleMeetingModal('lead', currentLeadId, name, email);
    }
}

function switchTab(tab) { /* dummy definition if needed, mostly handled by event */ }
function openNewLeadModal(status = 'new', lead = null) {
    // Basic logic repeated from previous Step 1911, simplified
    $('#formNewLead')[0].reset();
    $('#newLeadStatus').val(status);
    if (lead) {
        $('#leadId').val(lead.id);
        $('#modalLeadTitle').text('Editar Lead #' + lead.id);
        $('#leadNameInput').val(lead.name);
        $('#leadEmailInput').val(lead.email);
        $('#leadPhoneInput').val(lead.phone || lead.mobile_phone);
        $('#leadValue').val(new Intl.NumberFormat('pt-BR', { minimumFractionDigits: 2 }).format(lead.value || 0));
        $('#leadCompanyInput').val(lead.company_name);
        $('#leadWebsiteInput').val(lead.website);
        $('#leadAddressInput').val(lead.address);
        $('#leadCityInput').val(lead.city);
        $('#leadStateInput').val(lead.state);
        $('#leadZipCodeInput').val(lead.zip_code);
        $('#leadCountryInput').val(lead.country);
        $('#leadNotesInput').val(lead.notes);
        if (lead.source) $('#newLeadSource').val(lead.source);
        if (lead.assigned_to) $('#assignedToSelect').val(lead.assigned_to);
        if (lead.service_type_id) $('#serviceTypeSelect').val(lead.service_type_id);
    } else {
        $('#leadId').val('');
        $('#modalLeadTitle').text('Adicionar novo Lead');
    }
    document.getElementById('modalNewLead').classList.remove('hidden');
}

function editLeadFromView() {
    if (!currentLeadId) return;
    const lead = leadsData.find(l => l.id == currentLeadId);
    if (lead) {
        $('#modalLeadDetail').addClass('hidden');
        openNewLeadModal(lead.status, lead);
    } else {
        $.get('api_leads.php', { action: 'get', id: currentLeadId }, function (res) {
            if (res.success) {
                $('#modalLeadDetail').addClass('hidden');
                openNewLeadModal(res.lead.status, res.lead);
            }
        }, 'json');
    }
}
function convertLeadFromView() { if (currentLeadId) confirmConversion(currentLeadId); }
function confirmConversion(id) { Swal.fire('Em breve', 'Conversão será ativada.', 'info'); }

function loadStats() {
    $.get('api_leads.php', { action: 'get_stats' }, function (res) {
        if (res.success && res.stats) {
            $('#statTotalLeads').text(res.stats.total);
            $('#statActiveLeads').text(res.stats.active);
            $('#statWonLeads').text(res.stats.won);
            $('#statConversionRate').text(res.stats.conversion_rate.toString().replace('.', ',') + '%');
            $('#statPipelineValue').text(new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(res.stats.pipeline_value));
        }
    }, 'json');
}

function initModals() { }

// ==========================================
// GERENCIADOR DE COLUNAS DO FUNIL DE LEADS
// ==========================================

function toggleColumnMenu(e, keyName) {
    if (e) {
        e.stopPropagation();
        e.preventDefault();
    }
    const menu = document.getElementById(`menu-col-${keyName}`);
    if (!menu) return;
    const isHidden = menu.classList.contains('hidden');
    closeAllColumnMenus();
    if (isHidden) {
        menu.classList.remove('hidden');
    }
}

function closeAllColumnMenus() {
    document.querySelectorAll('[id^="menu-col-"]').forEach(m => m.classList.add('hidden'));
}

function openLeadColumnsModal() {
    closeAllColumnMenus();
    renderLeadColumnsManagerList();
    resetLeadColumnForm();
    document.getElementById('modalLeadColumns').classList.remove('hidden');
}

function closeLeadColumnsModal() {
    document.getElementById('modalLeadColumns').classList.add('hidden');
}

function renderLeadColumnsManagerList() {
    const list = document.getElementById('leadColumnsList');
    if (!list) return;

    const colorDots = {
        blue: 'bg-blue-500',
        emerald: 'bg-emerald-500',
        green: 'bg-emerald-500',
        amber: 'bg-amber-400',
        yellow: 'bg-amber-400',
        purple: 'bg-purple-500',
        indigo: 'bg-indigo-500',
        orange: 'bg-orange-500',
        rose: 'bg-rose-500',
        red: 'bg-rose-500',
        cyan: 'bg-cyan-500',
        slate: 'bg-slate-400',
        gray: 'bg-slate-400'
    };

    const columns = kanbanColumns || [];
    if (columns.length === 0) {
        list.innerHTML = '<p class="text-xs text-gray-500 text-center py-4">Nenhuma coluna configurada.</p>';
        return;
    }

    list.innerHTML = columns.map(col => {
        const dot = colorDots[col.color] || 'bg-blue-500';
        const isVisible = col.is_visible == 1;
        const count = (leadsData || []).filter(l => l.status === col.key_name).length;

        return `
            <div class="flex items-center justify-between p-2.5 rounded-xl border ${isVisible ? 'border-gray-200 bg-white shadow-2xs' : 'border-gray-100 bg-gray-50 opacity-60'} hover:border-blue-300 transition gap-3">
                <div class="flex items-center gap-2.5 min-w-0">
                    <span class="w-3 h-3 rounded-full ${dot} shrink-0"></span>
                    <div class="min-w-0">
                        <span class="text-xs font-bold text-gray-800 truncate block">${escapeHtml(col.label)}</span>
                        <span class="text-[10px] text-gray-400">${count} lead(s) • ${col.is_system ? 'Etapa padrão' : 'Personalizada'}</span>
                    </div>
                </div>

                <div class="flex items-center gap-2.5 shrink-0">
                    <label class="inline-flex items-center cursor-pointer" title="${isVisible ? 'Clique para ocultar esta coluna' : 'Clique para exibir esta coluna'}">
                        <input type="checkbox" ${isVisible ? 'checked' : ''} onchange="toggleLeadColumnVisibility('${col.key_name}', this.checked)" class="sr-only peer">
                        <div class="w-8 h-4 bg-gray-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-3 after:w-3 after:transition-all peer-checked:bg-blue-600 relative"></div>
                        <span class="ml-1.5 text-[11px] font-medium text-gray-600 select-none">${isVisible ? 'Visível' : 'Oculta'}</span>
                    </label>

                    ${!col.is_system ? `
                        <button type="button" onclick="editLeadColumnInForm('${col.key_name}', '${escapeHtml(col.label).replace(/'/g, "\\'")}', '${col.color}')" class="p-1.5 text-gray-400 hover:text-blue-600 rounded-lg hover:bg-gray-100 transition" title="Editar nome/cor">
                            <i class="fas fa-pencil-alt text-xs"></i>
                        </button>
                        <button type="button" onclick="promptDeleteLeadColumn('${col.key_name}', '${escapeHtml(col.label).replace(/'/g, "\\'")}', ${count})" class="p-1.5 text-gray-400 hover:text-red-600 rounded-lg hover:bg-red-50 transition" title="Excluir coluna">
                            <i class="fas fa-trash-alt text-xs"></i>
                        </button>
                    ` : ''}
                </div>
            </div>
        `;
    }).join('');
}

async function toggleLeadColumnVisibility(keyName, isVisible) {
    const col = (kanbanColumns || []).find(c => c.key_name === keyName);
    if (col) {
        col.is_visible = isVisible ? 1 : 0;
    }
    renderLeadColumnsManagerList();
    populateStatusDropdowns();
    renderBoard(leadsData);

    try {
        await fetch('api_leads.php?action=toggle_kanban_column_visibility', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ key_name: keyName, is_visible: isVisible ? 1 : 0 })
        });
    } catch (err) {
        console.error('Erro ao atualizar visibilidade da coluna de leads:', err);
    }
}

async function quickHideLeadColumn(keyName) {
    closeAllColumnMenus();
    const col = (kanbanColumns || []).find(c => c.key_name === keyName);
    if (!col) return;

    Swal.fire({
        title: 'Ocultar coluna?',
        text: `A coluna "${col.label}" será ocultada do Funil de Leads. Você poderá reexibi-la quando quiser no botão "Colunas".`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#2563eb',
        cancelButtonColor: '#6b7280',
        confirmButtonText: 'Sim, ocultar',
        cancelButtonText: 'Cancelar'
    }).then(async (result) => {
        if (result.isConfirmed) {
            await toggleLeadColumnVisibility(keyName, false);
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

function openNewLeadColumnModal() {
    openLeadColumnsModal();
    document.getElementById('leadColumnFormLabel').focus();
}

function openEditLeadColumnModal(keyName, label, color) {
    closeAllColumnMenus();
    openLeadColumnsModal();
    editLeadColumnInForm(keyName, label, color);
}

function selectLeadColumnColor(color) {
    document.getElementById('leadColumnFormColor').value = color;
    document.querySelectorAll('.lead-color-btn').forEach(btn => {
        if (btn.dataset.color === color) {
            btn.classList.add('ring-2', 'ring-blue-500', 'ring-offset-2');
        } else {
            btn.classList.remove('ring-2', 'ring-blue-500', 'ring-offset-2');
        }
    });
}

function editLeadColumnInForm(keyName, label, color) {
    document.getElementById('leadColumnFormKey').value = keyName;
    document.getElementById('leadColumnFormLabel').value = label;
    document.getElementById('leadColumnFormTitle').innerText = 'Editar Coluna';
    document.getElementById('btnSaveLeadColumnText').innerText = 'Atualizar';
    document.getElementById('btnCancelEditLeadColumn').classList.remove('hidden');
    selectLeadColumnColor(color || 'blue');
    document.getElementById('leadColumnFormLabel').focus();
}

function resetLeadColumnForm() {
    document.getElementById('leadColumnFormKey').value = '';
    document.getElementById('leadColumnFormLabel').value = '';
    document.getElementById('leadColumnFormTitle').innerText = 'Criar Nova Coluna';
    document.getElementById('btnSaveLeadColumnText').innerText = 'Adicionar';
    document.getElementById('btnCancelEditLeadColumn').classList.add('hidden');
    selectLeadColumnColor('blue');
}

async function saveLeadColumn(e) {
    e.preventDefault();
    const keyName = document.getElementById('leadColumnFormKey').value.trim();
    const label = document.getElementById('leadColumnFormLabel').value.trim();
    const color = document.getElementById('leadColumnFormColor').value.trim() || 'blue';

    if (!label) return;

    const isEdit = !!keyName;
    const action = isEdit ? 'update_kanban_column' : 'create_kanban_column';
    const payload = isEdit ? { key_name: keyName, label, color } : { label, color };

    try {
        const res = await fetch(`api_leads.php?action=${action}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (!data.success) throw new Error(data.message || 'Erro ao salvar coluna');

        if (isEdit) {
            const col = (kanbanColumns || []).find(c => c.key_name === keyName);
            if (col) {
                col.label = label;
                col.color = color;
            }
        } else if (data.column) {
            kanbanColumns.push(data.column);
        }

        resetLeadColumnForm();
        renderLeadColumnsManagerList();
        populateStatusDropdowns();
        renderBoard(leadsData);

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

async function promptDeleteLeadColumn(keyName, label, leadCount) {
    closeAllColumnMenus();
    const otherColumns = (kanbanColumns || []).filter(c => c.key_name !== keyName);
    const fallbackOptions = otherColumns.map(c => `<option value="${c.key_name}">${escapeHtml(c.label)}</option>`).join('');

    let htmlMsg = `<p class="text-sm text-gray-600 mb-4">Tem certeza que deseja excluir a coluna <strong>"${label}"</strong>?</p>`;
    if (leadCount > 0) {
        htmlMsg += `
            <div class="p-3 bg-amber-50 rounded-xl border border-amber-200 text-left mb-3">
                <p class="text-xs font-semibold text-amber-800 mb-1"><i class="fas fa-exclamation-triangle mr-1"></i> Atenção: Existem ${leadCount} lead(s) nesta coluna.</p>
                <p class="text-xs text-amber-700">Para onde deseja mover esses leads antes de excluir?</p>
                <select id="swalFallbackLeadStatus" class="mt-2 w-full px-3 py-1.5 text-xs border border-gray-300 rounded-lg bg-white">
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
            const fallbackStatus = document.getElementById('swalFallbackLeadStatus')?.value || 'new';
            try {
                const res = await fetch('api_leads.php?action=delete_kanban_column', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ key_name: keyName, fallback_status: fallbackStatus })
                });
                const data = await res.json();
                if (!data.success) throw new Error(data.message || 'Falha ao excluir coluna');

                // Atualizar estado local
                kanbanColumns = (kanbanColumns || []).filter(c => c.key_name !== keyName);
                if (leadsData) {
                    leadsData.forEach(l => {
                        if (l.status === keyName) l.status = fallbackStatus;
                    });
                }

                renderLeadColumnsManagerList();
                populateStatusDropdowns();
                renderBoard(leadsData);
                loadStats();

                const Toast = Swal.mixin({
                    toast: true,
                    position: 'top-end',
                    showConfirmButton: false,
                    timer: 2000,
                    timerProgressBar: true
                });
                Toast.fire({
                    icon: 'success',
                    title: `Coluna "${label}" excluída com sucesso!`
                });
            } catch (err) {
                Swal.fire('Erro', err.message || 'Falha ao excluir coluna', 'error');
            }
        }
    });
}
