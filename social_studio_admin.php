<?php
/**
 * social_studio_admin.php — Painel do Social Media Studio 360 (Módulo 4 - Agência 360 IA)
 *
 * Gera Calendários Editoriais Mensais por Projeto, renderiza Cards e Carrosséis 1080x1350 com a
 * Identidade Visual do Projeto, roteiriza Reels, exporta PNGs em alta definição, colhe aprovação
 * estilo Feed do Instagram e publica/agenda via Meta Graph API!
 */

header('Content-Type: text/html; charset=utf-8');
session_start();

$allowedRoles = ['admin', 'manager', 'support', 'atendimento', 'vendedor', 'designer', 'developer'];
if (!isset($_SESSION['user_id']) || !in_array(($_SESSION['role'] ?? ''), $allowedRoles, true)) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';

if (!userHasPermission('agencia_360_social')) {
    header('Location: admin.php');
    exit;
}

try {
    $pdoChk = Database::getInstance()->getConnection();
    $stChk = $pdoChk->query("SELECT `value` FROM app_settings WHERE `key` = 'sidebar_hidden_items' LIMIT 1");
    $hiddenArr = json_decode((string)$stChk->fetchColumn(), true);
    if (is_array($hiddenArr) && in_array('agencia_360_social', $hiddenArr, true)) {
        header('Location: admin.php');
        exit;
    }
} catch (Throwable $e) {}
require_once __DIR__ . '/classes/Agency360Schema.php';
require_once __DIR__ . '/classes/AISocialService.php';

$pdo = Database::getInstance()->getConnection();
Agency360Schema::ensure($pdo);
$socialSvc = new AISocialService($pdo);
$projectsList = $socialSvc->listEligibleProjects();
$initialProjectId = isset($_GET['project_id']) ? (int)$_GET['project_id'] : (!empty($projectsList[0]['id']) ? (int)$projectsList[0]['id'] : 0);

$pageTitle = 'Social Media Studio 360 IA - SINTETICA';
$activeMenu = 'social_studio';

include __DIR__ . '/partials/admin_layout_start.php';
?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<?php include __DIR__ . '/partials/social_card_renderer_js.php'; ?>

<div class="p-4 sm:p-6 lg:p-8 max-w-7xl mx-auto space-y-6">

    <!-- Header -->
    <div class="bg-gradient-to-r from-slate-900 via-purple-950 to-indigo-950 text-white p-6 sm:p-8 rounded-3xl shadow-lg relative overflow-hidden">
        <div class="absolute -right-12 -top-12 w-64 h-64 bg-purple-500/20 rounded-full blur-3xl pointer-events-none"></div>
        <div class="relative z-10 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div class="flex items-start gap-4">
                <div class="w-14 h-14 rounded-2xl bg-purple-500/20 border border-purple-400/30 flex items-center justify-center text-2xl text-purple-300 shrink-0">
                    <i class="fas fa-photo-film"></i>
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="text-[11px] font-bold uppercase tracking-wider px-2.5 py-0.5 rounded-full bg-purple-500/30 text-purple-200 border border-purple-400/30">Agência 360 • Módulo 4</span>
                        <span class="text-[11px] font-bold uppercase tracking-wider px-2.5 py-0.5 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-400/30">Posts + Carrosséis + Reels + Meta API</span>
                    </div>
                    <h1 class="text-2xl sm:text-3xl font-extrabold mt-1">Social Media Studio 360</h1>
                    <p class="text-sm text-purple-100/80 mt-1">Planeje o calendário mensal a partir do Dossiê do Projeto, gere artes 1080x1350 com a marca do cliente, envie o Feed de Aprovação e agende no Instagram.</p>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2.5">
                <button type="button" onclick="openGuidelinesModal()" class="px-3.5 py-2.5 rounded-xl bg-white/10 hover:bg-white/20 border border-white/15 text-white text-xs sm:text-sm font-semibold transition flex items-center gap-2" title="Regras gerais de produção de conteúdo deste projeto">
                    <i class="fas fa-clipboard-list text-amber-300"></i>
                    <span>Diretrizes Gerais</span>
                </button>
                <button type="button" onclick="openAccountModal()" class="px-4 py-2.5 rounded-xl bg-white/10 hover:bg-white/20 border border-white/15 text-white text-xs sm:text-sm font-semibold transition flex items-center gap-2">
                    <i class="fab fa-instagram text-pink-400 text-base"></i>
                    <span id="btnAccountLabel">Conectar Instagram</span>
                </button>
                <button type="button" onclick="openGenerateCalendarModal()" class="px-5 py-2.5 rounded-xl bg-gradient-to-r from-purple-500 to-pink-500 hover:from-purple-400 hover:to-pink-400 text-white text-xs sm:text-sm font-extrabold shadow-lg transition flex items-center gap-2">
                    <i class="fas fa-wand-magic-sparkles"></i>
                    <span>Gerar Calendário Mensal IA</span>
                </button>
            </div>
        </div>

        <!-- Seletor de Projeto & Lote Mensal -->
        <div class="relative z-10 mt-6 pt-5 border-t border-white/10 grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
            <div class="md:col-span-6">
                <label class="block text-[11px] font-bold uppercase tracking-wider text-purple-200 mb-1">1. Projeto Selecionado</label>
                <select id="studioProjectSelect" onchange="loadStudioWorkspace()" class="w-full px-3.5 py-2.5 rounded-xl bg-slate-900/90 border border-white/20 text-white text-sm font-semibold outline-none">
                    <?php if (empty($projectsList)): ?>
                        <option value="0">Nenhum projeto ativo cadastrado</option>
                    <?php else: ?>
                        <?php foreach ($projectsList as $pr): ?>
                            <option value="<?= (int)$pr['id'] ?>" <?= (int)$pr['id'] === $initialProjectId ? 'selected' : '' ?>>
                                <?= htmlspecialchars($pr['client_name']) ?> — <?= htmlspecialchars($pr['name']) ?> (<?= htmlspecialchars($pr['project_type']) ?>)
                            </option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
            </div>
            <div class="md:col-span-4">
                <label class="block text-[11px] font-bold uppercase tracking-wider text-purple-200 mb-1">2. Calendário / Lote Mensal</label>
                <select id="studioBatchSelect" onchange="loadStudioWorkspace(this.value)" class="w-full px-3.5 py-2.5 rounded-xl bg-slate-900/90 border border-white/20 text-white text-sm outline-none">
                    <option value="">Carregando...</option>
                </select>
            </div>
            <div class="md:col-span-2 flex gap-2">
                <a id="btnOpenProjectLink" href="project_admin.php?project_id=<?= $initialProjectId ?>&tab=briefing" class="flex-1 py-2.5 px-3 rounded-xl bg-white/10 hover:bg-white/20 text-white text-xs font-semibold text-center transition">
                    <i class="fas fa-folder-open mr-1"></i>Ver Projeto
                </a>
            </div>
        </div>
    </div>

    <!-- KPIs -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm">
            <div class="text-xs font-bold uppercase text-gray-400">Posts no Projeto</div>
            <div id="socKpiTotal" class="text-3xl font-extrabold text-gray-900 mt-1">0</div>
            <div class="text-xs text-gray-500 mt-1">Cards, Carrosséis & Reels</div>
        </div>
        <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm">
            <div class="text-xs font-bold uppercase text-amber-500">Aguardando Cliente</div>
            <div id="socKpiAwaiting" class="text-3xl font-extrabold text-gray-900 mt-1">0</div>
            <div class="text-xs text-gray-500 mt-1">Em validação no link de Feed</div>
        </div>
        <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm">
            <div class="text-xs font-bold uppercase text-emerald-600">Aprovados / Agendados</div>
            <div id="socKpiApproved" class="text-3xl font-extrabold text-gray-900 mt-1">0</div>
            <div class="text-xs text-gray-500 mt-1">Prontos para disparo</div>
        </div>
        <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-sm">
            <div class="text-xs font-bold uppercase text-purple-600">Publicados</div>
            <div id="socKpiPublished" class="text-3xl font-extrabold text-gray-900 mt-1">0</div>
            <div class="text-xs text-gray-500 mt-1">Enviados via Meta Graph API</div>
        </div>
    </div>

    <!-- Barra do Lote Ativo (Estratégia + Envio para Aprovação) -->
    <div id="activeBatchBanner" class="hidden bg-white border border-purple-200 rounded-2xl p-5 shadow-sm flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div class="space-y-1 max-w-3xl">
            <div class="flex items-center gap-2 flex-wrap">
                <h2 id="batchBannerTitle" class="text-lg font-extrabold text-gray-900">Calendário</h2>
                <span id="batchBannerStatus" class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-purple-100 text-purple-800">Rascunho</span>
            </div>
            <p id="batchBannerStrategy" class="text-xs sm:text-sm text-gray-600 leading-relaxed"></p>
        </div>
        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <a id="btnPreviewFeedLink" href="#" target="_blank" class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold transition flex items-center gap-1.5">
                <i class="fas fa-mobile-screen-button text-purple-600"></i> Ver Feed de Aprovação
            </a>
            <button type="button" onclick="sendActiveBatchToClient()" class="px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow transition flex items-center gap-1.5">
                <i class="fab fa-whatsapp"></i> Enviar p/ Cliente Aprovar
            </button>
            <button type="button" onclick="deleteActiveBatch()" class="px-3 py-2.5 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-600 text-xs font-semibold transition" title="Excluir este lote">
                <i class="fas fa-trash"></i>
            </button>
        </div>
    </div>

    <!-- Barra de Filtros em 2 Níveis: 1) Rede Social  2) Tipo de Postagem dentro da Rede -->
    <div id="socialFilterBar" class="hidden bg-white border border-gray-200 rounded-2xl p-4 shadow-sm space-y-3">
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-[11px] font-extrabold uppercase tracking-wider text-gray-400 mr-1"><i class="fas fa-share-nodes mr-1"></i>Rede:</span>
            <div id="filterNetworkPills" class="flex flex-wrap items-center gap-1.5"></div>
        </div>
        <div class="flex flex-wrap items-center gap-2 pt-2 border-t border-gray-100">
            <span class="text-[11px] font-extrabold uppercase tracking-wider text-gray-400 mr-1"><i class="fas fa-layer-group mr-1"></i>Tipo na Rede:</span>
            <div id="filterFormatPills" class="flex flex-wrap items-center gap-1.5"></div>
        </div>
    </div>

    <!-- Grade de Posts do Lote -->
    <div id="socialPostsGrid" class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-6"></div>
