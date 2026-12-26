<?php
/**
 * site_auditor_admin.php (V2) - Painel Administrativo do Motor Auditor de Sites & Oportunidades
 * Exibe Print da 1ª Dobra estilo GTmetrix, Conceito A-E, 7 Pilares, Link Limpo (/raio-x/slug) e Disparo WhatsApp/E-mail.
 */

header('Content-Type: text/html; charset=utf-8');
session_start();

if (!isset($_SESSION['user_id']) || (($_SESSION['role'] ?? '') !== 'admin')) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/classes/Agency360Schema.php';
require_once __DIR__ . '/classes/AISiteAuditorService.php';

$pdo = Database::getInstance()->getConnection();
Agency360Schema::ensure($pdo);
$auditorSvc = new AISiteAuditorService($pdo);
$publicLpUrl = $auditorSvc->getPublicLandingUrl();

if (!userHasPermission('agencia_360_auditor')) {
    header('Location: admin.php');
    exit;
}

try {
    $stChk = $pdo->query("SELECT `value` FROM app_settings WHERE `key` = 'sidebar_hidden_items' LIMIT 1");
    $hiddenArr = json_decode((string)$stChk->fetchColumn(), true);
    if (is_array($hiddenArr) && in_array('agencia_360_auditor', $hiddenArr, true)) {
        header('Location: admin.php');
        exit;
    }
} catch (Throwable $e) {}

$pageTitle = 'Auditor de Sites & Oportunidades IA - SINTETICA';
$activeMenu = 'site_auditor';

include __DIR__ . '/partials/admin_layout_start.php';
?>

