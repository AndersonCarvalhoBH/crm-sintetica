<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/helpers/permission_restrictions.php';

session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (!userHasPermission('financeiro')) {
    header('Location: admin.php');
    exit;
}
if (userMustHideSubmenuItem('financeiro_ocultar_historico')) {
    header('Location: admin.php?section=financeiro');
    exit;
}

$pageTitle = 'Histórico de Cobranças';
$activeMenu = 'financeiro-historico';
include __DIR__ . '/partials/admin_layout_start.php';
?>

<!-- Header -->
<header class="bg-white border-b border-gray-200 px-4 md:px-8 py-3.5">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
            <h1 class="text-lg md:text-2xl font-bold text-gray-900">Histórico de Cobranças Avulsas</h1>
            <p class="text-xs md:text-sm text-gray-500">Gerencie todas as cobranças pontuais</p>
        </div>
        <button onclick="window.location.href='financeiro_criar_cobranca.php'" class="px-3.5 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl transition text-xs font-semibold shrink-0 whitespace-nowrap self-start sm:self-auto flex items-center justify-center gap-1.5 shadow-sm">
            <i class="fas fa-plus"></i>
            <span>Nova Cobrança</span>
        </button>
    </div>
</header>

<!-- Menu de Navegação entre Seções -->
<div class="bg-white border-b border-gray-200 px-4 md:px-8 py-2.5 overflow-x-auto whitespace-nowrap tabs-scrollable">
    <div class="flex items-center gap-2">
        <a href="financeiro.php" class="px-3.5 py-2 rounded-xl text-xs md:text-sm font-medium text-gray-700 hover:bg-gray-100 transition-all shrink-0 whitespace-nowrap inline-flex items-center gap-1.5">
            <i class="fas fa-chart-line"></i>
            <span>Dashboard</span>
        </a>
        <a href="financeiro_criar_cobranca.php" class="px-3.5 py-2 rounded-xl text-xs md:text-sm font-medium text-gray-700 hover:bg-gray-100 transition-all shrink-0 whitespace-nowrap inline-flex items-center gap-1.5">
            <i class="fas fa-plus-circle"></i>
            <span>Nova Cobrança</span>
        </a>
        <a href="financeiro_historico_cobrancas.php" class="px-3.5 py-2 rounded-xl text-xs md:text-sm font-semibold bg-blue-600 text-white shadow-sm shrink-0 whitespace-nowrap inline-flex items-center gap-1.5">
            <i class="fas fa-history"></i>
            <span>Histórico</span>
        </a>
        <a href="financeiro_notas_fiscais.php" class="px-3.5 py-2 rounded-xl text-xs md:text-sm font-medium text-gray-700 hover:bg-gray-100 transition-all shrink-0 whitespace-nowrap inline-flex items-center gap-1.5">
            <i class="fas fa-file-invoice text-purple-500"></i>
            <span>Notas Fiscais</span>
        </a>
    </div>
</div>

<!-- Conteúdo Principal -->
<div class="p-4 md:p-8 space-y-6">
    
    <!-- Cards de Resumo -->
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 sm:gap-6">
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm">
            <div class="flex items-center justify-between mb-2">
                <span class="text-sm font-medium text-gray-500">Total Gerado</span>
                <div class="w-10 h-10 bg-blue-100 rounded-lg flex items-center justify-center">
                    <i class="fas fa-chart-line text-blue-600"></i>
                </div>
            </div>
            <div class="text-2xl font-bold text-gray-900" id="totalGerado">R$ 0,00</div>
            <div class="text-xs text-gray-500 mt-1" id="totalCount">0 cobranças</div>
        </div>
        
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm">
            <div class="flex items-center justify-between mb-2">
                <span class="text-sm font-medium text-gray-500">Pendente</span>
                <div class="w-10 h-10 bg-yellow-100 rounded-lg flex items-center justify-center">
                    <i class="fas fa-clock text-yellow-600"></i>
                </div>
            </div>
            <div class="text-2xl font-bold text-gray-900" id="totalPendente">R$ 0,00</div>
            <div class="text-xs text-gray-500 mt-1" id="pendenteCount">0 cobranças</div>
        </div>
        
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm">
            <div class="flex items-center justify-between mb-2">
                <span class="text-sm font-medium text-gray-500">Pago</span>
                <div class="w-10 h-10 bg-green-100 rounded-lg flex items-center justify-center">
                    <i class="fas fa-check-circle text-green-600"></i>
                </div>
            </div>
            <div class="text-2xl font-bold text-gray-900" id="totalPago">R$ 0,00</div>
            <div class="text-xs text-gray-500 mt-1" id="pagoCount">0 cobranças</div>
        </div>
        
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm">
            <div class="flex items-center justify-between mb-2">
                <span class="text-sm font-medium text-gray-500">Vencido</span>
                <div class="w-10 h-10 bg-red-100 rounded-lg flex items-center justify-center">
                    <i class="fas fa-exclamation-circle text-red-600"></i>
                </div>
            </div>
            <div class="text-2xl font-bold text-gray-900" id="totalVencido">R$ 0,00</div>
            <div class="text-xs text-gray-500 mt-1" id="vencidoCount">0 cobranças</div>
        </div>
    </div>
    
    <!-- Filtros -->
    <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-4">
        <div class="grid grid-cols-1 md:grid-cols-5 gap-4">
            <div>
                <label class="block text-xs font-medium text-gray-700 mb-1">Status</label>
                <select id="filterStatus" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    <option value="all">Todos</option>
                    <option value="draft">Rascunho</option>
                    <option value="pending">Pendente</option>
                    <option value="paid">Pago</option>
                    <option value="overdue">Vencido</option>
                    <option value="cancelled">Cancelado</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-700 mb-1">Tipo</label>
                <select id="filterType" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    <option value="all">Todos</option>
                    <option value="existing_client">Cliente Existente</option>
                    <option value="client_project">Cliente + Projeto</option>
                    <option value="new_client">Novo Cliente</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-700 mb-1">Data Início</label>
                <input type="date" id="filterDateStart" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 focus:border-transparent">
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-700 mb-1">Data Fim</label>
                <input type="date" id="filterDateEnd" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 focus:border-transparent">
            </div>
            <div class="flex items-end">
                <button onclick="loadCharges()" class="w-full px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition text-sm font-medium">
                    <i class="fas fa-filter mr-2"></i>Filtrar
                </button>
            </div>
        </div>
    </div>
    
    <!-- Tabela de Cobranças -->
    <div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead class="bg-gray-50 border-b border-gray-200">
                    <tr>
                        <th class="text-left py-3 px-6 text-xs font-semibold text-gray-500 uppercase tracking-wider">ID</th>
                        <th class="text-left py-3 px-6 text-xs font-semibold text-gray-500 uppercase tracking-wider">Cliente</th>
                        <th class="text-left py-3 px-6 text-xs font-semibold text-gray-500 uppercase tracking-wider">Tipo</th>
                        <th class="text-left py-3 px-6 text-xs font-semibold text-gray-500 uppercase tracking-wider">Descrição</th>
                        <th class="text-left py-3 px-6 text-xs font-semibold text-gray-500 uppercase tracking-wider">Valor</th>
                        <th class="text-left py-3 px-6 text-xs font-semibold text-gray-500 uppercase tracking-wider">Vencimento</th>
                        <th class="text-left py-3 px-6 text-xs font-semibold text-gray-500 uppercase tracking-wider">Status</th>
                        <th class="text-center py-3 px-6 text-xs font-semibold text-gray-500 uppercase tracking-wider">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 bg-white" id="chargesTableBody">
                    <tr>
                        <td colspan="8" class="py-12 text-center text-gray-500">
                            <i class="fas fa-spinner fa-spin text-2xl mb-2"></i>
                            <p>Carregando cobranças...</p>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function formatMoney(value) {
    return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(value);
}