</div>

<!-- Container invisível em alta definição (1080x1350) para exportação PNG via html2canvas -->
<div id="hdExportStage" style="position:fixed;left:-99999px;top:0;width:1080px;height:1350px;z-index:-1;"></div>

<!-- MODAL: GERAR CALENDÁRIO MENSAL IA -->
<div id="modalGenCalendar" class="hidden fixed inset-0 bg-black/60 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-xl w-full overflow-hidden shadow-2xl">
        <div class="bg-gradient-to-r from-purple-950 to-indigo-950 text-white px-6 py-4 flex items-center justify-between">
            <h3 class="text-base font-bold"><i class="fas fa-wand-magic-sparkles text-purple-300 mr-2"></i>Gerar Calendário Editorial Mensal com IA</h3>
            <button type="button" onclick="document.getElementById('modalGenCalendar').classList.add('hidden')" class="text-white/70 hover:text-white"><i class="fas fa-times"></i></button>
        </div>
        <form onsubmit="submitGenerateCalendar(event)" class="p-6 space-y-4">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Rede Social</label>
                    <select id="genPlatform" onchange="onGenPlatformChange(this.value)" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm bg-white font-semibold">
                        <option value="instagram" selected>📸 Instagram</option>
                        <option value="facebook">📘 Facebook</option>
                        <option value="tiktok">🎵 TikTok</option>
                        <option value="linkedin">💼 LinkedIn</option>
                        <option value="youtube">▶️ YouTube Shorts</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Mês de Referência</label>
                    <input type="month" id="genRefMonth" value="<?= date('Y-m') ?>" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm" required>
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Quantidade de Publicações</label>
                    <select id="genPostsQty" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm bg-white">
                        <option value="4">4 Posts (1 por semana — Teste rápido)</option>
                        <option value="8" selected>8 Posts (2 por semana — Essencial)</option>
                        <option value="12">12 Posts (3 por semana — Crescimento)</option>
                        <option value="16">16 Posts (4 por semana — Intensivo)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Estilo Visual Padrão dos Cards</label>
                    <select id="genVisualTpl" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm bg-white">
                        <option value="modern_dark">🌙 Dark Premium (Com cores da marca)</option>
                        <option value="clean_authority">☀️ Clean Corporativo Claro</option>
                        <option value="bold_gradient">⚡ Gradiente Vibrante da Marca</option>
                        <option value="editorial_minimal">💎 Editorial Minimalista</option>
                    </select>
                </div>
                <div class="sm:col-span-2">
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1.5">Tipos de Postagem dentro desta Rede</label>
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2" id="genFormatsBox">
                        <label class="flex items-center gap-2 p-2.5 rounded-xl border border-gray-200 bg-gray-50 text-xs font-semibold cursor-pointer">
                            <input type="checkbox" name="gen_formats" value="single_card" checked class="rounded text-purple-600"> Feed / Único
                        </label>
                        <label class="flex items-center gap-2 p-2.5 rounded-xl border border-gray-200 bg-gray-50 text-xs font-semibold cursor-pointer">
                            <input type="checkbox" name="gen_formats" value="carousel" checked class="rounded text-purple-600"> Carrossel
                        </label>
                        <label class="flex items-center gap-2 p-2.5 rounded-xl border border-gray-200 bg-gray-50 text-xs font-semibold cursor-pointer">
                            <input type="checkbox" name="gen_formats" value="reels_script" checked class="rounded text-purple-600"> Reels / Vídeo
                        </label>
                        <label class="flex items-center gap-2 p-2.5 rounded-xl border border-gray-200 bg-gray-50 text-xs font-semibold cursor-pointer">
                            <input type="checkbox" name="gen_formats" value="story" class="rounded text-purple-600"> Story
                        </label>
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Horário Padrão de Agendamento</label>
                    <input type="time" id="genDefaultTime" value="18:00" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm">
                </div>
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Foco / Campanha Específica deste Mês <span class="font-normal text-gray-400">(Opcional)</span></label>
                <textarea id="genCampaignFocus" rows="3" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-purple-500 outline-none" placeholder="Ex: Focar na venda do pacote anual, quebrar objeção de preço e destacar atendimento pelo WhatsApp..."></textarea>
            </div>
            <div class="flex justify-end gap-2 pt-2 border-t border-gray-100">
                <button type="button" onclick="document.getElementById('modalGenCalendar').classList.add('hidden')" class="px-4 py-2 rounded-xl text-sm text-gray-600 hover:bg-gray-100">Cancelar</button>
                <button type="submit" class="px-5 py-2.5 rounded-xl bg-purple-600 hover:bg-purple-700 text-white text-sm font-bold shadow">
                    <i class="fas fa-bolt mr-1"></i>Criar Pauta, Cards & Roteiros
                </button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: EDITAR POST MANUALMENTE -->
<div id="modalEditPost" class="hidden fixed inset-0 bg-black/60 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-3xl w-full max-h-[92vh] flex flex-col overflow-hidden shadow-2xl">
        <div class="bg-slate-900 text-white px-6 py-4 flex items-center justify-between">
            <h3 class="text-base font-bold"><i class="fas fa-pen-to-square text-purple-400 mr-2"></i>Editar Conteúdo, Slides & Agendamento</h3>
            <button type="button" onclick="document.getElementById('modalEditPost').classList.add('hidden')" class="text-white/70 hover:text-white"><i class="fas fa-times"></i></button>
        </div>
        <form onsubmit="saveEditedPost(event)" class="flex-1 overflow-y-auto p-6 space-y-4">
            <input type="hidden" id="editPostId">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Tema Interno</label>
                    <input type="text" id="editPostTheme" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Data/Hora de Publicação</label>
                    <input type="datetime-local" id="editPostSched" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Rede Social</label>
                    <select id="editPostPlatform" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm bg-white">
                        <option value="instagram">Instagram</option>
                        <option value="facebook">Facebook</option>
                        <option value="tiktok">TikTok</option>
                        <option value="linkedin">LinkedIn</option>
                        <option value="youtube">YouTube Shorts</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Tipo de Postagem</label>
                    <select id="editPostFormat" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm bg-white">
                        <option value="single_card">Feed / Post Único</option>
                        <option value="carousel">Carrossel</option>
                        <option value="reels_script">Reels / Vídeo</option>
                        <option value="story">Story</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Template Visual</label>
                    <select id="editPostTpl" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm bg-white">
                        <option value="modern_dark">Dark Premium</option>
                        <option value="clean_authority">Clean Claro</option>
                        <option value="bold_gradient">Gradiente Vibrante</option>
                        <option value="editorial_minimal">Editorial Minimalista</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">URL do Vídeo (.mp4) <span class="font-normal text-gray-400">(Opcional)</span></label>
                    <input type="url" id="editPostVideoUrl" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs font-mono" placeholder="https://.../video.mp4">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-gray-600 uppercase mb-2">Slides da Arte</label>
                <div id="editSlidesContainer" class="space-y-2.5"></div>
            </div>

            <div>
                <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Legenda Completa</label>
                <textarea id="editPostCaption" rows="5" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm"></textarea>
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Hashtags</label>
                <input type="text" id="editPostHashtags" class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-xs text-blue-700">
            </div>
            <div class="bg-amber-50/70 border border-amber-200 rounded-xl p-3.5">
                <label class="block text-xs font-bold text-amber-900 uppercase mb-1"><i class="fas fa-lock mr-1"></i>Anotações & Instruções de Produção deste Post (Visível só para a Equipe)</label>
                <textarea id="editPostProdNotes" rows="3" class="w-full px-3 py-2 bg-white border border-amber-200 rounded-lg text-xs text-gray-800" placeholder="Ex: Pedir foto da equipe de jaleco azul; gravar Reels com a Dra. Ana na terça; usar vídeo da pasta do Drive..."></textarea>
            </div>

            <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
                <button type="button" onclick="document.getElementById('modalEditPost').classList.add('hidden')" class="px-4 py-2 rounded-xl text-sm text-gray-600 hover:bg-gray-100">Cancelar</button>
                <button type="submit" class="px-5 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-sm font-bold shadow">Salvar Alterações</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: CONECTAR CONTA INSTAGRAM / META GRAPH API -->
