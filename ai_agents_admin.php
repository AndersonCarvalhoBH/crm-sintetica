<?php
/**
 * ai_agents_admin.php - Central de Agentes de IA da 3 Pixel Design
 */

header('Content-Type: text/html; charset=UTF-8');
session_start();

if (!isset($_SESSION['user_id']) || empty($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/AgentEngine.php';
require_once __DIR__ . '/classes/WhatsAppService.php';

$pdo = Database::getInstance()->getConnection();
$engine = AgentEngine::getInstance($pdo);
$wa = WhatsAppService::getInstance($pdo);

$pageTitle = "Central de Agentes IA - SINTETICA CRM";
$activeMenu = 'ai_agents';
$userName = $_SESSION['user_name'] ?? 'Admin';

include __DIR__ . '/partials/admin_layout_start.php';
?>

<div class="p-4 sm:p-6 lg:p-8 max-w-7xl mx-auto space-y-6">

    <!-- Top Header -->
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
        <div>
            <div class="flex items-center gap-3">
                <div class="w-12 h-12 rounded-xl bg-gradient-to-tr from-blue-600 to-indigo-600 flex items-center justify-center text-white text-2xl shadow-md shadow-blue-500/20">
                    <i class="fas fa-robot"></i>
                </div>
                <div>
                    <h1 class="text-2xl font-bold text-gray-900 flex items-center gap-2">
                        Central de Agentes de IA
                        <span class="text-xs bg-blue-100 text-blue-700 font-semibold px-2.5 py-0.5 rounded-full uppercase tracking-wider">Agentic Engine 1.0</span>
                    </h1>
                    <p class="text-sm text-gray-500">Copilotos autônomos para vendas, projetos, financeiro e suporte com Human-in-the-Loop</p>
                </div>
            </div>
        </div>
        <div class="flex items-center gap-2.5 flex-wrap">
            <button onclick="refreshAllData()" class="inline-flex items-center px-4 py-2 text-sm font-medium text-gray-700 bg-gray-50 hover:bg-gray-100 rounded-xl border border-gray-200 transition-colors">
                <i class="fas fa-rotate mr-2 text-gray-400"></i> Atualizar
            </button>
            <button onclick="switchTab('tab-keys')" class="inline-flex items-center px-4 py-2 text-sm font-medium text-white bg-blue-600 hover:bg-blue-700 rounded-xl shadow-sm shadow-blue-500/20 transition-colors">
                <i class="fas fa-key mr-2"></i> Chaves de API
            </button>
        </div>
    </div>

    <!-- Metric Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <!-- Card 1: Ações Pendentes -->
        <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm relative overflow-hidden group">
            <div class="flex items-center justify-between">
                <div>
                    <span class="text-xs font-semibold uppercase tracking-wider text-amber-600">Aprovação Necessária</span>
                    <h3 id="stat-pending" class="text-3xl font-extrabold text-gray-900 mt-1">0</h3>
                    <p class="text-xs text-gray-400 mt-0.5">Ações aguardando 1-clique</p>
                </div>
                <div class="w-12 h-12 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center text-xl">
                    <i class="fas fa-bolt"></i>
                </div>
            </div>
            <div class="absolute bottom-0 left-0 right-0 h-1 bg-amber-400"></div>
        </div>

        <!-- Card 2: Agentes Ativos -->
        <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm relative overflow-hidden group">
            <div class="flex items-center justify-between">
                <div>
                    <span class="text-xs font-semibold uppercase tracking-wider text-blue-600">Agentes Especialistas</span>
                    <h3 id="stat-active-agents" class="text-3xl font-extrabold text-gray-900 mt-1">6 / 6</h3>
                    <p class="text-xs text-gray-400 mt-0.5">Motores operacionais</p>
                </div>
                <div class="w-12 h-12 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center text-xl">
                    <i class="fas fa-brain"></i>
                </div>
            </div>
            <div class="absolute bottom-0 left-0 right-0 h-1 bg-blue-500"></div>
        </div>

        <!-- Card 3: Ações Executadas -->
        <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm relative overflow-hidden group">
            <div class="flex items-center justify-between">
                <div>
                    <span class="text-xs font-semibold uppercase tracking-wider text-emerald-600">Ações Executadas</span>
                    <h3 id="stat-executed" class="text-3xl font-extrabold text-gray-900 mt-1">0</h3>
                    <p class="text-xs text-gray-400 mt-0.5">Horas humanas poupadas</p>
                </div>
                <div class="w-12 h-12 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center text-xl">
                    <i class="fas fa-check-double"></i>
                </div>
            </div>
            <div class="absolute bottom-0 left-0 right-0 h-1 bg-emerald-500"></div>
        </div>

        <!-- Card 4: WhatsApp Status -->
        <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm relative overflow-hidden group">
            <div class="flex items-center justify-between">
                <div>
                    <span class="text-xs font-semibold uppercase tracking-wider text-indigo-600">Gateway WhatsApp</span>
                    <h3 id="stat-whatsapp" class="text-lg font-bold text-gray-800 mt-2">Configurando...</h3>
                    <p class="text-xs text-gray-400 mt-0.5" id="stat-whatsapp-sub">Omnichannel ativo</p>
                </div>
                <div class="w-12 h-12 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center text-xl">
                    <i class="fab fa-whatsapp"></i>
                </div>
            </div>
            <div class="absolute bottom-0 left-0 right-0 h-1 bg-indigo-500"></div>
        </div>
    </div>

    <!-- Navigation Tabs -->
    <div class="border-b border-gray-200 bg-white px-4 rounded-2xl shadow-sm">
        <nav class="flex space-x-6 overflow-x-auto py-3">
            <button onclick="switchTab('tab-actions')" id="btn-tab-actions" class="tab-btn pb-2 text-sm font-semibold border-b-2 border-blue-600 text-blue-600 flex items-center gap-2">
                <i class="fas fa-inbox"></i> Central de Ações (Copiloto)
                <span id="badge-tab-pending" class="hidden px-2 py-0.5 text-xs bg-amber-500 text-white rounded-full font-bold">0</span>
            </button>
            <button onclick="switchTab('tab-agents')" id="btn-tab-agents" class="tab-btn pb-2 text-sm font-semibold border-b-2 border-transparent text-gray-500 hover:text-gray-700 flex items-center gap-2">
                <i class="fas fa-users-gear"></i> Agentes Especialistas
            </button>
            <button onclick="switchTab('tab-whatsapp')" id="btn-tab-whatsapp" class="tab-btn pb-2 text-sm font-semibold border-b-2 border-transparent text-gray-500 hover:text-gray-700 flex items-center gap-2">
                <i class="fab fa-whatsapp"></i> Conexão WhatsApp
            </button>
            <button onclick="switchTab('tab-keys')" id="btn-tab-keys" class="tab-btn pb-2 text-sm font-semibold border-b-2 border-transparent text-gray-500 hover:text-gray-700 flex items-center gap-2">
                <i class="fas fa-sliders"></i> Chaves & Modelos IA
            </button>
        </nav>
    </div>

    <!-- TAB 1: CENTRAL DE AÇÕES (FEED DO COPILOTO) -->
    <div id="tab-actions" class="tab-content space-y-4">
        <!-- Filtros de Ações -->
        <div class="flex items-center justify-between flex-wrap gap-3 bg-white p-4 rounded-2xl border border-gray-100">
            <div class="flex items-center gap-2">
                <button onclick="filterActions('pending')" id="btn-filter-pending" class="filter-action-btn px-3 py-1.5 rounded-lg text-xs font-semibold bg-blue-600 text-white shadow-sm">
                    Pendentes de Aprovação
                </button>
                <button onclick="filterActions('executed')" id="btn-filter-executed" class="filter-action-btn px-3 py-1.5 rounded-lg text-xs font-semibold bg-gray-100 text-gray-600 hover:bg-gray-200">
                    Executadas
                </button>
                <button onclick="filterActions('rejected')" id="btn-filter-rejected" class="filter-action-btn px-3 py-1.5 rounded-lg text-xs font-semibold bg-gray-100 text-gray-600 hover:bg-gray-200">
                    Rejeitadas
                </button>
                <button onclick="filterActions('all')" id="btn-filter-all" class="filter-action-btn px-3 py-1.5 rounded-lg text-xs font-semibold bg-gray-100 text-gray-600 hover:bg-gray-200">
                    Todas
                </button>
            </div>
            <div class="text-xs text-gray-500">
                <i class="fas fa-info-circle mr-1 text-blue-500"></i> Clique em <strong>Aprovar</strong> para disparar a ação instantaneamente.
            </div>
        </div>

        <!-- Lista de Ações -->
        <div id="actions-container" class="space-y-3">
            <div class="text-center py-12 bg-white rounded-2xl border border-gray-100">
                <i class="fas fa-circle-notch fa-spin text-3xl text-blue-600"></i>
                <p class="text-sm text-gray-500 mt-2">Carregando ações do copiloto...</p>
            </div>
        </div>
    </div>

    <!-- TAB 2: AGENTES ESPECIALISTAS -->
    <div id="tab-agents" class="tab-content hidden space-y-4">
        <div id="agents-grid" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
            <div class="text-center py-12 col-span-full">
                <i class="fas fa-circle-notch fa-spin text-3xl text-blue-600"></i>
                <p class="text-sm text-gray-500 mt-2">Carregando agentes especialistas...</p>
            </div>
        </div>
    </div>

    <!-- TAB 3: CONEXÃO WHATSAPP -->
    <div id="tab-whatsapp" class="tab-content hidden">
        <div class="bg-white p-6 sm:p-8 rounded-2xl border border-gray-100 shadow-sm max-w-3xl mx-auto space-y-6">
            <div class="flex items-center gap-3 pb-4 border-b border-gray-100">
                <div class="w-10 h-10 rounded-xl bg-emerald-100 text-emerald-600 flex items-center justify-center text-xl">
                    <i class="fab fa-whatsapp"></i>
                </div>
                <div>
                    <h3 class="text-lg font-bold text-gray-900">Configuração do Gateway de WhatsApp</h3>
                    <p class="text-xs text-gray-500">Conecte sua API de WhatsApp para disparos automáticos de cobrança, propostas e alertas</p>
                </div>
            </div>

            <!-- Webhook Banner -->
            <div class="p-4 bg-gradient-to-r from-blue-50 to-indigo-50 border border-blue-200 rounded-2xl space-y-2">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-bold text-blue-900 uppercase tracking-wider flex items-center gap-1.5">
                        <i class="fas fa-link text-blue-600"></i> URL do Webhook do WhatsApp (Atendente com IA)
                    </span>
                    <span class="text-[10px] bg-blue-200 text-blue-800 font-bold px-2 py-0.5 rounded-full">Evolution API & Z-API</span>
                </div>
                <div class="flex items-center gap-2">
                    <input type="text" readonly value="https://painel.3pixeldesign.com.br/webhook_whatsapp.php" id="input_webhook_url" class="flex-1 bg-white px-3.5 py-2 border border-blue-200 rounded-xl text-xs font-mono text-gray-800 select-all shadow-xs">
                    <button type="button" onclick="navigator.clipboard.writeText(document.getElementById('input_webhook_url').value); Swal.fire('Copiado!', 'URL do Webhook copiada para a área de transferência.', 'success')" class="px-4 py-2 text-xs font-bold text-white bg-blue-600 hover:bg-blue-700 rounded-xl shadow-xs transition-colors shrink-0">
                        <i class="fas fa-copy mr-1.5"></i> Copiar URL
                    </button>
                </div>
                <p class="text-[11px] text-blue-700">
                    Cole esta URL no campo <strong>Webhook</strong> da sua instância no Evolution API (evento <code>MESSAGES_UPSERT</code>) ou Z-API para que o Atendente Virtual responda aos clientes e transfira para você quando solicitado.
                </p>
            </div>

            <form id="form-whatsapp" onsubmit="saveWhatsAppConfig(event)" class="space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Gateway Provedor</label>
                        <select name="gateway_provider" id="wa_gateway_provider" class="w-full px-3.5 py-2.5 rounded-xl border border-gray-200 text-sm focus:ring-2 focus:ring-blue-500">
                            <option value="evolution">Evolution API (Recomendado / Open-Source)</option>
                            <option value="zapi">Z-API</option>
                            <option value="custom">Gateway REST Genérico</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Nome da Instância</label>
                        <input type="text" name="instance_name" id="wa_instance_name" placeholder="ex: 3pixel_crm" class="w-full px-3.5 py-2.5 rounded-xl border border-gray-200 text-sm focus:ring-2 focus:ring-blue-500">
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">URL da API (Endpoint Base)</label>
                    <input type="url" name="api_url" id="wa_api_url" placeholder="https://api.seuservidor.com" class="w-full px-3.5 py-2.5 rounded-xl border border-gray-200 text-sm focus:ring-2 focus:ring-blue-500">
                    <p class="text-[11px] text-gray-400 mt-1">Exemplo: https://api.whatsapp.suaempresa.com.br (sem barra no final)</p>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">API Key / Token de Acesso</label>
                    <input type="password" name="api_token" id="wa_api_token" placeholder="Chave de autenticação gerada na API" class="w-full px-3.5 py-2.5 rounded-xl border border-gray-200 text-sm focus:ring-2 focus:ring-blue-500">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Telefone do Gestor para Alertas Matinais</label>
                    <input type="text" name="admin_phone_alerts" id="wa_admin_phone" placeholder="ex: 11999998888 (com DDD)" class="w-full px-3.5 py-2.5 rounded-xl border border-gray-200 text-sm focus:ring-2 focus:ring-blue-500">
                    <p class="text-[11px] text-gray-400 mt-1">Número que receberá os resumos diários de projetos e faturamento às 08:00</p>
                </div>

                <div class="flex items-center gap-2 pt-2">
                    <input type="checkbox" name="is_active" id="wa_is_active" value="1" checked class="w-4 h-4 text-blue-600 rounded">
                    <label for="wa_is_active" class="text-sm text-gray-700 font-medium">Ativar envios via WhatsApp pelo sistema</label>
                </div>

                <div class="flex items-center justify-between pt-4 border-t border-gray-100">
                    <button type="button" onclick="testWhatsAppMessage()" class="px-4 py-2.5 text-sm font-medium text-emerald-700 bg-emerald-50 hover:bg-emerald-100 rounded-xl transition-colors">
                        <i class="fas fa-paper-plane mr-2"></i> Enviar Mensagem de Teste
                    </button>
                    <button type="submit" class="px-6 py-2.5 text-sm font-semibold text-white bg-blue-600 hover:bg-blue-700 rounded-xl shadow-sm shadow-blue-500/20 transition-colors">
                        <i class="fas fa-floppy-disk mr-2"></i> Salvar Conexão
                    </button>
                </div>
            </form>
            <!-- Histórico de Conversas Concierge -->
            <div class="pt-6 border-t border-gray-100 space-y-3">
                <div class="flex items-center justify-between">
                    <h4 class="text-sm font-bold text-gray-900 flex items-center gap-2">
                        <i class="fas fa-comments text-indigo-600"></i> Conversas Ativas do Atendente Virtual
                    </h4>
                    <button type="button" onclick="loadChatsList()" class="text-xs text-blue-600 hover:underline">
                        <i class="fas fa-rotate mr-1"></i> Atualizar Conversas
                    </button>
                </div>
                <div id="chats-list-container" class="space-y-2">
                    <p class="text-xs text-gray-400 italic">Carregando histórico de atendimentos...</p>
                </div>
            </div>
</div>
    </div>

    <!-- TAB 4: CHAVES E MODELOS DE IA -->
    <div id="tab-keys" class="tab-content hidden">
        <div class="bg-white p-6 sm:p-8 rounded-2xl border border-gray-100 shadow-sm max-w-3xl mx-auto space-y-6">
            <div class="flex items-center gap-3 pb-4 border-b border-gray-100">
                <div class="w-10 h-10 rounded-xl bg-purple-100 text-purple-600 flex items-center justify-center text-xl">
                    <i class="fas fa-key"></i>
                </div>
                <div>
                    <h3 class="text-lg font-bold text-gray-900">Chaves de API dos Provedores de IA</h3>
                    <p class="text-xs text-gray-500">Configure as credenciais para ativar o Google Gemini e a OpenAI no motor de agentes</p>
                </div>
            </div>

            <form id="form-keys" onsubmit="saveApiKeys(event)" class="space-y-5">
                <!-- Gemini -->
                <div class="p-4 rounded-xl border border-gray-200 bg-gray-50/50 space-y-2">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-2">
                            <i class="fab fa-google text-blue-600 text-lg"></i>
                            <span class="font-bold text-sm text-gray-800">Google Gemini API (Recomendado)</span>
                        </div>
                        <span id="gemini-status" class="text-xs font-semibold px-2 py-0.5 rounded-full bg-gray-200 text-gray-600">Verificando...</span>
                    </div>
                    <p class="text-xs text-gray-500">Modelo ultra-rápido Gemini 1.5 Flash para geração de copy, triagem de chamados e cobrança.</p>
                    <div class="flex gap-2">
                        <input type="password" name="gemini_api_key" id="input_gemini_key" placeholder="AIzaSy..." class="flex-1 px-3.5 py-2 rounded-xl border border-gray-200 text-sm focus:ring-2 focus:ring-blue-500 bg-white">
                        <button type="button" onclick="testLlm('gemini')" class="px-3.5 py-2 text-xs font-semibold text-blue-700 bg-blue-50 hover:bg-blue-100 rounded-xl">
                            Testar Gemini
                        </button>
                    </div>
                </div>

                <!-- OpenAI -->
                <div class="p-4 rounded-xl border border-gray-200 bg-gray-50/50 space-y-2">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-2">
                            <i class="fas fa-microchip text-emerald-600 text-lg"></i>
                            <span class="font-bold text-sm text-gray-800">OpenAI API (GPT-4o / GPT-4o-mini)</span>
                        </div>
                        <span id="openai-status" class="text-xs font-semibold px-2 py-0.5 rounded-full bg-gray-200 text-gray-600">Verificando...</span>
                    </div>
                    <p class="text-xs text-gray-500">Alta capacidade de raciocínio lógico e estruturação de propostas complexas.</p>
                    <div class="flex gap-2">
                        <input type="password" name="openai_api_key" id="input_openai_key" placeholder="sk-..." class="flex-1 px-3.5 py-2 rounded-xl border border-gray-200 text-sm focus:ring-2 focus:ring-blue-500 bg-white">
                        <button type="button" onclick="testLlm('openai')" class="px-3.5 py-2 text-xs font-semibold text-emerald-700 bg-emerald-50 hover:bg-emerald-100 rounded-xl">
                            Testar OpenAI
                        </button>
                    </div>
                </div>

                <div class="flex justify-end pt-3">
                    <button type="submit" class="px-6 py-2.5 text-sm font-semibold text-white bg-blue-600 hover:bg-blue-700 rounded-xl shadow-sm shadow-blue-500/20">
                        <i class="fas fa-floppy-disk mr-2"></i> Salvar Chaves de IA
                    </button>
                </div>
            </form>
        </div>
    </div>

</div>

<!-- MODAL: DETALHES & APROVAÇÃO DA AÇÃO (COPILOTO) -->
<div id="modal-action-preview" class="fixed inset-0 z-50 hidden bg-gray-900/60 backdrop-blur-sm flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-2xl w-full shadow-2xl border border-gray-100 overflow-hidden animate-slideDown">
        <div class="p-5 border-b border-gray-100 flex items-center justify-between bg-gray-50/50">
            <div>
                <span id="modal-badge-agent" class="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-blue-100 text-blue-700 uppercase">Agente</span>
                <h3 id="modal-action-title" class="text-lg font-bold text-gray-900 mt-1">Título da Ação</h3>
            </div>
            <button onclick="closeModalPreview()" class="text-gray-400 hover:text-gray-600 p-1.5 rounded-lg">
                <i class="fas fa-times text-lg"></i>
            </button>
        </div>
        <div class="p-6 space-y-4 max-h-[70vh] overflow-y-auto">
            <div>
                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wider mb-1">Resumo Executivo</label>
                <p id="modal-action-summary" class="text-sm text-gray-700 bg-gray-50 p-3 rounded-xl border border-gray-100"></p>
            </div>
            <div>
                <label class="block text-xs font-semibold text-gray-500 uppercase tracking-wider mb-1">Conteúdo Preparado pela IA</label>
                <div id="modal-action-content" class="text-sm text-gray-800 bg-gray-900 text-gray-100 p-4 rounded-xl font-mono whitespace-pre-wrap leading-relaxed max-h-80 overflow-y-auto"></div>
            </div>
        </div>
        <div class="p-4 border-t border-gray-100 bg-gray-50 flex items-center justify-between">
            <button id="modal-btn-reject" onclick="rejectCurrentAction()" class="px-4 py-2 text-sm font-semibold text-red-600 hover:bg-red-50 rounded-xl transition-colors">
                <i class="fas fa-ban mr-1.5"></i> Rejeitar Ação
            </button>
            <div class="flex items-center gap-2">
                <button onclick="closeModalPreview()" class="px-4 py-2 text-sm font-medium text-gray-600 hover:bg-gray-200 rounded-xl">
                    Fechar
                </button>
                <button id="modal-btn-approve" onclick="approveCurrentAction()" class="px-5 py-2 text-sm font-semibold text-white bg-blue-600 hover:bg-blue-700 rounded-xl shadow-sm shadow-blue-500/20">
                    <i class="fas fa-check mr-1.5"></i> Aprovar & Disparar Agora
                </button>
            </div>
        </div>
    </div>
</div>

<!-- SCRIPTS JS -->
<script>
let currentActionId = null;
let currentActionFilter = 'pending';
let actionsCache = [];

document.addEventListener('DOMContentLoaded', () => {
    refreshAllData();
});

function switchTab(tabId) {
    document.querySelectorAll('.tab-content').forEach(el => el.classList.add('hidden'));
    document.querySelectorAll('.tab-btn').forEach(btn => {
        btn.classList.remove('border-blue-600', 'text-blue-600');
        btn.classList.add('border-transparent', 'text-gray-500');
    });

    const activeTab = document.getElementById(tabId);
    if (activeTab) activeTab.classList.remove('hidden');

    const activeBtn = document.getElementById('btn-' + tabId);
    if (activeBtn) {
        activeBtn.classList.remove('border-transparent', 'text-gray-500');
        activeBtn.classList.add('border-blue-600', 'text-blue-600');
    }
}

function refreshAllData() {
    loadActions();
    loadAgents();
    loadWhatsAppConfig();
    loadApiKeys();
}

// 1. Carregar Ações
function loadActions() {
    fetch(`api_ai_agents.php?action=list_actions&status=${currentActionFilter}`)
        .then(r => r.json())
        .then(res => {
            if (!res.success) throw new Error(res.error || 'Erro ao carregar ações');
            actionsCache = res.actions || [];
            renderActions(actionsCache);
        })
        .catch(err => {
            document.getElementById('actions-container').innerHTML = `
                <div class="p-6 bg-red-50 text-red-700 rounded-2xl text-center text-sm">
                    <i class="fas fa-exclamation-triangle mr-2"></i> ${err.message}
                </div>
            `;
        });
}

function filterActions(status) {
    currentActionFilter = status;
    document.querySelectorAll('.filter-action-btn').forEach(b => {
        b.classList.remove('bg-blue-600', 'text-white', 'shadow-sm');
        b.classList.add('bg-gray-100', 'text-gray-600');
    });
    const active = document.getElementById('btn-filter-' + status);
    if (active) {
        active.classList.remove('bg-gray-100', 'text-gray-600');
        active.classList.add('bg-blue-600', 'text-white', 'shadow-sm');
    }
    loadActions();
}

function renderActions(actions) {
    const container = document.getElementById('actions-container');
    const pendingCount = actions.filter(a => a.status === 'pending').length;
    
    // Atualizar badges
    document.getElementById('stat-pending').innerText = pendingCount;
    const badgeTab = document.getElementById('badge-tab-pending');
    if (pendingCount > 0) {
        badgeTab.innerText = pendingCount;
        badgeTab.classList.remove('hidden');
    } else {
        badgeTab.classList.add('hidden');
    }

    if (!actions.length) {
        container.innerHTML = `
            <div class="p-12 text-center bg-white rounded-2xl border border-gray-100">
                <div class="w-16 h-16 rounded-full bg-emerald-50 text-emerald-500 mx-auto flex items-center justify-center text-2xl mb-3">
                    <i class="fas fa-check"></i>
                </div>
                <h4 class="text-base font-bold text-gray-800">Tudo em dia por aqui!</h4>
                <p class="text-xs text-gray-400 mt-1">Nenhuma ação ${currentActionFilter === 'pending' ? 'pendente de aprovação' : 'encontrada com este filtro'}.</p>
            </div>
        `;
        return;
    }

    let html = '';
    actions.forEach(a => {
        const isPending = a.status === 'pending';
        const statusColors = {
            'pending': 'bg-amber-100 text-amber-700 border-amber-200',
            'executed': 'bg-emerald-100 text-emerald-700 border-emerald-200',
            'rejected': 'bg-gray-100 text-gray-500 border-gray-200'
        }[a.status] || 'bg-gray-100 text-gray-600';

        html += `
            <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm hover:shadow-md transition-shadow flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div class="space-y-1.5 flex-1">
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="text-[11px] font-bold px-2 py-0.5 rounded-md ${statusColors} uppercase tracking-wider">${a.status}</span>
                        <span class="text-xs font-semibold text-blue-600 bg-blue-50 px-2 py-0.5 rounded-md">${a.agent_name || a.agent_slug}</span>
                        <span class="text-xs text-gray-400">• ${new Date(a.created_at).toLocaleString('pt-BR')}</span>
                    </div>
                    <h4 class="text-base font-bold text-gray-900">${escapeHtml(a.title)}</h4>
                    <p class="text-xs text-gray-600 line-clamp-2">${escapeHtml(a.summary)}</p>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <button onclick="previewAction(${a.id})" class="px-3.5 py-2 text-xs font-medium text-gray-700 bg-gray-100 hover:bg-gray-200 rounded-xl transition-colors">
                        <i class="fas fa-eye mr-1.5 text-gray-500"></i> Detalhes
                    </button>
                    ${isPending ? `
                        <button onclick="approveDirect(${a.id})" class="px-4 py-2 text-xs font-semibold text-white bg-blue-600 hover:bg-blue-700 rounded-xl shadow-sm shadow-blue-500/20 transition-colors">
                            <i class="fas fa-check mr-1.5"></i> Aprovar (1-Click)
                        </button>
                    ` : ''}
                </div>
            </div>
        `;
    });

    container.innerHTML = html;
}

// 2. Carregar Agentes
function loadAgents() {
    fetch('api_ai_agents.php?action=list_agents')
        .then(r => r.json())
        .then(res => {
            if (!res.success) return;
            const grid = document.getElementById('agents-grid');
            let html = '';
            let activeCount = 0;
            let executedTotal = 0;

            agentsCache = res.agents || [];
            res.agents.forEach(ag => {
                if (ag.is_active) activeCount++;
                executedTotal += parseInt(ag.executed_actions || 0);

                const iconMap = {
                    'sdr_leads': 'fa-bullseye text-blue-600',
                    'project_architect': 'fa-compass-drafting text-purple-600',
                    'project_sentinel': 'fa-stopwatch text-amber-600',
                    'finance_sentinel': 'fa-money-bill-wave text-emerald-600',
                    'support_triage': 'fa-headset text-rose-600',
                    'cs_guardian': 'fa-shield-heart text-indigo-600'
                };
                const icon = iconMap[ag.slug] || 'fa-robot text-gray-600';

                html += `
                    <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm flex flex-col justify-between space-y-4">
                        <div class="space-y-3">
                            <div class="flex items-center justify-between">
                                <div class="w-10 h-10 rounded-xl bg-gray-50 flex items-center justify-center text-lg">
                                    <i class="fas ${icon}"></i>
                                </div>
                                <span class="text-[11px] font-bold px-2 py-0.5 rounded-full ${ag.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-gray-100 text-gray-500'}">
                                    ${ag.is_active ? 'ATIVO' : 'PAUSADO'}
                                </span>
                            </div>
                            <div>
                                <h4 class="text-base font-bold text-gray-900">${escapeHtml(ag.name)}</h4>
                                <p class="text-xs text-gray-500 line-clamp-2 mt-1">${escapeHtml(ag.description)}</p>
                                <div class="mt-2 text-[11px] font-medium text-purple-700 bg-purple-50 px-2.5 py-1 rounded-lg border border-purple-100 flex items-center gap-1.5">
                                    <i class="fas fa-microphone-lines text-purple-500"></i> Tom: <strong>${escapeHtml(ag.tone_of_voice || 'Alta Conversão & StoryBrand')}</strong>
                                </div>
                            </div>
                            <div class="flex items-center gap-3 text-xs text-gray-500 pt-2 border-t border-gray-50">
                                <div><strong class="text-gray-800">${ag.pending_actions || 0}</strong> pendentes</div>
                                <div><strong class="text-gray-800">${ag.executed_actions || 0}</strong> executadas</div>
                                <div class="ml-auto text-blue-600 font-semibold">${ag.model}</div>
                            </div>
                        </div>
                        <div class="pt-2">
                            <button onclick="editAgent('${ag.slug}')" class="w-full py-2 text-xs font-semibold text-gray-700 bg-gray-50 hover:bg-gray-100 rounded-xl border border-gray-200 transition-colors">
                                <i class="fas fa-sliders mr-1.5 text-gray-400"></i> Ajustar Agente & Prompt
                            </button>
                        </div>
                    </div>
                `;
            });

            grid.innerHTML = html;
            document.getElementById('stat-active-agents').innerText = `${activeCount} / ${res.agents.length}`;
            document.getElementById('stat-executed').innerText = executedTotal;
        });
}

// 3. Carregar Configurações WhatsApp
function loadWhatsAppConfig() {
    fetch('api_ai_agents.php?action=get_whatsapp')
        .then(r => r.json())
        .then(res => {
            const stText = document.getElementById('stat-whatsapp');
            const stSub = document.getElementById('stat-whatsapp-sub');
            if (res.success && res.config && res.config.api_url) {
                document.getElementById('wa_gateway_provider').value = res.config.gateway_provider || 'evolution';
                document.getElementById('wa_instance_name').value = res.config.instance_name || '';
                document.getElementById('wa_api_url').value = res.config.api_url || '';
                document.getElementById('wa_api_token').value = res.config.api_token || '';
                document.getElementById('wa_admin_phone').value = res.config.admin_phone_alerts || '';
                document.getElementById('wa_is_active').checked = res.config.is_active == 1;

                stText.innerText = res.config.is_active == 1 ? 'Conectado' : 'Desativado';
                stText.className = res.config.is_active == 1 ? 'text-lg font-bold text-emerald-600 mt-2' : 'text-lg font-bold text-gray-400 mt-2';
                stSub.innerText = `Instância: ${res.config.instance_name || 'Padrão'}`;
            } else {
                stText.innerText = 'Não Configurado';
                stText.className = 'text-lg font-bold text-amber-600 mt-2';
                stSub.innerText = 'Clique para ativar';
            }
        });
}

function saveWhatsAppConfig(e) {
    e.preventDefault();
    const formData = new FormData(document.getElementById('form-whatsapp'));
    formData.append('action', 'save_whatsapp');

    fetch('api_ai_agents.php', { method: 'POST', body: formData })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                Swal.fire('Sucesso!', res.message, 'success');
                loadWhatsAppConfig();
            } else {
                throw new Error(res.error || 'Erro ao salvar WhatsApp');
            }
        })
        .catch(err => Swal.fire('Erro!', err.message, 'error'));
}