function formatDate(dateString) {
    if (!dateString) return '-';
    const [year, month, day] = dateString.split('-');
    return `${day}/${month}/${year}`;
}

function loadCharges() {
    const status = document.getElementById('filterStatus').value;
    const type = document.getElementById('filterType').value;
    const dateStart = document.getElementById('filterDateStart').value;
    const dateEnd = document.getElementById('filterDateEnd').value;
    
    let params = `status=${status}&type=${type}`;
    if (dateStart) params += `&date_start=${dateStart}`;
    if (dateEnd) params += `&date_end=${dateEnd}`;
    
    const tbody = document.getElementById('chargesTableBody');
    tbody.innerHTML = '<tr><td colspan="8" class="py-12 text-center text-gray-500"><i class="fas fa-spinner fa-spin text-2xl mb-2"></i><p>Carregando...</p></td></tr>';
    
    fetch(`api_charges.php?action=list&${params}`)
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                updateStats(data.stats);
                renderChargesTable(data.charges);
            } else {
                tbody.innerHTML = `<tr><td colspan="8" class="py-12 text-center text-red-500">${data.message}</td></tr>`;
            }
        })
        .catch(error => {
            tbody.innerHTML = '<tr><td colspan="8" class="py-12 text-center text-red-500">Erro ao carregar cobranças</td></tr>';
        });
}

function updateStats(stats) {
    document.getElementById('totalGerado').textContent = formatMoney(stats.total_amount || 0);
    document.getElementById('totalCount').textContent = `${stats.total_count || 0} cobranças`;
    
    document.getElementById('totalPendente').textContent = formatMoney(stats.pending_amount || 0);
    document.getElementById('pendenteCount').textContent = `${stats.pending_count || 0} cobranças`;
    
    document.getElementById('totalPago').textContent = formatMoney(stats.paid_amount || 0);
    document.getElementById('pagoCount').textContent = `${stats.paid_count || 0} cobranças`;
    
    document.getElementById('totalVencido').textContent = formatMoney(stats.overdue_amount || 0);
    document.getElementById('vencidoCount').textContent = `${stats.overdue_count || 0} cobranças`;
}

function renderChargesTable(charges) {
    const tbody = document.getElementById('chargesTableBody');
    
    if (charges.length === 0) {
        tbody.innerHTML = '<tr><td colspan="8" class="py-12 text-center text-gray-500"><i class="fas fa-inbox text-4xl mb-3"></i><p>Nenhuma cobrança encontrada</p></td></tr>';
        return;
    }
    
    tbody.innerHTML = charges.map(charge => {
        const statusConfig = {
            'draft': { class: 'bg-gray-100 text-gray-700', label: 'Rascunho', icon: 'fa-file' },
            'pending': { class: 'bg-yellow-100 text-yellow-700', label: 'Pendente', icon: 'fa-clock' },
            'paid': { class: 'bg-green-100 text-green-700', label: 'Pago', icon: 'fa-check-circle' },
            'overdue': { class: 'bg-red-100 text-red-700', label: 'Vencido', icon: 'fa-exclamation-circle' },
            'cancelled': { class: 'bg-gray-100 text-gray-500', label: 'Cancelado', icon: 'fa-times-circle' }
        };
        
        const status = statusConfig[charge.status] || statusConfig['draft'];
        
        return `
            <tr class="hover:bg-gray-50 transition-colors">
                <td class="py-4 px-6">
                    <span class="font-mono text-sm text-gray-600">#${charge.id}</span>
                </td>
                <td class="py-4 px-6">
                    <div class="flex items-center">
                        <div class="w-8 h-8 bg-blue-100 rounded-full flex items-center justify-center text-blue-600 font-bold text-xs mr-3">
                            ${(charge.customer_name || 'C').substring(0, 2).toUpperCase()}
                        </div>
                        <div>
                            <div class="font-medium text-gray-900 text-sm">${charge.customer_name}</div>
                            <div class="text-xs text-gray-500">${charge.customer_email}</div>
                        </div>
                    </div>
                </td>
                <td class="py-4 px-6">
                    <span class="text-xs px-2 py-1 rounded-full bg-blue-50 text-blue-700">${charge.type_label}</span>
                </td>
                <td class="py-4 px-6">
                    <div class="text-sm text-gray-900 max-w-xs truncate" title="${charge.description}">
                        ${charge.description}
                    </div>
                    ${charge.project_name ? `<div class="text-xs text-gray-500 mt-1"><i class="fas fa-folder mr-1"></i>${charge.project_name}</div>` : ''}
                </td>
                <td class="py-4 px-6">
                    <span class="font-semibold text-gray-900">${formatMoney(charge.total_amount)}</span>
                </td>
                <td class="py-4 px-6">
                    <div class="text-sm text-gray-900">${formatDate(charge.due_date)}</div>
                    ${charge.paid_at ? `<div class="text-xs text-green-600">Pago em ${formatDate(charge.paid_at.split(' ')[0])}</div>` : ''}
                </td>
                <td class="py-4 px-6">
                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ${status.class}">
                        <i class="fas ${status.icon} mr-1"></i>${status.label}
                    </span>
                </td>
                <td class="py-4 px-6">
                    <div class="flex items-center justify-center gap-2">
                        <button onclick="viewCharge(${charge.id})" class="text-blue-600 hover:text-blue-700 p-1.5 hover:bg-blue-50 rounded-lg transition" title="Ver Detalhes">
                            <i class="fas fa-eye"></i>
                        </button>
                        <button onclick="openSendInvoiceModal(${charge.id})" class="text-purple-600 hover:text-purple-700 p-1.5 hover:bg-purple-50 rounded-lg transition" title="Enviar Fatura por E-mail">
                            <i class="fas fa-paper-plane"></i>
                        </button>
                        ${charge.asaas_invoice_url ? `
                            <a href="${charge.asaas_invoice_url}" target="_blank" class="text-green-600 hover:text-green-700 p-1.5 hover:bg-green-50 rounded-lg transition" title="Ver Fatura Asaas">
                                <i class="fas fa-file-invoice"></i>
                            </a>
                        ` : ''}
                        ${charge.status !== 'paid' && charge.status !== 'cancelled' ? `
                            <button onclick="openEditChargeModal(${charge.id})" class="text-amber-600 hover:text-amber-700 p-1.5 hover:bg-amber-50 rounded-lg transition" title="Editar Cobrança">
                                <i class="fas fa-edit"></i>
                            </button>
                        ` : ''}
                        ${charge.status !== 'paid' && charge.status !== 'cancelled' ? `
                            <button onclick="cancelCharge(${charge.id})" class="text-red-600 hover:text-red-700 p-1.5 hover:bg-red-50 rounded-lg transition" title="Cancelar">
                                <i class="fas fa-times-circle"></i>
                            </button>
                        ` : ''}
                    </div>
                </td>
            </tr>
        `;
    }).join('');
}

