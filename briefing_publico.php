<?php
/**
 * briefing_publico.php — Entrevista Conversacional Fluida com Agente IA (Estilo Chat WhatsApp)
 *
 * - O Agente Estrategista da 3 Pixel conduz a conversa fazendo 1 pergunta fluida por vez,
 *   dependendo exatamente do que o cliente acabou de responder.
 * - Aceita texto, gravação de áudio no navegador (ou upload de áudio) e anexo de Logo / Referências.
 * - Ao concluir, apresenta o Resumo Executivo para aprovação do cliente e gera o Dossiê do Projeto!
 */

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Agency360Schema.php';
require_once __DIR__ . '/classes/AIOnboardingService.php';
require_once __DIR__ . '/helpers/notification_helper.php';

$token = trim((string)($_GET['token'] ?? ''));
$error = '';
$briefing = null;
$templateSnapshot = [];
$conversation = [];
$summaryState = [];
$attachments = [];
$savedAnswers = [];

if (!$token) {
    $error = 'Link de briefing inválido.';
} else {
    try {
        $pdo = Database::getInstance()->getConnection();
        Agency360Schema::ensure($pdo);
        $onboarding = new AIOnboardingService($pdo);

        $stmt = $pdo->prepare("
            SELECT b.*, p.client_id, p.name as project_name, p.project_type,
                   c.name as client_name, c.email as client_email
            FROM briefings b
            JOIN projects p ON b.project_id = p.id
            JOIN clients c ON p.client_id = c.id
            WHERE b.unique_token = ?
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $briefing = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$briefing) {
            $error = 'Briefing não encontrado ou link expirado.';
        } else {
            $templateSnapshot = !empty($briefing['template_snapshot']) ? (json_decode($briefing['template_snapshot'], true) ?: []) : [];
            if (!in_array($briefing['status'], ['completed', 'approved'], true)) {
                $conversation = $onboarding->ensureConversationInitialized($briefing);
            } else {
                $conversation = !empty($briefing['conversation_json']) ? (json_decode($briefing['conversation_json'], true) ?: []) : [];
            }
            $summaryState = !empty($briefing['summary_json']) ? (json_decode($briefing['summary_json'], true) ?: []) : [];
            $attachments = !empty($briefing['attachments_json']) ? (json_decode($briefing['attachments_json'], true) ?: []) : [];
            $savedAnswers = !empty($briefing['answers_json']) ? (json_decode($briefing['answers_json'], true) ?: []) : [];
        }
    } catch (Throwable $e) {
        $error = 'Erro ao carregar briefing: ' . $e->getMessage();
    }
}

