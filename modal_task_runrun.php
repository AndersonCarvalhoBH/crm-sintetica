<!-- ================================================================= -->
<!-- MODAL DE CRIAÇÃO E DETALHE DE TAREFAS - ESTILO RUNRUN.IT          -->
<!-- ================================================================= -->

<style>
/* Estilos Customizados Runrun.it */
.runrun-editor:empty:before {
    content: attr(data-placeholder);
    color: #9ca3af;
    pointer-events: none;
    display: block;
}
.runrun-mention {
    background: #e0f2fe;
    color: #0284c7;
    padding: 2px 6px;
    border-radius: 4px;
    font-weight: 600;
    font-size: 0.9em;
}
.runrun-badge-yellow {
    background: #fef08a;
    color: #854d0e;
    padding: 2px 8px;
    border-radius: 4px;
    font-size: 11px;
    font-weight: 700;
    display: inline-block;
}
.runrun-chat-bubble-mine {
    background-color: #f0f7ff;
    border: 1px solid #bfdbfe;
    border-radius: 16px 16px 2px 16px;
}
.runrun-chat-bubble-other {
    background-color: #f3f4f6;
    border: 1px solid #e5e7eb;
    border-radius: 16px 16px 16px 2px;
}
.runrun-timer-pulse {
    animation: runrunPulse 1.5s infinite;
}
@keyframes runrunPulse {
    0% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.5); }
    70% { box-shadow: 0 0 0 10px rgba(239, 68, 68, 0); }
    100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0); }
}
</style>