// ==========================================
// MODAL: ENVIAR FATURA POR E-MAIL
// ==========================================
let currentInvoiceCharge = null;

function openSendInvoiceModal(id) {
    // Buscar detalhes da cobrança
    fetch(`api_charges.php?action=get&id=${id}`)
        .then(r => r.json())
        .then(data => {
            if (!data.success || !data.charge) {
                alert('Erro ao carregar cobrança: ' + (data.message || 'Não encontrada'));
                return;
            }

            const c = data.charge;
            currentInvoiceCharge = c;

            document.getElementById('modalInvoiceChargeId').value = c.id;
            document.getElementById('modalInvoiceSubtitle').textContent = `Cobrança #${c.id} • ${c.customer_name || 'Cliente'}`;
            document.getElementById('modalInvoiceTo').value = c.customer_email || '';
            document.getElementById('modalInvoiceCc').value = '';
            
            const descLimpa = (c.description || 'Prestação de Serviço').split(' - http')[0];
            document.getElementById('modalInvoiceSubject').value = `Sua Fatura #${c.id} está disponível - ${formatMoney(c.total_amount)} | 3 Pixel Design`;
            document.getElementById('modalInvoiceMessage').value = '';

            // Card informativo
            document.getElementById('modalInvoiceInfoValor').textContent = formatMoney(c.total_amount);
            document.getElementById('modalInvoiceInfoVencimento').textContent = formatDate(c.due_date);
            document.getElementById('modalInvoiceInfoDesc').textContent = c.description || '-';
            
            const paymentUrl = `https://painel.3pixeldesign.com.br/pagar.php?id=${c.id}`;
            document.getElementById('modalInvoiceLinkInput').value = paymentUrl;

            // Reset tabs
            switchInvoiceEmailTab('config');

            // Abrir modal
            document.getElementById('modalSendInvoiceEmail').classList.remove('hidden');
        })
        .catch(err => {
            console.error(err);
            alert('Erro de comunicação ao carregar cobrança.');
        });
}

function closeSendInvoiceModal() {
    document.getElementById('modalSendInvoiceEmail').classList.add('hidden');
    currentInvoiceCharge = null;
}

function switchInvoiceEmailTab(tab) {
    const tabConfig = document.getElementById('invoiceTabConfig');
    const tabPreview = document.getElementById('invoiceTabPreview');
    const btnConfig = document.getElementById('btnInvoiceTabConfig');
    const btnPreview = document.getElementById('btnInvoiceTabPreview');

    if (tab === 'config') {
        tabConfig.classList.remove('hidden');
        tabPreview.classList.add('hidden');
        btnConfig.className = 'px-4 py-2 font-semibold text-sm border-b-2 border-purple-600 text-purple-600 transition';
        btnPreview.className = 'px-4 py-2 font-medium text-sm text-gray-500 hover:text-gray-700 transition border-b-2 border-transparent';
    } else {
        tabConfig.classList.add('hidden');
        tabPreview.classList.remove('hidden');
        btnPreview.className = 'px-4 py-2 font-semibold text-sm border-b-2 border-purple-600 text-purple-600 transition';
        btnConfig.className = 'px-4 py-2 font-medium text-sm text-gray-500 hover:text-gray-700 transition border-b-2 border-transparent';

        // Carregar preview
        loadInvoiceEmailPreview();
    }
}

function loadInvoiceEmailPreview() {
    if (!currentInvoiceCharge) return;

    const frame = document.getElementById('invoicePreviewFrame');
    const loading = document.getElementById('invoicePreviewLoading');
    loading.classList.remove('hidden');

    const customMsg = encodeURIComponent(document.getElementById('modalInvoiceMessage').value || '');
    const subject = encodeURIComponent(document.getElementById('modalInvoiceSubject').value || '');

    fetch(`api_charges.php?action=preview_invoice_email&id=${currentInvoiceCharge.id}&custom_message=${customMsg}&subject=${subject}`)
        .then(r => r.json())
        .then(data => {
            loading.classList.add('hidden');
            if (data.success && data.html) {
                frame.srcdoc = data.html;
            } else {
                frame.srcdoc = `<p style="padding:20px;color:red;font-family:sans-serif;">Erro ao carregar prévia: ${data.message || 'Erro desconhecido'}</p>`;
            }
        })
        .catch(err => {
            loading.classList.add('hidden');
            frame.srcdoc = '<p style="padding:20px;color:red;font-family:sans-serif;">Erro ao comunicar com o servidor.</p>';
        });
}

function submitSendInvoiceEmail() {
    if (!currentInvoiceCharge) return;

    const chargeId = document.getElementById('modalInvoiceChargeId').value;
    const toEmail = document.getElementById('modalInvoiceTo').value.trim();
    const ccEmail = document.getElementById('modalInvoiceCc').value.trim();
    const subject = document.getElementById('modalInvoiceSubject').value.trim();
    const message = document.getElementById('modalInvoiceMessage').value.trim();

    if (!toEmail) {
        alert('Por favor, informe o e-mail do destinatário.');
        document.getElementById('modalInvoiceTo').focus();
        return;
    }

    const btn = document.getElementById('btnSubmitSendInvoice');
    const originalHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i>Enviando...';

    fetch('api_charges.php?action=send_invoice_email', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            charge_id: chargeId,
            to_email: toEmail,
            cc_email: ccEmail,
            subject: subject,
            custom_message: message
        })
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = originalHtml;

        if (data.success) {
            closeSendInvoiceModal();
            showToast(data.message || 'Fatura enviada com sucesso por e-mail!', 'success');
        } else {
            alert('Falha ao enviar: ' + (data.message || 'Erro no envio do e-mail.'));
        }
    })
    .catch(err => {
        console.error(err);
        btn.disabled = false;
        btn.innerHTML = originalHtml;
        alert('Erro ao enviar e-mail. Verifique sua conexão e tente novamente.');
    });
}

function copyPaymentUrlFromModal() {
    const input = document.getElementById('modalInvoiceLinkInput');
    if (!input || !input.value) return;
    navigator.clipboard.writeText(input.value).then(() => {
        showToast('Link de pagamento copiado para a área de transferência!', 'success');
    }).catch(() => {
        input.select();
        document.execCommand('copy');
        showToast('Link de pagamento copiado!', 'success');
    });
}