<div id="modalSocialAccount" class="hidden fixed inset-0 bg-black/60 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-lg w-full overflow-hidden shadow-2xl">
        <div class="bg-gradient-to-r from-pink-600 to-purple-700 text-white px-6 py-4 flex items-center justify-between">
            <h3 class="text-base font-bold"><i class="fab fa-instagram mr-2"></i>Conectar Conta Instagram Business (Meta API)</h3>
            <button type="button" onclick="document.getElementById('modalSocialAccount').classList.add('hidden')" class="text-white/70 hover:text-white"><i class="fas fa-times"></i></button>
        </div>
        <form onsubmit="submitSocialAccount(event)" class="p-6 space-y-4">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Nome do Perfil</label>
                    <input type="text" id="accNameInput" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm" placeholder="Ex: Clínica Sorriso">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1">@Handle do Instagram</label>
                    <input type="text" id="accHandleInput" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm" placeholder="@clinicasorriso" required>
                </div>
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Instagram Business Account ID (`ig_user_id`)</label>
                <input type="text" id="accIgIdInput" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono" placeholder="Ex: 17841405822304914">
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Access Token de Longa Duração (Meta Graph API)</label>
                <textarea id="accTokenInput" rows="3" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs font-mono" placeholder="EAAG... (Deixe em branco para manter o token já salvo)"></textarea>
                <p class="text-[11px] text-gray-400 mt-1">Permissões requeridas no App Meta: <code>instagram_basic</code>, <code>instagram_content_publish</code> e <code>pages_read_engagement</code>.</p>
            </div>
            <div class="flex justify-end gap-2 pt-2 border-t border-gray-100">
                <button type="button" onclick="document.getElementById('modalSocialAccount').classList.add('hidden')" class="px-4 py-2 rounded-xl text-sm text-gray-600 hover:bg-gray-100">Fechar</button>
                <button type="submit" class="px-5 py-2.5 rounded-xl bg-purple-600 hover:bg-purple-700 text-white text-sm font-bold shadow">Salvar Conexão</button>
            </div>
        </form>
    </div>
</div>

<script>
let studioState = {
    project: null,
    brand_kit: {},
    accounts: [],
    batches: [],
    active_batch_id: 0,
    posts: [],
    slideIndexes: {},
    filterPlatform: 'all',
    filterFormat: 'all',
    viewModes: {} // postId -> 'video' | 'cover'
};

const NETWORK_META = {
    all:       { label: 'Todas as Redes', icon: 'fas fa-globe',      cls: 'bg-slate-900 text-white', pillCls: 'bg-slate-100 text-slate-700' },
    instagram: { label: 'Instagram',      icon: 'fab fa-instagram',  cls: 'bg-gradient-to-r from-pink-600 to-purple-600 text-white', pillCls: 'bg-pink-50 text-pink-700 border-pink-200' },
    facebook:  { label: 'Facebook',       icon: 'fab fa-facebook-f', cls: 'bg-blue-600 text-white',    pillCls: 'bg-blue-50 text-blue-700 border-blue-200' },
    tiktok:    { label: 'TikTok',         icon: 'fab fa-tiktok',     cls: 'bg-slate-900 text-white',   pillCls: 'bg-slate-100 text-slate-900 border-slate-300' },
    linkedin:  { label: 'LinkedIn',       icon: 'fab fa-linkedin-in',cls: 'bg-sky-700 text-white',     pillCls: 'bg-sky-50 text-sky-800 border-sky-200' },
    youtube:   { label: 'YouTube',        icon: 'fab fa-youtube',    cls: 'bg-red-600 text-white',     pillCls: 'bg-red-50 text-red-700 border-red-200' }
};

const FORMAT_META_BY_NET = {
    single_card:  { icon: 'fa-square',       label: 'Feed / Post Único' },
    carousel:     { icon: 'fa-layer-group',  label: 'Carrossel' },
    reels_script: { icon: 'fa-clapperboard', label: 'Reels / Vídeo' },
    story:        { icon: 'fa-mobile-screen',label: 'Story (9:16)' }
};

function escHtml(s) {
    return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

async function loadStudioWorkspace(batchId = '') {
    const projectId = Number(document.getElementById('studioProjectSelect')?.value || 0);
    if (!projectId) return;

    document.getElementById('btnOpenProjectLink').href = `project_admin.php?project_id=${projectId}&tab=briefing`;
    const grid = document.getElementById('socialPostsGrid');
    grid.innerHTML = `<div class="col-span-full text-center py-12 text-gray-400"><i class="fas fa-spinner fa-spin text-2xl mb-2"></i><p>Carregando estúdio do projeto...</p></div>`;

    try {
        const url = `api_social_studio.php?action=get_workspace&project_id=${projectId}` + (batchId ? `&batch_id=${batchId}` : '');
        const res = await fetch(url);
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.message || 'Falha ao carregar estúdio');

        studioState = { ...studioState, ...data, slideIndexes: {} };
        renderWorkspaceUI();
    } catch (err) {
        grid.innerHTML = `<div class="col-span-full bg-rose-50 border border-rose-200 rounded-2xl p-6 text-center text-rose-700 text-sm">${escHtml(err.message)}</div>`;
    }
}

function renderWorkspaceUI() {
    // KPIs
    const k = studioState.kpis || {};
    document.getElementById('socKpiTotal').textContent = k.total || 0;
    document.getElementById('socKpiAwaiting').textContent = k.awaiting || 0;
    document.getElementById('socKpiApproved').textContent = k.approved_or_sched || 0;
    document.getElementById('socKpiPublished').textContent = k.published || 0;

    // Account button
    const acc = (studioState.accounts || [])[0];
    document.getElementById('btnAccountLabel').textContent = acc
        ? `${acc.account_handle} ${acc.has_token ? '• API Ativa' : '• Sem Token'}`
        : 'Conectar Instagram';

    // Batch select
    const bSelect = document.getElementById('studioBatchSelect');
    const batches = studioState.batches || [];
    if (!batches.length) {
        bSelect.innerHTML = '<option value="">Nenhum calendário gerado ainda</option>';
        document.getElementById('activeBatchBanner').classList.add('hidden');
        document.getElementById('socialPostsGrid').innerHTML = `
            <div class="col-span-full bg-white border-2 border-dashed border-purple-200 rounded-3xl p-12 text-center space-y-3">
                <div class="w-16 h-16 rounded-2xl bg-purple-50 text-purple-600 flex items-center justify-center text-2xl mx-auto">
                    <i class="fas fa-calendar-plus"></i>
                </div>
                <h3 class="text-lg font-extrabold text-gray-900">Pronto para criar o Calendário Editorial deste Projeto!</h3>
                <p class="text-sm text-gray-500 max-w-lg mx-auto">Clique em <strong>"Gerar Calendário Mensal IA"</strong> no topo para criar automaticamente Posts Estáticos, Carrosséis de 5 slides e Roteiros de Reels com a identidade visual do cliente.</p>
                <button type="button" onclick="openGenerateCalendarModal()" class="px-6 py-3 rounded-xl bg-purple-600 hover:bg-purple-700 text-white font-bold text-sm shadow">
                    <i class="fas fa-wand-magic-sparkles mr-1.5"></i>Gerar Primeiro Calendário Agora
                </button>
            </div>
        `;
        return;
    }

    bSelect.innerHTML = batches.map(b => `
        <option value="${b.id}" ${Number(b.id) === Number(studioState.active_batch_id) ? 'selected' : ''}>
            ${escHtml(b.title)} (${b.approved_posts || 0}/${b.total_posts || 0} aprovados)
        </option>
    `).join('');

    const activeBatch = batches.find(b => Number(b.id) === Number(studioState.active_batch_id)) || batches[0];
    const banner = document.getElementById('activeBatchBanner');
    if (activeBatch && banner) {
        banner.classList.remove('hidden');
        document.getElementById('batchBannerTitle').textContent = activeBatch.title;
        document.getElementById('batchBannerStrategy').textContent = activeBatch.strategy_summary || '';
        document.getElementById('btnPreviewFeedLink').href = activeBatch.approval_url;
        const stLabels = {
            draft: 'Rascunho Interno',
            awaiting_client: 'Aguardando Cliente',
            changes_requested: 'Ajustes Solicitados',
            approved: '100% Aprovado',
            scheduled: 'Agendado'
        };
        document.getElementById('batchBannerStatus').textContent = stLabels[activeBatch.status] || activeBatch.status;
    }

    renderFilterBars();
    renderPostsCards();
}

