<?php
/**
 * analisar_site.php - Landing Page Pública Captadora de Leads (Isca Digital 3 Pixel Design)
 * Rota limpa: /analisar-site (e /raio-x)
 * Permite que empresários testem gratuitamente seus sites, capturando o Lead direto no CRM!
 */

header('Content-Type: text/html; charset=utf-8');
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Agency360Schema.php';
require_once __DIR__ . '/classes/AISiteAuditorService.php';

$companyName = '3 Pixel Design';
$companyLogo = 'https://3pixeldesign.com.br/wp-content/uploads/2024/06/3pixel-1.png';
$baseUrl = '';

try {
    $pdo = Database::getInstance()->getConnection();
    Agency360Schema::ensure($pdo);
    $service = new AISiteAuditorService($pdo);
    $baseUrl = $service->getBaseAppUrl();

    $st = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('company_name', 'company_logo')");
    $settings = $st ? $st->fetchAll(PDO::FETCH_KEY_PAIR) : [];
    if (!empty($settings['company_name'])) $companyName = $settings['company_name'];
    if (!empty($settings['company_logo'])) {
        $companyLogo = preg_match('#^https?://#i', $settings['company_logo'])
            ? $settings['company_logo']
            : ($baseUrl . '/' . ltrim($settings['company_logo'], '/'));
    }
} catch (Throwable $e) {}

