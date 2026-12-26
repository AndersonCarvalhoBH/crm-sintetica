<?php
/**
 * aprovacao_social.php — Página Pública de Aprovação de Social Media (Estilo Feed do Instagram)
 * O cliente visualiza a grade mensal e cada card/carrossel/roteiro de Reels no celular ou PC,
 * aprovando post a post (ou tudo de uma vez) sem precisar decorar senha.
 */

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Agency360Schema.php';
require_once __DIR__ . '/classes/AISocialService.php';
require_once __DIR__ . '/helpers/notification_helper.php';

$token = trim((string)($_GET['token'] ?? ''));
$pdo = Database::getInstance()->getConnection();
Agency360Schema::ensure($pdo);
$service = new AISocialService($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['client_action'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $act = $_POST['client_action'];
        $postId = !empty($_POST['post_id']) ? (int)$_POST['post_id'] : null;
        $author = trim((string)($_POST['author_name'] ?? 'Cliente'));
        $feedback = trim((string)($_POST['feedback'] ?? ''));
        $res = $service->recordClientPostDecision($token, $act, $postId, $author, $feedback);

        // Notificar Admins no Sino
        $pkgInfo = $service->getBatchForPublicApproval($token);
        if ($pkgInfo && !empty($pkgInfo['batch'])) {
            $b = $pkgInfo['batch'];
            try {
                $stAdm = $pdo->query("SELECT id FROM users WHERE role IN ('admin', 'manager') AND status = 'active'");
                foreach (($stAdm ? $stAdm->fetchAll(PDO::FETCH_COLUMN) : []) as $aid) {
                    if (function_exists('sendNotification')) {
                        @sendNotification(
                            (int)$aid,
                            $act === 'request_changes'
                                ? "✏️ Ajuste em Post Social: {$b['project_name']}"
                                : "✅ Post(s) Aprovado(s): {$b['project_name']}",
                            $act === 'approve_all'
                                ? "O cliente aprovou TODO o {$b['title']}!"
                                : ($act === 'approve_post' ? "Post #{$postId} aprovado pelo cliente." : "Ajuste pedido no Post #{$postId}: " . mb_substr($feedback, 0, 90)),
                            $act === 'request_changes' ? 'warning' : 'success'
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

$data = $token !== '' ? $service->getBatchForPublicApproval($token) : null;
if (!$data) {
    http_response_code(404);
    die('<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><script src="https://cdn.tailwindcss.com"></script></head><body class="bg-slate-950 text-white min-h-screen flex items-center justify-center p-6"><div class="text-center space-y-2"><h1 class="text-2xl font-bold">Calendário não encontrado</h1><p class="text-slate-400 text-sm">Solicite o link atualizado à equipe da SINTETICA Solutions.</p></div></body></html>');
}

$batch = $data['batch'];
$brandKit = $data['brand_kit'];
$posts = $data['posts'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($batch['title']) ?> — Aprovação | SINTETICA Solutions</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Instrument+Serif:ital@0;1&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>body { font-family: 'Plus Jakarta Sans', sans-serif; }</style>
    <?php include __DIR__ . '/partials/social_card_renderer_js.php'; ?>
</head>
<body class="bg-slate-100 min-h-screen pb-16">

    <!-- Top Header Fixo -->
    <header class="bg-slate-900 text-white sticky top-0 z-30 border-b border-slate-800 px-4 py-3.5 shadow-lg">
        <div class="max-w-5xl mx-auto flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-gradient-to-tr from-purple-600 to-pink-500 flex items-center justify-center font-extrabold text-sm">3P</div>
                <div>
                    <h1 class="text-sm sm:text-base font-extrabold"><?= htmlspecialchars($batch['title']) ?></h1>
                    <p class="text-xs text-purple-200"><?= htmlspecialchars($batch['client_name']) ?> • <?= count($posts) ?> publicações</p>
                </div>
            </div>
            <button type="button" onclick="approveEntireCalendar()" class="px-4 py-2 rounded-xl bg-emerald-500 hover:bg-emerald-400 text-slate-950 text-xs sm:text-sm font-extrabold shadow transition flex items-center gap-1.5">
                <i class="fas fa-check-double"></i> Aprovar Calendário Inteiro
            </button>
        </div>
    </header>

    <main class="max-w-5xl mx-auto px-4 pt-6 space-y-6">
        <!-- Mockup Cabeçalho Perfil Instagram -->
        <div class="bg-white rounded-3xl p-6 border border-slate-200 shadow-sm flex flex-col sm:flex-row items-center gap-5">
            <div class="w-20 h-20 rounded-full p-1 bg-gradient-to-tr from-amber-400 via-pink-500 to-purple-600 shrink-0">
                <div class="w-full h-full rounded-full bg-white flex items-center justify-center overflow-hidden p-1">
                    <?php if (!empty($brandKit['logo_url'])): ?>
                        <img src="<?= htmlspecialchars($brandKit['logo_url']) ?>" class="w-full h-full object-contain">
                    <?php else: ?>
                        <span class="font-extrabold text-xl text-slate-800"><?= htmlspecialchars(mb_substr($brandKit['brand_name'], 0, 2)) ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="text-center sm:text-left flex-1">
                <div class="flex flex-wrap items-center justify-center sm:justify-start gap-2">
                    <h2 class="text-lg font-extrabold text-slate-900"><?= htmlspecialchars($brandKit['handle']) ?></h2>
                    <span class="px-2.5 py-0.5 rounded-full bg-purple-50 text-purple-700 text-xs font-bold">Prévia do Feed</span>
                </div>
                <?php if (!empty($batch['strategy_summary'])): ?>
                    <p class="text-xs sm:text-sm text-slate-600 mt-1.5 leading-relaxed"><?= htmlspecialchars($batch['strategy_summary']) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <!-- Filtros por Rede e Tipo -->
        <div id="pubFilterBar" class="hidden bg-white rounded-2xl p-4 border border-slate-200 shadow-sm space-y-2.5">
            <div id="pubNetPills" class="flex flex-wrap items-center gap-1.5"></div>
            <div id="pubFmtPills" class="flex flex-wrap items-center gap-1.5 pt-2 border-t border-slate-100"></div>
        </div>

        <!-- Lista de Posts estilo Feed Interativo -->
        <div id="publicFeedContainer" class="grid grid-cols-1 md:grid-cols-2 gap-6"></div>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        const BRAND_KIT = <?= json_encode($brandKit, JSON_UNESCAPED_UNICODE) ?>;
        const CLIENT_NAME = <?= json_encode($batch['client_name'] ?? 'Cliente') ?>;
        let postsList = <?= json_encode($posts, JSON_UNESCAPED_UNICODE) ?>;
        let slideIdxMap = {};
        let pubViewMode = {};
        let pubFilterNet = 'all';
        let pubFilterFmt = 'all';

        const PUB_NET_LABELS = {
            all: 'Todas as Redes', instagram: 'Instagram', facebook: 'Facebook', tiktok: 'TikTok', linkedin: 'LinkedIn', youtube: 'YouTube'
        };
        const PUB_FMT_LABELS = {
            all: 'Todos os Tipos', single_card: 'Post Único', carousel: 'Carrossel', reels_script: 'Reels / Vídeo', story: 'Story'
        };

        function esc(s) {
            return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        function renderPubFilters() {
            const bar = document.getElementById('pubFilterBar');
            if (!bar || !postsList.length) return;
            const nets = [...new Set(postsList.map(p => p.platform || 'instagram'))];
            const fmts = [...new Set(postsList.map(p => p.post_format || 'single_card'))];
            if (nets.length <= 1 && fmts.length <= 1) {
                bar.classList.add('hidden');
                return;
            }
            bar.classList.remove('hidden');
            document.getElementById('pubNetPills').innerHTML = ['all', ...nets].map(n => `
                <button type="button" onclick="pubFilterNet='${n}';pubFilterFmt='all';renderPubFilters();renderFeed();"
                        class="px-3 py-1 rounded-full text-xs font-bold ${pubFilterNet === n ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-700'}">
                    ${PUB_NET_LABELS[n] || n}
                </button>
            `).join('');
            const netPosts = pubFilterNet === 'all' ? postsList : postsList.filter(p => (p.platform || 'instagram') === pubFilterNet);
            const netFmts = [...new Set(netPosts.map(p => p.post_format || 'single_card'))];
            document.getElementById('pubFmtPills').innerHTML = ['all', ...netFmts].map(f => `
                <button type="button" onclick="pubFilterFmt='${f}';renderPubFilters();renderFeed();"
                        class="px-3 py-1 rounded-full text-xs font-semibold ${pubFilterFmt === f ? 'bg-purple-600 text-white' : 'bg-slate-50 text-slate-600 border border-slate-200'}">
                    ${PUB_FMT_LABELS[f] || f}
                </button>
            `).join('');
        }

        function renderFeed() {
            renderPubFilters();
            const box = document.getElementById('publicFeedContainer');
            const filtered = postsList.filter(p => (pubFilterNet === 'all' || (p.platform || 'instagram') === pubFilterNet) && (pubFilterFmt === 'all' || (p.post_format || 'single_card') === pubFilterFmt));
            box.innerHTML = filtered.map(post => {
                const cur = slideIdxMap[post.id] || 0;
                const total = (post.slides || []).length;
                const isApproved = ['approved', 'scheduled', 'published'].includes(post.status);
                const isChanges = post.status === 'changes_requested';
                const hasVideo = Boolean(post.video_url && String(post.video_url).trim() !== '');
                const vMode = pubViewMode[post.id] || (hasVideo ? 'video' : 'cover');
                const sched = post.scheduled_at ? new Date(post.scheduled_at.replace(' ', 'T')).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' }) : '';

                let reelsHtml = '';
                if (post.post_format === 'reels_script' && post.reels_script) {
                    const rs = post.reels_script;
                    reelsHtml = `<div class="bg-slate-900 text-white rounded-xl p-3.5 text-xs space-y-2">
                        <p class="font-bold text-purple-300 uppercase tracking-wider"><i class="fas fa-clapperboard mr-1"></i>Roteiro do Vídeo Reels</p>
                        <p><strong>Gancho 3s:</strong> ${esc(rs.hook_3s || '')}</p>
                        ${(rs.scenes || []).map(sc => `<div class="bg-white/10 rounded-lg p-2"><strong>${esc(sc.time || '')}:</strong> "${esc(sc.spoken || '')}" <span class="block text-slate-300 text-[11px] mt-0.5">[Cena: ${esc(sc.visual || '')}]</span></div>`).join('')}
                    </div>`;
                }

                return `
                    <article class="bg-white rounded-3xl border ${isApproved ? 'border-emerald-300 ring-2 ring-emerald-100' : (isChanges ? 'border-amber-300' : 'border-slate-200')} overflow-hidden shadow-sm flex flex-col">
                        <!-- Barra Superior Instagram -->
                        <div class="px-4 py-3 flex items-center justify-between border-b border-slate-100">
                            <div class="flex items-center gap-2.5">
                                <div class="w-8 h-8 rounded-full bg-slate-900 text-white flex items-center justify-center text-xs font-bold">${esc(BRAND_KIT.brand_name.slice(0,2).toUpperCase())}</div>
                                <div>
                                    <p class="text-xs font-extrabold text-slate-900">${esc(BRAND_KIT.handle)}</p>
                                    <p class="text-[11px] text-slate-400"><i class="far fa-calendar mr-1"></i>${sched}</p>
                                </div>
                            </div>
                            <span class="px-2.5 py-1 rounded-full text-[11px] font-bold ${isApproved ? 'bg-emerald-100 text-emerald-800' : (isChanges ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600')}">
                                ${isApproved ? '✓ Aprovado' : (isChanges ? 'Ajuste Solicitado' : 'Aguardando Aprovação')}
                            </span>
                        </div>

                        <!-- Arte 4:5 ou Player de Vídeo Real -->
                        <div class="relative w-full aspect-[4/5] bg-slate-950">
                            ${hasVideo && vMode === 'video' ? `
                                <video src="${esc(post.video_url)}" controls playsinline preload="metadata" class="w-full h-full object-contain bg-black"></video>
                            ` : `
                                <div id="pubArt_${post.id}" class="w-full h-full">
                                    ${window.renderSocialSlideHtml(post, cur, BRAND_KIT)}
                                </div>
                            `}
                            ${hasVideo ? `
                                <div class="absolute top-3 right-3 z-20 flex items-center gap-1 bg-slate-950/85 rounded-full p-1">
                                    <button type="button" onclick="pubViewMode[${post.id}]='video';renderFeed();" class="px-2.5 py-0.5 rounded-full text-[10px] font-bold ${vMode === 'video' ? 'bg-pink-600 text-white' : 'text-slate-300'}">▶ Vídeo</button>
                                    <button type="button" onclick="pubViewMode[${post.id}]='cover';renderFeed();" class="px-2.5 py-0.5 rounded-full text-[10px] font-bold ${vMode === 'cover' ? 'bg-purple-600 text-white' : 'text-slate-300'}">🖼️ Capa</button>
                                </div>
                            ` : (post.post_format === 'reels_script' && post.reels_script ? `
                                <button type="button" onclick="openPubReelsSimulator(${post.id})" class="absolute top-3 right-3 z-20 px-3 py-1 rounded-full bg-pink-600 hover:bg-pink-500 text-white text-[11px] font-extrabold shadow-lg flex items-center gap-1">
                                    <i class="fas fa-play"></i> Simular Vídeo
                                </button>
                            ` : '')}
                            ${total > 1 && !(hasVideo && vMode === 'video') ? `
                            <button type="button" onclick="navPubSlide(${post.id}, -1)" class="absolute left-3 top-1/2 -translate-y-1/2 w-9 h-9 rounded-full bg-black/60 text-white flex items-center justify-center"><i class="fas fa-chevron-left text-xs"></i></button>
                            <button type="button" onclick="navPubSlide(${post.id}, 1)" class="absolute right-3 top-1/2 -translate-y-1/2 w-9 h-9 rounded-full bg-black/60 text-white flex items-center justify-center"><i class="fas fa-chevron-right text-xs"></i></button>
                            ` : ''}
                        </div>

                        <!-- Legenda + Roteiro + Botões de Decisão -->
                        <div class="p-5 flex-1 flex flex-col justify-between space-y-4">
                            <div class="space-y-3">
                                ${reelsHtml}
                                <div class="text-xs sm:text-sm text-slate-800 whitespace-pre-wrap leading-relaxed"><strong>${esc(BRAND_KIT.handle.replace('@',''))}</strong> ${esc(post.caption)}
${post.hashtags ? `\n<span class="text-blue-600">${esc(post.hashtags)}</span>` : ''}</div>
                                ${isChanges && post.client_feedback ? `<div class="bg-amber-50 border border-amber-200 rounded-xl p-3 text-xs text-amber-900"><strong>Seu pedido de ajuste:</strong> "${esc(post.client_feedback)}"</div>` : ''}
                            </div>

                            <div class="flex gap-2 pt-3 border-t border-slate-100">
                                <button type="button" onclick="decidePost(${post.id}, 'approve_post')" class="flex-1 py-2.5 px-3 rounded-xl ${isApproved ? 'bg-emerald-100 text-emerald-800' : 'bg-emerald-600 hover:bg-emerald-700 text-white'} font-bold text-xs sm:text-sm transition flex items-center justify-center gap-1.5">
                                    <i class="fas fa-check-circle"></i> ${isApproved ? 'Post Aprovado' : 'Aprovar Post'}
                                </button>
                                <button type="button" onclick="askPostChanges(${post.id})" class="py-2.5 px-3.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-xs sm:text-sm transition">
                                    <i class="fas fa-pen mr-1"></i>Pedir Ajuste
                                </button>
                            </div>
                        </div>
                    </article>
                `;
            }).join('');
        }

        window.openPubReelsSimulator = function(postId) {
            const post = postsList.find(p => Number(p.id) === Number(postId));
            if (!post || !post.reels_script) return;
            const rs = post.reels_script;
            const scenes = (rs.scenes && rs.scenes.length) ? rs.scenes : [{ time: '00-03s', visual: post.theme_title, spoken: rs.hook_3s || post.caption, text_overlay: post.theme_title }];
            const bgPhoto = (post.slides && post.slides[0] && post.slides[0].photo_url) || 'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?auto=format&fit=crop&w=1080&q=85';
            let timer = null;
            let cur = 0;
            const renderScene = (i) => {
                const sc = scenes[i] || scenes[0];
                return `
                    <div class="relative w-full max-w-[300px] aspect-[9/16] mx-auto rounded-3xl overflow-hidden bg-slate-950 text-white shadow-2xl border-4 border-slate-800 flex flex-col justify-between p-4 text-left">
                        <img src="${esc(bgPhoto)}" class="absolute inset-0 w-full h-full object-cover opacity-55">
                        <div class="absolute inset-0 bg-gradient-to-b from-black/70 via-black/25 to-black/90"></div>
                        <div class="relative z-10 flex items-center justify-between text-[11px] font-bold">
                            <span class="px-2 py-0.5 rounded-full bg-pink-600/90">CENA ${i + 1}/${scenes.length} • ${esc(sc.time || '')}</span>
                            <span>${esc(BRAND_KIT.handle || '')}</span>
                        </div>
                        <div class="relative z-10 my-auto text-center space-y-2">
                            ${sc.text_overlay ? `<div class="inline-block bg-yellow-400 text-slate-950 font-extrabold text-sm px-3 py-1.5 rounded-xl">${esc(sc.text_overlay)}</div>` : ''}
                            <p class="text-[11px] text-purple-200 bg-black/50 rounded-lg px-2.5 py-1.5">${esc(sc.visual || '')}</p>
                        </div>
                        <div class="relative z-10 bg-black/70 border border-white/15 rounded-xl p-2.5 text-xs">"${esc(sc.spoken || '')}"</div>
                    </div>
                `;
            };
            Swal.fire({
                title: 'Prévia do Vídeo (Roteiro)',
                html: `<div id="pubSimBox">${renderScene(0)}</div>`,
                confirmButtonText: 'Fechar',
                width: 400,
                didOpen: () => {
                    timer = setInterval(() => {
                        cur = (cur + 1) % scenes.length;
                        const box = document.getElementById('pubSimBox');
                        if (box) box.innerHTML = renderScene(cur);
                    }, 4500);
                },
                willClose: () => { if (timer) clearInterval(timer); }
            });
        };

        window.navPubSlide = function(postId, delta) {
            const post = postsList.find(p => Number(p.id) === Number(postId));
            if (!post || !post.slides) return;
            const total = post.slides.length;
            const next = ((slideIdxMap[postId] || 0) + delta + total) % total;
            slideIdxMap[postId] = next;
            document.getElementById(`pubArt_${postId}`).innerHTML = window.renderSocialSlideHtml(post, next, BRAND_KIT);
        };

        async function decidePost(postId, act, feedback = '') {
            const fd = new FormData();
            fd.append('client_action', act);
            if (postId) fd.append('post_id', postId);
            fd.append('author_name', CLIENT_NAME);
            if (feedback) fd.append('feedback', feedback);

            const res = await fetch(window.location.href, { method: 'POST', body: fd });
            const data = await res.json();
            if (!data || !data.success) {
                alert(data?.message || 'Erro ao salvar');
                return;
            }
            window.location.reload();
        }

        function askPostChanges(postId) {
            const txt = prompt('O que você gostaria de ajustar neste post (arte, roteiro ou legenda)?');
            if (!txt || !txt.trim()) return;
            decidePost(postId, 'request_changes', txt.trim());
        }

        function approveEntireCalendar() {
            if (!confirm('Confirmar a aprovação de TODOS os posts deste calendário?')) return;
            decidePost(null, 'approve_all');
        }

        document.addEventListener('DOMContentLoaded', renderFeed);
    </script>
</body>
</html>