function renderFilterBars() {
    const bar = document.getElementById('socialFilterBar');
    const posts = studioState.posts || [];
    if (!bar) return;
    if (!posts.length) {
        bar.classList.add('hidden');
        return;
    }
    bar.classList.remove('hidden');

    // Nível 1: Contagem por Rede Social
    const netCounts = { all: posts.length };
    posts.forEach(p => {
        const net = p.platform || 'instagram';
        netCounts[net] = (netCounts[net] || 0) + 1;
    });

    const netOrder = ['all', 'instagram', 'facebook', 'tiktok', 'linkedin', 'youtube'].filter(k => k === 'all' || netCounts[k]);
    if (studioState.filterPlatform !== 'all' && !netCounts[studioState.filterPlatform]) {
        studioState.filterPlatform = 'all';
    }

    document.getElementById('filterNetworkPills').innerHTML = netOrder.map(net => {
        const m = NETWORK_META[net] || NETWORK_META.instagram;
        const active = studioState.filterPlatform === net;
        return `
            <button type="button" onclick="setStudioFilter('platform', '${net}')"
                    class="px-3 py-1.5 rounded-full text-xs font-bold transition flex items-center gap-1.5 border ${active ? m.cls + ' border-transparent shadow-sm' : 'bg-gray-50 hover:bg-gray-100 text-gray-700 border-gray-200'}">
                <i class="${m.icon}"></i>
                <span>${m.label}</span>
                <span class="px-1.5 py-0.2 rounded-full text-[10px] ${active ? 'bg-white/20 text-white' : 'bg-gray-200 text-gray-700'}">${netCounts[net] || 0}</span>
            </button>
        `;
    }).join('');

    // Nível 2: Tipos de Postagem dentro da Rede selecionada
    const netPosts = studioState.filterPlatform === 'all'
        ? posts
        : posts.filter(p => (p.platform || 'instagram') === studioState.filterPlatform);

    const fmtCounts = { all: netPosts.length };
    netPosts.forEach(p => {
        const f = p.post_format || 'single_card';
        fmtCounts[f] = (fmtCounts[f] || 0) + 1;
    });

    const fmtOrder = ['all', 'single_card', 'carousel', 'reels_script', 'story'].filter(k => k === 'all' || fmtCounts[k]);
    if (studioState.filterFormat !== 'all' && !fmtCounts[studioState.filterFormat]) {
        studioState.filterFormat = 'all';
    }

    document.getElementById('filterFormatPills').innerHTML = fmtOrder.map(fmt => {
        const active = studioState.filterFormat === fmt;
        const fm = FORMAT_META_BY_NET[fmt] || { icon: 'fa-border-all', label: 'Todos os Tipos' };
        return `
            <button type="button" onclick="setStudioFilter('format', '${fmt}')"
                    class="px-3 py-1 rounded-full text-xs font-semibold transition flex items-center gap-1.5 border ${active ? 'bg-purple-600 text-white border-purple-600 shadow-sm' : 'bg-white hover:bg-purple-50 text-gray-600 border-gray-200'}">
                <i class="fas ${fm.icon} text-[11px]"></i>
                <span>${fmt === 'all' ? 'Todos' : fm.label}</span>
                <span class="text-[10px] opacity-80">(${fmtCounts[fmt] || 0})</span>
            </button>
        `;
    }).join('');
}

window.setStudioFilter = function(kind, val) {
    if (kind === 'platform') {
        studioState.filterPlatform = val;
        studioState.filterFormat = 'all';
    } else {
        studioState.filterFormat = val;
    }
    renderFilterBars();
    renderPostsCards();
};

