<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Instrument+Serif:ital@0;1&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<script>
/**
 * Motor Criativo Sênior 4:5 (1080x1350 proporcional) — Agência 360 (3 Pixel Design)
 * Suporta 6 layouts ricos com fotografias reais/IA de pessoas, Mockups de iPhone (WhatsApp) e MacBook (Site/LP),
 * Revista Editorial, Comparativo Antes/Depois e Bento Grid de Métricas.
 */
(function() {
    // Acervo curado de fotografias reais (alta resolução, pessoas reais, negócios, escritórios e mobile com CORS liberado)
    // Usado automaticamente quando o slide ainda não possui foto própria gerada por IA ou enviada pelo usuário.
    const CURATED_AGENCY_PHOTOS = [
        'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?auto=format&fit=crop&w=1080&q=85', // Executiva confiante sorrindo em escritório moderno
        'https://images.unsplash.com/photo-1556761175-5973dc0f32e7?auto=format&fit=crop&w=1080&q=85', // Reunião estratégica de negócios com pessoas reais
        'https://images.unsplash.com/photo-1560250097-0b93528c311a?auto=format&fit=crop&w=1080&q=85', // Empresário retrato editorial corporativo
        'https://images.unsplash.com/photo-1522071820081-009f0129c71c?auto=format&fit=crop&w=1080&q=85', // Equipe criativa colaborando com notebooks
        'https://images.unsplash.com/photo-1551836022-d5d88e9218df?auto=format&fit=crop&w=1080&q=85', // Especialista apresentando estratégia ao cliente
        'https://images.unsplash.com/photo-1534528741775-53994a69daeb?auto=format&fit=crop&w=1080&q=85', // Retrato moderno iluminação de estúdio
        'https://images.unsplash.com/photo-1600880292203-757bb62b4baf?auto=format&fit=crop&w=1080&q=85', // Dupla de sócios sorrindo no escritório
        'https://images.unsplash.com/photo-1519085360753-af0119f7cbe7?auto=format&fit=crop&w=1080&q=85', // Empreendedor moderno com smartphone
        'https://images.unsplash.com/photo-1580489944761-15a19d654956?auto=format&fit=crop&w=1080&q=85', // Profissional criativa sorrindo retrato natural
        'https://images.unsplash.com/photo-1542744173-8e7e53415bb0?auto=format&fit=crop&w=1080&q=85'  // Apresentação executiva de resultados e métricas
    ];

    const LAYOUT_ORDER = [
        'hero_photo_cinema',
        'device_mockup_iphone',
        'editorial_magazine',
        'device_mockup_macbook',
        'bento_metrics',
        'split_comparison'
    ];

    window.SOCIAL_LAYOUT_LABELS = {
        hero_photo_cinema:     '🎬 Foto Cinema + Pessoa',
        device_mockup_iphone:  '📱 Mockup iPhone + WhatsApp',
        device_mockup_macbook: '💻 Mockup MacBook / Site',
        editorial_magazine:    '📰 Revista Editorial Clean',
        split_comparison:      '⚡ Comparativo Antes x Depois',
        bento_metrics:         '📊 Bento Grid + Métrica'
    };

    window.resolveSocialSlideLayout = function(post, slide, idx) {
        if (slide && slide.layout_type && window.SOCIAL_LAYOUT_LABELS[slide.layout_type]) {
            return slide.layout_type;
        }
        const seed = Math.abs((Number(post?.id) || 1) * 3 + (Number(idx) || 0));
        return LAYOUT_ORDER[seed % LAYOUT_ORDER.length];
    };

    function resolveSlidePhoto(post, slide, idx) {
        if (slide && typeof slide.photo_url === 'string' && slide.photo_url.trim() !== '') {
            return slide.photo_url.trim();
        }
        const seed = Math.abs((Number(post?.id) || 7) * 5 + (Number(idx) || 0) * 3);
        return CURATED_AGENCY_PHOTOS[seed % CURATED_AGENCY_PHOTOS.length];
    }

    function esc(s) {
        return String(s || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function hexToRgba(hex, alpha) {
        const clean = String(hex || '#2563EB').replace('#', '').trim();
        if (clean.length !== 6) return `rgba(37,99,235,${alpha})`;
        const r = parseInt(clean.slice(0, 2), 16) || 37;
        const g = parseInt(clean.slice(2, 4), 16) || 99;
        const b = parseInt(clean.slice(4, 6), 16) || 235;
        return `rgba(${r},${g},${b},${alpha})`;
    }

    /**
     * Destaca automaticamente a frase-chave (highlight_phrase) ou as últimas 2-3 palavras fortes do título
     */
    function renderHighlightedHeadline(headlineRaw, highlightRaw, highlightColor, useSerifAccent = false) {
        const headline = String(headlineRaw || '').trim();
        if (!headline) return '';
        let hi = String(highlightRaw || '').trim();

        if (hi && headline.toLowerCase().includes(hi.toLowerCase())) {
            const pos = headline.toLowerCase().indexOf(hi.toLowerCase());
            const before = esc(headline.slice(0, pos));
            const match = esc(headline.slice(pos, pos + hi.length));
            const after = esc(headline.slice(pos + hi.length));
            const style = useSerifAccent
                ? `color:${highlightColor};font-family:'Instrument Serif',Georgia,serif;font-style:italic;font-weight:400;font-size:1.14em;letter-spacing:0;`
                : `color:${highlightColor};`;
            return `${before}<span style="${style}">${match}</span>${after}`;
        }

        const words = headline.split(/\s+/);
        if (words.length >= 4) {
            const cut = Math.max(2, Math.min(3, Math.floor(words.length / 2.6)));
            const firstPart = esc(words.slice(0, words.length - cut).join(' '));
            const lastPart = esc(words.slice(words.length - cut).join(' '));
            const style = useSerifAccent
                ? `color:${highlightColor};font-family:'Instrument Serif',Georgia,serif;font-style:italic;font-weight:400;font-size:1.14em;letter-spacing:0;`
                : `color:${highlightColor};`;
            return `${firstPart} <span style="${style}">${lastPart}</span>`;
        }
        return esc(headline);
    }

    window.renderSocialSlideHtml = function(post, slideIdx, brandKit, opts = {}) {
        const slides = Array.isArray(post.slides) && post.slides.length
            ? post.slides
            : [{ headline: post.theme_title || 'Destaque Estratégico', body: '' }];
        const idx = Math.max(0, Math.min(slides.length - 1, Number(slideIdx) || 0));
        const slide = slides[idx] || {};
        const total = slides.length;

        const primary   = (brandKit && brandKit.primary_color)   ? brandKit.primary_color   : '#2563EB';
        const secondary = (brandKit && brandKit.secondary_color) ? brandKit.secondary_color : '#0F172A';
        const accent    = (brandKit && brandKit.accent_color)    ? brandKit.accent_color    : '#10B981';
        const brandName = (brandKit && brandKit.brand_name)      ? brandKit.brand_name      : 'Marca';
        const handle    = (brandKit && brandKit.handle)          ? brandKit.handle          : '@marca';
        const logoUrl   = (brandKit && brandKit.logo_url)        ? brandKit.logo_url        : '';

        const isExport = Boolean(opts.forExport);
        const sc = isExport ? 3.05 : 1;
        const px = (n) => `${Math.round(n * sc)}px`;

        const layout = window.resolveSocialSlideLayout(post, slide, idx);
        const photoUrl = resolveSlidePhoto(post, slide, idx);
        const hasAiOrCustomPhoto = Boolean(slide && slide.photo_url);

        const badgeText = post.post_format === 'reels_script' && idx === 0
            ? '🎬 REELS EM DESTAQUE'
            : (slide.badge || post.pillar_tag || 'ESTRATÉGIA');

        const headlineText = slide.headline || post.theme_title || '';
        const bodyText = slide.body || '';
        const ctaText = slide.cta_hint || (idx < total - 1 ? 'Deslize para ver →' : 'Toque no link da bio ↗');

        const initials = brandName.split(/\s+/).slice(0, 2).map(w => w.charAt(0)).join('').toUpperCase() || '3P';

        const buildTopBar = (darkText = false) => {
            const fg = darkText ? '#0F172A' : '#FFFFFF';
            const chipBg = darkText ? 'rgba(15,23,42,0.07)' : 'rgba(15,23,42,0.52)';
            const chipBorder = darkText ? 'rgba(15,23,42,0.10)' : 'rgba(255,255,255,0.18)';
            const logoEl = logoUrl
                ? `<img src="${esc(logoUrl)}" crossorigin="anonymous" style="height:${px(22)};max-width:${px(108)};object-fit:contain;${darkText ? '' : 'filter:drop-shadow(0 2px 6px rgba(0,0,0,0.45));'}" alt="Logo">`
                : `<div style="display:flex;align-items:center;gap:${px(7)};">
                       <span style="width:${px(22)};height:${px(22)};border-radius:${px(6)};background:${primary};color:#FFFFFF;display:inline-flex;align-items:center;justify-content:center;font-size:${px(10)};font-weight:800;">${esc(initials)}</span>
                       <span style="font-weight:800;font-size:${px(11.5)};letter-spacing:-0.02em;color:${fg};">${esc(brandName)}</span>
                   </div>`;

            return `
                <div style="display:flex;align-items:center;justify-content:space-between;gap:${px(8)};position:relative;z-index:4;">
                    <div style="display:inline-flex;align-items:center;padding:${px(5)} ${px(10)};border-radius:999px;background:${chipBg};border:1px solid ${chipBorder};backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);">
                        ${logoEl}
                    </div>
                    <div style="display:flex;align-items:center;gap:${px(5)};">
                        ${hasAiOrCustomPhoto ? `<span style="font-size:${px(8.5)};font-weight:800;padding:${px(3.5)} ${px(8)};border-radius:999px;background:${hexToRgba(accent, 0.9)};color:#052E16;letter-spacing:0.04em;">★ EXCLUSIVO</span>` : ''}
                        ${total > 1 ? `<span style="font-size:${px(10)};font-weight:800;padding:${px(4)} ${px(9)};border-radius:999px;background:${chipBg};border:1px solid ${chipBorder};color:${fg};backdrop-filter:blur(10px);">${idx + 1}/${total}</span>` : ''}
                    </div>
                </div>
            `;
        };

        const buildFooterBar = (darkText = false) => {
            const fg = darkText ? '#0F172A' : '#FFFFFF';
            const subFg = darkText ? '#475569' : 'rgba(255,255,255,0.82)';
            const barBg = darkText ? 'rgba(15,23,42,0.05)' : 'rgba(15,23,42,0.58)';
            const barBorder = darkText ? 'rgba(15,23,42,0.09)' : 'rgba(255,255,255,0.16)';
            return `
                <div style="display:flex;align-items:center;justify-content:space-between;gap:${px(8)};padding:${px(7)} ${px(11)};border-radius:${px(12)};background:${barBg};border:1px solid ${barBorder};backdrop-filter:blur(12px);-webkit-backdrop-filter:blur(12px);position:relative;z-index:4;">
                    <span style="font-size:${px(10)};font-weight:700;color:${subFg};overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:46%;">${esc(handle)}</span>
                    <span style="display:inline-flex;align-items:center;gap:${px(5)};font-size:${px(10)};font-weight:800;color:${darkText ? primary : accent};white-space:nowrap;">
                        ${esc(ctaText)}
                    </span>
                </div>
            `;
        };

        // =========================================================================
        // LAYOUT 1: HERO PHOTO CINEMA (Fotografia Real Full-Bleed + Glass Editorial)
        // =========================================================================
        if (layout === 'hero_photo_cinema') {
            return `
                <div style="width:100%;height:100%;position:relative;overflow:hidden;background:#070B14;font-family:'Plus Jakarta Sans',sans-serif;box-sizing:border-box;display:flex;flex-direction:column;justify-content:space-between;padding:${px(18)};">
                    <!-- Fotografia de Fundo Real/IA -->
                    <img src="${esc(photoUrl)}" crossorigin="anonymous" alt="" style="position:absolute;inset:0;width:100%;height:100%;object-fit:cover;object-position:center 22%;z-index:1;">
                    <!-- Vinheta Cinematográfica Multicamada para leitura impecável -->
                    <div style="position:absolute;inset:0;background:linear-gradient(180deg, rgba(7,11,20,0.48) 0%, rgba(7,11,20,0.12) 34%, rgba(7,11,20,0.82) 66%, #070B14 98%);z-index:2;"></div>
                    <div style="position:absolute;left:-15%;bottom:-15%;width:70%;height:45%;border-radius:9999px;background:${hexToRgba(primary, 0.38)};filter:blur(${px(42)});z-index:2;pointer-events:none;"></div>

                    ${buildTopBar(false)}

                    <!-- Bloco Editorial Inferior sobre a Fotografia -->
                    <div style="margin-top:auto;position:relative;z-index:4;padding-bottom:${px(10)};">
                        <div style="display:inline-flex;align-items:center;gap:${px(5)};background:${primary};color:#FFFFFF;font-size:${px(9.5)};font-weight:800;text-transform:uppercase;letter-spacing:0.09em;padding:${px(4.5)} ${px(11)};border-radius:999px;margin-bottom:${px(10)};box-shadow:0 ${px(6)} ${px(18)} ${hexToRgba(primary, 0.45)};">
                            <span style="width:${px(6)};height:${px(6)};border-radius:999px;background:${accent};"></span>
                            ${esc(badgeText)}
                        </div>
                        <div style="font-size:${px(21.5)};font-weight:800;line-height:1.12;letter-spacing:-0.03em;color:#FFFFFF;margin-bottom:${px(8)};text-shadow:0 ${px(2)} ${px(12)} rgba(0,0,0,0.45);">
                            ${renderHighlightedHeadline(headlineText, slide.highlight_phrase, accent, true)}
                        </div>
                        ${bodyText ? `<div style="font-size:${px(11.5)};font-weight:500;line-height:1.42;color:rgba(241,245,249,0.9);margin-bottom:${px(4)};display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;">${esc(bodyText)}</div>` : ''}
                    </div>

                    ${buildFooterBar(false)}
                </div>
            `;
        }

        // =========================================================================
        // LAYOUT 2: DEVICE MOCKUP IPHONE + WHATSAPP / CONVERSÃO REAL
        // =========================================================================
        if (layout === 'device_mockup_iphone') {
            const mockTitle = slide.mockup_title || brandName;
            const mockLine  = slide.mockup_line  || 'Olá! Vi o anúncio e quero solicitar um orçamento agora 🚀';
            return `
                <div style="width:100%;height:100%;position:relative;overflow:hidden;background:linear-gradient(155deg, #090F1F 0%, ${secondary} 100%);font-family:'Plus Jakarta Sans',sans-serif;box-sizing:border-box;display:flex;flex-direction:column;justify-content:space-between;padding:${px(18)};">
                    <!-- Foto Humana Ambientada no Topo Direito -->
                    <img src="${esc(photoUrl)}" crossorigin="anonymous" alt="" style="position:absolute;top:0;right:0;width:100%;height:62%;object-fit:cover;object-position:center 20%;opacity:0.42;z-index:1;">
                    <div style="position:absolute;inset:0;background:radial-gradient(circle at 80% 22%, ${hexToRgba(primary, 0.38)} 0%, rgba(9,15,31,0.88) 62%, #070B14 100%);z-index:2;"></div>

                    ${buildTopBar(false)}

                    <!-- Copy Principal -->
                    <div style="position:relative;z-index:4;margin-top:${px(6)};">
                        <span style="display:inline-block;background:${hexToRgba(accent, 0.18)};border:1px solid ${hexToRgba(accent, 0.45)};color:${accent};font-size:${px(9)};font-weight:800;text-transform:uppercase;letter-spacing:0.08em;padding:${px(3.5)} ${px(9)};border-radius:999px;margin-bottom:${px(7)};">
                            ${esc(badgeText)}
                        </span>
                        <div style="font-size:${px(18.5)};font-weight:800;line-height:1.14;letter-spacing:-0.025em;color:#FFFFFF;">
                            ${renderHighlightedHeadline(headlineText, slide.highlight_phrase, accent, false)}
                        </div>
                        ${bodyText ? `<div style="font-size:${px(10.5)};color:rgba(226,232,240,0.86);line-height:1.36;margin-top:${px(5)};display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">${esc(bodyText)}</div>` : ''}
                    </div>

                    <!-- Mockup Realista de iPhone 15 Pro + Notificação Flutuante -->
                    <div style="position:relative;z-index:4;display:flex;align-items:center;justify-content:center;margin:${px(6)} 0;">
                        <!-- Avatar Humano Flutuante ao lado do iPhone -->
                        <div style="position:absolute;left:${px(4)};bottom:${px(8)};z-index:6;display:flex;align-items:center;gap:${px(6)};background:rgba(15,23,42,0.88);border:1px solid rgba(255,255,255,0.18);padding:${px(5)} ${px(9)};border-radius:${px(12)};box-shadow:0 ${px(10)} ${px(24)} rgba(0,0,0,0.45);backdrop-filter:blur(8px);">
                            <img src="${esc(photoUrl)}" crossorigin="anonymous" alt="" style="width:${px(26)};height:${px(26)};border-radius:999px;object-fit:cover;border:2px solid ${accent};">
                            <div>
                                <div style="font-size:${px(8.5)};font-weight:800;color:#FFFFFF;line-height:1.1;">Lead Qualificado</div>
                                <div style="font-size:${px(7.5)};font-weight:700;color:${accent};">● Online agora</div>
                            </div>
                        </div>

                        <!-- Chassi Metálico iPhone -->
                        <div style="width:76%;margin-left:auto;background:#0B1324;border:${px(3.5)} solid #334155;border-radius:${px(22)};padding:${px(8)} ${px(9)} ${px(10)};box-shadow:0 ${px(16)} ${px(34)} rgba(0,0,0,0.65), inset 0 0 0 ${px(1)} rgba(255,255,255,0.12);transform:rotate(-1.5deg);">
                            <!-- Dynamic Island -->
                            <div style="width:${px(48)};height:${px(9)};background:#020617;border-radius:999px;margin:0 auto ${px(7)};display:flex;align-items:center;justify-content:flex-end;padding-right:${px(5)};">
                                <span style="width:${px(4)};height:${px(4)};border-radius:999px;background:#1E293B;"></span>
                            </div>
                            <!-- Header App WhatsApp -->
                            <div style="display:flex;align-items:center;gap:${px(6)};background:#075E54;border-radius:${px(10)} ${px(10)} 0 0;padding:${px(6)} ${px(8)};color:#FFFFFF;">
                                <div style="width:${px(20)};height:${px(20)};border-radius:999px;background:${primary};display:flex;align-items:center;justify-content:center;font-size:${px(8.5)};font-weight:800;">${esc(initials)}</div>
                                <div style="flex:1;min-width:0;">
                                    <div style="font-size:${px(9)};font-weight:800;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${esc(mockTitle)}</div>
                                    <div style="font-size:${px(7)};color:#A7F3D0;">Atendimento Comercial ✓</div>
                                </div>
                            </div>
                            <!-- Tela Conversa -->
                            <div style="background:#ECE5DD;border-radius:0 0 ${px(10)} ${px(10)};padding:${px(8)};display:flex;flex-direction:column;gap:${px(5)};">
                                <div style="align-self:flex-start;background:#FFFFFF;color:#0F172A;padding:${px(6)} ${px(8)};border-radius:0 ${px(9)} ${px(9)} ${px(9)};font-size:${px(8.5)};font-weight:600;line-height:1.3;box-shadow:0 1px 2px rgba(0,0,0,0.08);max-width:92%;">
                                    ${esc(mockLine)}
                                </div>
                                <div style="align-self:flex-end;background:#DCF8C6;color:#14532D;padding:${px(5)} ${px(8)};border-radius:${px(9)} 0 ${px(9)} ${px(9)};font-size:${px(8)};font-weight:700;box-shadow:0 1px 2px rgba(0,0,0,0.08);">
                                    Perfeito! Já separei sua proposta exclusiva ✓✓
                                </div>
                            </div>
                        </div>
                    </div>

                    ${buildFooterBar(false)}
                </div>
            `;
        }

        // =========================================================================
        // LAYOUT 3: DEVICE MOCKUP MACBOOK / SITE DE ALTA CONVERSÃO
        // =========================================================================
        if (layout === 'device_mockup_macbook') {
            const mockTitle = slide.mockup_title || headlineText.slice(0, 42);
            const mockLine  = slide.mockup_line  || 'Estrutura validada para transformar visitantes em clientes todos os dias.';
            return `
                <div style="width:100%;height:100%;position:relative;overflow:hidden;background:linear-gradient(165deg, #0B1120 0%, ${secondary} 100%);font-family:'Plus Jakarta Sans',sans-serif;box-sizing:border-box;display:flex;flex-direction:column;justify-content:space-between;padding:${px(18)};">
                    <img src="${esc(photoUrl)}" crossorigin="anonymous" alt="" style="position:absolute;inset:0;width:100%;height:100%;object-fit:cover;opacity:0.22;z-index:1;">
                    <div style="position:absolute;inset:0;background:linear-gradient(180deg, rgba(11,17,32,0.82) 0%, rgba(11,17,32,0.92) 100%);z-index:2;"></div>
                    <div style="position:absolute;right:-15%;top:18%;width:60%;height:40%;border-radius:999px;background:${hexToRgba(primary, 0.35)};filter:blur(${px(40)});z-index:2;"></div>

                    ${buildTopBar(false)}

                    <!-- Título Forte Acima do Notebook -->
                    <div style="position:relative;z-index:4;margin-top:${px(4)};">
                        <span style="display:inline-block;background:${primary};color:#FFFFFF;font-size:${px(8.5)};font-weight:800;text-transform:uppercase;letter-spacing:0.08em;padding:${px(3.5)} ${px(9)};border-radius:999px;margin-bottom:${px(6)};">
                            ${esc(badgeText)}
                        </span>
                        <div style="font-size:${px(18.5)};font-weight:800;line-height:1.14;letter-spacing:-0.025em;color:#FFFFFF;">
                            ${renderHighlightedHeadline(headlineText, slide.highlight_phrase, accent, false)}
                        </div>
                    </div>

                    <!-- Mockup MacBook / Browser Window com Preview Visual -->
                    <div style="position:relative;z-index:4;margin:${px(6)} 0;">
                        <div style="background:#0F172A;border:1.5px solid rgba(255,255,255,0.18);border-radius:${px(13)} ${px(13)} ${px(4)} ${px(4)};overflow:hidden;box-shadow:0 ${px(16)} ${px(32)} rgba(0,0,0,0.6);">
                            <!-- Barra do Navegador -->
                            <div style="background:#1E293B;padding:${px(5)} ${px(9)};display:flex;align-items:center;gap:${px(5)};border-bottom:1px solid rgba(255,255,255,0.08);">
                                <span style="width:${px(6)};height:${px(6)};border-radius:999px;background:#F87171;"></span>
                                <span style="width:${px(6)};height:${px(6)};border-radius:999px;background:#FBBF24;"></span>
                                <span style="width:${px(6)};height:${px(6)};border-radius:999px;background:#34D399;"></span>
                                <div style="flex:1;margin-left:${px(5)};background:#0F172A;border-radius:${px(5)};padding:${px(2.5)} ${px(7)};font-size:${px(7.5)};color:#94A3B8;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                                    🔒 ${esc(handle.replace('@', 'www.'))}.com.br
                                </div>
                            </div>
                            <!-- Conteúdo Hero da Tela do Notebook com Pessoa + UI -->
                            <div style="display:grid;grid-template-columns:1.15fr 0.85fr;background:#FFFFFF;min-height:${px(118)};">
                                <div style="padding:${px(10)};display:flex;flex-direction:column;justify-content:center;gap:${px(5)};">
                                    <span style="font-size:${px(7)};font-weight:800;color:${primary};text-transform:uppercase;letter-spacing:0.06em;">● Alta Performance</span>
                                    <div style="font-size:${px(10.5)};font-weight:800;color:#0F172A;line-height:1.18;">${esc(mockTitle)}</div>
                                    <div style="font-size:${px(7.8)};color:#475569;line-height:1.3;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">${esc(mockLine)}</div>
                                    <div style="margin-top:${px(2)};display:inline-flex;align-self:flex-start;background:${primary};color:#FFFFFF;font-size:${px(7.5)};font-weight:800;padding:${px(4)} ${px(9)};border-radius:${px(6)};">
                                        Solicitar Proposta →
                                    </div>
                                </div>
                                <div style="position:relative;overflow:hidden;">
                                    <img src="${esc(photoUrl)}" crossorigin="anonymous" alt="" style="width:100%;height:100%;object-fit:cover;object-position:center 20%;">
                                </div>
                            </div>
                        </div>
                        <!-- Base de Alumínio do MacBook -->
                        <div style="height:${px(7)};width:104%;margin-left:-2%;background:linear-gradient(90deg, #475569 0%, #CBD5E1 50%, #475569 100%);border-radius:0 0 ${px(8)} ${px(8)};box-shadow:0 ${px(6)} ${px(14)} rgba(0,0,0,0.45);"></div>
                    </div>

                    ${bodyText ? `<div style="position:relative;z-index:4;font-size:${px(10.5)};color:rgba(226,232,240,0.88);line-height:1.35;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">${esc(bodyText)}</div>` : ''}

                    ${buildFooterBar(false)}
                </div>
            `;
        }

        // =========================================================================
        // LAYOUT 4: EDITORIAL MAGAZINE (Clean de Alto Padrão com Foto em Moldura)
        // =========================================================================
        if (layout === 'editorial_magazine') {
            return `
                <div style="width:100%;height:100%;position:relative;overflow:hidden;background:#F8FAFC;color:#0F172A;font-family:'Plus Jakarta Sans',sans-serif;box-sizing:border-box;display:flex;flex-direction:column;justify-content:space-between;padding:${px(18)};">
                    <div style="position:absolute;top:-12%;right:-12%;width:50%;height:35%;border-radius:999px;background:${hexToRgba(primary, 0.10)};filter:blur(${px(30)});pointer-events:none;"></div>

                    ${buildTopBar(true)}

                    <!-- Moldura Fotográfica Estilo Revista Internacional -->
                    <div style="position:relative;width:100%;height:42%;border-radius:${px(16)};overflow:hidden;box-shadow:0 ${px(12)} ${px(26)} rgba(15,23,42,0.12);margin:${px(6)} 0;z-index:3;">
                        <img src="${esc(photoUrl)}" crossorigin="anonymous" alt="" style="width:100%;height:100%;object-fit:cover;object-position:center 22%;">
                        <div style="position:absolute;inset:0;background:linear-gradient(180deg, rgba(15,23,42,0.32) 0%, transparent 45%, rgba(15,23,42,0.35) 100%);"></div>
                        <span style="position:absolute;left:${px(10)};top:${px(10)};background:${primary};color:#FFFFFF;font-size:${px(8.5)};font-weight:800;text-transform:uppercase;letter-spacing:0.08em;padding:${px(4)} ${px(10)};border-radius:999px;">
                            ${esc(badgeText)}
                        </span>
                    </div>

                    <!-- Tipografia Editorial Forte -->
                    <div style="position:relative;z-index:3;margin-bottom:auto;padding:${px(2)} 0;">
                        <div style="font-size:${px(19.5)};font-weight:800;line-height:1.13;letter-spacing:-0.03em;color:#0F172A;margin-bottom:${px(6)};">
                            ${renderHighlightedHeadline(headlineText, slide.highlight_phrase, primary, true)}
                        </div>
                        ${bodyText ? `<div style="font-size:${px(11)};font-weight:500;line-height:1.42;color:#475569;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;">${esc(bodyText)}</div>` : ''}
                    </div>

                    ${buildFooterBar(true)}
                </div>
            `;
        }

        // =========================================================================
        // LAYOUT 5: SPLIT COMPARISON (Antes x Depois / Amador vs Profissional)
        // =========================================================================
        if (layout === 'split_comparison') {
            const badTxt  = slide.compare_bad  || 'Postagens genéricas sem estratégia, visual improvisado e baixa geração de orçamentos.';
            const goodTxt = slide.compare_good || (bodyText || 'Posicionamento de autoridade, criativos de alto impacto e clientes prontos para fechar.');
            return `
                <div style="width:100%;height:100%;position:relative;overflow:hidden;background:linear-gradient(160deg, #090D16 0%, ${secondary} 100%);font-family:'Plus Jakarta Sans',sans-serif;box-sizing:border-box;display:flex;flex-direction:column;justify-content:space-between;padding:${px(18)};">
                    <img src="${esc(photoUrl)}" crossorigin="anonymous" alt="" style="position:absolute;inset:0;width:100%;height:100%;object-fit:cover;opacity:0.18;z-index:1;">
                    <div style="position:absolute;inset:0;background:radial-gradient(circle at 85% 15%, ${hexToRgba(primary, 0.32)} 0%, rgba(9,13,22,0.92) 70%);z-index:2;"></div>

                    ${buildTopBar(false)}

                    <div style="position:relative;z-index:4;margin-top:${px(4)};">
                        <span style="display:inline-block;background:${hexToRgba(primary, 0.25)};border:1px solid ${hexToRgba(primary, 0.55)};color:#93C5FD;font-size:${px(8.5)};font-weight:800;text-transform:uppercase;letter-spacing:0.08em;padding:${px(3.5)} ${px(9)};border-radius:999px;margin-bottom:${px(6)};">
                            ${esc(badgeText)}
                        </span>
                        <div style="font-size:${px(18.5)};font-weight:800;line-height:1.14;letter-spacing:-0.025em;color:#FFFFFF;">
                            ${renderHighlightedHeadline(headlineText, slide.highlight_phrase, accent, false)}
                        </div>
                    </div>

                    <!-- Cards Comparativos -->
                    <div style="position:relative;z-index:4;display:flex;flex-direction:column;gap:${px(8)};margin:${px(6)} 0;">
                        <div style="background:rgba(244,63,94,0.12);border:1px solid rgba(244,63,94,0.32);border-radius:${px(13)};padding:${px(10)} ${px(12)};backdrop-filter:blur(8px);">
                            <div style="font-size:${px(9)};font-weight:800;color:#FDA4AF;text-transform:uppercase;letter-spacing:0.06em;margin-bottom:${px(3)};">✕ Como a maioria faz</div>
                            <div style="font-size:${px(10.5)};font-weight:500;color:rgba(255,255,255,0.86);line-height:1.35;">${esc(badTxt)}</div>
                        </div>
                        <div style="background:linear-gradient(135deg, ${hexToRgba(accent, 0.22)} 0%, ${hexToRgba(primary, 0.28)} 100%);border:1.5px solid ${hexToRgba(accent, 0.65)};border-radius:${px(13)};padding:${px(11)} ${px(12)};box-shadow:0 ${px(10)} ${px(24)} rgba(0,0,0,0.35);display:flex;align-items:center;gap:${px(9)};">
                            <img src="${esc(photoUrl)}" crossorigin="anonymous" alt="" style="width:${px(40)};height:${px(40)};border-radius:${px(10)};object-fit:cover;flex-shrink:0;border:1.5px solid ${accent};">
                            <div>
                                <div style="font-size:${px(9)};font-weight:800;color:${accent};text-transform:uppercase;letter-spacing:0.06em;margin-bottom:${px(2)};">✓ Padrão ${esc(brandName)}</div>
                                <div style="font-size:${px(10.5)};font-weight:700;color:#FFFFFF;line-height:1.35;">${esc(goodTxt)}</div>
                            </div>
                        </div>
                    </div>

                    ${buildFooterBar(false)}
                </div>
            `;
        }

        // =========================================================================
        // LAYOUT 6: BENTO METRICS (Retrato + Card KPI de Autoridade + Editorial)
        // =========================================================================
        const metricVal = slide.metric_value || '+3,4x';
        const metricLbl = slide.metric_label || 'Mais Autoridade & Conversão';
        return `
            <div style="width:100%;height:100%;position:relative;overflow:hidden;background:linear-gradient(160deg, #0B1120 0%, ${secondary} 100%);font-family:'Plus Jakarta Sans',sans-serif;box-sizing:border-box;display:flex;flex-direction:column;justify-content:space-between;padding:${px(18)};">
                <div style="position:absolute;left:-10%;top:15%;width:55%;height:40%;border-radius:999px;background:${hexToRgba(primary, 0.28)};filter:blur(${px(38)});pointer-events:none;"></div>

                ${buildTopBar(false)}

                <!-- Bento Grid Superior: Foto Real + Tile de KPI -->
                <div style="position:relative;z-index:4;display:grid;grid-template-columns:1.2fr 0.8fr;gap:${px(8)};height:40%;margin:${px(6)} 0;">
                    <div style="position:relative;border-radius:${px(15)};overflow:hidden;border:1px solid rgba(255,255,255,0.14);">
                        <img src="${esc(photoUrl)}" crossorigin="anonymous" alt="" style="width:100%;height:100%;object-fit:cover;object-position:center 20%;">
                        <span style="position:absolute;left:${px(8)};top:${px(8)};background:rgba(15,23,42,0.78);color:#FFFFFF;font-size:${px(8)};font-weight:800;padding:${px(3)} ${px(8)};border-radius:999px;backdrop-filter:blur(6px);">
                            ${esc(badgeText)}
                        </span>
                    </div>
                    <div style="background:linear-gradient(155deg, ${primary} 0%, ${secondary} 100%);border:1px solid rgba(255,255,255,0.2);border-radius:${px(15)};padding:${px(11)};display:flex;flex-direction:column;justify-content:space-between;box-shadow:0 ${px(10)} ${px(24)} ${hexToRgba(primary, 0.35)};">
                        <span style="width:${px(24)};height:${px(24)};border-radius:${px(8)};background:rgba(255,255,255,0.16);color:${accent};display:inline-flex;align-items:center;justify-content:center;font-size:${px(12)};font-weight:800;">↗</span>
                        <div>
                            <div style="font-size:${px(22)};font-weight:800;color:#FFFFFF;line-height:1;letter-spacing:-0.03em;">${esc(metricVal)}</div>
                            <div style="font-size:${px(8.5)};font-weight:700;color:rgba(255,255,255,0.85);line-height:1.25;margin-top:${px(4)};">${esc(metricLbl)}</div>
                        </div>
                    </div>
                </div>

                <!-- Tile Editorial Principal -->
                <div style="position:relative;z-index:4;background:rgba(255,255,255,0.06);border:1px solid rgba(255,255,255,0.12);border-radius:${px(15)};padding:${px(12)};backdrop-filter:blur(10px);margin-bottom:${px(4)};">
                    <div style="font-size:${px(18)};font-weight:800;line-height:1.15;letter-spacing:-0.025em;color:#FFFFFF;margin-bottom:${px(5)};">
                        ${renderHighlightedHeadline(headlineText, slide.highlight_phrase, accent, true)}
                    </div>
                    ${bodyText ? `<div style="font-size:${px(10.5)};color:rgba(226,232,240,0.88);line-height:1.38;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">${esc(bodyText)}</div>` : ''}
                </div>

                ${buildFooterBar(false)}
            </div>
        `;
    };
})();
</script>
