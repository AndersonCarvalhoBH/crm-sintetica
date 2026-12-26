<?php
/**
 * AISocialService (Módulo 4 - Agência 360 IA)
 *
 * Motor completo de Social Media Studio 360 vinculado ao PROJETO (project_id):
 * 1. Planejamento & Geração de Calendário Editorial Mensal IA (Posts Estáticos, Carrosséis de 5 slides e Roteiros de Reels + Capa)
 *    usando o Dossiê Estratégico (ai_project_brains), Briefings, Logo e Paleta de Cores do projeto.
 * 2. Revisão individual de posts com IA (legendas, slides, roteiros).
 * 3. Armazenamento de criativos PNG exportados (1080x1350 / 1080x1920) e uploads customizados em:
 *    uploads/agency360/clients/{client_id}/projects/{project_id}/social/{YYYY-MM}/
 * 4. Fluxo de Aprovação estilo Feed de Instagram pelo Cliente (WhatsApp + E-mail + Portal).
 * 5. Conexão Meta Graph API (Instagram Business / Facebook Page) + Publicação Imediata ou Agendada via Cron!
 */

require_once __DIR__ . '/Agency360Schema.php';
require_once __DIR__ . '/AgentEngine.php';
require_once __DIR__ . '/AIOnboardingService.php';
require_once __DIR__ . '/WhatsAppService.php';
require_once __DIR__ . '/MailSender.php';