<div class="p-4 sm:p-6 lg:p-8 max-w-7xl mx-auto space-y-6">

    <!-- Header -->
    <div class="bg-gradient-to-r from-slate-900 via-blue-950 to-indigo-950 text-white p-6 sm:p-8 rounded-3xl shadow-lg relative overflow-hidden">
        <div class="absolute -right-12 -top-12 w-64 h-64 bg-blue-500/20 rounded-full blur-3xl pointer-events-none"></div>
        <div class="relative z-10 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
            <div class="flex items-start gap-4">
                <div class="w-14 h-14 rounded-2xl bg-blue-500/20 border border-blue-400/30 flex items-center justify-center text-2xl text-blue-300 shrink-0">
                    <i class="fas fa-magnifying-glass-chart"></i>
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="text-[11px] font-bold uppercase tracking-wider px-2.5 py-0.5 rounded-full bg-blue-500/30 text-blue-200 border border-blue-400/30">Agência 360 • Módulo 1 (V2 Visual)</span>
                        <span class="text-[11px] font-bold uppercase tracking-wider px-2.5 py-0.5 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-400/30">Print 1ª Dobra + 7 Pilares</span>
                    </div>
                    <h1 class="text-2xl sm:text-3xl font-extrabold mt-1">Consultor & Auditor Visual de Sites</h1>
                    <p class="text-sm text-blue-100/80 mt-1">Captura o print da 1ª dobra estilo GTmetrix, analisa Layout, SEO, SEO com IA, Performance e Anúncios sem jargão técnico, e gera link limpo <code>/raio-x/empresa</code>.</p>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2.5 self-start md:self-center">
                <button type="button" onclick="copyLpUrl()" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-emerald-500 hover:bg-emerald-400 text-slate-950 text-xs sm:text-sm font-extrabold shadow-md transition" title="<?= htmlspecialchars($publicLpUrl) ?>">
                    <i class="fas fa-magnet"></i> Copiar Link da LP Captadora
                </button>
                <a href="<?= htmlspecialchars($publicLpUrl) ?>" target="_blank" class="inline-flex items-center gap-2 px-3.5 py-2.5 rounded-xl bg-white/15 hover:bg-white/25 text-white text-xs sm:text-sm font-semibold border border-white/15 transition">
                    <i class="fas fa-up-right-from-square"></i> Abrir LP
                </a>
                <button onclick="loadAudits()" class="inline-flex items-center gap-2 px-3.5 py-2.5 rounded-xl bg-white/10 hover:bg-white/20 text-white text-xs sm:text-sm font-semibold border border-white/15 transition">
                    <i class="fas fa-rotate"></i>
                </button>
            </div>
        </div>
    </div>

    <!-- KPIs -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm">
            <div class="text-xs font-bold uppercase text-gray-400">Sites Auditados</div>
            <div id="kpi-total" class="text-3xl font-extrabold text-gray-900 mt-1">0</div>
            <div class="text-xs text-gray-500 mt-1">Com print salvo em <code>uploads/agency360</code></div>
        </div>
        <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm">
            <div class="text-xs font-bold uppercase text-rose-500">Oportunidades Quentes</div>
            <div id="kpi-hot" class="text-3xl font-extrabold text-gray-900 mt-1">0</div>
            <div class="text-xs text-gray-500 mt-1">Notas C, D ou E (&lt; 70%)</div>
        </div>
        <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm">
            <div class="text-xs font-bold uppercase text-indigo-600">Relatórios Abertos</div>
            <div id="kpi-views" class="text-3xl font-extrabold text-gray-900 mt-1">0</div>
            <div class="text-xs text-gray-500 mt-1">Visualizações dos clientes</div>
        </div>
        <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm">
            <div class="text-xs font-bold uppercase text-emerald-600">Abordagens Enviadas</div>
            <div id="kpi-sent" class="text-3xl font-extrabold text-gray-900 mt-1">0</div>
            <div class="text-xs text-gray-500 mt-1">WhatsApp + E-mail disparados</div>
        </div>
    </div>

    <!-- Scanner Form Card -->
    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 space-y-5">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border-b border-gray-100 pb-4">
            <div>
                <h2 class="text-lg font-bold text-gray-900 flex items-center gap-2">
                    <i class="fas fa-camera text-blue-600"></i> Gerar Novo Raio-X Visual (Estilo GTmetrix + Consultoria)
                </h2>
                <p class="text-xs text-gray-500">Fotografa a primeira dobra, analisa o visual com Gemini Vision e monta a apresentação de Dores → Como Ajudamos.</p>
            </div>
            <div class="inline-flex bg-gray-100 p-1 rounded-xl text-xs font-semibold">
                <button type="button" onclick="setSourceMode('custom')" id="mode-custom" class="source-mode-btn px-3 py-1.5 rounded-lg bg-white text-blue-600 shadow-sm">URL Avulsa</button>
                <button type="button" onclick="setSourceMode('client')" id="mode-client" class="source-mode-btn px-3 py-1.5 rounded-lg text-gray-600 hover:text-gray-900">Cliente Atual</button>
                <button type="button" onclick="setSourceMode('lead')" id="mode-lead" class="source-mode-btn px-3 py-1.5 rounded-lg text-gray-600 hover:text-gray-900">Lead do CRM</button>
            </div>
        </div>

        <div id="picker-client-wrap" class="hidden bg-blue-50/60 border border-blue-100 rounded-xl p-4">
            <label class="block text-xs font-bold text-blue-900 uppercase mb-1.5">Selecionar Cliente da Base</label>
            <select id="select-client" onchange="onSelectClient()" class="w-full rounded-xl border border-blue-200 px-3.5 py-2.5 text-sm bg-white focus:ring-2 focus:ring-blue-500 outline-none">
                <option value="">-- Escolha um cliente --</option>
            </select>
        </div>

        <div id="picker-lead-wrap" class="hidden bg-purple-50/60 border border-purple-100 rounded-xl p-4">
            <label class="block text-xs font-bold text-purple-900 uppercase mb-1.5">Selecionar Lead Comercial</label>
            <select id="select-lead" onchange="onSelectLead()" class="w-full rounded-xl border border-purple-200 px-3.5 py-2.5 text-sm bg-white focus:ring-2 focus:ring-purple-500 outline-none">
                <option value="">-- Escolha um lead --</option>
            </select>
        </div>

        <form id="formRunAudit" onsubmit="submitAudit(event)" class="grid grid-cols-1 md:grid-cols-12 gap-4">
            <input type="hidden" id="audit-client-id" value="">
            <input type="hidden" id="audit-lead-id" value="">

            <div class="md:col-span-4">
                <label class="block text-xs font-bold text-gray-600 uppercase mb-1">URL do Site *</label>
                <div class="relative">
                    <i class="fas fa-globe absolute left-3.5 top-3.5 text-gray-400"></i>
                    <input type="text" id="audit-url" required placeholder="ex: suaempresa.com.br"
                           class="w-full pl-9 pr-3.5 py-2.5 rounded-xl border border-gray-200 text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                </div>
            </div>

            <div class="md:col-span-3">
                <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Nome da Empresa (gera o link!)</label>
                <input type="text" id="audit-name" placeholder="Ex: Clínica Sorriso"
                       class="w-full px-3.5 py-2.5 rounded-xl border border-gray-200 text-sm focus:ring-2 focus:ring-blue-500 outline-none">
            </div>

            <div class="md:col-span-3">
                <label class="block text-xs font-bold text-gray-600 uppercase mb-1">WhatsApp (com DDD)</label>
                <input type="text" id="audit-phone" placeholder="(31) 99999-9999"
                       class="w-full px-3.5 py-2.5 rounded-xl border border-gray-200 text-sm focus:ring-2 focus:ring-blue-500 outline-none">
            </div>

            <div class="md:col-span-2">
                <label class="block text-xs font-bold text-gray-600 uppercase mb-1">E-mail</label>
                <input type="email" id="audit-email" placeholder="contato@empresa.com"
                       class="w-full px-3.5 py-2.5 rounded-xl border border-gray-200 text-sm focus:ring-2 focus:ring-blue-500 outline-none">
            </div>

            <div class="md:col-span-12 flex flex-col sm:flex-row items-center justify-between gap-3 pt-2">
                <div id="audit-progress-msg" class="text-xs text-blue-600 font-medium hidden">
                    <i class="fas fa-circle-notch fa-spin mr-1.5"></i>
                    <span>Capturando print da 1ª dobra, avaliando design/SEO/IA com Gemini Vision e montando link <code>/raio-x/...</code> (leva ~10-18s)...</span>
                </div>
                <button type="submit" id="btn-run-audit" class="w-full sm:w-auto ml-auto inline-flex items-center justify-center gap-2 px-6 py-3 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-sm shadow-md shadow-blue-500/20 transition">
                    <i class="fas fa-wand-magic-sparkles"></i> Capturar Print & Gerar Raio-X
                </button>
            </div>
        </form>
    </div>

    <!-- Audits History Table -->
    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
            <h3 class="font-bold text-gray-900 text-base">Histórico de Diagnósticos Visuais</h3>
            <span class="text-xs text-gray-400">Links limpos no formato <code>/raio-x/nome-da-empresa</code></span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="bg-gray-50 text-[11px] font-bold uppercase text-gray-500 border-b border-gray-100">
                        <th class="py-3.5 px-5">1ª Dobra & Empresa</th>
                        <th class="py-3.5 px-4 text-center">Conceito</th>
                        <th class="py-3.5 px-4 text-center hidden lg:table-cell">Pilares (Layout / Vel / SEO / IA)</th>
                        <th class="py-3.5 px-4 text-center">Visualizações</th>
                        <th class="py-3.5 px-4 text-center">Disparo</th>
                        <th class="py-3.5 px-5 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody id="audits-tbody" class="divide-y divide-gray-100 text-sm">
                    <tr>
                        <td colspan="6" class="py-12 text-center text-gray-400">
                            <i class="fas fa-circle-notch fa-spin text-2xl text-blue-500 mb-2"></i>
                            <p>Carregando auditorias...</p>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- MODAL DE RESULTADO & DISPARO MULTICANAL -->
