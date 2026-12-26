<?php
/**
 * Partial: Fábrica de Prévias Navegáveis de Sites & Landing Pages (Módulo 3 - Agência 360 IA)
 * Incluído dentro de project_admin.php (#tab-briefing)
 * Variáveis esperadas: $projectId, $project, $userRole
 */
$isWebPreviewClient = (($userRole ?? '') === 'client');
$projTypeForWeb = strtoupper((string)($project['project_type'] ?? 'WEBSITE'));
$defaultWebMode = ($projTypeForWeb === 'LANDING_PAGE') ? 'landing_page' : 'multipage_site';
?>
<div id="projectWebFactorySection" class="mt-8 bg-white border border-indigo-200 rounded-xl shadow-sm overflow-hidden">
    <!-- Header -->
    <div class="bg-gradient-to-r from-indigo-950 via-blue-950 to-slate-900 px-6 py-4 text-white flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-lg bg-blue-500/20 border border-blue-400/30 flex items-center justify-center">
                <i class="fas fa-laptop-code text-blue-300 text-lg"></i>
            </div>
            <div>
                <h4 class="text-base font-bold text-white">Prévias Navegáveis do Site / LP (IA)</h4>
                <p class="text-xs text-blue-200/80">Gera o site real navegável (Multi-páginas ou Landing Page) usando o Briefing, Logo, Cores e Copywriting deste projeto.</p>
            </div>
        </div>

        <?php if (!$isWebPreviewClient): ?>
        <button type="button" onclick="openGenerateWebPreviewModal()" class="px-4 py-2 bg-gradient-to-r from-blue-500 to-indigo-500 hover:from-blue-400 hover:to-indigo-400 text-white rounded-lg text-xs sm:text-sm font-bold shadow-md transition flex items-center gap-2 self-start sm:self-auto">
            <i class="fas fa-rocket"></i>
            <span>Gerar Prévia do Site com IA</span>
        </button>
        <?php endif; ?>
    </div>

    <!-- Lista de Prévias Geradas -->
    <div class="p-6">
        <div id="webDeliverablesList" class="space-y-4">
            <div class="text-center py-6 text-gray-400 text-sm">
                <i class="fas fa-spinner fa-spin mr-1"></i> Carregando prévias...
            </div>
        </div>
    </div>
</div>

