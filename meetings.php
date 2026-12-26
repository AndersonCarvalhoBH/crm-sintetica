<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
require_once __DIR__ . '/config/database.php';
$pdo = Database::getInstance()->getConnection();
require_once __DIR__ . '/config/permissions.php';

$pageTitle = "Reuniões e Compromissos";
$activeMenu = 'meetings';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $pageTitle ?> - SINTETICA CRM</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }
        .custom-scrollbar::-webkit-scrollbar { width: 6px; }
        .custom-scrollbar::-webkit-scrollbar-track { background: #f1f1f1; }
        .custom-scrollbar::-webkit-scrollbar-thumb { background: #888; border-radius: 10px; }
        .custom-scrollbar::-webkit-scrollbar-thumb:hover { background: #555; }
        .card-meeting:hover { transform: translateY(-2px); transition: all 0.3s ease; }
        .kanban-col-body.drag-over {
            background-color: rgba(59, 130, 246, 0.08);
            border: 2px dashed #3b82f6 !important;
            border-radius: 12px;
        }
        .kanban-card.dragging {
            opacity: 0.4;
            transform: scale(0.98);
        }
        .kanban-card {
            cursor: grab;
        }
        .kanban-card:active {
            cursor: grabbing;
        }
    </style>
</head>
<body class="flex h-screen overflow-hidden">

    <?php include __DIR__ . '/partials/admin_sidebar.php'; ?>

    <main class="flex-1 flex flex-col h-full overflow-hidden">
        
        <!-- Mobile Header -->
        <header class="lg:hidden bg-white border-b border-gray-200 h-16 flex items-center justify-between px-4 shrink-0 top-0 sticky z-20">
            <button onclick="window.toggleSidebar()" class="text-gray-500 hover:text-gray-700 focus:outline-none p-2 rounded-md">
                <i class="fas fa-bars text-xl"></i>
            </button>
            <div class="flex items-center">
                 <img src="uploads/settings/<?= $logo ?>" class="h-8 w-auto" alt="Logo">
            </div>
            <div class="w-10"></div> <!-- Spacer -->
        </header>

        <!-- Header (Desktop) -->
        <header class="hidden lg:flex bg-white border-b border-gray-200 px-8 py-4 items-center justify-between">
            <div>
                <h1 class="text-2xl font-bold text-gray-800">Compromissos</h1>
                <p class="text-sm text-gray-500">Gerencie todas as suas reuniões e calls agendadas</p>
            </div>
            <div class="flex items-center space-x-3">
                <!-- View Switcher (Lista vs Kanban) -->
                <div class="flex items-center gap-1 bg-gray-100 p-1 rounded-lg border border-gray-200 shadow-xs">
                    <button type="button" onclick="setViewMode('list')" id="btnViewList" class="px-3 py-1.5 text-xs font-semibold rounded-md transition text-blue-600 bg-white shadow-xs flex items-center gap-1.5">
                        <i class="fas fa-th-list text-xs"></i> Lista
                    </button>
                    <button type="button" onclick="setViewMode('kanban')" id="btnViewKanban" class="px-3 py-1.5 text-xs font-semibold rounded-md transition text-gray-600 hover:text-gray-900 flex items-center gap-1.5">
                        <i class="fas fa-columns text-xs"></i> Kanban
                    </button>
                </div>

                <!-- Botão Gerenciar Colunas -->
                <button type="button" onclick="openMeetingColumnsModal()" class="px-3.5 py-1.5 bg-white border border-gray-200 text-gray-700 hover:text-blue-600 hover:bg-gray-50 rounded-lg text-xs font-semibold shadow-xs transition flex items-center justify-center gap-1.5 shrink-0" title="Gerenciar colunas do Funil">
                    <i class="fas fa-sliders-h text-gray-400"></i>
                    <span>Colunas</span>
                </button>

                <button onclick="window.showModalAgendarReuniao()" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition text-sm font-medium flex items-center gap-2 shadow-lg shadow-blue-500/30">
                    <i class="fas fa-plus"></i> Agendar Reunião
                </button>
                <button onclick="loadMeetings()" class="p-2 text-gray-400 hover:text-gray-600 transition" title="Recarregar">
                    <i class="fas fa-sync-alt"></i>
                </button>
            </div>
        </header>

        <!-- Main Content -->
        <div class="flex-1 overflow-y-auto p-8 custom-scrollbar">
            
            <!-- Welcome Alert (like Perfex) -->
            <div class="bg-blue-50 border-l-4 border-blue-500 p-4 mb-8 rounded-r-lg shadow-sm flex justify-between items-center">
                <div class="flex items-center">
                    <div class="bg-blue-100 p-2 rounded-full mr-4 text-blue-600">
                        <i class="far fa-calendar-alt text-lg"></i>
                    </div>
                    <div>
                        <p class="text-blue-800 font-semibold" id="welcomeMsg">Carregando seus compromissos...</p>
                    </div>
                </div>
                <div class="text-xs font-bold text-blue-500 bg-white px-3 py-1 rounded-full shadow-sm border border-blue-100">
                    <?= date('d/m/Y') ?>
                </div>
            </div>

            <!-- Stats Grid -->
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6 mb-8">
                <!-- Total -->
                <button type="button" onclick="filterByStatus('')" class="bg-white p-6 rounded-2xl border border-gray-100 shadow-sm hover:shadow-md hover:border-gray-300 transition text-left flex items-center space-x-4 cursor-pointer">
                    <div class="w-12 h-12 bg-gray-100 text-gray-600 rounded-xl flex items-center justify-center text-xl font-bold" id="stat-total">0</div>
                    <div>
                        <p class="text-xs font-bold text-gray-400 uppercase tracking-wider">Total</p>
                        <p class="text-sm font-bold text-gray-700">Compromissos</p>
                    </div>
                </button>
                <!-- Upcoming -->
                <button type="button" onclick="filterByStatus('scheduled')" class="bg-white p-6 rounded-2xl border border-gray-100 shadow-sm hover:shadow-md hover:border-blue-300 transition text-left flex items-center space-x-4 cursor-pointer">
                    <div class="w-12 h-12 bg-blue-100 text-blue-600 rounded-xl flex items-center justify-center text-xl font-bold" id="stat-upcoming">0</div>
                    <div>
                        <p class="text-xs font-bold text-gray-400 uppercase tracking-wider">Próximos</p>
                        <p class="text-sm font-bold text-gray-700">Agendados</p>
                    </div>
                </button>
                <!-- Completed -->
                <button type="button" onclick="filterByStatus('completed')" class="bg-white p-6 rounded-2xl border border-gray-100 shadow-sm hover:shadow-md hover:border-green-300 transition text-left flex items-center space-x-4 cursor-pointer">
                    <div class="w-12 h-12 bg-green-100 text-green-600 rounded-xl flex items-center justify-center text-xl font-bold" id="stat-completed">0</div>
                    <div>
                        <p class="text-xs font-bold text-gray-400 uppercase tracking-wider">Acabados</p>
                        <p class="text-sm font-bold text-gray-700">Concluídos</p>
                    </div>
                </button>
                <!-- Canceled -->
                <button type="button" onclick="filterByStatus('canceled')" class="bg-white p-6 rounded-2xl border border-gray-100 shadow-sm hover:shadow-md hover:border-red-300 transition text-left flex items-center space-x-4 cursor-pointer">
                    <div class="w-12 h-12 bg-red-100 text-red-600 rounded-xl flex items-center justify-center text-xl font-bold" id="stat-canceled">0</div>
                    <div>
                        <p class="text-xs font-bold text-gray-400 uppercase tracking-wider">Cancelados</p>
                        <p class="text-sm font-bold text-gray-700">Removidos</p>
                    </div>
                </button>
            </div>

            <!-- Filters Area -->
            <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm mb-6 flex flex-wrap items-center justify-between gap-4">
                <div class="flex items-center space-x-4 flex-1">
                    <div class="relative w-full max-w-sm">
                        <i class="fas fa-search absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400"></i>
                        <input type="text" id="searchInput" placeholder="Procurar compromisso..." class="pl-10 pr-4 py-2 w-full border border-gray-200 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent text-sm">
                    </div>
                    <select id="statusFilter" class="bg-gray-50 border border-gray-200 text-gray-700 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block p-2">
                        <option value="">Todos os Status</option>
                        <option value="scheduled">Agendados</option>
                        <option value="completed">Concluídos</option>
                        <option value="canceled">Cancelados</option>
                    </select>
                </div>

                <div class="flex items-center space-x-2 text-gray-400">
                    <button type="button" onclick="setViewMode('list')" id="btnToolbarList" class="p-2 hover:bg-gray-100 rounded-lg transition text-blue-600" title="Visualização em Lista"><i class="fas fa-th-list"></i></button>
                    <button type="button" onclick="setViewMode('kanban')" id="btnToolbarKanban" class="p-2 hover:bg-gray-100 rounded-lg transition text-gray-400" title="Visualização em Kanban"><i class="fas fa-columns"></i></button>
                </div>
            </div>

            <!-- View 1: Meetings Table/List -->
            <div id="viewList" class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
                <table class="w-full text-left">
                    <thead class="bg-gray-50 border-b border-gray-200">
                        <tr>
                            <th class="px-6 py-4 text-xs font-bold text-gray-500 uppercase tracking-wider">Assunto</th>
                            <th class="px-6 py-4 text-xs font-bold text-gray-500 uppercase tracking-wider">Relacionado</th>
                            <th class="px-6 py-4 text-xs font-bold text-gray-500 uppercase tracking-wider">Data do Encontro</th>
                            <th class="px-6 py-4 text-xs font-bold text-gray-500 uppercase tracking-wider text-center">Iniciado por</th>
                            <th class="px-6 py-4 text-xs font-bold text-gray-500 uppercase tracking-wider">Status</th>
                            <th class="px-6 py-4 text-xs font-bold text-gray-500 uppercase tracking-wider text-right">Ações</th>
                        </tr>
                    </thead>
                    <tbody id="meetingsList" class="divide-y divide-gray-100">
                        <!-- Populated by JS -->
                        <tr><td colspan="6" class="py-20 text-center"><i class="fas fa-spinner fa-spin text-4xl text-gray-300"></i></td></tr>
                    </tbody>
                </table>
                <div id="emptyState" class="hidden py-20 text-center text-gray-500">
                    <i class="fas fa-video-slash text-5xl mb-4 opacity-20"></i>
                    <p class="text-lg">Nenhum compromisso encontrado</p>
                </div>
            </div>

            <!-- View 2: Kanban Mode -->
            <div id="viewKanban" class="hidden overflow-x-auto pb-6">
                <div class="flex gap-4 min-w-[1020px] pb-2 items-start" id="kanbanBoard">
                    <!-- Renderizado dinamicamente via JS (renderKanbanView) -->
                </div>
            </div>

        </div>
    </main>

    <!-- Modal: Agendar Reunião -->
    <div id="modalAgendarReuniao" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl max-w-lg w-full max-h-[90vh] overflow-y-auto shadow-2xl">
            <div class="bg-gradient-to-r from-[#1b1027] via-[#3a2354] to-[#7c3aed] px-6 py-5 text-white flex items-center justify-between sticky top-0 border-b border-white/10">
                <h3 class="font-bold text-lg"><i class="fas fa-calendar-plus mr-2"></i>Agendar Reunião</h3>
                <button onclick="window.closeModalAgendarReuniao()" class="p-2 hover:bg-white/20 rounded-xl transition-all">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <form id="formAgendarReuniao" class="p-6 space-y-4" onsubmit="window.submitAgendarReuniao(event)">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Com quem</label>
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" id="btnTipoEquipe" onclick="window.setTipoReuniao('team')" class="px-3 py-2 rounded-lg border-2 border-blue-600 bg-blue-50 text-blue-700 text-sm font-medium">
                            <i class="fas fa-user-friends mr-1.5"></i>Membro da equipe
                        </button>
                        <button type="button" id="btnTipoCliente" onclick="window.setTipoReuniao('client')" class="px-3 py-2 rounded-lg border-2 border-gray-200 text-gray-600 text-sm font-medium">
                            <i class="fas fa-building mr-1.5"></i>Cliente
                        </button>
                    </div>
                </div>
                <div>
                    <div class="flex items-center justify-between mb-1">
                        <label class="block text-sm font-medium text-gray-700" id="labelDestinatario">Membros da equipe</label>
                        <button type="button" id="btnToggleAllTeam" onclick="window.toggleAllTeamMembers()" class="text-xs font-semibold text-blue-600 hover:underline">Marcar todos</button>
                    </div>
                    <div id="reuniaoEquipeBox" class="border border-gray-300 rounded-lg p-2.5 max-h-40 overflow-y-auto space-y-1.5 bg-gray-50">
                        <p class="text-xs text-gray-400">Carregando...</p>
                    </div>
                    <select id="reuniaoDestinatario" class="hidden w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 text-sm">
                        <option value="">Carregando...</option>
                    </select>
                    <p class="text-xs text-gray-400 mt-1" id="hintDestinatario"></p>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Assunto</label>
                    <input type="text" id="reuniaoTitulo" placeholder="Ex: Alinhamento do projeto" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Descrição (opcional)</label>
                    <textarea id="reuniaoDescricao" rows="2" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 text-sm"></textarea>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Data e hora de início</label>
                        <input type="datetime-local" id="reuniaoInicio" required class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 text-sm">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Duração</label>
                        <select id="reuniaoDuracao" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 text-sm">
                            <option value="15">15 minutos</option>
                            <option value="30" selected>30 minutos</option>
                            <option value="60">1 hora</option>
                            <option value="90">1h30</option>
                            <option value="120">2 horas</option>
                        </select>
                    </div>
                </div>
                <div class="pt-2">
                    <button type="submit" id="btnSubmitReuniao" class="w-full px-4 py-2.5 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition font-medium text-sm">
                        <i class="fas fa-video mr-2"></i>Agendar e Criar Google Meet
                    </button>
                    <p class="text-xs text-gray-400 mt-2 text-center">Sua conta Google precisa estar conectada (Configurações → Integrações).</p>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Gerenciar Colunas do Funil de Reuniões -->
    <div id="modalMeetingColumns" class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900 bg-opacity-50 hidden transition-opacity">
        <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg mx-4 p-6 relative max-h-[90vh] flex flex-col">
            <div class="flex items-center justify-between pb-4 border-b border-gray-100">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center font-bold">
                        <i class="fas fa-sliders-h text-lg"></i>
                    </div>
                    <div>
                        <h3 class="text-base font-bold text-gray-900">Gerenciar Colunas do Funil</h3>
                        <p class="text-xs text-gray-500">Exiba, oculte, crie ou exclua etapas de reuniões</p>
                    </div>
                </div>
                <button onclick="closeMeetingColumnsModal()" class="text-gray-400 hover:text-gray-600 p-2">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <!-- Lista de Colunas -->
            <div class="flex-1 overflow-y-auto py-4 space-y-2.5" id="meetingColumnsList">
                <!-- Renderizado via JS -->
            </div>

            <!-- Formulário Adicionar / Editar Coluna -->
            <div class="pt-4 border-t border-gray-100">
                <h4 class="text-xs font-bold text-gray-700 uppercase tracking-wider mb-2" id="meetingColumnFormTitle">Criar Nova Coluna</h4>
                <form id="formMeetingColumn" onsubmit="saveMeetingColumn(event)" class="space-y-3">
                    <input type="hidden" id="meetingColumnFormKey" value="">
                    
                    <div class="flex gap-2">
                        <input type="text" id="meetingColumnFormLabel" required placeholder="Nome da etapa (ex: Aguardando Confirmação, Reagendada...)" class="flex-1 px-3 py-2 text-xs border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 outline-none">
                        
                        <button type="submit" id="btnSaveMeetingColumn" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-xs font-semibold shadow-xs transition flex items-center gap-1.5 shrink-0">
                            <i class="fas fa-plus"></i> <span id="btnSaveMeetingColumnText">Adicionar</span>
                        </button>
                        <button type="button" id="btnCancelEditMeetingColumn" onclick="resetMeetingColumnForm()" class="hidden px-3 py-2 bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-lg text-xs font-medium transition shrink-0">
                            Cancelar
                        </button>
                    </div>

                    <!-- Seletor de Cores -->
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="text-[11px] text-gray-500 font-medium">Cor:</span>
                        <input type="hidden" id="meetingColumnFormColor" value="blue">
                        <div class="flex items-center gap-1.5" id="meetingColumnColorPicker">
                            <button type="button" onclick="selectMeetingColumnColor('blue')" data-color="blue" class="meet-color-btn w-6 h-6 rounded-full bg-blue-500 ring-2 ring-blue-500 ring-offset-2 transition" title="Azul"></button>
                            <button type="button" onclick="selectMeetingColumnColor('emerald')" data-color="emerald" class="meet-color-btn w-6 h-6 rounded-full bg-emerald-500 transition" title="Verde"></button>
                            <button type="button" onclick="selectMeetingColumnColor('amber')" data-color="amber" class="meet-color-btn w-6 h-6 rounded-full bg-amber-400 transition" title="Amarelo / Laranja"></button>
                            <button type="button" onclick="selectMeetingColumnColor('purple')" data-color="purple" class="meet-color-btn w-6 h-6 rounded-full bg-purple-500 transition" title="Roxo"></button>
                            <button type="button" onclick="selectMeetingColumnColor('rose')" data-color="rose" class="meet-color-btn w-6 h-6 rounded-full bg-rose-500 transition" title="Rosa / Vermelho"></button>
                            <button type="button" onclick="selectMeetingColumnColor('cyan')" data-color="cyan" class="meet-color-btn w-6 h-6 rounded-full bg-cyan-500 transition" title="Ciano"></button>
                            <button type="button" onclick="selectMeetingColumnColor('indigo')" data-color="indigo" class="meet-color-btn w-6 h-6 rounded-full bg-indigo-500 transition" title="Índigo"></button>
                            <button type="button" onclick="selectMeetingColumnColor('slate')" data-color="slate" class="meet-color-btn w-6 h-6 rounded-full bg-slate-400 transition" title="Cinza"></button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        let allMeetings = [];
        let meetingKanbanColumns = [];
        let currentViewMode = localStorage.getItem('meetings_view_mode') || 'list';
        let draggedMeeting = null;

        function escapeHtmlMeeting(text) {
            if (!text) return '';
            return String(text)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        const meetingColorStyles = {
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
            purple: {
                dot: 'bg-purple-500',
                title: 'text-purple-700',
                colBg: 'bg-purple-50/50',
                border: 'border-purple-200',
                badgeBg: 'bg-purple-50 text-purple-600'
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
            },
            slate: {
                dot: 'bg-slate-400',
                title: 'text-slate-700',
                colBg: 'bg-slate-100/80',
                border: 'border-slate-200',
                badgeBg: 'bg-slate-100 text-slate-600'
            }
        };

        function getMeetingColumnStyle(color) {
            return meetingColorStyles[color] || meetingColorStyles['blue'];
        }

        function getMeetingStatusLabel(st) {
            const col = (meetingKanbanColumns || []).find(c => (c.key_name || '').toLowerCase() === (st || '').toLowerCase());
            if (col) return col.label;
            const fallback = {
                'scheduled': 'Agendada', 'completed': 'Concluída', 'canceled': 'Cancelada'
            };
            return fallback[st] || st;
        }

        $(document).ready(function() {
            setViewMode(currentViewMode, false);
            loadMeetings();

            $('#searchInput').on('input keyup', function() {
                renderFilteredMeetings();
            });

            $('#statusFilter').on('change', function() {
                renderFilteredMeetings();
            });

            // Close column menus on click outside
            $(document).on('click', function(e) {
                if (!$(e.target).closest('.dropdown').length) {
                    closeAllMeetingColumnMenus();
                }
            });
        });

        function setViewMode(mode, doRender = true) {
            currentViewMode = mode;
            localStorage.setItem('meetings_view_mode', mode);

            if (mode === 'kanban') {
                $('#viewList').addClass('hidden');
                $('#viewKanban').removeClass('hidden');
                $('#btnViewKanban').removeClass('text-gray-600 hover:text-gray-900').addClass('text-blue-600 bg-white shadow-xs');
                $('#btnViewList').removeClass('text-blue-600 bg-white shadow-xs').addClass('text-gray-600 hover:text-gray-900');
                $('#btnToolbarKanban').addClass('text-blue-600').removeClass('text-gray-400');
                $('#btnToolbarList').addClass('text-gray-400').removeClass('text-blue-600');
            } else {
                $('#viewKanban').addClass('hidden');
                $('#viewList').removeClass('hidden');
                $('#btnViewList').removeClass('text-gray-600 hover:text-gray-900').addClass('text-blue-600 bg-white shadow-xs');
                $('#btnViewKanban').removeClass('text-blue-600 bg-white shadow-xs').addClass('text-gray-600 hover:text-gray-900');
                $('#btnToolbarList').addClass('text-blue-600').removeClass('text-gray-400');
                $('#btnToolbarKanban').addClass('text-gray-400').removeClass('text-blue-600');
            }

            if (doRender) {
                renderFilteredMeetings();
            }
        }

        function filterByStatus(status) {
            $('#statusFilter').val(status);
            renderFilteredMeetings();
        }

        function loadMeetings() {
            $.get('api_calendar.php', { action: 'list_all' }, function(res) {
                if (typeof res === 'string') { try { res = JSON.parse(res); } catch(e) {} }
                if (res.success) {
                    allMeetings = res.meetings || [];
                    if (Array.isArray(res.kanban_columns)) {
                        meetingKanbanColumns = res.kanban_columns;
                        populateStatusFilter();
                    }
                    if (res.stats) {
                        updateStats(res.stats);
                    }
                    
                    // Welcome msg logic
                    const todayMeetings = allMeetings.filter(m => {
                         const d = new Date(m.start_time);
                         const today = new Date();
                         return d.toDateString() === today.toDateString();
                    });
                    if (todayMeetings.length > 0) {
                        $('#welcomeMsg').text(`Você tem ${todayMeetings.length} compromisso(s) para hoje.`);
                    } else {
                        $('#welcomeMsg').text('Você não tem compromissos para hoje.');
                    }

                    renderFilteredMeetings();
                }
            });
        }

        function populateStatusFilter() {
            const select = $('#statusFilter');
            const currentVal = select.val();
            select.empty();
            select.append('<option value="">Todos os Status</option>');

            (meetingKanbanColumns || []).forEach(col => {
                select.append(`<option value="${col.key_name}">${escapeHtmlMeeting(col.label)}</option>`);
            });

            if (currentVal) {
                select.val(currentVal);
            }
        }

        function renderFilteredMeetings() {
            const search = ($('#searchInput').val() || '').toLowerCase().trim();
            const status = ($('#statusFilter').val() || '').toLowerCase().trim();

            let filtered = allMeetings.filter(meet => {
                if (status && (meet.status || '').toLowerCase() !== status) {
                    return false;
                }
                if (search) {
                    const matchTitle = (meet.title || '').toLowerCase().includes(search);
                    const matchDesc = (meet.description || '').toLowerCase().includes(search);
                    const matchLead = (meet.lead_name || '').toLowerCase().includes(search);
                    const matchClient = (meet.client_name || '').toLowerCase().includes(search);
                    const matchOrg = (meet.organizer_name || '').toLowerCase().includes(search);
                    if (!matchTitle && !matchDesc && !matchLead && !matchClient && !matchOrg) {
                        return false;
                    }
                }
                return true;
            });

            renderMeetings(filtered);
            renderKanbanView(filtered);
        }

        function renderMeetings(meetings) {
            const list = $('#meetingsList');
            const empty = $('#emptyState');
            list.empty();

            if (meetings.length === 0) {
                empty.removeClass('hidden');
                return;
            }
            empty.addClass('hidden');

            meetings.forEach(meet => {
                const start = new Date(meet.start_time).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' });
                const related = meet.lead_name ? `<span class="text-blue-600 font-medium">Lead: ${escapeHtmlMeeting(meet.lead_name)}</span>` : (meet.client_name ? `<span class="text-green-600 font-medium">Cliente: ${escapeHtmlMeeting(meet.client_name)}</span>` : 'Nenhum');
                
                const col = (meetingKanbanColumns || []).find(c => c.key_name === meet.status);
                const colColor = col ? col.color : (meet.status === 'completed' ? 'emerald' : (meet.status === 'canceled' ? 'rose' : 'blue'));
                const colStyle = getMeetingColumnStyle(colColor);
                const statusBadge = `<span class="px-3 py-1 ${colStyle.badgeBg} rounded-full text-[10px] font-bold uppercase">${escapeHtmlMeeting(getMeetingStatusLabel(meet.status))}</span>`;

                const html = `
                    <tr class="hover:bg-gray-50 transition card-meeting">
                        <td class="px-6 py-5">
                            <div class="font-bold text-gray-800 text-sm">${escapeHtmlMeeting(meet.title)}</div>
                            <div class="text-xs text-gray-400 mt-0.5 truncate max-w-xs">${escapeHtmlMeeting(meet.description) || 'Sem descrição'}</div>
                        </td>
                        <td class="px-6 py-5 text-sm">${related}</td>
                        <td class="px-6 py-5">
                            <div class="text-sm font-semibold text-gray-700 bg-gray-50 inline-block px-2 py-1 rounded-lg border border-gray-100">${start}</div>
                        </td>
                        <td class="px-6 py-5">
                            <div class="flex flex-col items-center">
                                <div class="w-8 h-8 bg-blue-100 rounded-full flex items-center justify-center text-blue-600 text-xs font-bold mb-1">
                                    ${(meet.organizer_name || 'US').substring(0, 2).toUpperCase()}
                                </div>
                                <span class="text-[10px] text-gray-400">${escapeHtmlMeeting(meet.organizer_name)}</span>
                            </div>
                        </td>
                        <td class="px-6 py-5">${statusBadge}</td>
                        <td class="px-6 py-5 text-right space-x-2">
                             ${meet.meet_link ? `
                                <a href="${meet.meet_link}" target="_blank" class="p-2 text-red-500 hover:bg-red-50 rounded-lg transition" title="Abrir Meet">
                                    <i class="fab fa-google"></i>
                                </a>
                             ` : ''}
                             ${meet.google_event_id ? `
                                <a href="https://calendar.google.com/calendar/r/eventedit/${meet.google_event_id}" target="_blank" class="p-2 text-gray-400 hover:bg-gray-100 rounded-lg transition" title="Ver no Calendar">
                                    <i class="far fa-calendar-check"></i>
                                </a>
                             ` : ''}
                             <button onclick="deleteMeeting(${meet.id})" class="p-2 text-red-300 hover:text-red-500 hover:bg-red-50 rounded-lg transition" title="Excluir">
                                <i class="fas fa-trash-alt"></i>
                             </button>
                        </td>
                    </tr>
                `;
                list.append(html);
            });
        }

        function updateStats(stats) {
            $('#stat-total').text(stats.total || 0);
            $('#stat-upcoming').text(stats.upcoming || 0);
            $('#stat-completed').text(stats.completed || 0);
            $('#stat-canceled').text(stats.canceled || 0);
        }

        function renderMeetingKanbanCard(meet) {
            const st = (meet.status || 'scheduled').toLowerCase();
            const startDate = new Date(meet.start_time);
            const dateFormatted = startDate.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric' });
            const timeFormatted = startDate.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
            
            const today = new Date();
            const isToday = startDate.toDateString() === today.toDateString();
            
            let relatedHtml = '';
            if (meet.lead_name) {
                relatedHtml = `
                    <div class="flex items-center text-[11px] text-blue-700 bg-blue-50 px-2 py-0.5 rounded-md truncate max-w-full font-medium" title="Lead: ${escapeHtmlMeeting(meet.lead_name)}">
                        <i class="fas fa-user-clock mr-1.5 text-blue-500 shrink-0"></i>
                        <span class="truncate">Lead: ${escapeHtmlMeeting(meet.lead_name)}</span>
                    </div>
                `;
            } else if (meet.client_name) {
                relatedHtml = `
                    <div class="flex items-center text-[11px] text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded-md truncate max-w-full font-medium" title="Cliente: ${escapeHtmlMeeting(meet.client_name)}">
                        <i class="fas fa-building mr-1.5 text-emerald-500 shrink-0"></i>
                        <span class="truncate">Cliente: ${escapeHtmlMeeting(meet.client_name)}</span>
                    </div>
                `;
            }

            const organizerInitials = (meet.organizer_name || 'US').substring(0, 2).toUpperCase();

            let meetBtn = '';
            if (meet.meet_link) {
                meetBtn = `
                    <a href="${meet.meet_link}" target="_blank" class="p-1.5 text-red-500 hover:text-red-700 hover:bg-red-50 rounded-lg transition" title="Abrir Google Meet">
                        <i class="fab fa-google text-xs"></i>
                    </a>
                `;
            }

            let calBtn = '';
            if (meet.google_event_id) {
                calBtn = `
                    <a href="https://calendar.google.com/calendar/r/eventedit/${meet.google_event_id}" target="_blank" class="p-1.5 text-gray-400 hover:text-blue-600 hover:bg-blue-50 rounded-lg transition" title="Ver no Google Agenda">
                        <i class="far fa-calendar-check text-xs"></i>
                    </a>
                `;
            }

            return `
                <div class="kanban-card bg-white p-3.5 rounded-xl border border-gray-200 shadow-xs hover:shadow-md transition select-none group"
                     draggable="true"
                     id="kanban_card_meeting_${meet.id}"
                     data-id="${meet.id}"
                     data-status="${st}"
                     ondragstart="handleKanbanDragStart(event, ${meet.id}, '${st}')"
                     ondragend="handleKanbanDragEnd(event)">
                    
                    <div class="flex items-center justify-between gap-1 mb-2">
                        <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-semibold border ${isToday ? 'bg-amber-50 text-amber-700 border-amber-200' : 'bg-gray-50 text-gray-600 border-gray-200'}">
                            <i class="far fa-calendar-alt mr-1 text-[9px]"></i>
                            ${dateFormatted} ${timeFormatted}
                        </span>
                        <div class="w-6 h-6 rounded-full bg-blue-100 text-blue-600 flex items-center justify-center text-[10px] font-bold" title="Organizador: ${escapeHtmlMeeting(meet.organizer_name)}">
                            ${organizerInitials}
                        </div>
                    </div>

                    <h4 class="text-xs font-bold text-gray-900 group-hover:text-blue-600 transition line-clamp-2 leading-snug mb-1" title="${escapeHtmlMeeting(meet.title)}">
                        ${escapeHtmlMeeting(meet.title)}
                    </h4>

                    ${meet.description ? `
                        <p class="text-[11px] text-gray-400 line-clamp-2 leading-tight mb-2" title="${escapeHtmlMeeting(meet.description)}">
                            ${escapeHtmlMeeting(meet.description)}
                        </p>
                    ` : ''}

                    ${relatedHtml}

                    <div class="mt-3 pt-2.5 border-t border-gray-100 flex items-center justify-between text-xs">
                        <span class="text-[10px] text-gray-400 truncate max-w-[120px]" title="${escapeHtmlMeeting(meet.organizer_name)}">
                            ${escapeHtmlMeeting(meet.organizer_name)}
                        </span>
                        <div class="flex items-center gap-1">
                            ${meetBtn}
                            ${calBtn}
                            <button type="button" onclick="deleteMeeting(${meet.id})" class="p-1.5 text-gray-400 hover:text-red-500 hover:bg-red-50 rounded-lg transition" title="Excluir">
                                <i class="fas fa-trash-alt text-xs"></i>
                            </button>
                        </div>
                    </div>
                </div>
            `;
        }

        function renderKanbanView(meetings) {
            const board = $('#kanbanBoard');
            board.empty();

            if (!meetingKanbanColumns || meetingKanbanColumns.length === 0) {
                meetingKanbanColumns = [
                    { id: 1, key_name: 'scheduled', label: 'Agendada', color: 'blue', is_system: 1, is_visible: 1, position: 1 },
                    { id: 2, key_name: 'completed', label: 'Concluída', color: 'emerald', is_system: 1, is_visible: 1, position: 2 },
                    { id: 3, key_name: 'canceled', label: 'Cancelada', color: 'rose', is_system: 1, is_visible: 1, position: 3 }
                ];
            }

            const visibleCols = meetingKanbanColumns.filter(c => c.is_visible == 1);

            if (visibleCols.length === 0) {
                board.html(`
                    <div class="w-full p-12 text-center bg-white rounded-2xl border border-dashed border-gray-300">
                        <i class="fas fa-columns text-3xl text-gray-300 mb-3"></i>
                        <h4 class="text-sm font-bold text-gray-700">Todas as colunas estão ocultas</h4>
                        <p class="text-xs text-gray-500 mt-1">Clique em "Colunas" no topo para reexibir suas etapas do pipeline de reuniões.</p>
                        <button type="button" onclick="openMeetingColumnsModal()" class="mt-4 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-semibold shadow-xs">
                            Gerenciar Colunas
                        </button>
                    </div>
                `);
                return;
            }

            visibleCols.forEach(col => {
                const colMeetings = meetings.filter(m => (m.status || 'scheduled').toLowerCase() === col.key_name.toLowerCase());
                const count = colMeetings.length;
                const style = getMeetingColumnStyle(col.color);

                let cardsHtml = '';
                if (count === 0) {
                    cardsHtml = `
                        <div class="h-24 flex items-center justify-center text-xs text-gray-400 border border-dashed border-gray-200/80 rounded-lg">
                            Nenhum compromisso
                        </div>
                    `;
                } else {
                    cardsHtml = colMeetings.map(m => renderMeetingKanbanCard(m)).join('');
                }

                const colHtml = `
                    <div class="flex-1 min-w-[270px] max-w-[340px] ${style.colBg} rounded-xl border ${style.border} flex flex-col max-h-[calc(100vh-280px)]" id="col-wrapper-${col.key_name}">
                        <div class="p-3.5 bg-white border-b ${style.border} rounded-t-xl sticky top-0 z-10 flex items-center justify-between">
                            <div class="flex items-center gap-2 min-w-0 pr-1">
                                <span class="w-2.5 h-2.5 rounded-full ${style.dot} shrink-0"></span>
                                <h3 class="font-bold text-xs uppercase tracking-wider ${style.title} truncate" title="${escapeHtmlMeeting(col.label)}">${escapeHtmlMeeting(col.label)}</h3>
                            </div>
                            <div class="flex items-center gap-1.5 shrink-0">
                                <span class="text-xs font-bold ${style.badgeBg} px-2 py-0.5 rounded-full" id="kanban-count-${col.key_name}">${count}</span>
                                
                                <div class="relative dropdown">
                                    <button type="button" onclick="toggleMeetingColumnMenu(event, '${col.key_name}')" class="p-1 text-gray-400 hover:text-gray-700 rounded hover:bg-gray-50 transition" title="Opções da coluna">
                                        <i class="fas fa-ellipsis-v text-xs"></i>
                                    </button>
                                    <div id="menu-meet-col-${col.key_name}" class="hidden absolute right-0 mt-1 w-44 bg-white rounded-xl shadow-lg border border-gray-200 py-1 z-30 text-xs">
                                        <button type="button" onclick="quickHideMeetingColumn('${col.key_name}')" class="w-full text-left px-3 py-2 text-gray-700 hover:bg-gray-50 flex items-center gap-2">
                                            <i class="fas fa-eye-slash text-gray-400"></i> Ocultar Coluna
                                        </button>
                                        ${!col.is_system ? `
                                            <button type="button" onclick="openEditMeetingColumnModal('${col.key_name}', '${escapeHtmlMeeting(col.label).replace(/'/g, "\\'")}', '${col.color}')" class="w-full text-left px-3 py-2 text-gray-700 hover:bg-gray-50 flex items-center gap-2">
                                                <i class="fas fa-pencil-alt text-gray-400"></i> Editar Coluna
                                            </button>
                                            <div class="border-t border-gray-100 my-1"></div>
                                            <button type="button" onclick="promptDeleteMeetingColumn('${col.key_name}', '${escapeHtmlMeeting(col.label).replace(/'/g, "\\'")}', ${count})" class="w-full text-left px-3 py-2 text-red-600 hover:bg-red-50 flex items-center gap-2">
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
                            <button onclick="window.showModalAgendarReuniao()" class="w-full py-1.5 text-xs font-medium text-gray-500 hover:text-blue-600 hover:bg-blue-50/80 rounded dashed border border-gray-300 hover:border-blue-300 transition-colors">
                                + Agendar
                            </button>
                        </div>
                    </div>
                `;

                board.append(colHtml);
            });
        }

        // --- Drag and Drop for Kanban ---
        function handleKanbanDragStart(e, id, currentStatus) {
            draggedMeeting = { id: id, currentStatus: currentStatus };
            e.dataTransfer.setData('text/plain', JSON.stringify(draggedMeeting));
            e.dataTransfer.effectAllowed = 'move';
            $(e.target).addClass('dragging');
        }

        function handleKanbanDragEnd(e) {
            $(e.target).removeClass('dragging');
            $('.kanban-col-body').removeClass('drag-over');
            draggedMeeting = null;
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
                data = draggedMeeting;
            }

            if (!data || !data.id || data.currentStatus === newStatus) {
                return;
            }

            const meetingId = data.id;
            const oldStatus = data.currentStatus;

            // Optimistic update
            const targetMeet = allMeetings.find(m => m.id == meetingId);
            if (targetMeet) {
                targetMeet.status = newStatus;
                renderFilteredMeetings();
            }

            $.ajax({
                url: 'api_calendar.php?action=update_meeting_status',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ id: meetingId, status: newStatus }),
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
                            title: `Movida para ${getMeetingStatusLabel(newStatus)}`
                        });
                        loadMeetings();
                    } else {
                        if (targetMeet) targetMeet.status = oldStatus;
                        renderFilteredMeetings();
                        Swal.fire('Erro', res.message || 'Falha ao atualizar status', 'error');
                    }
                },
                error: function() {
                    if (targetMeet) targetMeet.status = oldStatus;
                    renderFilteredMeetings();
                    Swal.fire('Erro', 'Falha na conexão ao atualizar status', 'error');
                }
            });
        }

        // ==========================================
        // GERENCIADOR DE COLUNAS DO FUNIL DE REUNIÕES
        // ==========================================

        function toggleMeetingColumnMenu(e, keyName) {
            if (e) {
                e.stopPropagation();
                e.preventDefault();
            }
            const menu = document.getElementById(`menu-meet-col-${keyName}`);
            if (!menu) return;
            const isHidden = menu.classList.contains('hidden');
            closeAllMeetingColumnMenus();
            if (isHidden) {
                menu.classList.remove('hidden');
            }
        }

        function closeAllMeetingColumnMenus() {
            document.querySelectorAll('[id^="menu-meet-col-"]').forEach(m => m.classList.add('hidden'));
        }

        function openMeetingColumnsModal() {
            closeAllMeetingColumnMenus();
            renderMeetingColumnsManagerList();
            resetMeetingColumnForm();
            document.getElementById('modalMeetingColumns').classList.remove('hidden');
        }

        function closeMeetingColumnsModal() {
            document.getElementById('modalMeetingColumns').classList.add('hidden');
        }

        function renderMeetingColumnsManagerList() {
            const list = document.getElementById('meetingColumnsList');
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

            const columns = meetingKanbanColumns || [];
            if (columns.length === 0) {
                list.innerHTML = '<p class="text-xs text-gray-500 text-center py-4">Nenhuma coluna configurada.</p>';
                return;
            }

            list.innerHTML = columns.map(col => {
                const dot = colorDots[col.color] || 'bg-blue-500';
                const isVisible = col.is_visible == 1;
                const count = (allMeetings || []).filter(m => (m.status || '').toLowerCase() === col.key_name.toLowerCase()).length;

                return `
                    <div class="flex items-center justify-between p-2.5 rounded-xl border ${isVisible ? 'border-gray-200 bg-white shadow-2xs' : 'border-gray-100 bg-gray-50 opacity-60'} hover:border-blue-300 transition gap-3">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="w-3 h-3 rounded-full ${dot} shrink-0"></span>
                            <div class="min-w-0">
                                <span class="text-xs font-bold text-gray-800 truncate block">${escapeHtmlMeeting(col.label)}</span>
                                <span class="text-[10px] text-gray-400">${count} compromisso(s) • ${col.is_system ? 'Etapa padrão' : 'Personalizada'}</span>
                            </div>
                        </div>

                        <div class="flex items-center gap-2.5 shrink-0">
                            <label class="inline-flex items-center cursor-pointer" title="${isVisible ? 'Clique para ocultar esta coluna' : 'Clique para exibir esta coluna'}">
                                <input type="checkbox" ${isVisible ? 'checked' : ''} onchange="toggleMeetingColumnVisibility('${col.key_name}', this.checked)" class="sr-only peer">
                                <div class="w-8 h-4 bg-gray-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-3 after:w-3 after:transition-all peer-checked:bg-blue-600 relative"></div>
                                <span class="ml-1.5 text-[11px] font-medium text-gray-600 select-none">${isVisible ? 'Visível' : 'Oculta'}</span>
                            </label>

                            ${!col.is_system ? `
                                <button type="button" onclick="editMeetingColumnInForm('${col.key_name}', '${escapeHtmlMeeting(col.label).replace(/'/g, "\\'")}', '${col.color}')" class="p-1.5 text-gray-400 hover:text-blue-600 rounded-lg hover:bg-gray-100 transition" title="Editar nome/cor">
                                    <i class="fas fa-pencil-alt text-xs"></i>
                                </button>
                                <button type="button" onclick="promptDeleteMeetingColumn('${col.key_name}', '${escapeHtmlMeeting(col.label).replace(/'/g, "\\'")}', ${count})" class="p-1.5 text-gray-400 hover:text-red-600 rounded-lg hover:bg-red-50 transition" title="Excluir coluna">
                                    <i class="fas fa-trash-alt text-xs"></i>
                                </button>
                            ` : ''}
                        </div>
                    </div>
                `;
            }).join('');
        }

        async function toggleMeetingColumnVisibility(keyName, isVisible) {
            const col = (meetingKanbanColumns || []).find(c => c.key_name === keyName);
            if (col) {
                col.is_visible = isVisible ? 1 : 0;
            }
            renderMeetingColumnsManagerList();
            populateStatusFilter();
            renderFilteredMeetings();

            try {
                await fetch('api_calendar.php?action=toggle_kanban_column_visibility', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ key_name: keyName, is_visible: isVisible ? 1 : 0 })
                });
            } catch (err) {
                console.error('Erro ao atualizar visibilidade da coluna:', err);
            }
        }

        async function quickHideMeetingColumn(keyName) {
            closeAllMeetingColumnMenus();
            const col = (meetingKanbanColumns || []).find(c => c.key_name === keyName);
            if (!col) return;

            Swal.fire({
                title: 'Ocultar coluna?',
                text: `A coluna "${col.label}" será ocultada do Funil de Reuniões. Você poderá reexibi-la quando quiser no botão "Colunas".`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#2563eb',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Sim, ocultar',
                cancelButtonText: 'Cancelar'
            }).then(async (result) => {
                if (result.isConfirmed) {
                    await toggleMeetingColumnVisibility(keyName, false);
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

        function openEditMeetingColumnModal(keyName, label, color) {
            closeAllMeetingColumnMenus();
            openMeetingColumnsModal();
            editMeetingColumnInForm(keyName, label, color);
        }

        function editMeetingColumnInForm(keyName, label, color) {
            $('#meetingColumnFormTitle').text('Editar Coluna');
            $('#meetingColumnFormKey').val(keyName);
            $('#meetingColumnFormLabel').val(label);
            selectMeetingColumnColor(color || 'blue');
            $('#btnSaveMeetingColumnText').text('Salvar Alterações');
            $('#btnCancelEditMeetingColumn').removeClass('hidden');
            $('#meetingColumnFormLabel').focus();
        }

        function resetMeetingColumnForm() {
            $('#meetingColumnFormTitle').text('Criar Nova Coluna');
            $('#meetingColumnFormKey').val('');
            $('#meetingColumnFormLabel').val('');
            selectMeetingColumnColor('blue');
            $('#btnSaveMeetingColumnText').text('Adicionar');
            $('#btnCancelEditMeetingColumn').addClass('hidden');
        }

        function selectMeetingColumnColor(color) {
            $('#meetingColumnFormColor').val(color);
            $('.meet-color-btn').removeClass('ring-2 ring-offset-2 ring-blue-500 ring-emerald-500 ring-amber-400 ring-purple-500 ring-rose-500 ring-cyan-500 ring-indigo-500 ring-slate-400');
            const ringColor = color === 'amber' ? 'ring-amber-400' : (color === 'slate' ? 'ring-slate-400' : `ring-${color}-500`);
            $(`.meet-color-btn[data-color="${color}"]`).addClass(`ring-2 ring-offset-2 ${ringColor}`);
        }

        function saveMeetingColumn(e) {
            e.preventDefault();
            const key = $('#meetingColumnFormKey').val().trim();
            const label = $('#meetingColumnFormLabel').val().trim();
            const color = $('#meetingColumnFormColor').val().trim() || 'blue';

            if (!label) return;

            const isEdit = Boolean(key);
            const action = isEdit ? 'update_kanban_column' : 'create_kanban_column';
            const payload = isEdit ? { key_name: key, label: label, color: color } : { label: label, color: color };

            $('#btnSaveMeetingColumn').prop('disabled', true);

            $.ajax({
                url: `api_calendar.php?action=${action}`,
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify(payload),
                success: function(res) {
                    $('#btnSaveMeetingColumn').prop('disabled', false);
                    if (res.success) {
                        resetMeetingColumnForm();
                        $.get('api_calendar.php?action=get_kanban_columns', function(colRes) {
                            if (colRes.success && Array.isArray(colRes.columns)) {
                                meetingKanbanColumns = colRes.columns;
                                renderMeetingColumnsManagerList();
                                populateStatusFilter();
                                renderFilteredMeetings();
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
                    $('#btnSaveMeetingColumn').prop('disabled', false);
                    Swal.fire('Erro', 'Falha na conexão ao salvar coluna', 'error');
                }
            });
        }

        function promptDeleteMeetingColumn(keyName, label, count) {
            closeAllMeetingColumnMenus();
            let text = `Tem certeza que deseja excluir a coluna "${label}"?`;
            if (count > 0) {
                text += ` Existem ${count} compromisso(s) nesta coluna que serão movidos automaticamente para "Agendada".`;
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
                            url: 'api_calendar.php?action=delete_kanban_column',
                            method: 'POST',
                            contentType: 'application/json',
                            data: JSON.stringify({ key_name: keyName, fallback_status: 'scheduled' })
                        });

                        if (res.success) {
                            Swal.fire('Excluída!', res.message || 'Coluna excluída com sucesso.', 'success');
                            loadMeetings();
                        } else {
                            Swal.fire('Erro', res.message || 'Falha ao excluir coluna', 'error');
                        }
                    } catch (err) {
                        Swal.fire('Erro', 'Falha na conexão ao excluir coluna', 'error');
                    }
                }
            });
        }

        function deleteMeeting(id) {
            Swal.fire({
                title: 'Excluir Agendamento',
                text: 'Deseja remover esta reunião? Isso também tentará remover o evento do seu Google Agenda.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#d33',
                cancelButtonColor: '#3085d6',
                confirmButtonText: 'Sim, excluir',
                cancelButtonText: 'Manter'
            }).then((result) => {
                if (result.isConfirmed) {
                    $.ajax({
                        url: 'api_calendar.php?action=delete',
                        method: 'POST',
                        contentType: 'application/json',
                        data: JSON.stringify({ id: id }),
                        success: function(res) {
                            if (res.success) {
                                Swal.fire('Removido!', res.message, 'success');
                                loadMeetings();
                            } else {
                                Swal.fire('Erro', res.message, 'error');
                            }
                        }
                    });
                }
            });
        }

        // ========== Agendar Reunião ==========
        let meetingTargets = null; // cache: { team: [...], clients: [...] }
        let tipoReuniaoAtual = 'team';

        function showModalAgendarReuniao() {
            document.getElementById('modalAgendarReuniao').classList.remove('hidden');
            setTipoReuniao('team');
            if (!meetingTargets) {
                $.get('api_calendar.php?action=list_meeting_targets', function(res) {
                    if (typeof res === 'string') { try { res = JSON.parse(res); } catch(e) {} }
                    if (res && res.success) {
                        meetingTargets = res;
                        renderDestinatarios();
                    } else {
                        Swal.fire('Erro', res.message || 'Falha ao carregar lista', 'error');
                    }
                }).fail(function() {
                    Swal.fire('Erro', 'Falha ao carregar membros/clientes', 'error');
                });
            } else {
                renderDestinatarios();
            }
        }

        function closeModalAgendarReuniao() {
            document.getElementById('modalAgendarReuniao').classList.add('hidden');
            document.getElementById('formAgendarReuniao').reset();
        }

        function setTipoReuniao(tipo) {
            tipoReuniaoAtual = tipo;
            const isTeam = tipo === 'team';
            document.getElementById('btnTipoEquipe').className = 'px-3 py-2 rounded-lg border-2 text-sm font-medium ' + (isTeam ? 'border-blue-600 bg-blue-50 text-blue-700' : 'border-gray-200 text-gray-600');
            document.getElementById('btnTipoCliente').className = 'px-3 py-2 rounded-lg border-2 text-sm font-medium ' + (!isTeam ? 'border-blue-600 bg-blue-50 text-blue-700' : 'border-gray-200 text-gray-600');
            document.getElementById('labelDestinatario').textContent = isTeam ? 'Membros da equipe (selecione um ou mais)' : 'Cliente';
            document.getElementById('reuniaoEquipeBox').classList.toggle('hidden', !isTeam);
            document.getElementById('btnToggleAllTeam').classList.toggle('hidden', !isTeam);
            document.getElementById('reuniaoDestinatario').classList.toggle('hidden', isTeam);
            renderDestinatarios();
        }

        function toggleAllTeamMembers() {
            const boxes = Array.from(document.querySelectorAll('#reuniaoEquipeBox input[name="reuniao_equipe_ids"]'));
            if (!boxes.length) return;
            const allChecked = boxes.every(b => b.checked);
            boxes.forEach(b => { b.checked = !allChecked; });
            document.getElementById('btnToggleAllTeam').textContent = allChecked ? 'Marcar todos' : 'Desmarcar todos';
            updateTeamSelectedHint();
        }

        function updateTeamSelectedHint() {
            const count = document.querySelectorAll('#reuniaoEquipeBox input[name="reuniao_equipe_ids"]:checked').length;
            const hint = document.getElementById('hintDestinatario');
            if (tipoReuniaoAtual === 'team' && hint) {
                hint.textContent = count > 0 ? `${count} membro(s) selecionado(s) para o convite.` : 'Selecione pelo menos 1 membro da equipe.';
            }
        }

        function renderDestinatarios() {
            const select = document.getElementById('reuniaoDestinatario');
            const teamBox = document.getElementById('reuniaoEquipeBox');
            const hint = document.getElementById('hintDestinatario');
            if (!meetingTargets) {
                select.innerHTML = '<option value="">Carregando...</option>';
                teamBox.innerHTML = '<p class="text-xs text-gray-400">Carregando...</p>';
                return;
            }
            const list = tipoReuniaoAtual === 'team' ? meetingTargets.team : meetingTargets.clients;
            if (!list || list.length === 0) {
                select.innerHTML = '<option value="">Nenhuma opção disponível</option>';
                teamBox.innerHTML = '<p class="text-xs text-gray-400">Nenhum outro membro da equipe ativo.</p>';
                hint.textContent = tipoReuniaoAtual === 'client'
                    ? 'Você não está alocado a nenhum cliente no momento.'
                    : 'Nenhum outro membro da equipe ativo.';
                return;
            }
            if (tipoReuniaoAtual === 'team') {
                teamBox.innerHTML = list.map((item) => `
                    <label class="flex items-center gap-2.5 p-2 rounded-lg bg-white border border-gray-200 hover:border-blue-400 cursor-pointer text-sm">
                        <input type="checkbox" name="reuniao_equipe_ids" value="${item.id}" onchange="window.updateTeamSelectedHint()" class="rounded text-blue-600 focus:ring-blue-500">
                        <span class="font-medium text-gray-800">${escapeHtmlMeeting(item.name)}</span>
                        ${item.email ? `<span class="text-xs text-gray-400 ml-auto truncate max-w-[160px]">${escapeHtmlMeeting(item.email)}</span>` : ''}
                    </label>
                `).join('');
                updateTeamSelectedHint();
            } else {
                hint.textContent = '';
                select.innerHTML = '<option value="">Selecione...</option>' + list.map((item) =>
                    `<option value="${item.id}">${escapeHtmlMeeting(item.name)}</option>`
                ).join('');
            }
        }

        function submitAgendarReuniao(event) {
            event.preventDefault();
            let teamIds = [];
            let clientId = '';
            if (tipoReuniaoAtual === 'team') {
                teamIds = Array.from(document.querySelectorAll('#reuniaoEquipeBox input[name="reuniao_equipe_ids"]:checked')).map(el => Number(el.value));
                if (!teamIds.length) {
                    Swal.fire('Atenção', 'Selecione pelo menos 1 membro da equipe.', 'warning');
                    return;
                }
            } else {
                clientId = document.getElementById('reuniaoDestinatario').value;
                if (!clientId) {
                    Swal.fire('Atenção', 'Selecione com qual cliente será a reunião.', 'warning');
                    return;
                }
            }
            const inicio = document.getElementById('reuniaoInicio').value;
            if (!inicio) {
                Swal.fire('Atenção', 'Informe a data e hora de início.', 'warning');
                return;
            }
            const duracaoMin = parseInt(document.getElementById('reuniaoDuracao').value, 10) || 30;
            const startDate = new Date(inicio);
            const endDate = new Date(startDate.getTime() + duracaoMin * 60000);

            const payload = {
                title: document.getElementById('reuniaoTitulo').value.trim() || 'Reunião',
                description: document.getElementById('reuniaoDescricao').value.trim(),
                start_time: startDate.toISOString(),
                end_time: endDate.toISOString()
            };
            if (tipoReuniaoAtual === 'team') {
                payload.attendee_user_ids = teamIds;
                payload.attendee_user_id = teamIds[0];
            } else {
                payload.client_id = Number(clientId);
            }

            const btn = document.getElementById('btnSubmitReuniao');
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i>Agendando...';

            $.ajax({
                url: 'api_calendar.php?action=schedule_meeting',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify(payload),
                success: function(res) {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-video mr-2"></i>Agendar e Criar Google Meet';
                    if (res.success) {
                        closeModalAgendarReuniao();
                        Swal.fire('Reunião agendada!', res.meet_link ? `Link: ${res.meet_link}` : res.message, 'success');
                        loadMeetings();
                    } else {
                        Swal.fire('Não foi possível agendar', res.message || 'Erro desconhecido', 'error');
                    }
                },
                error: function() {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-video mr-2"></i>Agendar e Criar Google Meet';
                    Swal.fire('Erro', 'Falha inesperada ao agendar reunião', 'error');
                }
            });
        }

        window.showModalAgendarReuniao = showModalAgendarReuniao;
        window.closeModalAgendarReuniao = closeModalAgendarReuniao;
        window.setTipoReuniao = setTipoReuniao;
        window.toggleAllTeamMembers = toggleAllTeamMembers;
        window.updateTeamSelectedHint = updateTeamSelectedHint;
        window.submitAgendarReuniao = submitAgendarReuniao;
    </script>
</body>
</html>