<div id="auditDetailModal" class="hidden fixed inset-0 z-[10000] flex items-center justify-center p-3 sm:p-6">
    <div class="fixed inset-0 bg-slate-900/75 backdrop-blur-sm" onclick="closeAuditModal()"></div>
    <div class="bg-white rounded-3xl w-full max-w-5xl max-h-[92vh] relative z-10 shadow-2xl flex flex-col overflow-hidden">
        <!-- Modal Header -->
        <div class="bg-slate-900 text-white px-6 py-4 flex items-center justify-between gap-3 shrink-0">
            <div class="flex items-center gap-3 min-w-0">
                <div id="modal-grade-badge" class="w-12 h-12 rounded-2xl bg-blue-600 flex flex-col items-center justify-center font-black text-xl shrink-0">B</div>
                <div class="min-w-0">
                    <h3 id="modal-domain-title" class="font-bold text-lg truncate">dominio.com.br</h3>
                    <p id="modal-public-url-text" class="text-xs text-blue-300 truncate"></p>
                </div>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <a id="modal-public-link" href="#" target="_blank" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-emerald-500 hover:bg-emerald-400 text-slate-950 text-xs font-extrabold transition">
                    <i class="fas fa-up-right-from-square"></i> Abrir Relatório do Cliente
                </a>
                <button type="button" onclick="copyPublicLink()" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-white/10 hover:bg-white/20 text-white text-xs font-semibold transition">
                    <i class="far fa-copy"></i> Copiar Link
                </button>
                <button type="button" onclick="closeAuditModal()" class="w-9 h-9 rounded-xl bg-white/10 hover:bg-rose-500/80 text-white flex items-center justify-center transition">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>

        <!-- Modal Tabs -->
        <div class="border-b border-gray-200 px-6 bg-gray-50 flex space-x-6 overflow-x-auto shrink-0">
            <button type="button" onclick="switchModalTab('summary')" id="mtab-summary" class="modal-tab-btn py-3.5 text-xs font-bold uppercase tracking-wider border-b-2 border-blue-600 text-blue-600">
                <i class="fas fa-desktop mr-1"></i> Print 1ª Dobra, Dores & Soluções
            </button>
            <button type="button" onclick="switchModalTab('whatsapp')" id="mtab-whatsapp" class="modal-tab-btn py-3.5 text-xs font-bold uppercase tracking-wider border-b-2 border-transparent text-gray-500 hover:text-gray-800">
                <i class="fab fa-whatsapp mr-1 text-emerald-600"></i> Enviar no WhatsApp
            </button>
            <button type="button" onclick="switchModalTab('email')" id="mtab-email" class="modal-tab-btn py-3.5 text-xs font-bold uppercase tracking-wider border-b-2 border-transparent text-gray-500 hover:text-gray-800">
                <i class="fas fa-envelope mr-1 text-indigo-600"></i> Enviar E-mail HTML
            </button>
        </div>

        <!-- Modal Body -->
        <div class="p-6 overflow-y-auto flex-1 space-y-6">
            <!-- TAB 1: SUMMARY -->
            <div id="mcontent-summary" class="space-y-6">
                <!-- Print + Headline -->
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-center bg-slate-50 border border-slate-200 rounded-2xl p-4">
                    <div class="lg:col-span-5 rounded-xl overflow-hidden border border-slate-200 bg-white shadow-sm aspect-[16/10]">
                        <img id="modal-screenshot-img" src="" alt="Print 1ª Dobra" class="w-full h-full object-cover object-top">
                    </div>
                    <div class="lg:col-span-7 space-y-2.5">
                        <span id="modal-verdict-chip" class="inline-block text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-blue-100 text-blue-800">Análise da 1ª Dobra</span>
                        <div id="modal-headline" class="font-extrabold text-gray-900 text-base sm:text-lg leading-snug"></div>
                        <p id="modal-exec-summary" class="text-xs sm:text-sm text-gray-600 whitespace-pre-line"></p>
                    </div>
                </div>

                <!-- 7 Pillars -->
                <div id="modal-scores-grid" class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-2.5"></div>

                <!-- Pains & How We Help -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
                    <div>
                        <h4 class="text-xs font-extrabold uppercase text-rose-600 mb-2.5"><i class="fas fa-circle-exclamation mr-1"></i> Dores Apresentadas ao Cliente</h4>
                        <div id="modal-pains-list" class="space-y-3"></div>
                    </div>
                    <div>
                        <h4 class="text-xs font-extrabold uppercase text-emerald-700 mb-2.5"><i class="fas fa-rocket mr-1"></i> Como a 3 Pixel Ajuda</h4>
                        <div id="modal-solutions-list" class="space-y-3"></div>
                    </div>
                </div>
            </div>

            <!-- TAB 2: WHATSAPP -->
            <div id="mcontent-whatsapp" class="hidden space-y-4 max-w-2xl mx-auto">
                <div class="bg-emerald-50 border border-emerald-200 rounded-2xl p-4 text-xs text-emerald-900">
                    <i class="fab fa-whatsapp text-emerald-600 text-sm mr-1"></i>
                    Mensagem consultiva pronta com o novo link amigável <code>/raio-x/...</code>. Edite se desejar antes de enviar!
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Número do WhatsApp (com DDD)</label>
                    <input type="text" id="send-wa-phone" placeholder="Ex: 31999998888"
                           class="w-full px-4 py-2.5 rounded-xl border border-gray-300 text-sm focus:ring-2 focus:ring-emerald-500 outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Mensagem Personalizada</label>
                    <textarea id="send-wa-message" rows="8"
                              class="w-full px-4 py-3 rounded-xl border border-gray-300 text-sm focus:ring-2 focus:ring-emerald-500 outline-none"></textarea>
                </div>
                <div class="flex flex-wrap items-center justify-end gap-3 pt-2">
                    <button type="button" onclick="openManualWhatsAppWeb()" class="px-4 py-2.5 rounded-xl border border-emerald-300 text-emerald-700 hover:bg-emerald-50 text-xs font-bold transition">
                        <i class="fas fa-external-link-alt mr-1"></i> Abrir no WhatsApp Web
                    </button>
                    <button type="button" id="btn-send-wa-api" onclick="dispatchWhatsAppApi()" class="px-6 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-bold shadow-md transition">
                        <i class="fab fa-whatsapp mr-1.5"></i> Disparar Agora pela API
                    </button>
                </div>
            </div>

            <!-- TAB 3: EMAIL -->
            <div id="mcontent-email" class="hidden space-y-4 max-w-2xl mx-auto">
                <div class="bg-indigo-50 border border-indigo-200 rounded-2xl p-4 text-xs text-indigo-900">
                    <i class="fas fa-envelope-open-text text-indigo-600 text-sm mr-1"></i>
                    O E-mail HTML já inclui a <strong>foto da 1ª dobra do site do cliente</strong>, a Nota Letra (A-E), as principais dores e o botão para o relatório completo.
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">E-mail do Destinatário</label>
                    <input type="email" id="send-email-to" placeholder="cliente@empresa.com.br"
                           class="w-full px-4 py-2.5 rounded-xl border border-gray-300 text-sm focus:ring-2 focus:ring-indigo-500 outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Assunto do E-mail</label>
                    <input type="text" id="send-email-subject"
                           class="w-full px-4 py-2.5 rounded-xl border border-gray-300 text-sm focus:ring-2 focus:ring-indigo-500 outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Texto de Abertura (Opcional)</label>
                    <textarea id="send-email-intro" rows="4"
                              class="w-full px-4 py-3 rounded-xl border border-gray-300 text-sm focus:ring-2 focus:ring-indigo-500 outline-none"></textarea>
                </div>
                <div class="flex justify-end pt-2">
                    <button type="button" id="btn-send-email-api" onclick="dispatchEmailApi()" class="px-6 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-bold shadow-md transition">
                        <i class="fas fa-paper-plane mr-1.5"></i> Enviar Relatório por E-mail
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
let cachedTargets = { clients: [], leads: [] };
let currentAudit = null;