// ==========================================
// MODAL: VISUALIZAR DETALHES DA COBRANÇA
// ==========================================
function viewCharge(id) {
    fetch(`api_charges.php?action=get&id=${id}`)
        .then(r => r.json())
        .then(data => {
            if (!data.success || !data.charge) {
                alert('Erro ao carregar dados da cobrança.');
                return;
            }

            const c = data.charge;
            document.getElementById('viewChargeTitle').textContent = `Cobrança #${c.id}`;
            document.getElementById('viewChargeCustomerName').textContent = c.customer_name || '-';
            document.getElementById('viewChargeCustomerEmail').textContent = c.customer_email || '-';
            document.getElementById('viewChargeCustomerPhone').textContent = c.customer_phone || '-';
            document.getElementById('viewChargeCustomerDoc').textContent = c.customer_document || '-';
            
            document.getElementById('viewChargeDesc').textContent = c.description || '-';
            document.getElementById('viewChargeProject').textContent = c.project_name || 'Nenhum projeto vinculado';
            document.getElementById('viewChargeAmount').textContent = formatMoney(c.total_amount);
            document.getElementById('viewChargeDueDate').textContent = formatDate(c.due_date);
            document.getElementById('viewChargeType').textContent = c.type_label || 'Cliente Existente';
            
            // Status badge
            const statusConfig = {
                'draft': { class: 'bg-gray-100 text-gray-700', label: 'Rascunho' },
                'pending': { class: 'bg-yellow-100 text-yellow-800', label: 'Pendente' },
                'paid': { class: 'bg-green-100 text-green-800', label: 'Pago' },
                'overdue': { class: 'bg-red-100 text-red-800', label: 'Vencido' },
                'cancelled': { class: 'bg-gray-100 text-gray-500', label: 'Cancelado' }
            };
            const st = statusConfig[c.status] || statusConfig['pending'];
            const statusEl = document.getElementById('viewChargeStatusBadge');
            statusEl.className = `inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold ${st.class}`;
            statusEl.textContent = st.label;

            // Link de pagamento
            const payUrl = `https://painel.3pixeldesign.com.br/pagar.php?id=${c.id}`;
            document.getElementById('viewChargePayLink').href = payUrl;
            document.getElementById('viewChargePayUrlText').textContent = payUrl;

            // Link Asaas
            const asaasDiv = document.getElementById('viewChargeAsaasBox');
            if (c.asaas_invoice_url) {
                asaasDiv.classList.remove('hidden');
                document.getElementById('viewChargeAsaasLink').href = c.asaas_invoice_url;
            } else {
                asaasDiv.classList.add('hidden');
            }

            // Itens
            const itemsTbody = document.getElementById('viewChargeItemsBody');
            if (c.items && c.items.length > 0) {
                itemsTbody.innerHTML = c.items.map(it => `
                    <tr>
                        <td class="py-2.5 px-3 text-sm text-gray-900">${it.description || '-'}</td>
                        <td class="py-2.5 px-3 text-sm text-center text-gray-600">${it.quantity || 1}</td>
                        <td class="py-2.5 px-3 text-sm text-right font-semibold text-gray-900">${formatMoney(it.total_price || 0)}</td>
                    </tr>
                `).join('');
            } else {
                itemsTbody.innerHTML = `<tr><td colspan="3" class="py-3 px-3 text-sm text-gray-500 text-center">Nenhum item específico detalhado.</td></tr>`;
            }

            // Ação Enviar Email do modal
            document.getElementById('viewChargeBtnSendEmail').onclick = () => {
                closeViewChargeModal();
                openSendInvoiceModal(c.id);
            };

            // Ação Editar do modal
            const btnEdit = document.getElementById('viewChargeBtnEdit');
            if (btnEdit) {
                if (c.status === 'paid' || c.status === 'cancelled') {
                    btnEdit.classList.add('hidden');
                } else {
                    btnEdit.classList.remove('hidden');
                    btnEdit.onclick = () => {
                        closeViewChargeModal();
                        openEditChargeModal(c.id);
                    };
                }
            }

            document.getElementById('modalViewCharge').classList.remove('hidden');
        })
        .catch(err => {
            console.error(err);
            alert('Erro ao carregar detalhes.');
        });
}

function closeViewChargeModal() {
    document.getElementById('modalViewCharge').classList.add('hidden');
}

function copyPaymentUrlFromViewModal() {
    const text = document.getElementById('viewChargePayUrlText').textContent;
    if (!text) return;
    navigator.clipboard.writeText(text).then(() => {
        showToast('Link de pagamento copiado com sucesso!', 'success');
    });
}

// ==========================================
// MODAL: EDITAR COBRANÇA
// ==========================================
let currentEditCharge = null;
let editItemsList = [];

function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function openEditChargeModal(id) {
    fetch(`api_charges.php?action=get&id=${id}`)
        .then(r => r.json())
        .then(data => {
            if (!data.success || !data.charge) {
                alert('Erro ao carregar cobrança: ' + (data.message || 'Não encontrada'));
                return;
            }

            const c = data.charge;
            currentEditCharge = c;

            document.getElementById('editChargeId').value = c.id;
            document.getElementById('editChargeTitle').textContent = `Editar Cobrança #${c.id}`;
            document.getElementById('editCustomerName').value = c.customer_name || '';
            document.getElementById('editCustomerEmail').value = c.customer_email || '';
            document.getElementById('editCustomerPhone').value = c.customer_phone || '';
            document.getElementById('editCustomerDocument').value = c.customer_document || '';
            document.getElementById('editDescription').value = c.description || '';
            document.getElementById('editDueDate').value = c.due_date ? c.due_date.split('T')[0] : '';
            document.getElementById('editNotes').value = c.notes || '';

            // Aviso Asaas
            const asaasNotice = document.getElementById('editAsaasNotice');
            if (c.asaas_payment_id) {
                asaasNotice.classList.remove('hidden');
            } else {
                asaasNotice.classList.add('hidden');
            }

            // Renderizar itens
            const items = (c.items && c.items.length > 0) ? c.items : [
                { description: c.description || 'Serviço', quantity: 1, unit_price: parseFloat(c.total_amount) || 0 }
            ];
            renderEditItems(items);

            document.getElementById('modalEditCharge').classList.remove('hidden');
        })
        .catch(err => {
            console.error(err);
            alert('Erro ao carregar dados da cobrança para edição.');
        });
}

const editCharge = openEditChargeModal;

function closeEditChargeModal() {
    document.getElementById('modalEditCharge').classList.add('hidden');
}

function renderEditItems(items) {
    editItemsList = items.map(it => ({
        description: it.description || '',
        quantity: parseFloat(it.quantity) || 1,
        unit_price: parseFloat(it.unit_price) || 0
    }));
    updateEditItemsDOM();
}

function addEditItem() {
    editItemsList.push({
        description: '',
        quantity: 1,
        unit_price: 0
    });
    updateEditItemsDOM();
}

function removeEditItem(index) {
    if (editItemsList.length <= 1) {
        alert('A cobrança deve ter pelo menos um item.');
        return;
    }
    editItemsList.splice(index, 1);
    updateEditItemsDOM();
}