function testWhatsAppMessage() {
    Swal.fire({
        title: 'Testar Envio de WhatsApp',
        input: 'text',
        inputLabel: 'Informe o número com DDD para receber o teste:',
        inputValue: document.getElementById('wa_admin_phone').value || '',
        showCancelButton: true,
        confirmButtonText: 'Disparar Teste',
        cancelButtonText: 'Cancelar',
        showLoaderOnConfirm: true,
        preConfirm: (phone) => {
            const fd = new FormData();
            fd.append('action', 'test_whatsapp');
            fd.append('test_phone', phone);
            return fetch('api_ai_agents.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    if (!res.success) throw new Error(res.error || 'Falha no teste');
                    return res;
                })
                .catch(err => Swal.showValidationMessage(err.message));
        }
    }).then(result => {
        if (result.isConfirmed) {
            Swal.fire('Enviado com Sucesso!', 'Verifique o WhatsApp para confirmar o recebimento da mensagem.', 'success');
        }
    });
}

// 4. Chaves de API
function loadApiKeys() {
    fetch('api_ai_agents.php?action=get_keys')
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                const geminiStatus = document.getElementById('gemini-status');
                if (res.has_gemini) {
                    geminiStatus.innerText = 'Ativo (' + res.gemini_preview + ')';
                    geminiStatus.className = 'text-xs font-semibold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700';
                } else {
                    geminiStatus.innerText = 'Pendente';
                    geminiStatus.className = 'text-xs font-semibold px-2 py-0.5 rounded-full bg-amber-100 text-amber-700';
                }

                const openaiStatus = document.getElementById('openai-status');
                if (res.has_openai) {
                    openaiStatus.innerText = 'Ativo (' + res.openai_preview + ')';
                    openaiStatus.className = 'text-xs font-semibold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700';
                } else {
                    openaiStatus.innerText = 'Pendente';
                    openaiStatus.className = 'text-xs font-semibold px-2 py-0.5 rounded-full bg-gray-100 text-gray-500';
                }
            }
        });
}