document.addEventListener('DOMContentLoaded', () => {
    loadAudits();
    loadTargetsSuggestions();
});

function setSourceMode(mode) {
    document.querySelectorAll('.source-mode-btn').forEach(b => {
        b.classList.remove('bg-white', 'text-blue-600', 'shadow-sm');
        b.classList.add('text-gray-600');
    });
    const active = document.getElementById('mode-' + mode);
    if (active) {
        active.classList.add('bg-white', 'text-blue-600', 'shadow-sm');
        active.classList.remove('text-gray-600');
    }

    document.getElementById('picker-client-wrap').classList.toggle('hidden', mode !== 'client');
    document.getElementById('picker-lead-wrap').classList.toggle('hidden', mode !== 'lead');

    if (mode === 'custom') {
        document.getElementById('audit-client-id').value = '';
        document.getElementById('audit-lead-id').value = '';
    }
}

async function loadTargetsSuggestions() {
    try {
        const r = await fetch('api_site_auditor.php?action=targets_suggestions');
        const data = await r.json();
        if (!data.success) return;
        cachedTargets = data;

        const selC = document.getElementById('select-client');
        (data.clients || []).forEach(c => {
            const opt = document.createElement('option');
            opt.value = c.id;
            opt.textContent = c.name + (c.domain ? ` (${c.domain})` : '');
            selC.appendChild(opt);
        });

        const selL = document.getElementById('select-lead');
        (data.leads || []).forEach(l => {
            const opt = document.createElement('option');
            opt.value = l.id;
            opt.textContent = (l.company_name ? `${l.company_name} — ${l.name}` : l.name);
            selL.appendChild(opt);
        });
    } catch (e) {}
}

