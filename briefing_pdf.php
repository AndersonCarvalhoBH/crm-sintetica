<?php
/**
 * briefing_pdf.php — Exportação Profissional em PDF (A4) da Entrevista de Briefing
 * Funciona tanto para os novos Briefings Conversacionais IA quanto para briefings legados.
 */
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Agency360Schema.php';

$id = (int)($_GET['id'] ?? 0);
$autoDownload = !empty($_GET['download']);

if ($id <= 0) {
    die('ID do briefing inválido.');
}

$pdo = Database::getInstance()->getConnection();
Agency360Schema::ensure($pdo);

$stmt = $pdo->prepare("
    SELECT b.*,
           t.title as tpl_db_title,
           u.name as created_by_name,
           p.name as project_name,
           p.project_type,
           p.domain,
           p.client_id,
           c.name as client_name,
           c.email as client_email,
           c.phone as client_phone,
           c.mobile_phone as client_mobile
    FROM briefings b
    LEFT JOIN briefing_templates t ON t.id = b.template_id
    LEFT JOIN users u ON u.id = b.created_by_user_id
    LEFT JOIN projects p ON p.id = b.project_id
    LEFT JOIN clients c ON c.id = p.client_id
    WHERE b.id = ?
    LIMIT 1
");
$stmt->execute([$id]);
$briefing = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$briefing) {
    die('Briefing não encontrado.');
}

// Verificar permissão caso o usuário logado seja cliente
$userRole = $_SESSION['role'] ?? 'client';
$userId = (int)$_SESSION['user_id'];
if ($userRole === 'client') {
    $clientIds = [];
    if (!empty($_SESSION['client_id'])) $clientIds[] = (int)$_SESSION['client_id'];
    if (empty($clientIds)) {
        try {
            $stCu = $pdo->prepare("SELECT client_id FROM client_users WHERE id = ?");
            $stCu->execute([$userId]);
            $cid = (int)$stCu->fetchColumn();
            if ($cid > 0) $clientIds[] = $cid;
        } catch (Throwable $e) {}
    }
    if (empty($clientIds)) {
        try {
            $stC = $pdo->prepare("SELECT id FROM clients WHERE user_id = ?");
            $stC->execute([$userId]);
            $cid = (int)$stC->fetchColumn();
            if ($cid > 0) $clientIds[] = $cid;
        } catch (Throwable $e) {}
    }
    if (!in_array((int)$briefing['client_id'], $clientIds, true)) {
        http_response_code(403);
        die('Acesso negado.');
    }
}

$snap = !empty($briefing['template_snapshot']) ? (json_decode($briefing['template_snapshot'], true) ?: []) : [];
$title = $snap['template_name'] ?? ($briefing['tpl_db_title'] ?? 'Briefing do Projeto');
$summary = !empty($briefing['summary_json']) ? (json_decode($briefing['summary_json'], true) ?: []) : [];
$answers = !empty($briefing['answers_json']) ? (json_decode($briefing['answers_json'], true) ?: []) : [];
$conversation = !empty($briefing['conversation_json']) ? (json_decode($briefing['conversation_json'], true) ?: []) : [];
$attachments = !empty($briefing['attachments_json']) ? (json_decode($briefing['attachments_json'], true) ?: []) : [];

if (empty($answers)) {
    try {
        $stAns = $pdo->prepare("SELECT field_key, value FROM briefing_answers WHERE briefing_id = ?");
        $stAns->execute([$id]);
        foreach ($stAns->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $dec = json_decode($r['value'], true);
            $answers[$r['field_key']] = (json_last_error() === JSON_ERROR_NONE) ? $dec : $r['value'];
        }
    } catch (Throwable $e) {}
}

$labelMap = [];
foreach (($snap['fields'] ?? []) as $f) {
    if (!empty($f['field_key'])) {
        $labelMap[$f['field_key']] = $f['label'] ?? $f['field_key'];
    }
}

$statusLabels = [
    'draft'     => 'Rascunho',
    'sent'      => 'Em andamento (' . (int)($briefing['progress_percent'] ?? 0) . '%)',
    'completed' => 'Concluído',
    'approved'  => 'Aprovado'
];
$statusText = $statusLabels[$briefing['status'] ?? 'sent'] ?? ($briefing['status'] ?? '');

function fmtMdSafe(string $text): string {
    $safe = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $safe = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $safe);
    return nl2br($safe);
}