<?php if (!$isWebPreviewClient): ?>
<!-- Modal: Configurar Geração da Prévia Web -->
<div id="generateWebPreviewModal" class="hidden fixed inset-0 bg-black/60 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-xl w-full overflow-hidden shadow-2xl">
        <div class="bg-gradient-to-r from-indigo-950 to-blue-900 text-white px-6 py-4 flex items-center justify-between">
            <h3 class="text-base font-bold"><i class="fas fa-rocket text-blue-300 mr-2"></i>Gerar Prévia Navegável com IA</h3>
            <button type="button" onclick="document.getElementById('generateWebPreviewModal').classList.add('hidden')" class="text-white/70 hover:text-white">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <form onsubmit="submitGenerateWebPreview(event)" class="p-6 space-y-4">
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Formato da Estrutura</label>
                <select id="webPreviewModeSelect" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm bg-white">
                    <option value="multipage_site" <?= $defaultWebMode === 'multipage_site' ? 'selected' : '' ?>>🌐 Site Institucional Completo Multi-Páginas (Home, Sobre, Serviços e Contato)</option>
                    <option value="landing_page" <?= $defaultWebMode === 'landing_page' ? 'selected' : '' ?>>🎯 Landing Page de Alta Conversão (Página Única Completa)</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Direção Estética / Layout</label>
                <select id="webPreviewStyleSelect" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm bg-white">
                    <option value="auto">✨ Automático (Seguir identidade e nicho do Briefing/Dossiê)</option>
                    <option value="dark_premium">🌙 Dark Sofisticado & Tecnológico (Alto impacto)</option>
                    <option value="light_corporate">☀️ Clean Corporativo Claro (Leveza e credibilidade)</option>
                    <option value="modern_vibrant">⚡ Moderno & Vibrante Comercial (Bento grids e energia)</option>
                    <option value="minimal_luxury">💎 Minimalista Boutique / Alto Padrão</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Direcionamento Extra para o Designer IA <span class="font-normal text-gray-400">(Opcional)</span></label>
                <textarea id="webPreviewCustomPrompt" rows="3" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-blue-500 outline-none" placeholder="Ex: Destaque bastante o atendimento prioritário no Hero, use números grandes de resultados e coloque botão de WhatsApp verde..."></textarea>
            </div>

            <div class="bg-blue-50 border border-blue-100 rounded-xl p-3 text-xs text-blue-900">
                <i class="fas fa-info-circle mr-1 text-blue-600"></i>
                A IA lerá automaticamente o <strong>Briefing, Áudios, Logo enviada, Paleta de Cores, Dossiê e Notas de Copywriting</strong> deste projeto (leva cerca de 25 a 50 segundos).
            </div>

            <div class="flex justify-end gap-2 pt-2 border-t border-gray-100">
                <button type="button" onclick="document.getElementById('generateWebPreviewModal').classList.add('hidden')" class="px-4 py-2 rounded-xl text-sm text-gray-600 hover:bg-gray-100">
                    Cancelar
                </button>
                <button type="submit" id="btnConfirmGenerateWebPreview" class="px-5 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-sm font-bold shadow flex items-center gap-2">
                    <i class="fas fa-wand-magic-sparkles"></i>
                    <span>Construir Prévia v1 Agora</span>
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(function() {
    const WEB_FACTORY_PROJECT_ID = <?= (int)$projectId ?>;
    const IS_WEB_CLIENT = <?= $isWebPreviewClient ? 'true' : 'false' ?>;

    window.openGenerateWebPreviewModal = function() {
        document.getElementById('generateWebPreviewModal')?.classList.remove('hidden');
    };

    window.loadProjectWebPreviews = async function() {
        const box = document.getElementById('webDeliverablesList');
        if (!box) return;
        try {
            const res = await fetch(`api_web_factory.php?action=list&project_id=${WEB_FACTORY_PROJECT_ID}`);
            const data = await res.json();
            if (!data || !data.success) throw new Error(data?.message || 'Erro ao carregar prévias');
            renderWebDeliverables(data.deliverables || []);
        } catch (err) {
            box.innerHTML = `<p class="text-xs text-gray-400 text-center py-4">Nenhuma prévia disponível.</p>`;
        }
    };

    function renderWebDeliverables(items) {
        const box = document.getElementById('webDeliverablesList');
        if (!box) return;

        if (!items.length) {
            box.innerHTML = `
                <div class="text-center py-6 bg-slate-50 border border-dashed border-slate-200 rounded-xl">
                    <i class="fas fa-globe text-2xl text-indigo-300 mb-2"></i>
                    <p class="text-sm font-semibold text-gray-700">Nenhuma prévia gerada para este projeto ainda.</p>
                    <p class="text-xs text-gray-500 mt-1">Assim que o Briefing estiver respondido, clique em <strong>"Gerar Prévia do Site com IA"</strong> acima!</p>
                </div>
            `;
            return;
        }

        const statusMap = {
            internal_review:   { label: 'Em Revisão Interna',    cls: 'bg-indigo-100 text-indigo-800' },
            awaiting_client:   { label: 'Enviada ao Cliente',    cls: 'bg-amber-100 text-amber-800' },
            changes_requested: { label: 'Ajustes Pedidos',       cls: 'bg-rose-100 text-rose-800' },
            approved:          { label: 'Aprovada pelo Cliente', cls: 'bg-emerald-100 text-emerald-800' },
            published:         { label: 'Publicada',             cls: 'bg-cyan-100 text-cyan-800' }
        };

        box.innerHTML = items.map(item => {
            const st = statusMap[item.status] || statusMap.internal_review;
            const isMulti = item.deliverable_type === 'multipage_site';
            const latestClientRev = (item.revisions || []).find(r => r.requested_by_type === 'client');

            return `
                <div class="border border-gray-200 rounded-xl p-4 hover:shadow-md transition bg-white">
                    <div class="flex flex-wrap items-start justify-between gap-3 mb-3">
                        <div class="flex items-center gap-3">
                            <div class="w-11 h-11 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center text-lg shrink-0">
                                <i class="fas ${isMulti ? 'fa-sitemap' : 'fa-bullseye'}"></i>
                            </div>
                            <div>
                                <div class="flex items-center gap-2 flex-wrap">
                                    <h5 class="font-bold text-gray-900 text-sm">${item.title}</h5>
                                    <span class="px-2 py-0.5 rounded-md bg-slate-900 text-white text-[11px] font-bold">v${item.version}</span>
                                </div>
                                <p class="text-xs text-gray-500 mt-0.5">
                                    ${isMulti ? 'Site Multi-páginas (Home, Sobre, Serviços, Contato)' : 'Landing Page de Alta Conversão'}
                                    • Atualizado em ${new Date(item.updated_at.replace(' ', 'T')).toLocaleString('pt-BR')}
                                </p>
                            </div>
                        </div>
                        <span class="px-2.5 py-1 rounded-full text-xs font-semibold ${st.cls}">${st.label}</span>
                    </div>

                    ${item.status === 'changes_requested' && latestClientRev ? `
                    <div class="mb-3 p-3 bg-rose-50 border border-rose-200 rounded-lg text-xs text-rose-900">
                        <strong><i class="fas fa-comment-dots mr-1"></i>Pedido de ajuste do cliente (${latestClientRev.requested_by_name || 'Cliente'}):</strong>
                        "${latestClientRev.feedback_text}"
                    </div>
                    ` : ''}

                    <div class="flex flex-wrap items-center gap-2">
                        <a href="${item.studio_url}" target="_blank" class="flex-1 sm:flex-initial px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-xs font-bold transition inline-flex items-center justify-center gap-1.5 shadow-sm">
                            <i class="fas fa-external-link-alt"></i> Abrir Prévia Navegável (v${item.version})
                        </a>
                        ${!IS_WEB_CLIENT ? `
                        <button type="button" onclick="quickSendWebPreview(${item.id})" class="px-3.5 py-2 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 rounded-lg text-xs font-semibold transition">
                            <i class="fab fa-whatsapp mr-1"></i>Enviar p/ Cliente Aprovar
                        </button>
                        <button type="button" onclick="navigator.clipboard.writeText('${item.studio_url}').then(() => alert('Link da prévia copiado!'))" class="px-3 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg text-xs font-medium transition" title="Copiar Link">
                            <i class="fas fa-copy"></i>
                        </button>
                        <button type="button" onclick="deleteWebPreview(${item.id})" class="px-3 py-2 bg-red-50 hover:bg-red-100 text-red-600 rounded-lg text-xs transition" title="Excluir prévia">
                            <i class="fas fa-trash"></i>
                        </button>
                        ` : ''}
                    </div>
                </div>
            `;
        }).join('');
    }

    window.submitGenerateWebPreview = async function(e) {
        e.preventDefault();
        const mode = document.getElementById('webPreviewModeSelect')?.value || 'multipage_site';
        const style = document.getElementById('webPreviewStyleSelect')?.value || 'auto';
        const custom = document.getElementById('webPreviewCustomPrompt')?.value?.trim() || '';

        document.getElementById('generateWebPreviewModal')?.classList.add('hidden');

        Swal.fire({
            title: 'Construindo a Prévia do Site...',
            html: `<div class="text-sm text-gray-600 space-y-2">
                <p><i class="fas fa-spinner fa-spin text-indigo-600 mr-1"></i> O Arquiteto Web IA está escrevendo o layout responsivo, aplicando cores, logo e textos completos...</p>
                <p class="text-xs text-gray-400">${mode === 'multipage_site' ? 'Gerando 4 páginas completas (Início, Sobre, Serviços e Contato) — leva ~35 a 60s.' : 'Gerando Landing Page completa de alta conversão — leva ~20 a 35s.'}</p>
            </div>`,
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        try {
            const res = await fetch('api_web_factory.php?action=generate', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    project_id: WEB_FACTORY_PROJECT_ID,
                    mode: mode,
                    visual_style: style,
                    custom_instructions: custom
                })
            });
            const data = await res.json();
            if (!data || !data.success) throw new Error(data?.message || 'Falha ao gerar prévia');

            await loadProjectWebPreviews();
            Swal.fire({
                icon: 'success',
                title: '🚀 Prévia Gerada com Sucesso!',
                text: 'Sua prévia v1 já está pronta para navegar, pedir ajustes por IA ou enviar ao cliente.',
                confirmButtonText: 'Abrir Prévia Agora',
                showCancelButton: true,
                cancelButtonText: 'Fechar'
            }).then(r => {
                if (r.isConfirmed && data.studio_url) {
                    window.open(data.studio_url, '_blank');
                }
            });
        } catch (err) {
            Swal.fire('Erro ao gerar prévia', err.message, 'error');
        }
    };

    window.quickSendWebPreview = async function(deliverableId) {
        if (!confirm('Deseja liberar esta prévia para aprovação do cliente e disparar o link no WhatsApp e E-mail dele?')) return;
        try {
            const res = await fetch('api_web_factory.php?action=send_to_client', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ deliverable_id: deliverableId, send_whatsapp: true, send_email: true })
            });
            const data = await res.json();
            if (!data || !data.success) throw new Error(data?.message || 'Erro ao enviar');
            await loadProjectWebPreviews();
            alert('Prévia enviada para o cliente!' + (data.whatsapp_sent ? ' (WhatsApp OK)' : '') + (data.email_sent ? ' (E-mail OK)' : ''));
        } catch (err) {
            alert('Erro: ' + err.message);
        }
    };

    window.deleteWebPreview = async function(deliverableId) {
        if (!confirm('Deseja excluir esta prévia?')) return;
        try {
            await fetch('api_web_factory.php?action=delete', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ deliverable_id: deliverableId })
            });
            await loadProjectWebPreviews();
        } catch (err) {
            alert('Erro: ' + err.message);
        }
    };

    document.addEventListener('DOMContentLoaded', () => {
        if (!IS_WEB_CLIENT) {
            loadProjectWebPreviews();
        }
    });
})();
</script>

