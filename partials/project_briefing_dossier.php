<?php
/**
 * Partial: Dossiê Estratégico IA do Projeto (Módulo 2 - Agência 360)
 * Incluído exclusivamente dentro de project_admin.php (#tab-briefing)
 * Variáveis esperadas: $projectId, $userRole
 */
$isDossierClientView = (($userRole ?? '') === 'client');
?>
<div id="projectDossierSection" class="mt-8 bg-white border border-purple-200 rounded-xl shadow-sm overflow-hidden">
    <!-- Header -->
    <div class="bg-gradient-to-r from-slate-900 via-purple-950 to-slate-900 px-6 py-4 text-white flex flex-col md:flex-row md:items-center md:justify-between gap-3">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-lg bg-purple-500/20 border border-purple-400/30 flex items-center justify-center">
                <i class="fas fa-brain text-purple-300 text-lg"></i>
            </div>
            <div>
                <div class="flex items-center gap-2 flex-wrap">
                    <h4 class="text-base font-bold text-white">Dossiê Estratégico IA deste Projeto</h4>
                    <span id="projDossierStatusBadge" class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-slate-700 text-slate-200">
                        Carregando...
                    </span>
                </div>
                <p class="text-xs text-purple-200/80">Base de contexto exclusiva deste projeto (alimentada pelos Briefings, Áudio do cliente e Raio-X) para guiar Sites, Social Media e Ads.</p>
            </div>
        </div>

        <?php if (!$isDossierClientView): ?>
        <div class="flex items-center gap-2 flex-wrap">
            <button type="button" id="btnSynthesizeProjDossier" onclick="synthesizeProjectDossier()" class="px-3.5 py-2 bg-purple-600 hover:bg-purple-500 text-white rounded-lg text-xs font-semibold transition flex items-center gap-1.5 shadow-sm">
                <i class="fas fa-wand-magic-sparkles"></i>
                <span>Gerar / Atualizar com IA</span>
            </button>
            <button type="button" onclick="toggleProjDossierBody()" class="px-3 py-2 bg-white/10 hover:bg-white/20 text-white rounded-lg text-xs font-medium transition">
                <i id="projDossierCollapseIcon" class="fas fa-chevron-up"></i>
            </button>
        </div>
        <?php endif; ?>
    </div>

    <!-- Barra de prontidão -->
    <div class="bg-purple-50/60 px-6 py-2.5 border-b border-purple-100 flex items-center justify-between gap-4">
        <span class="text-xs font-medium text-purple-900">Completude estratégica do projeto</span>
        <div class="flex items-center gap-2 flex-1 max-w-xs">
            <div class="w-full h-2 bg-purple-100 rounded-full overflow-hidden">
                <div id="projDossierScoreBar" class="h-full bg-gradient-to-r from-purple-600 to-indigo-600 transition-all duration-500" style="width: 0%"></div>
            </div>
            <span id="projDossierScoreText" class="text-xs font-bold text-purple-800 w-9 text-right">0%</span>
        </div>
    </div>

    <!-- Corpo -->
    <div id="projDossierBody" class="p-6 space-y-6">
        <div id="projDossierEmptyHint" class="hidden bg-amber-50 border border-amber-200 rounded-lg p-4 text-sm text-amber-900 flex items-start gap-3">
            <i class="fas fa-lightbulb text-amber-500 mt-0.5 text-base"></i>
            <div>
                <p class="font-semibold">Este projeto ainda não possui Dossiê Estratégico preenchido.</p>
                <p class="text-xs text-amber-800 mt-1">Assim que o cliente responder o Briefing (por texto ou áudio), o dossiê é sintetizado automaticamente — ou clique em <strong>"Gerar / Atualizar com IA"</strong> acima a qualquer momento.</p>
            </div>
        </div>

        <form id="formProjectDossier" onsubmit="saveProjectDossier(event)" class="space-y-5">
            <!-- Identidade Visual do Projeto (Logo + Paleta) -->
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5 bg-gray-50 p-4 rounded-xl border border-gray-200">
                <div class="flex items-center gap-4">
                    <div id="projDossierLogoPreview" class="w-16 h-16 rounded-xl bg-white border border-gray-200 flex items-center justify-center overflow-hidden shrink-0">
                        <i class="fas fa-image text-gray-300 text-xl"></i>
                    </div>
                    <div class="flex-1 min-w-0">
                        <label class="block text-xs font-semibold text-gray-700 mb-1">Logo deste Projeto</label>
                        <?php if (!$isDossierClientView): ?>
                        <label class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-white border border-gray-300 rounded-lg text-xs font-medium text-gray-700 hover:bg-gray-100 cursor-pointer transition">
                            <i class="fas fa-upload text-purple-600"></i>
                            <span>Enviar Logo</span>
                            <input type="file" id="projDossierLogoInput" accept="image/*" class="hidden" onchange="uploadProjectDossierLogo(this)">
                        </label>
                        <?php endif; ?>
                        <p class="text-[11px] text-gray-400 mt-1 truncate" id="projDossierLogoLabel">Nenhuma logo enviada</p>
                    </div>
                </div>

                <div class="lg:col-span-2">
                    <label class="block text-xs font-semibold text-gray-700 mb-1">Paleta de Cores do Projeto (HEX separados por vírgula)</label>
                    <div class="flex flex-wrap items-center gap-2">
                        <input type="text" id="pdColorPalette" <?= $isDossierClientView ? 'readonly' : '' ?> placeholder="#0F172A, #7C3AED, #F8FAFC" oninput="renderProjDossierColorSwatches()" class="flex-1 min-w-[200px] px-3 py-2 bg-white border border-gray-300 rounded-lg text-sm">
                        <?php if (!$isDossierClientView): ?>
                        <input type="color" id="pdColorPickerHelper" value="#7C3AED" onchange="appendProjDossierColor(this.value)" title="Adicionar cor à paleta" class="w-9 h-9 p-0.5 bg-white border border-gray-300 rounded-lg cursor-pointer">
                        <?php endif; ?>
                    </div>
                    <div id="pdColorSwatches" class="flex flex-wrap gap-2 mt-2"></div>
                </div>
            </div>

            <!-- Campos Estratégicos -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Nicho / Segmento do Projeto</label>
                    <input type="text" id="pdNiche" <?= $isDossierClientView ? 'readonly' : '' ?> class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" placeholder="Ex: Clínica Odontológica Premium em São Paulo">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Tom de Voz da Comunicação</label>
                    <input type="text" id="pdToneOfVoice" <?= $isDossierClientView ? 'readonly' : '' ?> class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" placeholder="Ex: Consultivo, acolhedor, autoridade técnica sem jargão">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Público-Alvo Principal</label>
                    <textarea id="pdTargetAudience" rows="3" <?= $isDossierClientView ? 'readonly' : '' ?> class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" placeholder="Perfil demográfico, dores, desejos e objeções de compra..."></textarea>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Proposta Única de Valor (Diferenciais)</label>
                    <textarea id="pdValueProposition" rows="3" <?= $isDossierClientView ? 'readonly' : '' ?> class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" placeholder="Por que o cliente escolhe esta oferta em vez do concorrente?"></textarea>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Posicionamento & Diretriz Criativa</label>
                    <textarea id="pdBrandPositioning" rows="3" <?= $isDossierClientView ? 'readonly' : '' ?> class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" placeholder="Como este projeto deve ser percebido visualmente e comercialmente..."></textarea>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Resumo Executivo do Escopo / Oferta</label>
                    <textarea id="pdScopeSummary" rows="3" <?= $isDossierClientView ? 'readonly' : '' ?> class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" placeholder="Entregáveis centrais, metas, CTAs principais e foco deste projeto..."></textarea>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Concorrentes & Referências (1 por linha)</label>
                    <textarea id="pdCompetitors" rows="3" <?= $isDossierClientView ? 'readonly' : '' ?> class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" placeholder="https://referencia1.com.br&#10;Concorrente X"></textarea>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-semibold text-emerald-700 uppercase tracking-wider mb-1"><i class="fas fa-check-circle mr-1"></i>O que Fazer (Do's)</label>
                        <textarea id="pdDos" rows="3" <?= $isDossierClientView ? 'readonly' : '' ?> class="w-full px-3 py-2 border border-emerald-200 bg-emerald-50/30 rounded-lg text-xs" placeholder="1 item por linha"></textarea>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-red-700 uppercase tracking-wider mb-1"><i class="fas fa-ban mr-1"></i>O que Evitar (Don'ts)</label>
                        <textarea id="pdDonts" rows="3" <?= $isDossierClientView ? 'readonly' : '' ?> class="w-full px-3 py-2 border border-red-200 bg-red-50/30 rounded-lg text-xs" placeholder="1 item por linha"></textarea>
                    </div>
                </div>
            </div>

            <!-- Personas Geradas -->
            <div>
                <div class="flex items-center justify-between mb-2">
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider">Personas Mapeadas para este Projeto</label>
                </div>
                <div id="pdPersonasContainer" class="grid grid-cols-1 md:grid-cols-3 gap-3">
                    <p class="text-xs text-gray-400 col-span-3">Nenhuma persona gerada ainda.</p>
                </div>
            </div>

            <?php if (!$isDossierClientView): ?>
            <div class="flex items-center justify-between pt-3 border-t border-gray-200">
                <span id="pdLastUpdatedInfo" class="text-xs text-gray-400"></span>
                <button type="submit" id="btnSaveProjDossier" class="px-5 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-sm font-semibold transition flex items-center gap-2 shadow-sm">
                    <i class="fas fa-check"></i>
                    <span>Salvar & Validar Dossiê do Projeto</span>
                </button>
            </div>
            <?php endif; ?>
        </form>
    </div>
