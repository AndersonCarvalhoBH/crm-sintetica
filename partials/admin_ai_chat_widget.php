<!-- Widget Flutuante do Agente Copiloto IA (Bate-Papo) -->
<div id="ai-chat-widget-wrapper" class="font-sans">
    
    <!-- Botão Flutuante (Canto Inferior Direito) -->
    <div id="ai-chat-toggle-btn-container" class="fixed bottom-6 right-6 z-50 flex items-center flex-row-reverse gap-3">
        <button id="ai-chat-toggle-btn" onclick="toggleAiChatWidget()" type="button" class="group relative w-14 h-14 rounded-full bg-gradient-to-tr from-violet-600 via-purple-600 to-violet-700 text-white shadow-2xl shadow-purple-600/40 hover:shadow-purple-500/60 hover:scale-105 active:scale-95 transition-all duration-300 flex items-center justify-center cursor-pointer border-2 border-purple-300/60">
            <!-- Ícone Robô SVG Nativo -->
            <svg id="ai-chat-btn-icon" class="w-7 h-7 text-white fill-current transition-transform group-hover:rotate-6" viewBox="0 0 24 24">
                <path d="M12 2a2 2 0 0 1 2 2c0 .74-.4 1.39-1 1.73V7h1a7 7 0 0 1 7 7h1a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1h-1v1a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-1H2a1 1 0 0 1-1-1v-3a1 1 0 0 1 1-1h1a7 7 0 0 1 7-7h1V5.73c-.6-.34-1-.99-1-1.73a2 2 0 0 1 2-2M7.5 13A2.5 2.5 0 0 0 5 15.5A2.5 2.5 0 0 0 7.5 18a2.5 2.5 0 0 0 2.5-2.5A2.5 2.5 0 0 0 7.5 13m9 0a2.5 2.5 0 0 0-2.5 2.5a2.5 2.5 0 0 0 2.5 2.5a2.5 2.5 0 0 0 2.5-2.5a2.5 2.5 0 0 0-2.5-2.5"/>
            </svg>
            <!-- Ícone Fechar SVG Nativo -->
            <svg id="ai-chat-btn-close" class="w-6 h-6 text-white fill-none stroke-current stroke-2 hidden transition-transform" viewBox="0 0 24 24">
                <line x1="18" y1="6" x2="6" y2="18"></line>
                <line x1="6" y1="6" x2="18" y2="18"></line>
            </svg>
            
            <!-- Bolinha de Status Online -->
            <span class="absolute top-0 right-0 w-3.5 h-3.5 bg-emerald-500 rounded-full border-2 border-white ring-2 ring-emerald-400/30">
                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
            </span>
        </button>

        <!-- Tooltip Balão Chamativo -->
        <div id="ai-chat-tooltip" onclick="toggleAiChatWidget()" class="hidden sm:flex items-center gap-2 bg-[#111114] px-3.5 py-1.5 rounded-full shadow-lg border border-purple-500/30 text-xs text-zinc-100 font-bold cursor-pointer hover:bg-[#17171c] transition-colors animate-pulse">
            <span class="w-2 h-2 rounded-full bg-purple-500"></span>
            <span>Falar com Agente IA</span>
            <i class="fas fa-chevron-right text-[10px] text-purple-400 ml-0.5"></i>
        </div>
    </div>

    <!-- Janela de Chat Flutuante -->
    <div id="ai-chat-window" class="hidden fixed bottom-24 right-4 sm:right-6 z-50 w-[380px] sm:w-[420px] max-w-[calc(100vw-2rem)] h-[560px] max-h-[calc(100vh-7.5rem)] bg-[#111114] rounded-3xl shadow-2xl border border-white/10 flex flex-col overflow-hidden transition-all duration-300 transform scale-95 opacity-0">
        
        <!-- Header do Chat -->
        <div class="bg-gradient-to-r from-[#0a0a0c] via-[#1b1027] to-[#3a2354] text-white p-4 flex items-center justify-between shadow-md border-b border-white/10 shrink-0">
            <div class="flex items-center gap-3">
                <div class="relative w-10 h-10 rounded-xl bg-gradient-to-tr from-violet-600 to-purple-500 flex items-center justify-center text-white text-lg shadow-sm">
                    <i class="fas fa-robot"></i>
                    <span class="absolute bottom-0 right-0 w-2.5 h-2.5 bg-emerald-400 rounded-full border border-[#0a0a0c]"></span>
                </div>
                <div>
                    <h4 class="text-sm font-bold text-white flex items-center gap-1.5">
                        Copiloto SINTETICA
                        <span class="text-[9px] bg-purple-500/30 text-purple-300 px-1.5 py-0.2 rounded font-mono uppercase">IA</span>
                    </h4>
                    <p class="text-[11px] text-emerald-400 font-medium flex items-center gap-1">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-400"></span> Online • Pronto para Comandos
                    </p>
                </div>
            </div>
            <div class="flex items-center gap-1">
                <button type="button" onclick="clearAiChatHistory()" title="Limpar conversa" class="w-8 h-8 rounded-lg hover:bg-white/10 text-white/70 hover:text-white flex items-center justify-center transition-colors">
                    <i class="fas fa-rotate text-xs"></i>
                </button>
                <button type="button" onclick="toggleAiChatWidget()" title="Fechar" class="w-8 h-8 rounded-lg hover:bg-white/10 text-white/70 hover:text-white flex items-center justify-center transition-colors">
                    <i class="fas fa-times text-sm"></i>
                </button>
            </div>
        </div>

        <!-- Área de Mensagens (Scrollable) -->
        <div id="ai-chat-messages" class="flex-1 p-4 space-y-3 overflow-y-auto bg-slate-50 text-xs custom-scrollbar">
            
            <!-- Mensagem Inicial de Boas-Vindas da IA -->
            <div class="flex gap-2.5 items-start">
                <div class="w-7 h-7 rounded-lg bg-blue-600 text-white flex items-center justify-center text-xs shrink-0 mt-0.5">
                    <i class="fas fa-robot"></i>
                </div>
                <div class="bg-white p-3.5 rounded-2xl rounded-tl-none border border-gray-100 shadow-sm text-gray-800 space-y-2 max-w-[85%]">
                    <p>Olá! Sou seu <strong>Copiloto Executivo de IA</strong> da 3 Pixel. 🤖✨</p>
                    <p class="text-gray-600">Você pode me dar ordens diretas que eu executo no sistema:</p>
                    <div class="grid grid-cols-1 gap-1.5 pt-1">
                        <button type="button" onclick="setChatCommand('Criar contrato para o cliente ')" class="text-left px-2.5 py-1.5 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 text-[11px] font-semibold transition border border-blue-100 flex items-center gap-1.5">
                            <i class="fas fa-file-contract text-blue-500"></i> Criar Contrato com Link
                        </button>
                        <button type="button" onclick="setChatCommand('Analisar o site https:// e criar proposta comercial')" class="text-left px-2.5 py-1.5 rounded-lg bg-purple-50 hover:bg-purple-100 text-purple-700 text-[11px] font-semibold transition border border-purple-100 flex items-center gap-1.5">
                            <i class="fas fa-magnifying-glass-chart text-purple-500"></i> Auditar Site & Proposta
                        </button>
                        <button type="button" onclick="setChatCommand('Quais clientes estão inadimplentes e qual o valor total em atraso?')" class="text-left px-2.5 py-1.5 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-700 text-[11px] font-semibold transition border border-amber-100 flex items-center gap-1.5">
                            <i class="fas fa-money-bill-wave text-amber-500"></i> Consultar Inadimplência
                        </button>
                        <button type="button" onclick="setChatCommand('Quais projetos estão ativos e com tarefas pendentes?')" class="text-left px-2.5 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 text-[11px] font-semibold transition border border-emerald-100 flex items-center gap-1.5">
                            <i class="fas fa-folder-open text-emerald-500"></i> Resumo de Projetos
                        </button>
                    </div>
                </div>
            </div>

        </div>

        <!-- Indicador de Digitação (Oculto por padrão) -->
        <div id="ai-chat-typing" class="hidden px-4 py-2 bg-slate-50 border-t border-slate-100 flex items-center gap-2 text-xs text-gray-500">
            <i class="fas fa-circle-notch fa-spin text-blue-600"></i>
            <span class="italic text-[11px]">O Copiloto está executando a ação no CRM...</span>
        </div>

        <!-- Input do Chat -->
        <div class="p-3 bg-white border-t border-gray-100 shrink-0">
            <form id="ai-chat-form" onsubmit="handleSendAiChatMessage(event)" class="flex items-center gap-2">
                <input type="text" id="ai-chat-input" placeholder="Digite uma ordem para o agente..." autocomplete="off" class="flex-1 bg-gray-50 border border-gray-200 rounded-xl px-3.5 py-2.5 text-xs text-gray-800 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:bg-white transition-all">
                <button type="submit" id="ai-chat-send-btn" class="w-9 h-9 rounded-xl bg-blue-600 hover:bg-blue-700 text-white flex items-center justify-center text-xs shadow-sm shadow-blue-500/30 transition-transform active:scale-95 shrink-0">
                    <i class="fas fa-paper-plane"></i>
                </button>
            </form>
            <div class="text-[10px] text-gray-400 text-center mt-1.5 flex items-center justify-center gap-1">
                <span>Pressione <strong>Enter</strong> para enviar</span>
            </div>
        </div>

    </div>

