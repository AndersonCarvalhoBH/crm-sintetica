<?php
header('Content-Type: text/html; charset=utf-8');
ini_set('default_charset', 'UTF-8');
/**
 * Página Pública de Pagamento - Cobranças Avulsas
 * URL: https://painel.3pixeldesign.com.br/pagar.php?id=CHARGE_ID
 */

require_once __DIR__ . '/config/database.php';

// Obter ID da cobrança
$chargeId = $_GET['id'] ?? '';

if (empty($chargeId)) {
    http_response_code(404);
    die('Cobrança não encontrada.');
}

try {
    $pdo = Database::getInstance()->getConnection();
    
    // Buscar cobrança
    $stmt = $pdo->prepare("SELECT * FROM charges_view WHERE id = ?");
    $stmt->execute([$chargeId]);
    $charge = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$charge) {
        http_response_code(404);
        die('Cobrança não encontrada.');
    }
    
    // Buscar itens
    $stmt = $pdo->prepare("SELECT * FROM charge_items WHERE charge_id = ? ORDER BY sort_order, id");
    $stmt->execute([$chargeId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Buscar Nota Fiscal (NFS-e) vinculada à cobrança (se houver)
    $nfseRow = null;
    try {
        $payIdRef = $charge['asaas_payment_id'] ?? '';
        if ($payIdRef !== '' || !empty($charge['project_id'])) {
            $stmtNfe = $pdo->prepare("
                SELECT invoice_number, file_path, xml_url, status, issue_date
                FROM project_invoices
                WHERE (asaas_payment_id = ? AND asaas_payment_id != '')
                   OR (project_id = ? AND project_id > 0 AND notes LIKE ?)
                ORDER BY id DESC LIMIT 1
            ");
            $stmtNfe->execute([
                $payIdRef,
                (int)($charge['project_id'] ?? 0),
                '%' . ($payIdRef ?: 'NOMATCH') . '%'
            ]);
            $nfseRow = $stmtNfe->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    } catch (Throwable $e) {}
    
    // Carregar configurações da empresa (resiliente com setting_key/setting_value)
    $appSettings = [];
    try {
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM app_settings");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $appSettings[$row['setting_key']] = $row['setting_value'];
        }
    } catch (Throwable $e) {
        try {
            $stmt = $pdo->query("SELECT `key`, `value` FROM app_settings");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $appSettings[$row['key']] = $row['value'];
            }
        } catch (Throwable $e2) {}
    }
    
    $companyLogo = $appSettings['company_logo'] ?? '';
    $companyName = $appSettings['company_name'] ?? '3 Pixel Design';
    $companyCnpj = $appSettings['company_cnpj'] ?? '';
    $companyPhone = $appSettings['company_phone'] ?? '';
    $companyEmail = $appSettings['company_email'] ?? 'contato@3pixeldesign.com.br';
    $companyWebsite = $appSettings['company_website'] ?? '';
    
} catch (Exception $e) {
    die('Erro ao carregar cobrança: ' . htmlspecialchars($e->getMessage()));
}

$isPaid = ($charge['status'] === 'paid');

// Tratar URL e descrição
$rawDesc = $charge['description'] ?? '';
$detectedUrl = null;
if (preg_match('/https?:\/\/[^\s]+/i', $rawDesc, $matches)) {
    $detectedUrl = $matches[0];
    $cleanDesc = trim(str_replace($detectedUrl, '', $rawDesc));
    $cleanDesc = trim($cleanDesc, " -:\t\n\r\0\x0B");
} else {
    $cleanDesc = $rawDesc;
}
if (empty($cleanDesc)) {
    $cleanDesc = 'Serviço prestado / Faturamento avulso';
}

// Datas e status de vencimento
$dueDateObj = !empty($charge['due_date']) ? new DateTime($charge['due_date']) : null;
$todayObj = new DateTime('today');
$isOverdue = false;
$dueText = '';
$badgeClass = '';

if ($dueDateObj) {
    if ($charge['status'] === 'overdue' || ($dueDateObj < $todayObj && !$isPaid)) {
        $isOverdue = true;
        $dueText = 'Cobrança Vencida';
        $badgeClass = 'bg-rose-50 text-rose-700 border-rose-200';
    } else {
        $diffDays = (int)$todayObj->diff($dueDateObj)->format('%r%a');
        if ($diffDays === 0) {
            $dueText = 'Vence hoje';
            $badgeClass = 'bg-amber-50 text-amber-700 border-amber-200';
        } elseif ($diffDays === 1) {
            $dueText = 'Vence amanhã';
            $badgeClass = 'bg-amber-50 text-amber-700 border-amber-200';
        } elseif ($diffDays > 1 && $diffDays <= 5) {
            $dueText = "Vence em {$diffDays} dias";
            $badgeClass = 'bg-amber-50 text-amber-700 border-amber-200';
        } else {
            $dueText = 'Aguardando Pagamento';
            $badgeClass = 'bg-blue-50 text-blue-700 border-blue-200';
        }
    }
}

// ==========================================
// CONFIGURAÇÃO DE SEO & OPEN GRAPH (WhatsApp)
// Nome do Cliente + Projeto + Descrição
// ==========================================
$clientName = trim($charge['customer_name'] ?? '');
$projectName = trim($charge['project_name'] ?? '');

// 1. Título do Open Graph (Linha em destaque no WhatsApp)
// Ex: "Fatura #24 - META ESCOLA TECNICA • Projeto: https://www.metaescolatecnica.com.br/"
$titleParts = [];
$titleParts[] = "Fatura #" . $charge['id'];
if (!empty($clientName)) {
    $titleParts[] = $clientName;
}
if (!empty($projectName)) {
    $titleParts[] = "Projeto: " . $projectName;
}
$seoTitle = implode(' • ', $titleParts);
$pageTitle = $seoTitle . ' | ' . $companyName;

// 2. Descrição do Open Graph (Subtexto exibido no card do WhatsApp)
// Ex: "Projeto: ... | Descrição: serviço referente a proposta | Valor: R$ 450,00 | Vencimento: 10/10/2026"
$descParts = [];
if (!empty($projectName)) {
    $descParts[] = "Projeto: " . $projectName;
}
if (!empty($cleanDesc)) {
    $descParts[] = "Descrição: " . $cleanDesc;
}
$descParts[] = "Valor: R$ " . number_format($charge['total_amount'], 2, ',', '.');
if ($dueDateObj) {
    $descParts[] = "Vencimento: " . $dueDateObj->format('d/m/Y');
}
$seoDescription = implode(' • ', $descParts);

// 3. Imagem Open Graph absoluta para o WhatsApp
$pageCanonicalUrl = "https://painel.3pixeldesign.com.br/pagar.php?id=" . urlencode($chargeId);
$ogImage = '';
if (!empty($companyLogo)) {
    if (strpos($companyLogo, 'http://') === 0 || strpos($companyLogo, 'https://') === 0) {
        $ogImage = $companyLogo;
    } else {
        $ogImage = 'https://painel.3pixeldesign.com.br/' . ltrim($companyLogo, '/');
    }
} else {
    $ogImage = 'https://painel.3pixeldesign.com.br/uploads/company/logo_1769989235.png';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    
    <!-- Meta SEO Geral -->
    <meta name="description" content="<?= htmlspecialchars($seoDescription) ?>">
    <meta name="author" content="<?= htmlspecialchars($companyName) ?>">
    <link rel="canonical" href="<?= htmlspecialchars($pageCanonicalUrl) ?>">

    <!-- Open Graph / Facebook / WhatsApp Preview -->
    <meta property="og:type" content="website">
    <meta property="og:url" content="<?= htmlspecialchars($pageCanonicalUrl) ?>">
    <meta property="og:title" content="<?= htmlspecialchars($seoTitle) ?>">
    <meta property="og:description" content="<?= htmlspecialchars($seoDescription) ?>">
    <meta property="og:site_name" content="<?= htmlspecialchars($companyName) ?>">
    <?php if (!empty($ogImage)): ?>
        <meta property="og:image" content="<?= htmlspecialchars($ogImage) ?>">
        <meta property="og:image:secure_url" content="<?= htmlspecialchars($ogImage) ?>">
        <meta property="og:image:alt" content="Fatura <?= htmlspecialchars($companyName) ?>">
    <?php endif; ?>

    <!-- Twitter Card Preview -->
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="<?= htmlspecialchars($seoTitle) ?>">
    <meta name="twitter:description" content="<?= htmlspecialchars($seoDescription) ?>">
    <?php if (!empty($ogImage)): ?>
        <meta name="twitter:image" content="<?= htmlspecialchars($ogImage) ?>">
    <?php endif; ?>
    
    <!-- Google Fonts: Plus Jakarta Sans -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;600&display=swap" rel="stylesheet">
    
    <!-- Tailwind CSS CDN -->
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'sans-serif'],
                        mono: ['"JetBrains Mono"', 'monospace'],
                    },
                    colors: {
                        brand: {
                            50: '#eff6ff',
                            100: '#dbeafe',
                            500: '#3b82f6',
                            600: '#2563eb',
                            700: '#1d4ed8',
                        }
                    }
                }
            }
        }
    </script>
    
    <style>
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background: radial-gradient(1200px 500px at 50% -100px, #eef4ff 0%, #f8fafc 60%, #ffffff 100%);
            min-height: 100vh;
        }
        .card-shadow {
            box-shadow: 0 1px 3px 0 rgba(15, 23, 42, 0.04), 0 10px 30px -4px rgba(15, 23, 42, 0.06);
        }
        .summary-card {
            box-shadow: 0 20px 40px -15px rgba(37, 99, 235, 0.12), 0 1px 3px 0 rgba(15, 23, 42, 0.05);
        }
    </style>