<!-- ================================================================= -->
<!-- 1. MODAL CRIAR NOVA TAREFA (RUNRUN.IT PRINT 2)                    -->
<!-- ================================================================= -->
<div id="runrunCreateModal" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm hidden items-center justify-center z-[70] p-4 overflow-y-auto">
    <div class="bg-white w-full max-w-3xl rounded-2xl shadow-2xl border border-gray-100 flex flex-col my-6 max-h-[92vh] overflow-hidden transition-all transform animate-fadeIn">
        
        <!-- Header -->
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between bg-white shrink-0">
            <div class="flex items-center gap-2">
                <h3 class="text-base font-semibold text-gray-800">Criar nova tarefa</h3>
                <span class="text-gray-400 hover:text-gray-600 cursor-pointer" title="Preencha os campos para criar uma demanda"><i class="fas fa-question-circle text-sm"></i></span>
            </div>
            <button type="button" onclick="closeRunrunCreateModal()" class="w-8 h-8 rounded-full hover:bg-gray-100 text-gray-400 hover:text-gray-600 flex items-center justify-center transition">
                <i class="fas fa-times text-sm"></i>
            </button>
        </div>

        <!-- Body Form -->
        <form id="runrunCreateForm" onsubmit="submitRunrunCreateTask(event, false)" class="flex-1 overflow-y-auto p-6 space-y-4">
            <input type="hidden" id="createTaskPriority" value="medium">
            
            <!-- Linha 1: Título e Bandeira de Prioridade -->
            <div class="flex items-center gap-2 border-b border-gray-200 pb-2 focus-within:border-blue-500 transition">
                <input type="text" id="createTaskTitle" required
                    class="w-full text-base md:text-lg font-medium text-gray-800 placeholder-gray-400 border-none focus:outline-none focus:ring-0 px-0"
                    placeholder="Título da tarefa">
                
                <!-- Bandeira de Prioridade -->
                <div class="relative">
                    <button type="button" id="btnCreatePriorityFlag" onclick="toggleCreatePriorityMenu()"
                        class="p-2 rounded-lg hover:bg-gray-100 text-yellow-500 transition" title="Prioridade: Média">
                        <i class="fas fa-flag text-base"></i>
                    </button>
                    <!-- Menu Dropdown Prioridade -->
                    <div id="menuCreatePriority" class="hidden absolute right-0 mt-1 w-40 bg-white border border-gray-200 rounded-xl shadow-lg py-1 z-30">
                        <button type="button" onclick="setCreatePriority('low', 'text-green-500', 'Baixa')" class="w-full px-3 py-2 text-left text-xs font-medium text-gray-700 hover:bg-green-50 flex items-center gap-2">
                            <i class="fas fa-flag text-green-500"></i> Baixa
                        </button>
                        <button type="button" onclick="setCreatePriority('medium', 'text-yellow-500', 'Média')" class="w-full px-3 py-2 text-left text-xs font-medium text-gray-700 hover:bg-yellow-50 flex items-center gap-2">
                            <i class="fas fa-flag text-yellow-500"></i> Média
                        </button>
                        <button type="button" onclick="setCreatePriority('high', 'text-orange-500', 'Alta')" class="w-full px-3 py-2 text-left text-xs font-medium text-gray-700 hover:bg-orange-50 flex items-center gap-2">
                            <i class="fas fa-flag text-orange-500"></i> Alta
                        </button>
                        <button type="button" onclick="setCreatePriority('urgent', 'text-red-500', 'Urgente')" class="w-full px-3 py-2 text-left text-xs font-medium text-gray-700 hover:bg-red-50 flex items-center gap-2">
                            <i class="fas fa-flag text-red-500"></i> Urgente
                        </button>
                    </div>
                </div>
            </div>

            <!-- Linha 2: Alocados -->
            <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-center">
                <label class="md:col-span-3 text-xs font-semibold text-gray-600 flex items-center gap-1">
                    Alocados <i class="fas fa-question-circle text-gray-400 text-[10px]" title="Colaboradores que trabalharão nesta tarefa"></i>
                </label>
                <div class="md:col-span-9 flex items-center gap-2">
                    <!-- Alternador Usuário / Equipe -->
                    <div class="inline-flex rounded-lg border border-gray-200 p-0.5 bg-gray-50 shrink-0">
                        <button type="button" id="btnAllocUser" onclick="setAllocMode('user')" class="px-2.5 py-1 text-xs rounded-md font-medium bg-blue-600 text-white shadow-sm" title="Seleção de colaboradores">
                            <i class="fas fa-user"></i>
                        </button>
                        <button type="button" id="btnAllocTeam" onclick="toggleSelectAllTeam('create')" class="px-2.5 py-1 text-xs rounded-md font-medium text-gray-500 hover:text-gray-700" title="Marcar toda a equipe">
                            <i class="fas fa-users"></i>
                        </button>
                    </div>
                    <!-- Seletor Multi-Colaboradores -->
                    <div class="relative flex-1" id="createAssigneesContainer">
                        <button type="button" id="btnOpenCreateAssignees" onclick="toggleAssigneeDropdown('create', event)"
                            class="w-full min-h-[34px] px-2.5 py-1 text-xs rounded-lg border border-gray-200 bg-white hover:border-blue-400 text-left flex items-center justify-between gap-1 transition focus:outline-none focus:ring-2 focus:ring-blue-500">
                            <div id="createAssigneeBadges" class="flex flex-wrap items-center gap-1.5 flex-1 min-w-0 py-0.5">
                                <span class="text-gray-400">Quem trabalhará na tarefa?</span>
                            </div>
                            <div class="flex items-center gap-1.5 text-gray-400 shrink-0 ml-1">
                                <span id="createAssigneeCount" class="hidden text-[10px] font-bold px-1.5 py-0.5 rounded-full bg-blue-100 text-blue-700"></span>
                                <i class="fas fa-chevron-down text-[10px] transition-transform duration-150" id="createAssigneeChevron"></i>
                            </div>
                        </button>
                        <input type="hidden" id="createTaskAssignee" name="assigned_to" value="">

                        <!-- Dropdown Multi-select -->
                        <div id="createAssigneesDropdown" class="hidden absolute left-0 right-0 top-full mt-1 bg-white border border-gray-200 rounded-xl shadow-xl z-50 overflow-hidden">
                            <div class="p-2 border-b border-gray-100 bg-gray-50 flex items-center justify-between gap-2">
                                <div class="relative flex-1">
                                    <i class="fas fa-search absolute left-2.5 top-1/2 -translate-y-1/2 text-gray-400 text-[10px]"></i>
                                    <input type="text" id="createAssigneeSearch" placeholder="Buscar colaborador..." oninput="filterAssigneeOptions('create')"
                                        class="w-full pl-7 pr-2 py-1 text-xs rounded-md border border-gray-200 bg-white focus:outline-none focus:ring-1 focus:ring-blue-500">
                                </div>
                                <button type="button" onclick="toggleSelectAllTeam('create')" class="text-[11px] font-semibold text-blue-600 hover:text-blue-800 whitespace-nowrap px-1.5 py-0.5 rounded hover:bg-blue-50">
                                    Toda a equipe
                                </button>
                            </div>
                            <div id="createAssigneesList" class="max-h-48 overflow-y-auto p-1.5 space-y-0.5"></div>
                            <div class="p-1.5 bg-gray-50 border-t border-gray-100 flex items-center justify-between text-[11px] text-gray-500">
                                <span id="createAssigneesSummary">0 selecionado(s)</span>
                                <button type="button" onclick="closeAssigneeDropdown('create')" class="px-2 py-0.5 text-xs font-medium text-white bg-blue-600 hover:bg-blue-700 rounded-md">
                                    Pronto
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Linha 3: Quadro / Etapa -->
            <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-center">
                <label class="md:col-span-3 text-xs font-semibold text-gray-600 flex items-center gap-1">
                    Quadro / Etapa <i class="fas fa-question-circle text-gray-400 text-[10px]"></i>
                </label>
                <div class="md:col-span-9 grid grid-cols-2 gap-2">
                    <select id="createTaskStatus" class="px-3 py-1.5 text-xs rounded-lg border border-gray-200 text-gray-700 focus:ring-2 focus:ring-blue-500 bg-white">
                        <option value="not_started">Não Iniciado (Backlog)</option>
                        <option value="in_progress">Em Progresso</option>
                        <option value="testing">Em Teste</option>
                        <option value="awaiting_feedback">Aguardando Feedback</option>
                        <option value="completed">Concluído</option>
                    </select>
                    <input type="text" id="createTaskBoardName" readonly value="Geral" class="px-3 py-1.5 text-xs rounded-lg border border-gray-200 bg-gray-50 text-gray-600 font-medium">
                </div>
            </div>

            <!-- Linha 4: Tipo -->
            <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-center">
                <label class="md:col-span-3 text-xs font-semibold text-gray-600 flex items-center gap-1">
                    Tipo <span class="text-red-500">*</span>
                </label>
                <div class="md:col-span-9">
                    <select id="createTaskType" class="w-full px-3 py-1.5 text-xs rounded-lg border border-gray-200 text-gray-700 focus:ring-2 focus:ring-blue-500 bg-white">
                        <option value="Ajustes no site">Ajustes no site</option>
                        <option value="Site">Site / Landing Page</option>
                        <option value="Design">Design / Arte / Criativo</option>
                        <option value="Programação">Programação / Sistema</option>
                        <option value="Bug / Correção">Bug / Correção</option>
                        <option value="Marketing / Tráfego">Marketing / Tráfego</option>
                        <option value="Conteúdo / Copy">Conteúdo / Copy</option>
                        <option value="Reunião">Reunião / Atendimento</option>
                    </select>
                </div>
            </div>

            <!-- Linha 5: Cliente (Ligada ou não a um cliente) -->
            <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-center">
                <label class="md:col-span-3 text-xs font-semibold text-gray-600 flex items-center gap-1">
                    Cliente <i class="fas fa-user-circle text-gray-400 text-[10px]" title="Vincular a um cliente ou deixar como demanda interna"></i>
                </label>
                <div class="md:col-span-9">
                    <select id="createTaskClient" onchange="onRunrunClientChange('create')" class="w-full px-3 py-1.5 text-xs rounded-lg border border-gray-200 text-gray-700 focus:ring-2 focus:ring-blue-500 bg-white">
                        <option value="">Sem cliente (Demanda Interna / Geral)</option>
                    </select>
                </div>
            </div>

            <!-- Linha 6: Projetos do Cliente -->
            <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-center" id="rowCreateTaskProject">
                <label class="md:col-span-3 text-xs font-semibold text-gray-600 flex items-center gap-1">
                    Projeto <i class="fas fa-folder text-gray-400 text-[10px]"></i>
                </label>
                <div class="md:col-span-9">
                    <select id="createTaskProject" class="w-full px-3 py-1.5 text-xs rounded-lg border border-gray-200 text-gray-700 focus:ring-2 focus:ring-blue-500 bg-white">
                        <option value="">Selecione primeiro um cliente acima...</option>
                    </select>
                    <p class="text-[10px] text-gray-400 mt-0.5" id="helpCreateTaskProject">Selecione um cliente para carregar os projetos correspondentes.</p>
                </div>
            </div>

            <!-- Linha 6: Rich Text Editor Runrun.it -->
            <div class="border border-gray-200 rounded-xl overflow-hidden focus-within:border-blue-500 transition mt-2">
                <!-- Toolbar Runrun.it -->
                <div class="bg-gray-50/80 border-b border-gray-200 px-3 py-1.5 flex flex-wrap items-center gap-1 text-gray-600 text-xs">
                    <button type="button" onclick="document.execCommand('undo')" class="p-1 hover:bg-gray-200 rounded" title="Desfazer"><i class="fas fa-undo"></i></button>
                    <button type="button" onclick="document.execCommand('redo')" class="p-1 hover:bg-gray-200 rounded" title="Refazer"><i class="fas fa-redo"></i></button>
                    <div class="h-4 w-px bg-gray-300 mx-1"></div>
                    
                    <select onchange="document.execCommand('formatBlock', false, this.value)" class="text-xs bg-transparent border-none py-0.5 pl-1 pr-6 focus:ring-0 text-gray-700 cursor-pointer">
                        <option value="<p>">Parágrafo</option>
                        <option value="<h1>">Heading 1</option>
                        <option value="<h2>">Heading 2</option>
                        <option value="<h3>">Heading 3</option>
                    </select>
                    <div class="h-4 w-px bg-gray-300 mx-1"></div>

                    <button type="button" onclick="document.execCommand('bold')" class="p-1 hover:bg-gray-200 rounded font-bold" title="Negrito">B</button>
                    <button type="button" onclick="document.execCommand('italic')" class="p-1 hover:bg-gray-200 rounded italic font-serif" title="Itálico">I</button>
                    <button type="button" onclick="document.execCommand('underline')" class="p-1 hover:bg-gray-200 rounded underline" title="Sublinhado">U</button>
                    <button type="button" onclick="document.execCommand('strikeThrough')" class="p-1 hover:bg-gray-200 rounded line-through" title="Tachado">S</button>
                    <div class="h-4 w-px bg-gray-300 mx-1"></div>

                    <button type="button" onclick="document.execCommand('insertUnorderedList')" class="p-1 hover:bg-gray-200 rounded" title="Lista de pontos"><i class="fas fa-list-ul"></i></button>
                    <button type="button" onclick="document.execCommand('insertOrderedList')" class="p-1 hover:bg-gray-200 rounded" title="Lista numerada"><i class="fas fa-list-ol"></i></button>
                    <button type="button" onclick="insertChecklistToEditor('createTaskEditor')" class="p-1 hover:bg-gray-200 rounded" title="Checklist"><i class="fas fa-check-square"></i></button>
                    <button type="button" onclick="document.execCommand('formatBlock', false, '<blockquote>')" class="p-1 hover:bg-gray-200 rounded" title="Citação"><i class="fas fa-quote-right"></i></button>
                    <button type="button" onclick="insertLinkToEditor()" class="p-1 hover:bg-gray-200 rounded" title="Inserir Link"><i class="fas fa-link"></i></button>
                </div>

                <!-- Editor Editable -->
                <div id="createTaskEditor" contenteditable="true"
                    data-placeholder="Digite uma breve descrição para a tarefa aqui..."
                    class="runrun-editor min-h-[140px] max-h-[220px] overflow-y-auto p-4 text-xs md:text-sm text-gray-700 focus:outline-none">
                </div>
            </div>

            <!-- Gaveta de Campos Adicionais (Datas, Estimativa) -->
            <div id="createTaskExtraFields" class="grid grid-cols-1 md:grid-cols-2 gap-3 pt-2">
                <div>
                    <label class="block text-[11px] font-semibold text-gray-600 mb-1">Início desejado</label>
                    <input type="datetime-local" id="createTaskDesiredStart" class="w-full px-3 py-1.5 text-xs rounded-lg border border-gray-200 text-gray-700 bg-white">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-gray-600 mb-1">Entrega desejada</label>
                    <input type="datetime-local" id="createTaskDesiredDue" class="w-full px-3 py-1.5 text-xs rounded-lg border border-gray-200 text-gray-700 bg-white">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-gray-600 mb-1">Horas estimadas (Estimativa)</label>
                    <input type="number" step="0.5" min="0" id="createTaskEstimatedHours" placeholder="ex: 4.0" class="w-full px-3 py-1.5 text-xs rounded-lg border border-gray-200 text-gray-700 bg-white">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-gray-600 mb-1">Tags (separadas por vírgula)</label>
                    <input type="text" id="createTaskTags" placeholder="urgente, site, landing" class="w-full px-3 py-1.5 text-xs rounded-lg border border-gray-200 text-gray-700 bg-white">
                </div>
            </div>
        </form>

        <!-- Footer / Barra Inferior com Atalhos e Ações -->
        <div class="px-6 py-3.5 bg-gray-50 border-t border-gray-100 flex items-center justify-between shrink-0">
            <!-- Atalhos de Ícones à Esquerda -->
            <div class="flex items-center gap-2 text-gray-400">
                <button type="button" onclick="document.getElementById('createTaskDesiredDue').focus()" class="p-1.5 hover:text-blue-600 hover:bg-white rounded-lg transition" title="Definir Data"><i class="fas fa-calendar-alt"></i></button>
                <button type="button" onclick="document.getElementById('createTaskAssignee').focus()" class="p-1.5 hover:text-blue-600 hover:bg-white rounded-lg transition" title="Alocar Pessoa"><i class="fas fa-user-plus"></i></button>
                <button type="button" onclick="document.getElementById('createTaskTags').focus()" class="p-1.5 hover:text-blue-600 hover:bg-white rounded-lg transition" title="Adicionar Tags"><i class="fas fa-tag"></i></button>
            </div>

            <!-- Botões de Ação à Direita -->
            <div class="flex items-center gap-2">
                <button type="button" onclick="closeRunrunCreateModal()" class="px-4 py-2 text-xs font-semibold text-gray-500 hover:text-gray-700 hover:bg-gray-200/70 rounded-xl transition">
                    Descartar
                </button>
                <button type="button" onclick="document.getElementById('runrunCreateForm').dispatchEvent(new Event('submit', {cancelable: true, bubbles: true}))" class="px-4 py-2 text-xs font-semibold text-blue-600 hover:bg-blue-50 border border-blue-200 rounded-xl transition">
                    Salvar
                </button>
                <button type="button" onclick="submitRunrunCreateTask(event, true)" class="px-4 py-2 text-xs font-semibold text-white bg-blue-600 hover:bg-blue-700 rounded-xl shadow-sm hover:shadow transition flex items-center gap-1.5">
                    <i class="fas fa-plus text-[10px]"></i> Salvar e Criar outra
                </button>
            </div>
        </div>

    </div>
