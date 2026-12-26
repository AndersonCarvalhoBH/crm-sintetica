<?php
/**
 * diagnostico_publico.php (V2) - Relatório Consultivo Executivo (Estilo GTmetrix + Consultoria de Crescimento)
 * Rota limpa: /raio-x/{slug}
 * Zero jargão técnico para o cliente: Print da 1ª Dobra + 7 Pilares + As Dores + Como a 3 Pixel Ajuda.
 */

header('Content-Type: text/html; charset=utf-8');

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Agency360Schema.php';
require_once __DIR__ . '/classes/AISiteAuditorService.php';

$lookupKey = trim((string)($_GET['slug'] ?? ($_GET['token'] ?? '')));

// Rastreamento assíncrono de clique no botão de WhatsApp / CTA -> Promove/Cria Lead como 'Qualificado' + Alerta Admin!
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'track_cta') {
    header('Content-Type: application/json; charset=utf-8');
    $postKey = trim((string)($_POST['key'] ?? $lookupKey));
    if ($postKey !== '') {
        try {
            $pdo = Database::getInstance()->getConnection();
            Agency360Schema::ensure($pdo);
            $service = new AISiteAuditorService($pdo);
            $res = $service->handleReportCtaConversion($postKey);
            echo json_encode($res);
            exit;
        } catch (Throwable $e) {}
    }
    echo json_encode(['success' => false]);
    exit;
}

$audit = null;
$companyName = '3 Pixel Design';
$companyLogo = 'https://3pixeldesign.com.br/wp-content/uploads/2024/06/3pixel-1.png';
$agencyWhatsapp = '';
$baseUrl = '';

try {
    $pdo = Database::getInstance()->getConnection();
    Agency360Schema::ensure($pdo);
    $service = new AISiteAuditorService($pdo);
    $baseUrl = $service->getBaseAppUrl();

    try {
        $st = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('company_name', 'company_logo', 'company_whatsapp', 'company_phone')");
        $settings = $st ? $st->fetchAll(PDO::FETCH_KEY_PAIR) : [];
        if (!empty($settings['company_name'])) $companyName = $settings['company_name'];
        if (!empty($settings['company_logo'])) {
            $companyLogo = preg_match('#^https?://#i', $settings['company_logo'])
                ? $settings['company_logo']
                : ($baseUrl . '/' . ltrim($settings['company_logo'], '/'));
        }
        $agencyWhatsapp = preg_replace('/\D/', '', $settings['company_whatsapp'] ?? ($settings['company_phone'] ?? ''));
    } catch (Throwable $e) {}

    if ($agencyWhatsapp === '') {
        try {
            $stWa = $pdo->query("SELECT admin_phone_alerts FROM ai_whatsapp_config ORDER BY id DESC LIMIT 1");
            $agencyWhatsapp = preg_replace('/\D/', '', (string)($stWa ? $stWa->fetchColumn() : ''));
        } catch (Throwable $e) {}
    }

    if ($lookupKey !== '') {
        $audit = $service->getAuditBySlugOrToken($lookupKey, true);
    }
} catch (Throwable $e) {
    $audit = null;
}

function pillarVisualStyle(int $score): array {
    if ($score >= 75) {
        return ['bar' => 'bg-emerald-500', 'text' => 'text-emerald-700', 'chip' => 'bg-emerald-50 text-emerald-700 border-emerald-200', 'status' => 'Forte'];
    }
    if ($score >= 52) {
        return ['bar' => 'bg-amber-500', 'text' => 'text-amber-700', 'chip' => 'bg-amber-50 text-amber-700 border-amber-200', 'status' => 'Pode Melhorar'];
    }
    return ['bar' => 'bg-rose-500', 'text' => 'text-rose-700', 'chip' => 'bg-rose-50 text-rose-700 border-rose-200', 'status' => 'Ponto de Atenção'];
}