function onSelectClient() {
    const id = document.getElementById('select-client').value;
    const c = (cachedTargets.clients || []).find(x => String(x.id) === String(id));
    document.getElementById('audit-client-id').value = id || '';
    document.getElementById('audit-lead-id').value = '';
    if (c) {
        document.getElementById('audit-name').value = c.name || '';
        document.getElementById('audit-email').value = c.email || '';
        document.getElementById('audit-phone').value = c.mobile_phone || c.phone || '';
        if (c.domain) document.getElementById('audit-url').value = c.domain;
    }
}

function onSelectLead() {
    const id = document.getElementById('select-lead').value;
    const l = (cachedTargets.leads || []).find(x => String(x.id) === String(id));
    document.getElementById('audit-lead-id').value = id || '';
    document.getElementById('audit-client-id').value = '';
    if (l) {
        document.getElementById('audit-name').value = l.company_name || l.name || '';
        document.getElementById('audit-email').value = l.email || '';
        document.getElementById('audit-phone').value = l.mobile_phone || l.phone || '';
        const urlMatch = (l.notes || '').match(/(https?:\/\/[^\s]+|[a-zA-Z0-9-]+\.[a-zA-Z]{2,}(\.[a-zA-Z]{2,})?)/);
        if (urlMatch && urlMatch[0] && !urlMatch[0].includes('@')) {
            document.getElementById('audit-url').value = urlMatch[0];
        }
    }
}

async function submitAudit(e) {
    e.preventDefault();
    const btn = document.getElementById('btn-run-audit');
    const prog = document.getElementById('audit-progress-msg');

    const fd = new FormData();
    fd.append('action', 'run_audit');
    fd.append('url', document.getElementById('audit-url').value.trim());
    fd.append('target_name', document.getElementById('audit-name').value.trim());
    fd.append('target_phone', document.getElementById('audit-phone').value.trim());
    fd.append('target_email', document.getElementById('audit-email').value.trim());
    fd.append('client_id', document.getElementById('audit-client-id').value);
    fd.append('lead_id', document.getElementById('audit-lead-id').value);

    btn.disabled = true;
    const origHtml = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Fotografando & Analisando...';
    prog.classList.remove('hidden');

    try {
        const r = await fetch('api_site_auditor.php?action=run_audit', { method: 'POST', body: fd });
        const res = await r.json();
        if (!res.success) throw new Error(res.error || 'Falha ao auditar o site.');

        await loadAudits();
        openAuditModalData(res.audit);
        Swal.fire({
            icon: 'success',
            title: `Conceito ${res.audit.grade?.letter || ''} (${res.audit.overall_score}%)`,
            text: `Link gerado: ${res.audit.public_url}`,
            timer: 2600,
            showConfirmButton: false
        });
    } catch (err) {
        Swal.fire({ icon: 'error', title: 'Não foi possível auditar', text: err.message });
    } finally {
        btn.disabled = false;
        btn.innerHTML = origHtml;
        prog.classList.add('hidden');
    }
}