$apiEndpoint = ($baseUrl !== '' ? $baseUrl . '/' : '') . 'api_public_auditor.php';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Raio-X Gratuito de Site & Presença em IAs | <?= htmlspecialchars($companyName) ?></title>
    <meta name="description" content="Descubra gratuitamente em 15 segundos por que seu site não está trazendo todos os clientes que deveria no Google, no celular e no ChatGPT.">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        html { scroll-behavior: smooth; }
        body { font-family: 'Plus Jakarta Sans', sans-serif; background-color: #f8fafc; color: #0f172a; }
        .hero-mesh {
            background: radial-gradient(circle at 15% 20%, rgba(37, 99, 235, 0.10), transparent 42%),
                        radial-gradient(circle at 85% 15%, rgba(16, 185, 129, 0.10), transparent 38%),
                        linear-gradient(180deg, #ffffff 0%, #f8fafc 100%);
        }
        .card-glow { box-shadow: 0 20px 60px -15px rgba(15, 23, 42, 0.10); }
    </style>
</head>
<body class="min-h-screen antialiased">

    <!-- Header -->
    <header class="bg-white/85 backdrop-blur-md border-b border-slate-200/80 sticky top-0 z-40">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 py-3.5 flex items-center justify-between">
            <div class="flex items-center gap-3">
                <?php if ($companyLogo): ?>
                    <img src="<?= htmlspecialchars($companyLogo) ?>" alt="<?= htmlspecialchars($companyName) ?>" class="h-9 w-auto object-contain">
                <?php else: ?>
                    <div class="w-10 h-10 rounded-xl bg-blue-600 text-white font-extrabold flex items-center justify-center">3P</div>
                    <span class="font-extrabold text-slate-900"><?= htmlspecialchars($companyName) ?></span>
                <?php endif; ?>
                <span class="hidden sm:inline-block text-xs font-semibold text-slate-400 border-l border-slate-200 pl-3">
                    Auditor Inteligente de Sites & Vendas
                </span>
            </div>
            <div class="flex items-center gap-2 text-xs font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 px-3 py-1.5 rounded-full">
                <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span> 100% Gratuito • Resultado na Hora
            </div>
        </div>
    </header>

    <!-- Hero Section -->
    <section class="hero-mesh pt-10 pb-16 sm:pt-16 sm:pb-24 px-4 sm:px-6 border-b border-slate-200/70">
        <div class="max-w-6xl mx-auto grid grid-cols-1 lg:grid-cols-12 gap-10 lg:gap-12 items-center">

            <!-- Left Copy (7 cols) -->
            <div class="lg:col-span-7 space-y-6">
                <div class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full bg-blue-50 border border-blue-200 text-blue-700 text-xs font-extrabold uppercase tracking-wider">
                    <i class="fas fa-wand-magic-sparkles"></i> Diagnóstico Visual com Inteligência Artificial
                </div>

                <h1 class="text-3xl sm:text-5xl font-extrabold text-slate-900 leading-[1.15] tracking-tight">
                    Descubra em 15 segundos por que o seu site <span class="text-blue-600">não está gerando todos os clientes</span> que deveria.
                </h1>

                <p class="text-base sm:text-lg text-slate-600 leading-relaxed max-w-2xl">
                    Nossa tecnologia fotografa a <strong>primeira tela do seu site</strong> e analisa 7 pilares decisivos de vendas: layout, velocidade no celular, posicionamento no <strong>Google</strong> e se sua empresa já é recomendada pelo <strong>ChatGPT e Google IA</strong>.
                </p>

                <!-- Value Checks -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 pt-2">
                    <div class="flex items-center gap-3 bg-white border border-slate-200/80 rounded-2xl p-3.5 shadow-xs">
                        <div class="w-9 h-9 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center shrink-0"><i class="fas fa-desktop"></i></div>
                        <div>
                            <div class="text-xs font-extrabold text-slate-900">Análise Visual da 1ª Dobra</div>
                            <div class="text-[11px] text-slate-500">O que seu cliente sente em 3 segundos</div>
                        </div>
                    </div>
                    <div class="flex items-center gap-3 bg-white border border-slate-200/80 rounded-2xl p-3.5 shadow-xs">
                        <div class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0"><i class="fas fa-robot"></i></div>
                        <div>
                            <div class="text-xs font-extrabold text-slate-900">Google + ChatGPT (SEO com IA)</div>
                            <div class="text-[11px] text-slate-500">Descubra se as IAs indicam sua empresa</div>
                        </div>
                    </div>
                    <div class="flex items-center gap-3 bg-white border border-slate-200/80 rounded-2xl p-3.5 shadow-xs">
                        <div class="w-9 h-9 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0"><i class="fas fa-bolt"></i></div>
                        <div>
                            <div class="text-xs font-extrabold text-slate-900">Velocidade Real no Celular</div>
                            <div class="text-[11px] text-slate-500">Pare de perder cliques impacientes</div>
                        </div>
                    </div>
                    <div class="flex items-center gap-3 bg-white border border-slate-200/80 rounded-2xl p-3.5 shadow-xs">
                        <div class="w-9 h-9 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0"><i class="fab fa-whatsapp"></i></div>
                        <div>
                            <div class="text-xs font-extrabold text-slate-900">Conversão & Anúncios</div>
                            <div class="text-[11px] text-slate-500">Plano prático em linguagem simples</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right Form Card (5 cols) -->
            <div class="lg:col-span-5">
                <div class="bg-white rounded-3xl border border-slate-200/90 p-6 sm:p-8 card-glow relative overflow-hidden">
                    <div class="absolute top-0 left-0 right-0 h-1.5 bg-gradient-to-r from-blue-600 via-indigo-600 to-emerald-500"></div>

                    <div class="mb-6">
                        <h2 class="text-xl font-extrabold text-slate-900">Teste seu site agora grátis</h2>
                        <p class="text-xs text-slate-500 mt-1">Sem termos complicados: receba sua nota de <strong>A a E</strong> e o plano de melhoria na tela.</p>
                    </div>

                    <form id="publicAuditForm" onsubmit="runPublicScan(event)" class="space-y-4">
                        <!-- Honeypot anti-spam invisível -->
                        <input type="text" name="website_confirm" id="website_confirm" value="" tabindex="-1" autocomplete="off" class="hidden">

                        <div>
                            <label class="block text-xs font-bold text-slate-700 uppercase mb-1.5">Endereço do seu Site *</label>
                            <div class="relative">
                                <i class="fas fa-globe absolute left-4 top-3.5 text-slate-400"></i>
                                <input type="text" id="lp-url" required placeholder="ex: suaempresa.com.br"
                                       class="w-full pl-10 pr-4 py-3 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-blue-600 focus:border-blue-600 outline-none transition">
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-bold text-slate-700 uppercase mb-1.5">Seu Nome *</label>
                                <input type="text" id="lp-name" required placeholder="Ex: Carlos Silva"
                                       class="w-full px-3.5 py-3 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-blue-600 outline-none transition">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-700 uppercase mb-1.5">Nome da Empresa</label>
                                <input type="text" id="lp-company" placeholder="Ex: Clínica Vida"
                                       class="w-full px-3.5 py-3 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-blue-600 outline-none transition">
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-slate-700 uppercase mb-1.5">Seu WhatsApp (com DDD) *</label>
                            <div class="relative">
                                <i class="fab fa-whatsapp absolute left-4 top-3.5 text-emerald-600 text-base"></i>
                                <input type="tel" id="lp-phone" required placeholder="(31) 99999-9999" oninput="maskPhone(this)"
                                       class="w-full pl-10 pr-4 py-3 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-blue-600 outline-none transition">
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-slate-700 uppercase mb-1.5">Seu Melhor E-mail *</label>
                            <div class="relative">
                                <i class="far fa-envelope absolute left-4 top-3.5 text-slate-400"></i>
                                <input type="email" id="lp-email" required placeholder="voce@suaempresa.com.br"
                                       class="w-full pl-10 pr-4 py-3 rounded-xl border border-slate-300 text-sm focus:ring-2 focus:ring-blue-600 outline-none transition">
                            </div>
                        </div>

                        <div id="lp-error-box" class="hidden bg-rose-50 border border-rose-200 text-rose-700 text-xs font-semibold rounded-xl p-3"></div>

                        <button type="submit" id="btn-lp-submit"
                                class="w-full py-4 px-6 rounded-2xl bg-blue-600 hover:bg-blue-700 text-white font-extrabold text-sm sm:text-base shadow-lg shadow-blue-600/25 transition flex items-center justify-center gap-2 cursor-pointer">
                            <i class="fas fa-magnifying-glass-chart"></i> Gerar Meu Raio-X Gratuito Agora
                        </button>

                        <p class="text-[11px] text-center text-slate-400 flex items-center justify-center gap-1.5">
                            <i class="fas fa-lock text-slate-300"></i> Seus dados estão seguros. O relatório abre na tela em instantes.
                        </p>
                    </form>
                </div>
            </div>

        </div>
    </section>

    <!-- How it Works Section -->
    <section class="py-16 px-4 sm:px-6 max-w-6xl mx-auto space-y-10">
        <div class="text-center max-w-2xl mx-auto space-y-2">
            <span class="text-xs font-extrabold uppercase tracking-widest text-blue-600">Clareza Total Para Empresários</span>
            <h2 class="text-2xl sm:text-3xl font-extrabold text-slate-900">Um diagnóstico feito para gerar vendas, não confusão técnica</h2>
            <p class="text-sm text-slate-500">Esqueça relatórios cheios de códigos. Veja em segundos onde estão seus gargalos e como superá-los:</p>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
            <div class="bg-white rounded-2xl border border-slate-200/80 p-6 space-y-3">
                <div class="w-11 h-11 rounded-2xl bg-blue-600 text-white font-extrabold flex items-center justify-center text-lg">1</div>
                <h3 class="font-extrabold text-slate-900 text-lg">Captura da Primeira Dobra</h3>
                <p class="text-sm text-slate-600 leading-relaxed">Fotografamos a tela exata que seu cliente vê ao entrar no site e avaliamos se ela transmite confiança ou afasta compradores.</p>
            </div>
            <div class="bg-white rounded-2xl border border-slate-200/80 p-6 space-y-3">
                <div class="w-11 h-11 rounded-2xl bg-indigo-600 text-white font-extrabold flex items-center justify-center text-lg">2</div>
                <h3 class="font-extrabold text-slate-900 text-lg">Nota nos 7 Pilares</h3>
                <p class="text-sm text-slate-600 leading-relaxed">Avaliamos Layout, Velocidade Mobile, SEO no Google, SEO com IA (ChatGPT), WhatsApp, Remarketing de Anúncios e Prova Social.</p>
            </div>
            <div class="bg-white rounded-2xl border border-slate-200/80 p-6 space-y-3">
                <div class="w-11 h-11 rounded-2xl bg-emerald-600 text-white font-extrabold flex items-center justify-center text-lg">3</div>
                <h3 class="font-extrabold text-slate-900 text-lg">Plano Prático de Melhoria</h3>
                <p class="text-sm text-slate-600 leading-relaxed">Receba um roteiro direto mostrando o que está custando vendas hoje e o passo a passo para transformar seu site numa máquina comercial.</p>
            </div>
        </div>
    </section>

    <footer class="py-8 text-center text-xs text-slate-400 border-t border-slate-200 bg-white">
        Tecnologia de Diagnóstico Digital desenvolvida por <strong class="text-slate-600"><?= htmlspecialchars($companyName) ?></strong>.
    </footer>

    <!-- LIVE SCANNER OVERLAY (Estilo GTmetrix Ao Vivo) -->
    <div id="scannerOverlay" class="hidden fixed inset-0 z-50 bg-slate-950/85 backdrop-blur-md flex items-center justify-center p-4">
        <div class="bg-white rounded-3xl max-w-lg w-full p-8 text-center space-y-6 shadow-2xl">
            <div class="w-16 h-16 rounded-2xl bg-blue-50 text-blue-600 flex items-center justify-center mx-auto text-3xl">
                <i class="fas fa-satellite-dish animate-pulse"></i>
            </div>
            <div class="space-y-1.5">
                <h3 class="text-xl font-extrabold text-slate-900">Analisando seu site ao vivo...</h3>
                <p id="scan-domain-label" class="text-xs font-bold text-blue-600"></p>
            </div>

            <!-- Barra de Progresso -->
            <div class="w-full bg-slate-100 h-3 rounded-full overflow-hidden">
                <div id="scan-progress-bar" class="bg-gradient-to-r from-blue-600 to-emerald-500 h-full rounded-full transition-all duration-700" style="width: 12%"></div>
            </div>

            <!-- Etapas ao Vivo -->
            <div class="text-left space-y-2.5 bg-slate-50 border border-slate-200/80 rounded-2xl p-4 text-xs">
                <div id="step-1" class="flex items-center gap-2.5 text-blue-700 font-bold">
                    <i class="fas fa-circle-notch fa-spin"></i> Fotografando a primeira dobra do site...
                </div>
                <div id="step-2" class="flex items-center gap-2.5 text-slate-400">
                    <i class="far fa-circle"></i> Avaliando design, clareza visual e velocidade no celular...
                </div>
                <div id="step-3" class="flex items-center gap-2.5 text-slate-400">
                    <i class="far fa-circle"></i> Checando presença no Google e nas Inteligências Artificiais...
                </div>
                <div id="step-4" class="flex items-center gap-2.5 text-slate-400">
                    <i class="far fa-circle"></i> Preparando sua nota e Plano de Melhoria...
                </div>
            </div>

            <p class="text-[11px] text-slate-400">Não feche esta janela — leva cerca de 12 a 18 segundos.</p>
        </div>
    </div>

    <script>
        function maskPhone(el) {
            let v = el.value.replace(/\D/g, '').slice(0, 11);
            if (v.length > 6) {
                el.value = v.length === 11
                    ? `(${v.slice(0,2)}) ${v.slice(2,7)}-${v.slice(7)}`
                    : `(${v.slice(0,2)}) ${v.slice(2,6)}-${v.slice(6)}`;
            } else if (v.length > 2) {
                el.value = `(${v.slice(0,2)}) ${v.slice(2)}`;
            } else if (v.length > 0) {
                el.value = `(${v}`;
            }
        }

        function markStepActive(num, pct) {
            document.getElementById('scan-progress-bar').style.width = pct + '%';
            for (let i = 1; i <= 4; i++) {
                const el = document.getElementById('step-' + i);
                if (!el) continue;
                const icon = el.querySelector('i');
                if (i < num) {
                    el.className = 'flex items-center gap-2.5 text-emerald-700 font-semibold';
                    icon.className = 'fas fa-check-circle text-emerald-500';
                } else if (i === num) {
                    el.className = 'flex items-center gap-2.5 text-blue-700 font-bold';
                    icon.className = 'fas fa-circle-notch fa-spin text-blue-600';
                }
            }
        }

        async function runPublicScan(e) {
            e.preventDefault();
            const errBox = document.getElementById('lp-error-box');
            errBox.classList.add('hidden');

            const url = document.getElementById('lp-url').value.trim();
            const name = document.getElementById('lp-name').value.trim();
            const company = document.getElementById('lp-company').value.trim();
            const phone = document.getElementById('lp-phone').value.trim();
            const email = document.getElementById('lp-email').value.trim();
            const honey = document.getElementById('website_confirm').value;

            document.getElementById('scan-domain-label').textContent = url;
            document.getElementById('scannerOverlay').classList.remove('hidden');
            markStepActive(1, 20);

            const t1 = setTimeout(() => markStepActive(2, 48), 3500);
            const t2 = setTimeout(() => markStepActive(3, 74), 7500);
            const t3 = setTimeout(() => markStepActive(4, 92), 11500);

            try {
                const fd = new FormData();
                fd.append('url', url);
                fd.append('name', name);
                fd.append('company', company);
                fd.append('phone', phone);
                fd.append('email', email);
                fd.append('website_confirm', honey);

                const r = await fetch(<?= json_encode($apiEndpoint) ?>, { method: 'POST', body: fd });
                const res = await r.json();

                clearTimeout(t1); clearTimeout(t2); clearTimeout(t3);

                if (!res.success) {
                    throw new Error(res.error || 'Não conseguimos analisar este endereço.');
                }

                document.getElementById('scan-progress-bar').style.width = '100%';
                window.location.href = res.redirect_url;
            } catch (err) {
                clearTimeout(t1); clearTimeout(t2); clearTimeout(t3);
                document.getElementById('scannerOverlay').classList.add('hidden');
                errBox.textContent = err.message;
                errBox.classList.remove('hidden');
            }
        }
    </script>
</body>
</html>