</div>

<script>
(function() {
    const DOSSIER_PROJECT_ID = <?= (int)$projectId ?>;
    let currentProjPersonas = [];

    window.toggleProjDossierBody = function() {
        const body = document.getElementById('projDossierBody');
        const icon = document.getElementById('projDossierCollapseIcon');
        if (!body) return;
        body.classList.toggle('hidden');
        if (icon) {
            icon.className = body.classList.contains('hidden') ? 'fas fa-chevron-down' : 'fas fa-chevron-up';
        }
    };

    window.appendProjDossierColor = function(hex) {
        const input = document.getElementById('pdColorPalette');
        if (!input || !hex) return;
        const list = input.value.split(',').map(s => s.trim()).filter(Boolean);
        if (!list.includes(hex.toUpperCase())) list.push(hex.toUpperCase());
        input.value = list.join(', ');
        renderProjDossierColorSwatches();
    };

    window.renderProjDossierColorSwatches = function() {
        const input = document.getElementById('pdColorPalette');
        const box = document.getElementById('pdColorSwatches');
        if (!input || !box) return;
        const colors = input.value.split(',').map(s => s.trim()).filter(c => /^#?[0-9A-Fa-f]{3,8}$/.test(c));
        box.innerHTML = colors.map(c => {
            const hex = c.startsWith('#') ? c : '#' + c;
            return `<span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-mono bg-white border border-gray-200 shadow-sm">
                <span class="w-3.5 h-3.5 rounded-full border border-black/10" style="background:${hex}"></span>
                ${hex.toUpperCase()}
            </span>`;
        }).join('');
    };

    function renderPersonasCards(personas) {
        const container = document.getElementById('pdPersonasContainer');
        if (!container) return;
        if (!Array.isArray(personas) || personas.length === 0) {
            container.innerHTML = '<p class="text-xs text-gray-400 col-span-3">Nenhuma persona mapeada ainda. Clique em "Gerar / Atualizar com IA" após preencher um briefing.</p>';
            return;
        }
        container.innerHTML = personas.map((p) => {
            const name = (p.name || p.nome || 'Persona').replace(/</g, '&lt;');
            const role = (p.profile || p.role || p.idade_ocupacao || '').replace(/</g, '&lt;');
            const pain = (p.pain || p.dor_principal || p.pains || '').replace(/</g, '&lt;');
            const goal = (p.desire || p.desejo || p.goal || '').replace(/</g, '&lt;');
            const obj  = (p.objection || p.objecao || '').replace(/</g, '&lt;');
            return `<div class="bg-purple-50/40 border border-purple-100 rounded-xl p-3.5 space-y-1.5">
                <div class="font-bold text-sm text-purple-950 flex items-center gap-1.5">
                    <i class="fas fa-user-circle text-purple-600"></i> ${name}
                </div>
                ${role ? `<p class="text-xs text-gray-600">${role}</p>` : ''}
                ${pain ? `<p class="text-xs text-gray-800"><strong class="text-red-700">Dor:</strong> ${pain}</p>` : ''}
                ${goal ? `<p class="text-xs text-gray-800"><strong class="text-emerald-700">Desejo:</strong> ${goal}</p>` : ''}
                ${obj ? `<p class="text-xs text-gray-700"><strong class="text-amber-700">Objeção:</strong> ${obj}</p>` : ''}
            </div>`;
        }).join('');
    }

    function populateProjectDossier(pkg) {
        const brain = (pkg && pkg.brain) ? pkg.brain : {};
        const score = pkg && typeof pkg.readiness_score === 'number' ? pkg.readiness_score : 0;

        const bar = document.getElementById('projDossierScoreBar');
        const txt = document.getElementById('projDossierScoreText');
        if (bar) bar.style.width = `${score}%`;
        if (txt) txt.textContent = `${score}%`;

        const statusBadge = document.getElementById('projDossierStatusBadge');
        const statusMap = {
            draft: { label: 'Rascunho', cls: 'bg-slate-700 text-slate-200' },
            awaiting_client: { label: 'Aguardando Briefing', cls: 'bg-amber-500/20 text-amber-200 border border-amber-400/30' },
            ai_generated: { label: 'Gerado por IA', cls: 'bg-purple-500/30 text-purple-100 border border-purple-400/40' },
            approved: { label: 'Validado', cls: 'bg-emerald-500/30 text-emerald-100 border border-emerald-400/40' }
        };
        const st = statusMap[brain.status || 'draft'] || statusMap.draft;
        if (statusBadge) {
            statusBadge.className = `px-2.5 py-0.5 rounded-full text-[11px] font-semibold ${st.cls}`;
            statusBadge.textContent = st.label;
        }

        const emptyHint = document.getElementById('projDossierEmptyHint');
        if (emptyHint) {
            emptyHint.classList.toggle('hidden', score >= 25);
        }

        const setVal = (id, v) => {
            const el = document.getElementById(id);
            if (el) el.value = v || '';
        };

        setVal('pdNiche', brain.niche);
        setVal('pdToneOfVoice', brain.tone_of_voice);
        setVal('pdTargetAudience', brain.target_audience);
        setVal('pdValueProposition', brain.value_proposition);
        setVal('pdBrandPositioning', brain.brand_positioning);
        setVal('pdScopeSummary', brain.scope_summary);

        let paletteArr = [];
        try {
            paletteArr = Array.isArray(brain.color_palette_json)
                ? brain.color_palette_json
                : (brain.color_palette_json ? JSON.parse(brain.color_palette_json) : []);
        } catch (e) { paletteArr = []; }
        setVal('pdColorPalette', Array.isArray(paletteArr) ? paletteArr.join(', ') : '');
        renderProjDossierColorSwatches();

        let compArr = [];
        try {
            compArr = Array.isArray(brain.competitors_json)
                ? brain.competitors_json
                : (brain.competitors_json ? JSON.parse(brain.competitors_json) : []);
        } catch (e) { compArr = []; }
        setVal('pdCompetitors', Array.isArray(compArr) ? compArr.map(c => typeof c === 'string' ? c : (c.name || c.url || '')).filter(Boolean).join('\n') : '');

        let dd = { dos: [], donts: [] };
        try {
            dd = typeof brain.dos_and_donts_json === 'object' && brain.dos_and_donts_json !== null
                ? brain.dos_and_donts_json
                : (brain.dos_and_donts_json ? JSON.parse(brain.dos_and_donts_json) : { dos: [], donts: [] });
        } catch (e) {}
        setVal('pdDos', Array.isArray(dd.dos) ? dd.dos.join('\n') : '');
        setVal('pdDonts', Array.isArray(dd.donts) ? dd.donts.join('\n') : '');

        try {
            currentProjPersonas = Array.isArray(brain.personas_json)
                ? brain.personas_json
                : (brain.personas_json ? JSON.parse(brain.personas_json) : []);
        } catch (e) { currentProjPersonas = []; }
        renderPersonasCards(currentProjPersonas);

        const logoPreview = document.getElementById('projDossierLogoPreview');
        const logoLabel = document.getElementById('projDossierLogoLabel');
        if (brain.logo_path && logoPreview) {
            logoPreview.innerHTML = `<img src="${brain.logo_path}?t=${Date.now()}" alt="Logo" class="w-full h-full object-contain p-1">`;
            if (logoLabel) logoLabel.textContent = brain.logo_path.split('/').pop();
        }

        const updatedInfo = document.getElementById('pdLastUpdatedInfo');
        if (updatedInfo) {
            updatedInfo.textContent = brain.updated_at ? `Última atualização: ${new Date(brain.updated_at.replace(' ', 'T')).toLocaleString('pt-BR')}` : '';
        }
    }

    window.loadProjectDossier = async function() {
        try {
            const res = await fetch(`api_brand_brain.php?action=get_project&project_id=${DOSSIER_PROJECT_ID}`);
            const data = await res.json();
            if (data && data.success) {
                populateProjectDossier(data);
            }
        } catch (err) {
            console.error('Erro ao carregar Dossiê do Projeto:', err);
        }
    };

    window.synthesizeProjectDossier = async function(briefingId = 0) {
        const btn = document.getElementById('btnSynthesizeProjDossier');
        const origHtml = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Sintetizando com IA...</span>';
        }
        try {
            const res = await fetch('api_brand_brain.php?action=synthesize_project', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ project_id: DOSSIER_PROJECT_ID, briefing_id: briefingId || 0 })
            });
            const data = await res.json();
            if (!data || !data.success) {
                throw new Error((data && data.message) || 'Falha ao sintetizar dossiê.');
            }
            await loadProjectDossier();
            alert('Dossiê Estratégico deste projeto gerado/atualizado com sucesso pela IA!');
        } catch (err) {
            alert('Erro ao gerar Dossiê IA: ' + err.message);
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = origHtml;
            }
        }
    };

    window.saveProjectDossier = async function(event) {
        event.preventDefault();
        const btn = document.getElementById('btnSaveProjDossier');
        const orig = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Salvando...';
        }
        try {
            const palette = (document.getElementById('pdColorPalette')?.value || '')
                .split(',').map(s => s.trim()).filter(Boolean);
            const competitors = (document.getElementById('pdCompetitors')?.value || '')
                .split('\n').map(s => s.trim()).filter(Boolean);
            const dos = (document.getElementById('pdDos')?.value || '')
                .split('\n').map(s => s.trim()).filter(Boolean);
            const donts = (document.getElementById('pdDonts')?.value || '')
                .split('\n').map(s => s.trim()).filter(Boolean);

            const payload = {
                project_id: DOSSIER_PROJECT_ID,
                niche: document.getElementById('pdNiche')?.value || '',
                tone_of_voice: document.getElementById('pdToneOfVoice')?.value || '',
                target_audience: document.getElementById('pdTargetAudience')?.value || '',
                value_proposition: document.getElementById('pdValueProposition')?.value || '',
                brand_positioning: document.getElementById('pdBrandPositioning')?.value || '',
                scope_summary: document.getElementById('pdScopeSummary')?.value || '',
                color_palette: palette,
                competitors: competitors,
                dos_and_donts: { dos, donts },
                personas: currentProjPersonas,
                status: 'approved'
            };

            const res = await fetch('api_brand_brain.php?action=save_project', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!data || !data.success) {
                throw new Error((data && data.message) || 'Erro ao salvar dossiê');
            }
            await loadProjectDossier();
            alert('Dossiê Estratégico do projeto salvo e validado!');
        } catch (err) {
            alert('Erro ao salvar: ' + err.message);
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = orig;
            }
        }
    };

    window.uploadProjectDossierLogo = async function(inputEl) {
        if (!inputEl || !inputEl.files || !inputEl.files[0]) return;
        const fd = new FormData();
        fd.append('project_id', DOSSIER_PROJECT_ID);
        fd.append('logo', inputEl.files[0]);
        try {
            const res = await fetch('api_brand_brain.php?action=upload_project_logo', {
                method: 'POST',
                body: fd
            });
            const data = await res.json();
            if (!data || !data.success) {
                throw new Error((data && data.message) || 'Erro no upload da logo');
            }
            await loadProjectDossier();
        } catch (err) {
            alert('Erro ao enviar logo: ' + err.message);
        } finally {
            inputEl.value = '';
        }
    };

    document.addEventListener('DOMContentLoaded', () => {
        loadProjectDossier();
    });
})();
</script>