function saveApiKeys(e) {
    e.preventDefault();
    const formData = new FormData(document.getElementById('form-keys'));
    formData.append('action', 'save_keys');

    fetch('api_ai_agents.php', { method: 'POST', body: formData })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                Swal.fire('Chaves Salvas!', res.message, 'success');
                loadApiKeys();
            } else {
                throw new Error(res.error || 'Erro ao salvar chaves');
            }
        })
        .catch(err => Swal.fire('Erro!', err.message, 'error'));
}

function testLlm(provider) {
    Swal.fire({
        title: `Testando Conexão com ${provider.toUpperCase()}...`,
        didOpen: () => Swal.showLoading()
    });

    const fd = new FormData();
    fd.append('action', 'test_llm');
    fd.append('provider', provider);

    fetch('api_ai_agents.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                Swal.fire({
                    icon: 'success',
                    title: 'Conexão Bem Sucedida!',
                    html: `<p class="text-sm text-gray-700">Resposta da IA: <em>"${res.response}"</em></p><p class="text-xs text-gray-400 mt-2">Tempo de resposta: ${res.time_ms}ms</p>`
                });
            } else {
                throw new Error(res.error || 'Falha ao conectar.');
            }
        })
        .catch(err => Swal.fire('Falha na Conexão', err.message, 'error'));
}