function renderPostsCards() {
    const grid = document.getElementById('socialPostsGrid');
    const allPosts = studioState.posts || [];
    const posts = allPosts.filter(p => {
        const okNet = studioState.filterPlatform === 'all' || (p.platform || 'instagram') === studioState.filterPlatform;
        const okFmt = studioState.filterFormat === 'all' || (p.post_format || 'single_card') === studioState.filterFormat;
        return okNet && okFmt;
    });
    if (!posts.length) {
        grid.innerHTML = `<p class="col-span-full text-center py-8 text-gray-400">Nenhum post encontrado para este filtro.</p>`;
        return;
    }

    const fmtBadge = {
        single_card:  { icon: 'fa-square',      label: 'Post Único' },
        carousel:     { icon: 'fa-layer-group', label: 'Carrossel' },
        reels_script: { icon: 'fa-clapperboard', label: 'Reels + Roteiro' },
        story:        { icon: 'fa-mobile',      label: 'Story' }
    };
    const statusStyle = {
        draft:             { label: 'Rascunho',           cls: 'bg-gray-100 text-gray-700' },
        awaiting_client:   { label: 'Com o Cliente',      cls: 'bg-amber-100 text-amber-800' },
        changes_requested: { label: 'Pediu Ajuste',       cls: 'bg-rose-100 text-rose-800' },
        approved:          { label: 'Aprovado',           cls: 'bg-emerald-100 text-emerald-800' },
        scheduled:         { label: 'Agendado c/ PNG',    cls: 'bg-blue-100 text-blue-800' },
        published:         { label: 'Publicado ✓',        cls: 'bg-purple-100 text-purple-800' },
        failed:            { label: 'Falha Publicação',   cls: 'bg-red-100 text-red-800' }
    };

    grid.innerHTML = posts.map(post => {
        const curSlide = studioState.slideIndexes[post.id] || 0;
        const totalSlides = (post.slides || []).length;
        const activeSlideObj = (post.slides && post.slides[curSlide]) ? post.slides[curSlide] : {};
        const activeLayout = window.resolveSocialSlideLayout ? window.resolveSocialSlideLayout(post, activeSlideObj, curSlide) : 'hero_photo_cinema';
        const netMeta = NETWORK_META[post.platform || 'instagram'] || NETWORK_META.instagram;
        const fb = fmtBadge[post.post_format] || fmtBadge.single_card;
        const st = statusStyle[post.status] || statusStyle.draft;
        const hasPngs = Array.isArray(post.rendered_images) && post.rendered_images.length > 0;
        const hasVideo = Boolean(post.video_url && String(post.video_url).trim() !== '');
        const isVideoType = post.post_format === 'reels_script' || post.post_format === 'story' || post.platform === 'tiktok' || post.platform === 'youtube' || hasVideo;
        const viewMode = studioState.viewModes[post.id] || (hasVideo ? 'video' : 'cover');
        const schedStr = post.scheduled_at ? new Date(post.scheduled_at.replace(' ', 'T')).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' }) : '-';

        const layoutOptionsHtml = Object.entries(window.SOCIAL_LAYOUT_LABELS || {}).map(([val, lbl]) =>
            `<option value="${val}" ${val === activeLayout ? 'selected' : ''}>${lbl}</option>`
        ).join('');

        let reelsDrawerHtml = '';
        if (post.post_format === 'reels_script' && post.reels_script) {
            const rs = post.reels_script;
            const scenesHtml = (rs.scenes || []).map(sc => `
                <div class="bg-slate-800/80 rounded-lg p-2.5 text-xs space-y-0.5">
                    <span class="font-bold text-purple-300">${escHtml(sc.time || '')}</span> — <span class="text-slate-300">${escHtml(sc.visual || '')}</span>
                    <p class="text-white font-medium mt-1">🗣️ "${escHtml(sc.spoken || '')}"</p>
                </div>
            `).join('');
            reelsDrawerHtml = `
                <details class="bg-slate-900 text-white rounded-xl p-3 text-xs">
                    <summary class="cursor-pointer font-bold text-purple-300 flex items-center justify-between">
                        <span><i class="fas fa-film mr-1.5"></i>Ver Roteiro Completo do Reels</span>
                        <i class="fas fa-chevron-down text-[10px]"></i>
                    </summary>
                    <div class="mt-3 space-y-2 border-t border-white/10 pt-2.5">
                        <p><strong class="text-emerald-300">Gancho 3s:</strong> ${escHtml(rs.hook_3s || '')}</p>
                        ${scenesHtml}
                    </div>
                </details>
            `;
        }

        return `
            <div class="bg-white border border-gray-200 rounded-2xl overflow-hidden shadow-sm hover:shadow-lg transition flex flex-col">
                <!-- Header do Card -->
                <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between gap-2">
                    <div class="flex items-center gap-1.5 min-w-0 flex-wrap">
                        <span class="px-2 py-0.5 rounded-md border text-[11px] font-bold shrink-0 ${netMeta.pillCls}">
                            <i class="${netMeta.icon} mr-1"></i>${netMeta.label}
                        </span>
                        <span class="px-2 py-0.5 rounded-md bg-purple-50 text-purple-700 text-[11px] font-bold shrink-0">
                            <i class="fas ${fb.icon} mr-1"></i>${fb.label}
                        </span>
                        <span class="text-[11px] text-gray-500 truncate"><i class="far fa-clock mr-1"></i>${schedStr}</span>
                    </div>
                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold shrink-0 ${st.cls}">${st.label}</span>
                </div>

                <!-- Preview Visual (Player de Vídeo Real quando existir, ou Capa/Carrossel 4:5) -->
                <div class="relative w-full aspect-[4/5] bg-slate-950 overflow-hidden group">
                    ${hasVideo && viewMode === 'video' ? `
                        <video src="${escHtml(post.video_url)}" controls playsinline preload="metadata" class="w-full h-full object-contain bg-black"></video>
                    ` : `
                        <div id="cardArt_${post.id}" class="w-full h-full">
                            ${window.renderSocialSlideHtml(post, curSlide, studioState.brand_kit)}
                        </div>
                    `}

                    <!-- Botões Flutuantes de Vídeo / Simulador de Roteiro -->
                    ${hasVideo ? `
                        <div class="absolute top-2.5 right-2.5 z-20 flex items-center gap-1 bg-slate-950/85 backdrop-blur-md border border-white/15 rounded-full p-1 shadow-lg">
                            <button type="button" onclick="setPostViewMode(${post.id}, 'video')" class="px-2.5 py-0.5 rounded-full text-[10px] font-bold transition ${viewMode === 'video' ? 'bg-pink-600 text-white' : 'text-slate-300 hover:text-white'}">
                                <i class="fas fa-play mr-1"></i>Vídeo
                            </button>
                            <button type="button" onclick="setPostViewMode(${post.id}, 'cover')" class="px-2.5 py-0.5 rounded-full text-[10px] font-bold transition ${viewMode === 'cover' ? 'bg-purple-600 text-white' : 'text-slate-300 hover:text-white'}">
                                <i class="fas fa-image mr-1"></i>Capa
                            </button>
                        </div>
                    ` : (post.post_format === 'reels_script' && post.reels_script ? `
                        <button type="button" onclick="openReelsSimulator(${post.id})"
                                class="absolute top-2.5 right-2.5 z-20 px-3 py-1 rounded-full bg-pink-600/95 hover:bg-pink-500 text-white text-[11px] font-extrabold shadow-lg backdrop-blur-md flex items-center gap-1.5 transition">
                            <i class="fas fa-play"></i> Simular Vídeo
                        </button>
                    ` : '')}

                    <!-- Overlay de carregamento da Foto IA / Upload -->
                    <div id="slideBusy_${post.id}" class="hidden absolute inset-0 bg-slate-950/80 backdrop-blur-sm z-20 flex flex-col items-center justify-center text-white p-4 text-center">
                        <i class="fas fa-wand-magic-sparkles fa-spin text-2xl text-purple-400 mb-2"></i>
                        <p class="text-xs font-bold" id="slideBusyMsg_${post.id}">Gerando fotografia hiper-realista com IA...</p>
                    </div>

                    ${totalSlides > 1 && !(hasVideo && viewMode === 'video') ? `
                    <button type="button" onclick="changeSlide(${post.id}, -1)" class="absolute left-2.5 top-1/2 -translate-y-1/2 w-8 h-8 rounded-full bg-black/60 hover:bg-black/80 text-white flex items-center justify-center text-xs transition z-10">
                        <i class="fas fa-chevron-left"></i>
                    </button>
                    <button type="button" onclick="changeSlide(${post.id}, 1)" class="absolute right-2.5 top-1/2 -translate-y-1/2 w-8 h-8 rounded-full bg-black/60 hover:bg-black/80 text-white flex items-center justify-center text-xs transition z-10">
                        <i class="fas fa-chevron-right"></i>
                    </button>
                    ` : ''}
                </div>

                <!-- Barra Criativa Rápida do Slide (Layout + Foto IA + Upload Foto/Vídeo) -->
                <div class="px-3 py-2 bg-slate-900 border-b border-slate-800 flex flex-wrap items-center justify-between gap-1.5">
                    <select id="layoutSel_${post.id}" onchange="quickChangeSlideLayout(${post.id}, this.value)"
                            class="bg-slate-800 text-slate-100 border border-slate-700 rounded-lg px-2 py-1 text-[11px] font-semibold outline-none focus:border-purple-400 flex-1 min-w-[130px]"
                            title="Trocar design/mockup deste slide">
                        ${layoutOptionsHtml}
                    </select>
                    <div class="flex items-center gap-1 flex-wrap">
                        <button type="button" onclick="generateAiPhotoForCurrentSlide(${post.id}, false)"
                                class="px-2 py-1 rounded-lg bg-purple-600 hover:bg-purple-500 text-white text-[11px] font-bold transition flex items-center gap-1"
                                title="Gerar fotografia exclusiva hiper-realista com IA para este slide">
                            <i class="fas fa-camera-retro"></i> Foto IA
                        </button>
                        <button type="button" onclick="generateAiPhotoForCurrentSlide(${post.id}, true)"
                                class="px-2 py-1 rounded-lg bg-slate-800 hover:bg-slate-700 text-purple-300 text-[11px] font-bold transition"
                                title="Descrever cena personalizada para a Foto IA">
                            <i class="fas fa-sliders"></i>
                        </button>
                        <label class="px-2 py-1 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-200 text-[11px] font-bold transition cursor-pointer flex items-center gap-1"
                               title="Enviar foto real do cliente, equipe, produto ou print">
                            <i class="fas fa-upload"></i> Foto
                            <input type="file" accept="image/png,image/jpeg,image/webp" class="hidden" onchange="uploadCustomSlidePhoto(${post.id}, this)">
                        </label>
                        ${isVideoType ? `
                        <label class="px-2 py-1 rounded-lg ${hasVideo ? 'bg-emerald-600 hover:bg-emerald-500' : 'bg-pink-600 hover:bg-pink-500'} text-white text-[11px] font-bold transition cursor-pointer flex items-center gap-1"
                               title="Subir arquivo de vídeo (.mp4, .mov, .webm) para assistir e publicar">
                            <i class="fas fa-video"></i> ${hasVideo ? 'Trocar Vídeo' : 'Subir Vídeo'}
                            <input type="file" accept="video/mp4,video/quicktime,video/webm,.mp4,.mov,.webm" class="hidden" onchange="uploadPostVideoFile(${post.id}, this)">
                        </label>
                        ` : ''}
                    </div>
                </div>

                <!-- Corpo: Feedback do Cliente + Roteiro Reels + Legenda -->
                <div class="p-4 flex-1 flex flex-col justify-between space-y-3">
                    <div class="space-y-2.5">
                        <h4 class="font-bold text-sm text-gray-900 leading-snug">${escHtml(post.theme_title)}</h4>

                        ${post.status === 'changes_requested' && post.client_feedback ? `
                        <div class="bg-rose-50 border border-rose-200 rounded-xl p-3 text-xs text-rose-900 space-y-2">
                            <p><strong><i class="fas fa-comment-dots mr-1"></i>Ajuste pedido pelo cliente:</strong> "${escHtml(post.client_feedback)}"</p>
                            <button type="button" onclick="revisePostWithAiPrompt(${post.id}, ${JSON.stringify(post.client_feedback).replace(/"/g, '&quot;')})" class="w-full py-1.5 rounded-lg bg-rose-600 hover:bg-rose-700 text-white font-bold text-xs transition">
                                <i class="fas fa-bolt mr-1"></i>Aplicar Pedido do Cliente com IA
                            </button>
                        </div>
                        ` : ''}

                        ${reelsDrawerHtml}

                        <div class="bg-gray-50 border border-gray-100 rounded-xl p-3 max-h-28 overflow-y-auto text-xs text-gray-700 whitespace-pre-wrap leading-relaxed">${escHtml(post.caption)}
${post.hashtags ? `\n<span class="text-blue-600 font-medium">${escHtml(post.hashtags)}</span>` : ''}</div>

                        <!-- Bloco Interno de Anotações & Instrução de Produção deste Post (Oculto do Cliente) -->
                        <div class="bg-amber-50/80 border border-amber-200/90 rounded-xl p-2.5 space-y-1.5">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-[11px] font-extrabold text-amber-900 flex items-center gap-1">
                                    <i class="fas fa-sticky-note text-amber-600"></i> Instrução / Nota de Produção (Interno)
                                </span>
                                <button type="button" onclick="saveQuickPostNote(${post.id}, this)" class="px-2 py-0.5 rounded bg-amber-600 hover:bg-amber-700 text-white text-[10px] font-bold transition">
                                    Salvar
                                </button>
                            </div>
                            <textarea id="prodNote_${post.id}" rows="2"
                                      placeholder="Como proceder neste post? Ex: pedir foto real X, gravar com fulano, referência de edição..."
                                      class="w-full bg-white/90 border border-amber-200 rounded-lg px-2.5 py-1.5 text-xs text-gray-800 outline-none focus:border-amber-500 resize-y">${escHtml(post.production_notes || '')}</textarea>
                        </div>
                    </div>

                    <!-- Botões de Ação do Post -->
                    <div class="pt-2 border-t border-gray-100 space-y-2">
                        <div class="grid grid-cols-3 gap-1.5">
                            <button type="button" onclick="openEditPostModal(${post.id})" class="py-2 px-2 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-800 text-xs font-semibold transition">
                                <i class="fas fa-pen mr-1"></i>Editar
                            </button>
                            <button type="button" onclick="revisePostWithAiPrompt(${post.id})" class="py-2 px-2 rounded-lg bg-purple-50 hover:bg-purple-100 text-purple-700 text-xs font-semibold transition">
                                <i class="fas fa-wand-magic-sparkles mr-1"></i>IA
                            </button>
                            <button type="button" onclick="exportAndSavePostPngs(${post.id}, this)" class="py-2 px-2 rounded-lg ${hasPngs ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-blue-50 text-blue-700'} hover:opacity-90 text-xs font-semibold transition" title="Renderizar slides em 1080x1350 PNG e salvar no cofre">
                                <i class="fas ${hasPngs ? 'fa-check-circle' : 'fa-download'} mr-1"></i>${hasPngs ? 'PNG OK' : 'PNG HD'}
                            </button>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <button type="button" onclick="publishPostNow(${post.id}, this)" class="flex-1 py-2 px-3 rounded-lg bg-gradient-to-r from-pink-600 to-purple-600 hover:from-pink-500 hover:to-purple-500 text-white text-xs font-bold shadow-sm transition">
                                <i class="fab fa-instagram mr-1"></i>Publicar Agora
                            </button>
                            <button type="button" onclick="deletePost(${post.id})" class="py-2 px-2.5 rounded-lg bg-red-50 hover:bg-red-100 text-red-600 text-xs transition" title="Excluir post">
                                <i class="fas fa-trash"></i>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        `;
    }).join('');
}