function gradeBadgeClasses(string $letter): string {
    switch ($letter) {
        case 'A': return 'from-emerald-500 to-teal-600 shadow-emerald-500/25';
        case 'B': return 'from-blue-500 to-indigo-600 shadow-blue-500/25';
        case 'C': return 'from-amber-400 to-amber-600 shadow-amber-500/25';
        case 'D': return 'from-orange-500 to-red-500 shadow-orange-500/25';
        default:  return 'from-rose-500 to-red-700 shadow-rose-500/25';
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $audit ? 'Raio-X Digital: ' . htmlspecialchars($audit['target_name'] ?: $audit['domain']) . ' | ' . htmlspecialchars($companyName) : 'Diagnóstico Digital | ' . htmlspecialchars($companyName) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        html { scroll-behavior: smooth; }
        body { font-family: 'Plus Jakarta Sans', sans-serif; background-color: #f8fafc; color: #0f172a; }
        .soft-shadow { box-shadow: 0 10px 35px -10px rgba(15, 23, 42, 0.07); }
    </style>
</head>
<body class="min-h-screen antialiased">

<?php if (!$audit): ?>
    <div class="min-h-screen flex items-center justify-center p-6">
        <div class="bg-white rounded-3xl p-10 max-w-md w-full text-center border border-slate-200 soft-shadow">
            <div class="w-16 h-16 rounded-2xl bg-rose-50 text-rose-500 flex items-center justify-center mx-auto mb-4 text-2xl">
                <i class="fas fa-magnifying-glass"></i>
            </div>
            <h1 class="text-xl font-extrabold text-slate-900 mb-2">Relatório não localizado</h1>
            <p class="text-sm text-slate-500">Confira se o endereço do link está completo ou peça um novo Raio-X atualizado para nossa equipe.</p>
        </div>
    </div>
<?php else:
    $overall = (int)$audit['overall_score'];
    $grade = $audit['grade'] ?? AISiteAuditorService::scoreToGrade($overall);
    $tech = $audit['technical'] ?? [];
    $diag = $audit['diagnosis'] ?? [];
    $firstFold = $diag['first_fold_critique'] ?? [];
    $summaries = $diag['pillar_summaries'] ?? [];

    $targetDisplay = $audit['target_name'] ?: $audit['domain'];
    $loadSeconds = number_format((float)($tech['load_seconds'] ?? max(0.8, round((($tech['total_time_ms'] ?? 1400) / 1000) * 1.4, 1))), 1, ',', '.');
    $isSecure = !empty($tech['is_https']) && !empty($tech['ssl_valid']);

    $fallbackMshot = 'https://s.wordpress.com/mshots/v1/' . rawurlencode($audit['url'] ?: ('https://' . $audit['domain'])) . '?w=1280&h=800';
    $screenshotUrl = !empty($audit['screenshot_url']) ? $audit['screenshot_url'] : $fallbackMshot;

    // Compatibilidade com relatórios antigos (v1) e novos (v2)
    $painsList = !empty($diag['pains']) ? $diag['pains'] : array_map(function ($o) {
        return [
            'pillar' => $o['category'] ?? 'Oportunidade',
            'title' => $o['title'] ?? '',
            'what_happens' => $o['problem_explained'] ?? '',
            'cost_of_inaction' => $o['business_impact'] ?? ''
        ];
    }, $diag['critical_opportunities'] ?? []);

    $solutionsList = !empty($diag['how_we_help']) ? $diag['how_we_help'] : array_map(function ($s) {
        return [
            'service_pillar' => 'Solução Recomendada',
            'title' => $s['service_name'] ?? '',
            'action_plan' => $s['why_needed'] ?? '',
            'business_result' => $s['expected_result'] ?? ''
        ];
    }, $diag['recommended_services'] ?? []);

    $pillars = [
        [
            'key' => 'layout',
            'title' => 'Layout & Primeira Impressão',
            'icon' => 'fa-palette',
            'score' => (int)($audit['layout_score'] ?: $overall),
            'desc' => $summaries['layout'] ?? 'Avalia se o visual da primeira tela transmite autoridade e confiança imediata.'
        ],
        [
            'key' => 'performance',
            'title' => 'Velocidade & Experiência no Celular',
            'icon' => 'fa-bolt',
            'score' => (int)$audit['performance_score'],
            'desc' => $summaries['performance'] ?? 'Mede a rapidez de abertura no celular para você não perder visitantes impacientes.'
        ],
        [
            'key' => 'seo',
            'title' => 'Posicionamento no Google (SEO)',
            'icon' => 'fa-magnifying-glass',
            'score' => (int)$audit['seo_score'],
            'desc' => $summaries['seo'] ?? 'Mostra o quanto seu site está pronto para ser encontrado de graça nas buscas do Google.'
        ],
        [
            'key' => 'ai_geo',
            'title' => 'SEO com IA (ChatGPT & Google IA)',
            'icon' => 'fa-wand-magic-sparkles',
            'score' => (int)$audit['ai_geo_score'],
            'desc' => $summaries['ai_geo'] ?? 'Indica se as Inteligências Artificiais conseguem ler e recomendar sua empresa.'
        ],
        [
            'key' => 'conversion',
            'title' => 'Facilidade de Contato & WhatsApp',
            'icon' => 'fab fa-whatsapp',
            'score' => (int)$audit['conversion_score'],
            'desc' => $summaries['conversion'] ?? 'Avalia quão fácil é para quem gostou do seu trabalho chamar sua equipe em 1 clique.'
        ],
        [
            'key' => 'ads_tracking',
            'title' => 'Inteligência de Anúncios & Remarketing',
            'icon' => 'fa-bullseye',
            'score' => (int)$audit['ads_tracking_score'],
            'desc' => $summaries['ads_tracking'] ?? 'Verifica se você consegue reaparecer no Instagram e Google para quem já visitou o site.'
        ],
        [
            'key' => 'social_reputation',
            'title' => 'Autoridade, Prova Social & Redes',
            'icon' => 'fa-award',
            'score' => (int)($audit['social_reputation_score'] ?: 50),
            'desc' => $summaries['social_reputation'] ?? 'Analisa a presença de depoimentos de clientes e integração com suas redes sociais.'
        ],
    ];

    if (strlen($agencyWhatsapp) === 10 || strlen($agencyWhatsapp) === 11) {
        $agencyWhatsapp = '55' . $agencyWhatsapp;
    }
    $waText = "Olá! Acabei de ver o Raio-X Visual que vocês prepararam para {$targetDisplay} ({$audit['domain']}) e quero saber como podemos aplicar essas melhorias!";
    $ctaHref = $agencyWhatsapp !== ''
        ? "https://wa.me/{$agencyWhatsapp}?text=" . rawurlencode($waText)
        : "#como-ajudamos";
?>

    <!-- Top Navigation Bar -->
    <header class="bg-white/90 backdrop-blur-md border-b border-slate-200/80 sticky top-0 z-50">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 h-18 py-3.5 flex items-center justify-between gap-4">
            <div class="flex items-center gap-3">
                <?php if ($companyLogo): ?>
                    <img src="<?= htmlspecialchars($companyLogo) ?>" alt="<?= htmlspecialchars($companyName) ?>" class="h-9 w-auto object-contain">
                <?php else: ?>
                    <div class="w-10 h-10 rounded-xl bg-blue-600 text-white font-extrabold flex items-center justify-center">3P</div>
                    <span class="font-extrabold text-slate-900"><?= htmlspecialchars($companyName) ?></span>
                <?php endif; ?>
                <span class="hidden md:inline-block text-xs font-semibold text-slate-400 border-l border-slate-200 pl-3">
                    Diagnóstico Estratégico Personalizado
                </span>
            </div>

            <div class="flex items-center gap-2.5">
                <button type="button" onclick="scrollToSection('como-ajudamos')" class="hidden sm:inline-flex items-center px-4 py-2 rounded-xl text-xs font-bold text-slate-600 hover:text-blue-600 hover:bg-blue-50 transition cursor-pointer">
                    Ver Plano de Melhoria
                </button>
                <a href="<?= htmlspecialchars($ctaHref) ?>" <?= $agencyWhatsapp ? 'target="_blank"' : '' ?> onclick="<?= $agencyWhatsapp ? 'trackCtaClick()' : "trackCtaClick(); scrollToSection('como-ajudamos'); return false;" ?>"
                   class="inline-flex items-center gap-2 px-4 sm:px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs sm:text-sm shadow-md shadow-emerald-600/20 transition">
                    <i class="fab fa-whatsapp text-base"></i> Falar com Especialista
                </a>
            </div>
        </div>
    </header>

    <main class="max-w-6xl mx-auto px-4 sm:px-6 py-8 sm:py-12 space-y-12">

        <!-- BLOCO 1: TOPO ESTILO GTMETRIX EXECUTIVO (PRINT DA 1ª DOBRA + CONCEITO GERAL) -->
        <section class="bg-white rounded-3xl border border-slate-200/90 soft-shadow overflow-hidden">
            <!-- Sub-bar de identificação -->
            <div class="bg-slate-900 text-white px-6 sm:px-8 py-4 flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2.5">
                    <span class="w-2.5 h-2.5 rounded-full bg-emerald-400 animate-pulse"></span>
                    <span class="text-xs sm:text-sm font-semibold text-slate-200">
                        Análise preparada exclusivamente para <strong class="text-white"><?= htmlspecialchars($targetDisplay) ?></strong>
                    </span>
                </div>
                <div class="text-xs text-slate-400 flex items-center gap-4">
                    <span><i class="fas fa-globe mr-1 text-blue-400"></i> <?= htmlspecialchars($audit['domain']) ?></span>
                    <span class="hidden sm:inline"><i class="far fa-calendar mr-1"></i> <?= date('d/m/Y', strtotime($audit['created_at'])) ?></span>
                </div>
            </div>

            <div class="p-6 sm:p-8 lg:p-10 grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">
                <!-- Coluna Esquerda (7 cols): Moldura do Navegador com o Print da 1ª Dobra (Estilo GTmetrix) -->
                <div class="lg:col-span-7 space-y-4">
                    <div class="rounded-2xl border border-slate-200 overflow-hidden shadow-lg bg-slate-100">
                        <!-- Barra de Navegador Desktop -->
                        <div class="bg-slate-100 border-b border-slate-200 px-4 py-2.5 flex items-center justify-between gap-3">
                            <div class="flex items-center gap-1.5">
                                <span class="w-3 h-3 rounded-full bg-rose-400 inline-block"></span>
                                <span class="w-3 h-3 rounded-full bg-amber-400 inline-block"></span>
                                <span class="w-3 h-3 rounded-full bg-emerald-400 inline-block"></span>
                            </div>
                            <div class="flex-1 max-w-md bg-white border border-slate-200 rounded-lg px-3 py-1 text-xs text-slate-500 truncate flex items-center justify-center gap-1.5">
                                <i class="fas <?= $isSecure ? 'fa-lock text-emerald-600' : 'fa-unlock text-rose-500' ?> text-[10px]"></i>
                                <span class="truncate"><?= htmlspecialchars($audit['domain']) ?></span>
                            </div>
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 hidden sm:inline">1ª Dobra</span>
                        </div>

                        <!-- Print Real da Primeira Dobra -->
                        <div class="relative aspect-[16/10] bg-slate-200 overflow-hidden group">
                            <img src="<?= htmlspecialchars($screenshotUrl) ?>"
                                 onerror="this.onerror=null; this.src='<?= htmlspecialchars($fallbackMshot) ?>';"
                                 alt="Captura da primeira dobra de <?= htmlspecialchars($audit['domain']) ?>"
                                 class="w-full h-full object-cover object-top transition duration-500 group-hover:scale-[1.01]">
                            <div class="absolute bottom-3 left-3 bg-slate-900/80 backdrop-blur-sm text-white text-[11px] font-semibold px-3 py-1.5 rounded-lg flex items-center gap-1.5">
                                <i class="fas fa-desktop text-blue-400"></i> Visão Inicial do Visitante (Primeira Dobra)
                            </div>
                        </div>
                    </div>

                    <!-- Crítica Visual Rápida da Primeira Dobra -->
                    <?php if (!empty($firstFold['what_hurts_trust']) || !empty($firstFold['what_works'])): ?>
                    <div class="bg-slate-50 border border-slate-200/80 rounded-2xl p-4 sm:p-5 space-y-2.5">
                        <div class="flex items-center justify-between flex-wrap gap-2">
                            <span class="text-xs font-extrabold uppercase tracking-wider text-slate-700 flex items-center gap-1.5">
                                <i class="fas fa-eye text-blue-600"></i> Leitura dos Primeiros 3 Segundos
                            </span>
                            <?php if (!empty($firstFold['verdict_badge'])): ?>
                            <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-blue-100 text-blue-800">
                                <?= htmlspecialchars($firstFold['verdict_badge']) ?>
                            </span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($firstFold['what_works'])): ?>
                        <p class="text-xs sm:text-sm text-slate-600">
                            <strong class="text-emerald-700"><i class="fas fa-check-circle mr-1"></i>Ponto positivo:</strong>
                            <?= htmlspecialchars($firstFold['what_works']) ?>
                        </p>
                        <?php endif; ?>
                        <?php if (!empty($firstFold['what_hurts_trust'])): ?>
                        <p class="text-xs sm:text-sm text-slate-700">
                            <strong class="text-rose-600"><i class="fas fa-circle-exclamation mr-1"></i>O que está custando atenção:</strong>
                            <?= htmlspecialchars($firstFold['what_hurts_trust']) ?>
                        </p>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Coluna Direita (5 cols): Nota GTmetrix + Resumo Executivo -->
                <div class="lg:col-span-5 flex flex-col justify-between space-y-6">
                    <!-- Grade Box estilo GTmetrix -->
                    <div class="bg-slate-50 border border-slate-200 rounded-2xl p-5 flex items-center gap-5">
                        <div class="w-20 h-20 sm:w-24 sm:h-24 rounded-2xl bg-gradient-to-br <?= gradeBadgeClasses($grade['letter']) ?> text-white flex flex-col items-center justify-center shadow-lg shrink-0">
                            <span class="text-[10px] uppercase font-bold tracking-widest opacity-85">Nota</span>
                            <span class="text-4xl sm:text-5xl font-black leading-none"><?= htmlspecialchars($grade['letter']) ?></span>
                        </div>
                        <div class="space-y-2 flex-1 min-w-0">
                            <div class="text-xs font-bold uppercase tracking-wider text-slate-400">Índice de Competitividade</div>
                            <div class="flex items-baseline gap-2">
                                <span class="text-3xl font-extrabold text-slate-900"><?= $overall ?>%</span>
                                <span class="text-xs font-bold text-slate-500">• <?= htmlspecialchars($grade['label']) ?></span>
                            </div>
                            <div class="grid grid-cols-2 gap-2 pt-1 text-xs">
                                <div class="bg-white border border-slate-200/80 rounded-lg px-2.5 py-1.5">
                                    <span class="text-slate-400 block text-[10px]">Tempo Médio</span>
                                    <strong class="text-slate-800"><i class="far fa-clock text-blue-500 mr-1"></i>~<?= $loadSeconds ?>s</strong>
                                </div>
                                <div class="bg-white border border-slate-200/80 rounded-lg px-2.5 py-1.5">
                                    <span class="text-slate-400 block text-[10px]">Segurança</span>
                                    <strong class="<?= $isSecure ? 'text-emerald-700' : 'text-rose-600' ?>">
                                        <i class="fas <?= $isSecure ? 'fa-shield-check' : 'fa-triangle-exclamation' ?> mr-1"></i><?= $isSecure ? 'Ativa' : 'Vulnerável' ?>
                                    </strong>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Resumo de Empresário para Empresário -->
                    <div class="space-y-3">
                        <h1 class="text-xl sm:text-2xl font-extrabold text-slate-900 leading-snug">
                            <?= htmlspecialchars($diag['headline'] ?? "Diagnóstico estratégico de presença e vendas para {$targetDisplay}") ?>
                        </h1>
                        <div class="text-sm text-slate-600 leading-relaxed space-y-2 whitespace-pre-line"><?= htmlspecialchars($diag['opening_story'] ?? ($diag['executive_summary'] ?? '')) ?></div>
                    </div>

                    <div class="pt-1">
                        <button type="button" onclick="scrollToSection('como-ajudamos')" class="w-full inline-flex items-center justify-center gap-2 px-5 py-3.5 rounded-xl bg-slate-900 hover:bg-blue-700 text-white font-bold text-sm transition shadow-md cursor-pointer">
                            Ver Plano de Melhoria <i class="fas fa-arrow-down text-xs"></i>
                        </button>
                    </div>
                </div>
            </div>
        </section>

        <!-- BLOCO 2: VISÃO DOS 7 PILARES COMERCIAIS -->
        <section class="space-y-5">
            <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-2">
                <div>
                    <span class="text-xs font-extrabold uppercase tracking-widest text-blue-600">Visão 360° do Seu Negócio</span>
                    <h2 class="text-2xl font-extrabold text-slate-900 mt-0.5">Como o seu site se comporta nos 7 pilares que geram clientes</h2>
                </div>
                <span class="text-xs text-slate-500">Pontuação de 0% a 100% em cada frente comercial</span>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                <?php foreach ($pillars as $p):
                    $st = pillarVisualStyle($p['score']);
                ?>
                <div class="bg-white rounded-2xl border border-slate-200/90 p-5 soft-shadow flex flex-col justify-between space-y-3">
                    <div class="space-y-2.5">
                        <div class="flex items-center justify-between gap-2">
                            <div class="w-10 h-10 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center text-base shrink-0">
                                <i class="fas <?= $p['icon'] ?>"></i>
                            </div>
                            <span class="text-[11px] font-bold px-2.5 py-1 rounded-full border <?= $st['chip'] ?>">
                                <?= $st['status'] ?> • <?= $p['score'] ?>%
                            </span>
                        </div>
                        <h3 class="font-bold text-slate-900 text-base"><?= htmlspecialchars($p['title']) ?></h3>
                        <p class="text-xs text-slate-500 leading-relaxed"><?= htmlspecialchars($p['desc']) ?></p>
                    </div>
                    <div class="w-full bg-slate-100 h-2 rounded-full overflow-hidden">
                        <div class="<?= $st['bar'] ?> h-full rounded-full" style="width: <?= max(6, $p['score']) ?>%"></div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- BLOCO 3 (ATO 1): AS DORES — O QUE ESTÁ FAZENDO VOCÊ PERDER CLIENTES HOJE -->
        <?php if (!empty($painsList)): ?>
        <section id="dores-encontradas" class="space-y-6 scroll-mt-24">
            <div class="bg-rose-50/70 border border-rose-200/70 rounded-3xl p-6 sm:p-8 space-y-6">
                <div class="max-w-3xl space-y-1.5">
                    <span class="inline-flex items-center gap-1.5 text-xs font-extrabold uppercase tracking-widest text-rose-600">
                        <i class="fas fa-magnifying-glass-dollar"></i> Parte 1 • Diagnóstico Real
                    </span>
                    <h2 class="text-2xl sm:text-3xl font-extrabold text-slate-900">
                        O que está fazendo a <?= htmlspecialchars($targetDisplay) ?> deixar clientes na mesa hoje
                    </h2>
                    <p class="text-sm text-slate-600">Estes são os gargalos práticos que um potencial cliente encontra ao visitar seu site hoje:</p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <?php foreach ($painsList as $idx => $pain): ?>
                    <div class="bg-white rounded-2xl p-6 border border-rose-100 shadow-sm flex flex-col justify-between space-y-4">
                        <div class="space-y-3">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-[11px] font-extrabold uppercase tracking-wider px-3 py-1 rounded-full bg-slate-100 text-slate-700">
                                    <?= htmlspecialchars($pain['pillar'] ?? 'Diagnóstico') ?>
                                </span>
                                <span class="text-xs font-bold text-rose-500">Gargalo #<?= $idx + 1 ?></span>
                            </div>

                            <h3 class="text-lg font-extrabold text-slate-900 leading-snug">
                                <?= htmlspecialchars($pain['title'] ?? '') ?>
                            </h3>

                            <p class="text-sm text-slate-600 leading-relaxed">
                                <strong class="text-slate-800">Na prática:</strong> <?= htmlspecialchars($pain['what_happens'] ?? '') ?>
                            </p>
                        </div>

                        <div class="bg-rose-50 border border-rose-100 rounded-xl p-3.5 text-xs sm:text-sm text-rose-900">
                            <strong class="font-bold"><i class="fas fa-arrow-trend-down mr-1 text-rose-600"></i>O custo disso:</strong>
                            <?= htmlspecialchars($pain['cost_of_inaction'] ?? '') ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <!-- BLOCO 4 (ATO 2): COMO PODEMOS AJUDAR — O PLANO DE AÇÃO 3 PIXEL -->
        <section id="como-ajudamos" class="space-y-6 scroll-mt-24">
            <div class="bg-gradient-to-br from-slate-900 via-blue-950 to-indigo-950 text-white rounded-3xl p-6 sm:p-10 shadow-2xl space-y-8 relative overflow-hidden">
                <div class="absolute -right-20 -bottom-20 w-96 h-96 bg-blue-500/20 rounded-full blur-3xl pointer-events-none"></div>

                <div class="max-w-3xl space-y-2 relative z-10">
                    <span class="inline-flex items-center gap-1.5 text-xs font-extrabold uppercase tracking-widest text-emerald-400">
                        <i class="fas fa-rocket"></i> Parte 2 • Como Nós Resolvemos Isso Para Você
                    </span>
                    <h2 class="text-2xl sm:text-3xl font-extrabold leading-tight">
                        Você foca no seu negócio. A <?= htmlspecialchars($companyName) ?> cuida de toda a engenharia de vendas.
                    </h2>
                    <p class="text-sm sm:text-base text-blue-100/85">
                        Veja o plano prático que desenhamos para destravar o crescimento digital da <strong><?= htmlspecialchars($targetDisplay) ?></strong>:
                    </p>
                </div>

                <?php if (!empty($solutionsList)): ?>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-5 relative z-10">
                    <?php foreach ($solutionsList as $i => $sol): ?>
                    <div class="bg-white/10 backdrop-blur-md border border-white/15 rounded-2xl p-6 flex flex-col justify-between space-y-4">
                        <div class="space-y-2.5">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-[11px] font-bold uppercase tracking-wider px-2.5 py-1 rounded-full bg-blue-500/30 text-blue-200 border border-blue-400/30">
                                    <?= htmlspecialchars($sol['service_pillar'] ?? 'Solução 3 Pixel') ?>
                                </span>
                                <span class="text-xs font-extrabold text-white/40">PASSO 0<?= $i + 1 ?></span>
                            </div>
                            <h3 class="text-lg font-extrabold text-white"><?= htmlspecialchars($sol['title'] ?? '') ?></h3>
                            <p class="text-sm text-blue-100/90 leading-relaxed"><?= htmlspecialchars($sol['action_plan'] ?? '') ?></p>
                        </div>
                        <div class="pt-3 border-t border-white/15 text-xs sm:text-sm text-emerald-300 font-semibold flex items-start gap-2">
                            <i class="fas fa-circle-check mt-0.5 shrink-0"></i>
                            <span><strong>Resultado esperado:</strong> <?= htmlspecialchars($sol['business_result'] ?? '') ?></span>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <!-- Chamada Final -->
                <div class="bg-white text-slate-900 rounded-2xl p-6 sm:p-8 flex flex-col md:flex-row items-start md:items-center justify-between gap-6 relative z-10">
                    <div class="space-y-1 max-w-xl">
                        <h3 class="text-lg sm:text-xl font-extrabold text-slate-900">Vamos conversar 10 minutos sobre esse plano?</h3>
                        <p class="text-sm text-slate-600">Sem compromisso e sem termos complicados: mostramos na tela como aplicar essas melhorias no site e nas buscas da sua empresa.</p>
                    </div>
                    <a href="<?= htmlspecialchars($ctaHref) ?>" target="<?= $agencyWhatsapp ? '_blank' : '_self' ?>" onclick="trackCtaClick()"
                       class="w-full md:w-auto inline-flex items-center justify-center gap-2.5 px-7 py-4 rounded-2xl bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-sm sm:text-base shadow-xl shadow-emerald-600/25 transition shrink-0">
                        <i class="fab fa-whatsapp text-xl"></i> Chamar no WhatsApp Agora
                    </a>
                </div>
            </div>
        </section>

    </main>

    <footer class="py-8 text-center text-xs text-slate-400 border-t border-slate-200/80 bg-white">
        Diagnóstico consultivo elaborado por <strong class="text-slate-600"><?= htmlspecialchars($companyName) ?></strong> • Marketing, Sites de Alta Conversão, SEO com IA & Performance.
    </footer>

    <script>
        function scrollToSection(id) {
            const el = document.getElementById(id);
            if (el) {
                el.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }

        function trackCtaClick() {
            try {
                const fd = new FormData();
                fd.append('action', 'track_cta');
                fd.append('key', <?= json_encode($lookupKey) ?>);
                const endpoint = <?= json_encode(($baseUrl ? $baseUrl . '/' : '') . 'diagnostico_publico.php') ?>;
                navigator.sendBeacon ? navigator.sendBeacon(endpoint, fd) : fetch(endpoint, { method: 'POST', body: fd });
            } catch (e) {}
        }
    </script>
<?php endif; ?>
</body>
</html>