// Endpoints AJAX da conversa fluida: chat_turn e finalize
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');

    if (!$briefing) {
        echo json_encode(['success' => false, 'message' => 'Briefing inválido ou expirado.']);
        exit;
    }

    if ($_POST['action'] === 'chat_turn') {
        try {
            $onboarding = new AIOnboardingService($pdo);
            $res = $onboarding->handleConversationalTurn($token, [
                'message'         => $_POST['message'] ?? '',
                'request_summary' => !empty($_POST['request_summary']),
                'audio_file'      => $_FILES['audio'] ?? null,
                'audio_mime'      => $_POST['audio_mime'] ?? '',
                'files'           => $_FILES['files'] ?? null
            ]);
            echo json_encode($res);
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($_POST['action'] === 'finalize') {
        try {
            $onboarding = new AIOnboardingService($pdo);
            $extraNote = trim((string)($_POST['extra_note'] ?? ''));
            $fin = $onboarding->finalizeConversationalBriefing($token, $extraNote);
            $brainGenerated = !empty($fin['brain_generated']);

            // Notificar Admins no Sino do Painel
            try {
                $stAdm = $pdo->query("SELECT id FROM users WHERE role IN ('admin', 'manager') AND status = 'active'");
                $admins = $stAdm ? $stAdm->fetchAll(PDO::FETCH_COLUMN) : [];
                foreach ($admins as $aid) {
                    if (function_exists('sendNotification')) {
                        @sendNotification(
                            (int)$aid,
                            "✅ Entrevista de Briefing Concluída: {$briefing['client_name']}",
                            "O cliente concluiu o bate-papo do projeto '{$briefing['project_name']}'" . ($brainGenerated ? " e o Dossiê Estratégico já foi gerado pela IA!" : "."),
                            'success'
                        );
                    }
                }
            } catch (Throwable $eNotif) {}

            // Enviar e-mail de aviso à equipe
            try {
                require_once __DIR__ . '/classes/MailSender.php';
                $mailer = new MailSender();
                $subject = 'Entrevista de Briefing Concluída — ' . ($briefing['project_name'] ?? 'Projeto');
                $htmlMsg = "<h3>Briefing Conversacional Concluído pelo Cliente</h3>"
                         . "<p><strong>Cliente:</strong> " . htmlspecialchars($briefing['client_name'] ?? 'N/A') . "<br>"
                         . "<strong>Projeto:</strong> " . htmlspecialchars($briefing['project_name'] ?? 'N/A') . "<br>"
                         . "<strong>Dossiê Estratégico IA:</strong> " . ($brainGenerated ? 'Gerado e disponível na Aba Briefing do Projeto!' : 'Pronto para gerar na Aba Briefing do Projeto.') . "</p>";
                @$mailer->send([
                    'to'      => ['contato@3pixeldesign.com.br'],
                    'subject' => $subject,
                    'html'    => $htmlMsg,
                    'text'    => strip_tags($htmlMsg)
                ]);
            } catch (Throwable $eMail) {}

            echo json_encode(['success' => true, 'brain_generated' => $brainGenerated]);
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }
}

$pageTitle = $templateSnapshot['template_name'] ?? 'Briefing Inteligente';
$progressInit = (int)($briefing['progress_percent'] ?? 10);
$isCompleted = $briefing && in_array($briefing['status'], ['completed', 'approved'], true);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?= htmlspecialchars($pageTitle) ?> | SINTETICA Solutions</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .chat-bg {
            background-color: #f8fafc;
            background-image: radial-gradient(#cbd5e1 0.65px, transparent 0.65px);
            background-size: 20px 20px;
        }
        .typing-dot {
            animation: typingBounce 1.2s infinite ease-in-out;
        }
        .typing-dot:nth-child(2) { animation-delay: 0.18s; }
        .typing-dot:nth-child(3) { animation-delay: 0.36s; }
        @keyframes typingBounce {
            0%, 80%, 100% { transform: scale(0.7); opacity: 0.4; }
            40% { transform: scale(1.1); opacity: 1; }
        }
    </style>
</head>
<body class="bg-slate-900 min-h-screen flex flex-col items-center justify-center sm:p-4">

<?php if ($error): ?>
    <div class="max-w-md w-full mx-4 bg-white rounded-3xl shadow-2xl p-8 text-center">
        <div class="w-16 h-16 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-4">
            <i class="fas fa-exclamation-triangle text-rose-600 text-2xl"></i>
        </div>
        <h1 class="text-xl font-extrabold text-slate-900 mb-2">Link Indisponível</h1>
        <p class="text-sm text-slate-600"><?= htmlspecialchars($error) ?></p>
    </div>

<?php elseif ($isCompleted): ?>
    <!-- TELA DE BRIEFING CONCLUÍDO -->
    <div class="max-w-2xl w-full mx-auto my-6 px-4 sm:px-0">
        <div class="bg-white rounded-3xl shadow-2xl overflow-hidden border border-slate-100">
            <div class="bg-gradient-to-r from-emerald-600 to-teal-600 px-6 py-8 text-center text-white">
                <div class="w-16 h-16 bg-white/20 rounded-2xl flex items-center justify-center mx-auto mb-3">
                    <i class="fas fa-check-circle text-3xl"></i>
                </div>
                <h1 class="text-2xl font-extrabold">Briefing Recebido com Sucesso!</h1>
                <p class="text-emerald-100 text-sm mt-1">Projeto: <strong><?= htmlspecialchars($briefing['project_name']) ?></strong></p>
                <?php if (!empty($briefing['completed_at'])): ?>
                <p class="text-emerald-200 text-xs mt-1">Concluído em <?= date('d/m/Y \à\s H:i', strtotime($briefing['completed_at'])) ?></p>
                <?php endif; ?>
            </div>

            <div class="p-6 sm:p-8 space-y-6">
                <div class="bg-emerald-50 border border-emerald-200 rounded-2xl p-4 flex items-start gap-3">
                    <i class="fas fa-sparkles text-emerald-600 mt-0.5 text-lg"></i>
                    <p class="text-sm text-emerald-950">
                        Muito obrigado, <strong><?= htmlspecialchars($briefing['client_name']) ?></strong>! Nossa equipe na <strong>SINTETICA Solutions</strong> já recebeu todas as suas informações, áudios e referências para iniciar a produção do seu projeto.
                    </p>
                </div>

                <?php if (!empty($summaryState['executive_summary'])): ?>
                <div class="bg-slate-50 rounded-2xl p-4 border border-slate-200">
                    <p class="text-xs font-extrabold uppercase tracking-wider text-blue-600 mb-1">Visão Geral Registrada</p>
                    <p class="text-sm text-slate-700 leading-relaxed"><?= nl2br(htmlspecialchars($summaryState['executive_summary'])) ?></p>
                </div>
                <?php endif; ?>

                <?php if (!empty($savedAnswers)): ?>
                <div class="space-y-3">
                    <h2 class="text-sm font-extrabold uppercase tracking-wider text-slate-500">Resumo Estratégico do Projeto</h2>
                    <?php foreach ($savedAnswers as $topic => $val): ?>
                    <div class="bg-white border border-slate-200 rounded-xl p-4">
                        <p class="text-xs font-bold text-slate-500 uppercase mb-1"><?= htmlspecialchars((string)$topic) ?></p>
                        <p class="text-sm text-slate-900 whitespace-pre-wrap"><?= htmlspecialchars(is_array($val) ? implode(', ', $val) : (string)$val) ?></p>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

<?php else: ?>
    <!-- APLICATIVO DE CONVERSA FLUIDA (ESTILO WHATSAPP / CONSULTOR IA) -->
    <div class="w-full max-w-3xl h-[100dvh] sm:h-[92vh] bg-white sm:rounded-3xl shadow-2xl flex flex-col overflow-hidden border border-slate-800/40">

        <!-- Header Fixo -->
        <header class="bg-gradient-to-r from-slate-900 via-blue-950 to-indigo-950 text-white px-4 sm:px-6 py-3.5 shrink-0">
            <div class="flex items-center justify-between gap-3">
                <div class="flex items-center gap-3 min-w-0">
                    <div class="relative shrink-0">
                        <div class="w-11 h-11 rounded-2xl bg-gradient-to-tr from-blue-500 to-indigo-500 flex items-center justify-center shadow-lg">
                            <i class="fas fa-comments text-white text-lg"></i>
                        </div>
                        <span class="w-3 h-3 rounded-full bg-emerald-400 border-2 border-slate-900 absolute -bottom-0.5 -right-0.5"></span>
                    </div>
                    <div class="min-w-0">
                        <h1 class="text-sm sm:text-base font-extrabold truncate">Consultor Estratégico • 3 Pixel</h1>
                        <p class="text-[11px] sm:text-xs text-blue-200 truncate">
                            Projeto: <strong><?= htmlspecialchars($briefing['project_name']) ?></strong>
                        </p>
                    </div>
                </div>
            </div>

            <!-- Barra de Progresso Fluida -->
            <div class="mt-3 flex items-center gap-3">
                <div class="flex-1 h-1.5 bg-white/15 rounded-full overflow-hidden">
                    <div id="progressBarFill" class="h-full bg-gradient-to-r from-emerald-400 to-cyan-400 transition-all duration-500" style="width: <?= $progressInit ?>%"></div>
                </div>
                <span id="progressLabel" class="text-[11px] font-bold text-emerald-300 shrink-0"><?= $progressInit ?>%</span>
            </div>
        </header>

        <!-- Área de Mensagens do Chat -->
        <main id="chatViewport" class="flex-1 overflow-y-auto chat-bg p-4 sm:p-6 space-y-4">
            <div class="text-center">
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-blue-50 border border-blue-200/80 text-[11px] font-semibold text-blue-800 shadow-sm">
                    <i class="fas fa-microphone-lines text-blue-600"></i>
                    Responda digitando, gravando áudio ou anexando sua logo e referências
                </span>
            </div>

            <div id="messagesList" class="space-y-4"></div>

            <!-- Indicador "Consultor ouvindo / digitando..." -->
            <div id="typingIndicator" class="hidden flex items-start gap-2.5">
                <div class="w-8 h-8 rounded-xl bg-blue-600 text-white flex items-center justify-center shrink-0 text-xs shadow">
                    <i class="fas fa-sparkles"></i>
                </div>
                <div class="bg-white border border-slate-200 rounded-2xl rounded-tl-sm px-4 py-3 shadow-sm flex items-center gap-2">
                    <span class="flex items-center gap-1">
                        <span class="w-2 h-2 rounded-full bg-blue-600 typing-dot"></span>
                        <span class="w-2 h-2 rounded-full bg-blue-600 typing-dot"></span>
                        <span class="w-2 h-2 rounded-full bg-blue-600 typing-dot"></span>
                    </span>
                    <span id="typingStatusText" class="text-xs text-slate-500 font-medium ml-1">Analisando sua resposta...</span>
                </div>
            </div>

            <!-- Card de Resumo Executivo para Aprovação Final -->
            <div id="summaryConfirmationCard" class="hidden bg-white border-2 border-emerald-500 rounded-3xl shadow-xl overflow-hidden my-4">
                <div class="bg-gradient-to-r from-emerald-600 to-teal-600 px-5 py-4 text-white flex items-center justify-between">
                    <div class="flex items-center gap-2.5">
                        <i class="fas fa-clipboard-check text-xl"></i>
                        <div>
                            <h3 class="text-sm sm:text-base font-extrabold">Resumo do Seu Briefing</h3>
                            <p class="text-[11px] text-emerald-100">Confira se captamos tudo certinho antes de finalizar</p>
                        </div>
                    </div>
                </div>
                <div class="p-5 space-y-4">
                    <p id="summaryExecParagraph" class="text-xs sm:text-sm text-slate-700 bg-emerald-50/60 border border-emerald-100 rounded-xl p-3.5 leading-relaxed"></p>
                    <div id="summaryTopicsGrid" class="space-y-2.5"></div>

                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1">Quer deixar alguma observação extra final? (Opcional)</label>
                        <textarea id="finalExtraNote" rows="2" class="w-full border border-slate-200 rounded-xl px-3 py-2 text-xs sm:text-sm focus:ring-2 focus:ring-emerald-500 outline-none" placeholder="Se quiser acrescentar algum detalhe final, escreva aqui..."></textarea>
                    </div>

                    <div class="flex flex-col sm:flex-row gap-2.5 pt-2">
                        <button type="button" id="btnFinalizeBriefing" onclick="confirmAndFinalizeBriefing()"
                                class="flex-1 py-3.5 px-5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-sm shadow-lg shadow-emerald-600/20 transition flex items-center justify-center gap-2">
                            <i class="fas fa-check-circle"></i>
                            <span>Confirmar e Enviar Briefing</span>
                        </button>
                        <button type="button" onclick="continueChatting()"
                                class="py-3 px-4 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-xs sm:text-sm transition">
                            Continuar conversando
                        </button>
                    </div>
                </div>
            </div>
        </main>

        <!-- Preview de Anexos Selecionados antes de enviar -->
        <div id="pendingFilesBar" class="hidden bg-slate-50 border-t border-slate-200 px-4 py-2.5 flex flex-wrap items-center gap-2 shrink-0"></div>

        <!-- Barra de Gravação de Voz ao Vivo -->
        <div id="voiceRecordingBar" class="hidden bg-rose-600 text-white px-4 py-3.5 flex items-center justify-between gap-3 shrink-0">
            <div class="flex items-center gap-2.5 text-sm font-bold">
                <span class="w-3 h-3 rounded-full bg-white animate-ping"></span>
                <span>Gravando áudio... <span id="voiceTimer" class="font-mono">00:00</span></span>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" onclick="cancelVoiceRecording()" class="px-3 py-1.5 rounded-lg bg-white/15 hover:bg-white/25 text-white text-xs font-semibold transition">
                    Cancelar
                </button>
                <button type="button" onclick="finishAndSendVoiceRecording()" class="px-4 py-1.5 rounded-lg bg-white text-rose-700 hover:bg-rose-50 text-xs font-extrabold shadow transition flex items-center gap-1.5">
                    <i class="fas fa-paper-plane"></i> Enviar Áudio
                </button>
            </div>
        </div>

        <!-- Barra Inferior de Digitação + Áudio + Anexos (Estilo WhatsApp) -->
        <footer id="composerFooter" class="bg-white border-t border-slate-200 p-3 sm:px-4 shrink-0">
            <div class="flex items-end gap-2">
                <!-- Botão Anexar Logo / Arquivos / Áudio gravado -->
                <label class="w-11 h-11 rounded-2xl bg-slate-100 hover:bg-slate-200 text-slate-600 flex items-center justify-center cursor-pointer transition shrink-0" title="Anexar Logo, Fotos, PDF ou Referências">
                    <i class="fas fa-paperclip text-base"></i>
                    <input type="file" id="chatFilesInput" multiple accept="image/*,.pdf,.doc,.docx,audio/*" class="hidden" onchange="handleSelectedFiles(this)">
                </label>

                <!-- Campo de Texto -->
                <div class="flex-1 bg-slate-100 rounded-2xl border border-transparent focus-within:border-blue-400 focus-within:bg-white transition px-3.5 py-2">
                    <textarea id="chatTextInput" rows="1"
                              placeholder="Digite sua resposta ou clique no microfone..."
                              oninput="autoGrowTextarea(this)"
                              onkeydown="handleComposerKeydown(event)"
                              class="w-full bg-transparent text-sm text-slate-900 outline-none resize-none max-h-32 leading-relaxed"></textarea>
                </div>

                <!-- Botão Gravar Áudio -->
                <button type="button" id="btnMicAction" onclick="startVoiceRecording()"
                        class="w-11 h-11 rounded-2xl bg-indigo-50 hover:bg-indigo-100 text-indigo-600 border border-indigo-200 flex items-center justify-center transition shrink-0"
                        title="Gravar resposta em áudio">
                    <i class="fas fa-microphone text-base"></i>
                </button>

                <!-- Botão Enviar -->
                <button type="button" id="btnSendTurn" onclick="sendTextAndFilesTurn()"
                        class="w-11 h-11 rounded-2xl bg-blue-600 hover:bg-blue-700 text-white shadow-md shadow-blue-600/20 flex items-center justify-center transition shrink-0"
                        title="Enviar resposta">
                    <i class="fas fa-paper-plane text-sm"></i>
                </button>
            </div>
        </footer>
    </div>

    <script>
        const INITIAL_CONVERSATION = <?= json_encode($conversation, JSON_UNESCAPED_UNICODE) ?>;
        const INITIAL_SUMMARY      = <?= json_encode($summaryState, JSON_UNESCAPED_UNICODE) ?>;
        let chatHistory  = Array.isArray(INITIAL_CONVERSATION) ? INITIAL_CONVERSATION : [];
        let summaryData  = INITIAL_SUMMARY || {};
        let pendingFiles = [];
        let isSending    = false;

        // MediaRecorder state
        let mediaRecorder = null;
        let audioChunks   = [];
        let recordCancel  = false;
        let timerInterval = null;
        let recordSeconds = 0;

        function escapeHtml(str) {
            return String(str || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        function formatRichText(str) {
            let safe = escapeHtml(str);
            safe = safe.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
            return safe.replace(/\n/g, '<br>');
        }

        function renderAllMessages() {
            const list = document.getElementById('messagesList');
            if (!list) return;
            list.innerHTML = '';

            chatHistory.forEach((msg) => {
                list.appendChild(createMessageElement(msg));
            });

            if (summaryData && summaryData.ready_to_finish) {
                showSummaryCard(summaryData);
            }
            scrollToBottom();
        }

        function createMessageElement(msg) {
            const wrap = document.createElement('div');
            const isAgent = msg.role === 'assistant';

            if (isAgent) {
                wrap.className = 'flex items-start gap-2.5 max-w-[90%] sm:max-w-[82%]';
                wrap.innerHTML = `
                    <div class="w-8 h-8 rounded-xl bg-gradient-to-tr from-blue-600 to-indigo-600 text-white flex items-center justify-center shrink-0 text-xs shadow mt-0.5">
                        <i class="fas fa-user-tie"></i>
                    </div>
                    <div class="bg-white border border-slate-200/90 text-slate-800 rounded-2xl rounded-tl-sm px-4 py-3 shadow-sm text-sm leading-relaxed">
                        ${formatRichText(msg.text || '')}
                    </div>
                `;
            } else {
                wrap.className = 'flex justify-end';
                let audioHtml = '';
                if (msg.audio_url) {
                    audioHtml = `
                        <div class="mb-2 bg-white/15 rounded-xl p-2.5">
                            <div class="text-[11px] text-blue-100 font-semibold mb-1"><i class="fas fa-microphone mr-1"></i>Mensagem de Voz</div>
                            <audio controls preload="metadata" src="${escapeHtml(msg.audio_url)}" class="w-60 sm:w-72 h-8"></audio>
                            ${msg.transcript ? `<p class="text-[11px] text-blue-100/90 italic mt-1.5 border-t border-white/15 pt-1.5">"${escapeHtml(msg.transcript)}"</p>` : ''}
                        </div>
                    `;
                }

                let attHtml = '';
                if (Array.isArray(msg.attachments) && msg.attachments.length > 0) {
                    attHtml = '<div class="flex flex-wrap gap-2 mb-2">' + msg.attachments.map(att => {
                        if (att.is_image && att.url) {
                            return `<a href="${escapeHtml(att.url)}" target="_blank" class="block w-24 h-24 rounded-xl overflow-hidden border border-white/30 bg-white/10">
                                <img src="${escapeHtml(att.url)}" alt="${escapeHtml(att.name)}" class="w-full h-full object-cover">
                            </a>`;
                        }
                        return `<a href="${escapeHtml(att.url || '#')}" target="_blank" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-white/15 text-xs text-white">
                            <i class="fas fa-file-lines"></i> <span class="truncate max-w-[160px]">${escapeHtml(att.name)}</span>
                        </a>`;
                    }).join('') + '</div>';
                }

                wrap.innerHTML = `
                    <div class="max-w-[88%] sm:max-w-[78%] bg-gradient-to-br from-blue-600 to-indigo-600 text-white rounded-2xl rounded-tr-sm px-4 py-3 shadow-md text-sm leading-relaxed">
                        ${attHtml}
                        ${audioHtml}
                        ${msg.text ? `<div>${formatRichText(msg.text)}</div>` : ''}
                    </div>
                `;
            }
            return wrap;
        }

        function scrollToBottom() {
            const vp = document.getElementById('chatViewport');
            if (vp) {
                setTimeout(() => { vp.scrollTop = vp.scrollHeight; }, 50);
            }
        }

        function updateProgressUI(pct) {
            const val = Math.max(5, Math.min(100, Number(pct) || 10));
            const bar = document.getElementById('progressBarFill');
            const lbl = document.getElementById('progressLabel');
            if (bar) bar.style.width = val + '%';
            if (lbl) lbl.textContent = val + '%';
        }

        function showSummaryCard(sum) {
            const card = document.getElementById('summaryConfirmationCard');
            const execEl = document.getElementById('summaryExecParagraph');
            const grid = document.getElementById('summaryTopicsGrid');
            if (!card || !grid) return;

            if (execEl) {
                execEl.textContent = sum.executive_summary || 'Confira abaixo os pontos estratégicos levantados na nossa conversa:';
                execEl.classList.toggle('hidden', !sum.executive_summary);
            }

            const topics = sum.topics || {};
            grid.innerHTML = Object.keys(topics).map((k) => `
                <div class="bg-slate-50 border border-slate-200 rounded-xl p-3">
                    <p class="text-[11px] font-extrabold uppercase tracking-wider text-slate-500 mb-0.5">${escapeHtml(k)}</p>
                    <p class="text-xs sm:text-sm text-slate-900 whitespace-pre-wrap">${escapeHtml(topics[k])}</p>
                </div>
            `).join('');

            card.classList.remove('hidden');
            scrollToBottom();
        }

        function continueChatting() {
            document.getElementById('summaryConfirmationCard')?.classList.add('hidden');
            document.getElementById('chatTextInput')?.focus();
        }

        function autoGrowTextarea(el) {
            el.style.height = 'auto';
            el.style.height = Math.min(el.scrollHeight, 128) + 'px';
        }

        function handleComposerKeydown(e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                sendTextAndFilesTurn();
            }
        }

        function handleSelectedFiles(input) {
            if (!input.files || !input.files.length) return;
            Array.from(input.files).forEach((file) => {
                // Se o cliente selecionou um arquivo de áudio pelo clipe, envia direto como áudio!
                if (file.type && file.type.startsWith('audio/')) {
                    sendTurnPayload({ audioBlob: file, audioName: file.name, audioMime: file.type });
                } else {
                    pendingFiles.push(file);
                }
            });
            input.value = '';
            renderPendingFiles();
        }

        function renderPendingFiles() {
            const bar = document.getElementById('pendingFilesBar');
            if (!bar) return;
            if (!pendingFiles.length) {
                bar.classList.add('hidden');
                bar.innerHTML = '';
                return;
            }
            bar.classList.remove('hidden');
            bar.innerHTML = pendingFiles.map((f, idx) => `
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-blue-50 border border-blue-200 text-xs font-medium text-blue-800">
                    <i class="fas fa-paperclip text-blue-500"></i>
                    <span class="truncate max-w-[150px]">${escapeHtml(f.name)}</span>
                    <button type="button" onclick="removePendingFile(${idx})" class="text-blue-400 hover:text-rose-600 ml-1"><i class="fas fa-times"></i></button>
                </span>
            `).join('');
        }

        window.removePendingFile = function(idx) {
            pendingFiles.splice(idx, 1);
            renderPendingFiles();
        };

        async function sendTextAndFilesTurn() {
            if (isSending) return;
            const input = document.getElementById('chatTextInput');
            const text = input ? input.value.trim() : '';
            if (!text && pendingFiles.length === 0) return;

            const filesToSend = [...pendingFiles];
            pendingFiles = [];
            renderPendingFiles();
            if (input) {
                input.value = '';
                input.style.height = 'auto';
            }

            await sendTurnPayload({ text, files: filesToSend });
        }

        async function requestSummaryNow() {
            if (isSending) return;
            await sendTurnPayload({ requestSummary: true });
        }

        async function sendTurnPayload({ text = '', audioBlob = null, audioName = 'gravacao.webm', audioMime = '', files = [], requestSummary = false }) {
            isSending = true;
            const typing = document.getElementById('typingIndicator');
            const typingTxt = document.getElementById('typingStatusText');
            const btnSend = document.getElementById('btnSendTurn');

            if (typingTxt) {
                typingTxt.textContent = audioBlob
                    ? 'Ouvindo seu áudio e preparando a próxima pergunta...'
                    : (requestSummary ? 'Organizando o resumo completo do seu briefing...' : 'Analisando sua resposta...');
            }
            typing?.classList.remove('hidden');
            if (btnSend) btnSend.disabled = true;
            scrollToBottom();

            const fd = new FormData();
            fd.append('action', 'chat_turn');
            if (text) fd.append('message', text);
            if (requestSummary) fd.append('request_summary', '1');
            if (audioBlob) {
                fd.append('audio', audioBlob, audioName);
                fd.append('audio_mime', audioMime || audioBlob.type || 'audio/webm');
            }
            if (files && files.length) {
                files.forEach((f) => fd.append('files[]', f, f.name));
            }

            try {
                const res = await fetch(window.location.href, { method: 'POST', body: fd });
                const data = await res.json();
                if (!data || !data.success) {
                    throw new Error((data && data.message) || 'Falha ao enviar resposta.');
                }

                if (data.user_message) chatHistory.push(data.user_message);
                if (data.assistant_message) chatHistory.push(data.assistant_message);
                if (data.summary) summaryData = data.summary;

                updateProgressUI(data.progress_percent || 20);
                renderAllMessages();
            } catch (err) {
                alert(err.message || 'Erro de conexão. Tente novamente.');
            } finally {
                isSending = false;
                typing?.classList.add('hidden');
                if (btnSend) btnSend.disabled = false;
                scrollToBottom();
            }
        }

        // Gravação de Áudio (MediaRecorder compatível com Chrome, Android e Safari iOS)
        async function startVoiceRecording() {
            if (isSending || mediaRecorder) return;
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                alert('Seu navegador não permite gravação direta. Use o ícone de clipe (📎) para enviar um áudio gravado.');
                return;
            }
            try {
                const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
                let mimeType = '';
                if (window.MediaRecorder && MediaRecorder.isTypeSupported) {
                    if (MediaRecorder.isTypeSupported('audio/webm;codecs=opus')) mimeType = 'audio/webm;codecs=opus';
                    else if (MediaRecorder.isTypeSupported('audio/mp4')) mimeType = 'audio/mp4';
                    else if (MediaRecorder.isTypeSupported('audio/webm')) mimeType = 'audio/webm';
                }

                audioChunks = [];
                recordCancel = false;
                mediaRecorder = mimeType ? new MediaRecorder(stream, { mimeType }) : new MediaRecorder(stream);

                mediaRecorder.ondataavailable = (e) => {
                    if (e.data && e.data.size > 0) audioChunks.push(e.data);
                };

                mediaRecorder.onstop = async () => {
                    stream.getTracks().forEach((t) => t.stop());
                    clearInterval(timerInterval);
                    const usedMime = mediaRecorder ? (mediaRecorder.mimeType || mimeType || 'audio/webm') : 'audio/webm';
                    mediaRecorder = null;

                    document.getElementById('voiceRecordingBar')?.classList.add('hidden');
                    document.getElementById('composerFooter')?.classList.remove('hidden');

                    if (recordCancel || audioChunks.length === 0) return;
                    const blob = new Blob(audioChunks, { type: usedMime });
                    const ext = usedMime.includes('mp4') ? 'm4a' : 'webm';
                    const textDraft = document.getElementById('chatTextInput')?.value.trim() || '';
                    if (textDraft) document.getElementById('chatTextInput').value = '';
                    await sendTurnPayload({
                        text: textDraft,
                        audioBlob: blob,
                        audioName: `resposta_voz.${ext}`,
                        audioMime: usedMime
                    });
                };

                mediaRecorder.start();
                recordSeconds = 0;
                document.getElementById('voiceTimer').textContent = '00:00';
                document.getElementById('composerFooter')?.classList.add('hidden');
                document.getElementById('voiceRecordingBar')?.classList.remove('hidden');

                timerInterval = setInterval(() => {
                    recordSeconds++;
                    const m = String(Math.floor(recordSeconds / 60)).padStart(2, '0');
                    const s = String(recordSeconds % 60).padStart(2, '0');
                    document.getElementById('voiceTimer').textContent = `${m}:${s}`;
                }, 1000);
            } catch (err) {
                alert('Permita o acesso ao microfone no navegador para gravar áudio.');
            }
        }

        function cancelVoiceRecording() {
            recordCancel = true;
            if (mediaRecorder && mediaRecorder.state !== 'inactive') {
                mediaRecorder.stop();
            }
        }

        function finishAndSendVoiceRecording() {
            recordCancel = false;
            if (mediaRecorder && mediaRecorder.state !== 'inactive') {
                mediaRecorder.stop();
            }
        }

        async function confirmAndFinalizeBriefing() {
            const btn = document.getElementById('btnFinalizeBriefing');
            const orig = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i> Finalizando e gerando estratégia...';
            }

            const fd = new FormData();
            fd.append('action', 'finalize');
            fd.append('extra_note', document.getElementById('finalExtraNote')?.value || '');

            try {
                const res = await fetch(window.location.href, { method: 'POST', body: fd });
                const data = await res.json();
                if (!data || !data.success) {
                    throw new Error((data && data.message) || 'Erro ao finalizar briefing.');
                }
                window.location.reload();
            } catch (err) {
                alert(err.message);
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = orig;
                }
            }
        }

        document.addEventListener('DOMContentLoaded', renderAllMessages);
    </script>
<?php endif; ?>
</body>
</html>