// 5. Ações (Preview, Aprovar, Rejeitar)
function previewAction(actionId) {
    const a = actionsCache.find(x => x.id == actionId);
    if (!a) return;

    currentActionId = actionId;
    document.getElementById('modal-action-title').innerText = a.title;
    document.getElementById('modal-action-summary').innerText = a.summary;
    document.getElementById('modal-badge-agent').innerText = a.agent_name || a.agent_slug;

    let content = '';
    try {
        const payload = JSON.parse(a.payload_json);
        if (payload.message) content = payload.message;
        else if (payload.copywriting) content = payload.copywriting;
        else if (payload.draft_reply) content = payload.draft_reply;
        else if (payload.tasks) content = JSON.stringify(payload.tasks, null, 2);
        else content = JSON.stringify(payload, null, 2);
    } catch (e) {
        content = a.payload_json || '';
    }

    document.getElementById('modal-action-content').innerText = content;

    const btnApprove = document.getElementById('modal-btn-approve');
    const btnReject = document.getElementById('modal-btn-reject');
    if (a.status !== 'pending') {
        btnApprove.classList.add('hidden');
        btnReject.classList.add('hidden');
    } else {
        btnApprove.classList.remove('hidden');
        btnReject.classList.remove('hidden');
    }

    document.getElementById('modal-action-preview').classList.remove('hidden');
}