function updateEditItemsDOM() {
    const container = document.getElementById('editItemsContainer');
    let total = 0;

    container.innerHTML = editItemsList.map((item, index) => {
        const itemTotal = (item.quantity * item.unit_price);
        total += itemTotal;
        return `
            <div class="grid grid-cols-12 gap-2 items-center bg-gray-50 p-2.5 rounded-xl border border-gray-200 text-sm">
                <div class="col-span-6">
                    <input type="text" class="w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 bg-white" 
                           placeholder="Descrição do item ou serviço" 
                           value="${escapeHtml(item.description)}"
                           oninput="onEditItemChange(${index}, 'description', this.value)">
                </div>
                <div class="col-span-2">
                    <input type="number" step="1" min="1" class="w-full px-2 py-1.5 border border-gray-300 rounded-lg text-sm text-center focus:ring-2 focus:ring-amber-500 bg-white" 
                           placeholder="Qtd" 
                           value="${item.quantity}"
                           oninput="onEditItemChange(${index}, 'quantity', this.value)">
                </div>
                <div class="col-span-3">
                    <div class="relative">
                        <span class="absolute left-2.5 top-1.5 text-xs text-gray-500">R$</span>
                        <input type="number" step="0.01" min="0" class="w-full pl-8 pr-2 py-1.5 border border-gray-300 rounded-lg text-sm text-right focus:ring-2 focus:ring-amber-500 bg-white" 
                               placeholder="0.00" 
                               value="${item.unit_price.toFixed(2)}"
                               oninput="onEditItemChange(${index}, 'unit_price', this.value)">
                    </div>
                </div>
                <div class="col-span-1 text-center">
                    <button type="button" onclick="removeEditItem(${index})" class="text-red-500 hover:text-red-700 p-1 hover:bg-red-50 rounded transition" title="Remover item">
                        <i class="fas fa-trash-alt text-xs"></i>
                    </button>
                </div>
            </div>
        `;
    }).join('');

    document.getElementById('editItemsTotalAmount').textContent = formatMoney(total);
}

function onEditItemChange(index, field, value) {
    if (field === 'description') {
        editItemsList[index].description = value;
    } else if (field === 'quantity') {
        editItemsList[index].quantity = parseFloat(value) || 0;
    } else if (field === 'unit_price') {
        editItemsList[index].unit_price = parseFloat(value) || 0;
    }
    let total = 0;
    editItemsList.forEach(it => {
        total += (it.quantity * it.unit_price);
    });
    document.getElementById('editItemsTotalAmount').textContent = formatMoney(total);
}

function saveEditCharge(andSendEmail = false) {
    const id = document.getElementById('editChargeId').value;
    const name = document.getElementById('editCustomerName').value.trim();
    const email = document.getElementById('editCustomerEmail').value.trim();
    const phone = document.getElementById('editCustomerPhone').value.trim();
    const documentVal = document.getElementById('editCustomerDocument').value.trim();
    const description = document.getElementById('editDescription').value.trim();
    const dueDate = document.getElementById('editDueDate').value;
    const notes = document.getElementById('editNotes').value.trim();

    if (!name || !email) {
        alert('Nome e E-mail do cliente são obrigatórios.');
        return;
    }
    if (!description) {
        alert('A descrição da fatura é obrigatória.');
        return;
    }
    if (!dueDate) {
        alert('A data de vencimento é obrigatória.');
        return;
    }
    if (!editItemsList || editItemsList.length === 0) {
        alert('Adicione pelo menos um item à cobrança.');
        return;
    }

    let total = 0;
    for (const it of editItemsList) {
        if (!it.description.trim()) {
            alert('Todos os itens devem ter uma descrição.');
            return;
        }
        if (it.quantity <= 0 || it.unit_price < 0) {
            alert('A quantidade e o valor dos itens devem ser preenchidos corretamente.');
            return;
        }
        total += (it.quantity * it.unit_price);
    }

    if (total <= 0) {
        alert('O valor total da cobrança deve ser maior que zero.');
        return;
    }

    const btn = andSendEmail ? document.getElementById('btnSaveAndSendEditCharge') : document.getElementById('btnSaveEditCharge');
    const originalText = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Salvando...';

    const payload = {
        id: id,
        customer_name: name,
        customer_email: email,
        customer_phone: phone,
        customer_document: documentVal,
        description: description,
        due_date: dueDate,
        notes: notes,
        items: editItemsList
    };

    fetch('api_charges.php?action=update', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = originalText;

        if (data.success) {
            showToast('Cobrança atualizada com sucesso!', 'success');
            closeEditChargeModal();
            loadCharges();

            if (andSendEmail) {
                setTimeout(() => {
                    openSendInvoiceModal(id);
                }, 300);
            }
        } else {
            alert('Erro ao atualizar cobrança: ' + (data.message || 'Erro desconhecido'));
        }
    })
    .catch(err => {
        console.error(err);
        btn.disabled = false;
        btn.innerHTML = originalText;
        alert('Erro ao se comunicar com o servidor.');
    });
}

function cancelCharge(id) {
    if (confirm('Deseja realmente cancelar esta cobrança?')) {
        fetch(`api_charges.php?action=cancel&id=${id}`, { method: 'POST' })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    showToast('Cobrança cancelada com sucesso!', 'success');
                    loadCharges();
                } else {
                    alert('Erro: ' + data.message);
                }
            });
    }
}

// Toast Notification
function showToast(message, type = 'success') {
    const toast = document.createElement('div');
    const isSuccess = type === 'success';
    toast.className = `fixed bottom-6 right-6 z-50 flex items-center gap-3 px-5 py-3.5 rounded-xl shadow-xl text-white text-sm font-medium transition-all transform duration-300 translate-y-4 opacity-0 ${isSuccess ? 'bg-emerald-600' : 'bg-red-600'}`;
    toast.innerHTML = `
        <i class="fas ${isSuccess ? 'fa-check-circle' : 'fa-exclamation-circle'} text-lg"></i>
        <span>${message}</span>
    `;
    document.body.appendChild(toast);
    
    setTimeout(() => {
        toast.classList.remove('translate-y-4', 'opacity-0');
        toast.classList.add('translate-y-0', 'opacity-100');
    }, 50);

    setTimeout(() => {
        toast.classList.remove('translate-y-0', 'opacity-100');
        toast.classList.add('translate-y-4', 'opacity-0');
        setTimeout(() => toast.remove(), 350);
    }, 4000);
}

// Carregar cobranças ao abrir a seção - SEM filtros de data
console.log('Iniciando carregamento de cobranças...');
document.getElementById('filterDateStart').value = '';
document.getElementById('filterDateEnd').value = '';
document.addEventListener('DOMContentLoaded', () => {
    loadCharges();
});
</script>