window.changeSlide = function(postId, delta) {
    const post = (studioState.posts || []).find(p => Number(p.id) === Number(postId));
    if (!post || !post.slides) return;
    const total = post.slides.length;
    const cur = studioState.slideIndexes[postId] || 0;
    const next = (cur + delta + total) % total;
    studioState.slideIndexes[postId] = next;
    const el = document.getElementById(`cardArt_${postId}`);
    if (el) {
        el.innerHTML = window.renderSocialSlideHtml(post, next, studioState.brand_kit);
    }
    const sel = document.getElementById(`layoutSel_${postId}`);
    if (sel && window.resolveSocialSlideLayout) {
        sel.value = window.resolveSocialSlideLayout(post, post.slides[next] || {}, next);
    }
};

window.quickChangeSlideLayout = async function(postId, layoutType) {
    const post = (studioState.posts || []).find(p => Number(p.id) === Number(postId));
    if (!post) return;
    const slideIndex = studioState.slideIndexes[postId] || 0;
    if (post.slides && post.slides[slideIndex]) {
        post.slides[slideIndex].layout_type = layoutType;
        const el = document.getElementById(`cardArt_${postId}`);
        if (el) el.innerHTML = window.renderSocialSlideHtml(post, slideIndex, studioState.brand_kit);
    }
    try {
        const res = await fetch('api_social_studio.php?action=change_slide_layout', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ post_id: postId, slide_index: slideIndex, layout_type: layoutType })
        });
        const data = await res.json();
        if (data && data.success && data.post) {
            const idx = studioState.posts.findIndex(p => Number(p.id) === Number(postId));
            if (idx >= 0) studioState.posts[idx] = data.post;
        }
    } catch (e) {
        console.error('Erro ao salvar layout do slide:', e);
    }
};

window.generateAiPhotoForCurrentSlide = async function(postId, askCustomPrompt = false) {
    const post = (studioState.posts || []).find(p => Number(p.id) === Number(postId));
    if (!post) return;
    const slideIndex = studioState.slideIndexes[postId] || 0;
    const curSlide = (post.slides && post.slides[slideIndex]) ? post.slides[slideIndex] : {};

    let customPrompt = '';
    if (askCustomPrompt) {
        const { value: typed, isConfirmed } = await Swal.fire({
            title: 'Descrever Fotografia IA (Slide ' + (slideIndex + 1) + ')',
            input: 'textarea',
            inputValue: curSlide.image_prompt || '',
            inputLabel: 'Descreva a pessoa, ambiente ou cena comercial (pode escrever em Português):',
            inputPlaceholder: 'Ex: Empresária brasileira sorrindo em escritório moderno segurando iPhone, iluminação natural de cinema...',
            showCancelButton: true,
            confirmButtonText: 'Gerar Fotografia IA',
            cancelButtonText: 'Cancelar'
        });
        if (!isConfirmed) return;
        customPrompt = typed || '';
    }

    const busy = document.getElementById(`slideBusy_${postId}`);
    const busyMsg = document.getElementById(`slideBusyMsg_${postId}`);
    if (busyMsg) busyMsg.textContent = `Gerando foto hiper-realista IA (Slide ${slideIndex + 1})...`;
    busy?.classList.remove('hidden');

    try {
        const res = await fetch('api_social_studio.php?action=generate_slide_photo', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ post_id: postId, slide_index: slideIndex, prompt: customPrompt })
        });
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.message || 'Falha ao gerar foto IA');

        if (data.post) {
            const pIdx = studioState.posts.findIndex(p => Number(p.id) === Number(postId));
            if (pIdx >= 0) studioState.posts[pIdx] = data.post;
            const el = document.getElementById(`cardArt_${postId}`);
            if (el) el.innerHTML = window.renderSocialSlideHtml(data.post, slideIndex, studioState.brand_kit);
        }
    } catch (err) {
        Swal.fire('Erro ao gerar Foto IA', err.message, 'error');
    } finally {
        busy?.classList.add('hidden');
    }
};

window.uploadCustomSlidePhoto = async function(postId, inputEl) {
    const file = inputEl?.files?.[0];
    if (!file) return;
    const slideIndex = studioState.slideIndexes[postId] || 0;
    const busy = document.getElementById(`slideBusy_${postId}`);
    const busyMsg = document.getElementById(`slideBusyMsg_${postId}`);
    if (busyMsg) busyMsg.textContent = 'Enviando fotografia real...';
    busy?.classList.remove('hidden');

    try {
        const fd = new FormData();
        fd.append('post_id', postId);
        fd.append('slide_index', slideIndex);
        fd.append('photo', file);

        const res = await fetch('api_social_studio.php?action=upload_slide_photo', {
            method: 'POST',
            body: fd
        });
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.message || 'Falha no upload');

        if (data.post) {
            const pIdx = studioState.posts.findIndex(p => Number(p.id) === Number(postId));
            if (pIdx >= 0) studioState.posts[pIdx] = data.post;
            const el = document.getElementById(`cardArt_${postId}`);
            if (el) el.innerHTML = window.renderSocialSlideHtml(data.post, slideIndex, studioState.brand_kit);
        }
    } catch (err) {
        Swal.fire('Erro no Upload', err.message, 'error');
    } finally {
        inputEl.value = '';
        busy?.classList.add('hidden');
    }
};

function openGenerateCalendarModal() {
    document.getElementById('modalGenCalendar')?.classList.remove('hidden');
}

window.onGenPlatformChange = function(platform) {
    const boxes = document.querySelectorAll('#genFormatsBox input[name="gen_formats"]');
    boxes.forEach(cb => {
        if (platform === 'tiktok' || platform === 'youtube') {
            cb.checked = (cb.value === 'reels_script');
        } else if (platform === 'linkedin') {
            cb.checked = (cb.value === 'single_card' || cb.value === 'carousel');
        } else {
            cb.checked = (cb.value !== 'story');
        }
    });
};

window.setPostViewMode = function(postId, mode) {
    studioState.viewModes[postId] = mode;
    renderPostsCards();
};

window.uploadPostVideoFile = async function(postId, inputEl) {
    const file = inputEl?.files?.[0];
    if (!file) return;
    const busy = document.getElementById(`slideBusy_${postId}`);
    const busyMsg = document.getElementById(`slideBusyMsg_${postId}`);
    if (busyMsg) busyMsg.textContent = 'Enviando vídeo (.mp4/.mov)...';
    busy?.classList.remove('hidden');
    try {
        const fd = new FormData();
        fd.append('post_id', postId);
        fd.append('video', file);
        const res = await fetch('api_social_studio.php?action=upload_post_video', { method: 'POST', body: fd });
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.message || 'Erro ao enviar vídeo');
        if (data.post) {
            const pIdx = studioState.posts.findIndex(p => Number(p.id) === Number(postId));
            if (pIdx >= 0) studioState.posts[pIdx] = data.post;
            studioState.viewModes[postId] = 'video';
            renderPostsCards();
        }
    } catch (err) {
        Swal.fire('Erro no Vídeo', err.message, 'error');
    } finally {
        inputEl.value = '';
        busy?.classList.add('hidden');
    }
};