</div>

<script>
let isAiChatOpen = false;

function toggleAiChatWidget() {
    const chatWin = document.getElementById('ai-chat-window');
    const iconRobot = document.getElementById('ai-chat-btn-icon');
    const iconClose = document.getElementById('ai-chat-btn-close');
    const tooltip = document.getElementById('ai-chat-tooltip');

    isAiChatOpen = !isAiChatOpen;

    if (isAiChatOpen) {
        chatWin.classList.remove('hidden');
        setTimeout(() => {
            chatWin.classList.remove('scale-95', 'opacity-0');
            chatWin.classList.add('scale-100', 'opacity-100');
            document.getElementById('ai-chat-input').focus();
        }, 10);
        if (iconRobot) iconRobot.classList.add('hidden');
        if (iconClose) iconClose.classList.remove('hidden');
        if (tooltip) tooltip.classList.add('hidden');
    } else {
        chatWin.classList.remove('scale-100', 'opacity-100');
        chatWin.classList.add('scale-95', 'opacity-0');
        setTimeout(() => {
            chatWin.classList.add('hidden');
        }, 300);
        if (iconRobot) iconRobot.classList.remove('hidden');
        if (iconClose) iconClose.classList.add('hidden');
        if (tooltip) tooltip.classList.remove('hidden');
    }
}