</div>


<!-- ================================================================= -->
<!-- 2. MODAL DETALHE DA TAREFA (RUNRUN.IT PRINTS 3 E 4)               -->
<!-- ================================================================= -->
<div id="runrunDetailModal" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm hidden items-center justify-center z-[70] p-2 md:p-6 overflow-y-auto">
    <div class="bg-white w-full max-w-6xl rounded-2xl shadow-2xl border border-gray-100 flex flex-col my-auto max-h-[95vh] overflow-hidden transition-all transform animate-fadeIn">
        
        <!-- Header da Tarefa Aberta -->
        <div class="px-6 py-3.5 border-b border-gray-200 flex items-center justify-between bg-white shrink-0">
            <!-- Lado Esquerdo: Play/Pause, Checkbox Concluir, Cronômetro e Avatares -->
            <div class="flex items-center gap-3">
                <!-- Botão Play/Pause -->
                <button type="button" id="btnRunrunTimer" onclick="toggleRunrunTimer()"
                    class="w-9 h-9 rounded-xl bg-blue-600 hover:bg-blue-700 text-white flex items-center justify-center shadow-md transition transform active:scale-95"
                    title="Iniciar / Pausar Cronômetro">
                    <i class="fas fa-play text-xs" id="iconRunrunTimer"></i>
                </button>

                <!-- Checkbox / Botão Concluir -->
                <button type="button" id="btnRunrunComplete" onclick="toggleRunrunCompleteTask()"
                    class="w-9 h-9 rounded-xl border border-gray-300 hover:border-green-500 hover:bg-green-50 text-gray-400 hover:text-green-600 flex items-center justify-center transition"
                    title="Concluir tarefa">
                    <i class="fas fa-check text-xs"></i>
                </button>

                <!-- Display Digital do Cronômetro -->
                <div class="flex items-center gap-1.5 font-mono text-xl md:text-2xl font-bold tracking-tight text-gray-900 bg-gray-50 px-3 py-1 rounded-xl border border-gray-200">
                    <span id="runrunTimerDisplay">00:00:00</span>
                    <button type="button" onclick="openRunrunManualTimeModal()" class="text-gray-400 hover:text-blue-600 transition p-1 rounded-md hover:bg-gray-200/60" title="Inserir ou ajustar tempo manualmente">
                        <i class="fas fa-edit text-xs"></i>
                    </button>
                </div>

                <!-- Avatares dos Alocados -->
                <div class="flex items-center -space-x-2 overflow-hidden ml-2" id="runrunAssignedAvatars">
                    <img id="detailAssigneeAvatar" src="" class="inline-block h-8 w-8 rounded-full ring-2 ring-white object-cover hidden" alt="Responsável">
                </div>
                <button type="button" onclick="toggleAssigneeDropdown('detail', event)" class="w-8 h-8 rounded-full border border-dashed border-gray-300 text-gray-400 hover:text-blue-600 hover:border-blue-500 flex items-center justify-center text-xs transition" title="Alocar colaboradores">
                    <i class="fas fa-user-plus text-[10px]"></i>
                </button>
            </div>

            <!-- Lado Direito: Compartilhar, Prioridade, Menu e Fechar -->
            <div class="flex items-center gap-2">
                <button type="button" onclick="shareRunrunTask()" class="hidden md:inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-gray-600 hover:bg-gray-100 rounded-lg transition">
                    <i class="fas fa-share-alt"></i> Compartilhar
                </button>
                
                <!-- Bandeira de Prioridade no Detalhe -->
                <div class="relative">
                    <button type="button" id="btnDetailPriorityFlag" onclick="toggleDetailPriorityMenu()" class="p-2 rounded-lg hover:bg-gray-100 text-yellow-500 transition">
                        <i class="fas fa-flag text-sm"></i>
                    </button>
                    <div id="menuDetailPriority" class="hidden absolute right-0 mt-1 w-36 bg-white border border-gray-200 rounded-xl shadow-lg py-1 z-30">
                        <button type="button" onclick="setDetailPriority('low', 'text-green-500')" class="w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-green-50 flex items-center gap-2"><i class="fas fa-flag text-green-500"></i> Baixa</button>
                        <button type="button" onclick="setDetailPriority('medium', 'text-yellow-500')" class="w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-yellow-50 flex items-center gap-2"><i class="fas fa-flag text-yellow-500"></i> Média</button>
                        <button type="button" onclick="setDetailPriority('high', 'text-orange-500')" class="w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-orange-50 flex items-center gap-2"><i class="fas fa-flag text-orange-500"></i> Alta</button>
                        <button type="button" onclick="setDetailPriority('urgent', 'text-red-500')" class="w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-red-50 flex items-center gap-2"><i class="fas fa-flag text-red-500"></i> Urgente</button>
                    </div>
                </div>

                <button type="button" onclick="deleteRunrunTaskFromModal()" class="p-2 rounded-lg hover:bg-red-50 text-gray-400 hover:text-red-600 transition" title="Excluir tarefa">
                    <i class="fas fa-trash-alt text-sm"></i>
                </button>

                <div class="h-5 w-px bg-gray-200 mx-1"></div>

                <button type="button" onclick="closeRunrunDetailModal()" class="w-8 h-8 rounded-full hover:bg-gray-100 text-gray-400 hover:text-gray-600 flex items-center justify-center transition">
                    <i class="fas fa-times text-sm"></i>
                </button>
            </div>
        </div>

        <!-- Corpo Principal (2 Colunas: Esquerda = Abas/Conteúdo, Direita = Sidebar) -->
        <div class="flex flex-col md:flex-row flex-1 overflow-hidden">
            
            <!-- ============================================== -->
            <!-- COLUNA ESQUERDA: CONTEÚDO PRINCIPAL E ABAS     -->
            <!-- ============================================== -->
            <div class="flex-1 overflow-y-auto p-6 flex flex-col bg-white">
                
                <!-- Título da Tarefa (Editável) e Metadados de Criação -->
                <div class="mb-5">
                    <input type="text" id="detailTaskTitle" onchange="autoSaveRunrunTask()"
                        class="text-xl md:text-2xl font-bold text-gray-900 w-full border-none focus:outline-none focus:ring-2 focus:ring-blue-500 rounded-lg px-2 py-1 -ml-2 transition"
                        placeholder="Nome da tarefa">
                    
                    <div class="flex items-center gap-2 mt-1 text-xs text-gray-500 font-medium">
                        <span class="font-mono text-gray-700">#<span id="detailTaskId">0</span></span>
                        <span>•</span>
                        <span>Criada por <strong id="detailTaskCreatedBy" class="text-gray-700">Admin</strong> em <span id="detailTaskCreatedAt">-</span></span>
                    </div>
                </div>

                <!-- Abas Estilo Runrun.it -->
                <div class="border-b border-gray-200 mb-5 shrink-0">
                    <div class="flex gap-4 md:gap-8 overflow-x-auto no-scrollbar">
                        <button type="button" class="runrun-tab active py-2.5 border-b-2 border-blue-600 text-blue-600 font-semibold text-xs md:text-sm flex items-center gap-1.5 transition whitespace-nowrap"
                            data-tab="description" onclick="switchRunrunTab('description')">
                            <i class="fas fa-align-left text-xs"></i> Descrição
                        </button>
                        <button type="button" class="runrun-tab py-2.5 border-b-2 border-transparent text-gray-500 hover:text-gray-900 font-semibold text-xs md:text-sm flex items-center gap-1.5 transition whitespace-nowrap"
                            data-tab="requirements" onclick="switchRunrunTab('requirements')">
                            <i class="fas fa-tasks text-xs"></i> Requisitos da etapa
                            <span id="badgeReqCount" class="ml-1 px-1.5 py-0.5 bg-gray-100 text-gray-600 rounded-full text-[10px]">0</span>
                        </button>
                        <button type="button" class="runrun-tab py-2.5 border-b-2 border-transparent text-gray-500 hover:text-gray-900 font-semibold text-xs md:text-sm flex items-center gap-1.5 transition whitespace-nowrap"
                            data-tab="comments" onclick="switchRunrunTab('comments')">
                            <i class="fas fa-comments text-xs"></i> Comentários
                            <span id="badgeCommentsCount" class="ml-1 px-1.5 py-0.5 bg-blue-100 text-blue-700 rounded-full text-[10px] font-bold">0</span>
                        </button>
                        <button type="button" class="runrun-tab py-2.5 border-b-2 border-transparent text-gray-500 hover:text-gray-900 font-semibold text-xs md:text-sm flex items-center gap-1.5 transition whitespace-nowrap"
                            data-tab="attachments" onclick="switchRunrunTab('attachments')">
                            <i class="fas fa-paperclip text-xs"></i> Anexos
                            <span id="badgeAttachmentsCount" class="ml-1 px-1.5 py-0.5 bg-gray-100 text-gray-600 rounded-full text-[10px]">0</span>
                        </button>
                        <button type="button" class="runrun-tab py-2.5 border-b-2 border-transparent text-gray-500 hover:text-gray-900 font-semibold text-xs md:text-sm flex items-center gap-1.5 transition whitespace-nowrap"
                            data-tab="subtasks" onclick="switchRunrunTab('subtasks')">
                            <i class="fas fa-sitemap text-xs"></i> Subtarefas
                            <span id="badgeSubtasksCount" class="ml-1 px-1.5 py-0.5 bg-gray-100 text-gray-600 rounded-full text-[10px]">0</span>
                        </button>
                    </div>
                </div>

                <!-- Conteúdo das Abas -->
                <div class="flex-1 flex flex-col min-h-0">
                    
                    <!-- 1. ABA DESCRIÇÃO -->
                    <div id="runrunTab-description" class="runrun-tab-pane flex-1 flex flex-col">
                        <div class="border border-gray-200 rounded-xl overflow-hidden flex-1 flex flex-col focus-within:border-blue-500 transition">
                            <!-- Toolbar -->
                            <div class="bg-gray-50 border-b border-gray-200 px-3 py-1.5 flex flex-wrap items-center justify-between text-gray-600 text-xs shrink-0">
                                <div class="flex items-center gap-1">
                                    <button type="button" onclick="document.execCommand('bold')" class="p-1.5 hover:bg-gray-200 rounded font-bold" title="Negrito">B</button>
                                    <button type="button" onclick="document.execCommand('italic')" class="p-1.5 hover:bg-gray-200 rounded italic font-serif" title="Itálico">I</button>
                                    <button type="button" onclick="document.execCommand('underline')" class="p-1.5 hover:bg-gray-200 rounded underline" title="Sublinhado">U</button>
                                    <div class="h-4 w-px bg-gray-300 mx-1"></div>
                                    <button type="button" onclick="document.execCommand('insertUnorderedList')" class="p-1.5 hover:bg-gray-200 rounded" title="Lista de pontos"><i class="fas fa-list-ul"></i></button>
                                    <button type="button" onclick="document.execCommand('insertOrderedList')" class="p-1.5 hover:bg-gray-200 rounded" title="Lista numerada"><i class="fas fa-list-ol"></i></button>
                                    <button type="button" onclick="insertChecklistToEditor('detailTaskEditor')" class="p-1.5 hover:bg-gray-200 rounded" title="Checklist"><i class="fas fa-check-square"></i></button>
                                </div>
                                <button type="button" onclick="aiEnhanceTaskDescription()" class="px-2.5 py-1 bg-gradient-to-r from-blue-600 to-indigo-600 text-white rounded-lg text-xs font-semibold flex items-center gap-1 shadow-sm hover:opacity-95 transition">
                                    <i class="fas fa-magic"></i> Edição com IA
                                </button>
                            </div>
                            <!-- Editor Content -->
                            <div id="detailTaskEditor" contenteditable="true" onblur="autoSaveRunrunTask()"
                                class="p-4 text-xs md:text-sm text-gray-700 focus:outline-none flex-1 overflow-y-auto min-h-[220px]">
                            </div>
                        </div>
                    </div>

                    <!-- 2. ABA REQUISITOS DA ETAPA (CHECKLIST) -->
                    <div id="runrunTab-requirements" class="runrun-tab-pane hidden space-y-4">
                        <div class="bg-gray-50 border border-gray-200 rounded-xl p-4">
                            <div class="flex items-center justify-between mb-2">
                                <span class="text-xs font-bold text-gray-700 uppercase tracking-wider">Progresso dos Requisitos</span>
                                <span class="text-xs font-semibold text-blue-600" id="reqProgressPercent">0%</span>
                            </div>
                            <div class="w-full bg-gray-200 rounded-full h-2 overflow-hidden">
                                <div id="reqProgressBar" class="bg-blue-600 h-2 rounded-full transition-all duration-300" style="width: 0%"></div>
                            </div>
                        </div>

                        <div id="runrunChecklistContainer" class="space-y-2">
                            <!-- Itens de checklist inseridos via JS -->
                        </div>

                        <div class="flex items-center gap-2 pt-2">
                            <input type="text" id="newChecklistInput" placeholder="Adicionar novo requisito..." onkeydown="if(event.key==='Enter'){event.preventDefault(); addRunrunChecklistItem();}"
                                class="flex-1 px-3 py-2 text-xs rounded-xl border border-gray-200 text-gray-700 focus:ring-2 focus:ring-blue-500">
                            <button type="button" onclick="addRunrunChecklistItem()" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-semibold transition flex items-center gap-1">
                                <i class="fas fa-plus"></i> Adicionar
                            </button>
                        </div>
                    </div>

                    <!-- 3. ABA COMENTÁRIOS (PRINT 4 RUNRUN.IT) -->
                    <div id="runrunTab-comments" class="runrun-tab-pane hidden flex-1 flex flex-col">
                        <!-- Lista de Mensagens / Chat Thread -->
                        <div id="runrunCommentsList" class="flex-1 overflow-y-auto space-y-4 pr-1 min-h-[260px] max-h-[380px] mb-4">
                            <!-- Mensagens serão injetadas aqui dinamicamente -->
                            <div class="py-12 text-center text-gray-400">
                                <i class="fas fa-comments text-3xl mb-2 opacity-30"></i>
                                <p class="text-xs">Nenhum comentário nesta tarefa ainda. Seja o primeiro a comentar!</p>
                            </div>
                        </div>

                        <!-- Barra de Input Estilo Mensageiro Fixa no Rodapé da Aba -->
                        <div class="border border-gray-200 rounded-2xl p-3 bg-white focus-within:border-blue-500 shadow-sm transition">
                            <textarea id="runrunNewCommentText" rows="2"
                                placeholder="Digite uma mensagem... Use @ para mencionar alguém da equipe"
                                onkeydown="if(event.key==='Enter' && !event.shiftKey){event.preventDefault(); sendRunrunComment();}"
                                class="w-full border-none focus:outline-none focus:ring-0 text-xs md:text-sm text-gray-700 resize-none p-1"></textarea>
                            
                            <div class="flex items-center justify-between pt-2 border-t border-gray-100 mt-1">
                                <!-- Botões de Ação Rápida (Emoji, Anexo, Mencionar) -->
                                <div class="flex items-center gap-1 text-gray-400">
                                    <button type="button" onclick="insertEmojiToComment('👍')" class="p-1.5 hover:text-yellow-500 hover:bg-gray-100 rounded-lg transition" title="Curtir">👍</button>
                                    <button type="button" onclick="insertEmojiToComment('👏')" class="p-1.5 hover:text-yellow-500 hover:bg-gray-100 rounded-lg transition" title="Palmas">👏</button>
                                    <button type="button" onclick="insertEmojiToComment('❤️')" class="p-1.5 hover:text-red-500 hover:bg-gray-100 rounded-lg transition" title="Coração">❤️</button>
                                    <button type="button" onclick="triggerCommentAttachment()" class="p-1.5 hover:text-blue-600 hover:bg-gray-100 rounded-lg transition" title="Anexar arquivo"><i class="fas fa-paperclip text-xs"></i></button>
                                </div>
                                
                                <button type="button" onclick="sendRunrunComment()"
                                    class="px-4 py-1.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-semibold shadow-sm hover:shadow transition flex items-center gap-1.5">
                                    <span>Enviar</span> <i class="fas fa-paper-plane text-[10px]"></i>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- 4. ABA ANEXOS -->
                    <div id="runrunTab-attachments" class="runrun-tab-pane hidden space-y-4">
                        <div class="border-2 border-dashed border-gray-200 hover:border-blue-400 rounded-2xl p-6 text-center bg-gray-50/50 transition">
                            <i class="fas fa-cloud-upload-alt text-3xl text-gray-400 mb-2"></i>
                            <p class="text-xs font-medium text-gray-600">Arraste arquivos ou clique para selecionar</p>
                            <input type="file" id="runrunFileInput" class="hidden" onchange="handleRunrunFileUpload(this.files)">
                            <button type="button" onclick="document.getElementById('runrunFileInput').click()" class="mt-3 px-4 py-1.5 bg-white border border-gray-300 rounded-xl text-xs font-semibold text-gray-700 hover:bg-gray-50 shadow-sm transition">
                                Escolher arquivos
                            </button>
                        </div>
                        <div id="runrunAttachmentsList" class="space-y-2"></div>
                    </div>

                    <!-- 5. ABA SUBTAREFAS -->
                    <div id="runrunTab-subtasks" class="runrun-tab-pane hidden space-y-4">
                        <div id="runrunSubtasksList" class="space-y-2"></div>
                        <div class="flex items-center gap-2 pt-2">
                            <input type="text" id="newSubtaskTitleInput" placeholder="Adicionar nova subtarefa..." onkeydown="if(event.key==='Enter'){event.preventDefault(); addRunrunSubtask();}"
                                class="flex-1 px-3 py-2 text-xs rounded-xl border border-gray-200 text-gray-700 focus:ring-2 focus:ring-blue-500">
                            <button type="button" onclick="addRunrunSubtask()" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-semibold transition flex items-center gap-1">
                                <i class="fas fa-plus"></i> Adicionar
                            </button>
                        </div>
                    </div>

                </div>
            </div>

            <!-- ============================================== -->
            <!-- COLUNA DIREITA: SIDEBAR DE METADADOS RUNRUN.IT -->
            <!-- ============================================== -->
            <div class="w-full md:w-80 border-t md:border-t-0 md:border-l border-gray-200 overflow-y-auto p-5 bg-gray-50/70 shrink-0 space-y-5 text-xs">
                
                <!-- Quadro / Etapa -->
                <div class="space-y-1.5">
                    <div class="flex items-center justify-between">
                        <label class="font-bold text-gray-500 uppercase tracking-wider text-[10px]">Etapa (Status)</label>
                    </div>
                    <select id="detailTaskStatus" onchange="autoSaveRunrunTask()"
                        class="w-full px-3 py-2 rounded-xl border border-gray-200 text-gray-800 font-semibold focus:ring-2 focus:ring-blue-500 bg-white">
                        <option value="not_started">⚪ Não Iniciado</option>
                        <option value="in_progress">🔵 Em Progresso</option>
                        <option value="testing">🟣 Em Teste</option>
                        <option value="awaiting_feedback">🟡 Aguardando Feedback</option>
                        <option value="completed">🟢 Concluído</option>
                    </select>
                </div>

                <!-- Tipo -->
                <div class="space-y-1.5">
                    <label class="font-bold text-gray-500 uppercase tracking-wider text-[10px]">Tipo de Tarefa</label>
                    <select id="detailTaskType" onchange="autoSaveRunrunTask()"
                        class="w-full px-3 py-2 rounded-xl border border-gray-200 text-gray-800 focus:ring-2 focus:ring-blue-500 bg-white">
                        <option value="Ajustes no site">Ajustes no site</option>
                        <option value="Site">Site / Landing Page</option>
                        <option value="Design">Design / Criativo</option>
                        <option value="Programação">Programação / Sistema</option>
                        <option value="Bug / Correção">Bug / Correção</option>
                        <option value="Marketing / Tráfego">Marketing / Tráfego</option>
                        <option value="Conteúdo / Copy">Conteúdo / Copy</option>
                        <option value="Reunião">Reunião</option>
                    </select>
                </div>

                <!-- Responsável / Colaboradores Alocados -->
                <div class="space-y-1.5">
                    <div class="flex items-center justify-between">
                        <label class="font-bold text-gray-500 uppercase tracking-wider text-[10px]">Alocados / Responsáveis</label>
                        <button type="button" onclick="toggleSelectAllTeam('detail')" class="text-[10px] text-blue-600 hover:underline font-semibold">Toda a equipe</button>
                    </div>
                    <div class="relative" id="detailAssigneesContainer">
                        <button type="button" id="btnOpenDetailAssignees" onclick="toggleAssigneeDropdown('detail', event)"
                            class="w-full min-h-[38px] px-3 py-1.5 rounded-xl border border-gray-200 text-gray-800 bg-white hover:border-blue-400 text-left flex items-center justify-between gap-1 transition focus:outline-none focus:ring-2 focus:ring-blue-500">
                            <div id="detailAssigneeBadges" class="flex flex-wrap items-center gap-1.5 flex-1 min-w-0 py-0.5">
                                <span class="text-gray-400 text-xs">Sem responsável</span>
                            </div>
                            <div class="flex items-center gap-1.5 text-gray-400 shrink-0 ml-1">
                                <span id="detailAssigneeCount" class="hidden text-[10px] font-bold px-1.5 py-0.5 rounded-full bg-blue-100 text-blue-700"></span>
                                <i class="fas fa-chevron-down text-[10px] transition-transform duration-150" id="detailAssigneeChevron"></i>
                            </div>
                        </button>
                        <input type="hidden" id="detailTaskAssignee" name="assigned_to" value="">

                        <!-- Dropdown Multi-select -->
                        <div id="detailAssigneesDropdown" class="hidden absolute left-0 right-0 top-full mt-1 bg-white border border-gray-200 rounded-xl shadow-xl z-50 overflow-hidden">
                            <div class="p-2 border-b border-gray-100 bg-gray-50 flex items-center justify-between gap-2">
                                <div class="relative flex-1">
                                    <i class="fas fa-search absolute left-2.5 top-1/2 -translate-y-1/2 text-gray-400 text-[10px]"></i>
                                    <input type="text" id="detailAssigneeSearch" placeholder="Buscar colaborador..." oninput="filterAssigneeOptions('detail')"
                                        class="w-full pl-7 pr-2 py-1 text-xs rounded-md border border-gray-200 bg-white focus:outline-none focus:ring-1 focus:ring-blue-500">
                                </div>
                                <button type="button" onclick="clearAssignees('detail', event)" class="text-[11px] font-medium text-gray-500 hover:text-red-600 px-1.5 py-0.5 rounded hover:bg-red-50">
                                    Limpar
                                </button>
                            </div>
                            <div id="detailAssigneesList" class="max-h-48 overflow-y-auto p-1.5 space-y-0.5"></div>
                            <div class="p-1.5 bg-gray-50 border-t border-gray-100 flex items-center justify-between text-[11px] text-gray-500">
                                <span id="detailAssigneesSummary">0 selecionado(s)</span>
                                <button type="button" onclick="closeAssigneeDropdown('detail')" class="px-2 py-0.5 text-xs font-medium text-white bg-blue-600 hover:bg-blue-700 rounded-md">
                                    Concluir
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Cliente -->
                <div class="space-y-1.5">
                    <label class="font-bold text-gray-500 uppercase tracking-wider text-[10px]">Cliente</label>
                    <select id="detailTaskClient" onchange="onRunrunClientChange('detail')"
                        class="w-full px-3 py-2 rounded-xl border border-gray-200 text-gray-800 focus:ring-2 focus:ring-blue-500 bg-white">
                        <option value="">Sem cliente (Demanda Interna / Geral)</option>
                    </select>
                </div>

                <!-- Projeto -->
                <div class="space-y-1.5">
                    <label class="font-bold text-gray-500 uppercase tracking-wider text-[10px]">Projeto</label>
                    <select id="detailTaskProject" onchange="autoSaveRunrunTask()"
                        class="w-full px-3 py-2 rounded-xl border border-gray-200 text-gray-800 focus:ring-2 focus:ring-blue-500 bg-white">
                        <option value="">Selecione o projeto</option>
                    </select>
                </div>

                <!-- Início Desejado e Entrega Desejada -->
                <div class="grid grid-cols-1 gap-2 pt-1 border-t border-gray-200">
                    <div>
                        <label class="font-bold text-gray-500 uppercase tracking-wider text-[10px] block mb-1">Início desejado</label>
                        <input type="datetime-local" id="detailTaskDesiredStart" onchange="autoSaveRunrunTask()"
                            class="w-full px-2.5 py-1.5 rounded-xl border border-gray-200 text-gray-700 bg-white text-xs">
                    </div>
                    <div>
                        <label class="font-bold text-gray-500 uppercase tracking-wider text-[10px] block mb-1">Entrega desejada</label>
                        <input type="datetime-local" id="detailTaskDesiredDue" onchange="autoSaveRunrunTask()"
                            class="w-full px-2.5 py-1.5 rounded-xl border border-gray-200 text-gray-700 bg-white text-xs">
                    </div>
                </div>

                <!-- ============================================== -->
                <!-- CONTROLE DE TEMPO (RUNRUN.IT TIMESHEET STYLE)  -->
                <!-- ============================================== -->
                <div class="bg-white border border-gray-200 rounded-2xl p-4 shadow-sm space-y-3">
                    <div class="flex items-center justify-between">
                        <span class="font-bold text-gray-700 uppercase tracking-wider text-[10px] flex items-center gap-1">
                            <i class="fas fa-clock text-blue-500"></i> Controle de Tempo
                        </span>
                        <button type="button" onclick="openRunrunManualTimeModal()" class="text-[11px] font-semibold text-blue-600 hover:text-blue-800 flex items-center gap-1 hover:underline transition">
                            <i class="fas fa-plus-circle text-xs"></i> Inserir manual
                        </button>
                    </div>

                    <!-- Linha 1: Tempo nesta tarefa -->
                    <div class="space-y-1">
                        <div class="flex items-center justify-between text-xs">
                            <span class="text-gray-600">Nesta tarefa:</span>
                            <div class="font-mono font-bold text-gray-800 flex items-center gap-1.5">
                                <span id="timeThisTaskTracked">00h00</span>
                                <button type="button" onclick="openRunrunManualTimeModal()" class="text-gray-400 hover:text-blue-600 transition p-0.5 rounded hover:bg-blue-50" title="Inserir ou ajustar tempo manualmente">
                                    <i class="fas fa-pencil-alt text-[10px]"></i>
                                </button>
                                <span class="text-gray-400 font-normal"> / <span id="timeThisTaskEstimated">00h00</span></span>
                            </div>
                        </div>
                        <div class="w-full bg-gray-100 rounded-full h-1.5 overflow-hidden">
                            <div id="barThisTaskProgress" class="bg-blue-500 h-1.5 rounded-full" style="width: 0%"></div>
                        </div>
                    </div>

                    <!-- Linha 2: Tempo nas subtarefas -->
                    <div class="space-y-1">
                        <div class="flex items-center justify-between text-xs">
                            <span class="text-gray-600">Subtarefas:</span>
                            <div class="font-mono font-bold text-gray-800">
                                <span id="timeSubtasksTracked">00h00</span>
                                <span class="text-gray-400 font-normal"> / 00h00</span>
                            </div>
                        </div>
                        <div class="w-full bg-gray-100 rounded-full h-1.5 overflow-hidden">
                            <div id="barSubtasksProgress" class="bg-indigo-400 h-1.5 rounded-full" style="width: 0%"></div>
                        </div>
                    </div>

                    <!-- Linha 3: Tempo total acumulado -->
                    <div class="space-y-1 pt-1 border-t border-gray-100">
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-bold text-gray-700">Tempo total:</span>
                            <div class="font-mono font-bold text-blue-600 text-sm">
                                <span id="timeGrandTotalTracked">00h00</span>
                            </div>
                        </div>
                        <div class="w-full bg-gray-100 rounded-full h-2 overflow-hidden">
                            <div id="barGrandTotalProgress" class="bg-gradient-to-r from-blue-500 to-indigo-600 h-2 rounded-full" style="width: 0%"></div>
                        </div>
                    </div>

                    <!-- Botão de Ação Rápida: Inserir Tempo Manual -->
                    <button type="button" onclick="openRunrunManualTimeModal()"
                        class="w-full py-2 px-3 bg-blue-50 hover:bg-blue-100/90 text-blue-700 rounded-xl text-xs font-semibold flex items-center justify-center gap-2 transition border border-blue-200/60 shadow-2xs hover:shadow-xs">
                        <i class="fas fa-stopwatch text-blue-500 text-sm"></i>
                        <span>Lançar tempo gasto manual</span>
                    </button>

                    <!-- Estimativa de Horas Input -->
                    <div class="pt-2 border-t border-gray-100 flex items-center justify-between">
                        <span class="text-[11px] text-gray-500">Estimativa (horas):</span>
                        <input type="number" step="0.5" min="0" id="detailTaskEstimatedHours" onchange="autoSaveRunrunTask()"
                            class="w-20 px-2 py-1 text-xs rounded-lg border border-gray-200 text-right font-mono bg-gray-50" placeholder="0.0">
                    </div>
                </div>

                <!-- Faturamento / Custo (se faturável) -->
                <div class="bg-emerald-50/60 border border-emerald-200/60 rounded-2xl p-3.5 space-y-2.5">
                    <div class="flex items-center justify-between">
                        <span class="font-bold text-emerald-800 text-[10px] uppercase tracking-wider flex items-center gap-1">
                            <i class="fas fa-dollar-sign"></i> Faturamento
                        </span>
                        <label class="relative inline-flex items-center cursor-pointer">
                            <input type="checkbox" id="detailTaskBillable" onchange="autoSaveRunrunTask()" class="sr-only peer">
                            <div class="w-8 h-4 bg-gray-200 rounded-full peer peer-checked:bg-emerald-500 peer-checked:after:translate-x-full after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:rounded-full after:h-3 after:w-3 after:transition-all"></div>
                        </label>
                    </div>

                    <div id="boxBillableValues" class="space-y-2 pt-1">
                        <div class="flex items-center justify-between text-xs">
                            <span class="text-gray-600">Taxa/Hora:</span>
                            <div class="flex items-center gap-1">
                                <span class="text-gray-400">R$</span>
                                <input type="number" step="0.01" id="detailTaskHourlyRate" oninput="onRunrunHourlyRateChange()" onchange="onRunrunHourlyRateChange()"
                                    class="w-16 px-1.5 py-0.5 text-xs rounded border border-gray-200 text-right font-mono bg-white" placeholder="0">
                            </div>
                        </div>
                        <div class="flex items-center justify-between text-xs pt-1 border-t border-emerald-200/50">
                            <span class="font-semibold text-gray-700">Custo Total:</span>
                            <span class="font-bold text-emerald-700 font-mono text-sm" id="detailTaskCalculatedCost">R$ 0,00</span>
                        </div>
                    </div>
                </div>

            </div>
        </div>

        <!-- Rodapé do Detalhe com Status de Salvamento e Botão Fechar -->
        <div class="px-6 py-3 bg-gray-50 border-t border-gray-200 flex items-center justify-between shrink-0">
            <div class="text-[11px] text-gray-400 flex items-center gap-2">
                <span id="saveStatusIndicator" class="flex items-center gap-1 text-emerald-600 hidden">
                    <i class="fas fa-check-circle text-xs"></i> Salvo automaticamente
                </span>
                <span>Atualizado em <span id="detailTaskUpdatedAt">-</span></span>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" onclick="closeRunrunDetailModal()" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-700 text-xs font-semibold rounded-xl transition">
                    Fechar
                </button>
            </div>
        </div>

    </div>