window.openReelsSimulator = function(postId) {
    const post = (studioState.posts || []).find(p => Number(p.id) === Number(postId));
    if (!post || !post.reels_script) return;
    const rs = post.reels_script;
    const scenes = (rs.scenes && rs.scenes.length) ? rs.scenes : [{ time: '00-03s', visual: post.theme_title, spoken: rs.hook_3s || post.caption, text_overlay: post.theme_title }];
    const coverSlide = (post.slides && post.slides[0]) ? post.slides[0] : {};
    const bgPhoto = coverSlide.photo_url || 'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?auto=format&fit=crop&w=1080&q=85';

    let timer = null;
    let cur = 0;

    const renderSceneHtml = (i) => {
        const sc = scenes[i] || scenes[0];
        const bars = scenes.map((_, bi) => `
            <div class="flex-1 h-1 rounded-full bg-white/25 overflow-hidden">
                <div class="h-full ${bi <= i ? 'bg-pink-500' : 'bg-transparent'} transition-all duration-300" style="width:${bi <= i ? '100%' : '0%'}"></div>
            </div>
        `).join('');
        return `
            <div class="relative w-full max-w-[310px] aspect-[9/16] mx-auto rounded-3xl overflow-hidden bg-slate-950 text-white shadow-2xl border-4 border-slate-800 flex flex-col justify-between p-4 text-left select-none">
                <img src="${escHtml(bgPhoto)}" class="absolute inset-0 w-full h-full object-cover opacity-55">
                <div class="absolute inset-0 bg-gradient-to-b from-black/70 via-black/25 to-black/90"></div>
                <div class="relative z-10 space-y-2">
                    <div class="flex gap-1">${bars}</div>
                    <div class="flex items-center justify-between text-[11px] font-bold">
                        <span class="px-2 py-0.5 rounded-full bg-pink-600/90">CENA ${i + 1}/${scenes.length} • ${escHtml(sc.time || '')}</span>
                        <span class="text-slate-300">${escHtml(studioState.brand_kit?.handle || '@marca')}</span>
                    </div>
                </div>
                <div class="relative z-10 my-auto text-center px-2 space-y-2">
                    ${sc.text_overlay ? `<div class="inline-block bg-yellow-400 text-slate-950 font-extrabold text-sm px-3 py-1.5 rounded-xl shadow-lg">${escHtml(sc.text_overlay)}</div>` : ''}
                    <p class="text-[11px] text-purple-200 bg-black/50 rounded-lg px-2.5 py-1.5 backdrop-blur-sm"><i class="fas fa-video mr-1"></i>${escHtml(sc.visual || '')}</p>
                </div>
                <div class="relative z-10 bg-black/70 backdrop-blur-md border border-white/15 rounded-xl p-2.5 text-xs leading-snug">
                    <span class="text-[10px] font-bold uppercase text-emerald-300 block mb-0.5">🗣️ Locução / Fala</span>
                    "${escHtml(sc.spoken || '')}"
                </div>
            </div>
            <div class="flex items-center justify-center gap-2 mt-3">
                <button type="button" id="simPrevBtn" class="px-3 py-1.5 rounded-lg bg-slate-200 hover:bg-slate-300 text-xs font-bold">◀ Anterior</button>
                <button type="button" id="simNextBtn" class="px-3 py-1.5 rounded-lg bg-purple-600 hover:bg-purple-700 text-white text-xs font-bold">Próxima Cena ▶</button>
            </div>
        `;
    };

    Swal.fire({
        title: 'Prévia Animada do Vídeo (Roteiro)',
        html: `<div id="reelsSimContainer">${renderSceneHtml(0)}</div>`,
        showConfirmButton: true,
        confirmButtonText: 'Fechar Prévia',
        width: 420,
        didOpen: () => {
            const update = () => {
                const box = document.getElementById('reelsSimContainer');
                if (!box) return;
                box.innerHTML = renderSceneHtml(cur);
                document.getElementById('simPrevBtn').onclick = () => { cur = (cur - 1 + scenes.length) % scenes.length; update(); };
                document.getElementById('simNextBtn').onclick = () => { cur = (cur + 1) % scenes.length; update(); };
            };
            update();
            timer = setInterval(() => { cur = (cur + 1) % scenes.length; update(); }, 4500);
        },
        willClose: () => { if (timer) clearInterval(timer); }
    });
};

async function submitGenerateCalendar(e) {
    e.preventDefault();
    const projectId = Number(document.getElementById('studioProjectSelect')?.value || 0);
    if (!projectId) return alert('Selecione um projeto primeiro.');

    const selectedFormats = Array.from(document.querySelectorAll('#genFormatsBox input[name="gen_formats"]:checked')).map(el => el.value);
    if (!selectedFormats.length) return alert('Selecione pelo menos um tipo de postagem.');

    document.getElementById('modalGenCalendar')?.classList.add('hidden');
    Swal.fire({
        title: 'Criando Calendário Editorial 360...',
        html: '<p class="text-sm text-gray-600">O Diretor de Social Media IA está criando pautas, slides de carrosséis, roteiros de Reels e legendas persuasivas para este projeto (~25-45s)...</p>',
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
    });

    try {
        const res = await fetch('api_social_studio.php?action=generate_calendar', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                project_id: projectId,
                platform: document.getElementById('genPlatform')?.value || 'instagram',
                post_formats: selectedFormats,
                reference_month: document.getElementById('genRefMonth')?.value,
                posts_qty: Number(document.getElementById('genPostsQty')?.value || 8),
                visual_template: document.getElementById('genVisualTpl')?.value || 'modern_dark',
                default_time: document.getElementById('genDefaultTime')?.value || '18:00',
                campaign_focus: document.getElementById('genCampaignFocus')?.value || ''
            })
        });
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.message || 'Erro ao gerar calendário');
        Swal.close();
        await loadStudioWorkspace(data.batch_id);
    } catch (err) {
        Swal.fire('Erro na IA', err.message, 'error');
    }
}

function openEditPostModal(postId) {
    const post = (studioState.posts || []).find(p => Number(p.id) === Number(postId));
    if (!post) return;
    document.getElementById('editPostId').value = post.id;
    document.getElementById('editPostTheme').value = post.theme_title || '';
    document.getElementById('editPostPlatform').value = post.platform || 'instagram';
    document.getElementById('editPostFormat').value = post.post_format || 'single_card';
    document.getElementById('editPostVideoUrl').value = post.video_url || '';
    document.getElementById('editPostTpl').value = post.visual_template || 'modern_dark';
    document.getElementById('editPostSched').value = post.scheduled_at ? post.scheduled_at.replace(' ', 'T').slice(0, 16) : '';
    document.getElementById('editPostCaption').value = post.caption || '';
    document.getElementById('editPostHashtags').value = post.hashtags || '';
    document.getElementById('editPostProdNotes').value = post.production_notes || '';

    const box = document.getElementById('editSlidesContainer');
    box.innerHTML = (post.slides || []).map((sl, i) => `
        <div class="edit-slide-item bg-slate-50 border border-slate-200 rounded-xl p-3 space-y-2">
            <div class="flex items-center justify-between">
                <span class="text-xs font-extrabold text-purple-700">Slide ${i + 1}</span>
                <input type="text" class="sl-badge px-2 py-0.5 border border-gray-300 rounded text-xs w-44" placeholder="Badge superior" value="${escHtml(sl.badge || '')}">
            </div>
            <input type="text" class="sl-headline w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm font-bold" placeholder="Headline do slide" value="${escHtml(sl.headline || '')}">
            <textarea rows="2" class="sl-body w-full px-3 py-1.5 border border-gray-300 rounded-lg text-xs" placeholder="Texto complementar">${escHtml(sl.body || '')}</textarea>
            <input type="text" class="sl-cta w-full px-3 py-1 border border-gray-200 rounded-lg text-xs" placeholder="Rodapé do slide (ex: Arraste →)" value="${escHtml(sl.cta_hint || '')}">
        </div>
    `).join('');

    document.getElementById('modalEditPost')?.classList.remove('hidden');
}

async function saveEditedPost(e) {
    e.preventDefault();
    const postId = Number(document.getElementById('editPostId').value);
    const origPost = (studioState.posts || []).find(p => Number(p.id) === postId);
    const origSlides = (origPost && Array.isArray(origPost.slides)) ? origPost.slides : [];
    const slides = [];
    document.querySelectorAll('#editSlidesContainer .edit-slide-item').forEach((el, idx) => {
        const prev = origSlides[idx] || {};
        slides.push({
            ...prev,
            slide_number: idx + 1,
            badge: el.querySelector('.sl-badge')?.value || '',
            headline: el.querySelector('.sl-headline')?.value || '',
            body: el.querySelector('.sl-body')?.value || '',
            cta_hint: el.querySelector('.sl-cta')?.value || ''
        });
    });

    try {
        const res = await fetch('api_social_studio.php?action=update_post', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                post_id: postId,
                theme_title: document.getElementById('editPostTheme').value,
                platform: document.getElementById('editPostPlatform').value,
                post_format: document.getElementById('editPostFormat').value,
                video_url: document.getElementById('editPostVideoUrl').value,
                visual_template: document.getElementById('editPostTpl').value,
                scheduled_at: document.getElementById('editPostSched').value,
                caption: document.getElementById('editPostCaption').value,
                hashtags: document.getElementById('editPostHashtags').value,
                production_notes: document.getElementById('editPostProdNotes').value,
                slides: slides
            })
        });
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.message || 'Erro ao salvar');
        document.getElementById('modalEditPost')?.classList.add('hidden');
        await loadStudioWorkspace(studioState.active_batch_id);
    } catch (err) {
        alert(err.message);
    }
}

