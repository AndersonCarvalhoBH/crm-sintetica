<!-- Widget Flutuante do Agente de IA da Área do Cliente (3 Pixel Design) -->
<div id="client-ai-widget-wrapper" class="font-sans">
    
    <!-- Botão Flutuante (Canto Inferior Direito) -->
    <div id="client-ai-toggle-container" class="fixed bottom-6 right-6 z-50 flex items-center flex-row-reverse gap-3">
        <button id="client-ai-toggle-btn" onclick="toggleClientAiWidget()" type="button" 
                class="group relative w-14 h-14 rounded-full bg-gradient-to-tr from-blue-600 via-indigo-600 to-indigo-700 text-white shadow-2xl shadow-blue-600/40 hover:shadow-indigo-600/60 hover:scale-105 active:scale-95 transition-all duration-300 flex items-center justify-center cursor-pointer border-2 border-white/90">
            <!-- Ícone Robô SVG Nativo -->
            <svg id="client-ai-btn-icon" class="w-7 h-7 text-white fill-current transition-transform group-hover:rotate-6" viewBox="0 0 24 24">
                <path d="M12 2a2 2 0 0 1 2 2c0 .74-.4 1.39-1 1.73V7h1a7 7 0 0 1 7 7h1a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1h-1v1a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-1H2a1 1 0 0 1-1-1v-3a1 1 0 0 1 1-1h1a7 7 0 0 1 7-7h1V5.73c-.6-.34-1-.99-1-1.73a2 2 0 0 1 2-2M7.5 13A2.5 2.5 0 0 0 5 15.5A2.5 2.5 0 0 0 7.5 18a2.5 2.5 0 0 0 2.5-2.5A2.5 2.5 0 0 0 7.5 13m9 0a2.5 2.5 0 0 0-2.5 2.5a2.5 2.5 0 0 0 2.5 2.5a2.5 2.5 0 0 0 2.5-2.5a2.5 2.5 0 0 0-2.5-2.5"/>
            </svg>
            <!-- Ícone Fechar SVG Nativo -->
            <svg id="client-ai-btn-close" class="w-6 h-6 text-white fill-none stroke-current stroke-2 hidden transition-transform" viewBox="0 0 24 24">
                <line x1="18" y1="6" x2="6" y2="18"></line>
                <line x1="6" y1="6" x2="18" y2="18"></line>
            </svg>
            
            <!-- Bolinha de Status Online -->
            <span class="absolute top-0 right-0 w-3.5 h-3.5 bg-emerald-500 rounded-full border-2 border-white ring-2 ring-emerald-400/30">
                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
            </span>
        </button>

        <!-- Tooltip Balão Chamativo -->
        <div id="client-ai-tooltip" onclick="toggleClientAiWidget()" 
             class="hidden sm:flex items-center gap-2 bg-white px-4 py-2 rounded-full shadow-xl border border-gray-100 text-xs text-gray-800 font-bold cursor-pointer hover:bg-gray-50 transition-all hover:scale-102">
            <span class="relative flex h-2 w-2">
                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-indigo-400 opacity-75"></span>
                <span class="relative inline-flex rounded-full h-2 w-2 bg-indigo-600"></span>
            </span>
            <span>Dúvidas? Fale com a Sofia IA</span>
            <i class="fas fa-chevron-right text-[10px] text-gray-400 ml-0.5"></i>
        </div>
    </div>

    <!-- Janela de Chat Flutuante -->
    <div id="client-ai-window" 
         class="hidden fixed bottom-24 right-4 sm:right-6 z-50 w-[380px] sm:w-[420px] max-w-[calc(100vw-2rem)] h-[560px] max-h-[calc(100vh-7.5rem)] bg-white rounded-3xl shadow-2xl border border-gray-100 flex flex-col overflow-hidden transition-all duration-300 transform scale-95 opacity-0">
        
        <!-- Header do Chat -->
        <div class="bg-gradient-to-r from-slate-900 via-indigo-950 to-blue-950 text-white p-4 flex items-center justify-between shadow-md shrink-0">
            <div class="flex items-center gap-3">
                <div class="relative w-10 h-10 rounded-2xl bg-gradient-to-tr from-indigo-500 to-blue-600 flex items-center justify-center text-white text-lg shadow-sm">
                    <i class="fas fa-robot"></i>
                    <span class="absolute bottom-0 right-0 w-2.5 h-2.5 bg-emerald-400 rounded-full border border-slate-900"></span>
                </div>
                <div>
                    <h4 class="text-sm font-bold text-white flex items-center gap-1.5">
                        Sofia • Assistente 3 Pixel
                        <span class="text-[9px] bg-indigo-500/30 text-indigo-200 px-1.5 py-0.5 rounded font-mono uppercase">IA</span>
                    </h4>
                    <p class="text-[11px] text-emerald-400 font-medium flex items-center gap-1">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-400"></span> Online • Pronta para Ajudar
                    </p>
                </div>
            </div>
            <div class="flex items-center gap-1">
                <button type="button" onclick="clearClientAiChat()" title="Limpar conversa" class="w-8 h-8 rounded-lg hover:bg-white/10 text-white/70 hover:text-white flex items-center justify-center transition-colors">
                    <i class="fas fa-rotate text-xs"></i>
                </button>
                <button type="button" onclick="toggleClientAiWidget()" title="Fechar" class="w-8 h-8 rounded-lg hover:bg-white/10 text-white/70 hover:text-white flex items-center justify-center transition-colors">
                    <i class="fas fa-times text-sm"></i>
                </button>
            </div>
        </div>

        <!-- Área de Mensagens -->
        <div id="client-ai-messages" class="flex-1 p-4 overflow-y-auto space-y-3.5 bg-slate-50/60 text-sm">
            <!-- Mensagem de Boas-Vindas Inicial -->
            <div class="flex gap-2.5 items-start">
                <div class="w-7 h-7 rounded-xl bg-gradient-to-tr from-indigo-600 to-blue-600 text-white flex items-center justify-center text-xs shrink-0 shadow-2xs mt-0.5">
                    <i class="fas fa-robot text-[10px]"></i>
                </div>
                <div class="bg-white border border-gray-200/80 rounded-2xl rounded-tl-xs p-3.5 shadow-2xs text-gray-800 leading-relaxed max-w-[85%]">
                    <p class="font-semibold text-xs text-indigo-700 mb-1">Olá! Sou a Sofia, assistente virtual da 3 Pixel 👋</p>
                    <p class="text-xs text-gray-600 leading-relaxed">
                        Estou aqui para tirar dúvidas sobre o seu painel, orientar sobre o andamento dos seus projetos, chamados e serviços. Em que posso te ajudar agora?
                    </p>
                </div>
            </div>

            <!-- Sugestões Rápidas de Perguntas -->
            <div id="client-ai-suggestions" class="pt-1 flex flex-col gap-1.5">
                <p class="text-[10px] uppercase font-bold text-gray-400 tracking-wider mb-0.5 ml-1">Sugestões rápidas:</p>
                <button type="button" onclick="sendClientAiQuickMessage('Qual o status atual dos meus projetos?')" 
                        class="text-left text-xs bg-white hover:bg-indigo-50/70 border border-gray-200/90 hover:border-indigo-200 rounded-xl px-3 py-2 text-gray-700 font-medium transition-colors flex items-center justify-between group">
                    <span>🚀 Qual o status dos meus projetos?</span>
                    <i class="fas fa-arrow-right text-[10px] text-gray-300 group-hover:text-indigo-600 transition-colors"></i>
                </button>
                <button type="button" onclick="sendClientAiQuickMessage('Como abrir um novo chamado de suporte ou ajuste?')" 
                        class="text-left text-xs bg-white hover:bg-indigo-50/70 border border-gray-200/90 hover:border-indigo-200 rounded-xl px-3 py-2 text-gray-700 font-medium transition-colors flex items-center justify-between group">
                    <span>🎫 Como abrir um chamado de suporte?</span>
                    <i class="fas fa-arrow-right text-[10px] text-gray-300 group-hover:text-indigo-600 transition-colors"></i>
                </button>
                <button type="button" onclick="sendClientAiQuickMessage('Onde vejo minhas faturas e código Pix de pagamento?')" 
                        class="text-left text-xs bg-white hover:bg-indigo-50/70 border border-gray-200/90 hover:border-indigo-200 rounded-xl px-3 py-2 text-gray-700 font-medium transition-colors flex items-center justify-between group">
                    <span>💳 Onde vejo minhas faturas e Pix?</span>
                    <i class="fas fa-arrow-right text-[10px] text-gray-300 group-hover:text-indigo-600 transition-colors"></i>
                </button>
                <button type="button" onclick="sendClientAiQuickMessage('Como acessar meus e-mails corporativos e webmail?')" 
                        class="text-left text-xs bg-white hover:bg-indigo-50/70 border border-gray-200/90 hover:border-indigo-200 rounded-xl px-3 py-2 text-gray-700 font-medium transition-colors flex items-center justify-between group">
                    <span>✉️ Como acessar meus e-mails / webmail?</span>
                    <i class="fas fa-arrow-right text-[10px] text-gray-300 group-hover:text-indigo-600 transition-colors"></i>
                </button>
            </div>
        </div>

        <!-- Indicador de Digitando (Loading) -->
        <div id="client-ai-typing" class="hidden px-4 py-2 bg-slate-50/80 border-t border-gray-100 flex items-center gap-2 text-xs text-gray-500 shrink-0">
            <span class="w-2 h-2 rounded-full bg-indigo-500 animate-ping"></span>
            <span>Sofia está pensando...</span>
        </div>

        <!-- Formulário de Input -->
        <div class="p-3 bg-white border-t border-gray-100 shrink-0">
            <form id="client-ai-form" onsubmit="handleClientAiSubmit(event)" class="flex items-center gap-2">
                <input type="text" id="client-ai-input" placeholder="Digite sua dúvida ou pergunta..." autocomplete="off"
                       class="flex-1 bg-gray-50 border border-gray-200 rounded-2xl px-4 py-2.5 text-xs text-gray-800 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition-all">
                <button type="submit" id="client-ai-send-btn" 
                        class="w-10 h-10 rounded-2xl bg-gradient-to-tr from-blue-600 to-indigo-600 hover:from-blue-700 hover:to-indigo-700 text-white flex items-center justify-center transition-all shadow-md shadow-indigo-600/20 active:scale-95 disabled:opacity-50 disabled:cursor-not-allowed">
                    <i class="fas fa-paper-plane text-xs"></i>
                </button>
            </form>
            <div class="flex items-center justify-between mt-1.5 px-1 text-[10px] text-gray-400">
                <span>IA exclusiva para a sua empresa</span>
                <span>3 Pixel Design</span>
            </div>
        </div>
    </div>