</div>

<!-- ================================================================= -->
<!-- 3. MODAL LANÇAMENTO MANUAL DE TEMPO (ESTILO RUNRUN.IT)            -->
<!-- ================================================================= -->
<div id="runrunManualTimeModal" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm hidden items-center justify-center z-[80] p-4 overflow-y-auto">
    <div class="bg-white w-full max-w-md rounded-2xl shadow-2xl border border-gray-100 flex flex-col overflow-hidden transition-all transform animate-fadeIn">
        
        <!-- Header -->
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between bg-white shrink-0">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-blue-100 text-blue-600 flex items-center justify-center font-bold text-base shadow-2xs">
                    <i class="fas fa-stopwatch"></i>
                </div>
                <div>
                    <h3 class="text-sm md:text-base font-bold text-gray-800">Lançar Tempo Manual</h3>
                    <p class="text-[11px] text-gray-500">Esqueceu de ligar o cronômetro? Registre as horas gastas.</p>
                </div>
            </div>
            <button type="button" onclick="closeRunrunManualTimeModal()" class="w-8 h-8 rounded-full hover:bg-gray-100 text-gray-400 hover:text-gray-600 flex items-center justify-center transition">
                <i class="fas fa-times text-sm"></i>
            </button>
        </div>

        <!-- Body Form -->
        <form id="runrunManualTimeForm" onsubmit="submitRunrunManualTime(event)" class="p-6 space-y-4">
            <input type="hidden" id="manualTimeMode" value="add">

            <!-- Seletor de Modo: Adicionar Horas OU Definir Total -->
            <div class="flex p-1 bg-gray-100 rounded-xl">
                <button type="button" id="tabManualModeAdd" onclick="setRunrunManualMode('add')"
                    class="flex-1 py-1.5 text-xs font-bold rounded-lg transition shadow-xs bg-white text-blue-700">
                    <i class="fas fa-plus text-[10px] mr-1"></i> Adicionar Horas
                </button>
                <button type="button" id="tabManualModeSet" onclick="setRunrunManualMode('set')"
                    class="flex-1 py-1.5 text-xs font-semibold rounded-lg transition text-gray-600 hover:text-gray-900">
                    <i class="fas fa-sliders-h text-[10px] mr-1"></i> Definir Total Exato
                </button>
            </div>

            <!-- Campos de Horas e Minutos -->
            <div class="space-y-1.5">
                <label id="lblManualTimeInputs" class="block text-xs font-semibold text-gray-700">
                    Quanto tempo deseja adicionar?
                </label>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <div class="relative">
                            <input type="number" id="inputManualHours" min="0" step="1" placeholder="0"
                                oninput="updateRunrunManualPreview()"
                                class="w-full px-3 py-2 text-sm font-mono font-bold text-gray-800 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:border-blue-500 focus:outline-none transition">
                            <span class="absolute right-3 top-2.5 text-xs font-semibold text-gray-400">horas</span>
                        </div>
                    </div>
                    <div>
                        <div class="relative">
                            <input type="number" id="inputManualMinutes" min="0" max="59" step="5" placeholder="0"
                                oninput="updateRunrunManualPreview()"
                                class="w-full px-3 py-2 text-sm font-mono font-bold text-gray-800 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:border-blue-500 focus:outline-none transition">
                            <span class="absolute right-3 top-2.5 text-xs font-semibold text-gray-400">min</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Atalhos Rápidos (Adição com 1 clique) -->
            <div id="boxQuickShortcuts" class="space-y-1">
                <span class="text-[11px] font-semibold text-gray-500 uppercase tracking-wider">Atalhos rápidos (+ somar):</span>
                <div class="flex flex-wrap gap-1.5">
                    <button type="button" onclick="quickAddManualTime(15)" class="px-2.5 py-1 text-xs font-medium rounded-lg bg-blue-50 text-blue-700 hover:bg-blue-100 transition border border-blue-200/60">+15 min</button>
                    <button type="button" onclick="quickAddManualTime(30)" class="px-2.5 py-1 text-xs font-medium rounded-lg bg-blue-50 text-blue-700 hover:bg-blue-100 transition border border-blue-200/60">+30 min</button>
                    <button type="button" onclick="quickAddManualTime(60)" class="px-2.5 py-1 text-xs font-medium rounded-lg bg-blue-50 text-blue-700 hover:bg-blue-100 transition border border-blue-200/60">+1h</button>
                    <button type="button" onclick="quickAddManualTime(120)" class="px-2.5 py-1 text-xs font-medium rounded-lg bg-blue-50 text-blue-700 hover:bg-blue-100 transition border border-blue-200/60">+2h</button>
                    <button type="button" onclick="quickAddManualTime(240)" class="px-2.5 py-1 text-xs font-medium rounded-lg bg-blue-50 text-blue-700 hover:bg-blue-100 transition border border-blue-200/60">+4h</button>
                    <button type="button" onclick="resetManualTimeInputs()" class="px-2.5 py-1 text-xs font-medium rounded-lg bg-gray-100 text-gray-600 hover:bg-gray-200 transition">Limpar</button>
                </div>
            </div>

            <!-- Card de Simulação em Tempo Real -->
            <div class="bg-slate-50 border border-slate-200/80 rounded-xl p-3 space-y-1.5 text-xs">
                <div class="flex items-center justify-between text-gray-500">
                    <span>Tempo atual gravado:</span>
                    <span id="previewManualCurrent" class="font-mono font-bold text-gray-700">00h00</span>
                </div>
                <div class="flex items-center justify-between text-gray-500">
                    <span id="previewManualDiffLabel">Tempo a somar:</span>
                    <span id="previewManualDiff" class="font-mono font-bold text-emerald-600">+00h00</span>
                </div>
                <div class="flex items-center justify-between pt-1.5 border-t border-slate-200 font-semibold text-gray-800">
                    <span>Novo tempo acumulado:</span>
                    <span id="previewManualFinal" class="font-mono font-bold text-blue-600 text-sm">00h00</span>
                </div>
            </div>

            <!-- Motivo / Nota (opcional) -->
            <div class="space-y-1">
                <label class="block text-xs font-semibold text-gray-700">
                    Motivo / Observação <span class="font-normal text-gray-400">(opcional)</span>:
                </label>
                <input type="text" id="inputManualNotes" placeholder="Ex: Esqueci de acionar o timer durante os ajustes..."
                    class="w-full px-3 py-2 text-xs text-gray-700 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:border-blue-500 focus:outline-none transition">
            </div>

            <!-- Checkbox Comentário Histórico -->
            <label class="flex items-center gap-2 cursor-pointer text-xs text-gray-600 select-none">
                <input type="checkbox" id="chkManualPostComment" checked class="w-4 h-4 text-blue-600 rounded border-gray-300 focus:ring-blue-500">
                <span>Registrar lançamento no histórico de comentários</span>
            </label>

            <!-- Rodapé Ações -->
            <div class="pt-3 border-t border-gray-100 flex items-center justify-end gap-2">
                <button type="button" onclick="closeRunrunManualTimeModal()"
                    class="px-4 py-2 text-xs font-semibold text-gray-600 hover:text-gray-800 rounded-xl hover:bg-gray-100 transition">
                    Cancelar
                </button>
                <button type="submit" id="btnSubmitManualTime"
                    class="px-5 py-2 text-xs font-bold text-white bg-blue-600 hover:bg-blue-700 active:scale-95 rounded-xl shadow-md transition flex items-center gap-1.5">
                    <i class="fas fa-check"></i>
                    <span>Gravar Tempo</span>
                </button>
            </div>
        </form>

    </div>
</div>