async function revisePostWithAiPrompt(postId, prefill = '') {
    const { value: instruction } = await Swal.fire({
        title: 'Refazer / Ajustar Post com IA',
        input: 'textarea',
        inputValue: prefill,
        inputLabel: 'O que deseja mudar nos slides, roteiro ou legenda deste post?',
        inputPlaceholder: 'Ex: Deixe o título mais provocativo e foque a chamada final para agendar avaliação no WhatsApp...',
        showCancelButton: true,
        confirmButtonText: 'Reescrever com IA',
        cancelButtonText: 'Cancelar'
    });
    if (!instruction) return;

    Swal.fire({ title: 'Ajustando post...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
    try {
        const res = await fetch('api_social_studio.php?action=revise_post_ai', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ post_id: postId, instruction })
        });
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.message || 'Falha na IA');
        Swal.close();
        await loadStudioWorkspace(studioState.active_batch_id);
    } catch (err) {
        Swal.fire('Erro', err.message, 'error');
    }
}

async function exportAndSavePostPngs(postId, btnEl) {
    const post = (studioState.posts || []).find(p => Number(p.id) === Number(postId));
    if (!post) return;

    const stage = document.getElementById('hdExportStage');
    const orig = btnEl ? btnEl.innerHTML : '';
    if (btnEl) {
        btnEl.disabled = true;
        btnEl.innerHTML = '<i class="fas fa-spinner fa-spin"></i> HD...';
    }

    try {
        const slides = post.slides || [];
        const dataUrls = [];
        for (let i = 0; i < slides.length; i++) {
            stage.innerHTML = window.renderSocialSlideHtml(post, i, studioState.brand_kit, { forExport: true });
            await new Promise(r => setTimeout(r, 120));
            const canvas = await html2canvas(stage, { scale: 1, width: 1080, height: 1350, useCORS: true });
            const url = canvas.toDataURL('image/png');
            dataUrls.push(url);

            // Também dispara download local do 1º slide ou carrossel para conveniência
            const a = document.createElement('a');
            a.href = url;
            a.download = `post_${post.id}_slide_${i + 1}.png`;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
        }
        stage.innerHTML = '';

        const res = await fetch('api_social_studio.php?action=save_rendered_pngs', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ post_id: postId, images: dataUrls })
        });
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.message || 'Erro ao salvar PNGs');
        await loadStudioWorkspace(studioState.active_batch_id);
    } catch (err) {
        alert('Erro ao exportar PNG: ' + err.message);
        if (btnEl) {
            btnEl.disabled = false;
            btnEl.innerHTML = orig;
        }
    }
}

async function publishPostNow(postId, btnEl) {
    const post = (studioState.posts || []).find(p => Number(p.id) === Number(postId));
    if (!post) return;
    if (!confirm('Publicar este post agora na conta Instagram Business conectada a este projeto?')) return;

    // Se ainda não gerou os PNGs no servidor, gera automaticamente antes de publicar!
    if (!post.rendered_images || !post.rendered_images.length) {
        await exportAndSavePostPngs(postId, null);
    }

    const orig = btnEl ? btnEl.innerHTML : '';
    if (btnEl) {
        btnEl.disabled = true;
        btnEl.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Publicando...';
    }
    try {
        const res = await fetch('api_social_studio.php?action=publish_now', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ post_id: postId })
        });
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.message || 'Falha na publicação');
        Swal.fire('Publicado!', data.message, 'success');
        await loadStudioWorkspace(studioState.active_batch_id);
    } catch (err) {
        Swal.fire('Atenção', err.message, 'warning');
    } finally {
        if (btnEl) {
            btnEl.disabled = false;
            btnEl.innerHTML = orig;
        }
    }
}

async function sendActiveBatchToClient() {
    if (!studioState.active_batch_id) return;
    const { isConfirmed } = await Swal.fire({
        title: 'Enviar Calendário para o Cliente?',
        text: 'O cliente receberá o link do Feed Interativo no WhatsApp e E-mail para aprovar post a post (e também verá no Portal do Cliente).',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Sim, Enviar Agora',
        cancelButtonText: 'Cancelar'
    });
    if (!isConfirmed) return;

    try {
        const res = await fetch('api_social_studio.php?action=send_batch_to_client', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                batch_id: studioState.active_batch_id,
                send_whatsapp: true,
                send_email: true
            })
        });
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.message || 'Erro ao enviar');
        Swal.fire('Enviado!', 'Link de aprovação liberado para o cliente.', 'success');
        await loadStudioWorkspace(studioState.active_batch_id);
    } catch (err) {
        Swal.fire('Erro', err.message, 'error');
    }
}

function openAccountModal() {
    const acc = (studioState.accounts || [])[0] || {};
    document.getElementById('accNameInput').value = acc.account_name || (studioState.brand_kit?.brand_name || '');
    document.getElementById('accHandleInput').value = acc.account_handle || (studioState.brand_kit?.handle || '');
    document.getElementById('accIgIdInput').value = acc.external_account_id || '';
    document.getElementById('accTokenInput').value = '';
    document.getElementById('modalSocialAccount')?.classList.remove('hidden');
}

async function submitSocialAccount(e) {
    e.preventDefault();
    const projectId = Number(document.getElementById('studioProjectSelect')?.value || 0);
    try {
        const res = await fetch('api_social_studio.php?action=save_account', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                project_id: projectId,
                platform: 'instagram',
                account_name: document.getElementById('accNameInput').value,
                account_handle: document.getElementById('accHandleInput').value,
                external_account_id: document.getElementById('accIgIdInput').value,
                access_token: document.getElementById('accTokenInput').value
            })
        });
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.message || 'Erro ao salvar conta');
        document.getElementById('modalSocialAccount')?.classList.add('hidden');
        await loadStudioWorkspace(studioState.active_batch_id);
    } catch (err) {
        alert(err.message);
    }
}

async function saveQuickPostNote(postId, btnEl) {
    const noteVal = document.getElementById(`prodNote_${postId}`)?.value || '';
    const orig = btnEl ? btnEl.textContent : 'Salvar';
    if (btnEl) {
        btnEl.disabled = true;
        btnEl.textContent = 'Salvando...';
    }
    try {
        const res = await fetch('api_social_studio.php?action=save_post_note', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ post_id: postId, production_notes: noteVal })
        });
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.message || 'Erro ao salvar nota');
        const p = (studioState.posts || []).find(x => Number(x.id) === Number(postId));
        if (p) p.production_notes = noteVal;
        if (btnEl) {
            btnEl.textContent = '✓ Salvo!';
            setTimeout(() => { btnEl.textContent = orig; btnEl.disabled = false; }, 1400);
        }
    } catch (err) {
        alert(err.message);
        if (btnEl) {
            btnEl.textContent = orig;
            btnEl.disabled = false;
        }
    }
}

async function openGuidelinesModal() {
    const projectId = Number(document.getElementById('studioProjectSelect')?.value || 0);
    if (!projectId) return;
    const { value: txt, isConfirmed } = await Swal.fire({
        title: 'Diretrizes Gerais de Produção deste Projeto',
        input: 'textarea',
        inputValue: studioState.social_guidelines || '',
        inputLabel: 'Regras permanentes para a equipe e para a IA (links de Drive de fotos, quem grava vídeos, restrições, tom):',
        inputPlaceholder: 'Ex: Pasta de fotos brutas: drive.google.com/... | Quem grava Reels é o Dr. Marcos às quintas | Nunca prometer resultado garantido...',
        showCancelButton: true,
        confirmButtonText: 'Salvar Diretrizes',
        cancelButtonText: 'Fechar'
    });
    if (!isConfirmed) return;
    const res = await fetch('api_social_studio.php?action=save_guidelines', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ project_id: projectId, social_guidelines: txt || '' })
    });
    const data = await res.json();
    if (data && data.success) {
        studioState.social_guidelines = txt || '';
        Swal.fire('Salvo!', 'Diretrizes de produção atualizadas.', 'success');
    }
}

async function deletePost(postId) {
    if (!confirm('Excluir este post do calendário?')) return;
    await fetch('api_social_studio.php?action=delete_post', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ post_id: postId })
    });
    await loadStudioWorkspace(studioState.active_batch_id);
}

async function deleteActiveBatch() {
    if (!studioState.active_batch_id) return;
    if (!confirm('Tem certeza que deseja excluir este calendário inteiro?')) return;
    await fetch('api_social_studio.php?action=delete_batch', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ batch_id: studioState.active_batch_id })
    });
    await loadStudioWorkspace();
}

document.addEventListener('DOMContentLoaded', () => {
    loadStudioWorkspace();
});
</script>

<?php include __DIR__ . '/partials/admin_layout_end.php'; ?>

