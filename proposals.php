<?php
// proposals.php - Gerenciamento de Propostas
require_once __DIR__ . '/config/database.php';
$pdo = Database::getInstance()->getConnection();

session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$pageTitle = "Propostas Comerciais";
$activeMenu = 'proposals';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <!-- Styles -->
    <meta name="theme-color" content="#2563eb">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }
        .kpi-card.active-kpi {
            border-color: #2563eb !important;
            box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.2) !important;
        }
        .kanban-col-body.drag-over {
            background-color: #eff6ff !important;
            border: 2px dashed #3b82f6 !important;
        }
        .kanban-card {
            cursor: grab;
        }
        .kanban-card:active {
            cursor: grabbing;
        }
        .kanban-card.dragging {
            opacity: 0.45;
            transform: scale(0.98);
        }
    </style>
</head>
<body class="flex h-screen overflow-hidden bg-slate-50">

    <?php include __DIR__ . '/partials/admin_sidebar.php'; ?>

    <div class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <!-- Mobile Header (Visible only on mobile) -->
        <header class="lg:hidden bg-white border-b border-gray-200 h-16 flex items-center justify-between px-4 shrink-0 sticky top-0 z-20">
            <button onclick="window.toggleSidebar()" class="text-gray-500 hover:text-gray-700 focus:outline-none p-2 rounded-md">
                <i class="fas fa-bars text-xl"></i>
            </button>
            
            <div class="flex items-center justify-center flex-1 mx-4 overflow-hidden h-8">
                <?php if(!empty($companyLogo)): ?>
                    <img src="<?= htmlspecialchars($companyLogo) ?>" class="h-full object-contain" alt="Logo">
                <?php else: ?>
                    <span class="font-bold text-gray-900 truncate"><?= htmlspecialchars($pageTitle) ?></span>
                <?php endif; ?>
            </div>

            <div class="w-8 h-8 flex-shrink-0">
                <div class="w-8 h-8 bg-blue-100 text-blue-600 rounded-full flex items-center justify-center font-bold text-xs">
                    <?= strtoupper(substr($_SESSION['user_name'] ?? 'A', 0, 2)) ?>
                </div>
            </div>
        </header>

        <!-- Page Toolbar -->
        <header class="bg-white border-b border-gray-200 py-3.5 px-6 shrink-0 flex flex-col md:flex-row md:items-center justify-between gap-4">
             <div class="flex flex-col">
                 <div class="flex items-center gap-3">
                     <h1 class="text-xl font-bold text-gray-900">Propostas Comerciais</h1>
                     <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-blue-50 text-blue-700 border border-blue-200" id="badgeTotalHeader">0 propostas</span>
                 </div>
                 <p class="text-xs text-gray-500 mt-0.5">Pipeline unificado de propostas de clientes, leads e projetos</p>
             </div>

             <div class="flex items-center gap-3 flex-wrap">
                 <!-- View Switcher (Grade vs Kanban) -->
                 <div class="flex items-center gap-1 bg-gray-100 p-1 rounded-lg border border-gray-200 shadow-xs">
                     <button type="button" onclick="setViewMode('grid')" id="btnViewGrid" class="px-3 py-1.5 text-xs font-semibold rounded-md transition text-blue-600 bg-white shadow-xs flex items-center gap-1.5">
                         <i class="fas fa-th-large text-xs"></i> Grade
                     </button>
                     <button type="button" onclick="setViewMode('kanban')" id="btnViewKanban" class="px-3 py-1.5 text-xs font-semibold rounded-md transition text-gray-600 hover:text-gray-900 flex items-center gap-1.5">
                         <i class="fas fa-columns text-xs"></i> Kanban
                     </button>
                 </div>

                 <!-- Botão Gerenciar Colunas -->
                 <button type="button" onclick="openProposalColumnsModal()" class="px-3 py-1.5 bg-white border border-gray-200 text-gray-700 hover:text-blue-600 hover:bg-gray-50 rounded-lg text-xs font-semibold shadow-xs transition flex items-center justify-center gap-1.5 shrink-0" title="Gerenciar colunas do Funil">
                     <i class="fas fa-sliders-h text-gray-400"></i>
                     <span>Colunas</span>
                 </button>

                 <button onclick="loadProposals()" class="p-2 border border-gray-200 rounded-lg text-gray-500 hover:text-blue-600 hover:bg-gray-50 transition" title="Recarregar">
                     <i class="fas fa-sync-alt text-sm"></i>
                 </button>
                 <button onclick="openNewProposalModal()" class="w-full md:w-auto bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-lg text-sm font-semibold transition-colors shadow-sm flex items-center justify-center">
                    <i class="fas fa-plus mr-2"></i> Nova Proposta
                 </button>
             </div>
        </header>

        <!-- Content -->
        <div class="flex-1 overflow-y-auto p-6">
            
            <!-- Quick Stats / KPIs -->
            <div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-6 gap-3 mb-6">
                <!-- Total -->
                <button type="button" onclick="filterByStatus('')" id="card-stat-all" class="kpi-card active-kpi bg-white p-4 rounded-xl border border-gray-200 shadow-sm hover:shadow-md hover:border-blue-500 transition text-left relative overflow-hidden group">
                    <div class="flex items-center justify-between mb-1.5">
                        <span class="text-[11px] font-bold text-gray-500 uppercase tracking-wider">Total</span>
                        <div class="w-8 h-8 rounded-lg bg-gray-100 flex items-center justify-center text-gray-600 group-hover:bg-blue-50 group-hover:text-blue-600 transition">
                            <i class="fas fa-layer-group text-sm"></i>
                        </div>
                    </div>
                    <div class="text-2xl font-black text-gray-900 leading-tight" id="stat-total">0</div>
                    <p class="text-xs text-gray-500 mt-1 font-medium truncate" id="stat-total-val">R$ 0,00</p>
                </button>

                <!-- Enviadas -->
                <button type="button" onclick="filterByStatus('sent')" id="card-stat-sent" class="kpi-card bg-white p-4 rounded-xl border border-gray-200 shadow-sm hover:shadow-md hover:border-blue-500 transition text-left relative overflow-hidden group">
                    <div class="flex items-center justify-between mb-1.5">
                        <span class="text-[11px] font-bold text-blue-600 uppercase tracking-wider">Enviadas</span>
                        <div class="w-8 h-8 rounded-lg bg-blue-50 flex items-center justify-center text-blue-600 group-hover:scale-110 transition">
                            <i class="fas fa-paper-plane text-sm"></i>
                        </div>
                    </div>
                    <div class="text-2xl font-black text-blue-600 leading-tight" id="stat-sent">0</div>
                    <p class="text-xs text-gray-500 mt-1 font-medium truncate" id="stat-sent-val">R$ 0,00</p>
                </button>

                <!-- Aceitas -->
                <button type="button" onclick="filterByStatus('accepted')" id="card-stat-accepted" class="kpi-card bg-white p-4 rounded-xl border border-gray-200 shadow-sm hover:shadow-md hover:border-emerald-500 transition text-left relative overflow-hidden group">
                    <div class="flex items-center justify-between mb-1.5">
                        <span class="text-[11px] font-bold text-emerald-600 uppercase tracking-wider">Aceitas</span>
                        <div class="w-8 h-8 rounded-lg bg-emerald-50 flex items-center justify-center text-emerald-600 group-hover:scale-110 transition">
                            <i class="fas fa-check-circle text-sm"></i>
                        </div>
                    </div>
                    <div class="text-2xl font-black text-emerald-600 leading-tight" id="stat-accepted">0</div>
                    <p class="text-xs text-gray-500 mt-1 font-medium truncate" id="stat-accepted-val">R$ 0,00</p>
                </button>

                <!-- Rascunhos -->
                <button type="button" onclick="filterByStatus('draft')" id="card-stat-draft" class="kpi-card bg-white p-4 rounded-xl border border-gray-200 shadow-sm hover:shadow-md hover:border-slate-400 transition text-left relative overflow-hidden group">
                    <div class="flex items-center justify-between mb-1.5">
                        <span class="text-[11px] font-bold text-slate-500 uppercase tracking-wider">Rascunhos</span>
                        <div class="w-8 h-8 rounded-lg bg-slate-100 flex items-center justify-center text-slate-600 group-hover:scale-110 transition">
                            <i class="fas fa-pen text-sm"></i>
                        </div>
                    </div>
                    <div class="text-2xl font-black text-slate-700 leading-tight" id="stat-draft">0</div>
                    <p class="text-xs text-gray-500 mt-1 font-medium truncate" id="stat-draft-val">R$ 0,00</p>
                </button>

                <!-- Recusadas -->
                <button type="button" onclick="filterByStatus('rejected')" id="card-stat-rejected" class="kpi-card bg-white p-4 rounded-xl border border-gray-200 shadow-sm hover:shadow-md hover:border-rose-400 transition text-left relative overflow-hidden group">
                    <div class="flex items-center justify-between mb-1.5">
                        <span class="text-[11px] font-bold text-rose-500 uppercase tracking-wider">Recusadas</span>
                        <div class="w-8 h-8 rounded-lg bg-rose-50 flex items-center justify-center text-rose-600 group-hover:scale-110 transition">
                            <i class="fas fa-times-circle text-sm"></i>
                        </div>
                    </div>
                    <div class="text-2xl font-black text-rose-600 leading-tight" id="stat-rejected">0</div>
                    <p class="text-xs text-gray-500 mt-1 font-medium truncate" id="stat-rejected-val">R$ 0,00</p>
                </button>

                <!-- Taxa de Conversão -->
                <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm relative overflow-hidden">
                    <div class="flex items-center justify-between mb-1.5">
                        <span class="text-[11px] font-bold text-indigo-600 uppercase tracking-wider">Conversão</span>
                        <div class="w-8 h-8 rounded-lg bg-indigo-50 flex items-center justify-center text-indigo-600">
                            <i class="fas fa-chart-pie text-sm"></i>
                        </div>
                    </div>
                    <div class="text-2xl font-black text-indigo-600 leading-tight" id="stat-conversion">0%</div>
                    <p class="text-xs text-gray-500 mt-1 font-medium truncate" id="stat-conversion-desc">0 de 0 aceitas</p>
                </div>
            </div>

            <!-- Advanced Filters Bar -->
            <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm mb-6 flex flex-col md:flex-row flex-wrap gap-3 items-stretch md:items-center">
                <!-- Search input -->
                <div class="relative flex-1 min-w-[240px]">
                    <i class="fas fa-search absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 text-sm"></i>
                    <input type="text" id="searchProposal" placeholder="Buscar por título, cliente, lead ou projeto..." class="w-full border border-gray-300 rounded-lg pl-10 pr-9 py-2 text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition">
                    <button type="button" id="btnClearSearch" onclick="$('#searchProposal').val('').trigger('input');" class="hidden absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 text-xs">
                        <i class="fas fa-times"></i>
                    </button>
                </div>

                <!-- Status Filter -->
                <div class="w-full sm:w-auto">
                    <select id="filterStatus" class="w-full sm:w-auto border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition bg-white text-gray-700">
                        <option value="">Status: Todos</option>
                        <option value="draft">Rascunho</option>
                        <option value="sent">Enviado</option>
                        <option value="accepted">Aceito</option>
                        <option value="rejected">Recusado</option>
                    </select>
                </div>

                <!-- Target Type (Origem: Lead vs Cliente) -->
                <div class="w-full sm:w-auto">
                    <select id="filterTargetType" class="w-full sm:w-auto border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition bg-white text-gray-700">
                        <option value="">Destinatário: Todos</option>
                        <option value="client">Apenas Clientes</option>
                        <option value="lead">Apenas Leads</option>
                    </select>
                </div>

                <!-- Client / Lead specific Filter -->
                <div class="w-full sm:w-auto">
                    <select id="filterClientLead" class="w-full sm:w-auto border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition bg-white text-gray-700 max-w-[220px]">
                        <option value="">Cliente/Lead: Todos</option>
                    </select>
                </div>

                <!-- Sort Order -->
                <div class="w-full sm:w-auto">
                    <select id="filterSort" class="w-full sm:w-auto border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition bg-white text-gray-700">
                        <option value="newest">Mais recentes</option>
                        <option value="oldest">Mais antigas</option>
                        <option value="val_desc">Maior valor</option>
                        <option value="val_asc">Menor valor</option>
                        <option value="alpha">Título (A-Z)</option>
                    </select>
                </div>

                <!-- Reset Filters Button -->
                <button type="button" id="btnResetFilters" onclick="resetFilters()" class="hidden text-gray-500 hover:text-red-600 text-xs font-semibold px-3 py-2 rounded-lg hover:bg-gray-100 transition flex items-center justify-center shrink-0">
                    <i class="fas fa-undo mr-1.5"></i> Limpar Filtros
                </button>
            </div>

            <!-- View 1: Grid Mode -->
            <div id="viewGrid" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
                <!-- Loaded via JS -->
            </div>

            <!-- View 2: Kanban Mode -->
            <div id="viewKanban" class="hidden overflow-x-auto pb-6">
                <div class="flex gap-4 min-w-[1020px] pb-2 items-start" id="kanbanBoard">
                    <!-- Renderizado dinamicamente via JS (renderKanbanView) -->
                </div>
            </div>
            
            <!-- Empty State -->
            <div id="emptyState" class="hidden text-center py-16 bg-white rounded-xl border border-gray-200 p-8 shadow-sm">
                <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-blue-50 text-blue-600 mb-4">
                    <i class="fas fa-file-contract text-2xl"></i>
                </div>
                <h3 class="text-lg font-bold text-gray-900">Nenhuma proposta encontrada</h3>
                <p class="text-sm text-gray-500 mt-1 max-w-sm mx-auto">Tente ajustar seus filtros de busca ou crie uma nova proposta comercial.</p>
                <div class="mt-4 flex items-center justify-center gap-3">
                    <button onclick="resetFilters()" class="px-4 py-2 text-xs font-semibold text-gray-600 bg-gray-100 hover:bg-gray-200 rounded-lg transition">
                        Limpar Filtros
                    </button>
                    <button onclick="openNewProposalModal()" class="px-4 py-2 text-xs font-semibold text-white bg-blue-600 hover:bg-blue-700 rounded-lg transition shadow-sm">
                        <i class="fas fa-plus mr-1"></i> Nova Proposta
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Nova Proposta -->
    <div id="modalNewProposal" class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900 bg-opacity-50 hidden transition-opacity">
        <div class="bg-white rounded-xl shadow-xl w-full max-w-lg mx-4 p-6 relative">
            <button onclick="closeNewProposalModal()" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600">
                <i class="fas fa-times"></i>
            </button>
            
            <div class="flex items-center gap-3 mb-6">
                <div class="w-10 h-10 rounded-full bg-blue-50 text-blue-600 flex items-center justify-center font-bold">
                    <i class="fas fa-plus"></i>
                </div>
                <div>
                    <h3 class="text-lg font-bold text-gray-800">Nova Proposta Comercial</h3>
                    <p class="text-xs text-gray-500">Selecione o destinatário e o modelo base</p>
                </div>
            </div>
            
            <form id="formNewProposal" class="space-y-4">
                <!-- Step 1: Target Type -->
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase mb-2">Para quem é a proposta?</label>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="cursor-pointer">
                            <input type="radio" name="target_type" value="client" checked class="peer sr-only">
                            <div class="p-3 border rounded-xl text-center hover:bg-gray-50 peer-checked:border-blue-600 peer-checked:bg-blue-50 peer-checked:text-blue-700 transition">
                                <i class="fas fa-user-check mb-1 block text-lg"></i>
                                <span class="text-sm font-semibold">Cliente</span>
                            </div>
                        </label>
                        <label class="cursor-pointer">
                            <input type="radio" name="target_type" value="lead" class="peer sr-only">
                            <div class="p-3 border rounded-xl text-center hover:bg-gray-50 peer-checked:border-blue-600 peer-checked:bg-blue-50 peer-checked:text-blue-700 transition">
                                <i class="fas fa-user-clock mb-1 block text-lg"></i>
                                <span class="text-sm font-semibold">Lead</span>
                            </div>
                        </label>
                    </div>
                </div>

                <!-- Step 2: Select Name -->
                <div class="relative">
                    <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Nome do <span id="targetLabel">Cliente</span></label>
                    <div class="relative">
                        <input type="text" id="paramsSearch" placeholder="Digite para buscar..." autocomplete="off" class="block w-full border border-gray-300 rounded-lg h-10 px-3 text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                        <i class="fas fa-search absolute right-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                    </div>
                    <input type="hidden" name="target_id" id="targetId">
                    
                    <!-- Autocomplete Dropdown -->
                    <div id="searchResults" class="absolute z-20 w-full bg-white shadow-lg border border-gray-200 rounded-lg mt-1 max-h-48 overflow-y-auto hidden"></div>
                </div>

                <!-- Step 3: Template -->
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Modelo de Proposta</label>
                    <select name="template_id" id="templateSelect" class="block w-full border border-gray-300 rounded-lg h-10 px-3 text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white">
                        <option value="">Carregando modelos...</option>
                    </select>
                </div>

                <div class="pt-4 flex justify-end gap-2">
                    <button type="button" onclick="closeNewProposalModal()" class="px-4 py-2.5 text-sm text-gray-600 hover:bg-gray-100 rounded-lg transition font-medium">Cancelar</button>
                    <button type="submit" class="bg-blue-600 text-white rounded-lg px-5 py-2.5 text-sm font-semibold hover:bg-blue-700 transition shadow-sm flex justify-center items-center">
                        <span id="btnCreateText">Criar Proposta</span>
                        <i id="btnCreateLoading" class="fas fa-spinner fa-spin ml-2 hidden"></i>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Enviar Email -->
    <div id="modalSendEmail" class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900 bg-opacity-50 hidden transition-opacity">
        <div class="bg-white rounded-xl shadow-xl w-full max-w-md mx-4 p-6 relative">
            <button onclick="closeSendEmailModal()" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600">
                <i class="fas fa-times"></i>
            </button>
            
            <div class="flex items-center gap-3 mb-4">
                <div class="w-10 h-10 rounded-full bg-blue-50 text-blue-600 flex items-center justify-center font-bold">
                    <i class="fas fa-paper-plane"></i>
                </div>
                <div>
                    <h3 class="text-lg font-bold text-gray-800">Enviar Proposta por E-mail</h3>
                    <p class="text-xs text-gray-500 truncate max-w-[280px]" id="sendEmailDocTitle">Carregando...</p>
                </div>
            </div>
            
            <form id="formSendEmail" class="space-y-4">
                <input type="hidden" id="sendEmailDocId">
                <input type="hidden" id="sendEmailDocSource">
                <input type="hidden" id="sendEmailDocLink">
                
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">E-mail do Destinatário</label>
                    <input type="email" id="sendEmailRecipient" required placeholder="cliente@exemplo.com.br" class="block w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase mb-1">Link de Acesso Público</label>
                    <input type="text" id="sendEmailLinkPreview" readonly class="block w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2 text-xs text-gray-600 outline-none select-all cursor-pointer" onclick="this.select()">
                </div>

                <div class="pt-2 flex justify-end gap-2">
                    <button type="button" onclick="closeSendEmailModal()" class="px-4 py-2 text-sm text-gray-600 hover:bg-gray-100 rounded-lg transition font-medium">Cancelar</button>
                    <button type="submit" id="btnSubmitSendEmail" class="bg-blue-600 text-white rounded-lg px-4 py-2 text-sm font-semibold hover:bg-blue-700 transition shadow-sm flex items-center justify-center">
                        <span id="btnSendEmailText">Enviar Agora</span>
                        <i id="btnSendEmailLoading" class="fas fa-spinner fa-spin ml-2 hidden"></i>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Gerenciar Colunas do Funil de Propostas -->
    <div id="modalProposalColumns" class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900 bg-opacity-50 hidden transition-opacity">
        <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg mx-4 p-6 relative max-h-[90vh] flex flex-col">
            <div class="flex items-center justify-between pb-4 border-b border-gray-100">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center font-bold">
                        <i class="fas fa-sliders-h text-lg"></i>
                    </div>
                    <div>
                        <h3 class="text-base font-bold text-gray-900">Gerenciar Colunas do Funil</h3>
                        <p class="text-xs text-gray-500">Exiba, oculte, crie ou exclua etapas do pipeline de propostas</p>
                    </div>
                </div>
                <button onclick="closeProposalColumnsModal()" class="text-gray-400 hover:text-gray-600 p-2">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <!-- Lista de Colunas -->
            <div class="flex-1 overflow-y-auto py-4 space-y-2.5" id="proposalColumnsList">
                <!-- Renderizado via JS -->
            </div>

            <!-- Formulário Adicionar / Editar Coluna -->
            <div class="pt-4 border-t border-gray-100">
                <h4 class="text-xs font-bold text-gray-700 uppercase tracking-wider mb-2" id="proposalColumnFormTitle">Criar Nova Coluna</h4>
                <form id="formProposalColumn" onsubmit="saveProposalColumn(event)" class="space-y-3">
                    <input type="hidden" id="proposalColumnFormKey" value="">
                    
                    <div class="flex gap-2">
                        <input type="text" id="proposalColumnFormLabel" required placeholder="Nome da etapa (ex: Em Revisão, Negociação...)" class="flex-1 px-3 py-2 text-xs border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 outline-none">
                        
                        <button type="submit" id="btnSaveProposalColumn" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-xs font-semibold shadow-xs transition flex items-center gap-1.5 shrink-0">
                            <i class="fas fa-plus"></i> <span id="btnSaveProposalColumnText">Adicionar</span>
                        </button>
                        <button type="button" id="btnCancelEditProposalColumn" onclick="resetProposalColumnForm()" class="hidden px-3 py-2 bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-lg text-xs font-medium transition shrink-0">
                            Cancelar
                        </button>
                    </div>

                    <!-- Seletor de Cores -->
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="text-[11px] text-gray-500 font-medium">Cor:</span>
                        <input type="hidden" id="proposalColumnFormColor" value="blue">
                        <div class="flex items-center gap-1.5" id="proposalColumnColorPicker">
                            <button type="button" onclick="selectProposalColumnColor('blue')" data-color="blue" class="prop-color-btn w-6 h-6 rounded-full bg-blue-500 ring-2 ring-blue-500 ring-offset-2 transition" title="Azul"></button>
                            <button type="button" onclick="selectProposalColumnColor('emerald')" data-color="emerald" class="prop-color-btn w-6 h-6 rounded-full bg-emerald-500 transition" title="Verde"></button>
                            <button type="button" onclick="selectProposalColumnColor('amber')" data-color="amber" class="prop-color-btn w-6 h-6 rounded-full bg-amber-400 transition" title="Amarelo / Laranja"></button>
                            <button type="button" onclick="selectProposalColumnColor('purple')" data-color="purple" class="prop-color-btn w-6 h-6 rounded-full bg-purple-500 transition" title="Roxo"></button>
                            <button type="button" onclick="selectProposalColumnColor('rose')" data-color="rose" class="prop-color-btn w-6 h-6 rounded-full bg-rose-500 transition" title="Rosa / Vermelho"></button>
                            <button type="button" onclick="selectProposalColumnColor('cyan')" data-color="cyan" class="prop-color-btn w-6 h-6 rounded-full bg-cyan-500 transition" title="Ciano"></button>
                            <button type="button" onclick="selectProposalColumnColor('indigo')" data-color="indigo" class="prop-color-btn w-6 h-6 rounded-full bg-indigo-500 transition" title="Índigo"></button>
                            <button type="button" onclick="selectProposalColumnColor('slate')" data-color="slate" class="prop-color-btn w-6 h-6 rounded-full bg-slate-400 transition" title="Cinza"></button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        let allProposals = [];
        let proposalKanbanColumns = [];
        let activeStatusFilter = '';
        let currentViewMode = localStorage.getItem('proposals_view_mode') || 'grid';
        let draggedProposal = null;

        function escapeHtml(str) {
            if (!str) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        $(document).ready(function() {
            // Restore saved view mode
            setViewMode(currentViewMode, false);

            loadProposals();
            loadTemplates();
            
            // Filter events
            $('#searchProposal').on('input', function() {
                const val = $(this).val();
                if (val.length > 0) {
                    $('#btnClearSearch').removeClass('hidden');
                } else {
                    $('#btnClearSearch').addClass('hidden');
                }
                renderFilteredProposals();
            });

            $('#filterStatus').on('change', function() {
                activeStatusFilter = $(this).val();
                updateActiveKpiCard();
                renderFilteredProposals();
            });

            $('#filterTargetType').on('change', renderFilteredProposals);
            $('#filterClientLead').on('change', renderFilteredProposals);
            $('#filterSort').on('change', renderFilteredProposals);
            
            // Modal radio toggle
            $('input[name="target_type"]').change(function() {
                const type = $(this).val();
                $('#targetLabel').text(type === 'lead' ? 'Lead' : 'Cliente');
                $('#paramsSearch').val('');
                $('#targetId').val('');
                $('#searchResults').addClass('hidden');
            });

            // Search logic in modal
            let debounceTimer;
            $('#paramsSearch').on('input', function() {
                const term = $(this).val();
                const type = $('input[name="target_type"]:checked').val();
                
                clearTimeout(debounceTimer);
                if (term.length < 2) {
                    $('#searchResults').addClass('hidden');
                    return;
                }

                debounceTimer = setTimeout(() => {
                    $.get('api_documents.php', { action: 'search_leads_clients', term: term }, function(res) {
                         let data = res; 
                         if (typeof res === 'string') data = JSON.parse(res);
                         
                         const filtered = data.filter(item => item.type === type);
                         const dropdown = $('#searchResults');
                         dropdown.empty();
                         
                         if (filtered.length === 0) {
                             dropdown.append('<div class="p-3 text-sm text-gray-500">Nenhum resultado encontrado</div>');
                         } else {
                             filtered.forEach(item => {
                                 dropdown.append(`
                                    <div class="px-3 py-2 hover:bg-gray-100 cursor-pointer text-sm text-gray-700 flex items-center" onclick="selectTarget('${item.id}', '${item.name.replace(/'/g, "\\'")}')">
                                        <i class="fas fa-${type === 'lead' ? 'user-clock' : 'user-check'} mr-2 text-gray-400"></i>
                                        <span>${item.name}</span>
                                    </div>
                                 `);
                             });
                         }
                         dropdown.removeClass('hidden');
                    });
                }, 300);
            });
            
            $('#formNewProposal').submit(createProposal);
            $('#formSendEmail').submit(submitSendEmail);
            
            // Close dropdowns on click outside
            $(document).on('click', function(e) {
                if (!$(e.target).closest('.dropdown').length) {
                    $('.dropdown-menu').addClass('hidden');
                    closeAllProposalColumnMenus();
                }
                if (!$(e.target).closest('#searchResults, #paramsSearch').length) {
                    $('#searchResults').addClass('hidden');
                }
            });
        });

        function setViewMode(mode, doRender = true) {
            currentViewMode = mode;
            localStorage.setItem('proposals_view_mode', mode);

            if (mode === 'kanban') {
                $('#viewGrid').addClass('hidden');
                $('#viewKanban').removeClass('hidden');
                $('#btnViewKanban').removeClass('text-gray-600 hover:text-gray-900').addClass('text-blue-600 bg-white shadow-xs');
                $('#btnViewGrid').removeClass('text-blue-600 bg-white shadow-xs').addClass('text-gray-600 hover:text-gray-900');
            } else {
                $('#viewKanban').addClass('hidden');
                $('#viewGrid').removeClass('hidden');
                $('#btnViewGrid').removeClass('text-gray-600 hover:text-gray-900').addClass('text-blue-600 bg-white shadow-xs');
                $('#btnViewKanban').removeClass('text-blue-600 bg-white shadow-xs').addClass('text-gray-600 hover:text-gray-900');
            }

            if (doRender) {
                renderFilteredProposals();
            }
        }

        function formatCurrency(val) {
            return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(val || 0);
        }

        function filterByStatus(status) {
            activeStatusFilter = status;
            $('#filterStatus').val(status);
            updateActiveKpiCard();
            renderFilteredProposals();
        }

        function updateActiveKpiCard() {
            $('.kpi-card').removeClass('active-kpi');
            if (!activeStatusFilter) {
                $('#card-stat-all').addClass('active-kpi');
            } else if (activeStatusFilter === 'sent') {
                $('#card-stat-sent').addClass('active-kpi');
            } else if (activeStatusFilter === 'accepted') {
                $('#card-stat-accepted').addClass('active-kpi');
            } else if (activeStatusFilter === 'draft') {
                $('#card-stat-draft').addClass('active-kpi');
            } else if (activeStatusFilter === 'rejected') {
                $('#card-stat-rejected').addClass('active-kpi');
            }
        }

        function resetFilters() {
            $('#searchProposal').val('');
            $('#btnClearSearch').addClass('hidden');
            $('#filterStatus').val('');
            activeStatusFilter = '';
            $('#filterTargetType').val('');
            $('#filterClientLead').val('');
            $('#filterSort').val('newest');
            updateActiveKpiCard();
            renderFilteredProposals();
        }

        function selectTarget(id, name) {
            $('#targetId').val(id);
            $('#paramsSearch').val(name);
            $('#searchResults').addClass('hidden');
        }

        function loadProposals() {
            $.get('api_documents.php?action=list&type=proposal', function(response) {
                if (response.success && Array.isArray(response.documents)) {
                    allProposals = response.documents;
                } else {
                    allProposals = [];
                }
                if (response.success && Array.isArray(response.kanban_columns)) {
                    proposalKanbanColumns = response.kanban_columns;
                    populateStatusFilter();
                }
                
                updateKPIs(allProposals);
                populateClientLeadFilter(allProposals);
                renderFilteredProposals();
            }, 'json').fail(function() {
                allProposals = [];
                updateKPIs([]);
                renderFilteredProposals();
            });
        }

        function populateStatusFilter() {
            const select = $('#filterStatus');
            const currentVal = select.val() || activeStatusFilter;
            select.empty();
            select.append('<option value="">Status: Todos</option>');

            (proposalKanbanColumns || []).forEach(col => {
                select.append(`<option value="${col.key_name}">${escapeHtml(col.label)}</option>`);
            });

            if (currentVal) {
                select.val(currentVal);
            }
        }

        function updateKPIs(docs) {
            const stats = {
                total: { count: 0, value: 0 },
                sent: { count: 0, value: 0 },
                accepted: { count: 0, value: 0 },
                draft: { count: 0, value: 0 },
                rejected: { count: 0, value: 0 }
            };

            docs.forEach(d => {
                const val = parseFloat(d.value) || 0;
                stats.total.count++;
                stats.total.value += val;

                const st = (d.status || 'draft').toLowerCase();
                if (stats[st]) {
                    stats[st].count++;
                    stats[st].value += val;
                }
            });

            // Update DOM counters
            $('#stat-total').text(stats.total.count);
            $('#stat-total-val').text(formatCurrency(stats.total.value));
            $('#badgeTotalHeader').text(`${stats.total.count} proposta${stats.total.count === 1 ? '' : 's'}`);

            $('#stat-sent').text(stats.sent.count);
            $('#stat-sent-val').text(formatCurrency(stats.sent.value));

            $('#stat-accepted').text(stats.accepted.count);
            $('#stat-accepted-val').text(formatCurrency(stats.accepted.value));

            $('#stat-draft').text(stats.draft.count);
            $('#stat-draft-val').text(formatCurrency(stats.draft.value));

            $('#stat-rejected').text(stats.rejected.count);
            $('#stat-rejected-val').text(formatCurrency(stats.rejected.value));

            // Conversion calculation
            const convRate = stats.total.count > 0 ? ((stats.accepted.count / stats.total.count) * 100).toFixed(1) : 0;
            $('#stat-conversion').text(`${convRate}%`);
            $('#stat-conversion-desc').text(`${stats.accepted.count} de ${stats.total.count} aceitas`);
        }

        function populateClientLeadFilter(docs) {
            const select = $('#filterClientLead');
            const currentVal = select.val();
            select.empty();
            select.append('<option value="">Cliente/Lead: Todos</option>');

            const names = new Set();
            docs.forEach(d => {
                if (d.target_name && d.target_name !== 'Sem Nome' && d.target_name !== 'N/A') {
                    names.add(d.target_name);
                }
            });

            Array.from(names).sort((a, b) => a.localeCompare(b)).forEach(name => {
                select.append(`<option value="${name.replace(/"/g, '&quot;')}">${name}</option>`);
            });

            if (currentVal && names.has(currentVal)) {
                select.val(currentVal);
            }
        }

        function renderFilteredProposals() {
            const search = ($('#searchProposal').val() || '').toLowerCase().trim();
            const status = activeStatusFilter || $('#filterStatus').val();
            const targetType = $('#filterTargetType').val();
            const clientLead = $('#filterClientLead').val();
            const sort = $('#filterSort').val() || 'newest';

            // Check if any filter is active to show/hide "Limpar Filtros"
            const hasActiveFilters = Boolean(search || status || targetType || clientLead || sort !== 'newest');
            if (hasActiveFilters) {
                $('#btnResetFilters').removeClass('hidden');
            } else {
                $('#btnResetFilters').addClass('hidden');
            }

            let filtered = allProposals.filter(d => {
                // Status filter (in Kanban mode, status filter can either focus a column or apply overall)
                if (status && (d.status || '').toLowerCase() !== status.toLowerCase()) {
                    return false;
                }
                // Target type filter
                if (targetType && d.target_type !== targetType) {
                    return false;
                }
                // Specific client/lead
                if (clientLead && d.target_name !== clientLead) {
                    return false;
                }
                // Text search
                if (search) {
                    const matchTitle = (d.title || '').toLowerCase().includes(search);
                    const matchTarget = (d.target_name || '').toLowerCase().includes(search);
                    const matchProject = (d.project_name || '').toLowerCase().includes(search);
                    if (!matchTitle && !matchTarget && !matchProject) {
                        return false;
                    }
                }
                return true;
            });

            // Sorting
            filtered.sort((a, b) => {
                if (sort === 'newest') {
                    return new Date(b.created_at) - new Date(a.created_at);
                } else if (sort === 'oldest') {
                    return new Date(a.created_at) - new Date(b.created_at);
                } else if (sort === 'val_desc') {
                    return (parseFloat(b.value) || 0) - (parseFloat(a.value) || 0);
                } else if (sort === 'val_asc') {
                    return (parseFloat(a.value) || 0) - (parseFloat(b.value) || 0);
                } else if (sort === 'alpha') {
                    return (a.title || '').localeCompare(b.title || '');
                }
                return 0;
            });

            if (filtered.length === 0) {
                $('#emptyState').removeClass('hidden');
                $('#viewGrid').empty();
                $('.kanban-col-body').empty();
                ['draft', 'sent', 'accepted', 'rejected'].forEach(st => {
                    $(`#kanban-count-${st}`).text('0');
                    $(`#kanban-sum-${st}`).text('R$ 0');
                });
                return;
            }

            $('#emptyState').addClass('hidden');

            if (currentViewMode === 'kanban') {
                renderKanbanView(filtered);
            } else {
                renderGridView(filtered);
            }
        }

        function renderGridView(docs) {
            const list = $('#viewGrid');
            list.empty();

            docs.forEach(doc => {
                const date = new Date(doc.created_at).toLocaleDateString('pt-BR');
                const valFormatted = formatCurrency(doc.value);
                const st = (doc.status || 'draft').toLowerCase();

                let badgeClass = 'bg-slate-100 text-slate-700 border-slate-200';
                let statusIcon = 'fa-pen';
                let statusText = 'Rascunho';

                if (st === 'sent') {
                    badgeClass = 'bg-blue-50 text-blue-700 border-blue-200';
                    statusIcon = 'fa-paper-plane';
                    statusText = 'Enviada';
                } else if (st === 'accepted') {
                    badgeClass = 'bg-emerald-50 text-emerald-700 border-emerald-200';
                    statusIcon = 'fa-check-circle';
                    statusText = 'Aceita';
                } else if (st === 'rejected') {
                    badgeClass = 'bg-rose-50 text-rose-700 border-rose-200';
                    statusIcon = 'fa-times-circle';
                    statusText = 'Recusada';
                }

                const isLead = doc.target_type === 'lead';
                const typeIcon = isLead ? 'fa-user-clock' : 'fa-building';
                const typeLabel = isLead ? 'Lead' : 'Cliente';
                const typeBadge = isLead 
                    ? 'bg-amber-50 text-amber-700 border-amber-200' 
                    : 'bg-indigo-50 text-indigo-700 border-indigo-200';

                const publicLink = window.location.origin + '/view_document.php?h=' + doc.hash;
                const editUrl = doc.edit_url || `document_edit.php?id=${doc.id}`;
                const sourceTag = doc.source === 'project_proposals' ? 'Projeto' : 'Geral';

                const projectBadge = doc.project_name ? `
                    <div class="mt-2 flex items-center text-xs text-gray-500 bg-slate-100 px-2.5 py-1 rounded-md max-w-full truncate" title="Projeto: ${doc.project_name}">
                        <i class="fas fa-folder-open text-gray-400 mr-1.5 shrink-0"></i>
                        <span class="truncate font-medium">${doc.project_name}</span>
                    </div>
                ` : '';

                list.append(`
                    <div class="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition duration-200 flex flex-col justify-between group overflow-hidden">
                        <div class="p-5 flex-1">
                            <!-- Top Card Bar -->
                            <div class="flex items-center justify-between gap-2 mb-3">
                                <div class="flex items-center gap-1.5 flex-wrap">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold border ${badgeClass}">
                                        <i class="fas ${statusIcon} mr-1 text-[10px]"></i>
                                        ${statusText}
                                    </span>
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium border ${typeBadge}">
                                        <i class="fas ${typeIcon} mr-1 text-[9px]"></i>
                                        ${typeLabel}
                                    </span>
                                </div>
                                
                                <!-- Dropdown Menu -->
                                <div class="relative dropdown">
                                    <button onclick="toggleDropdown(event, '${doc.source}_${doc.id}')" class="p-1 px-2 text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-md transition" title="Mais opções">
                                        <i class="fas fa-ellipsis-v"></i>
                                    </button>
                                    <div id="dropdown-${doc.source}_${doc.id}" class="dropdown-menu hidden absolute right-0 mt-2 w-52 bg-white border border-gray-200 rounded-xl shadow-xl z-20 overflow-hidden py-1">
                                        <p class="px-3.5 py-1.5 text-[10px] font-bold text-gray-400 uppercase tracking-wider">Ações</p>
                                        <button onclick="copyProposalLink('${publicLink}')" class="flex items-center w-full px-3.5 py-2 text-xs text-gray-700 hover:bg-gray-50">
                                            <i class="fas fa-link w-5 text-gray-400"></i> Copiar Link Público
                                        </button>
                                        <a href="${publicLink}" target="_blank" class="flex items-center w-full px-3.5 py-2 text-xs text-gray-700 hover:bg-gray-50">
                                            <i class="fas fa-external-link-alt w-5 text-gray-400"></i> Abrir Proposta Pública
                                        </a>
                                        <a href="${editUrl}" class="flex items-center w-full px-3.5 py-2 text-xs text-gray-700 hover:bg-gray-50">
                                            <i class="fas fa-edit w-5 text-gray-400"></i> Editar Conteúdo
                                        </a>
                                        <button onclick="openSendEmailModal(${doc.id}, '${doc.source}', '${doc.title.replace(/'/g, "\\'")}', '${publicLink}')" class="flex items-center w-full px-3.5 py-2 text-xs text-gray-700 hover:bg-gray-50">
                                            <i class="fas fa-paper-plane w-5 text-gray-400"></i> Enviar por E-mail
                                        </button>

                                        <div class="border-t border-gray-100 my-1"></div>
                                        <p class="px-3.5 py-1.5 text-[10px] font-bold text-gray-400 uppercase tracking-wider">Alterar Status</p>
                                        <button onclick="updateProposalStatus(${doc.id}, 'draft', '${doc.source}')" class="flex items-center w-full px-3.5 py-1.5 text-xs text-slate-700 hover:bg-gray-50 ${st === 'draft' ? 'font-bold bg-slate-50' : ''}">
                                            <i class="fas fa-pen w-5 text-slate-400"></i> Rascunho
                                        </button>
                                        <button onclick="updateProposalStatus(${doc.id}, 'sent', '${doc.source}')" class="flex items-center w-full px-3.5 py-1.5 text-xs text-blue-700 hover:bg-gray-50 ${st === 'sent' ? 'font-bold bg-blue-50' : ''}">
                                            <i class="fas fa-paper-plane w-5 text-blue-400"></i> Enviada
                                        </button>
                                        <button onclick="updateProposalStatus(${doc.id}, 'accepted', '${doc.source}')" class="flex items-center w-full px-3.5 py-1.5 text-xs text-emerald-700 hover:bg-gray-50 ${st === 'accepted' ? 'font-bold bg-emerald-50' : ''}">
                                            <i class="fas fa-check-circle w-5 text-emerald-500"></i> Aceita
                                        </button>
                                        <button onclick="updateProposalStatus(${doc.id}, 'rejected', '${doc.source}')" class="flex items-center w-full px-3.5 py-1.5 text-xs text-rose-700 hover:bg-gray-50 ${st === 'rejected' ? 'font-bold bg-rose-50' : ''}">
                                            <i class="fas fa-times-circle w-5 text-rose-500"></i> Recusada
                                        </button>

                                        <div class="border-t border-gray-100 my-1"></div>
                                        <button onclick="deleteProposal(${doc.id}, '${doc.source}')" class="flex items-center w-full px-3.5 py-2 text-xs text-rose-600 hover:bg-rose-50">
                                            <i class="fas fa-trash-alt w-5 text-rose-400"></i> Excluir Proposta
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- Proposal Title -->
                            <a href="${editUrl}" class="block text-base font-bold text-gray-900 group-hover:text-blue-600 transition-colors line-clamp-2 mb-2 leading-snug" title="${doc.title}">
                                ${doc.title}
                            </a>

                            <!-- Target / Recipient -->
                            <div class="flex items-center text-xs text-gray-600">
                                <i class="fas ${typeIcon} mr-2 text-gray-400 shrink-0"></i>
                                <span class="truncate font-medium text-gray-800" title="${doc.target_name}">${doc.target_name}</span>
                            </div>

                            ${projectBadge}
                        </div>

                        <!-- Card Footer -->
                        <div class="bg-slate-50 px-5 py-3 border-t border-gray-100 flex items-center justify-between">
                            <div>
                                <span class="block text-[10px] text-gray-400 uppercase font-bold tracking-wider">Valor</span>
                                <span class="text-base font-black text-gray-900">${valFormatted}</span>
                            </div>

                            <!-- Quick Action Buttons -->
                            <div class="flex items-center gap-1.5">
                                <button onclick="copyProposalLink('${publicLink}')" class="w-8 h-8 rounded-lg bg-white border border-gray-200 text-gray-600 hover:bg-blue-50 hover:text-blue-600 hover:border-blue-200 flex items-center justify-center transition shadow-xs" title="Copiar Link">
                                    <i class="fas fa-link text-xs"></i>
                                </button>
                                <button onclick="openSendEmailModal(${doc.id}, '${doc.source}', '${doc.title.replace(/'/g, "\\'")}', '${publicLink}')" class="w-8 h-8 rounded-lg bg-white border border-gray-200 text-gray-600 hover:bg-blue-50 hover:text-blue-600 hover:border-blue-200 flex items-center justify-center transition shadow-xs" title="Enviar por E-mail">
                                    <i class="fas fa-paper-plane text-xs"></i>
                                </button>
                                <a href="${editUrl}" class="w-8 h-8 rounded-lg bg-white border border-gray-200 text-gray-600 hover:bg-blue-50 hover:text-blue-600 hover:border-blue-200 flex items-center justify-center transition shadow-xs" title="Editar Proposta">
                                    <i class="fas fa-pencil-alt text-xs"></i>
                                </a>
                                <a href="${publicLink}" target="_blank" class="w-8 h-8 rounded-lg bg-blue-600 text-white hover:bg-blue-700 flex items-center justify-center transition shadow-xs" title="Ver Link Público">
                                    <i class="fas fa-external-link-alt text-xs"></i>
                                </a>
                            </div>
                        </div>

                        <!-- Sub-footer date & origin -->
                        <div class="bg-gray-100/70 px-5 py-2 border-t border-gray-100 flex items-center justify-between text-[11px] text-gray-400">
                            <span><i class="far fa-calendar-alt mr-1"></i> ${date}</span>
                            <span class="font-medium text-gray-500">${sourceTag}</span>
                        </div>
                    </div>
                `);
            });
        }

        const proposalColorStyles = {
            slate: {
                dot: 'bg-slate-400',
                title: 'text-slate-700',
                colBg: 'bg-slate-100/80',
                border: 'border-slate-200',
                badgeBg: 'bg-slate-100 text-slate-600'
            },
            blue: {
                dot: 'bg-blue-500',
                title: 'text-blue-700',
                colBg: 'bg-blue-50/50',
                border: 'border-blue-200',
                badgeBg: 'bg-blue-50 text-blue-600'
            },
            emerald: {
                dot: 'bg-emerald-500',
                title: 'text-emerald-700',
                colBg: 'bg-emerald-50/50',
                border: 'border-emerald-200',
                badgeBg: 'bg-emerald-50 text-emerald-600'
            },
            green: {
                dot: 'bg-emerald-500',
                title: 'text-emerald-700',
                colBg: 'bg-emerald-50/50',
                border: 'border-emerald-200',
                badgeBg: 'bg-emerald-50 text-emerald-600'
            },
            rose: {
                dot: 'bg-rose-500',
                title: 'text-rose-700',
                colBg: 'bg-rose-50/50',
                border: 'border-rose-200',
                badgeBg: 'bg-rose-50 text-rose-600'
            },
            red: {
                dot: 'bg-rose-500',
                title: 'text-rose-700',
                colBg: 'bg-rose-50/50',
                border: 'border-rose-200',
                badgeBg: 'bg-rose-50 text-rose-600'
            },
            purple: {
                dot: 'bg-purple-500',
                title: 'text-purple-700',
                colBg: 'bg-purple-50/50',
                border: 'border-purple-200',
                badgeBg: 'bg-purple-50 text-purple-600'
            },
            orange: {
                dot: 'bg-orange-500',
                title: 'text-orange-700',
                colBg: 'bg-orange-50/50',
                border: 'border-orange-200',
                badgeBg: 'bg-orange-50 text-orange-600'
            },
            amber: {
                dot: 'bg-amber-400',
                title: 'text-amber-700',
                colBg: 'bg-amber-50/50',
                border: 'border-amber-200',
                badgeBg: 'bg-amber-50 text-amber-700'
            },
            yellow: {
                dot: 'bg-amber-400',
                title: 'text-amber-700',
                colBg: 'bg-amber-50/50',
                border: 'border-amber-200',
                badgeBg: 'bg-amber-50 text-amber-700'
            },
            cyan: {
                dot: 'bg-cyan-500',
                title: 'text-cyan-700',
                colBg: 'bg-cyan-50/50',
                border: 'border-cyan-200',
                badgeBg: 'bg-cyan-50 text-cyan-600'
            },
            indigo: {
                dot: 'bg-indigo-500',
                title: 'text-indigo-700',
                colBg: 'bg-indigo-50/50',
                border: 'border-indigo-200',
                badgeBg: 'bg-indigo-50 text-indigo-600'
            }
        };

        function getProposalColumnStyle(color) {
            return proposalColorStyles[color] || proposalColorStyles['blue'];
        }

        function getStatusLabel(st) {
            const col = (proposalKanbanColumns || []).find(c => (c.key_name || '').toLowerCase() === (st || '').toLowerCase());
            if (col) return col.label;
            const fallback = {
                'draft': 'Rascunho', 'sent': 'Enviada', 'accepted': 'Aceita', 'rejected': 'Recusada'
            };
            return fallback[st] || st;
        }

        function renderProposalKanbanCard(doc) {
            const st = (doc.status || 'draft').toLowerCase();
            const date = new Date(doc.created_at).toLocaleDateString('pt-BR');
            const valFormatted = formatCurrency(doc.value);
            const isLead = doc.target_type === 'lead';
            const typeIcon = isLead ? 'fa-user-clock' : 'fa-building';
            const typeLabel = isLead ? 'Lead' : 'Cliente';
            const typeBadge = isLead 
                ? 'bg-amber-50 text-amber-700 border-amber-200' 
                : 'bg-indigo-50 text-indigo-700 border-indigo-200';

            const publicLink = window.location.origin + '/view_document.php?h=' + doc.hash;
            const editUrl = doc.edit_url || `document_edit.php?id=${doc.id}`;

            const projectBadge = doc.project_name ? `
                <div class="mt-1.5 flex items-center text-[11px] text-gray-500 bg-slate-100 px-2 py-0.5 rounded truncate max-w-full" title="Projeto: ${escapeHtml(doc.project_name)}">
                    <i class="fas fa-folder-open text-gray-400 mr-1 shrink-0"></i>
                    <span class="truncate">${escapeHtml(doc.project_name)}</span>
                </div>
            ` : '';

            return `
                <div class="kanban-card bg-white p-3.5 rounded-xl border border-gray-200 shadow-sm hover:shadow-md transition select-none group"
                     draggable="true"
                     id="kanban_card_${doc.source}_${doc.id}"
                     data-id="${doc.id}"
                     data-source="${doc.source}"
                     data-status="${st}"
                     ondragstart="handleKanbanDragStart(event, ${doc.id}, '${doc.source}', '${st}')"
                     ondragend="handleKanbanDragEnd(event)">
                    
                    <div class="flex items-center justify-between gap-1 mb-2">
                        <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-semibold border ${typeBadge}">
                            <i class="fas ${typeIcon} mr-1 text-[8px]"></i>
                            ${typeLabel}
                        </span>
                        <span class="text-[11px] text-gray-400 flex items-center">
                            <i class="far fa-calendar-alt mr-1"></i> ${date}
                        </span>
                    </div>

                    <a href="${editUrl}" class="block text-xs font-bold text-gray-900 group-hover:text-blue-600 transition line-clamp-2 leading-snug mb-1.5" title="${escapeHtml(doc.title)}">
                        ${escapeHtml(doc.title)}
                    </a>

                    <div class="flex items-center text-[11px] text-gray-600 truncate mb-1" title="${escapeHtml(doc.target_name)}">
                        <i class="fas fa-user-circle mr-1.5 text-gray-400 shrink-0"></i>
                        <span class="truncate font-medium">${escapeHtml(doc.target_name)}</span>
                    </div>

                    ${projectBadge}

                    <div class="mt-3 pt-2.5 border-t border-gray-100 flex items-center justify-between">
                        <div>
                            <span class="text-xs font-black text-gray-900">${valFormatted}</span>
                        </div>
                        <div class="flex items-center gap-1 opacity-80 group-hover:opacity-100 transition">
                            <button type="button" onclick="copyProposalLink('${publicLink}')" class="p-1.5 text-gray-400 hover:text-blue-600 rounded hover:bg-gray-100" title="Copiar Link">
                                <i class="fas fa-link text-xs"></i>
                            </button>
                            <a href="${editUrl}" class="p-1.5 text-gray-400 hover:text-blue-600 rounded hover:bg-gray-100" title="Editar">
                                <i class="fas fa-pencil-alt text-xs"></i>
                            </a>
                            <a href="${publicLink}" target="_blank" class="p-1.5 text-gray-400 hover:text-blue-600 rounded hover:bg-gray-100" title="Abrir Link Público">
                                <i class="fas fa-external-link-alt text-xs"></i>
                            </a>
                        </div>
                    </div>
                </div>
            `;
        }

        function renderKanbanView(docs) {
            const board = $('#kanbanBoard');
            board.empty();

            if (!proposalKanbanColumns || proposalKanbanColumns.length === 0) {
                proposalKanbanColumns = [
                    { id: 1, key_name: 'draft', label: 'Rascunho', color: 'slate', is_system: 1, is_visible: 1, position: 1 },
                    { id: 2, key_name: 'sent', label: 'Enviada', color: 'blue', is_system: 1, is_visible: 1, position: 2 },
                    { id: 3, key_name: 'accepted', label: 'Aceita', color: 'emerald', is_system: 1, is_visible: 1, position: 3 },
                    { id: 4, key_name: 'rejected', label: 'Recusada', color: 'rose', is_system: 1, is_visible: 1, position: 4 }
                ];
            }

            const visibleCols = proposalKanbanColumns.filter(c => c.is_visible == 1);

            if (visibleCols.length === 0) {
                board.html(`
                    <div class="w-full p-12 text-center bg-white rounded-2xl border border-dashed border-gray-300">
                        <i class="fas fa-columns text-3xl text-gray-300 mb-3"></i>
                        <h4 class="text-sm font-bold text-gray-700">Todas as colunas estão ocultas</h4>
                        <p class="text-xs text-gray-500 mt-1">Clique em "Colunas" no topo para reexibir suas etapas do pipeline.</p>
                        <button type="button" onclick="openProposalColumnsModal()" class="mt-4 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-semibold shadow-xs">
                            Gerenciar Colunas
                        </button>
                    </div>
                `);
                return;
            }

            visibleCols.forEach(col => {
                const colDocs = docs.filter(d => (d.status || 'draft').toLowerCase() === col.key_name.toLowerCase());
                const count = colDocs.length;
                let sum = 0;
                colDocs.forEach(d => { sum += (parseFloat(d.value) || 0); });

                const style = getProposalColumnStyle(col.color);

                let cardsHtml = '';
                if (count === 0) {
                    cardsHtml = `
                        <div class="h-24 flex items-center justify-center text-xs text-gray-400 border border-dashed border-gray-200/80 rounded-lg">
                            Nenhuma proposta
                        </div>
                    `;
                } else {
                    cardsHtml = colDocs.map(doc => renderProposalKanbanCard(doc)).join('');
                }

                const colHtml = `
                    <div class="flex-1 min-w-[270px] max-w-[340px] ${style.colBg} rounded-xl border ${style.border} flex flex-col max-h-[calc(100vh-280px)]" id="col-wrapper-${col.key_name}">
                        <div class="p-3.5 bg-white border-b ${style.border} rounded-t-xl sticky top-0 z-10 flex items-center justify-between">
                            <div class="flex items-center gap-2 min-w-0 pr-1">
                                <span class="w-2.5 h-2.5 rounded-full ${style.dot} shrink-0"></span>
                                <h3 class="font-bold text-xs uppercase tracking-wider ${style.title} truncate" title="${escapeHtml(col.label)}">${escapeHtml(col.label)}</h3>
                            </div>
                            <div class="flex items-center gap-1.5 shrink-0">
                                <span class="text-xs font-bold ${style.badgeBg} px-2 py-0.5 rounded-full" id="kanban-count-${col.key_name}">${count}</span>
                                <span class="text-[11px] text-gray-400 font-medium" id="kanban-sum-${col.key_name}">${formatCurrency(sum)}</span>
                                
                                <div class="relative dropdown">
                                    <button type="button" onclick="toggleProposalColumnMenu(event, '${col.key_name}')" class="p-1 text-gray-400 hover:text-gray-700 rounded hover:bg-gray-50 transition" title="Opções da coluna">
                                        <i class="fas fa-ellipsis-v text-xs"></i>
                                    </button>
                                    <div id="menu-prop-col-${col.key_name}" class="hidden absolute right-0 mt-1 w-44 bg-white rounded-xl shadow-lg border border-gray-200 py-1 z-30 text-xs">
                                        <button type="button" onclick="quickHideProposalColumn('${col.key_name}')" class="w-full text-left px-3 py-2 text-gray-700 hover:bg-gray-50 flex items-center gap-2">
                                            <i class="fas fa-eye-slash text-gray-400"></i> Ocultar Coluna
                                        </button>
                                        ${!col.is_system ? `
                                            <button type="button" onclick="openEditProposalColumnModal('${col.key_name}', '${escapeHtml(col.label).replace(/'/g, "\\'")}', '${col.color}')" class="w-full text-left px-3 py-2 text-gray-700 hover:bg-gray-50 flex items-center gap-2">
                                                <i class="fas fa-pencil-alt text-gray-400"></i> Editar Coluna
                                            </button>
                                            <div class="border-t border-gray-100 my-1"></div>
                                            <button type="button" onclick="promptDeleteProposalColumn('${col.key_name}', '${escapeHtml(col.label).replace(/'/g, "\\'")}', ${count})" class="w-full text-left px-3 py-2 text-red-600 hover:bg-red-50 flex items-center gap-2">
                                                <i class="fas fa-trash-alt text-red-400"></i> Excluir Coluna
                                            </button>
                                        ` : ''}
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="p-3 flex-1 overflow-y-auto space-y-3 kanban-col-body min-h-[160px] transition"
                             data-status="${col.key_name}"
                             ondrop="handleKanbanDrop(event)"
                             ondragover="handleKanbanDragOver(event)"
                             ondragleave="handleKanbanDragLeave(event)"
                             id="kanban-col-${col.key_name}">
                            ${cardsHtml}
                        </div>

                        <div class="p-2 border-t ${style.border} bg-white/60 rounded-b-xl">
                            <button onclick="openNewProposalModal()" class="w-full py-1.5 text-xs font-medium text-gray-500 hover:text-blue-600 hover:bg-blue-50/80 rounded dashed border border-gray-300 hover:border-blue-300 transition-colors">
                                + Adicionar
                            </button>
                        </div>
                    </div>
                `;

                board.append(colHtml);
            });
        }

        // ==========================================
        // GERENCIADOR DE COLUNAS DO FUNIL DE PROPOSTAS
        // ==========================================

        function toggleProposalColumnMenu(e, keyName) {
            if (e) {
                e.stopPropagation();
                e.preventDefault();
            }
            const menu = document.getElementById(`menu-prop-col-${keyName}`);
            if (!menu) return;
            const isHidden = menu.classList.contains('hidden');
            closeAllProposalColumnMenus();
            if (isHidden) {
                menu.classList.remove('hidden');
            }
        }

        function closeAllProposalColumnMenus() {
            document.querySelectorAll('[id^="menu-prop-col-"]').forEach(m => m.classList.add('hidden'));
        }

        function openProposalColumnsModal() {
            closeAllProposalColumnMenus();
            renderProposalColumnsManagerList();
            resetProposalColumnForm();
            document.getElementById('modalProposalColumns').classList.remove('hidden');
        }

        function closeProposalColumnsModal() {
            document.getElementById('modalProposalColumns').classList.add('hidden');
        }

        function renderProposalColumnsManagerList() {
            const list = document.getElementById('proposalColumnsList');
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

            const columns = proposalKanbanColumns || [];
            if (columns.length === 0) {
                list.innerHTML = '<p class="text-xs text-gray-500 text-center py-4">Nenhuma coluna configurada.</p>';
                return;
            }

            list.innerHTML = columns.map(col => {
                const dot = colorDots[col.color] || 'bg-blue-500';
                const isVisible = col.is_visible == 1;
                const count = (allProposals || []).filter(p => (p.status || '').toLowerCase() === col.key_name.toLowerCase()).length;

                return `
                    <div class="flex items-center justify-between p-2.5 rounded-xl border ${isVisible ? 'border-gray-200 bg-white shadow-2xs' : 'border-gray-100 bg-gray-50 opacity-60'} hover:border-blue-300 transition gap-3">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="w-3 h-3 rounded-full ${dot} shrink-0"></span>
                            <div class="min-w-0">
                                <span class="text-xs font-bold text-gray-800 truncate block">${escapeHtml(col.label)}</span>
                                <span class="text-[10px] text-gray-400">${count} proposta(s) • ${col.is_system ? 'Etapa padrão' : 'Personalizada'}</span>
                            </div>
                        </div>

                        <div class="flex items-center gap-2.5 shrink-0">
                            <label class="inline-flex items-center cursor-pointer" title="${isVisible ? 'Clique para ocultar esta coluna' : 'Clique para exibir esta coluna'}">
                                <input type="checkbox" ${isVisible ? 'checked' : ''} onchange="toggleProposalColumnVisibility('${col.key_name}', this.checked)" class="sr-only peer">
                                <div class="w-8 h-4 bg-gray-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-3 after:w-3 after:transition-all peer-checked:bg-blue-600 relative"></div>
                                <span class="ml-1.5 text-[11px] font-medium text-gray-600 select-none">${isVisible ? 'Visível' : 'Oculta'}</span>
                            </label>

                            ${!col.is_system ? `
                                <button type="button" onclick="editProposalColumnInForm('${col.key_name}', '${escapeHtml(col.label).replace(/'/g, "\\'")}', '${col.color}')" class="p-1.5 text-gray-400 hover:text-blue-600 rounded-lg hover:bg-gray-100 transition" title="Editar nome/cor">
                                    <i class="fas fa-pencil-alt text-xs"></i>
                                </button>
                                <button type="button" onclick="promptDeleteProposalColumn('${col.key_name}', '${escapeHtml(col.label).replace(/'/g, "\\'")}', ${count})" class="p-1.5 text-gray-400 hover:text-red-600 rounded-lg hover:bg-red-50 transition" title="Excluir coluna">
                                    <i class="fas fa-trash-alt text-xs"></i>
                                </button>
                            ` : ''}
                        </div>
                    </div>
                `;
            }).join('');
        }

        async function toggleProposalColumnVisibility(keyName, isVisible) {
            const col = (proposalKanbanColumns || []).find(c => c.key_name === keyName);
            if (col) {
                col.is_visible = isVisible ? 1 : 0;
            }
            renderProposalColumnsManagerList();
            populateStatusFilter();
            renderFilteredProposals();

            try {
                await fetch('api_documents.php?action=toggle_kanban_column_visibility', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ key_name: keyName, is_visible: isVisible ? 1 : 0 })
                });
            } catch (err) {
                console.error('Erro ao atualizar visibilidade da coluna:', err);
            }
        }

        async function quickHideProposalColumn(keyName) {
            closeAllProposalColumnMenus();
            const col = (proposalKanbanColumns || []).find(c => c.key_name === keyName);
            if (!col) return;

            Swal.fire({
                title: 'Ocultar coluna?',
                text: `A coluna "${col.label}" será ocultada do Funil de Propostas. Você poderá reexibi-la quando quiser no botão "Colunas".`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#2563eb',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Sim, ocultar',
                cancelButtonText: 'Cancelar'
            }).then(async (result) => {
                if (result.isConfirmed) {
                    await toggleProposalColumnVisibility(keyName, false);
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

        function openEditProposalColumnModal(keyName, label, color) {
            closeAllProposalColumnMenus();
            openProposalColumnsModal();
            editProposalColumnInForm(keyName, label, color);
        }

        function editProposalColumnInForm(keyName, label, color) {
            $('#proposalColumnFormTitle').text('Editar Coluna');
            $('#proposalColumnFormKey').val(keyName);
            $('#proposalColumnFormLabel').val(label);
            selectProposalColumnColor(color || 'blue');
            $('#btnSaveProposalColumnText').text('Salvar Alterações');
            $('#btnCancelEditProposalColumn').removeClass('hidden');
            $('#proposalColumnFormLabel').focus();
        }

        function resetProposalColumnForm() {
            $('#proposalColumnFormTitle').text('Criar Nova Coluna');
            $('#proposalColumnFormKey').val('');
            $('#proposalColumnFormLabel').val('');
            selectProposalColumnColor('blue');
            $('#btnSaveProposalColumnText').text('Adicionar');
            $('#btnCancelEditProposalColumn').addClass('hidden');
        }

        function selectProposalColumnColor(color) {
            $('#proposalColumnFormColor').val(color);
            $('.prop-color-btn').removeClass('ring-2 ring-offset-2 ring-blue-500 ring-emerald-500 ring-amber-400 ring-purple-500 ring-rose-500 ring-cyan-500 ring-indigo-500 ring-slate-400');
            const ringColor = color === 'amber' ? 'ring-amber-400' : (color === 'slate' ? 'ring-slate-400' : `ring-${color}-500`);
            $(`.prop-color-btn[data-color="${color}"]`).addClass(`ring-2 ring-offset-2 ${ringColor}`);
        }

        function saveProposalColumn(e) {
            e.preventDefault();
            const key = $('#proposalColumnFormKey').val().trim();
            const label = $('#proposalColumnFormLabel').val().trim();
            const color = $('#proposalColumnFormColor').val().trim() || 'blue';

            if (!label) return;

            const isEdit = Boolean(key);
            const action = isEdit ? 'update_kanban_column' : 'create_kanban_column';
            const payload = isEdit ? { key_name: key, label: label, color: color } : { label: label, color: color };

            $('#btnSaveProposalColumn').prop('disabled', true);

            $.ajax({
                url: `api_documents.php?action=${action}`,
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify(payload),
                success: function(res) {
                    $('#btnSaveProposalColumn').prop('disabled', false);
                    if (res.success) {
                        resetProposalColumnForm();
                        $.get('api_documents.php?action=get_kanban_columns', function(colRes) {
                            if (colRes.success && Array.isArray(colRes.columns)) {
                                proposalKanbanColumns = colRes.columns;
                                renderProposalColumnsManagerList();
                                populateStatusFilter();
                                renderFilteredProposals();
                            }
                        }, 'json');

                        const Toast = Swal.mixin({
                            toast: true,
                            position: 'top-end',
                            showConfirmButton: false,
                            timer: 2000,
                            timerProgressBar: true
                        });
                        Toast.fire({
                            icon: 'success',
                            title: res.message || (isEdit ? 'Coluna atualizada!' : 'Coluna criada com sucesso!')
                        });
                    } else {
                        Swal.fire('Erro', res.message || 'Falha ao salvar coluna', 'error');
                    }
                },
                error: function() {
                    $('#btnSaveProposalColumn').prop('disabled', false);
                    Swal.fire('Erro', 'Falha na conexão ao salvar coluna', 'error');
                }
            });
        }

        function promptDeleteProposalColumn(keyName, label, count) {
            closeAllProposalColumnMenus();
            let text = `Tem certeza que deseja excluir a coluna "${label}"?`;
            if (count > 0) {
                text += ` Existem ${count} proposta(s) nesta coluna que serão movidas automaticamente para "Rascunho".`;
            }

            Swal.fire({
                title: 'Excluir coluna?',
                text: text,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Sim, excluir',
                cancelButtonText: 'Cancelar'
            }).then(async (result) => {
                if (result.isConfirmed) {
                    try {
                        const res = await $.ajax({
                            url: 'api_documents.php?action=delete_kanban_column',
                            method: 'POST',
                            contentType: 'application/json',
                            data: JSON.stringify({ key_name: keyName, fallback_status: 'draft' })
                        });

                        if (res.success) {
                            Swal.fire('Excluída!', res.message || 'Coluna excluída com sucesso.', 'success');
                            loadProposals();
                        } else {
                            Swal.fire('Erro', res.message || 'Falha ao excluir coluna', 'error');
                        }
                    } catch (err) {
                        Swal.fire('Erro', 'Falha na conexão ao excluir coluna', 'error');
                    }
                }
            });
        }

        // --- Drag and Drop for Kanban ---
        function handleKanbanDragStart(e, id, source, currentStatus) {
            draggedProposal = { id: id, source: source, currentStatus: currentStatus };
            e.dataTransfer.setData('text/plain', JSON.stringify(draggedProposal));
            e.dataTransfer.effectAllowed = 'move';
            $(e.target).addClass('dragging');
        }

        function handleKanbanDragEnd(e) {
            $(e.target).removeClass('dragging');
            $('.kanban-col-body').removeClass('drag-over');
            draggedProposal = null;
        }

        function handleKanbanDragOver(e) {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            const col = $(e.target).closest('.kanban-col-body');
            if (col.length) {
                col.addClass('drag-over');
            }
        }

        function handleKanbanDragLeave(e) {
            const col = $(e.target).closest('.kanban-col-body');
            const related = e.relatedTarget ? $(e.relatedTarget).closest('.kanban-col-body') : null;
            if (col.length && (!related || related[0] !== col[0])) {
                col.removeClass('drag-over');
            }
        }

        function handleKanbanDrop(e) {
            e.preventDefault();
            const col = $(e.target).closest('.kanban-col-body');
            $('.kanban-col-body').removeClass('drag-over');
            if (!col.length) return;

            const newStatus = col.data('status');
            let data = null;
            try {
                data = JSON.parse(e.dataTransfer.getData('text/plain'));
            } catch (err) {
                data = draggedProposal;
            }

            if (!data || !data.id || data.currentStatus === newStatus) {
                return;
            }

            const docId = data.id;
            const docSource = data.source;
            const oldStatus = data.currentStatus;

            // Optimistic update in local state
            const targetDoc = allProposals.find(d => d.id == docId && d.source == docSource);
            if (targetDoc) {
                targetDoc.status = newStatus;
                updateKPIs(allProposals);
                renderFilteredProposals();
            }

            const statusLabels = {
                'draft': 'Rascunho', 'sent': 'Enviada', 'accepted': 'Aceita', 'rejected': 'Recusada'
            };

            $.ajax({
                url: 'api_documents.php?action=update',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ id: docId, status: newStatus, source: docSource }),
                success: function(res) {
                    if (res.success) {
                        const Toast = Swal.mixin({
                            toast: true,
                            position: 'top-end',
                            showConfirmButton: false,
                            timer: 2000,
                            timerProgressBar: true
                        });
                        Toast.fire({
                            icon: 'success',
                            title: `Movida para ${getStatusLabel(newStatus)}`
                        });
                    } else {
                        // Revert on error
                        if (targetDoc) targetDoc.status = oldStatus;
                        updateKPIs(allProposals);
                        renderFilteredProposals();
                        Swal.fire('Erro', res.message || 'Falha ao mover proposta', 'error');
                    }
                },
                error: function() {
                    if (targetDoc) targetDoc.status = oldStatus;
                    updateKPIs(allProposals);
                    renderFilteredProposals();
                    Swal.fire('Erro', 'Falha na conexão ao mover proposta', 'error');
                }
            });
        }

        function copyProposalLink(link) {
            $('.dropdown-menu').addClass('hidden');
            navigator.clipboard.writeText(link).then(() => {
                const Toast = Swal.mixin({
                    toast: true,
                    position: 'top-end',
                    showConfirmButton: false,
                    timer: 2000,
                    timerProgressBar: true
                });
                Toast.fire({
                    icon: 'success',
                    title: 'Link copiado com sucesso!'
                });
            });
        }

        function toggleDropdown(e, key) {
            e.stopPropagation();
            $('.dropdown-menu').not(`#dropdown-${key}`).addClass('hidden');
            $(`#dropdown-${key}`).toggleClass('hidden');
        }

        function updateProposalStatus(id, newStatus, source) {
            $('.dropdown-menu').addClass('hidden');
            const statusLabels = {
                'draft': 'Rascunho', 'sent': 'Enviada', 'accepted': 'Aceita', 'rejected': 'Recusada'
            };

            $.ajax({
                url: 'api_documents.php?action=update',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ id: id, status: newStatus, source: source }),
                success: function(res) {
                    if (res.success) {
                        const Toast = Swal.mixin({
                            toast: true,
                            position: 'top-end',
                            showConfirmButton: false,
                            timer: 2500,
                            timerProgressBar: true
                        });
                        Toast.fire({
                            icon: 'success',
                            title: `Status atualizado para ${statusLabels[newStatus] || newStatus}`
                        });
                        loadProposals();
                    } else {
                        Swal.fire('Erro', res.message || 'Falha ao atualizar status', 'error');
                    }
                },
                error: function() {
                    Swal.fire('Erro', 'Falha na conexão com o servidor', 'error');
                }
            });
        }

        function deleteProposal(id, source) {
            $('.dropdown-menu').addClass('hidden');
            Swal.fire({
                title: 'Excluir Proposta?',
                text: 'Tem certeza que deseja excluir esta proposta? Esta ação é irreversível.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Sim, excluir',
                cancelButtonText: 'Cancelar',
                customClass: {
                    confirmButton: 'rounded-lg px-4 py-2 font-medium',
                    cancelButton: 'rounded-lg px-4 py-2 font-medium'
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    $.ajax({
                        url: 'api_documents.php?action=delete',
                        method: 'POST',
                        contentType: 'application/json',
                        data: JSON.stringify({ id: id, source: source }),
                        success: function(res) {
                            if (res.success) {
                                Swal.fire({
                                    title: 'Excluída!',
                                    text: 'A proposta foi removida.',
                                    icon: 'success',
                                    timer: 1500,
                                    showConfirmButton: false
                                });
                                loadProposals();
                            } else {
                                Swal.fire('Erro', res.message || 'Falha ao excluir proposta', 'error');
                            }
                        },
                        error: function() {
                            Swal.fire('Erro', 'Falha de comunicação com o servidor', 'error');
                        }
                    });
                }
            });
        }

        function openSendEmailModal(id, source, title, link) {
            $('.dropdown-menu').addClass('hidden');
            $('#sendEmailDocId').val(id);
            $('#sendEmailDocSource').val(source);
            $('#sendEmailDocLink').val(link);
            $('#sendEmailDocTitle').text(title);
            $('#sendEmailLinkPreview').val(link);
            $('#sendEmailRecipient').val('');

            // Pre-fetch target email
            $.get('api_documents.php', { action: 'get_target_email', id: id, source: source }, function(res) {
                if (res.success && res.email) {
                    $('#sendEmailRecipient').val(res.email);
                }
            }, 'json');

            $('#modalSendEmail').removeClass('hidden');
        }

        function closeSendEmailModal() {
            $('#modalSendEmail').addClass('hidden');
        }

        function submitSendEmail(e) {
            e.preventDefault();
            const id = $('#sendEmailDocId').val();
            const source = $('#sendEmailDocSource').val();
            const link = $('#sendEmailDocLink').val();
            const email = $('#sendEmailRecipient').val();

            if (!email) {
                Swal.fire('Atenção', 'Informe o endereço de e-mail.', 'warning');
                return;
            }

            const btnText = $('#btnSendEmailText');
            const btnLoading = $('#btnSendEmailLoading');
            const submitBtn = $('#btnSubmitSendEmail');

            btnText.text('Enviando...');
            btnLoading.removeClass('hidden');
            submitBtn.prop('disabled', true);

            $.ajax({
                url: 'api_documents.php?action=send_email',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ id: id, source: source, email: email, link: link }),
                success: function(res) {
                    btnText.text('Enviar Agora');
                    btnLoading.addClass('hidden');
                    submitBtn.prop('disabled', false);

                    if (res.success) {
                        closeSendEmailModal();
                        Swal.fire({
                            title: 'E-mail enviado!',
                            text: 'A proposta foi enviada com sucesso.',
                            icon: 'success',
                            timer: 2000,
                            showConfirmButton: false
                        });
                        loadProposals();
                    } else {
                        Swal.fire('Erro', res.message || 'Falha ao enviar e-mail', 'error');
                    }
                },
                error: function(xhr) {
                    btnText.text('Enviar Agora');
                    btnLoading.addClass('hidden');
                    submitBtn.prop('disabled', false);
                    Swal.fire('Erro', 'Falha ao enviar e-mail.', 'error');
                }
            });
        }

        function loadTemplates() {
            $.get('api_documents.php?action=list_templates&type=proposal', function(response) {
                if (response.success && Array.isArray(response.templates)) {
                    const select = $('#templateSelect');
                    select.empty();
                    select.append('<option value="">Selecione um modelo base...</option>');
                    response.templates.forEach(tpl => {
                        select.append(`<option value="${tpl.id}">${tpl.name}</option>`);
                    });
                }
            }, 'json');
        }

        function openNewProposalModal() {
            $('#modalNewProposal').removeClass('hidden');
        }

        function closeNewProposalModal() {
            $('#modalNewProposal').addClass('hidden');
        }

        function createProposal(e) {
            e.preventDefault();
            
            const targetId = $('#targetId').val();
            const templateId = $('#templateSelect').val();
            const targetType = $('input[name="target_type"]:checked').val();
            
            if (!targetId) {
                Swal.fire('Atenção', `Selecione um ${targetType === 'lead' ? 'Lead' : 'Cliente'}.`, 'warning');
                return;
            }
            if (!templateId) {
                Swal.fire('Atenção', 'Selecione um modelo base de proposta.', 'warning');
                return;
            }

            const text = $('#btnCreateText');
            const load = $('#btnCreateLoading');
            const btn = $(e.target).find('button[type="submit"]');

            text.text('Criando...');
            load.removeClass('hidden');
            btn.prop('disabled', true);

            const data = {
                type: 'proposal',
                template_id: templateId,
                target_type: targetType,
                target_id: targetId
            };

            $.ajax({
                url: 'api_documents.php?action=create',
                method: 'POST',
                data: JSON.stringify(data),
                contentType: 'application/json',
                success: function(res) {
                    if (res.success) {
                        window.location.href = 'document_edit.php?id=' + res.id;
                    } else {
                        Swal.fire('Erro', res.message || 'Falha ao criar proposta', 'error');
                        resetBtn();
                    }
                },
                error: function() {
                    Swal.fire('Erro', 'Falha na conexão com o servidor.', 'error');
                    resetBtn();
                }
            });
            
            function resetBtn() {
                text.text('Criar Proposta');
                load.addClass('hidden');
                btn.prop('disabled', false);
            }
        }
    </script>
</body>
</html>