<!-- ========================================== -->
<!-- MODAL: ENVIAR FATURA POR E-MAIL -->
<!-- ========================================== -->
<div id="modalSendInvoiceEmail" class="fixed inset-0 bg-black/60 backdrop-blur-sm hidden z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-3xl overflow-hidden transform transition-all flex flex-col max-h-[92vh] animate-in fade-in zoom-in-95 duration-200">
        
        <!-- Header -->
        <div class="border-b border-gray-100 px-6 py-4 flex items-center justify-between bg-gradient-to-r from-purple-50/70 to-indigo-50/50">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-purple-600 text-white flex items-center justify-center shadow-md shadow-purple-600/20">
                    <i class="fas fa-paper-plane text-base"></i>
                </div>
                <div>
                    <h3 class="font-bold text-gray-900 text-lg leading-tight">Enviar Fatura por E-mail</h3>
                    <p class="text-xs text-purple-700 font-medium" id="modalInvoiceSubtitle">Carregando...</p>
                </div>
            </div>
            <button onclick="closeSendInvoiceModal()" class="w-8 h-8 rounded-lg text-gray-400 hover:text-gray-600 hover:bg-gray-100 flex items-center justify-center transition">
                <i class="fas fa-times text-sm"></i>
            </button>
        </div>

        <!-- Abas (Configuração vs Prévia) -->
        <div class="border-b border-gray-200 px-6 bg-white flex gap-2">
            <button id="btnInvoiceTabConfig" onclick="switchInvoiceEmailTab('config')" class="px-4 py-2.5 font-semibold text-sm border-b-2 border-purple-600 text-purple-600 transition">
                <i class="fas fa-sliders-h mr-1.5"></i>Dados do Envio
            </button>
            <button id="btnInvoiceTabPreview" onclick="switchInvoiceEmailTab('preview')" class="px-4 py-2.5 font-medium text-sm text-gray-500 hover:text-gray-700 transition border-b-2 border-transparent">
                <i class="fas fa-eye mr-1.5"></i>Pré-visualizar E-mail
            </button>
        </div>

        <!-- Conteúdo das Abas -->
        <div class="flex-1 overflow-y-auto p-6">
            
            <!-- ABA 1: CONFIGURAÇÃO DO ENVIO -->
            <div id="invoiceTabConfig" class="space-y-4">
                <input type="hidden" id="modalInvoiceChargeId">

                <!-- Destinatário e CC -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">
                            Destinatário (Para) <span class="text-rose-500">*</span>
                        </label>
                        <div class="relative">
                            <i class="fas fa-envelope absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                            <input type="email" id="modalInvoiceTo" class="w-full pl-9 pr-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-purple-500 focus:border-transparent font-medium" placeholder="cliente@email.com">
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">
                            Cópia (CC) <span class="text-gray-400 font-normal lowercase">(opcional)</span>
                        </label>
                        <div class="relative">
                            <i class="fas fa-copy absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                            <input type="email" id="modalInvoiceCc" class="w-full pl-9 pr-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-purple-500 focus:border-transparent" placeholder="financeiro@empresa.com">
                        </div>
                    </div>
                </div>

                <!-- Assunto -->
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">
                        Assunto do E-mail <span class="text-rose-500">*</span>
                    </label>
                    <input type="text" id="modalInvoiceSubject" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-purple-500 focus:border-transparent font-medium">
                </div>

                <!-- Mensagem Personalizada Opcional -->
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">
                        Mensagem Especial da Equipe <span class="text-gray-400 font-normal lowercase">(opcional)</span>
                    </label>
                    <textarea id="modalInvoiceMessage" rows="2" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-purple-500 focus:border-transparent" placeholder="Ex: Segue a fatura da entrega referente a esta etapa do projeto..."></textarea>
                    <p class="text-[11px] text-gray-400 mt-1">Essa mensagem aparecerá em destaque no corpo do e-mail recebido pelo cliente.</p>
                </div>

                <!-- Card Resumo da Cobrança -->
                <div class="bg-gray-50 border border-gray-200/80 rounded-xl p-4 space-y-3">
                    <div class="flex items-center justify-between pb-2 border-b border-gray-200">
                        <span class="text-xs font-bold uppercase text-gray-500 tracking-wider">Resumo da Fatura</span>
                        <div class="flex items-center gap-2">
                            <span class="text-xs text-gray-500">Vencimento:</span>
                            <span id="modalInvoiceInfoVencimento" class="text-xs font-bold text-rose-600 bg-rose-50 px-2 py-0.5 rounded-full border border-rose-200">10/10/2026</span>
                        </div>
                    </div>
                    <div class="flex items-baseline justify-between">
                        <div>
                            <span class="text-xs text-gray-500 block mb-0.5">Descrição:</span>
                            <span id="modalInvoiceInfoDesc" class="text-sm font-medium text-gray-800 line-clamp-1">-</span>
                        </div>
                        <div class="text-right shrink-0 ml-4">
                            <span class="text-xs text-gray-500 block mb-0.5">Valor Total:</span>
                            <span id="modalInvoiceInfoValor" class="text-xl font-extrabold text-gray-900">R$ 0,00</span>
                        </div>
                    </div>
                    
                    <!-- Link de Pagamento Direto -->
                    <div class="pt-2 border-t border-gray-200">
                        <label class="block text-[11px] font-semibold text-gray-500 uppercase tracking-wider mb-1">
                            Link da Página de Pagamento (3 Pixel)
                        </label>
                        <div class="flex gap-2">
                            <input type="text" id="modalInvoiceLinkInput" readonly class="w-full px-3 py-1.5 bg-white border border-gray-300 rounded-lg text-xs font-mono text-gray-700 truncate" onclick="this.select()">
                            <button onclick="copyPaymentUrlFromModal()" type="button" class="px-3 py-1.5 bg-gray-200 hover:bg-gray-300 text-gray-700 rounded-lg text-xs font-semibold shrink-0 transition flex items-center gap-1.5">
                                <i class="fas fa-copy"></i>
                                <span>Copiar</span>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="flex items-center gap-2 text-xs text-purple-700 bg-purple-50 p-3 rounded-xl border border-purple-200/60">
                    <i class="fas fa-magic text-purple-600"></i>
                    <span>O cliente receberá um modelo de e-mail profissional com botões diretos para pagamento via PIX, Boleto e Cartão de Crédito.</span>
                </div>
            </div>

            <!-- ABA 2: PRÉ-VISUALIZAÇÃO DO E-MAIL -->
            <div id="invoiceTabPreview" class="hidden relative h-[480px] bg-gray-100 rounded-xl overflow-hidden border border-gray-200">
                <iframe id="invoicePreviewFrame" class="w-full h-full bg-white border-0"></iframe>
                <div id="invoicePreviewLoading" class="absolute inset-0 bg-white/80 backdrop-blur-xs flex items-center justify-center">
                    <div class="text-center text-purple-600">
                        <i class="fas fa-spinner fa-spin text-3xl mb-2"></i>
                        <p class="text-xs font-semibold text-gray-600">Gerando prévia do e-mail...</p>
                    </div>
                </div>
            </div>

        </div>

        <!-- Footer -->
        <div class="border-t border-gray-100 px-6 py-4 bg-gray-50 flex items-center justify-between">
            <button onclick="copyPaymentUrlFromModal()" type="button" class="text-xs text-gray-600 hover:text-purple-700 font-semibold flex items-center gap-1.5 transition">
                <i class="fas fa-link text-purple-600"></i>
                <span>Copiar Link de Pagamento</span>
            </button>
            <div class="flex gap-3">
                <button onclick="closeSendInvoiceModal()" type="button" class="px-4 py-2.5 rounded-xl border border-gray-300 text-gray-700 hover:bg-gray-100 font-medium text-sm transition">
                    Cancelar
                </button>
                <button id="btnSubmitSendInvoice" onclick="submitSendInvoiceEmail()" type="button" class="px-5 py-2.5 bg-purple-600 hover:bg-purple-700 text-white rounded-xl font-semibold text-sm shadow-md shadow-purple-600/20 transition flex items-center gap-2">
                    <i class="fas fa-paper-plane text-xs"></i>
                    <span>Enviar E-mail Agora</span>
                </button>
            </div>
        </div>

    </div>