</div>

<script>
(function() {
    let isOpen = false;
    let isSending = false;

    window.toggleClientAiWidget = function() {
        const win = document.getElementById('client-ai-window');
        const iconRobot = document.getElementById('client-ai-btn-icon');
        const iconClose = document.getElementById('client-ai-btn-close');
        const tooltip = document.getElementById('client-ai-tooltip');

        isOpen = !isOpen;

        if (isOpen) {
            win.classList.remove('hidden');
            setTimeout(() => {
                win.classList.remove('scale-95', 'opacity-0');
                win.classList.add('scale-100', 'opacity-100');
            }, 10);
            if (iconRobot) iconRobot.classList.add('hidden');
            if (iconClose) iconClose.classList.remove('hidden');
            if (tooltip) tooltip.classList.add('hidden');
            setTimeout(() => {
                const inp = document.getElementById('client-ai-input');
                if (inp) inp.focus();
            }, 100);
        } else {
            win.classList.remove('scale-100', 'opacity-100');
            win.classList.add('scale-95', 'opacity-0');
            setTimeout(() => {
                win.classList.add('hidden');
            }, 300);
            if (iconRobot) iconRobot.classList.remove('hidden');
            if (iconClose) iconClose.classList.add('hidden');
            if (tooltip && window.innerWidth >= 640) tooltip.classList.remove('hidden');
        }
    };

    window.sendClientAiQuickMessage = function(text) {
        const inp = document.getElementById('client-ai-input');
        if (inp) {
            inp.value = text;
            handleClientAiSubmit(new Event('submit'));
        }
    };

    window.clearClientAiChat = async function() {
        if (!confirm('Deseja reiniciar a conversa com o assistente?')) return;
        try {
            await fetch('api_client_ai.php?action=clear_history', { method: 'POST' });
            const box = document.getElementById('client-ai-messages');
            if (box) {
                box.innerHTML = `
                    <div class="flex gap-2.5 items-start">
                        <div class="w-7 h-7 rounded-xl bg-gradient-to-tr from-indigo-600 to-blue-600 text-white flex items-center justify-center text-xs shrink-0 shadow-2xs mt-0.5">
                            <i class="fas fa-robot text-[10px]"></i>
                        </div>
                        <div class="bg-white border border-gray-200/80 rounded-2xl rounded-tl-xs p-3.5 shadow-2xs text-gray-800 leading-relaxed max-w-[85%]">
                            <p class="font-semibold text-xs text-indigo-700 mb-1">Conversa reiniciada! 🔄</p>
                            <p class="text-xs text-gray-600 leading-relaxed">
                                Como posso ajudar com os seus projetos ou chamados agora?
                            </p>
                        </div>
                    </div>
                `;
            }
        } catch (e) {
            console.error('Erro ao limpar histórico:', e);
        }
    };

    window.handleClientAiSubmit = async function(e) {
        if (e && e.preventDefault) e.preventDefault();
        if (isSending) return;

        const input = document.getElementById('client-ai-input');
        const text = (input ? input.value : '').trim();
        if (!text) return;

        // Ocultar sugestões rápidas após primeira mensagem
        const sug = document.getElementById('client-ai-suggestions');
        if (sug) sug.classList.add('hidden');

        // Adicionar mensagem do cliente
        appendClientAiMessage('user', text);
        input.value = '';

        setClientAiLoading(true);

        try {
            const resp = await fetch('api_client_ai.php?action=chat', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ message: text })
            });

            const data = await resp.json();

            if (data.success && data.reply) {
                appendClientAiMessage('assistant', data.reply);
            } else {
                appendClientAiMessage('assistant', data.error || 'Desculpe, ocorreu uma instabilidade momentânea. Por favor, tente novamente.');
            }
        } catch (err) {
            console.error('Erro na requisição da IA:', err);
            appendClientAiMessage('assistant', 'Erro de conexão com o servidor. Verifique sua internet ou tente novamente em instantes.');
        } finally {
            setClientAiLoading(false);
            if (input) input.focus();
        }
    };

    function appendClientAiMessage(role, text) {
        const box = document.getElementById('client-ai-messages');
        if (!box) return;

        const isUser = (role === 'user');
        const wrapper = document.createElement('div');
        wrapper.className = isUser ? 'flex justify-end' : 'flex gap-2.5 items-start';

        if (isUser) {
            wrapper.innerHTML = `
                <div class="bg-gradient-to-r from-blue-600 to-indigo-600 text-white rounded-2xl rounded-tr-xs p-3 shadow-xs max-w-[85%] text-xs leading-relaxed break-words">
                    ${escapeHtml(text)}
                </div>
            `;
        } else {
            const formatted = formatMarkdownLight(text);
            wrapper.innerHTML = `
                <div class="w-7 h-7 rounded-xl bg-gradient-to-tr from-indigo-600 to-blue-600 text-white flex items-center justify-center text-xs shrink-0 shadow-2xs mt-0.5">
                    <i class="fas fa-robot text-[10px]"></i>
                </div>
                <div class="bg-white border border-gray-200/80 rounded-2xl rounded-tl-xs p-3.5 shadow-2xs text-gray-800 leading-relaxed max-w-[85%] text-xs break-words">
                    ${formatted}
                </div>
            `;
        }

        box.appendChild(wrapper);
        box.scrollTop = box.scrollHeight;
    }

    function setClientAiLoading(loading) {
        isSending = loading;
        const typing = document.getElementById('client-ai-typing');
        const btn = document.getElementById('client-ai-send-btn');
        const inp = document.getElementById('client-ai-input');

        if (typing) typing.classList.toggle('hidden', !loading);
        if (btn) btn.disabled = loading;
        if (inp) inp.disabled = loading;

        const box = document.getElementById('client-ai-messages');
        if (box && loading) box.scrollTop = box.scrollHeight;
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function formatMarkdownLight(text) {
        if (!text) return '';
        let escaped = escapeHtml(text);

        // Bold **texto**
        escaped = escaped.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>');
        // Italic *texto*
        escaped = escaped.replace(/\*(.*?)\*/g, '<em>$1</em>');
        // Tópicos - item
        escaped = escaped.replace(/(?:^|\n)- (.*?)(?=\n|$)/g, '<li class="ml-3 list-disc">$1</li>');
        // Quebras de linha
        escaped = escaped.replace(/\n/g, '<br>');

        return escaped;
    }
})();
</script>