$safeFileSlug = preg_replace('/[^a-zA-Z0-9_-]/', '_', ($briefing['project_name'] ?? 'Projeto') . '_Briefing_' . $id);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?> — <?= htmlspecialchars($briefing['project_name'] ?? '') ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; background: #e2e8f0; }
        .pdf-block { page-break-inside: avoid; break-inside: avoid; }
        @media print {
            body { background: #ffffff !important; }
            .no-print { display: none !important; }
            #pdfDocument { box-shadow: none !important; margin: 0 !important; max-width: 100% !important; border-radius: 0 !important; }
        }
    </style>
</head>
<body class="py-6 px-4">

    <!-- Barra Superior de Ações (Não sai no PDF) -->
    <div class="no-print max-w-4xl mx-auto mb-5 bg-slate-900 text-white rounded-2xl px-5 py-3.5 flex flex-wrap items-center justify-between gap-3 shadow-xl">
        <div class="flex items-center gap-3">
            <i class="fas fa-file-pdf text-rose-400 text-xl"></i>
            <div>
                <p class="text-sm font-bold"><?= htmlspecialchars($title) ?></p>
                <p class="text-xs text-slate-400" id="pdfStatusHint"><?= $autoDownload ? 'Gerando seu arquivo PDF automaticamente...' : 'Pronto para baixar ou imprimir em A4' ?></p>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <button type="button" id="btnDownloadPdf" onclick="downloadPdfFile()" class="px-4 py-2 bg-rose-600 hover:bg-rose-500 text-white rounded-xl text-xs font-bold transition flex items-center gap-1.5 shadow">
                <i class="fas fa-download"></i> Baixar PDF
            </button>
            <button type="button" onclick="window.print()" class="px-4 py-2 bg-white/10 hover:bg-white/20 text-white rounded-xl text-xs font-semibold transition flex items-center gap-1.5">
                <i class="fas fa-print"></i> Imprimir
            </button>
            <button type="button" onclick="window.close()" class="px-3 py-2 bg-white/5 hover:bg-white/15 text-slate-300 rounded-xl text-xs transition">
                Fechar
            </button>
        </div>
    </div>

    <!-- Folha A4 do Documento -->
    <div id="pdfDocument" class="max-w-4xl mx-auto bg-white rounded-2xl shadow-2xl overflow-hidden border border-slate-200">
        <!-- Cabeçalho Institucional 3 Pixel -->
        <div class="bg-gradient-to-r from-slate-900 via-blue-950 to-indigo-950 text-white px-8 py-7 flex items-start justify-between gap-6">
            <div>
                <p class="text-[11px] font-extrabold uppercase tracking-widest text-blue-300 mb-1">3 Pixel Design • Documento Estratégico de Briefing</p>
                <h1 class="text-2xl font-extrabold leading-tight"><?= htmlspecialchars($title) ?></h1>
                <p class="text-sm text-blue-200 mt-1">Projeto: <strong><?= htmlspecialchars($briefing['project_name'] ?? '-') ?></strong></p>
            </div>
            <div class="text-right shrink-0">
                <span class="inline-block px-3 py-1 rounded-full bg-white/15 text-xs font-bold text-white mb-2">
                    <?= htmlspecialchars($statusText) ?>
                </span>
                <p class="text-xs text-slate-300">Data: <?= date('d/m/Y H:i', strtotime($briefing['created_at'])) ?></p>
                <?php if (!empty($briefing['completed_at'])): ?>
                <p class="text-xs text-emerald-300">Concluído: <?= date('d/m/Y H:i', strtotime($briefing['completed_at'])) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="p-8 space-y-7">
            <!-- Ficha Resumo do Cliente & Projeto -->
            <div class="pdf-block grid grid-cols-2 sm:grid-cols-4 gap-4 bg-slate-50 border border-slate-200 rounded-xl p-4 text-xs">
                <div>
                    <span class="block font-bold text-slate-400 uppercase">Cliente</span>
                    <strong class="text-slate-900 text-sm"><?= htmlspecialchars($briefing['client_name'] ?? '-') ?></strong>
                </div>
                <div>
                    <span class="block font-bold text-slate-400 uppercase">Projeto</span>
                    <strong class="text-slate-900 text-sm"><?= htmlspecialchars($briefing['project_name'] ?? '-') ?></strong>
                </div>
                <div>
                    <span class="block font-bold text-slate-400 uppercase">Tipo / Objetivo</span>
                    <strong class="text-slate-900 text-sm"><?= htmlspecialchars($briefing['interview_goal'] ?: ($briefing['project_type'] ?? 'WEBSITE')) ?></strong>
                </div>
                <div>
                    <span class="block font-bold text-slate-400 uppercase">Domínio</span>
                    <strong class="text-slate-900 text-sm break-all"><?= htmlspecialchars($briefing['domain'] ?: 'Não informado') ?></strong>
                </div>
            </div>

            <?php if (!empty($summary['executive_summary'])): ?>
            <!-- Visão Executiva -->
            <div class="pdf-block bg-blue-50/70 border border-blue-200 rounded-xl p-5">
                <h2 class="text-xs font-extrabold uppercase tracking-wider text-blue-800 mb-2">Visão Geral Executiva (IA)</h2>
                <p class="text-sm text-slate-800 leading-relaxed"><?= fmtMdSafe((string)$summary['executive_summary']) ?></p>
            </div>
            <?php endif; ?>

            <!-- Tópicos Estratégicos Extraídos -->
            <?php if (!empty($answers)): ?>
            <div class="space-y-3">
                <h2 class="text-xs font-extrabold uppercase tracking-wider text-slate-500 border-b border-slate-200 pb-2">
                    Diretrizes & Respostas Estruturadas do Projeto
                </h2>
                <?php foreach ($answers as $key => $val):
                    $displayVal = is_array($val) ? implode(', ', $val) : (string)$val;
                    if (trim($displayVal) === '') continue;
                    $label = $labelMap[$key] ?? $key;
                ?>
                <div class="pdf-block bg-white border border-slate-200 rounded-xl p-4">
                    <p class="text-xs font-extrabold uppercase tracking-wider text-indigo-700 mb-1"><?= htmlspecialchars((string)$label) ?></p>
                    <div class="text-sm text-slate-900 leading-relaxed"><?= fmtMdSafe($displayVal) ?></div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <!-- Anexos Enviados -->
            <?php if (!empty($attachments)): ?>
            <div class="pdf-block space-y-2">
                <h2 class="text-xs font-extrabold uppercase tracking-wider text-slate-500 border-b border-slate-200 pb-2">
                    Arquivos & Referências Enviados pelo Cliente (<?= count($attachments) ?>)
                </h2>
                <ul class="space-y-1 text-xs text-slate-700">
                    <?php foreach ($attachments as $att): ?>
                    <li>• <strong><?= htmlspecialchars($att['name'] ?? 'Arquivo') ?></strong> — <span class="text-blue-600"><?= htmlspecialchars($att['url'] ?? '') ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <!-- Registro Integral da Entrevista Conversacional -->
            <?php if (!empty($conversation)): ?>
            <div class="space-y-3">
                <h2 class="text-xs font-extrabold uppercase tracking-wider text-slate-500 border-b border-slate-200 pb-2">
                    Transcrição Integral da Entrevista (<?= count($conversation) ?> mensagens)
                </h2>
                <div class="space-y-2.5">
                    <?php foreach ($conversation as $msg):
                        $isAgent = ($msg['role'] ?? '') === 'assistant';
                    ?>
                    <div class="pdf-block rounded-xl p-3.5 text-xs leading-relaxed <?= $isAgent ? 'bg-slate-50 border border-slate-200 text-slate-800' : 'bg-blue-50/50 border border-blue-200 text-slate-900' ?>">
                        <p class="font-extrabold uppercase tracking-wider text-[10px] mb-1 <?= $isAgent ? 'text-purple-700' : 'text-blue-700' ?>">
                            <?= $isAgent ? 'Consultor IA 3 Pixel' : 'Cliente (' . htmlspecialchars($briefing['client_name'] ?? '') . ')' ?>
                        </p>
                        <?php if (!empty($msg['transcript'])): ?>
                            <p class="italic text-slate-700 mb-1">[Áudio transcrito]: "<?= fmtMdSafe((string)$msg['transcript']) ?>"</p>
                        <?php endif; ?>
                        <?php if (!empty($msg['text'])): ?>
                            <div><?= fmtMdSafe((string)$msg['text']) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="pt-4 border-t border-slate-200 flex items-center justify-between text-[11px] text-slate-400">
                <span>Gerado pelo Painel CRM • 3 Pixel Design</span>
                <span>Briefing #<?= (int)$briefing['id'] ?> • <?= date('d/m/Y H:i') ?></span>
            </div>
        </div>
    </div>

    <script>
        async function downloadPdfFile() {
            const btn = document.getElementById('btnDownloadPdf');
            const hint = document.getElementById('pdfStatusHint');
            const el = document.getElementById('pdfDocument');
            if (!el || typeof html2pdf === 'undefined') {
                window.print();
                return;
            }
            const orig = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Gerando PDF...';
            }
            try {
                const opt = {
                    margin: [8, 8, 8, 8],
                    filename: <?= json_encode($safeFileSlug . '.pdf') ?>,
                    image: { type: 'jpeg', quality: 0.98 },
                    html2canvas: { scale: 2, useCORS: true },
                    jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' },
                    pagebreak: { mode: ['avoid-all', 'css', 'legacy'] }
                };
                await html2pdf().set(opt).from(el).save();
                if (hint) hint.textContent = 'PDF baixado com sucesso!';
            } catch (e) {
                console.error(e);
                window.print();
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = orig;
                }
            }
        }

        <?php if ($autoDownload): ?>
        window.addEventListener('load', () => {
            setTimeout(downloadPdfFile, 450);
        });
        <?php endif; ?>
    </script>
</body>
</html>