function setChatCommand(text) {
    const input = document.getElementById('ai-chat-input');
    input.value = text;
    input.focus();
}

function handleSendAiChatMessage(e) {
    e.preventDefault();
    const input = document.getElementById('ai-chat-input');
    const msg = input.value.trim();
    if (!msg) return;

    input.value = '';
    appendUserChatMessage(msg);

    // Exibir digitando
    const typing = document.getElementById('ai-chat-typing');
    typing.classList.remove('hidden');
    scrollChatToBottom();

    if (!window.aiChatWidgetHistory) window.aiChatWidgetHistory = [];
    window.aiChatWidgetHistory.push({ role: 'user', content: msg });

    const fd = new FormData();
    fd.append('action', 'run_copilot_command');
    fd.append('command', msg);
    fd.append('history', JSON.stringify(window.aiChatWidgetHistory.slice(-6)));

    fetch('api_ai_agents.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            typing.classList.add('hidden');
            if (!res.success) throw new Error(res.error || 'Erro ao processar');

            const data = res.result;
            window.aiChatWidgetHistory.push({ role: 'assistant', content: data.title || 'Resposta' });
            appendAiChatMessage(data);
        })
        .catch(err => {
            typing.classList.add('hidden');
            appendAiChatError(err.message);
        });
}

