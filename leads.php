<?php
// leads.php - Gestão de Leads (Kanban)
header('Content-Type: text/html; charset=UTF-8');
session_start();

// Security Check
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || ($_SESSION['role'] !== 'admin' && $_SESSION['role'] !== 'manager')) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config/database.php';
$pdo = Database::getInstance()->getConnection();
require_once __DIR__ . '/config/permissions.php';

$pageTitle = "Gestão de Leads - Kanban";
$activeMenu = 'leads';
$userName = $_SESSION['user_name'] ?? 'Admin';

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    
    <!-- Meta and Fonts -->
    <link rel="icon" href="assets/brand/favicon.ico" type="image/x-icon">
    <meta name="theme-color" content="#0a0a0c">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    
    <!-- Styles -->
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="css/custom.css?v=sintetica3">

    <!-- Essential Scripts -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/Sortable/1.14.0/Sortable.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jquery.mask/1.14.16/jquery.mask.min.js"></script>

    <style>
        body { font-family: 'Archivo', system-ui, sans-serif; background-color: #000000; }
        .kanban-column { min-width: 300px; max-width: 300px; }
        .card-lead { transition: transform 0.2s, box-shadow 0.2s; cursor: grab; }
        .card-lead:active { cursor: grabbing; }
        .card-lead:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(168, 85, 247, 0.14); }
        /* Custom Scrollbar for horizontal view */
        .kanban-container { scrollbar-width: thin; scrollbar-color: #3f3f46 #0a0a0c; }
        .kanban-container::-webkit-scrollbar { height: 8px; }
        .kanban-container::-webkit-scrollbar-track { background: #0a0a0c; }
        .kanban-container::-webkit-scrollbar-thumb { background-color: #3f3f46; border-radius: 4px; }
        .ghost-card { opacity: 0.5; background: rgba(168, 85, 247, 0.1); border: 2px dashed #a855f7; }

        @media (max-width: 1024px) {
            body {
                overflow: auto !important;
                height: auto !important;
            }
            /* Override tailwind overflow-hidden on the main wrapper */
            .flex-1.flex.flex-col.min-w-0.overflow-hidden {
                overflow: visible !important;
                height: auto !important;
            }
            .kanban-container {
                overflow: visible !important;
                height: auto !important;
                padding: 1rem;
                flex: none !important;
            }
            #board {
                flex-direction: column;
                height: auto;
                display: flex;
            }
            .kanban-column {
                min-width: 100%;
                max-width: 100%;
                margin-bottom: 2rem;
                height: auto;
            }
        }
    </style>
</head>
<body class="flex h-screen overflow-hidden bg-gray-50">

    <!-- Sidebar -->
    <?php include __DIR__ . '/partials/admin_sidebar.php'; ?>

    <!-- Main Content -->
    <div class="flex-1 flex flex-col min-w-0 overflow-hidden">
        
        <!-- Mobile Header -->
        <!-- Mobile Header -->
        <header class="lg:hidden bg-white border-b border-gray-200 h-16 flex items-center justify-between px-4 shrink-0 top-0 sticky z-20">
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

        <!-- Toolbar -->
        <div class="bg-white border-b border-gray-200 px-4 md:px-6 py-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shrink-0">
            <div>
                <h1 class="text-lg md:text-2xl font-extrabold text-gray-900 tracking-tight">Funil de Vendas</h1>
                <p class="text-xs text-gray-500 font-medium">Gerencie seus leads e oportunidades</p>
            </div>
            <div class="flex items-center gap-2 w-full sm:w-auto">
                <div class="relative flex-1 sm:w-64">
                    <input type="text" id="searchLead" placeholder="Buscar lead..." class="w-full pl-9 pr-3 py-2 border border-gray-200 rounded-xl text-xs focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                    <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                </div>
                <button onclick="openLeadColumnsModal()" class="px-3.5 py-2 bg-white border border-gray-200 text-gray-700 hover:text-blue-600 hover:bg-gray-50 rounded-xl text-xs font-semibold shadow-xs transition flex items-center justify-center gap-1.5 shrink-0 whitespace-nowrap" title="Gerenciar colunas do Funil">
                    <i class="fas fa-sliders-h text-gray-400"></i>
                    <span>Colunas</span>
                </button>
                <button onclick="openNewLeadModal()" class="bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white px-3.5 py-2 rounded-xl text-xs font-semibold flex items-center justify-center gap-1.5 transition-colors shadow-sm shrink-0 whitespace-nowrap">
                    <i class="fas fa-plus text-xs"></i>
                    <span>Novo Lead</span>
                </button>
            </div>
        </div>

        <!-- KPI Stats -->
        <div class="px-4 md:px-6 py-3.5 grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4 bg-white border-b border-gray-200 shrink-0">
            <!-- Total Leads -->
            <div class="bg-white p-3.5 sm:p-4 rounded-xl border border-gray-100 shadow-sm flex items-center justify-between hover:shadow-md transition-shadow">
                <div>
                    <span class="text-[10px] sm:text-xs font-bold text-gray-400 uppercase tracking-wider">Total Leads</span>
                    <div class="text-lg sm:text-2xl font-black text-gray-800 mt-0.5 sm:mt-1" id="statTotalLeads">--</div>
                </div>
                <div class="p-2.5 sm:p-3 rounded-lg bg-blue-50 text-blue-600 shrink-0">
                    <i class="fas fa-users text-base sm:text-xl"></i>
                </div>
            </div>

            <!-- Leads Ativos -->
            <div class="bg-white p-3.5 sm:p-4 rounded-xl border border-gray-100 shadow-sm flex items-center justify-between hover:shadow-md transition-shadow">
                <div>
                    <span class="text-[10px] sm:text-xs font-bold text-gray-400 uppercase tracking-wider">Em Negociação</span>
                    <div class="text-lg sm:text-2xl font-black text-gray-800 mt-0.5 sm:mt-1" id="statActiveLeads">--</div>
                </div>
                <div class="p-2.5 sm:p-3 rounded-lg bg-yellow-50 text-yellow-600 shrink-0">
                    <i class="fas fa-running text-base sm:text-xl"></i>
                </div>
            </div>

            <!-- Conversão -->
            <div class="bg-white p-3.5 sm:p-4 rounded-xl border border-gray-100 shadow-sm flex items-center justify-between hover:shadow-md transition-shadow">
                <div>
                    <span class="text-[10px] sm:text-xs font-bold text-gray-400 uppercase tracking-wider">Convertidos</span>
                    <div class="flex items-end gap-1 sm:gap-2">
                        <div class="text-lg sm:text-2xl font-black text-gray-800 mt-0.5 sm:mt-1" id="statWonLeads">--</div>
                        <div class="text-[10px] text-green-600 font-bold mb-0.5 bg-green-50 px-1 py-0.2 rounded" id="statConversionRate">0%</div>
                    </div>
                </div>
                <div class="p-2.5 sm:p-3 rounded-lg bg-green-50 text-green-600 shrink-0">
                    <i class="fas fa-check-circle text-base sm:text-xl"></i>
                </div>
            </div>
            
            <!-- Pipeline -->
            <div class="bg-white p-3.5 sm:p-4 rounded-xl border border-gray-100 shadow-sm flex items-center justify-between hover:shadow-md transition-shadow">
                <div>
                    <span class="text-[10px] sm:text-xs font-bold text-gray-400 uppercase tracking-wider">Valor em Pipeline</span>
                    <div class="text-lg sm:text-2xl font-black text-gray-800 mt-0.5 sm:mt-1" id="statPipelineValue">R$ 0,00</div>
                </div>
                <div class="p-2.5 sm:p-3 rounded-lg bg-indigo-50 text-indigo-600 shrink-0">
                    <i class="fas fa-hand-holding-usd text-base sm:text-xl"></i>
                </div>
            </div>
        </div>

        <!-- Kanban Board -->
        <div class="flex-1 overflow-x-auto overflow-y-auto p-4 sm:p-6 bg-gray-100 kanban-container">
            <div class="flex h-full space-x-4 pb-2" id="board">
                <!-- Columns will be rendered by JS -->
                <div class="flex items-center justify-center w-full h-full text-gray-500">
                    <i class="fas fa-circle-notch fa-spin mr-2"></i> Carregando Kanban...
                </div>
            </div>
        </div>

    </div>

    <!-- Modals -->
    <?php include __DIR__ . '/partials/modal_lead_new.php'; ?>
    <?php include __DIR__ . '/partials/modal_lead_detail.php'; ?>
    <?php include __DIR__ . '/partials/modal_schedule_meeting.php'; ?>

    <!-- Modal Gerenciar Colunas do Funil de Leads -->
    <div id="modalLeadColumns" class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900 bg-opacity-50 hidden transition-opacity">
        <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg mx-4 p-6 relative max-h-[90vh] flex flex-col">
            <div class="flex items-center justify-between pb-4 border-b border-gray-100">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center font-bold">
                        <i class="fas fa-sliders-h text-lg"></i>
                    </div>
                    <div>
                        <h3 class="text-base font-bold text-gray-900">Gerenciar Colunas do Funil</h3>
                        <p class="text-xs text-gray-500">Exiba, oculte, crie ou exclua etapas do pipeline</p>
                    </div>
                </div>
                <button onclick="closeLeadColumnsModal()" class="text-gray-400 hover:text-gray-600 p-2">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <!-- Lista de Colunas -->
            <div class="flex-1 overflow-y-auto py-4 space-y-2.5" id="leadColumnsList">
                <!-- Renderizado via JS -->
            </div>

            <!-- Formulário Adicionar / Editar Coluna -->
            <div class="pt-4 border-t border-gray-100">
                <h4 class="text-xs font-bold text-gray-700 uppercase tracking-wider mb-2" id="leadColumnFormTitle">Criar Nova Coluna</h4>
                <form id="formLeadColumn" onsubmit="saveLeadColumn(event)" class="space-y-3">
                    <input type="hidden" id="leadColumnFormKey" value="">
                    
                    <div class="flex gap-2">
                        <input type="text" id="leadColumnFormLabel" required placeholder="Nome da etapa (ex: Reunião Agendada...)" class="flex-1 px-3 py-2 text-xs border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 outline-none">
                        
                        <button type="submit" id="btnSaveLeadColumn" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-xs font-semibold shadow-xs transition flex items-center gap-1.5 shrink-0">
                            <i class="fas fa-plus"></i> <span id="btnSaveLeadColumnText">Adicionar</span>
                        </button>
                        <button type="button" id="btnCancelEditLeadColumn" onclick="resetLeadColumnForm()" class="hidden px-3 py-2 bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-lg text-xs font-medium transition shrink-0">
                            Cancelar
                        </button>
                    </div>

                    <!-- Seletor de Cores -->
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="text-[11px] text-gray-500 font-medium">Cor:</span>
                        <input type="hidden" id="leadColumnFormColor" value="blue">
                        <div class="flex items-center gap-1.5" id="leadColumnColorPicker">
                            <button type="button" onclick="selectLeadColumnColor('blue')" data-color="blue" class="lead-color-btn w-6 h-6 rounded-full bg-blue-500 ring-2 ring-blue-500 ring-offset-2 transition" title="Azul"></button>
                            <button type="button" onclick="selectLeadColumnColor('emerald')" data-color="emerald" class="lead-color-btn w-6 h-6 rounded-full bg-emerald-500 transition" title="Verde"></button>
                            <button type="button" onclick="selectLeadColumnColor('amber')" data-color="amber" class="lead-color-btn w-6 h-6 rounded-full bg-amber-400 transition" title="Amarelo / Laranja"></button>
                            <button type="button" onclick="selectLeadColumnColor('purple')" data-color="purple" class="lead-color-btn w-6 h-6 rounded-full bg-purple-500 transition" title="Roxo"></button>
                            <button type="button" onclick="selectLeadColumnColor('rose')" data-color="rose" class="lead-color-btn w-6 h-6 rounded-full bg-rose-500 transition" title="Rosa / Vermelho"></button>
                            <button type="button" onclick="selectLeadColumnColor('cyan')" data-color="cyan" class="lead-color-btn w-6 h-6 rounded-full bg-cyan-500 transition" title="Ciano"></button>
                            <button type="button" onclick="selectLeadColumnColor('indigo')" data-color="indigo" class="lead-color-btn w-6 h-6 rounded-full bg-indigo-500 transition" title="Índigo"></button>
                            <button type="button" onclick="selectLeadColumnColor('slate')" data-color="slate" class="lead-color-btn w-6 h-6 rounded-full bg-slate-400 transition" title="Cinza"></button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Logic -->
    <script src="js/crm_leads.js?v=<?= time() ?>"></script>

</body>
</html>