function closeModalPreview() {
    document.getElementById('modal-action-preview').classList.add('hidden');
    currentActionId = null;
}

function approveDirect(actionId) {
    Swal.fire({
        title: 'Aprovar & Disparar Ação?',
        text: 'A IA irá executar o envio ou atualização imediatamente.',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Sim, Executar',
        cancelButtonText: 'Cancelar'
    }).then(r => {
        if (r.isConfirmed) {
            executeApproval(actionId);
        }
    });
}

function approveCurrentAction() {
    if (currentActionId) {
        executeApproval(currentActionId);
    }
}

function executeApproval(actionId) {
    const fd = new FormData();
    fd.append('action', 'approve_action');
    fd.append('action_id', actionId);

    fetch('api_ai_agents.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                Swal.fire('Ação Executada!', res.message, 'success');
                closeModalPreview();
                loadActions();
                loadAgents();
            } else {
                throw new Error(res.error || 'Erro ao executar ação');
            }
        })
        .catch(err => Swal.fire('Erro!', err.message, 'error'));
}

function rejectCurrentAction() {
    if (!currentActionId) return;

    Swal.fire({
        title: 'Rejeitar Ação?',
        text: 'A recomendação será descartada.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sim, Descartar',
        cancelButtonText: 'Cancelar'
    }).then(r => {
        if (r.isConfirmed) {
            const fd = new FormData();
            fd.append('action', 'reject_action');
            fd.append('action_id', currentActionId);

            fetch('api_ai_agents.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    Swal.fire('Descartado', 'Ação rejeitada.', 'info');
                    closeModalPreview();
                    loadActions();
                });
        }
    });
}