</div>

<!-- ========================================== -->
<!-- MODAL: EDITAR COBRANÇA -->
<!-- ========================================== -->
<div id="modalEditCharge" class="fixed inset-0 bg-black/60 backdrop-blur-sm hidden z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-3xl overflow-hidden transform transition-all flex flex-col max-h-[92vh] animate-in fade-in zoom-in-95 duration-200">
        
        <!-- Header -->
        <div class="border-b border-gray-100 px-6 py-4 flex items-center justify-between bg-gradient-to-r from-amber-50 to-orange-50/40">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-amber-500 text-white flex items-center justify-center shadow-md shadow-amber-500/20">
                    <i class="fas fa-edit text-base"></i>
                </div>
                <div>
                    <h3 class="font-bold text-gray-900 text-lg leading-tight" id="editChargeTitle">Editar Cobrança</h3>
                    <p class="text-xs text-amber-700 font-medium">Altere dados da cobrança, valores, itens e contato do cliente.</p>
                </div>
            </div>
            <button onclick="closeEditChargeModal()" class="w-8 h-8 rounded-lg text-gray-400 hover:text-gray-600 hover:bg-gray-100 flex items-center justify-center transition">
                <i class="fas fa-times text-sm"></i>
            </button>
        </div>

        <!-- Form Body -->
        <div class="flex-1 overflow-y-auto p-6 space-y-5">
            <input type="hidden" id="editChargeId">

            <!-- Asaas Notice Banner -->
            <div id="editAsaasNotice" class="hidden p-3.5 bg-blue-50 border border-blue-200 rounded-xl flex items-start gap-3 text-xs text-blue-900">
                <i class="fas fa-info-circle text-blue-600 text-base mt-0.5"></i>
                <div>
                    <strong class="font-semibold block text-sm mb-0.5">Cobrança Integrada ao Asaas</strong>
                    Ao salvar alterações no valor, vencimento ou descrição, os dados serão automaticamente sincronizados no gateway bancário.
                </div>
            </div>

            <!-- Dados do Cliente -->
            <div class="bg-gray-50/70 p-4 rounded-xl border border-gray-200 space-y-3">
                <h4 class="text-xs font-bold text-gray-700 uppercase tracking-wider flex items-center gap-2">
                    <i class="fas fa-user text-gray-400"></i> Informações do Destinatário
                </h4>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 mb-1">Nome do Cliente *</label>
                        <input type="text" id="editCustomerName" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 bg-white">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 mb-1">E-mail para Envio da Fatura *</label>
                        <input type="email" id="editCustomerEmail" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 bg-white" placeholder="email@cliente.com.br">
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 mb-1">Telefone / WhatsApp</label>
                        <input type="text" id="editCustomerPhone" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 bg-white" placeholder="(00) 00000-0000">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 mb-1">CPF ou CNPJ</label>
                        <input type="text" id="editCustomerDocument" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 bg-white" placeholder="000.000.000-00">
                    </div>
                </div>
            </div>

            <!-- Dados da Cobrança -->
            <div class="space-y-3">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                    <div class="md:col-span-2">
                        <label class="block text-xs font-semibold text-gray-700 mb-1">Descrição Principal da Fatura *</label>
                        <input type="text" id="editDescription" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 bg-white" placeholder="Ex: Criação de Identidade Visual e Landing Page">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 mb-1">Data de Vencimento *</label>
                        <input type="date" id="editDueDate" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 bg-white">
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">Observações Internas (Não visível ao cliente)</label>
                    <textarea id="editNotes" rows="2" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 bg-white" placeholder="Anotações internas sobre esta cobrança..."></textarea>
                </div>
            </div>

            <!-- Itens da Cobrança -->
            <div class="space-y-2">
                <div class="flex items-center justify-between">
                    <h4 class="text-xs font-bold text-gray-700 uppercase tracking-wider flex items-center gap-2">
                        <i class="fas fa-list text-gray-400"></i> Itens da Cobrança
                    </h4>
                    <button type="button" onclick="addEditItem()" class="text-xs text-amber-700 hover:text-amber-800 font-semibold flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-50 hover:bg-amber-100 border border-amber-200 transition">
                        <i class="fas fa-plus"></i> Adicionar Item
                    </button>
                </div>

                <div class="border border-gray-200 rounded-xl overflow-hidden">
                    <div class="grid grid-cols-12 gap-2 bg-gray-100/80 px-3 py-2 text-xs font-semibold text-gray-600 uppercase">
                        <div class="col-span-6">Descrição do Item</div>
                        <div class="col-span-2 text-center">Qtd</div>
                        <div class="col-span-3 text-right">Valor Unitário</div>
                        <div class="col-span-1 text-center"></div>
                    </div>
                    <div id="editItemsContainer" class="divide-y divide-gray-100 p-2 space-y-2 bg-white max-h-56 overflow-y-auto">
                        <!-- Itens dinâmicos -->
                    </div>
                    <div class="bg-gray-50 px-4 py-3 border-t border-gray-200 flex items-center justify-between">
                        <span class="text-xs font-bold text-gray-600 uppercase">Total Geral da Fatura:</span>
                        <span id="editItemsTotalAmount" class="text-lg font-bold text-gray-900">R$ 0,00</span>
                    </div>
                </div>
            </div>

        </div>

        <!-- Footer -->
        <div class="border-t border-gray-100 px-6 py-4 bg-gray-50 flex items-center justify-between">
            <button onclick="closeEditChargeModal()" type="button" class="px-4 py-2 rounded-xl border border-gray-300 text-gray-700 hover:bg-gray-100 font-medium text-sm transition">
                Cancelar
            </button>
            <div class="flex items-center gap-2">
                <button id="btnSaveAndSendEditCharge" onclick="saveEditCharge(true)" type="button" class="px-4 py-2 bg-purple-600 hover:bg-purple-700 text-white rounded-xl font-semibold text-sm shadow-sm transition flex items-center gap-2">
                    <i class="fas fa-paper-plane text-xs"></i>
                    <span>Salvar e Enviar E-mail</span>
                </button>
                <button id="btnSaveEditCharge" onclick="saveEditCharge(false)" type="button" class="px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white rounded-xl font-semibold text-sm shadow-sm transition flex items-center gap-2">
                    <i class="fas fa-check text-xs"></i>
                    <span>Salvar Alterações</span>
                </button>
            </div>
        </div>

    </div>
</div>