function gradeBadgeColor(score) {
    const s = parseInt(score || 0, 10);
    if (s >= 85) return { letter: 'A', cls: 'bg-emerald-600 text-white' };
    if (s >= 70) return { letter: 'B', cls: 'bg-blue-600 text-white' };
    if (s >= 55) return { letter: 'C', cls: 'bg-amber-500 text-white' };
    if (s >= 40) return { letter: 'D', cls: 'bg-orange-500 text-white' };
    return { letter: 'E', cls: 'bg-rose-600 text-white' };
}

async function loadAudits() {
    const tbody = document.getElementById('audits-tbody');
    try {
        const r = await fetch('api_site_auditor.php?action=list&limit=100');
        const data = await r.json();
        if (!data.success) throw new Error(data.error || 'Erro ao carregar');

        const list = data.audits || [];
        document.getElementById('kpi-total').textContent = list.length;
        document.getElementById('kpi-hot').textContent = list.filter(a => parseInt(a.overall_score, 10) < 70).length;
        document.getElementById('kpi-views').textContent = list.reduce((acc, a) => acc + parseInt(a.views_count || 0, 10), 0);
        document.getElementById('kpi-sent').textContent = list.filter(a => a.whatsapp_sent_at || a.email_sent_at).length;

        if (list.length === 0) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="6" class="py-14 text-center text-gray-400">
                        <i class="fas fa-camera text-3xl text-gray-300 mb-2"></i>
                        <p class="font-medium text-gray-600">Nenhuma auditoria realizada ainda</p>
                        <p class="text-xs mt-1">Digite uma URL acima para capturar a 1ª dobra e gerar seu primeiro Raio-X.</p>
                    </td>
                </tr>`;
            return;
        }

        tbody.innerHTML = list.map(a => {
            const views = parseInt(a.views_count || 0, 10);
            const g = gradeBadgeColor(a.overall_score);
            const fallbackThumb = 'https://s.wordpress.com/mshots/v1/' + encodeURIComponent(a.url || ('https://' + a.domain)) + '?w=400&h=260';
            const thumb = a.screenshot_url || fallbackThumb;

            const waSent = a.whatsapp_sent_at ? `<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[11px] font-semibold bg-emerald-50 text-emerald-700"><i class="fab fa-whatsapp"></i> OK</span>` : '';
            const emSent = a.email_sent_at ? `<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[11px] font-semibold bg-indigo-50 text-indigo-700"><i class="fas fa-envelope"></i> OK</span>` : '';
            const noneSent = (!waSent && !emSent) ? `<span class="text-xs text-gray-400">Não enviado</span>` : '';

            return `
                <tr class="hover:bg-gray-50/80 transition">
                    <td class="py-3.5 px-5">
                        <div class="flex items-center gap-3.5">
                            <img src="${escapeHtml(thumb)}" onerror="this.onerror=null;this.src='${escapeHtml(fallbackThumb)}';"
                                 class="w-16 h-10 rounded-lg object-cover object-top border border-gray-200 shrink-0 bg-gray-100" alt="Thumb">
                            <div class="min-w-0">
                                <div class="font-bold text-gray-900 truncate">${escapeHtml(a.target_name || a.domain)}</div>
                                <div class="text-xs text-blue-600 truncate">${escapeHtml(a.public_slug ? '/raio-x/' + a.public_slug : a.domain)}</div>
                            </div>
                        </div>
                    </td>
                    <td class="py-3.5 px-4 text-center">
                        <div class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-xl font-extrabold text-xs ${g.cls}">
                            <span>${g.letter}</span>
                            <span class="opacity-85 font-semibold">(${a.overall_score}%)</span>
                        </div>
                    </td>
                    <td class="py-3.5 px-4 text-center hidden lg:table-cell text-xs text-gray-600 font-medium">
                        <span title="Layout & 1ª Dobra">🎨 ${a.layout_score || a.overall_score}%</span> •
                        <span title="Performance">⚡ ${a.performance_score}%</span> •
                        <span title="SEO Google">🔍 ${a.seo_score}%</span> •
                        <span title="SEO com IA">🤖 ${a.ai_geo_score}%</span>
                    </td>
                    <td class="py-3.5 px-4 text-center">
                        ${views > 0
                            ? `<span class="inline-flex items-center gap-1 text-xs font-bold text-blue-600 bg-blue-50 px-2.5 py-1 rounded-lg"><i class="far fa-eye"></i> ${views}x</span>`
                            : `<span class="text-xs text-gray-400">0</span>`}
                    </td>
                    <td class="py-3.5 px-4 text-center space-x-1">
                        ${waSent}${emSent}${noneSent}
                    </td>
                    <td class="py-3.5 px-5 text-right space-x-1.5 whitespace-nowrap">
                        <button onclick="openAuditById(${a.id})" class="px-3 py-1.5 rounded-lg bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold transition">
                            <i class="fas fa-paper-plane mr-1"></i> Abrir & Disparar
                        </button>
                        <a href="${escapeHtml(a.public_url)}" target="_blank" class="inline-flex items-center px-2.5 py-1.5 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs transition" title="Ver Relatório Público">
                            <i class="fas fa-external-link-alt"></i>
                        </a>
                        <button onclick="deleteAudit(${a.id})" class="px-2.5 py-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 text-xs transition" title="Excluir">
                            <i class="far fa-trash-alt"></i>
                        </button>
                    </td>
                </tr>
            `;
        }).join('');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="6" class="py-8 text-center text-rose-500 text-sm">${escapeHtml(e.message)}</td></tr>`;
    }
}

async function openAuditById(id) {
    try {
        const r = await fetch('api_site_auditor.php?action=get&id=' + id);
        const data = await r.json();
        if (!data.success) throw new Error(data.error || 'Erro ao abrir auditoria');
        openAuditModalData(data.audit);
    } catch (e) {
        Swal.fire({ icon: 'error', title: 'Erro', text: e.message });
    }
}

function openAuditModalData(audit) {
    currentAudit = audit;
    const diag = audit.diagnosis || {};
    const g = gradeBadgeColor(audit.overall_score);

    const badge = document.getElementById('modal-grade-badge');
    badge.textContent = g.letter;
    badge.className = `w-12 h-12 rounded-2xl flex items-center justify-center font-black text-2xl shrink-0 ${g.cls}`;

    document.getElementById('modal-domain-title').textContent = `${audit.target_name || audit.domain} (${audit.overall_score}%)`;
    document.getElementById('modal-public-url-text').textContent = audit.public_url;
    document.getElementById('modal-public-link').href = audit.public_url;

    const fallbackShot = 'https://s.wordpress.com/mshots/v1/' + encodeURIComponent(audit.url || ('https://' + audit.domain)) + '?w=1280&h=800';
    const imgEl = document.getElementById('modal-screenshot-img');
    imgEl.onerror = () => { imgEl.onerror = null; imgEl.src = fallbackShot; };
    imgEl.src = audit.screenshot_url || fallbackShot;

    document.getElementById('modal-verdict-chip').textContent = diag.first_fold_critique?.verdict_badge || 'Análise Visual 1ª Dobra';
    document.getElementById('modal-headline').textContent = diag.headline || '';
    document.getElementById('modal-exec-summary').textContent = diag.opening_story || diag.executive_summary || '';

    const pillars = [
        { label: 'Layout', val: audit.layout_score || audit.overall_score },
        { label: 'Performance', val: audit.performance_score },
        { label: 'SEO Google', val: audit.seo_score },
        { label: 'SEO c/ IA', val: audit.ai_geo_score },
        { label: 'Conversão', val: audit.conversion_score },
        { label: 'Anúncios', val: audit.ads_tracking_score },
        { label: 'Prova Social', val: audit.social_reputation_score || 50 },
    ];
    document.getElementById('modal-scores-grid').innerHTML = pillars.map(p => `
        <div class="bg-gray-50 border border-gray-200/80 rounded-xl p-2.5 text-center">
            <div class="text-[10px] font-bold text-gray-500 uppercase truncate">${p.label}</div>
            <div class="text-lg font-extrabold text-gray-900 mt-0.5">${p.val}%</div>
        </div>
    `).join('');

    const pains = diag.pains || (diag.critical_opportunities || []).map(o => ({
        pillar: o.category, title: o.title, cost_of_inaction: o.business_impact
    }));
    document.getElementById('modal-pains-list').innerHTML = pains.map(p => `
        <div class="border border-rose-100 bg-rose-50/40 rounded-xl p-3.5 space-y-1">
            <div class="text-[10px] font-bold uppercase text-rose-600">${escapeHtml(p.pillar || 'Dor')}</div>
            <div class="font-bold text-gray-900 text-xs sm:text-sm">${escapeHtml(p.title || '')}</div>
            <div class="text-xs text-gray-600">${escapeHtml(p.cost_of_inaction || p.what_happens || '')}</div>
        </div>
    `).join('');

    const sols = diag.how_we_help || (diag.recommended_services || []).map(s => ({
        service_pillar: '3 Pixel', title: s.service_name, business_result: s.expected_result
    }));
    document.getElementById('modal-solutions-list').innerHTML = sols.map(s => `
        <div class="border border-emerald-100 bg-emerald-50/40 rounded-xl p-3.5 space-y-1">
            <div class="text-[10px] font-bold uppercase text-emerald-700">${escapeHtml(s.service_pillar || 'Solução')}</div>
            <div class="font-bold text-gray-900 text-xs sm:text-sm">${escapeHtml(s.title || '')}</div>
            <div class="text-xs text-gray-600">${escapeHtml(s.action_plan || s.business_result || '')}</div>
        </div>
    `).join('');

    document.getElementById('send-wa-phone').value = audit.target_phone || '';
    document.getElementById('send-wa-message').value = audit.whatsapp_pitch || '';
    document.getElementById('send-email-to').value = audit.target_email || '';
    document.getElementById('send-email-subject').value = audit.email_subject || '';
    document.getElementById('send-email-intro').value = diag.email_intro || '';

    switchModalTab('summary');
    document.getElementById('auditDetailModal').classList.remove('hidden');
}

function closeAuditModal() {
    document.getElementById('auditDetailModal').classList.add('hidden');
}

function switchModalTab(tab) {
    ['summary', 'whatsapp', 'email'].forEach(t => {
        document.getElementById('mcontent-' + t).classList.toggle('hidden', t !== tab);
        const btn = document.getElementById('mtab-' + t);
        if (t === tab) {
            btn.classList.add('border-blue-600', 'text-blue-600');
            btn.classList.remove('border-transparent', 'text-gray-500');
        } else {
            btn.classList.remove('border-blue-600', 'text-blue-600');
            btn.classList.add('border-transparent', 'text-gray-500');
        }
    });
}

function copyPublicLink() {
    if (!currentAudit) return;
    navigator.clipboard.writeText(currentAudit.public_url);
    Swal.fire({ icon: 'success', title: 'Link copiado!', text: currentAudit.public_url, timer: 1600, showConfirmButton: false });
}

function copyLpUrl() {
    const lp = <?= json_encode($publicLpUrl) ?>;
    navigator.clipboard.writeText(lp);
    Swal.fire({
        icon: 'success',
        title: 'Link da LP Captadora Copiado!',
        text: lp + ' — Pronto para divulgar no Instagram, WhatsApp ou Anúncios!',
        timer: 2600,
        showConfirmButton: false
    });
}

function openManualWhatsAppWeb() {
    if (!currentAudit) return;
    let digits = (document.getElementById('send-wa-phone').value || '').replace(/\D/g, '');
    if (digits.length === 10 || digits.length === 11) digits = '55' + digits;
    const msg = document.getElementById('send-wa-message').value || '';
    const url = digits ? `https://wa.me/${digits}?text=${encodeURIComponent(msg)}` : `https://wa.me/?text=${encodeURIComponent(msg)}`;
    window.open(url, '_blank');
}