let agentsCache = [];

function editAgent(slug) {
    const ag = agentsCache.find(x => x.slug === slug);
    if (!ag) return;

    Swal.fire({
        title: `Calibrar Agente: ${ag.name}`,
        width: '650px',
        html: `
            <div class="text-left text-xs space-y-4 pt-2">
                <div>
                    <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1">Tom de Voz do Agente</label>
                    <input type="text" id="swal_tone_of_voice" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs" value="${escapeHtml(ag.tone_of_voice || '')}" placeholder="ex: Alta Conversão, StoryBrand & Magnético">
                    <div class="flex gap-1.5 flex-wrap mt-1.5">
                        <button type="button" onclick="document.getElementById('swal_tone_of_voice').value='Alta Conversão, StoryBrand & Magnético'" class="px-2 py-0.5 bg-gray-100 hover:bg-purple-100 rounded text-[10px] text-gray-600">StoryBrand</button>
                        <button type="button" onclick="document.getElementById('swal_tone_of_voice').value='Consultivo, Persuasivo & Focado em ROI'" class="px-2 py-0.5 bg-gray-100 hover:bg-purple-100 rounded text-[10px] text-gray-600">Consultivo/ROI</button>
                        <button type="button" onclick="document.getElementById('swal_tone_of_voice').value='Empático, Cordial & Facilitador'" class="px-2 py-0.5 bg-gray-100 hover:bg-purple-100 rounded text-[10px] text-gray-600">Empático/Cordial</button>
                        <button type="button" onclick="document.getElementById('swal_tone_of_voice').value='Didático, Resolutivo & Acolhedor'" class="px-2 py-0.5 bg-gray-100 hover:bg-purple-100 rounded text-[10px] text-gray-600">Didático</button>
                        <button type="button" onclick="document.getElementById('swal_tone_of_voice').value='Direto, Objetivo & Executivo'" class="px-2 py-0.5 bg-gray-100 hover:bg-purple-100 rounded text-[10px] text-gray-600">Executivo/Direto</button>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1">Provedor & Modelo</label>
                        <select id="swal_model" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs">
                            <option value="gemini|gemini-flash-latest" ${ag.model === 'gemini-flash-latest' ? 'selected' : ''}>Gemini 1.5 Flash (Rápido)</option>
                            <option value="gemini|gemini-pro-latest" ${ag.model === 'gemini-pro-latest' ? 'selected' : ''}>Gemini 1.5 Pro (Avançado)</option>
                            <option value="openai|gpt-4o-mini" ${ag.model === 'gpt-4o-mini' ? 'selected' : ''}>OpenAI GPT-4o-mini</option>
                            <option value="openai|gpt-4o" ${ag.model === 'gpt-4o' ? 'selected' : ''}>OpenAI GPT-4o</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1">Modo de Operação</label>
                        <select id="swal_dispatch" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs">
                            <option value="0" ${ag.auto_dispatch == 0 ? 'selected' : ''}>Copiloto (Aprovação Manual 1-Click)</option>
                            <option value="1" ${ag.auto_dispatch == 1 ? 'selected' : ''}>100% Autônomo (Disparo Direto)</option>
                        </select>
                    </div>
                </div>

                <div>
                    <label class="block font-bold text-gray-700 uppercase tracking-wider mb-1">Prompt de Sistema (Instrução Mestre)</label>
                    <textarea id="swal_system_prompt" rows="6" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs font-mono">${escapeHtml(ag.system_prompt || '')}</textarea>
                </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonText: 'Salvar Configurações',
        cancelButtonText: 'Cancelar',
        preConfirm: () => {
            const [provider, model] = document.getElementById('swal_model').value.split('|');
            return {
                slug: slug,
                tone_of_voice: document.getElementById('swal_tone_of_voice').value,
                provider: provider,
                model: model,
                auto_dispatch: document.getElementById('swal_dispatch').value,
                system_prompt: document.getElementById('swal_system_prompt').value
            };
        }
    }).then(res => {
        if (res.isConfirmed) {
            const data = res.value;
            const fd = new FormData();
            fd.append('action', 'update_agent');
            for (let k in data) fd.append(k, data[k]);

            fetch('api_ai_agents.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(rJson => {
                    if (rJson.success) {
                        Swal.fire('Salvo!', 'Tom de voz e configurações do agente atualizados.', 'success');
                        loadAgents();
                    } else {
                        throw new Error(rJson.error || 'Erro ao salvar');
                    }
                })
                .catch(err => Swal.fire('Erro', err.message, 'error'));
        }
    });
}
</script>

<?php include __DIR__ . '/partials/admin_layout_end.php'; ?>

