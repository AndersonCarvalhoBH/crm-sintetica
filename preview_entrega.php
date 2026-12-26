<?php
/**
 * preview_entrega.php — Estúdio Ao Vivo de Prévia Web & Central de Aprovação do Cliente (Módulo 3)
 *
 * - Para a Equipe (Admin logado): alterna entre páginas (Home/Sobre/Serviços/Contato),
 *   testa Desktop/Tablet/Celular, compara versões (v1, v2, v3...), pede ajustes em linguagem
 *   natural para a IA gerar nova versão na hora e envia o link para o cliente aprovar!
 * - Para o Cliente (acesso direto via token público ou pelo Portal): navega na prévia ao vivo
 *   e clica em "Aprovar Prévia" ou "Solicitar Ajustes".
 */

session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Agency360Schema.php';
require_once __DIR__ . '/classes/AIWebFactoryService.php';
require_once __DIR__ . '/helpers/notification_helper.php';

$token = trim((string)($_GET['token'] ?? ''));
$pdo = Database::getInstance()->getConnection();
Agency360Schema::ensure($pdo);
$factory = new AIWebFactoryService($pdo);

$staffRoles = ['admin', 'manager', 'support', 'atendimento', 'vendedor', 'designer', 'developer'];
$isStaff = isset($_SESSION['user_id']) && in_array(($_SESSION['role'] ?? ''), $staffRoles, true);

// Endpoint AJAX público (por token) para o Cliente Aprovar ou Pedir Ajustes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['client_action'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $decision = $_POST['client_action'] === 'approve' ? 'approve' : 'request_changes';
        $author = trim((string)($_POST['author_name'] ?? ''));
        $feedback = trim((string)($_POST['feedback_text'] ?? ''));
        $res = $factory->recordClientDecision($token, $decision, $author, $feedback);

        // Notificar Admins no Sino do Painel
        $delivInfo = $factory->getDeliverableByToken($token);
        if ($delivInfo) {
            try {
                $stAdm = $pdo->query("SELECT id FROM users WHERE role IN ('admin', 'manager') AND status = 'active'");
                foreach (($stAdm ? $stAdm->fetchAll(PDO::FETCH_COLUMN) : []) as $aid) {
                    if (function_exists('sendNotification')) {
                        @sendNotification(
                            (int)$aid,
                            $decision === 'approve'
                                ? "🎉 Prévia APROVADA: {$delivInfo['project_name']}"
                                : "✏️ Ajuste Solicitado na Prévia: {$delivInfo['project_name']}",
                            $decision === 'approve'
                                ? "O cliente {$delivInfo['client_name']} aprovou oficialmente a v{$delivInfo['version']}!"
                                : "O cliente pediu ajustes na v{$delivInfo['version']}: " . mb_substr($feedback, 0, 100),
                            $decision === 'approve' ? 'success' : 'warning'
                        );
                    }
                }
            } catch (Throwable $eN) {}
        }

        echo json_encode($res);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

$deliverable = $token !== '' ? $factory->getDeliverableByToken($token) : null;
if (!$deliverable) {
    http_response_code(404);
    die('<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><script src="https://cdn.tailwindcss.com"></script></head><body class="bg-slate-950 text-white min-h-screen flex items-center justify-center p-6"><div class="max-w-md text-center space-y-3"><h1 class="text-2xl font-bold">Prévia não encontrada</h1><p class="text-slate-400 text-sm">Verifique se o link está completo ou solicite um novo link à equipe da SINTETICA Solutions.</p></div></body></html>');
}

$filesData = $deliverable['files'] ?? [];
$versionsMap = $filesData['versions'] ?? [];
$latestVer = (int)($deliverable['version'] ?? 1);
$selectedVer = isset($_GET['v']) && isset($versionsMap[(string)(int)$_GET['v']]) ? (int)$_GET['v'] : $latestVer;
$activeVerInfo = $versionsMap[(string)$selectedVer] ?? (reset($versionsMap) ?: ['pages' => []]);
$pages = $activeVerInfo['pages'] ?? [];
$initialPageUrl = $pages[0]['url'] ?? '';

// Último pedido de ajuste pendente do cliente (se status === 'changes_requested')
$latestClientFeedback = '';
foreach (($deliverable['revisions'] ?? []) as $rev) {
    if (($rev['requested_by_type'] ?? '') === 'client' && !empty($rev['feedback_text'])) {
        $latestClientFeedback = $rev['feedback_text'];
        break;
    }
}

