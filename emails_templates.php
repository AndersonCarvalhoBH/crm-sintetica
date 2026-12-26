<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';

session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (!userHasPermission('emails')) {
    header('Location: admin.php');
    exit;
}

$pageTitle = 'Templates - Central de E-mails';
$activeMenu = 'emails-templates';
include __DIR__ . '/partials/admin_layout_start.php';
?>

<style>
/* ====== CATEGORY SECTION & BANNER STYLES ====== */
.cat-section { margin-bottom: 24px; }
.cat-header {
    display: flex; align-items: center; gap: 10px;
    padding: 12px 20px; border-radius: 12px;
    margin-bottom: 14px; cursor: pointer; user-select: none;
    font-weight: 700; font-size: 13px; letter-spacing: .5px; text-transform: uppercase;
    transition: opacity .15s, transform .1s;
    box-shadow: 0 2px 8px rgba(0,0,0,.06);
}
.cat-header:hover { opacity: .92; transform: translateY(-1px); }
.cat-header .cat-count-badge {
    margin-left: auto; background: rgba(255,255,255,.3);
    border-radius: 999px; padding: 2px 10px; font-size: 11px; font-weight: 600;
}

/* Color themes identical to automations */
.cat-indigo  { background: linear-gradient(135deg,#6366f1,#8b5cf6); color:#fff; }
.cat-emerald { background: linear-gradient(135deg,#059669,#10b981); color:#fff; }
.cat-blue    { background: linear-gradient(135deg,#2563eb,#3b82f6); color:#fff; }
.cat-violet  { background: linear-gradient(135deg,#7c3aed,#a78bfa); color:#fff; }
.cat-orange  { background: linear-gradient(135deg,#d97706,#f59e0b); color:#fff; }
.cat-rose    { background: linear-gradient(135deg,#e11d48,#f43f5e); color:#fff; }
.cat-cyan    { background: linear-gradient(135deg,#0284c7,#0ea5e9); color:#fff; }
.cat-gray    { background: linear-gradient(135deg,#4b5563,#6b7280); color:#fff; }
</style>

<!-- Header -->
<header class="bg-white border-b border-gray-200 px-8 py-4">
    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Modelos de E-mail</h1>
            <p class="text-sm text-gray-500 mt-1">Gerencie layouts e templates de comunicação</p>
        </div>
        <div class="flex gap-2">
             <button onclick="switchTab('templates')" id="btn-templates" class="px-4 py-2 bg-blue-100 text-blue-700 rounded-lg text-sm font-medium hover:bg-blue-200 transition">
                Meus Templates
            </button>
            <button onclick="switchTab('layout')" id="btn-layout" class="px-4 py-2 text-gray-600 hover:bg-gray-100 rounded-lg text-sm font-medium transition">
                Configurar Layout
            </button>
        </div>
    </div>
</header>

<!-- Navegação -->
<div class="bg-white border-b border-gray-200 px-4 md:px-8 py-2.5 overflow-x-auto whitespace-nowrap tabs-scrollable">
    <div class="flex items-center gap-2">
        <a href="emails.php" class="px-3.5 py-2 rounded-xl text-xs md:text-sm font-medium text-gray-700 hover:bg-gray-100 transition-all shrink-0 whitespace-nowrap inline-flex items-center gap-1.5">
            <i class="fas fa-chart-pie"></i>
            <span>Visão Geral</span>
        </a>
        <a href="emails_queue.php" class="px-3.5 py-2 rounded-xl text-xs md:text-sm font-medium text-gray-700 hover:bg-gray-100 transition-all shrink-0 whitespace-nowrap inline-flex items-center gap-1.5">
            <i class="fas fa-list-ol"></i>
            <span>Fila de Envio</span>
        </a>
        <a href="emails_notifications.php" class="px-3.5 py-2 rounded-xl text-xs md:text-sm font-medium text-gray-700 hover:bg-gray-100 transition-all shrink-0 whitespace-nowrap inline-flex items-center gap-1.5">
            <i class="fas fa-bell"></i>
            <span>Notificações</span>
        </a>
        <a href="emails_templates.php" class="px-3.5 py-2 rounded-xl text-xs md:text-sm font-semibold bg-blue-600 text-white shadow-sm shrink-0 whitespace-nowrap inline-flex items-center gap-1.5">
            <i class="fas fa-layer-group"></i>
            <span>Templates</span>
        </a>
        <a href="emails_automations.php" class="px-3.5 py-2 rounded-xl text-xs md:text-sm font-medium text-gray-700 hover:bg-gray-100 transition-all shrink-0 whitespace-nowrap inline-flex items-center gap-1.5">
            <i class="fas fa-bolt"></i>
            <span>Automações</span>
        </a>
        <a href="emails_settings.php" class="px-3.5 py-2 rounded-xl text-xs md:text-sm font-medium text-gray-700 hover:bg-gray-100 transition-all shrink-0 whitespace-nowrap inline-flex items-center gap-1.5">
            <i class="fas fa-cog"></i>
            <span>Configurações</span>
        </a>
    </div>
</div>

<!-- Conteúdo -->
<div class="p-8">
    
    <!-- Tab Templates -->
    <div id="tab-templates" class="space-y-6">
        <div class="flex flex-col md:flex-row justify-between items-stretch md:items-center gap-4 bg-white p-4 rounded-xl border border-gray-200 shadow-sm">
            <div class="flex flex-wrap items-center gap-3 flex-1">
                <div class="relative w-full max-w-xs">
                    <i class="fas fa-search absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400"></i>
                    <input type="text" id="emailTemplateSearch" onkeyup="filterEmailTemplates()" placeholder="Buscar template..." class="pl-10 pr-4 py-2 border border-gray-300 rounded-lg text-sm w-full focus:ring-2 focus:ring-blue-500">
                </div>
                <div class="inline-flex rounded-lg border border-gray-200 p-1 bg-gray-50">
                    <button type="button" onclick="setChannelFilter('all')" id="ch-filter-all" class="px-3 py-1.5 rounded-md text-xs font-semibold bg-white text-gray-900 shadow-sm transition">
                        Todos <span id="cnt-all" class="ml-1 text-[11px] text-gray-500"></span>
                    </button>
                    <button type="button" onclick="setChannelFilter('email')" id="ch-filter-email" class="px-3 py-1.5 rounded-md text-xs font-semibold text-gray-600 hover:text-gray-900 transition inline-flex items-center gap-1.5">
                        <i class="fas fa-envelope text-blue-600"></i> E-mail <span id="cnt-email" class="text-[11px] text-gray-500"></span>
                    </button>
                    <button type="button" onclick="setChannelFilter('whatsapp')" id="ch-filter-whatsapp" class="px-3 py-1.5 rounded-md text-xs font-semibold text-gray-600 hover:text-gray-900 transition inline-flex items-center gap-1.5">
                        <i class="fab fa-whatsapp text-emerald-600 text-sm"></i> WhatsApp <span id="cnt-whatsapp" class="text-[11px] text-gray-500"></span>
                    </button>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <button onclick="openEditorModal(null, 'whatsapp')" class="px-4 py-2 bg-emerald-600 text-white rounded-lg hover:bg-emerald-700 font-medium text-sm shadow-sm transition inline-flex items-center">
                    <i class="fab fa-whatsapp mr-2 text-base"></i>Novo WhatsApp
                </button>
                <button onclick="openEditorModal(null, 'email')" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 font-medium text-sm shadow-sm transition inline-flex items-center">
                    <i class="fas fa-plus mr-2"></i>Novo E-mail
                </button>
            </div>
        </div>

        <div id="emailTemplatesList" class="min-h-[200px]">
            <div class="text-center py-12 text-gray-500">
                <i class="fas fa-spinner fa-spin text-2xl mb-2"></i>
                <p>Carregando templates...</p>
            </div>
        </div>
    </div>

    <!-- Tab Layout -->
    <div id="tab-layout" class="hidden space-y-6">
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm">
            <div class="flex justify-between items-center mb-6">
                <div>
                        <h3 class="text-lg font-bold text-gray-900">Layout Padrão (Header/Footer)</h3>
                        <p class="text-sm text-gray-500">Configure o cabeçalho e rodapé que envolvem todos os e-mails HTML.</p>
                </div>
                <button onclick="saveEmailLayout()" class="px-4 py-2 bg-green-600 text-white rounded-lg hover:bg-green-700 font-medium text-sm shadow-sm transition">
                    <i class="fas fa-save mr-2"></i>Salvar Layout
                </button>
            </div>
            
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div class="space-y-2">
                    <label class="block text-sm font-semibold text-gray-700">Cabeçalho (HTML)</label>
                    <p class="text-xs text-gray-500 mb-2">Use <code>{{logo_url}}</code> para inserir o logo da empresa.</p>
                    <textarea id="layoutHeaderHtml" class="w-full h-80 p-4 border border-gray-300 rounded-lg font-mono text-xs bg-gray-50 focus:bg-white focus:ring-2 focus:ring-blue-500 transition resize-none"></textarea>
                </div>
                
                <div class="space-y-2">
                    <label class="block text-sm font-semibold text-gray-700">Rodapé (HTML)</label>
                    <p class="text-xs text-gray-500 mb-2">HTML do rodapé.</p>
                    <textarea id="layoutFooterHtml" class="w-full h-80 p-4 border border-gray-300 rounded-lg font-mono text-xs bg-gray-50 focus:bg-white focus:ring-2 focus:ring-blue-500 transition resize-none"></textarea>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal Preview Template -->
<div id="commsModalPreviewTemplate" class="fixed inset-0 bg-black bg-opacity-75 hidden z-50 flex items-center justify-center">
    <div class="bg-white rounded-xl shadow-2xl w-full max-w-4xl mx-4 overflow-hidden h-[80vh] flex flex-col">
        <div class="border-b border-gray-100 px-6 py-4 flex items-center justify-between bg-gray-50">
            <h3 class="font-bold text-gray-900 text-lg">Visualizar Template</h3>
            <button onclick="document.getElementById('commsModalPreviewTemplate').classList.add('hidden')" class="text-gray-400 hover:text-gray-600 focus:outline-none">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="flex-1 bg-gray-100 p-4 relative">
             <iframe id="commsPreviewFrame" class="w-full h-full bg-white rounded shadow border-none"></iframe>
             <div id="commsPreviewLoading" class="absolute inset-0 flex items-center justify-center bg-gray-100 bg-opacity-80">
                 <i class="fas fa-spinner fa-spin text-3xl text-blue-600"></i>
             </div>
        </div>
    </div>
</div>

<!-- Modal Send Email (For Using Template) -->
<div id="commsModalSendEmail" class="fixed inset-0 bg-black bg-opacity-50 hidden z-50 flex items-center justify-center">
    <div class="bg-white rounded-xl shadow-2xl w-full max-w-2xl mx-4 overflow-hidden transform transition-all flex flex-col max-h-[90vh]">
        <div class="border-b border-gray-100 px-6 py-4 flex items-center justify-between bg-gray-50">
            <h3 class="font-bold text-gray-900 text-lg">Usar Template (Envio Avulso)</h3>
            <button onclick="document.getElementById('commsModalSendEmail').classList.add('hidden')" class="text-gray-400 hover:text-gray-600 focus:outline-none"><i class="fas fa-times"></i></button>
        </div>
        <div class="p-6 space-y-4 overflow-y-auto flex-1">
            <div>
                <label class="block text-sm font-medium mb-1">Destinatário</label>
                <input type="text" id="commsEmailTo" class="w-full px-3 py-2 border border-gray-300 rounded-lg" placeholder="email@exemplo.com">
            </div>
            <div>
                <label class="block text-sm font-medium mb-1">Assunto</label>
                <input type="text" id="commsEmailSubject" class="w-full px-3 py-2 border border-gray-300 rounded-lg">
            </div>
            <div>
                <label class="block text-sm font-medium mb-1">Mensagem</label>
                <textarea id="commsEmailBody" class="w-full h-64 p-4 border border-gray-300 rounded-lg font-mono text-sm"></textarea>
            </div>
        </div>
        <div class="bg-gray-50 px-6 py-4 flex justify-end gap-3">
             <button onclick="commsSendEmailSingle()" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 text-sm font-medium"><i class="fas fa-paper-plane mr-2"></i>Enviar</button>
        </div>
    </div>
</div>

<!-- Modal Editor de Template (Novo/Editar) -->
<div id="modalEditorTemplate" class="fixed inset-0 bg-black bg-opacity-50 hidden z-50 flex items-center justify-center">
    <div class="bg-white rounded-xl shadow-2xl w-full max-w-5xl mx-4 overflow-hidden transform transition-all flex flex-col h-[90vh]">
        <div class="border-b border-gray-100 px-6 py-4 flex items-center justify-between bg-gray-50">
            <h3 class="font-bold text-gray-900 text-lg" id="editorTitle">Editar Template</h3>
            <button onclick="document.getElementById('modalEditorTemplate').classList.add('hidden')" class="text-gray-400 hover:text-gray-600 focus:outline-none"><i class="fas fa-times"></i></button>
        </div>
        <div class="flex flex-1 overflow-hidden">
            <!-- Form -->
            <div class="w-2/3 p-6 space-y-4 overflow-y-auto border-r border-gray-100">
                <input type="hidden" id="editTplId">
                <div class="grid grid-cols-3 gap-4">
                    <div>
                        <label class="block text-sm font-medium mb-1">Canal de Envio</label>
                        <select id="editTplChannel" onchange="onEditorChannelChange()" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 font-semibold">
                            <option value="email">📧 E-mail (HTML)</option>
                            <option value="whatsapp">💬 WhatsApp (Texto)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium mb-1">Nome do Template</label>
                        <input type="text" id="editTplName" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium mb-1">Categoria</label>
                        <select id="editTplCategory" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                            <option value="auth">Autenticação</option>
                            <option value="financeiro">Financeiro</option>
                            <option value="hosting">Hospedagem</option>
                            <option value="projeto">Projeto</option>
                            <option value="tarefas">Tarefas</option>
                            <option value="tickets">Tickets / Suporte</option>
                            <option value="marketing">Comercial / Leads</option>
                            <option value="geral">Geral</option>
                        </select>
                    </div>
                </div>
                <div id="editSubjectWrapper">
                    <label class="block text-sm font-medium mb-1" id="editTplSubjectLabel">Assunto do E-mail</label>
                    <input type="text" id="editTplSubject" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500" placeholder="Ex: Sua Fatura #{{fatura.id}} está disponível">
                </div>
                <div id="editHtmlWrapper" class="flex-1 flex flex-col">
                    <label class="block text-sm font-medium mb-1">Conteúdo HTML</label>
                    <textarea id="editTplContent" class="w-full flex-1 p-4 border border-gray-300 rounded-lg font-mono text-sm focus:ring-2 focus:ring-blue-500 min-h-[300px]"></textarea>
                </div>
                <div id="editWhatsappWrapper" class="hidden flex-1 flex flex-col">
                    <div class="flex items-center justify-between mb-1">
                        <label class="block text-sm font-semibold text-emerald-800"><i class="fab fa-whatsapp text-emerald-600 mr-1"></i>Mensagem de WhatsApp</label>
                        <span class="text-xs text-gray-500">Use <code>*negrito*</code>, <code>_itálico_</code>, emojis e variáveis</span>
                    </div>
                    <textarea id="editTplWhatsappText" class="w-full flex-1 p-4 border border-emerald-300 bg-emerald-50/20 rounded-lg font-sans text-sm focus:ring-2 focus:ring-emerald-500 min-h-[300px]" placeholder="Olá, *{{cliente.nome}}*! 👋&#10;&#10;Sua fatura #{{fatura.id}} no valor de *{{fatura.valor}}* vence em *{{fatura.vencimento}}*.&#10;&#10;{{{fatura.nfse_texto_whatsapp}}}&#10;🔗 *Link para pagamento:*&#10;{{fatura.link}}"></textarea>
                </div>
            </div>
            
            <!-- Variáveis (Sidebar) -->
            <div class="w-1/3 bg-gray-50 p-6 overflow-y-auto">
                <h4 class="font-bold text-gray-700 mb-3 text-sm uppercase">Variáveis Disponíveis</h4>
                <p class="text-xs text-gray-500 mb-4">Clique para copiar.</p>
                
                <div class="space-y-4">
                    <div>
                        <h5 class="font-semibold text-xs text-gray-600 mb-2">Cliente</h5>
                        <div class="grid grid-cols-1 gap-1">
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{cliente.nome}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{cliente.email}}</code>
                        </div>
                    </div>
                    <div>
                        <h5 class="font-semibold text-xs text-gray-600 mb-2">Fatura (Financeiro)</h5>
                        <div class="grid grid-cols-1 gap-1">
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{fatura.id}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{fatura.valor}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{fatura.vencimento}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{fatura.descricao}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{fatura.link}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{fatura.nfse_numero}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{fatura.nfse_link}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{{fatura.nfse_bloco_html}}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-emerald-50 text-emerald-700" onclick="copyVar(this)">{{{fatura.nfse_texto_whatsapp}}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{fatura.dias_restantes}}</code>
                        </div>
                    </div>
                    <div>
                        <h5 class="font-semibold text-xs text-gray-600 mb-2">Projeto</h5>
                        <div class="grid grid-cols-1 gap-1">
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{projeto.nome}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{projeto.status}}</code>
                        </div>
                    </div>
                    <div>
                        <h5 class="font-semibold text-xs text-gray-600 mb-2">Ticket / Suporte</h5>
                        <div class="grid grid-cols-1 gap-1">
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{ticket.id}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{ticket.assunto}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{ticket.status}}</code>
                        </div>
                    </div>
                    <div>
                        <h5 class="font-semibold text-xs text-gray-600 mb-2">Geral / Empresa</h5>
                        <div class="grid grid-cols-1 gap-1">
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{company_name}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{logo_url}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{company_email}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{data_atual}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{ano_atual}}</code>
                            <code class="text-xs bg-white border border-gray-200 px-2 py-1 rounded cursor-pointer hover:bg-blue-50" onclick="copyVar(this)">{{site_url}}</code>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="bg-gray-50 px-6 py-4 flex justify-end gap-3 border-t border-gray-200">
             <button onclick="document.getElementById('modalEditorTemplate').classList.add('hidden')" class="px-4 py-2 text-gray-700 hover:bg-gray-200 rounded-lg text-sm font-medium">Cancelar</button>
             <button onclick="saveTemplate()" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 text-sm font-medium transition shadow-sm"><i class="fas fa-save mr-2"></i>Salvar Template</button>
        </div>
    </div>
</div>

<script>
    function switchTab(tab) {
        document.getElementById('tab-templates').classList.add('hidden');
        document.getElementById('tab-layout').classList.add('hidden');
        document.getElementById('btn-templates').classList.remove('bg-blue-100', 'text-blue-700');
        document.getElementById('btn-layout').classList.remove('bg-blue-100', 'text-blue-700');
        document.getElementById('btn-templates').classList.add('text-gray-600');
        document.getElementById('btn-layout').classList.add('text-gray-600');
        
        document.getElementById('tab-' + tab).classList.remove('hidden');
        document.getElementById('btn-' + tab).classList.add('bg-blue-100', 'text-blue-700');
        document.getElementById('btn-' + tab).classList.remove('text-gray-600');
        
        if(tab === 'layout') loadEmailLayout();
    }

    let currentChannelFilter = 'all';

    function setChannelFilter(ch) {
        currentChannelFilter = ch;
        ['all', 'email', 'whatsapp'].forEach(k => {
            const btn = document.getElementById('ch-filter-' + k);
            if (!btn) return;
            if (k === ch) {
                btn.className = 'px-3 py-1.5 rounded-md text-xs font-semibold bg-white text-gray-900 shadow-sm transition inline-flex items-center gap-1.5';
            } else {
                btn.className = 'px-3 py-1.5 rounded-md text-xs font-semibold text-gray-600 hover:text-gray-900 transition inline-flex items-center gap-1.5';
            }
        });
        filterEmailTemplates();
    }

    function updateChannelCounts() {
        const total = allTemplatesCache.length;
        const wpp = allTemplatesCache.filter(t => (t.channel || 'email') === 'whatsapp').length;
        const eml = total - wpp;
        const elAll = document.getElementById('cnt-all');
        const elEml = document.getElementById('cnt-email');
        const elWpp = document.getElementById('cnt-whatsapp');
        if (elAll) elAll.textContent = `(${total})`;
        if (elEml) elEml.textContent = `(${eml})`;
        if (elWpp) elWpp.textContent = `(${wpp})`;
    }

    function loadEmailTemplates() {
        const container = document.getElementById('emailTemplatesList');
        fetch('api_comms.php?action=list_templates')
            .then(r => r.json())
            .then(data => {
                if(data.success) {
                    allTemplatesCache = data.templates || [];
                    updateChannelCounts();
                    filterEmailTemplates();
                } else {
                    container.innerHTML = '<p class="text-red-500 text-center py-8">' + data.message + '</p>';
                }
            })
            .catch(e => {
                container.innerHTML = '<p class="text-red-500 text-center py-8">Erro ao carregar templates</p>';
            });
    }

    const CATEGORY_META = {
        'auth':       { label: 'Autenticação',       icon: 'fa-shield-alt',  color: 'indigo' },
        'financeiro': { label: 'Financeiro',         icon: 'fa-dollar-sign', color: 'emerald' },
        'financial':  { label: 'Financeiro',         icon: 'fa-dollar-sign', color: 'emerald' },
        'hosting':    { label: 'Hospedagem',         icon: 'fa-server',      color: 'orange' },
        'projeto':    { label: 'Projetos',           icon: 'fa-folder',      color: 'violet' },
        'projects':   { label: 'Projetos',           icon: 'fa-folder',      color: 'violet' },
        'tarefas':    { label: 'Tarefas',            icon: 'fa-tasks',       color: 'cyan' },
        'tasks':      { label: 'Tarefas',            icon: 'fa-tasks',       color: 'cyan' },
        'tickets':    { label: 'Suporte',            icon: 'fa-ticket-alt',  color: 'blue' },
        'suporte':    { label: 'Suporte',            icon: 'fa-ticket-alt',  color: 'blue' },
        'marketing':  { label: 'Comercial / Leads',  icon: 'fa-bullhorn',    color: 'rose' },
        'geral':      { label: 'Geral / Outros',     icon: 'fa-layer-group', color: 'gray' },
        'system':     { label: 'Sistema',            icon: 'fa-cog',         color: 'gray' }
    };

    const CATEGORY_ORDER = ['auth', 'financeiro', 'hosting', 'projeto', 'tarefas', 'tickets', 'marketing', 'geral'];

    function renderTemplates(templates) {
        const container = document.getElementById('emailTemplatesList');
        if(!templates.length) {
            container.innerHTML = '<p class="text-center text-gray-500 py-8">Nenhum template encontrado.</p>';
            return;
        }

        // Agrupar templates por categoria
        const groups = {};
        templates.forEach(tpl => {
            let cat = (tpl.category || 'geral').toLowerCase().trim();
            if (cat === 'financial') cat = 'financeiro';
            if (cat === 'projects') cat = 'projeto';
            if (cat === 'tasks') cat = 'tarefas';
            if (cat === 'suporte') cat = 'tickets';
            if (!groups[cat]) groups[cat] = [];
            groups[cat].push(tpl);
        });

        // Ordenar as categorias conforme padrão de automações
        const sortedCategories = [];
        CATEGORY_ORDER.forEach(c => {
            if (groups[c] && groups[c].length > 0) {
                sortedCategories.push(c);
            }
        });
        Object.keys(groups).forEach(c => {
            if (!sortedCategories.includes(c) && groups[c].length > 0) {
                sortedCategories.push(c);
            }
        });

        let html = '';
        sortedCategories.forEach(catKey => {
            const list = groups[catKey];
            const meta = CATEGORY_META[catKey] || { label: catKey.toUpperCase(), icon: 'fa-folder', color: 'gray' };
            const total = list.length;
            const wppCount = list.filter(t => (t.channel || 'email') === 'whatsapp').length;
            const emlCount = total - wppCount;
            const catId = 'cat-tpl-' + catKey.replace(/\W/g, '');

            let breakdown = '';
            if (wppCount > 0 && emlCount > 0) {
                breakdown = ` · ${emlCount} e-mail · ${wppCount} wpp`;
            } else if (wppCount > 0) {
                breakdown = ` · ${wppCount} whatsapp`;
            } else {
                breakdown = ` · ${emlCount} e-mail`;
            }

            html += `
            <div class="cat-section">
                <div class="cat-header cat-${meta.color}" onclick="toggleTemplateCategory('${catId}')">
                    <i class="fas ${meta.icon}"></i>
                    <span>${meta.label}</span>
                    <span class="cat-count-badge">${total} template${total > 1 ? 's' : ''}${breakdown}</span>
                    <i class="fas fa-chevron-down" style="margin-left:8px;opacity:.75;transition:transform .2s" id="chv-${catId}"></i>
                </div>
                <div id="${catId}" class="transition-all duration-200">
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 mb-4">
            `;

            list.forEach(tpl => {
                const isWpp = (tpl.channel || 'email') === 'whatsapp';
                const chBadge = isWpp
                    ? '<span class="inline-flex items-center gap-1 text-[10px] px-2 py-0.5 rounded-full bg-emerald-50 border border-emerald-200 font-bold text-emerald-700 uppercase tracking-wide"><i class="fab fa-whatsapp text-xs"></i> WhatsApp</span>'
                    : '<span class="inline-flex items-center gap-1 text-[10px] px-2 py-0.5 rounded-full bg-blue-50 border border-blue-200 font-bold text-blue-700 uppercase tracking-wide"><i class="fas fa-envelope text-[10px]"></i> E-mail</span>';
                const cardBorder = isWpp ? 'border-emerald-200 hover:border-emerald-400' : 'border-gray-200 hover:border-blue-300';
                const subLabel = isWpp
                    ? ('Resumo: ' + (tpl.subject || tpl.whatsapp_text || '').replace(/\s+/g, ' ').substring(0, 70))
                    : ('Assunto: ' + (tpl.subject || ''));

                html += `
                        <div class="bg-white border ${cardBorder} p-4 rounded-xl shadow-sm hover:shadow-md transition flex flex-col justify-between">
                            <div>
                                <div class="flex justify-between items-start gap-2 mb-2">
                                    <h4 class="font-bold text-gray-900 truncate text-sm" title="${tpl.name}">${tpl.name}</h4>
                                    <div class="flex items-center gap-1 shrink-0">
                                        ${chBadge}
                                    </div>
                                </div>
                                <p class="text-xs text-gray-500 mb-3 truncate">${subLabel}</p>
                            </div>
                            <div class="flex justify-end gap-2 border-t pt-2 border-gray-100">
                                 <button onclick="commsPreviewTemplate(${tpl.id})" class="text-gray-600 text-sm hover:text-gray-900 px-2 py-1 rounded hover:bg-gray-100" title="Visualizar"><i class="fas fa-eye"></i></button>
                                 <button onclick="openEditorModal(${tpl.id})" class="text-blue-600 text-sm hover:text-blue-800 px-2 py-1 rounded hover:bg-blue-50" title="Editar Template"><i class="fas fa-edit"></i> Editar</button>
                                 ${!isWpp ? `<button onclick="commsUseTemplate(${tpl.id})" class="text-green-600 text-sm hover:text-green-800 px-2 py-1 rounded hover:bg-green-50" title="Usar (Enviar agora)"><i class="fas fa-paper-plane"></i></button>` : ''}
                                 <button onclick="deleteEmailTemplate(${tpl.id})" class="text-red-600 text-sm hover:text-red-800 px-2 py-1 rounded hover:bg-red-50" title="Excluir"><i class="fas fa-trash"></i></button>
                            </div>
                        </div>
                `;
            });

            html += `
                    </div>
                </div>
            </div>`;
        });

        container.innerHTML = html;
    }

    function toggleTemplateCategory(catId) {
        const el = document.getElementById(catId);
        const chv = document.getElementById('chv-' + catId);
        if (!el) return;
        const isHidden = el.classList.contains('hidden');
        if (isHidden) {
            el.classList.remove('hidden');
            if (chv) chv.style.transform = 'rotate(0deg)';
        } else {
            el.classList.add('hidden');
            if (chv) chv.style.transform = 'rotate(-90deg)';
        }
    }

    function commsPreviewTemplate(id) {
        document.getElementById('commsModalPreviewTemplate').classList.remove('hidden');
        document.getElementById('commsPreviewLoading').classList.remove('hidden');
        
        fetch('api_comms.php?action=get_template&id=' + id)
        .then(r => r.json())
        .then(tplData => {
            // Usa preview_html gerado pelo backend (shortcodes ja substituidos + layout aplicado)
            const html = tplData.template?.preview_html || tplData.template?.body_html || tplData.template?.content || '<p>Sem conteúdo</p>';
            document.getElementById('commsPreviewFrame').srcdoc = html;
            document.getElementById('commsPreviewLoading').classList.add('hidden');
        })
        .catch(() => {
            document.getElementById('commsPreviewLoading').classList.add('hidden');
        });
    }

    // Filtra templates pelo campo de busca e canal
    let allTemplatesCache = [];
    function filterEmailTemplates() {
        const q = (document.getElementById('emailTemplateSearch')?.value || '').toLowerCase();
        const filtered = allTemplatesCache.filter(t => {
            const ch = (t.channel || 'email').toLowerCase();
            if (currentChannelFilter !== 'all' && ch !== currentChannelFilter) return false;
            return (
                (t.name || '').toLowerCase().includes(q) ||
                (t.subject || '').toLowerCase().includes(q) ||
                (t.category || '').toLowerCase().includes(q) ||
                (t.whatsapp_text || '').toLowerCase().includes(q)
            );
        });
        renderTemplates(filtered);
    }

    function onEditorChannelChange() {
        const ch = document.getElementById('editTplChannel').value;
        const isWpp = ch === 'whatsapp';
        document.getElementById('editHtmlWrapper').classList.toggle('hidden', isWpp);
        document.getElementById('editWhatsappWrapper').classList.toggle('hidden', !isWpp);
        document.getElementById('editTplSubjectLabel').innerText = isWpp ? 'Título / Identificação Rápida (opcional)' : 'Assunto do E-mail';
    }

    function commsUseTemplate(templateId) {
        document.getElementById('commsModalSendEmail').classList.remove('hidden');
        fetch('api_comms.php?action=get_template&id=' + templateId)
            .then(r=>r.json())
            .then(d => {
                if(d.success && d.template) {
                    document.getElementById('commsEmailSubject').value = d.template.subject;
                    document.getElementById('commsEmailBody').value = d.template.content;
                }
            });
    }
    
    // Editor Logic
    function openEditorModal(id = null, defaultChannel = 'email') {
        document.getElementById('modalEditorTemplate').classList.remove('hidden');
        if (id) {
            document.getElementById('editorTitle').innerText = 'Editar Template';
            fetch('api_comms.php?action=get_template&id=' + id).then(r=>r.json()).then(d => {
                if(d.success && d.template) {
                    const t = d.template;
                    document.getElementById('editTplId').value = t.id;
                    document.getElementById('editTplChannel').value = t.channel || 'email';
                    document.getElementById('editTplName').value = t.name;
                    document.getElementById('editTplCategory').value = t.category;
                    document.getElementById('editTplSubject').value = t.subject;
                    document.getElementById('editTplContent').value = t.content;
                    document.getElementById('editTplWhatsappText').value = t.whatsapp_text || '';
                    onEditorChannelChange();
                }
            });
        } else {
            document.getElementById('editorTitle').innerText = defaultChannel === 'whatsapp' ? 'Novo Template de WhatsApp' : 'Novo Template de E-mail';
            document.getElementById('editTplId').value = '';
            document.getElementById('editTplChannel').value = defaultChannel;
            document.getElementById('editTplName').value = defaultChannel === 'whatsapp' ? 'WhatsApp: ' : '';
            document.getElementById('editTplCategory').value = 'financeiro';
            document.getElementById('editTplSubject').value = '';
            document.getElementById('editTplContent').value = '';
            document.getElementById('editTplWhatsappText').value = '';
            onEditorChannelChange();
        }
    }
    
    function saveTemplate() {
         const ch = document.getElementById('editTplChannel').value;
         const data = {
             id: document.getElementById('editTplId').value,
             channel: ch,
             name: document.getElementById('editTplName').value,
             category: document.getElementById('editTplCategory').value,
             subject: document.getElementById('editTplSubject').value,
             content: document.getElementById('editTplContent').value,
             whatsapp_text: document.getElementById('editTplWhatsappText').value,
             status: 'published'
         };
         
         if(!data.name || (ch === 'email' && !data.subject) || (ch === 'whatsapp' && !data.whatsapp_text)) {
             Swal.fire('Erro', ch === 'whatsapp' ? 'Nome e Mensagem de WhatsApp são obrigatórios' : 'Nome e Assunto são obrigatórios', 'warning');
             return;
         }

         fetch('api_comms.php?action=save_template', { method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(data) })
         .then(r=>r.json()).then(res => {
             if(res.success) {
                 Swal.fire('Sucesso', 'Template salvo!', 'success');
                 document.getElementById('modalEditorTemplate').classList.add('hidden');
                 loadEmailTemplates();
             } else {
                 Swal.fire('Erro', res.message, 'error');
             }
         });
    }

    function copyVar(el) {
        const text = el.innerText;
        navigator.clipboard.writeText(text).then(() => {
            const originalColor = el.style.borderColor;
            el.style.borderColor = '#10b981'; // green
            el.style.backgroundColor = '#ecfdf5';
            setTimeout(() => {
                el.style.borderColor = originalColor;
                el.style.backgroundColor = 'white';
            }, 500);
        });
    }

    function commsSendEmailSingle() {
        const data = {
            to: document.getElementById('commsEmailTo').value,
            subject: document.getElementById('commsEmailSubject').value,
            html: document.getElementById('commsEmailBody').value
        };
        fetch('api_comms.php?action=send_email_single', { method: 'POST', body: JSON.stringify(data) })
        .then(r=>r.json()).then(res => {
            if(res.success) {
                Swal.fire('Sucesso', 'E-mail enviado!', 'success');
                document.getElementById('commsModalSendEmail').classList.add('hidden');
            } else {
                Swal.fire('Erro', res.message, 'error');
            }
        });
    }

    function deleteEmailTemplate(id) { 
        if(confirm('Excluir template?')) {
            fetch('api_comms.php?action=delete_template', { method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({ id }) })
                .then(r => r.json()).then(d => { if (d.success) loadEmailTemplates(); });
        }
    }
    
    // Layout Logic
    function loadEmailLayout() {
        fetch('api_comms.php?action=get_layout')
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    document.getElementById('layoutHeaderHtml').value = data.layouts.header || '';
                    document.getElementById('layoutFooterHtml').value = data.layouts.footer || '';
                }
            });
    }
    
    function saveEmailLayout() {
        const layout = {
            header: document.getElementById('layoutHeaderHtml').value,
            footer: document.getElementById('layoutFooterHtml').value
        };
        fetch('api_comms.php?action=save_layout', {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(layout)})
        .then(r => r.json())
        .then(data => {
            if(data.success) Swal.fire('Sucesso', 'Layout salvo!', 'success');
            else Swal.fire('Erro', 'Falha ao salvar', 'error');
        });
    }

    document.addEventListener('DOMContentLoaded', loadEmailTemplates);
</script>

<?php include __DIR__ . '/partials/admin_layout_end.php'; ?>