<!-- ========================================== -->
<!-- MODAL: VISUALIZAR DETALHES DA COBRANÇA -->
<!-- ========================================== -->
<div id="modalViewCharge" class="fixed inset-0 bg-black/60 backdrop-blur-sm hidden z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-2xl overflow-hidden flex flex-col max-h-[90vh] animate-in fade-in zoom-in-95 duration-200">
        
        <!-- Header -->
        <div class="border-b border-gray-100 px-6 py-4 flex items-center justify-between bg-gray-50">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-blue-100 text-blue-600 flex items-center justify-center">
                    <i class="fas fa-file-invoice-dollar text-lg"></i>
                </div>
                <div>
                    <h3 class="font-bold text-gray-900 text-lg" id="viewChargeTitle">Cobrança</h3>
                    <p class="text-xs text-gray-500">Detalhes completos do lançamento</p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <span id="viewChargeStatusBadge" class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-gray-100 text-gray-700">
                    -
                </span>
                <button onclick="closeViewChargeModal()" class="w-8 h-8 rounded-lg text-gray-400 hover:text-gray-600 hover:bg-gray-100 flex items-center justify-center transition">
                    <i class="fas fa-times text-sm"></i>
                </button>
            </div>
        </div>

        <!-- Body -->
        <div class="p-6 overflow-y-auto space-y-5 flex-1">
            
            <!-- Cards de Destaque -->
            <div class="grid grid-cols-2 gap-3">
                <div class="bg-blue-50/70 border border-blue-100 rounded-xl p-3.5">
                    <span class="text-xs text-blue-700 font-medium block mb-1">Valor da Cobrança</span>
                    <span id="viewChargeAmount" class="text-2xl font-bold text-blue-950">R$ 0,00</span>
                </div>
                <div class="bg-amber-50/70 border border-amber-100 rounded-xl p-3.5">
                    <span class="text-xs text-amber-700 font-medium block mb-1">Vencimento</span>
                    <span id="viewChargeDueDate" class="text-2xl font-bold text-amber-950">-</span>
                </div>
            </div>

            <!-- Dados do Cliente -->
            <div class="bg-gray-50 rounded-xl p-4 space-y-2 border border-gray-200/60">
                <h4 class="text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Dados do Cliente</h4>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-sm">
                    <div>
                        <span class="text-xs text-gray-500 block">Nome / Razão Social:</span>
                        <strong id="viewChargeCustomerName" class="text-gray-900">-</strong>
                    </div>
                    <div>
                        <span class="text-xs text-gray-500 block">E-mail:</span>
                        <span id="viewChargeCustomerEmail" class="text-gray-700">-</span>
                    </div>
                    <div>
                        <span class="text-xs text-gray-500 block">Telefone:</span>
                        <span id="viewChargeCustomerPhone" class="text-gray-700">-</span>
                    </div>
                    <div>
                        <span class="text-xs text-gray-500 block">CPF / CNPJ:</span>
                        <span id="viewChargeCustomerDoc" class="text-gray-700">-</span>
                    </div>
                </div>
            </div>

            <!-- Detalhes do Serviço & Projeto -->
            <div class="space-y-3">
                <div>
                    <span class="text-xs font-bold text-gray-500 uppercase tracking-wider block mb-1">Descrição:</span>
                    <p id="viewChargeDesc" class="text-sm text-gray-800 bg-white p-3 rounded-xl border border-gray-200">-</p>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <span class="text-xs font-bold text-gray-500 uppercase tracking-wider block mb-1">Projeto:</span>
                        <span id="viewChargeProject" class="text-sm text-gray-700 font-medium">-</span>
                    </div>
                    <div>
                        <span class="text-xs font-bold text-gray-500 uppercase tracking-wider block mb-1">Tipo:</span>
                        <span id="viewChargeType" class="text-sm text-gray-700 font-medium">-</span>
                    </div>
                </div>
            </div>

            <!-- Tabela de Itens -->
            <div>
                <h4 class="text-xs font-bold text-gray-500 uppercase tracking-wider mb-2">Itens da Cobrança</h4>
                <div class="border border-gray-200 rounded-xl overflow-hidden">
                    <table class="w-full text-left">
                        <thead class="bg-gray-50 border-b border-gray-200 text-xs text-gray-500 uppercase">
                            <tr>
                                <th class="py-2 px-3">Item</th>
                                <th class="py-2 px-3 text-center">Qtd</th>
                                <th class="py-2 px-3 text-right">Total</th>
                            </tr>
                        </thead>
                        <tbody id="viewChargeItemsBody" class="divide-y divide-gray-100 bg-white">
                            <tr><td colspan="3" class="py-3 text-center text-gray-400 text-xs">Carregando...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Links de Pagamento -->
            <div class="space-y-2 pt-2">
                <span class="text-xs font-bold text-gray-500 uppercase tracking-wider block">Página de Checkout (Cliente)</span>
                <div class="flex items-center gap-2 bg-gray-50 border border-gray-200 p-2.5 rounded-xl">
                    <i class="fas fa-link text-blue-600 text-xs"></i>
                    <span id="viewChargePayUrlText" class="text-xs font-mono text-gray-700 truncate flex-1"></span>
                    <button onclick="copyPaymentUrlFromViewModal()" type="button" class="px-2.5 py-1 bg-white border border-gray-200 hover:bg-gray-100 rounded text-xs font-semibold transition">
                        Copiar
                    </button>
                    <a id="viewChargePayLink" href="#" target="_blank" class="px-2.5 py-1 bg-blue-600 text-white rounded text-xs font-semibold hover:bg-blue-700 transition">
                        Abrir
                    </a>
                </div>
            </div>

            <div id="viewChargeAsaasBox" class="hidden">
                <a id="viewChargeAsaasLink" href="#" target="_blank" class="text-xs text-emerald-700 hover:underline inline-flex items-center gap-1 font-semibold">
                    <i class="fas fa-file-invoice text-emerald-600"></i>
                    <span>Abrir Fatura Bancária no Asaas</span>
                </a>
            </div>

        </div>

        <!-- Footer -->
        <div class="border-t border-gray-100 px-6 py-4 bg-gray-50 flex items-center justify-between">
            <button onclick="closeViewChargeModal()" type="button" class="px-4 py-2 rounded-xl border border-gray-300 text-gray-700 hover:bg-gray-100 font-medium text-sm transition">
                Fechar
            </button>
            <div class="flex items-center gap-2">
                <button id="viewChargeBtnEdit" type="button" class="px-4 py-2 bg-amber-500 hover:bg-amber-600 text-white rounded-xl font-semibold text-sm shadow-sm transition flex items-center gap-2">
                    <i class="fas fa-edit text-xs"></i>
                    <span>Editar Cobrança</span>
                </button>
                <button id="viewChargeBtnSendEmail" type="button" class="px-4 py-2 bg-purple-600 hover:bg-purple-700 text-white rounded-xl font-semibold text-sm shadow-sm transition flex items-center gap-2">
                    <i class="fas fa-paper-plane text-xs"></i>
                    <span>Enviar por E-mail</span>
                </button>
            </div>
        </div>

    </div>
</div>

<?php include __DIR__ . '/partials/admin_layout_end.php'; ?>