$statusBadgeMap = [
    'internal_review'   => ['label' => 'Em Revisão Interna',      'cls' => 'bg-indigo-500/20 text-indigo-200 border-indigo-400/30'],
    'awaiting_client'   => ['label' => 'Aguardando Aprovação',    'cls' => 'bg-amber-500/20 text-amber-200 border-amber-400/30'],
    'changes_requested' => ['label' => 'Ajustes Solicitados',     'cls' => 'bg-rose-500/20 text-rose-200 border-rose-400/30'],
    'approved'          => ['label' => 'Aprovado pelo Cliente',   'cls' => 'bg-emerald-500/25 text-emerald-200 border-emerald-400/40'],
    'published'         => ['label' => 'Publicado no Ar',         'cls' => 'bg-cyan-500/25 text-cyan-200 border-cyan-400/40']
];
$stInfo = $statusBadgeMap[$deliverable['status'] ?? 'internal_review'] ?? $statusBadgeMap['internal_review'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($deliverable['title']) ?> (v<?= $selectedVer ?>) | SINTETICA Solutions</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
    </style>
</head>
<body class="bg-slate-950 h-screen flex flex-col overflow-hidden select-none">

    <!-- BARRA SUPERIOR DO ESTÚDIO DE PRÉVIA & APROVAÇÃO -->
    <header class="bg-slate-900 border-b border-slate-800 px-3 sm:px-5 py-2.5 flex flex-wrap items-center justify-between gap-3 shrink-0 z-30">
        <!-- Esquerda: Projeto + Seletor de Versão + Status -->
        <div class="flex items-center gap-3 min-w-0">
            <div class="w-9 h-9 rounded-xl bg-gradient-to-tr from-blue-600 to-purple-600 flex items-center justify-center text-white font-extrabold text-xs shrink-0 shadow">
                3P
            </div>
            <div class="min-w-0">
                <div class="flex items-center gap-2">
                    <h1 class="text-xs sm:text-sm font-bold text-white truncate max-w-[180px] sm:max-w-[260px]">
                        <?= htmlspecialchars($deliverable['project_name']) ?>
                    </h1>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold border <?= $stInfo['cls'] ?>">
                        <?= htmlspecialchars($stInfo['label']) ?>
                    </span>
                </div>
                <div class="flex items-center gap-2 mt-0.5">
                    <select id="versionSelect" onchange="switchVersion(this.value)" class="bg-slate-800 text-slate-200 text-[11px] font-semibold px-2 py-0.5 rounded border border-slate-700 outline-none cursor-pointer">
                        <?php foreach (array_keys($versionsMap) as $vNum): ?>
                            <option value="<?= (int)$vNum ?>" <?= (int)$vNum === $selectedVer ? 'selected' : '' ?>>Versão v<?= (int)$vNum ?><?= (int)$vNum === $latestVer ? ' (Atual)' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <a id="rawOpenLink" href="<?= htmlspecialchars($initialPageUrl) ?>" target="_blank" class="text-[11px] text-slate-400 hover:text-white transition" title="Abrir página limpa em nova guia">
                        <i class="fas fa-external-link-alt"></i>
                    </a>
                </div>
            </div>
        </div>

        <!-- Centro: Seletor de Páginas (Multi-page) + Responsividade -->
        <div class="flex items-center gap-2 flex-wrap">
            <?php if (count($pages) > 1): ?>
            <div class="flex items-center bg-slate-800/90 p-1 rounded-xl border border-slate-700/80 gap-1" id="pageTabsBar">
                <?php foreach ($pages as $idx => $pg): ?>
                <button type="button"
                        data-page-file="<?= htmlspecialchars($pg['file']) ?>"
                        data-page-url="<?= htmlspecialchars($pg['url']) ?>"
                        onclick="loadPageInFrame(this)"
                        class="page-tab-btn px-2.5 py-1 rounded-lg text-xs font-semibold transition <?= $idx === 0 ? 'bg-blue-600 text-white shadow' : 'text-slate-300 hover:text-white hover:bg-slate-700/60' ?>">
                    <?= htmlspecialchars($pg['label']) ?>
                </button>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <!-- Seletor Desktop / Tablet / Mobile -->
            <div class="hidden md:flex items-center bg-slate-800/90 p-1 rounded-xl border border-slate-700/80 gap-1">
                <button type="button" onclick="setViewport('100%', this)" class="vp-btn px-2.5 py-1 rounded-lg text-xs bg-slate-700 text-white" title="Desktop">
                    <i class="fas fa-desktop"></i>
                </button>
                <button type="button" onclick="setViewport('768px', this)" class="vp-btn px-2.5 py-1 rounded-lg text-xs text-slate-400 hover:text-white" title="Tablet">
                    <i class="fas fa-tablet-screen-button"></i>
                </button>
                <button type="button" onclick="setViewport('390px', this)" class="vp-btn px-2.5 py-1 rounded-lg text-xs text-slate-400 hover:text-white" title="Celular">
                    <i class="fas fa-mobile-screen"></i>
                </button>
            </div>
        </div>

        <!-- Direita: Ações (Admin vs Cliente) -->
        <div class="flex items-center gap-2">
            <?php if ($isStaff): ?>
                <button type="button" onclick="openAiRevisionModal()" class="px-3.5 py-2 rounded-xl bg-purple-600 hover:bg-purple-500 text-white text-xs font-bold shadow transition flex items-center gap-1.5">
                    <i class="fas fa-wand-magic-sparkles"></i>
                    <span>Ajustar com IA (v<?= $latestVer + 1 ?>)</span>
                </button>
                <button type="button" onclick="openSendToClientModal()" class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-bold shadow transition flex items-center gap-1.5">
                    <i class="fab fa-whatsapp"></i>
                    <span class="hidden sm:inline">Enviar p/ Cliente Aprovar</span>
                </button>
            <?php endif; ?>

            <?php if (($deliverable['status'] ?? '') !== 'approved'): ?>
                <button type="button" onclick="openClientChangesModal()" class="px-3 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 border border-slate-700 text-slate-200 text-xs font-semibold transition flex items-center gap-1.5">
                    <i class="fas fa-pen"></i>
                    <span>Pedir Ajustes</span>
                </button>
                <button type="button" onclick="openClientApproveModal()" class="px-4 py-2 rounded-xl bg-gradient-to-r from-emerald-500 to-teal-500 hover:from-emerald-400 hover:to-teal-400 text-white text-xs font-extrabold shadow-lg shadow-emerald-600/25 transition flex items-center gap-1.5">
                    <i class="fas fa-check-circle"></i>
                    <span>Aprovar Site</span>
                </button>
            <?php else: ?>
                <span class="px-3 py-1.5 rounded-xl bg-emerald-500/20 border border-emerald-500/40 text-emerald-300 text-xs font-bold">
                    <i class="fas fa-check-double mr-1"></i>Aprovado por <?= htmlspecialchars($deliverable['approved_by_name'] ?: 'Cliente') ?>
                </span>
            <?php endif; ?>
        </div>
    </header>

    <?php if ($isStaff && $deliverable['status'] === 'changes_requested' && $latestClientFeedback !== ''): ?>
    <!-- Alerta de Ajuste Solicitado pelo Cliente com Botão 1-Clique -->
    <div class="bg-amber-500/15 border-b border-amber-500/30 px-5 py-2.5 flex flex-wrap items-center justify-between gap-3 text-amber-100 text-xs shrink-0">
        <div class="flex items-center gap-2 min-w-0">
            <i class="fas fa-comment-exclamation text-amber-400 text-sm shrink-0"></i>
            <span class="truncate"><strong>Pedido do Cliente:</strong> "<?= htmlspecialchars($latestClientFeedback) ?>"</span>
        </div>
        <button type="button" onclick="openAiRevisionModal(<?= json_encode($latestClientFeedback) ?>)" class="px-3 py-1 rounded-lg bg-amber-500 hover:bg-amber-400 text-slate-950 font-extrabold text-xs shrink-0 transition">
            <i class="fas fa-bolt mr-1"></i>Aplicar Pedido do Cliente com IA
        </button>
    </div>
    <?php endif; ?>

    <!-- ÁREA DO IFRAME AO VIVO -->
    <main class="flex-1 bg-slate-950 flex items-center justify-center overflow-hidden p-0 md:p-2">
        <div id="iframeContainer" class="w-full h-full bg-white transition-all duration-300 shadow-2xl overflow-hidden md:rounded-xl border border-slate-800">
            <iframe id="previewIframe" src="<?= htmlspecialchars($initialPageUrl) ?>?t=<?= time() ?>" class="w-full h-full border-0 bg-white"></iframe>
        </div>
    </main>

    <!-- MODAL ADMIN: PEDIR AJUSTES PARA A IA (GERAR NOVA VERSÃO) -->
    <?php if ($isStaff): ?>
    <div id="aiReviseModal" class="hidden fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-4 select-text">
        <div class="bg-white rounded-2xl max-w-xl w-full p-6 space-y-4 shadow-2xl">
            <div class="flex items-center justify-between">
                <h3 class="text-base font-extrabold text-slate-900"><i class="fas fa-wand-magic-sparkles text-purple-600 mr-2"></i>Ajustar Prévia com IA (Gerar v<?= $latestVer + 1 ?>)</h3>
                <button type="button" onclick="document.getElementById('aiReviseModal').classList.add('hidden')" class="text-slate-400 hover:text-slate-600"><i class="fas fa-times"></i></button>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Onde aplicar o ajuste?</label>
                <select id="reviseTargetPage" class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm">
                    <option value="all">Em todas as páginas do site</option>
                    <?php foreach ($pages as $pg): ?>
                        <option value="<?= htmlspecialchars($pg['file']) ?>">Apenas em: <?= htmlspecialchars($pg['label']) ?> (<?= htmlspecialchars($pg['file']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Descreva o que deseja alterar</label>
                <textarea id="reviseFeedbackInput" rows="4" class="w-full px-3.5 py-2.5 border border-slate-300 rounded-xl text-sm focus:ring-2 focus:ring-purple-500 outline-none" placeholder="Ex: Deixe o topo com fundo escuro azul marinho, aumente o destaque para o serviço de Gestão de Tráfego e troque o texto do botão principal para 'Solicitar Diagnóstico'..."></textarea>
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="document.getElementById('aiReviseModal').classList.add('hidden')" class="px-4 py-2 rounded-xl text-sm text-slate-600 hover:bg-slate-100">Cancelar</button>
                <button type="button" id="btnRunAiRevision" onclick="submitAiRevision()" class="px-5 py-2.5 rounded-xl bg-purple-600 hover:bg-purple-700 text-white text-sm font-bold shadow flex items-center gap-2">
                    <i class="fas fa-bolt"></i><span>Gerar Versão v<?= $latestVer + 1 ?></span>
                </button>
            </div>
        </div>
    </div>

    <!-- MODAL ADMIN: ENVIAR PRÉVIA PARA O CLIENTE APROVAR -->
    <div id="sendClientModal" class="hidden fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-4 select-text">
        <div class="bg-white rounded-2xl max-w-lg w-full p-6 space-y-4 shadow-2xl">
            <div class="flex items-center justify-between">
                <h3 class="text-base font-extrabold text-slate-900"><i class="fas fa-paper-plane text-emerald-600 mr-2"></i>Enviar Prévia para o Cliente Aprovar</h3>
                <button type="button" onclick="document.getElementById('sendClientModal').classList.add('hidden')" class="text-slate-400 hover:text-slate-600"><i class="fas fa-times"></i></button>
            </div>
            <p class="text-xs text-slate-600">Compartilhe este link com o cliente (ele também passará a ver o card de aprovação dentro do Portal do Cliente):</p>
            <div class="bg-slate-50 border border-slate-200 rounded-xl p-3 flex items-center justify-between gap-2">
                <code class="text-xs text-blue-600 break-all" id="publicStudioLinkText"></code>
                <button type="button" onclick="navigator.clipboard.writeText(document.getElementById('publicStudioLinkText').textContent).then(() => alert('Link copiado!'))" class="px-3 py-1.5 bg-blue-600 text-white rounded-lg text-xs font-bold shrink-0">Copiar</button>
            </div>
            <div class="flex flex-wrap gap-4 pt-1">
                <label class="inline-flex items-center gap-2 text-sm text-slate-700 cursor-pointer">
                    <input type="checkbox" id="chkSendPreviewWa" checked class="rounded text-emerald-600">
                    <span><i class="fab fa-whatsapp text-emerald-600 mr-1"></i>Disparar no WhatsApp</span>
                </label>
                <label class="inline-flex items-center gap-2 text-sm text-slate-700 cursor-pointer">
                    <input type="checkbox" id="chkSendPreviewEmail" checked class="rounded text-blue-600">
                    <span><i class="fas fa-envelope text-blue-600 mr-1"></i>Enviar por E-mail</span>
                </label>
            </div>
            <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" onclick="document.getElementById('sendClientModal').classList.add('hidden')" class="px-4 py-2 rounded-xl text-sm text-slate-600 hover:bg-slate-100">Fechar</button>
                <button type="button" id="btnDispatchPreviewClient" onclick="dispatchPreviewToClient()" class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-bold shadow">
                    Liberar & Disparar Link
                </button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- MODAL CLIENTE: APROVAR PRÉVIA -->
    <div id="clientApproveModal" class="hidden fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-4 select-text">
        <div class="bg-white rounded-2xl max-w-md w-full p-6 space-y-4 shadow-2xl">
            <div class="w-12 h-12 rounded-2xl bg-emerald-100 text-emerald-600 flex items-center justify-center text-2xl mx-auto">
                <i class="fas fa-check-circle"></i>
            </div>
            <div class="text-center">
                <h3 class="text-lg font-extrabold text-slate-900">Aprovar Prévia do Site (v<?= $selectedVer ?>)</h3>
                <p class="text-xs text-slate-500 mt-1">Ao confirmar, nossa equipe iniciará a etapa final de publicação oficial do seu projeto!</p>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 mb-1">Seu Nome</label>
                <input type="text" id="approveAuthorName" value="<?= htmlspecialchars($deliverable['client_name'] ?? '') ?>" class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm">
            </div>
            <div class="flex gap-2 pt-2">
                <button type="button" onclick="document.getElementById('clientApproveModal').classList.add('hidden')" class="flex-1 py-2.5 rounded-xl bg-slate-100 text-slate-700 text-sm font-semibold">Voltar</button>
                <button type="button" onclick="submitClientDecision('approve')" class="flex-1 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-extrabold shadow">Confirmar Aprovação</button>
            </div>
        </div>
    </div>

    <!-- MODAL CLIENTE: SOLICITAR AJUSTES -->
    <div id="clientChangesModal" class="hidden fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-4 select-text">
        <div class="bg-white rounded-2xl max-w-lg w-full p-6 space-y-4 shadow-2xl">
            <div class="flex items-center justify-between">
                <h3 class="text-base font-extrabold text-slate-900"><i class="fas fa-pen text-blue-600 mr-2"></i>Solicitar Ajustes na Prévia</h3>
                <button type="button" onclick="document.getElementById('clientChangesModal').classList.add('hidden')" class="text-slate-400 hover:text-slate-600"><i class="fas fa-times"></i></button>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 mb-1">Seu Nome</label>
                <input type="text" id="changesAuthorName" value="<?= htmlspecialchars($deliverable['client_name'] ?? '') ?>" class="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm">
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 mb-1">O que você gostaria de alterar ou ajustar?</label>
                <textarea id="changesFeedbackText" rows="4" class="w-full px-3.5 py-2.5 border border-slate-300 rounded-xl text-sm focus:ring-2 focus:ring-blue-500 outline-none" placeholder="Conte com detalhes o que gostaria de mudar em textos, cores, seções ou informações..."></textarea>
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="document.getElementById('clientChangesModal').classList.add('hidden')" class="px-4 py-2 rounded-xl text-sm text-slate-600 hover:bg-slate-100">Cancelar</button>
                <button type="button" onclick="submitClientDecision('request_changes')" class="px-5 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-sm font-bold shadow">Enviar Pedido de Ajuste</button>
            </div>
        </div>
    </div>

    <script>
        const DELIVERABLE_ID = <?= (int)$deliverable['id'] ?>;
        const PUBLIC_TOKEN   = <?= json_encode($token) ?>;

        function loadPageInFrame(btn) {
            const url = btn.dataset.pageUrl;
            const iframe = document.getElementById('previewIframe');
            const rawLink = document.getElementById('rawOpenLink');
            if (iframe && url) {
                iframe.src = url + '?t=' + Date.now();
                if (rawLink) rawLink.href = url;
            }
            document.querySelectorAll('.page-tab-btn').forEach(b => {
                b.className = 'page-tab-btn px-2.5 py-1 rounded-lg text-xs font-semibold transition text-slate-300 hover:text-white hover:bg-slate-700/60';
            });
            btn.className = 'page-tab-btn px-2.5 py-1 rounded-lg text-xs font-semibold transition bg-blue-600 text-white shadow';
        }

        function setViewport(width, btn) {
            const box = document.getElementById('iframeContainer');
            if (box) {
                box.style.width = width;
                box.style.maxWidth = '100%';
            }
            document.querySelectorAll('.vp-btn').forEach(b => {
                b.className = 'vp-btn px-2.5 py-1 rounded-lg text-xs text-slate-400 hover:text-white';
            });
            if (btn) btn.className = 'vp-btn px-2.5 py-1 rounded-lg text-xs bg-slate-700 text-white';
        }

        function switchVersion(v) {
            const url = new URL(window.location.href);
            url.searchParams.set('v', v);
            window.location.href = url.toString();
        }

        function openAiRevisionModal(prefill = '') {
            const inp = document.getElementById('reviseFeedbackInput');
            if (inp && prefill) inp.value = prefill;
            document.getElementById('aiReviseModal')?.classList.remove('hidden');
        }

        function openSendToClientModal() {
            const cleanUrl = window.location.origin + window.location.pathname + '?token=' + encodeURIComponent(PUBLIC_TOKEN);
            const el = document.getElementById('publicStudioLinkText');
            if (el) el.textContent = cleanUrl;
            document.getElementById('sendClientModal')?.classList.remove('hidden');
        }

        function openClientApproveModal() {
            document.getElementById('clientApproveModal')?.classList.remove('hidden');
        }

        function openClientChangesModal() {
            document.getElementById('clientChangesModal')?.classList.remove('hidden');
        }

        async function submitAiRevision() {
            const feedback = document.getElementById('reviseFeedbackInput')?.value?.trim() || '';
            const targetPage = document.getElementById('reviseTargetPage')?.value || 'all';
            if (!feedback) {
                alert('Descreva o ajuste que a IA deve aplicar.');
                return;
            }
            const btn = document.getElementById('btnRunAiRevision');
            const orig = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i> Reescrevendo código (leva ~20-40s)...';
            }
            try {
                const res = await fetch('api_web_factory.php?action=revise', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        deliverable_id: DELIVERABLE_ID,
                        target_page: targetPage,
                        feedback_text: feedback
                    })
                });
                const data = await res.json();
                if (!data || !data.success) throw new Error(data?.message || 'Falha ao gerar revisão');
                const nextUrl = new URL(window.location.href);
                nextUrl.searchParams.set('v', data.version);
                window.location.href = nextUrl.toString();
            } catch (err) {
                alert('Erro: ' + err.message);
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = orig;
                }
            }
        }

        async function dispatchPreviewToClient() {
            const btn = document.getElementById('btnDispatchPreviewClient');
            const orig = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Enviando...';
            }
            try {
                const res = await fetch('api_web_factory.php?action=send_to_client', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        deliverable_id: DELIVERABLE_ID,
                        send_whatsapp: Boolean(document.getElementById('chkSendPreviewWa')?.checked),
                        send_email: Boolean(document.getElementById('chkSendPreviewEmail')?.checked)
                    })
                });
                const data = await res.json();
                if (!data || !data.success) throw new Error(data?.message || 'Erro ao enviar');
                alert('Prévia liberada para o cliente!' + (data.whatsapp_sent ? ' Enviada no WhatsApp.' : '') + (data.email_sent ? ' Enviada por E-mail.' : ''));
                window.location.reload();
            } catch (err) {
                alert('Erro: ' + err.message);
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = orig;
                }
            }
        }

        async function submitClientDecision(actionType) {
            const fd = new FormData();
            fd.append('client_action', actionType);
            if (actionType === 'approve') {
                fd.append('author_name', document.getElementById('approveAuthorName')?.value || '');
            } else {
                const txt = document.getElementById('changesFeedbackText')?.value?.trim() || '';
                if (!txt) {
                    alert('Descreva quais ajustes você gostaria.');
                    return;
                }
                fd.append('author_name', document.getElementById('changesAuthorName')?.value || '');
                fd.append('feedback_text', txt);
            }

            try {
                const res = await fetch(window.location.href, { method: 'POST', body: fd });
                const data = await res.json();
                if (!data || !data.success) throw new Error(data?.message || 'Falha ao registrar');
                alert(data.message);
                window.location.reload();
            } catch (err) {
                alert('Erro: ' + err.message);
            }
        }
    </script>
</body>
</html>