async function dispatchWhatsAppApi() {
    if (!currentAudit) return;
    const btn = document.getElementById('btn-send-wa-api');
    const phone = document.getElementById('send-wa-phone').value.trim();
    const message = document.getElementById('send-wa-message').value.trim();

    if (!phone) {
        Swal.fire({ icon: 'warning', title: 'Informe o WhatsApp', text: 'Preencha o número com DDD para disparar.' });
        return;
    }

    btn.disabled = true;
    const orig = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Enviando...';

    try {
        const fd = new FormData();
        fd.append('audit_id', currentAudit.id);
        fd.append('phone', phone);
        fd.append('message', message);

        const r = await fetch('api_site_auditor.php?action=send_whatsapp', { method: 'POST', body: fd });
        const res = await r.json();
        if (!res.success) throw new Error(res.error || 'Erro ao enviar WhatsApp');

        Swal.fire({ icon: 'success', title: 'Enviado no WhatsApp!', text: res.message });
        loadAudits();
    } catch (e) {
        Swal.fire({ icon: 'error', title: 'Falha no Gateway WhatsApp', text: e.message });
    } finally {
        btn.disabled = false;
        btn.innerHTML = orig;
    }
}

async function dispatchEmailApi() {
    if (!currentAudit) return;
    const btn = document.getElementById('btn-send-email-api');
    const email = document.getElementById('send-email-to').value.trim();
    const subject = document.getElementById('send-email-subject').value.trim();
    const intro = document.getElementById('send-email-intro').value.trim();

    if (!email) {
        Swal.fire({ icon: 'warning', title: 'Informe o E-mail', text: 'Preencha o endereço de e-mail do destinatário.' });
        return;
    }

    btn.disabled = true;
    const orig = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Enviando E-mail...';

    try {
        const fd = new FormData();
        fd.append('audit_id', currentAudit.id);
        fd.append('email', email);
        fd.append('subject', subject);
        fd.append('intro', intro);

        const r = await fetch('api_site_auditor.php?action=send_email', { method: 'POST', body: fd });
        const res = await r.json();
        if (!res.success) throw new Error(res.error || 'Erro ao enviar e-mail');

        Swal.fire({ icon: 'success', title: 'E-mail Enviado!', text: res.message });
        loadAudits();
    } catch (e) {
        Swal.fire({ icon: 'error', title: 'Erro no envio de E-mail', text: e.message });
    } finally {
        btn.disabled = false;
        btn.innerHTML = orig;
    }
}

async function deleteAudit(id) {
    const ok = await Swal.fire({
        icon: 'warning',
        title: 'Excluir auditoria?',
        text: 'O link público deste diagnóstico deixará de funcionar.',
        showCancelButton: true,
        confirmButtonText: 'Sim, excluir',
        cancelButtonText: 'Cancelar',
        confirmButtonColor: '#e11d48'
    });
    if (!ok.isConfirmed) return;

    const fd = new FormData();
    fd.append('id', id);
    await fetch('api_site_auditor.php?action=delete', { method: 'POST', body: fd });
    loadAudits();
}
</script>

<?php include __DIR__ . '/partials/admin_layout_end.php'; ?>