function appendUserChatMessage(text) {
    const container = document.getElementById('ai-chat-messages');
    const div = document.createElement('div');
    div.className = 'flex justify-end';
    div.innerHTML = `
        <div class="bg-blue-600 text-white p-3 rounded-2xl rounded-tr-none shadow-sm text-xs max-w-[85%] whitespace-pre-wrap leading-relaxed">
            ${escapeHtml(text)}
        </div>
    `;
    container.appendChild(div);
    scrollChatToBottom();
}

function appendAiChatMessage(data) {
    const container = document.getElementById('ai-chat-messages');
    const div = document.createElement('div');
    div.className = 'flex gap-2.5 items-start animate-slideDown';
    
    let contentHtml = data.html || ('<p>' + escapeHtml(data.whatsapp || '') + '</p>');

    div.innerHTML = `
        <div class="w-7 h-7 rounded-lg bg-blue-600 text-white flex items-center justify-center text-xs shrink-0 mt-0.5">
            <i class="fas fa-robot"></i>
        </div>
        <div class="bg-white p-3.5 rounded-2xl rounded-tl-none border border-gray-100 shadow-sm text-gray-800 space-y-1.5 max-w-[88%] text-xs leading-relaxed">
            ${contentHtml}
        </div>
    `;
    container.appendChild(div);
    scrollChatToBottom();

    // Se estiver na página de ai_agents_admin.php, atualiza os dados
    if (typeof refreshAllData === 'function') {
        refreshAllData();
    }
}

function appendAiChatError(errMsg) {
    const container = document.getElementById('ai-chat-messages');
    const div = document.createElement('div');
    div.className = 'flex gap-2.5 items-start';
    div.innerHTML = `
        <div class="w-7 h-7 rounded-lg bg-red-600 text-white flex items-center justify-center text-xs shrink-0 mt-0.5">
            <i class="fas fa-exclamation"></i>
        </div>
        <div class="bg-red-50 text-red-700 p-3 rounded-2xl rounded-tl-none border border-red-100 text-xs max-w-[88%]">
            <strong>Falha:</strong> ${escapeHtml(errMsg)}
        </div>
    `;
    container.appendChild(div);
    scrollChatToBottom();
}

function scrollChatToBottom() {
    const container = document.getElementById('ai-chat-messages');
    setTimeout(() => {
        container.scrollTop = container.scrollHeight;
    }, 50);
}

function clearAiChatHistory() {
    const container = document.getElementById('ai-chat-messages');
    container.innerHTML = `
        <div class="flex gap-2.5 items-start">
            <div class="w-7 h-7 rounded-lg bg-blue-600 text-white flex items-center justify-center text-xs shrink-0 mt-0.5">
                <i class="fas fa-robot"></i>
            </div>
            <div class="bg-white p-3.5 rounded-2xl rounded-tl-none border border-gray-100 shadow-sm text-gray-800 space-y-2 max-w-[85%] text-xs">
                <p>Conversa reiniciada. O que gostaria de fazer hoje? 🤖</p>
                <div class="grid grid-cols-1 gap-1.5 pt-1">
                    <button type="button" onclick="setChatCommand('Criar contrato para o cliente ')" class="text-left px-2.5 py-1.5 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 text-[11px] font-semibold transition border border-blue-100 flex items-center gap-1.5">
                        <i class="fas fa-file-contract text-blue-500"></i> Criar Contrato com Link
                    </button>
                    <button type="button" onclick="setChatCommand('Analisar o site https:// e criar proposta comercial')" class="text-left px-2.5 py-1.5 rounded-lg bg-purple-50 hover:bg-purple-100 text-purple-700 text-[11px] font-semibold transition border border-purple-100 flex items-center gap-1.5">
                        <i class="fas fa-magnifying-glass-chart text-purple-500"></i> Auditar Site & Proposta
                    </button>
                </div>
            </div>
        </div>
    `;
}
</script>