class AISocialService {
    private $pdo;
    private $engine;
    private $onboarding;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?: Database::getInstance()->getConnection();
        Agency360Schema::ensure($this->pdo);
        $this->engine = AgentEngine::getInstance($this->pdo);
        $this->onboarding = new AIOnboardingService($this->pdo);
    }

    /**
     * Lista projetos disponíveis para o seletor do Social Media Studio (priorizando SOCIAL_MEDIA no topo)
     */
    public function listEligibleProjects(): array {
        $stmt = $this->pdo->query("
            SELECT p.id, p.name, p.project_type, p.client_id, c.name as client_name,
                   (SELECT COUNT(*) FROM ai_social_posts sp WHERE sp.project_id = p.id) as total_posts
            FROM projects p
            JOIN clients c ON c.id = p.client_id
            WHERE p.deleted_at IS NULL AND p.status != 'cancelled'
            ORDER BY (p.project_type = 'SOCIAL_MEDIA') DESC, p.id DESC
        ");
        return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /**
     * Retorna pacote completo de Social Media de um Projeto (Identidade + Contas + Lotes + Posts + KPIs)
     */
    public function getProjectSocialWorkspace(int $projectId, ?int $batchId = null): array {
        $pkg = $this->onboarding->getProjectBrainPackage($projectId);
        $project = $pkg['project'];
        $brain = $pkg['brain'] ?: [];

        // Extrair @handle se existir em conta conectada ou briefing
        $stAcc = $this->pdo->prepare("SELECT * FROM ai_social_accounts WHERE project_id = ? ORDER BY id DESC");
        $stAcc->execute([$projectId]);
        $accounts = $stAcc->fetchAll(PDO::FETCH_ASSOC);
        foreach ($accounts as &$ac) {
            $ac['has_token'] = !empty($ac['access_token']);
            unset($ac['access_token']); // Nunca expor o token bruto no JSON de listagem
        }

        $handle = '@' . strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $project['client_name'] ?? 'marca'));
        if (!empty($accounts[0]['account_handle'])) {
            $handle = '@' . ltrim($accounts[0]['account_handle'], '@');
        }

        $brandKit = [
            'brand_name'      => $project['client_name'] ?? $project['name'],
            'handle'          => $handle,
            'logo_url'        => $brain['logo_url'] ?? '',
            'primary_color'   => $brain['primary_color'] ?? '#2563EB',
            'secondary_color' => $brain['secondary_color'] ?? '#0F172A',
            'accent_color'    => $brain['accent_color'] ?? '#10B981',
            'typography'      => $brain['typography'] ?? 'Plus Jakarta Sans'
        ];

        $stBatches = $this->pdo->prepare("
            SELECT b.*,
                   (SELECT COUNT(*) FROM ai_social_posts p WHERE p.batch_id = b.id) as total_posts,
                   (SELECT COUNT(*) FROM ai_social_posts p WHERE p.batch_id = b.id AND p.status IN ('approved', 'scheduled', 'published')) as approved_posts,
                   (SELECT COUNT(*) FROM ai_social_posts p WHERE p.batch_id = b.id AND p.status = 'changes_requested') as changes_posts
            FROM ai_social_batches b
            WHERE b.project_id = ?
            ORDER BY b.id DESC
        ");
        $stBatches->execute([$projectId]);
        $batches = $stBatches->fetchAll(PDO::FETCH_ASSOC);
        foreach ($batches as &$bt) {
            $bt['approval_url'] = $this->onboarding->getBaseAppUrl() . '/aprovacao_social.php?token=' . urlencode($bt['public_token']);
        }

        $activeBatchId = $batchId ?: (!empty($batches[0]['id']) ? (int)$batches[0]['id'] : 0);
        $posts = [];
        if ($activeBatchId > 0) {
            $stPosts = $this->pdo->prepare("SELECT * FROM ai_social_posts WHERE batch_id = ? AND project_id = ? ORDER BY scheduled_at ASC, id ASC");
            $stPosts->execute([$activeBatchId, $projectId]);
            $posts = $stPosts->fetchAll(PDO::FETCH_ASSOC);
            foreach ($posts as &$po) {
                $po = $this->hydratePostRow($po);
            }
        }

        // KPIs globais do projeto
        $stKpi = $this->pdo->prepare("
            SELECT
                COUNT(*) as total,
                SUM(status = 'awaiting_client') as awaiting,
                SUM(status IN ('approved', 'scheduled')) as approved_or_sched,
                SUM(status = 'published') as published,
                SUM(status = 'changes_requested') as changes
            FROM ai_social_posts
            WHERE project_id = ?
        ");
        $stKpi->execute([$projectId]);
        $kpis = $stKpi->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'awaiting' => 0, 'approved_or_sched' => 0, 'published' => 0, 'changes' => 0];

        return [
            'project'           => $project,
            'brand_kit'         => $brandKit,
            'social_guidelines' => $brain['social_guidelines'] ?? '',
            'accounts'          => $accounts,
            'batches'           => $batches,
            'active_batch_id'   => $activeBatchId,
            'posts'             => $posts,
            'kpis'              => $kpis
        ];
    }

    /**
     * Gera um Calendário Editorial Mensal Completo com IA (Posts + Carrosséis + Roteiros de Reels)
     */
    public function generateMonthlyCalendar(int $projectId, array $options = []): array {
        @set_time_limit(240);

        $pkg = $this->onboarding->getProjectBrainPackage($projectId);
        $project = $pkg['project'];
        $clientId = (int)$project['client_id'];
        $brain = $pkg['brain'] ?: [];

        $refMonth = preg_match('/^\d{4}-\d{2}$/', (string)($options['reference_month'] ?? ''))
            ? $options['reference_month']
            : date('Y-m');
        $qty = max(3, min(16, (int)($options['posts_qty'] ?? 8)));
        $visualTemplate = in_array(($options['visual_template'] ?? ''), ['modern_dark', 'clean_authority', 'bold_gradient', 'editorial_minimal'], true)
            ? $options['visual_template']
            : 'modern_dark';
        $campaignFocus = trim((string)($options['campaign_focus'] ?? ''));
        $defaultTime = preg_match('/^\d{2}:\d{2}$/', (string)($options['default_time'] ?? '')) ? $options['default_time'] : '18:00';
        $platform = in_array(($options['platform'] ?? ''), ['instagram', 'facebook', 'linkedin', 'tiktok', 'youtube'], true) ? $options['platform'] : 'instagram';

        $validFormatsAll = ['single_card', 'carousel', 'reels_script', 'story'];
        $allowedFormats = [];
        if (!empty($options['post_formats']) && is_array($options['post_formats'])) {
            foreach ($options['post_formats'] as $pf) {
                if (in_array($pf, $validFormatsAll, true)) $allowedFormats[] = $pf;
            }
        }
        if (empty($allowedFormats)) {
            $allowedFormats = ($platform === 'tiktok' || $platform === 'youtube')
                ? ['reels_script']
                : (($platform === 'linkedin') ? ['single_card', 'carousel'] : ['single_card', 'carousel', 'reels_script', 'story']);
        }
        $formatsListStr = implode(', ', $allowedFormats);

        // Montar contexto rico do projeto (Dossiê + Briefings)
        $contextLines = [];
        $contextLines[] = "EMPRESA / MARCA: {$project['client_name']}\nPROJETO: {$project['name']}";
        if (!empty($brain)) {
            $contextLines[] = "DOSSIÊ ESTRATÉGICO DO PROJETO:\n"
                . "- Nicho: " . ($brain['niche'] ?? '') . "\n"
                . "- Público-Alvo: " . ($brain['target_audience'] ?? '') . "\n"
                . "- Proposta de Valor: " . ($brain['value_proposition'] ?? '') . "\n"
                . "- Tom de Voz: " . ($brain['tone_of_voice'] ?? '') . "\n"
                . "- Escopo/Diretrizes: " . ($brain['scope_summary'] ?? '')
                . (!empty($brain['social_guidelines']) ? "\n- INSTRUÇÕES FIXAS DE PRODUÇÃO DE CONTEÚDO: " . $brain['social_guidelines'] : '');
        }

        $stBr = $this->pdo->prepare("SELECT answers_json, conversation_json FROM briefings WHERE project_id = ? ORDER BY id DESC LIMIT 2");
        $stBr->execute([$projectId]);
        foreach ($stBr->fetchAll(PDO::FETCH_ASSOC) as $br) {
            $ans = !empty($br['answers_json']) ? (json_decode($br['answers_json'], true) ?: []) : [];
            if (!empty($ans)) {
                $bTxt = ["INFORMAÇÕES DO BRIEFING:"];
                foreach ($ans as $k => $v) {
                    $val = is_array($v) ? implode(', ', $v) : (string)$v;
                    if (trim($val) !== '') $bTxt[] = "• {$k}: {$val}";
                }
                $contextLines[] = implode("\n", $bTxt);
            }
        }
        $fullContext = implode("\n\n---\n\n", $contextLines);

        // Gerar datas sugeridas distribuídas no mês de referência
        $scheduleSlots = $this->buildSuggestedScheduleDates($refMonth, $qty, $defaultTime);

        $agent = $this->engine->getAgent('social_strategist');
        $systemPrompt = ($agent['system_prompt'] ?? 'Você é Diretor de Arte Sênior e Estrategista de Social Media da 3 Pixel Design.')
            . "\n\nREGRAS OBRIGATÓRIAS DE DIREÇÃO DE ARTE DE AGÊNCIA:\n"
            . "1. Crie exatamente {$qty} publicações estratégicas para a rede `{$platform}`, distribuídas APENAS entre os seguintes tipos de postagem (`post_format`): [{$formatsListStr}]. (Use `carousel` com 5 slides, `single_card` com 1 slide, `story` com 1-3 slides verticais rápidos, e `reels_script` com Capa + roteiro cena a cena).\n"
            . "2. NUNCA USE LAYOUTS REPETITIVOS OU SIMPLÓRIOS! Em CADA slide (`slides`), escolha o `layout_type` ideal variando entre:\n"
            . "   - `hero_photo_cinema`: Fotografia realista de pessoa/ambiente em tela cheia com iluminação dramática, badge glassmorphism e título editorial gigante.\n"
            . "   - `device_mockup_iphone`: Foto de fundo + Mockup 3D realista de iPhone na tela mostrando conversa real de cliente no WhatsApp / resultado (preencha `mockup_title` e `mockup_line`!).\n"
            . "   - `device_mockup_macbook`: Foto de ambiente/executivo + Mockup realista de Notebook/Site de alta conversão aberto na tela (preencha `mockup_title` e `mockup_line`!).\n"
            . "   - `editorial_magazine`: Layout de revista premium com foto real em moldura superior arredondada + tipografia editorial contrastante embaixo.\n"
            . "   - `split_comparison`: Comparativo visual forte Antes vs. Depois / Erro Comum vs. Método Profissional (preencha `compare_bad` e `compare_good`!).\n"
            . "   - `bento_metrics`: Grid moderno estilo Apple Bento com card de métrica de impacto (`metric_value` ex: '+3,4x' e `metric_label` ex: 'Mais Pedidos no WhatsApp') + foto em recorte.\n"
            . "3. Em CADA slide que leva foto (`hero_photo_cinema`, `device_mockup_iphone`, `device_mockup_macbook`, `editorial_magazine`, `bento_metrics`), escreva um `image_prompt` EM INGLÊS descrevendo uma fotografia comercial realista com PESSOAS REAIS brasileiras ou ambiente moderno do nicho do cliente (ex: 'Confident Brazilian business owner smiling while checking smartphone in modern glass office, warm cinematic lighting').\n"
            . "4. Indique em `highlight_phrase` 1 a 3 palavras exatas do `headline` para receberem destaque tipográfico na cor de acento!";

        $userPrompt = "
MÊS DE REFERÊNCIA: {$refMonth} | REDE PRINCIPAL: {$platform} | QUANTIDADE: {$qty} posts
" . ($campaignFocus !== '' ? "FOCO / CAMPANHA ESPECÍFICA DESTE MÊS: {$campaignFocus}\n" : "") . "

CONTEXTO COMPLETO DO PROJETO E CLIENTE:
{$fullContext}

RETORNE APENAS UM JSON VÁLIDO NESTE FORMATO EXATO:
{
  \"batch_title\": \"Calendário Editorial Estratégico — {$refMonth}\",
  \"strategy_summary\": \"Resumo executivo da linha editorial, distribuição de funil (topo/meio/fundo) e foco comercial deste lote\",
  \"posts\": [
    {
      \"post_format\": \"carousel\",
      \"pillar_tag\": \"Autoridade | Quebra de Objeção | Prova Social | Educativo | Oferta Direta\",
      \"theme_title\": \"Título interno curto do tema do post\",
      \"visual_template\": \"{$visualTemplate}\",
      \"slides\": [
        {
          \"slide_number\": 1,
          \"layout_type\": \"device_mockup_iphone\",
          \"badge\": \"Tag curta no topo\",
          \"headline\": \"Título magnético da capa ou slide\",
          \"highlight_phrase\": \"trecho exato do headline para destacar\",
          \"body\": \"Subtítulo complementar escaneável (máx 140 caracteres)\",
          \"image_prompt\": \"Photorealistic portrait of a smiling Brazilian entrepreneur holding a smartphone in a modern sunlit office, shallow depth of field\",
          \"mockup_title\": \"Novo Lead no WhatsApp\",
          \"mockup_line\": \"Olá! Vi o site novo de vocês e quero fechar orçamento hoje 🚀\",
          \"compare_bad\": \"Site lento, confuso e sem botão claro de contato\",
          \"compare_good\": \"Página rápida focada em gerar conversas reais no WhatsApp\",
          \"metric_value\": \"+340%\",
          \"metric_label\": \"Aumento em Orçamentos\",
          \"cta_hint\": \"Arraste para o lado →\"
        }
      ],
      \"reels_script\": {
        \"hook_3s\": \"Apenas se post_format for reels_script: frase exata dos primeiros 3 segundos\",
        \"audio_vibe\": \"Sugestão de trilha ou áudio\",
        \"scenes\": [
          {
            \"time\": \"00-03s\",
            \"visual\": \"O que aparece na câmera/tela\",
            \"spoken\": \"Fala exata da locução/apresentador\",
            \"text_overlay\": \"Legenda dinâmica na tela\"
          }
        ]
      },
      \"caption\": \"Legenda completa, persuasiva, escaneável com quebras de linha e chamada para ação final\",
      \"hashtags\": \"#hashtag1 #hashtag2 #hashtag3 #hashtag4 #hashtag5\"
    }
  ]
}
";

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, [
            'provider'    => $agent['provider'] ?? 'gemini',
            'model'       => $agent['model'] ?? 'gemini-flash-latest',
            'temperature' => 0.65,
            'max_tokens'  => 24576,
            'timeout'     => 120,
            'json_mode'   => true,
            'agent_slug'  => 'social_strategist'
        ]);

        if (!$llmRes['success'] || empty($llmRes['content'])) {
            throw new Exception('Falha ao gerar calendário com IA: ' . ($llmRes['error'] ?? 'Sem resposta da IA'));
        }

        $parsed = json_decode($this->extractJson($llmRes['content']), true);
        if (!is_array($parsed) || empty($parsed['posts']) || !is_array($parsed['posts'])) {
            throw new Exception('A IA retornou um formato inesperado. Tente gerar novamente.');
        }

        // Garantir pasta física do mês no cofre do projeto
        $this->onboarding->getProjectVaultDir($clientId, $projectId, 'social/' . $refMonth);

        $batchToken = bin2hex(random_bytes(24));
        $batchTitle = trim((string)($parsed['batch_title'] ?? "Calendário Editorial — {$refMonth}"));
        $strategySummary = trim((string)($parsed['strategy_summary'] ?? ''));

        $this->pdo->prepare("
            INSERT INTO ai_social_batches (
                public_token, project_id, client_id, reference_month, title, strategy_summary, status, created_by, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, 'draft', ?, NOW())
        ")->execute([
            $batchToken,
            $projectId,
            $clientId,
            $refMonth,
            $batchTitle,
            $strategySummary,
            $options['user_id'] ?? 1
        ]);
        $batchId = (int)$this->pdo->lastInsertId();

        $stmtPost = $this->pdo->prepare("
            INSERT INTO ai_social_posts (
                batch_id, public_token, project_id, client_id, scheduled_at, platform, post_format,
                pillar_tag, theme_title, visual_template, slides_json, reels_script_json, caption, hashtags, status, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', NOW())
        ");

        $validFormats = ['single_card', 'carousel', 'reels_script', 'story'];
        $validTemplates = ['modern_dark', 'clean_authority', 'bold_gradient', 'editorial_minimal'];

        foreach (array_values($parsed['posts']) as $idx => $p) {
            $fmt = in_array(($p['post_format'] ?? ''), $allowedFormats, true)
                ? $p['post_format']
                : $allowedFormats[$idx % count($allowedFormats)];
            $tpl = in_array(($p['visual_template'] ?? ''), $validTemplates, true) ? $p['visual_template'] : $visualTemplate;
            $schedDate = $scheduleSlots[$idx] ?? date('Y-m-d H:i:s', strtotime('+' . ($idx + 1) . ' days 18:00'));

            $slides = is_array($p['slides'] ?? null) && !empty($p['slides'])
                ? $p['slides']
                : [['slide_number' => 1, 'badge' => $p['pillar_tag'] ?? 'Destaque', 'headline' => $p['theme_title'] ?? 'Destaque', 'body' => '', 'cta_hint' => 'Saiba mais']];

            $reelsJson = ($fmt === 'reels_script' && !empty($p['reels_script']))
                ? json_encode($p['reels_script'], JSON_UNESCAPED_UNICODE)
                : null;

            $stmtPost->execute([
                $batchId,
                bin2hex(random_bytes(20)),
                $projectId,
                $clientId,
                $schedDate,
                $platform,
                $fmt,
                mb_substr(trim((string)($p['pillar_tag'] ?? 'Conteúdo')), 0, 75),
                mb_substr(trim((string)($p['theme_title'] ?? ('Post #' . ($idx + 1)))), 0, 250),
                $tpl,
                json_encode($slides, JSON_UNESCAPED_UNICODE),
                $reelsJson,
                trim((string)($p['caption'] ?? '')),
                trim((string)($p['hashtags'] ?? ''))
            ]);
            $insertedPostId = (int)$this->pdo->lastInsertId();

            // Já gerar automaticamente a Fotografia IA da Capa (Slide 0) dos primeiros posts para o feed já nascer com fotos reais exclusivas!
            if ($insertedPostId > 0 && $idx < 4 && !empty($slides[0]['image_prompt'])) {
                try {
                    $this->generateSlideAiPhoto($insertedPostId, 0, (string)$slides[0]['image_prompt']);
                } catch (Throwable $eImg) {}
            }
        }

        // Registrar também em ai_deliverables para aparecer unificado na Central de Aprovação do Portal do Cliente quando enviado!
        $approvalUrl = $this->onboarding->getBaseAppUrl() . '/aprovacao_social.php?token=' . urlencode($batchToken);
        $this->pdo->prepare("
            INSERT INTO ai_deliverables (
                public_token, client_id, project_id, module, deliverable_type, title, version, status, preview_url, content_json, created_at
            ) VALUES (?, ?, ?, 'social', 'social_calendar', ?, 1, 'internal_review', ?, ?, NOW())
        ")->execute([
            $batchToken,
            $clientId,
            $projectId,
            $batchTitle,
            $approvalUrl,
            json_encode(['batch_id' => $batchId, 'reference_month' => $refMonth], JSON_UNESCAPED_UNICODE)
        ]);

        return [
            'success'      => true,
            'batch_id'     => $batchId,
            'public_token' => $batchToken,
            'approval_url' => $approvalUrl,
            'posts_count'  => count($parsed['posts'])
        ];
    }

    /**
     * Atualiza manualmente um Post (slides, legenda, hashtags, agendamento, template visual)
     */
    public function updatePostManual(int $postId, array $data): array {
        $st = $this->pdo->prepare("SELECT * FROM ai_social_posts WHERE id = ? LIMIT 1");
        $st->execute([$postId]);
        $post = $st->fetch(PDO::FETCH_ASSOC);
        if (!$post) throw new Exception('Post não encontrado.');

        $slidesJson = isset($data['slides']) && is_array($data['slides'])
            ? json_encode($data['slides'], JSON_UNESCAPED_UNICODE)
            : $post['slides_json'];
        $reelsJson = isset($data['reels_script']) && is_array($data['reels_script'])
            ? json_encode($data['reels_script'], JSON_UNESCAPED_UNICODE)
            : $post['reels_script_json'];

        $schedAt = !empty($data['scheduled_at']) ? str_replace('T', ' ', $data['scheduled_at']) : $post['scheduled_at'];
        if (strlen((string)$schedAt) === 16) $schedAt .= ':00';

        $newStatus = $post['status'];
        if (!empty($data['status']) && in_array($data['status'], ['draft', 'awaiting_client', 'approved', 'scheduled'], true)) {
            $newStatus = $data['status'];
        }

        $platform = in_array(($data['platform'] ?? ''), ['instagram', 'facebook', 'linkedin', 'tiktok', 'youtube'], true)
            ? $data['platform']
            : $post['platform'];
        $postFormat = in_array(($data['post_format'] ?? ''), ['single_card', 'carousel', 'reels_script', 'story'], true)
            ? $data['post_format']
            : $post['post_format'];
        $videoUrl = array_key_exists('video_url', $data)
            ? (trim((string)$data['video_url']) !== '' ? trim((string)$data['video_url']) : null)
            : ($post['video_url'] ?? null);

        $this->pdo->prepare("
            UPDATE ai_social_posts
            SET theme_title = ?,
                platform = ?,
                post_format = ?,
                visual_template = ?,
                scheduled_at = ?,
                slides_json = ?,
                reels_script_json = ?,
                caption = ?,
                hashtags = ?,
                video_url = ?,
                production_notes = ?,
                status = ?
            WHERE id = ?
        ")->execute([
            trim((string)($data['theme_title'] ?? $post['theme_title'])),
            $platform,
            $postFormat,
            $data['visual_template'] ?? $post['visual_template'],
            $schedAt,
            $slidesJson,
            $reelsJson,
            trim((string)($data['caption'] ?? $post['caption'])),
            trim((string)($data['hashtags'] ?? $post['hashtags'])),
            $videoUrl,
            array_key_exists('production_notes', $data) ? trim((string)$data['production_notes']) : ($post['production_notes'] ?? null),
            $newStatus,
            $postId
        ]);

        $st->execute([$postId]);
        return ['success' => true, 'post' => $this->hydratePostRow($st->fetch(PDO::FETCH_ASSOC))];
    }

    /**
     * Salva rapidamente a Nota & Instrução Interna de Produção de um Post específico (invisível ao cliente)
     */
    public function savePostProductionNote(int $postId, string $note): array {
        $this->pdo->prepare("UPDATE ai_social_posts SET production_notes = ? WHERE id = ?")
            ->execute([trim($note) !== '' ? trim($note) : null, $postId]);
        return ['success' => true, 'message' => 'Anotação de produção salva neste post!'];
    }

    /**
     * Salva diretrizes gerais de produção do projeto no Dossiê
     */
    public function saveProjectSocialGuidelines(int $projectId, string $guidelines): array {
        $stP = $this->pdo->prepare("SELECT client_id FROM projects WHERE id = ? LIMIT 1");
        $stP->execute([$projectId]);
        $clientId = (int)$stP->fetchColumn();
        if ($clientId <= 0) throw new Exception('Projeto inválido.');

        $this->pdo->prepare("
            INSERT INTO ai_project_brains (project_id, client_id, social_guidelines)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE social_guidelines = VALUES(social_guidelines)
        ")->execute([$projectId, $clientId, trim($guidelines)]);

        return ['success' => true, 'message' => 'Diretrizes de produção salvas!'];
    }

    /**
     * Reescreve/ajusta um Post específico usando IA (pedido do Gestor ou do Cliente!)
     */
    public function revisePostWithAI(int $postId, string $instruction): array {
        $st = $this->pdo->prepare("
            SELECT sp.*, p.name as project_name, c.name as client_name
            FROM ai_social_posts sp
            JOIN projects p ON p.id = sp.project_id
            JOIN clients c ON c.id = sp.client_id
            WHERE sp.id = ?
            LIMIT 1
        ");
        $st->execute([$postId]);
        $post = $st->fetch(PDO::FETCH_ASSOC);
        if (!$post) throw new Exception('Post não encontrado.');

        $agent = $this->engine->getAgent('social_strategist');
        $systemPrompt = $agent['system_prompt'] ?? 'Você é Diretor Criativo de Social Media da 3 Pixel Design.';

        $prodNotesBlock = !empty($post['production_notes'])
            ? "\nINSTRUÇÃO INTERNA DE PRODUÇÃO DESTE POST (RESPEITE RIGOROSAMENTE):\n\"{$post['production_notes']}\"\n"
            : "";

        $userPrompt = "
Reescreva/ajuste o post abaixo da marca '{$post['client_name']}' (Formato: {$post['post_format']}) aplicando EXATAMENTE este pedido de ajuste:
\"{$instruction}\"
{$prodNotesBlock}
POST ATUAL:
- Tema: {$post['theme_title']}
- Slides atuais: {$post['slides_json']}
- Roteiro Reels atual: " . ($post['reels_script_json'] ?: 'null') . "
- Legenda atual: {$post['caption']}
- Hashtags atuais: {$post['hashtags']}

IMPORTANTE: Mantenha ou melhore os campos visuais ricos de cada slide (`layout_type` entre hero_photo_cinema, device_mockup_iphone, device_mockup_macbook, editorial_magazine, split_comparison, bento_metrics; `highlight_phrase`, `image_prompt`, `photo_url` se já existir, `mockup_title`, `mockup_line`, `compare_bad`, `compare_good`, `metric_value`, `metric_label`).

RETORNE APENAS UM JSON VÁLIDO:
{
  \"theme_title\": \"Título atualizado\",
  \"slides\": [
    {
      \"slide_number\": 1,
      \"layout_type\": \"device_mockup_iphone\",
      \"badge\": \"...\",
      \"headline\": \"...\",
      \"highlight_phrase\": \"...\",
      \"body\": \"...\",
      \"image_prompt\": \"...\",
      \"photo_url\": \"...\",
      \"mockup_title\": \"...\",
      \"mockup_line\": \"...\",
      \"compare_bad\": \"...\",
      \"compare_good\": \"...\",
      \"metric_value\": \"...\",
      \"metric_label\": \"...\",
      \"cta_hint\": \"...\"
    }
  ],
  \"reels_script\": null,
  \"caption\": \"Nova legenda completa\",
  \"hashtags\": \"#novashashtags\"
}
";

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, [
            'provider'    => $agent['provider'] ?? 'gemini',
            'model'       => $agent['model'] ?? 'gemini-flash-latest',
            'temperature' => 0.6,
            'max_tokens'  => 8192,
            'json_mode'   => true,
            'agent_slug'  => 'social_strategist'
        ]);

        if (!$llmRes['success'] || empty($llmRes['content'])) {
            throw new Exception('Falha ao ajustar post com IA.');
        }

        $parsed = json_decode($this->extractJson($llmRes['content']), true);
        if (!is_array($parsed) || empty($parsed['slides'])) {
            throw new Exception('A IA retornou dados incompletos para o post.');
        }

        // Limpar imagens renderizadas antigas pois o texto da arte mudou
        $this->pdo->prepare("
            UPDATE ai_social_posts
            SET theme_title = ?,
                slides_json = ?,
                reels_script_json = ?,
                caption = ?,
                hashtags = ?,
                rendered_images_json = NULL,
                status = CASE WHEN status = 'changes_requested' THEN 'awaiting_client' ELSE status END
            WHERE id = ?
        ")->execute([
            $parsed['theme_title'] ?? $post['theme_title'],
            json_encode($parsed['slides'], JSON_UNESCAPED_UNICODE),
            !empty($parsed['reels_script']) ? json_encode($parsed['reels_script'], JSON_UNESCAPED_UNICODE) : $post['reels_script_json'],
            $parsed['caption'] ?? $post['caption'],
            $parsed['hashtags'] ?? $post['hashtags'],
            $postId
        ]);

        $st2 = $this->pdo->prepare("SELECT * FROM ai_social_posts WHERE id = ?");
        $st2->execute([$postId]);
        return ['success' => true, 'post' => $this->hydratePostRow($st2->fetch(PDO::FETCH_ASSOC))];
    }

    /**
     * Salva no cofre do projeto os PNGs de alta definição (1080x1350 / 1080x1920) exportados pelo Estúdio
     */
    public function saveRenderedSlidePngs(int $postId, array $dataUrls): array {
        $st = $this->pdo->prepare("
            SELECT sp.*, b.reference_month
            FROM ai_social_posts sp
            JOIN ai_social_batches b ON b.id = sp.batch_id
            WHERE sp.id = ?
            LIMIT 1
        ");
        $st->execute([$postId]);
        $post = $st->fetch(PDO::FETCH_ASSOC);
        if (!$post) throw new Exception('Post não encontrado.');

        $clientId = (int)$post['client_id'];
        $projectId = (int)$post['project_id'];
        $month = $post['reference_month'] ?: date('Y-m');
        $absDir = $this->onboarding->getProjectVaultDir($clientId, $projectId, 'social/' . $month);

        $savedUrls = [];
        foreach (array_values($dataUrls) as $idx => $dataUrl) {
            if (!preg_match('/^data:image\/(png|jpeg);base64,(.+)$/', (string)$dataUrl, $m)) continue;
            $ext = $m[1] === 'jpeg' ? 'jpg' : 'png';
            $bin = base64_decode($m[2]);
            if (!$bin || strlen($bin) < 200) continue;

            $fName = "post_{$postId}_slide_" . ($idx + 1) . '_' . time() . '.' . $ext;
            @file_put_contents($absDir . '/' . $fName, $bin);
            $rel = "uploads/agency360/clients/{$clientId}/projects/{$projectId}/social/{$month}/{$fName}";
            $savedUrls[] = [
                'slide' => $idx + 1,
                'path'  => $rel,
                'url'   => $this->onboarding->resolvePublicUrl($rel)
            ];
        }

        if (empty($savedUrls)) {
            throw new Exception('Nenhuma imagem válida recebida para salvar.');
        }

        $this->pdo->prepare("UPDATE ai_social_posts SET rendered_images_json = ? WHERE id = ?")
            ->execute([json_encode($savedUrls, JSON_UNESCAPED_UNICODE), $postId]);

        return ['success' => true, 'images' => $savedUrls];
    }

    /**
     * Gera uma Fotografia Hiper-Realista com IA (Gemini Image / Imagen) para um slide específico e salva no cofre!
     */
    public function generateSlideAiPhoto(int $postId, int $slideIndex = 0, string $customPrompt = ''): array {
        $st = $this->pdo->prepare("
            SELECT sp.*, b.reference_month, c.name as client_name
            FROM ai_social_posts sp
            JOIN ai_social_batches b ON b.id = sp.batch_id
            JOIN clients c ON c.id = sp.client_id
            WHERE sp.id = ?
            LIMIT 1
        ");
        $st->execute([$postId]);
        $post = $st->fetch(PDO::FETCH_ASSOC);
        if (!$post) throw new Exception('Post não encontrado.');

        $slides = !empty($post['slides_json']) ? (json_decode($post['slides_json'], true) ?: []) : [];
        if (!isset($slides[$slideIndex])) {
            $slideIndex = 0;
        }
        $slide = $slides[$slideIndex] ?? [];
        $prompt = trim($customPrompt) !== ''
            ? trim($customPrompt)
            : trim((string)($slide['image_prompt'] ?? 'Confident Brazilian business professional smiling naturally in a bright modern contemporary office, shallow depth of field, Sony A7R V 85mm editorial portrait'));

        $imgRes = $this->engine->generateImage($prompt, ['aspect_ratio' => '3:4']);
        if (empty($imgRes['success']) || empty($imgRes['binary'])) {
            throw new Exception($imgRes['error'] ?? 'Falha ao gerar fotografia com IA.');
        }

        $clientId = (int)$post['client_id'];
        $projectId = (int)$post['project_id'];
        $month = $post['reference_month'] ?: date('Y-m');
        $absDir = $this->onboarding->getProjectVaultDir($clientId, $projectId, 'social/' . $month);

        $ext = (strpos(($imgRes['mime_type'] ?? ''), 'jpeg') !== false) ? 'jpg' : 'png';
        $fileName = "ai_photo_p{$postId}_s" . ($slideIndex + 1) . '_' . time() . '.' . $ext;
        @file_put_contents($absDir . '/' . $fileName, $imgRes['binary']);

        $relPath = "uploads/agency360/clients/{$clientId}/projects/{$projectId}/social/{$month}/{$fileName}";
        $pubUrl = $this->onboarding->resolvePublicUrl($relPath);

        $slides[$slideIndex]['photo_url'] = $pubUrl;
        $slides[$slideIndex]['image_prompt'] = $prompt;

        $this->pdo->prepare("UPDATE ai_social_posts SET slides_json = ?, rendered_images_json = NULL WHERE id = ?")
            ->execute([json_encode($slides, JSON_UNESCAPED_UNICODE), $postId]);

        $st->execute([$postId]);
        return [
            'success'        => true,
            'photo_url'      => $pubUrl,
            'provider_model' => $imgRes['provider_model'] ?? 'gemini',
            'post'           => $this->hydratePostRow($st->fetch(PDO::FETCH_ASSOC))
        ];
    }

    /**
     * Faz upload de uma Foto Real do Cliente / Equipe / Produto direto para um Slide específico
     */
    public function uploadSlideCustomPhoto(int $postId, int $slideIndex, array $file): array {
        $st = $this->pdo->prepare("
            SELECT sp.*, b.reference_month
            FROM ai_social_posts sp
            JOIN ai_social_batches b ON b.id = sp.batch_id
            WHERE sp.id = ?
            LIMIT 1
        ");
        $st->execute([$postId]);
        $post = $st->fetch(PDO::FETCH_ASSOC);
        if (!$post) throw new Exception('Post não encontrado.');

        if (empty($file['tmp_name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new Exception('Selecione uma imagem válida.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        $allowed = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
        if (!isset($allowed[$mime])) {
            throw new Exception('Envie PNG, JPG ou WebP.');
        }

        $clientId = (int)$post['client_id'];
        $projectId = (int)$post['project_id'];
        $month = $post['reference_month'] ?: date('Y-m');
        $absDir = $this->onboarding->getProjectVaultDir($clientId, $projectId, 'social/' . $month);

        $fileName = "upload_p{$postId}_s" . ($slideIndex + 1) . '_' . time() . '.' . $allowed[$mime];
        if (!move_uploaded_file($file['tmp_name'], $absDir . '/' . $fileName)) {
            throw new Exception('Erro ao salvar foto enviada.');
        }

        $relPath = "uploads/agency360/clients/{$clientId}/projects/{$projectId}/social/{$month}/{$fileName}";
        $pubUrl = $this->onboarding->resolvePublicUrl($relPath);

        $slides = !empty($post['slides_json']) ? (json_decode($post['slides_json'], true) ?: []) : [];
        if (!isset($slides[$slideIndex])) $slideIndex = 0;
        $slides[$slideIndex]['photo_url'] = $pubUrl;

        $this->pdo->prepare("UPDATE ai_social_posts SET slides_json = ?, rendered_images_json = NULL WHERE id = ?")
            ->execute([json_encode($slides, JSON_UNESCAPED_UNICODE), $postId]);

        $st->execute([$postId]);
        return ['success' => true, 'photo_url' => $pubUrl, 'post' => $this->hydratePostRow($st->fetch(PDO::FETCH_ASSOC))];
    }

    /**
     * Faz upload de um Vídeo Real (.mp4, .mov, .webm) para Reels / Story / TikTok / Shorts e salva no cofre do projeto
     */
    public function uploadPostVideo(int $postId, array $file): array {
        $st = $this->pdo->prepare("
            SELECT sp.*, b.reference_month
            FROM ai_social_posts sp
            JOIN ai_social_batches b ON b.id = sp.batch_id
            WHERE sp.id = ?
            LIMIT 1
        ");
        $st->execute([$postId]);
        $post = $st->fetch(PDO::FETCH_ASSOC);
        if (!$post) throw new Exception('Post não encontrado.');

        if (empty($file['tmp_name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errCode = $file['error'] ?? -1;
            if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
                throw new Exception('O vídeo excede o limite de upload do servidor. Tente um arquivo menor ou cole o link direto do MP4.');
            }
            throw new Exception('Selecione um arquivo de vídeo válido (.mp4, .mov ou .webm).');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        $allowed = [
            'video/mp4'        => 'mp4',
            'video/quicktime'  => 'mov',
            'video/webm'       => 'webm',
            'application/octet-stream' => strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION))
        ];
        $ext = $allowed[$mime] ?? strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
        if (!in_array($ext, ['mp4', 'mov', 'webm', 'm4v'], true)) {
            throw new Exception('Formato de vídeo não suportado. Envie MP4, MOV ou WebM.');
        }

        $clientId = (int)$post['client_id'];
        $projectId = (int)$post['project_id'];
        $month = $post['reference_month'] ?: date('Y-m');
        $absDir = $this->onboarding->getProjectVaultDir($clientId, $projectId, 'social/' . $month);

        $fileName = "video_p{$postId}_" . time() . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $absDir . '/' . $fileName)) {
            throw new Exception('Erro ao salvar o vídeo no servidor.');
        }

        $relPath = "uploads/agency360/clients/{$clientId}/projects/{$projectId}/social/{$month}/{$fileName}";
        $pubUrl = $this->onboarding->resolvePublicUrl($relPath);

        $this->pdo->prepare("UPDATE ai_social_posts SET custom_media_path = ?, video_url = ? WHERE id = ?")
            ->execute([$relPath, $pubUrl, $postId]);

        $st->execute([$postId]);
        return ['success' => true, 'video_url' => $pubUrl, 'post' => $this->hydratePostRow($st->fetch(PDO::FETCH_ASSOC))];
    }

    /**
     * Salva ou limpa a URL de vídeo de um post (para MP4 hospedado externamente ou remoção)
     */
    public function savePostVideoUrl(int $postId, string $videoUrl): array {
        $clean = trim($videoUrl);
        $this->pdo->prepare("UPDATE ai_social_posts SET video_url = ? WHERE id = ?")
            ->execute([$clean !== '' ? $clean : null, $postId]);
        $st = $this->pdo->prepare("SELECT * FROM ai_social_posts WHERE id = ?");
        $st->execute([$postId]);
        return ['success' => true, 'video_url' => $clean, 'post' => $this->hydratePostRow($st->fetch(PDO::FETCH_ASSOC))];
    }

    /**
     * Troca rapidamente o Layout Gráfico de um Slide específico (1 clique no Estúdio)
     */
    public function changeSlideLayout(int $postId, int $slideIndex, string $layoutType): array {
        $st = $this->pdo->prepare("SELECT * FROM ai_social_posts WHERE id = ? LIMIT 1");
        $st->execute([$postId]);
        $post = $st->fetch(PDO::FETCH_ASSOC);
        if (!$post) throw new Exception('Post não encontrado.');

        $validLayouts = [
            'hero_photo_cinema',
            'device_mockup_iphone',
            'device_mockup_macbook',
            'editorial_magazine',
            'split_comparison',
            'bento_metrics'
        ];
        if (!in_array($layoutType, $validLayouts, true)) {
            $layoutType = 'hero_photo_cinema';
        }

        $slides = !empty($post['slides_json']) ? (json_decode($post['slides_json'], true) ?: []) : [];
        if (!isset($slides[$slideIndex])) $slideIndex = 0;
        $slides[$slideIndex]['layout_type'] = $layoutType;

        $this->pdo->prepare("UPDATE ai_social_posts SET slides_json = ?, rendered_images_json = NULL WHERE id = ?")
            ->execute([json_encode($slides, JSON_UNESCAPED_UNICODE), $postId]);

        $st->execute([$postId]);
        return ['success' => true, 'post' => $this->hydratePostRow($st->fetch(PDO::FETCH_ASSOC))];
    }

    /**
     * Envia o Lote Mensal para aprovação do Cliente (WhatsApp + E-mail + Central de Aprovação do Portal)
     */
    public function sendBatchToClient(int $batchId, array $options = []): array {
        $st = $this->pdo->prepare("
            SELECT b.*, p.name as project_name,
                   c.name as client_name, c.email as client_email, c.phone as client_phone, c.mobile_phone as client_mobile
            FROM ai_social_batches b
            JOIN projects p ON p.id = b.project_id
            JOIN clients c ON c.id = b.client_id
            WHERE b.id = ?
            LIMIT 1
        ");
        $st->execute([$batchId]);
        $batch = $st->fetch(PDO::FETCH_ASSOC);
        if (!$batch) throw new Exception('Calendário não encontrado.');

        $this->pdo->prepare("UPDATE ai_social_batches SET status = 'awaiting_client' WHERE id = ?")->execute([$batchId]);
        $this->pdo->prepare("UPDATE ai_social_posts SET status = 'awaiting_client' WHERE batch_id = ? AND status IN ('draft', 'changes_requested')")->execute([$batchId]);
        $this->pdo->prepare("UPDATE ai_deliverables SET status = 'awaiting_client', preview_url = ? WHERE public_token = ?")
            ->execute([
                $this->onboarding->getBaseAppUrl() . '/aprovacao_social.php?token=' . urlencode($batch['public_token']),
                $batch['public_token']
            ]);

        $link = $this->onboarding->getBaseAppUrl() . '/aprovacao_social.php?token=' . urlencode($batch['public_token']);
        $firstName = explode(' ', trim($batch['client_name'] ?? 'Cliente'))[0];
        $projName = $batch['project_name'] ?? 'Redes Sociais';

        $waSent = false;
        $emailSent = false;

        if (!empty($options['send_whatsapp'])) {
            $phone = trim((string)($batch['client_mobile'] ?: ($batch['client_phone'] ?? '')));
            if ($phone !== '') {
                try {
                    $wa = WhatsAppService::getInstance($this->pdo);
                    $msg = "Olá, *{$firstName}*! Tudo bem? 📱✨\n\n"
                         . "O seu *{$batch['title']}* do projeto *{$projName}* já está pronto para aprovação!\n\n"
                         . "Você vai visualizar os posts, carrosséis e roteiros de Reels exatamente como no feed do Instagram, podendo aprovar um a um ou pedir ajustes com 1 clique:\n{$link}";
                    $wa->sendMessage($phone, $msg);
                    $waSent = true;
                } catch (Throwable $eWa) {}
            }
        }

        if (!empty($options['send_email'])) {
            $email = trim((string)($batch['client_email'] ?? ''));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                try {
                    $mailer = new MailSender();
                    $safeClient = htmlspecialchars($batch['client_name']);
                    $safeTitle = htmlspecialchars($batch['title']);
                    $html = "<div style='font-family:Arial,sans-serif;max-width:600px;margin:0 auto;background:#fff;border:1px solid #e2e8f0;border-radius:16px;overflow:hidden;'>
                        <div style='background:linear-gradient(135deg,#0f172a,#9333ea);padding:26px 30px;color:#fff;'>
                            <p style='margin:0;font-size:11px;text-transform:uppercase;letter-spacing:1.5px;color:#e9d5ff;font-weight:700;'>3 Pixel Design • Social Media Studio</p>
                            <h2 style='margin:8px 0 0;font-size:20px;'>{$safeTitle}</h2>
                        </div>
                        <div style='padding:28px 30px;color:#334155;line-height:1.6;'>
                            <p>Olá, <strong>{$safeClient}</strong>!</p>
                            <p>Preparamos as artes, carrosséis, roteiros de Reels e legendas do seu calendário editorial. Acesse o link abaixo para aprovar cada post ou solicitar ajustes:</p>
                            <p style='text-align:center;margin:26px 0;'><a href='{$link}' target='_blank' style='background:#9333ea;color:#fff;text-decoration:none;font-weight:700;padding:14px 28px;border-radius:12px;display:inline-block;'>Revisar & Aprovar Posts →</a></p>
                        </div>
                    </div>";
                    $resM = $mailer->send([
                        'to'      => [$email],
                        'subject' => "{$batch['title']} — Pronto para Aprovação",
                        'html'    => $html,
                        'text'    => "Olá {$firstName}! Revise e aprove seus posts em: {$link}"
                    ]);
                    if (!empty($resM['success'])) $emailSent = true;
                } catch (Throwable $eEm) {}
            }
        }

        return [
            'success'       => true,
            'approval_url'  => $link,
            'whatsapp_sent' => $waSent,
            'email_sent'    => $emailSent
        ];
    }

    /**
     * Salva/conecta uma Conta Social (Instagram Business / Facebook Page) ao Projeto
     */
    public function saveSocialAccount(int $projectId, array $data): array {
        $stP = $this->pdo->prepare("SELECT client_id FROM projects WHERE id = ? LIMIT 1");
        $stP->execute([$projectId]);
        $clientId = (int)$stP->fetchColumn();
        if ($clientId <= 0) throw new Exception('Projeto inválido.');

        $platform = in_array(($data['platform'] ?? ''), ['instagram', 'facebook', 'linkedin', 'tiktok'], true)
            ? $data['platform']
            : 'instagram';
        $accountName = trim((string)($data['account_name'] ?? ''));
        $handle = '@' . ltrim(trim((string)($data['account_handle'] ?? '')), '@');
        $extId = trim((string)($data['external_account_id'] ?? ''));
        $pageId = trim((string)($data['page_id'] ?? ''));
        $token = trim((string)($data['access_token'] ?? ''));

        $stChk = $this->pdo->prepare("SELECT id, access_token FROM ai_social_accounts WHERE project_id = ? AND platform = ? LIMIT 1");
        $stChk->execute([$projectId, $platform]);
        $existing = $stChk->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            $finalToken = $token !== '' ? $token : $existing['access_token'];
            $this->pdo->prepare("
                UPDATE ai_social_accounts
                SET account_name = ?, account_handle = ?, external_account_id = ?, page_id = ?, access_token = ?, status = 'active'
                WHERE id = ?
            ")->execute([$accountName, $handle, $extId, $pageId, $finalToken, (int)$existing['id']]);
        } else {
            $this->pdo->prepare("
                INSERT INTO ai_social_accounts (project_id, client_id, platform, account_name, account_handle, external_account_id, page_id, access_token, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active')
            ")->execute([$projectId, $clientId, $platform, $accountName, $handle, $extId, $pageId, $token]);
        }

        return ['success' => true, 'message' => 'Conta social salva com sucesso para este projeto!'];
    }

    /**
     * Publica um Post no Instagram Business via Meta Graph API oficial (Suporta Imagem Única e Carrossel!)
     */
    public function publishPostNow(int $postId): array {
        $st = $this->pdo->prepare("SELECT * FROM ai_social_posts WHERE id = ? LIMIT 1");
        $st->execute([$postId]);
        $post = $st->fetch(PDO::FETCH_ASSOC);
        if (!$post) throw new Exception('Post não encontrado.');

        $images = !empty($post['rendered_images_json']) ? (json_decode($post['rendered_images_json'], true) ?: []) : [];
        $hasVideo = !empty($post['video_url']);
        if ($post['post_format'] === 'reels_script' && !$hasVideo) {
            throw new Exception('Para publicar um Reels/Vídeo na Meta API, suba primeiro o arquivo .mp4 no card do post.');
        }
        if ($post['post_format'] !== 'reels_script' && empty($images)) {
            throw new Exception('Antes de publicar na API da Meta, clique em "PNG HD" no card do post para salvar as imagens em alta definição no servidor.');
        }

        $stAcc = $this->pdo->prepare("SELECT * FROM ai_social_accounts WHERE project_id = ? AND platform = 'instagram' AND status = 'active' LIMIT 1");
        $stAcc->execute([(int)$post['project_id']]);
        $acc = $stAcc->fetch(PDO::FETCH_ASSOC);
        if (!$acc || empty($acc['external_account_id']) || empty($acc['access_token'])) {
            throw new Exception('Conecte primeiro o ID da Conta Instagram Business (IG User ID) e o Access Token da Meta nas Contas deste Projeto.');
        }

        $igUserId = trim($acc['external_account_id']);
        $accessToken = trim($acc['access_token']);
        $fullCaption = trim($post['caption'] . (!empty($post['hashtags']) ? "\n\n" . $post['hashtags'] : ''));

        if ($post['post_format'] === 'reels_script' && $hasVideo) {
            $createRes = $this->metaGraphPost("https://graph.facebook.com/v20.0/{$igUserId}/media", [
                'media_type'   => 'REELS',
                'video_url'    => $post['video_url'],
                'caption'      => $fullCaption,
                'access_token' => $accessToken
            ]);
            $creationId = $createRes['id'] ?? '';
        } elseif (count($images) === 1) {
            // Publicação de Imagem Única no Instagram Graph API
            $createRes = $this->metaGraphPost("https://graph.facebook.com/v20.0/{$igUserId}/media", [
                'image_url'    => $images[0]['url'],
                'caption'      => $fullCaption,
                'access_token' => $accessToken
            ]);
            $creationId = $createRes['id'] ?? '';
        } else {
            // Publicação de Carrossel Multi-Slide no Instagram Graph API
            $childrenIds = [];
            foreach (array_slice($images, 0, 10) as $img) {
                $itemRes = $this->metaGraphPost("https://graph.facebook.com/v20.0/{$igUserId}/media", [
                    'image_url'        => $img['url'],
                    'is_carousel_item' => 'true',
                    'access_token'     => $accessToken
                ]);
                if (!empty($itemRes['id'])) {
                    $childrenIds[] = $itemRes['id'];
                }
            }
            if (count($childrenIds) < 2) {
                throw new Exception('Não foi possível criar os containers dos slides na API da Meta.');
            }
            $containerRes = $this->metaGraphPost("https://graph.facebook.com/v20.0/{$igUserId}/media", [
                'media_type'   => 'CAROUSEL',
                'children'     => implode(',', $childrenIds),
                'caption'      => $fullCaption,
                'access_token' => $accessToken
            ]);
            $creationId = $containerRes['id'] ?? '';
        }

        if ($creationId === '') {
            throw new Exception('Meta Graph API não retornou creation_id.');
        }

        // Aguardar breve processamento do container e publicar
        sleep(2);
        $pubRes = $this->metaGraphPost("https://graph.facebook.com/v20.0/{$igUserId}/media_publish", [
            'creation_id'  => $creationId,
            'access_token' => $accessToken
        ]);
        $mediaId = $pubRes['id'] ?? '';
        if ($mediaId === '') {
            throw new Exception('Falha ao finalizar media_publish na Meta API.');
        }

        $this->pdo->prepare("
            UPDATE ai_social_posts
            SET status = 'published', published_post_id = ?, published_at = NOW(), error_message = NULL
            WHERE id = ?
        ")->execute([$mediaId, $postId]);

        return ['success' => true, 'published_post_id' => $mediaId, 'message' => 'Publicado com sucesso no Instagram!'];
    }

    /**
     * Processa fila de posts agendados vencidos (usado por cron_social_publisher.php)
     */
    public function processScheduledQueue(): array {
        $stmt = $this->pdo->query("
            SELECT id FROM ai_social_posts
            WHERE status = 'scheduled'
              AND scheduled_at IS NOT NULL
              AND scheduled_at <= NOW()
            ORDER BY scheduled_at ASC
            LIMIT 15
        ");
        $ids = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
        $report = ['processed' => count($ids), 'published' => 0, 'failed' => 0, 'details' => []];

        foreach ($ids as $id) {
            try {
                $this->publishPostNow((int)$id);
                $report['published']++;
                $report['details'][] = "Post #{$id}: OK";
            } catch (Throwable $e) {
                $report['failed']++;
                $this->pdo->prepare("UPDATE ai_social_posts SET status = 'failed', error_message = ? WHERE id = ?")
                    ->execute([$e->getMessage(), (int)$id]);
                $report['details'][] = "Post #{$id}: ERRO - " . $e->getMessage();
            }
        }

        return $report;
    }

    /**
     * Leitura pública de um Lote pelo token (para aprovacao_social.php)
     */
    public function getBatchForPublicApproval(string $token): ?array {
        $st = $this->pdo->prepare("
            SELECT b.*, p.name as project_name, c.name as client_name
            FROM ai_social_batches b
            JOIN projects p ON p.id = b.project_id
            JOIN clients c ON c.id = b.client_id
            WHERE b.public_token = ?
            LIMIT 1
        ");
        $st->execute([$token]);
        $batch = $st->fetch(PDO::FETCH_ASSOC);
        if (!$batch) return null;

        $ws = $this->getProjectSocialWorkspace((int)$batch['project_id'], (int)$batch['id']);
        // Ocultar rigorosamente anotações internas da equipe na visão pública do cliente!
        $publicPosts = array_map(function($p) {
            unset($p['production_notes']);
            return $p;
        }, $ws['posts']);

        return [
            'batch'     => $batch,
            'brand_kit' => $ws['brand_kit'],
            'posts'     => $publicPosts
        ];
    }

    /**
     * Registra aprovação ou pedido de ajuste do Cliente em um post ou no calendário inteiro
     */
    public function recordClientPostDecision(string $batchToken, string $action, ?int $postId, string $authorName, string $feedback = ''): array {
        $st = $this->pdo->prepare("SELECT * FROM ai_social_batches WHERE public_token = ? LIMIT 1");
        $st->execute([$batchToken]);
        $batch = $st->fetch(PDO::FETCH_ASSOC);
        if (!$batch) throw new Exception('Calendário inválido.');

        $batchId = (int)$batch['id'];
        $authorName = trim($authorName) ?: 'Cliente';

        if ($action === 'approve_all') {
            $this->pdo->prepare("
                UPDATE ai_social_posts
                SET status = CASE WHEN rendered_images_json IS NOT NULL THEN 'scheduled' ELSE 'approved' END,
                    approved_by_name = ?,
                    approved_at = NOW(),
                    client_feedback = NULL
                WHERE batch_id = ? AND status NOT IN ('published')
            ")->execute([$authorName, $batchId]);

            $this->pdo->prepare("UPDATE ai_social_batches SET status = 'approved' WHERE id = ?")->execute([$batchId]);
            $this->pdo->prepare("UPDATE ai_deliverables SET status = 'approved', approved_by_name = ?, approved_at = NOW() WHERE public_token = ?")
                ->execute([$authorName, $batchToken]);

            return ['success' => true, 'message' => 'Todos os posts do calendário foram aprovados com sucesso!'];
        }

        if (!$postId) throw new Exception('Post inválido.');

        if ($action === 'approve_post') {
            $this->pdo->prepare("
                UPDATE ai_social_posts
                SET status = CASE WHEN rendered_images_json IS NOT NULL THEN 'scheduled' ELSE 'approved' END,
                    approved_by_name = ?,
                    approved_at = NOW(),
                    client_feedback = NULL
                WHERE id = ? AND batch_id = ?
            ")->execute([$authorName, $postId, $batchId]);
        } else {
            if (trim($feedback) === '') throw new Exception('Escreva o ajuste que deseja neste post.');
            $this->pdo->prepare("
                UPDATE ai_social_posts
                SET status = 'changes_requested', client_feedback = ?
                WHERE id = ? AND batch_id = ?
            ")->execute([trim($feedback), $postId, $batchId]);
        }

        // Recalcular status geral do lote
        $stCounts = $this->pdo->prepare("
            SELECT
                COUNT(*) as total,
                SUM(status IN ('approved', 'scheduled', 'published')) as ok_count,
                SUM(status = 'changes_requested') as chg_count
            FROM ai_social_posts WHERE batch_id = ?
        ");
        $stCounts->execute([$batchId]);
        $c = $stCounts->fetch(PDO::FETCH_ASSOC);
        $newBatchStatus = 'awaiting_client';
        if ((int)$c['chg_count'] > 0) {
            $newBatchStatus = 'changes_requested';
        } elseif ((int)$c['ok_count'] === (int)$c['total'] && (int)$c['total'] > 0) {
            $newBatchStatus = 'approved';
        }
        $this->pdo->prepare("UPDATE ai_social_batches SET status = ? WHERE id = ?")->execute([$newBatchStatus, $batchId]);
        $this->pdo->prepare("UPDATE ai_deliverables SET status = ? WHERE public_token = ?")->execute([$newBatchStatus, $batchToken]);

        return ['success' => true, 'batch_status' => $newBatchStatus];
    }

    private function hydratePostRow(array $po): array {
        $po['slides'] = !empty($po['slides_json']) ? (json_decode($po['slides_json'], true) ?: []) : [];
        $po['reels_script'] = !empty($po['reels_script_json']) ? (json_decode($po['reels_script_json'], true) ?: null) : null;
        $po['rendered_images'] = !empty($po['rendered_images_json']) ? (json_decode($po['rendered_images_json'], true) ?: []) : [];
        return $po;
    }

    private function buildSuggestedScheduleDates(string $refMonth, int $qty, string $defaultTime): array {
        $startTs = strtotime($refMonth . '-01');
        $nowStart = strtotime('tomorrow');
        if ($startTs < $nowStart && date('Y-m', $startTs) === date('Y-m')) {
            $startTs = $nowStart;
        }
        $daysStep = max(2, (int)floor(28 / max(1, $qty)));
        $dates = [];
        for ($i = 0; $i < $qty; $i++) {
            $ts = strtotime('+' . ($i * $daysStep) . ' days', $startTs);
            $dates[] = date('Y-m-d', $ts) . ' ' . $defaultTime . ':00';
        }
        return $dates;
    }

    private function metaGraphPost(string $url, array $fields): array {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
        curl_setopt($ch, CURLOPT_TIMEOUT, 45);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err) throw new Exception('Falha de rede na Meta API: ' . $err);
        $json = json_decode((string)$raw, true);
        if (!empty($json['error']['message'])) {
            throw new Exception('Meta Graph API: ' . $json['error']['message']);
        }
        return is_array($json) ? $json : [];
    }

    private function extractJson(string $text): string {
        $text = trim($text);
        if (preg_match('/```json\s*(.*?)\s*```/is', $text, $matches)) return $matches[1];
        if (preg_match('/\{.*\}/s', $text, $matches)) return $matches[0];
        return $text;
    }
}