</head>
<body class="text-slate-800 antialiased flex flex-col min-h-screen">

    <!-- Top Navigation Header -->
    <header class="bg-white/80 backdrop-blur-md border-b border-slate-200/80 sticky top-0 z-30">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 h-18 py-3.5 flex items-center justify-between">
            <div class="flex items-center gap-3">
                <?php if (!empty($companyLogo)): ?>
                    <img src="<?= htmlspecialchars($companyLogo) ?>" alt="<?= htmlspecialchars($companyName) ?>" class="h-9 w-auto max-w-[180px] object-contain">
                <?php else: ?>
                    <div class="flex items-center gap-2">
                        <div class="w-8 h-8 rounded-lg bg-blue-600 text-white flex items-center justify-center font-bold text-sm">3P</div>
                        <span class="text-lg font-bold text-slate-900"><?= htmlspecialchars($companyName) ?></span>
                    </div>
                <?php endif; ?>
            </div>
            
            <div class="flex items-center gap-2 text-xs text-slate-500 font-medium">
                <span class="hidden sm:inline-flex items-center gap-1.5 px-3 py-1 bg-slate-100/80 rounded-full border border-slate-200/60">
                    <i class="fas fa-lock text-emerald-600 text-[11px]"></i>
                    Checkout Criptografado
                </span>
                <span class="px-2.5 py-1 bg-blue-50 text-blue-700 font-semibold rounded-full border border-blue-200/60 font-mono text-[11px]">
                    #<?= str_pad($charge['id'], 5, '0', STR_PAD_LEFT) ?>
                </span>
            </div>
        </div>
    </header>

    <!-- Main Content Area -->
    <main class="flex-grow max-w-6xl w-full mx-auto px-4 sm:px-6 py-8 md:py-12">

        <?php if ($isPaid): ?>
            <!-- Tela de Pagamento Confirmado -->
            <div class="max-w-xl mx-auto bg-white rounded-3xl card-shadow border border-slate-100 p-8 sm:p-12 text-center">
                <div class="relative w-24 h-24 mx-auto mb-6">
                    <div class="absolute inset-0 bg-emerald-100 rounded-full animate-ping opacity-30"></div>
                    <div class="relative w-24 h-24 bg-gradient-to-tr from-emerald-500 to-teal-400 rounded-full flex items-center justify-center shadow-lg shadow-emerald-500/30 text-white text-4xl">
                        <i class="fas fa-check"></i>
                    </div>
                </div>
                
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold uppercase tracking-wider bg-emerald-50 text-emerald-700 border border-emerald-200 mb-3">
                    <i class="fas fa-circle-check text-xs"></i> Liquidado
                </span>
                
                <h2 class="text-3xl font-extrabold text-slate-900 mb-2">Pagamento Confirmado!</h2>
                <p class="text-slate-500 text-sm mb-8">
                    Esta cobrança foi quitada com sucesso em 
                    <strong class="text-slate-700"><?= !empty($charge['paid_at']) ? date('d/m/Y \à\s H:i', strtotime($charge['paid_at'])) : 'Data confirmada' ?></strong>.
                </p>
                
                <div class="bg-slate-50 rounded-2xl p-6 border border-slate-200/60 mb-8 text-left space-y-3">
                    <div class="flex justify-between items-center text-sm">
                        <span class="text-slate-500">Cliente</span>
                        <span class="font-semibold text-slate-900 text-right"><?= htmlspecialchars($charge['customer_name']) ?></span>
                    </div>
                    <?php if (!empty($projectName)): ?>
                        <div class="flex justify-between items-center text-sm">
                            <span class="text-slate-500">Projeto</span>
                            <span class="font-medium text-slate-700 truncate max-w-[260px] text-right"><?= htmlspecialchars($projectName) ?></span>
                        </div>
                    <?php endif; ?>
                    <div class="flex justify-between items-center text-sm">
                        <span class="text-slate-500">Descrição</span>
                        <span class="font-medium text-slate-700 truncate max-w-[260px] text-right"><?= htmlspecialchars($cleanDesc) ?></span>
                    </div>
                    <div class="border-t border-slate-200/70 pt-3 flex justify-between items-baseline">
                        <span class="text-sm font-semibold text-slate-700">Valor Liquidado</span>
                        <span class="text-2xl font-extrabold text-emerald-600 font-mono">
                            R$ <?= number_format($charge['paid_value'] ?? $charge['total_amount'], 2, ',', '.') ?>
                        </span>
                    </div>
                </div>
                
                <?php if (!empty($charge['asaas_invoice_url'])): ?>
                    <a href="<?= htmlspecialchars($charge['asaas_invoice_url']) ?>" target="_blank" 
                       class="inline-flex items-center justify-center gap-2 w-full px-6 py-4 bg-slate-900 text-white rounded-xl hover:bg-slate-800 transition font-semibold text-sm shadow-md">
                        <i class="fas fa-file-invoice text-emerald-400"></i>
                        <span>Visualizar Comprovante Oficial</span>
                        <i class="fas fa-arrow-up-right-from-square text-xs text-slate-400"></i>
                    </a>
                <?php endif; ?>

                <?php if ($nfseRow && !empty($nfseRow['file_path'])): ?>
                    <a href="<?= htmlspecialchars($nfseRow['file_path']) ?>" target="_blank" 
                       class="mt-3 inline-flex items-center justify-center gap-2 w-full px-6 py-4 bg-emerald-600 text-white rounded-xl hover:bg-emerald-700 transition font-semibold text-sm shadow-md">
                        <i class="fas fa-file-invoice-dollar"></i>
                        <span>Baixar Nota Fiscal (NFS-e<?= !empty($nfseRow['invoice_number']) ? ' nº ' . htmlspecialchars($nfseRow['invoice_number']) : '' ?>)</span>
                        <i class="fas fa-download text-xs text-emerald-200"></i>
                    </a>
                <?php endif; ?>
            </div>

        <?php else: ?>
            <!-- Página de Cobrança Aberta -->
            
            <!-- Banner de Alerta se Vencido -->
            <?php if ($isOverdue): ?>
                <div class="mb-6 p-4 bg-rose-50 border border-rose-200 rounded-2xl flex items-center gap-3 text-rose-800">
                    <div class="w-10 h-10 rounded-xl bg-rose-100 flex items-center justify-center text-rose-600 shrink-0">
                        <i class="fas fa-triangle-exclamation text-lg"></i>
                    </div>
                    <div class="text-sm">
                        <div class="font-bold">Atenção: Cobrança vencida em <?= $dueDateObj ? $dueDateObj->format('d/m/Y') : '' ?></div>
                        <div class="text-rose-600 text-xs">Você ainda pode realizar o pagamento normalmente através dos canais digitais abaixo.</div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">
                
                <!-- Coluna Principal (8 cols) -->
                <div class="lg:col-span-7 xl:col-span-8 space-y-6">
                    
                    <!-- Card 1: Identificação da Cobrança -->
                    <div class="bg-white rounded-3xl card-shadow border border-slate-100 p-6 sm:p-8">
                        <div class="flex flex-wrap items-center justify-between gap-3 pb-6 border-b border-slate-100">
                            <div>
                                <span class="text-xs font-bold uppercase tracking-wider text-slate-400">Fatura de Serviço</span>
                                <h1 class="text-2xl font-extrabold text-slate-900 mt-0.5">
                                    Cobrança #<?= str_pad($charge['id'], 5, '0', STR_PAD_LEFT) ?>
                                </h1>
                            </div>
                            <span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-semibold border <?= $badgeClass ?>">
                                <span class="w-2 h-2 rounded-full <?= $isOverdue ? 'bg-rose-500' : 'bg-blue-500 animate-pulse' ?>"></span>
                                <?= htmlspecialchars($dueText) ?>
                            </span>
                        </div>
                        
                        <!-- Metadados da Fatura -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-5 py-6">
                            <div class="space-y-1">
                                <span class="text-xs font-medium text-slate-400 uppercase tracking-wide">Faturado Para (Cliente)</span>
                                <div class="text-base font-bold text-slate-900 leading-snug">
                                    <?= htmlspecialchars($charge['customer_name']) ?>
                                </div>
                                <?php if (!empty($charge['customer_document'])): ?>
                                    <div class="text-xs font-mono text-slate-500">
                                        CPF/CNPJ: <?= htmlspecialchars($charge['customer_document']) ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            
                            <div class="space-y-1">
                                <span class="text-xs font-medium text-slate-400 uppercase tracking-wide">Data de Vencimento</span>
                                <div class="text-base font-bold text-slate-900 flex items-center gap-2">
                                    <i class="far fa-calendar-alt text-blue-600"></i>
                                    <span><?= $dueDateObj ? $dueDateObj->format('d/m/Y') : 'À vista' ?></span>
                                </div>
                                <div class="text-xs text-slate-500">
                                    Emitido por <?= htmlspecialchars($companyName) ?>
                                </div>
                            </div>

                            <?php if (!empty($projectName)): ?>
                                <div class="sm:col-span-2 pt-3 border-t border-slate-100 flex flex-wrap items-center gap-2 text-xs">
                                    <span class="text-slate-400 font-medium uppercase tracking-wide">Projeto Vinculado:</span>
                                    <span class="font-bold text-slate-800 bg-slate-100 border border-slate-200/60 px-3 py-1 rounded-lg flex items-center gap-1.5">
                                        <i class="fas fa-layer-group text-blue-600"></i>
                                        <?= htmlspecialchars($projectName) ?>
                                    </span>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Descrição / Observações -->
                        <div class="pt-5 border-t border-slate-100">
                            <span class="text-xs font-medium text-slate-400 uppercase tracking-wide block mb-2">Descrição dos Serviços</span>
                            <div class="p-4 bg-slate-50/80 border border-slate-200/60 rounded-2xl text-slate-700 text-sm leading-relaxed">
                                <?= nl2br(htmlspecialchars($cleanDesc)) ?>
                            </div>
                            
                            <?php if (!empty($detectedUrl)): ?>
                                <!-- Card Destacado para o Link / Proposta Anexa -->
                                <div class="mt-3.5 p-4 bg-blue-50/60 border border-blue-200/70 rounded-2xl flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 hover:bg-blue-50/90 transition">
                                    <div class="flex items-center gap-3">
                                        <div class="w-10 h-10 rounded-xl bg-blue-600 text-white flex items-center justify-center shrink-0 shadow-sm shadow-blue-500/30">
                                            <i class="fas fa-file-contract text-base"></i>
                                        </div>
                                        <div>
                                            <div class="text-xs font-bold uppercase tracking-wider text-blue-900">Documento Oficial Vinculado</div>
                                            <div class="text-xs text-blue-700">Acesse a proposta técnica / contrato deste serviço</div>
                                        </div>
                                    </div>
                                    <a href="<?= htmlspecialchars($detectedUrl) ?>" target="_blank" 
                                       class="inline-flex items-center gap-1.5 px-4 py-2 bg-white text-blue-700 hover:bg-blue-600 hover:text-white border border-blue-200/80 rounded-xl text-xs font-bold transition shadow-sm whitespace-nowrap">
                                        <span>Abrir Proposta</span>
                                        <i class="fas fa-arrow-up-right-from-square text-[11px]"></i>
                                    </a>
                                </div>
                            <?php endif; ?>

                            <?php if ($nfseRow && !empty($nfseRow['file_path'])): ?>
                                <!-- Card Destacado para Nota Fiscal (NFS-e) -->
                                <div class="mt-3.5 p-4 bg-emerald-50/70 border border-emerald-200/80 rounded-2xl flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 hover:bg-emerald-50 transition">
                                    <div class="flex items-center gap-3">
                                        <div class="w-10 h-10 rounded-xl bg-emerald-600 text-white flex items-center justify-center shrink-0 shadow-sm shadow-emerald-500/30">
                                            <i class="fas fa-file-invoice-dollar text-base"></i>
                                        </div>
                                        <div>
                                            <div class="text-xs font-bold uppercase tracking-wider text-emerald-900">
                                                Nota Fiscal Eletrônica (NFS-e<?= !empty($nfseRow['invoice_number']) ? ' nº ' . htmlspecialchars($nfseRow['invoice_number']) : '' ?>)
                                            </div>
                                            <div class="text-xs text-emerald-700">Documento fiscal emitido para esta fatura</div>
                                        </div>
                                    </div>
                                    <a href="<?= htmlspecialchars($nfseRow['file_path']) ?>" target="_blank" 
                                       class="inline-flex items-center gap-1.5 px-4 py-2 bg-white text-emerald-700 hover:bg-emerald-600 hover:text-white border border-emerald-200 rounded-xl text-xs font-bold transition shadow-sm whitespace-nowrap">
                                        <i class="fas fa-download text-[11px]"></i>
                                        <span>Baixar NFS-e (PDF)</span>
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <!-- Card 2: Itens da Cobrança -->
                    <div class="bg-white rounded-3xl card-shadow border border-slate-100 p-6 sm:p-8">
                        <div class="flex items-center justify-between mb-5">
                            <div class="flex items-center gap-2.5">
                                <div class="w-8 h-8 rounded-lg bg-slate-100 text-slate-700 flex items-center justify-center text-sm">
                                    <i class="fas fa-list-check"></i>
                                </div>
                                <h3 class="text-lg font-bold text-slate-900">Itens e Detalhamento</h3>
                            </div>
                            <span class="text-xs text-slate-400 font-medium"><?= count($items) ?> <?= count($items) == 1 ? 'item' : 'itens' ?></span>
                        </div>
                        
                        <div class="divide-y divide-slate-100">
                            <?php foreach ($items as $item): ?>
                                <div class="py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 group">
                                    <div class="flex-1 pr-4">
                                        <div class="font-semibold text-slate-900 text-sm leading-snug group-hover:text-blue-600 transition">
                                            <?= htmlspecialchars($item['description']) ?>
                                        </div>
                                        <div class="text-xs text-slate-400 font-medium mt-1 flex items-center gap-2">
                                            <span class="px-2 py-0.5 bg-slate-100 rounded text-slate-600 font-mono">Qtd: <?= number_format($item['quantity'], 2, ',', '.') ?></span>
                                            <span>×</span>
                                            <span class="font-mono">R$ <?= number_format($item['unit_price'], 2, ',', '.') ?></span>
                                        </div>
                                    </div>
                                    <div class="sm:text-right shrink-0">
                                        <span class="text-sm font-bold text-slate-900 font-mono">
                                            R$ <?= number_format($item['total_price'], 2, ',', '.') ?>
                                        </span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <?php if (!empty($charge['notes'])): ?>
                            <div class="mt-6 pt-5 border-t border-slate-100">
                                <span class="text-xs font-semibold text-slate-400 uppercase tracking-wide block mb-1.5">Informações Adicionais</span>
                                <p class="text-xs text-slate-600 italic bg-amber-50/50 p-3 rounded-xl border border-amber-100">
                                    <?= nl2br(htmlspecialchars($charge['notes'])) ?>
                                </p>
                            </div>
                        <?php endif; ?>
                    </div>

                </div>
                
                <!-- Coluna Lateral (Sidebar Resumo - 4/5 cols) -->
                <div class="lg:col-span-5 xl:col-span-4 sticky top-24 space-y-4">
                    
                    <div class="bg-white rounded-3xl summary-card border border-blue-100 p-6 sm:p-7 relative overflow-hidden">
                        
                        <!-- Faixa de destaque visual no topo -->
                        <div class="absolute top-0 left-0 right-0 h-1.5 bg-gradient-to-r from-blue-600 via-indigo-600 to-teal-400"></div>

                        <div class="flex items-center justify-between mb-6">
                            <span class="text-xs font-bold uppercase tracking-wider text-slate-400">Total a Pagar</span>
                            <span class="inline-flex items-center gap-1 text-[11px] font-semibold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded-full border border-emerald-200/60">
                                <i class="fas fa-shield-halved text-[10px]"></i> Ambiente Asaas
                            </span>
                        </div>

                        <!-- Valor Principal -->
                        <div class="mb-6">
                            <div class="text-xs text-slate-500 font-medium">Valor Total da Fatura</div>
                            <div class="text-4xl font-extrabold text-slate-900 tracking-tight font-mono mt-1">
                                <span class="text-2xl text-blue-600 font-sans font-bold">R$</span> <?= number_format($charge['total_amount'], 2, ',', '.') ?>
                            </div>
                            <div class="text-xs text-slate-400 mt-1">Sem acréscimos para pagamento até o vencimento</div>
                        </div>

                        <!-- Detalhamento de Valores -->
                        <div class="space-y-2.5 pb-6 mb-6 border-b border-slate-100 text-sm">
                            <div class="flex justify-between text-slate-500">
                                <span>Subtotal dos serviços</span>
                                <span class="font-mono text-slate-700">R$ <?= number_format($charge['total_amount'], 2, ',', '.') ?></span>
                            </div>
                            <div class="flex justify-between text-slate-500">
                                <span>Taxas de emissão</span>
                                <span class="font-mono text-emerald-600 font-semibold">Grátis (R$ 0,00)</span>
                            </div>
                        </div>

                        <!-- Botão CTA Principal -->
                        <?php if (!empty($charge['asaas_invoice_url'])): ?>
                            <a href="<?= htmlspecialchars($charge['asaas_invoice_url']) ?>" target="_blank"
                               class="group relative flex items-center justify-center w-full px-6 py-4 rounded-2xl bg-gradient-to-r from-blue-600 via-blue-700 to-indigo-700 text-white font-bold text-base shadow-xl shadow-blue-600/25 hover:shadow-2xl hover:shadow-blue-600/35 hover:-translate-y-0.5 active:translate-y-0 transition-all duration-200">
                                <i class="fas fa-credit-card mr-2.5 text-blue-200 group-hover:scale-110 transition-transform"></i>
                                <span>Pagar Agora</span>
                                <i class="fas fa-arrow-right ml-2 text-xs opacity-75 group-hover:translate-x-1 transition-transform"></i>
                            </a>
                        <?php else: ?>
                            <button disabled class="w-full px-6 py-4 rounded-2xl bg-slate-200 text-slate-500 font-bold text-sm cursor-not-allowed">
                                Link de pagamento indisponível
                            </button>
                        <?php endif; ?>

                        <!-- Métodos de Pagamento Aceitos -->
                        <div class="mt-6 pt-5 border-t border-slate-100 text-center">
                            <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-400 mb-3">
                                Formas de Pagamento Aceitas
                            </div>
                            <div class="grid grid-cols-3 gap-2">
                                <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-100 flex flex-col items-center justify-center text-center">
                                    <i class="fas fa-qrcode text-emerald-600 text-base mb-1"></i>
                                    <span class="text-[11px] font-bold text-slate-800">PIX</span>
                                    <span class="text-[9px] text-slate-400">Instantâneo</span>
                                </div>
                                <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-100 flex flex-col items-center justify-center text-center">
                                    <i class="fas fa-barcode text-blue-600 text-base mb-1"></i>
                                    <span class="text-[11px] font-bold text-slate-800">Boleto</span>
                                    <span class="text-[9px] text-slate-400">Compensação</span>
                                </div>
                                <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-100 flex flex-col items-center justify-center text-center">
                                    <i class="fas fa-credit-card text-purple-600 text-base mb-1"></i>
                                    <span class="text-[11px] font-bold text-slate-800">Cartão</span>
                                    <span class="text-[9px] text-slate-400">Até 12x</span>
                                </div>
                            </div>
                        </div>

                        <!-- Selo de Segurança -->
                        <div class="mt-5 text-center text-xs text-slate-400 flex items-center justify-center gap-1.5">
                            <i class="fas fa-lock text-emerald-600"></i>
                            <span>Processamento seguro via <strong>Asaas</strong></span>
                        </div>
                    </div>

                    <!-- Card de Contato / Ajuda -->
                    <div class="bg-white rounded-2xl card-shadow border border-slate-100 p-5 text-xs text-slate-500">
                        <div class="font-bold text-slate-800 text-sm mb-1 flex items-center gap-1.5">
                            <i class="far fa-circle-question text-blue-600"></i>
                            <span>Precisa de ajuda com a fatura?</span>
                        </div>
                        <p class="text-slate-500 mb-3">Em caso de dúvidas sobre este faturamento, entre em contato com nossa equipe:</p>
                        
                        <div class="space-y-1.5 text-slate-700 font-medium">
                            <?php if (!empty($companyPhone)): ?>
                                <div class="flex items-center gap-2">
                                    <i class="fab fa-whatsapp text-emerald-600 w-4 text-center"></i>
                                    <span><?= htmlspecialchars($companyPhone) ?></span>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($companyEmail)): ?>
                                <div class="flex items-center gap-2">
                                    <i class="far fa-envelope text-blue-600 w-4 text-center"></i>
                                    <a href="mailto:<?= htmlspecialchars($companyEmail) ?>" class="text-blue-600 hover:underline"><?= htmlspecialchars($companyEmail) ?></a>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                </div>

            </div>
        <?php endif; ?>

    </main>

    <!-- Footer -->
    <footer class="bg-white border-t border-slate-200/80 py-8 mt-auto text-xs text-slate-500">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 flex flex-col sm:flex-row items-center justify-between gap-4 text-center sm:text-left">
            <div>
                <p class="font-semibold text-slate-700"><?= htmlspecialchars($companyName) ?><?php if(!empty($companyCnpj)): ?> • CNPJ: <?= htmlspecialchars($companyCnpj) ?><?php endif; ?></p>
                <p class="text-slate-400 mt-0.5">© <?= date('Y') ?> Todos os direitos reservados. Faturamento e gestão integrada.</p>
            </div>
            <div class="flex items-center gap-4 text-slate-400">
                <span class="inline-flex items-center gap-1">
                    <i class="fas fa-shield-alt text-emerald-600"></i>
                    SSL 256-bit
                </span>
                <span>•</span>
                <span>Asaas Gateway</span>
            </div>
        </div>
    </footer>

</body>
</html>
