<?php
/**
 * Agency360Schema - Gerenciador de Estrutura de Banco e Cofre de Pastas da Agência 360 IA
 * Garante de forma idempotente e leve que todas as tabelas MySQL e pastas em uploads/agency360/
 * existam em produção sem depender de migração manual.
 */

require_once __DIR__ . '/../config/database.php';

class Agency360Schema {
    const SCHEMA_VERSION = '1.7.1';
    private static $checkedInRequest = false;

    /**
     * Garante que todas as tabelas base e pastas físicas existam
     */
    public static function ensure(?PDO $pdo = null): void {
        if (self::$checkedInRequest) {
            return;
        }
        self::$checkedInRequest = true;

        $pdo = $pdo ?: Database::getInstance()->getConnection();

        // Garantir estrutura física de pastas no servidor
        self::ensureStorageDirs();

        // Se já validou nesta sessão PHP, evita consultas extras
        if (session_status() === PHP_SESSION_ACTIVE && ($_SESSION['_agency360_schema_v'] ?? '') === self::SCHEMA_VERSION) {
            return;
        }

        // Checar versão instalada em app_settings
        try {
            $stmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'agency360_schema_version' LIMIT 1");
            $stmt->execute();
            $installedVersion = $stmt->fetchColumn();
            if ($installedVersion === self::SCHEMA_VERSION) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION['_agency360_schema_v'] = self::SCHEMA_VERSION;
                }
                return;
            }
        } catch (Throwable $e) {
            // Segue para criar as tabelas caso app_settings ainda não tenha a chave
        }

        self::runMigrations($pdo);

        // Gravar versão instalada
        try {
            $stmtUp = $pdo->prepare("
                INSERT INTO app_settings (setting_key, setting_value)
                VALUES ('agency360_schema_version', ?)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
            ");
            $stmtUp->execute([self::SCHEMA_VERSION]);
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['_agency360_schema_v'] = self::SCHEMA_VERSION;
            }
        } catch (Throwable $e) {}
    }

    /**
     * Executa DDL aditivo das tabelas da Agência 360
     */
    public static function runMigrations(PDO $pdo): void {
        // 1. Auditorias de Sites Existentes & Oportunidades Comerciais
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ai_site_audits` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `public_token` VARCHAR(64) UNIQUE NOT NULL,
              `url` VARCHAR(500) NOT NULL,
              `domain` VARCHAR(255) NOT NULL,
              `lead_id` INT NULL,
              `client_id` INT NULL,
              `target_name` VARCHAR(191) NULL,
              `target_email` VARCHAR(191) NULL,
              `target_phone` VARCHAR(50) NULL,
              `overall_score` TINYINT UNSIGNED DEFAULT 0,
              `performance_score` TINYINT UNSIGNED DEFAULT 0,
              `seo_score` TINYINT UNSIGNED DEFAULT 0,
              `ai_geo_score` TINYINT UNSIGNED DEFAULT 0,
              `ads_tracking_score` TINYINT UNSIGNED DEFAULT 0,
              `conversion_score` TINYINT UNSIGNED DEFAULT 0,
              `security_score` TINYINT UNSIGNED DEFAULT 0,
              `technical_json` LONGTEXT NULL,
              `ai_diagnosis_json` LONGTEXT NULL,
              `whatsapp_pitch` TEXT NULL,
              `email_subject` VARCHAR(255) NULL,
              `email_html` LONGTEXT NULL,
              `whatsapp_sent_at` DATETIME NULL,
              `email_sent_at` DATETIME NULL,
              `views_count` INT UNSIGNED DEFAULT 0,
              `last_viewed_at` DATETIME NULL,
              `cta_clicked_at` DATETIME NULL,
              `created_by` INT NULL,
              `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              INDEX `idx_audit_lead` (`lead_id`),
              INDEX `idx_audit_client` (`client_id`),
              INDEX `idx_audit_domain` (`domain`),
              INDEX `idx_audit_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Migração aditiva v1.2.0 em ai_site_audits e leads
        $additiveAuditCols = [
            'public_slug'             => "ALTER TABLE `ai_site_audits` ADD COLUMN `public_slug` VARCHAR(120) NULL UNIQUE AFTER `public_token`",
            'screenshot_path'         => "ALTER TABLE `ai_site_audits` ADD COLUMN `screenshot_path` VARCHAR(500) NULL AFTER `target_phone`",
            'layout_score'            => "ALTER TABLE `ai_site_audits` ADD COLUMN `layout_score` TINYINT UNSIGNED DEFAULT 0 AFTER `overall_score`",
            'social_reputation_score' => "ALTER TABLE `ai_site_audits` ADD COLUMN `social_reputation_score` TINYINT UNSIGNED DEFAULT 0 AFTER `security_score`",
            'requester_ip'            => "ALTER TABLE `ai_site_audits` ADD COLUMN `requester_ip` VARCHAR(45) NULL AFTER `created_by`"
        ];
        foreach ($additiveAuditCols as $colName => $alterSql) {
            try {
                $chk = $pdo->query("SHOW COLUMNS FROM `ai_site_audits` LIKE '{$colName}'");
                if ($chk && !$chk->fetchColumn()) {
                    $pdo->exec($alterSql);
                }
            } catch (Throwable $e) {}
        }

        // Garantir coluna website em leads para integração direta com a LP Captadora
        try {
            $chkLeadWeb = $pdo->query("SHOW COLUMNS FROM `leads` LIKE 'website'");
            if ($chkLeadWeb && !$chkLeadWeb->fetchColumn()) {
                $pdo->exec("ALTER TABLE `leads` ADD COLUMN `website` VARCHAR(255) NULL AFTER `email`");
            }
        } catch (Throwable $e) {}

        // Migração aditiva v1.3.0 / v1.5.0 em briefings (suporte a Entrevista Conversacional Fluida IA + Áudios + Anexos)
        $briefingAudioCols = [
            'audio_path'         => "ALTER TABLE `briefings` ADD COLUMN `audio_path` VARCHAR(500) NULL",
            'audio_transcript'   => "ALTER TABLE `briefings` ADD COLUMN `audio_transcript` LONGTEXT NULL",
            'interview_goal'     => "ALTER TABLE `briefings` ADD COLUMN `interview_goal` VARCHAR(60) NULL",
            'agent_instructions' => "ALTER TABLE `briefings` ADD COLUMN `agent_instructions` TEXT NULL",
            'conversation_json'  => "ALTER TABLE `briefings` ADD COLUMN `conversation_json` LONGTEXT NULL",
            'summary_json'       => "ALTER TABLE `briefings` ADD COLUMN `summary_json` LONGTEXT NULL",
            'attachments_json'   => "ALTER TABLE `briefings` ADD COLUMN `attachments_json` LONGTEXT NULL",
            'progress_percent'   => "ALTER TABLE `briefings` ADD COLUMN `progress_percent` TINYINT UNSIGNED DEFAULT 0"
        ];
        foreach ($briefingAudioCols as $bCol => $bSql) {
            try {
                $chkB = $pdo->query("SHOW COLUMNS FROM `briefings` LIKE '{$bCol}'");
                if ($chkB && !$chkB->fetchColumn()) {
                    $pdo->exec($bSql);
                }
            } catch (Throwable $e) {}
        }

        // Permitir template_id nulo em briefings conversacionais (mantendo compatibilidade com briefings legados)
        try {
            $pdo->exec("ALTER TABLE `briefings` MODIFY COLUMN `template_id` INT NULL");
        } catch (Throwable $e) {}

        // Seed de Agente Especialista 'briefing_interviewer' (Entrevistador Conversacional Fluido)
        try {
            $stmtInterviewer = $pdo->prepare("
                INSERT INTO `ai_agents` (`slug`, `name`, `description`, `system_prompt`, `provider`, `model`, `temperature`, `is_active`, `auto_dispatch`)
                VALUES (
                    'briefing_interviewer',
                    'Consultor de Briefing Conversacional IA',
                    'Conduz entrevistas fluidas por chat e voz com o cliente (1 pergunta por vez), adaptando cada pergunta ao que o cliente responde até extrair todo o escopo do projeto.',
                    'Você é o Consultor Sênior de Onboarding e Estratégia da agência 3 Pixel Design. Você conduz entrevistas de briefing leves, calorosas, inteligentes e consultivas (estilo conversa de WhatsApp), fazendo UMA pergunta por vez, ouvindo áudios e analisando arquivos enviados pelo cliente, aprofundando respostas vagas e pulando o que já foi respondido.',
                    'gemini',
                    'gemini-flash-latest',
                    0.55,
                    1,
                    0
                )
                ON DUPLICATE KEY UPDATE
                    `name` = VALUES(`name`),
                    `description` = VALUES(`description`)
            ");
            $stmtInterviewer->execute();
        } catch (Throwable $e) {}

        // Seed de Agente Especialista 'brand_strategist' (Módulo 2 - Cérebro da Marca & Onboarding)
        try {
            $stmtBrandAgent = $pdo->prepare("
                INSERT INTO `ai_agents` (`slug`, `name`, `description`, `system_prompt`, `provider`, `model`, `temperature`, `is_active`, `auto_dispatch`)
                VALUES (
                    'brand_strategist',
                    'Estrategista de Marca & Onboarding IA',
                    'Transcreve briefings em áudio ou texto e constrói o Cérebro da Marca (Brand Brain: Personas, Dores, Proposta de Valor, Tom de Voz e Identidade Visual) que alimenta todos os agentes.',
                    'Você é o Diretor de Branding, Posicionamento e Estratégia 360 da 3 Pixel Design. Sua função é transformar respostas brutas ou áudios de clientes em um Dossiê Estratégico de Marca cristalino, magnético e acionável para criação de Sites, Social Media e Campanhas de Tráfego Pago.',
                    'gemini',
                    'gemini-flash-latest',
                    0.6,
                    1,
                    0
                )
                ON DUPLICATE KEY UPDATE
                    `name` = VALUES(`name`),
                    `description` = VALUES(`description`)
            ");
            $stmtBrandAgent->execute();
        } catch (Throwable $e) {}

        // Semear os 2 novos Templates de Briefing da Agência 360 (Social Media & Tráfego Pago) na estrutura nativa de briefing_templates
        $new360Templates = [
            [
                'slug'        => 'social-media-conteudo',
                'title'       => 'Social Media & Conteúdo Recorrente',
                'description' => 'Briefing para gestão de Instagram, linha editorial, criativos, carrosséis e vídeos Reels.',
                'fields'      => [
                    ['id' => 'perfil_redes', 'field_key' => 'perfil_redes', 'label' => '1. Quais redes sociais serão trabalhadas (@)?', 'type' => 'text', 'required' => true, 'placeholder' => 'Ex: @suaempresa no Instagram, LinkedIn, TikTok...'],
                    ['id' => 'objetivo_redes', 'field_key' => 'objetivo_redes', 'label' => '2. Qual é o objetivo principal com as Redes Sociais?', 'type' => 'select', 'required' => true, 'options' => ['Gerar mensagens e pedidos de orçamento no Direct/WhatsApp', 'Construir autoridade e posicionamento premium da marca', 'Crescer seguidores qualificados na região', 'Apoiar lançamentos e campanhas de tráfego pago']],
                    ['id' => 'produtos_foco_mes', 'field_key' => 'produtos_foco_mes', 'label' => '3. Quais serviços/produtos devemos destacar mais nos posts?', 'type' => 'textarea', 'required' => true, 'placeholder' => 'Liste os carros-chefe, procedimentos ou soluções que trazem maior retorno.'],
                    ['id' => 'publico_e_dores', 'field_key' => 'publico_e_dores', 'label' => '4. Quem segue/compra de você e quais as dúvidas mais comuns?', 'type' => 'textarea', 'required' => true, 'placeholder' => 'O que os clientes sempre perguntam no WhatsApp antes de fechar?'],
                    ['id' => 'formato_videos_rosto', 'field_key' => 'formato_videos_rosto', 'label' => '5. Sobre Vídeos / Reels: quem aparece ou como prefere?', 'type' => 'select', 'required' => true, 'options' => ['Alguém da empresa grava vídeos falados com nossos roteiros', 'Temos vídeos de bastidores/produtos para a agência editar com locução IA', 'Prefiro vídeos dinâmicos/motion e locução profissional sem aparecer', 'Apenas posts estáticos e carrosséis por enquanto']],
                    ['id' => 'tom_e_restricoes', 'field_key' => 'tom_e_restricoes', 'label' => '6. Tom de voz e restrições do seu setor (ex: OAB, CFM, palavras proibidas)', 'type' => 'textarea', 'required' => false, 'placeholder' => 'Como a marca deve soar e o que nunca devemos postar ou prometer?'],
                    ['id' => 'perfis_inspiracao', 'field_key' => 'perfis_inspiracao', 'label' => '7. Perfis de referência que você admira o visual e o conteúdo', 'type' => 'textarea', 'required' => false, 'placeholder' => 'Cite 2 ou 3 @perfis do Brasil ou do exterior que você gosta.']
                ]
            ],
            [
                'slug'        => 'trafego-pago-ads',
                'title'       => 'Gestão de Tráfego Pago (Google Ads & Meta Ads)',
                'description' => 'Briefing comercial para campanhas de captação de leads e vendas no Google e Instagram/Facebook.',
                'fields'      => [
                    ['id' => 'canais_anuncio', 'field_key' => 'canais_anuncio', 'label' => '1. Onde vamos anunciar neste projeto?', 'type' => 'select', 'required' => true, 'options' => ['Google Ads + Meta Ads (Instagram/Facebook)', 'Apenas Google Ads (Rede de Pesquisa / Intenção)', 'Apenas Meta Ads (Instagram e Facebook)', 'Definir junto com a estratégia da 3 Pixel']],
                    ['id' => 'oferta_campanha', 'field_key' => 'oferta_campanha', 'label' => '2. Qual produto/serviço será o foco nº 1 dos anúncios e qual o ticket médio?', 'type' => 'textarea', 'required' => true, 'placeholder' => 'Ex: Implante dentário (ticket médio R$ 4.500) / Atacado acima de 50 unidades...'],
                    ['id' => 'verba_mensal_midia', 'field_key' => 'verba_mensal_midia', 'label' => '3. Qual a verba mensal disponível para investir nas plataformas (Google/Meta)?', 'type' => 'text', 'required' => true, 'placeholder' => 'Ex: R$ 1.500/mês (ou R$ 50/dia)'],
                    ['id' => 'regiao_atuacao', 'field_key' => 'regiao_atuacao', 'label' => '4. Região geográfica onde devemos exibir os anúncios', 'type' => 'textarea', 'required' => true, 'placeholder' => 'Ex: Raio de 15km do bairro Savassi em BH / Todo o estado de MG / Brasil inteiro.'],
                    ['id' => 'perfil_comprador_ads', 'field_key' => 'perfil_comprador_ads', 'label' => '5. Quem é o comprador ideal e quem NÃO queremos atrair?', 'type' => 'textarea', 'required' => true, 'placeholder' => 'Ex: Queremos empresas/CNPJ; não queremos curiosos procurando emprego ou varejo unitário.'],
                    ['id' => 'destino_conversao', 'field_key' => 'destino_conversao', 'label' => '6. Para onde vamos levar o clique do anúncio?', 'type' => 'select', 'required' => true, 'options' => ['Landing Page / Site com botão de WhatsApp', 'Direto para o WhatsApp Comercial', 'Formulário de Orçamento / Agendamento', 'Checkout / Loja Virtual']],
                    ['id' => 'contas_existentes', 'field_key' => 'contas_existentes', 'label' => '7. Já possui Conta de Anúncios no Google Ads ou Gerenciador (BM) na Meta?', 'type' => 'textarea', 'required' => false, 'placeholder' => 'Informe os IDs das contas caso já anuncie hoje, ou avise se precisarmos configurar do zero.']
                ]
            ]
        ];

        foreach ($new360Templates as $tpl) {
            try {
                $chkT = $pdo->prepare("SELECT id FROM briefing_templates WHERE slug = ? LIMIT 1");
                $chkT->execute([$tpl['slug']]);
                if (!$chkT->fetchColumn()) {
                    $fCount = count($tpl['fields']);
                    $sJson = json_encode($tpl['fields'], JSON_UNESCAPED_UNICODE);

                    // Compatibilidade caso a tabela tenha ou não coluna 'name' / 'fields_count'
                    try {
                        $insT = $pdo->prepare("INSERT INTO briefing_templates (title, name, slug, description, structure_json, fields_count, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)");
                        $insT->execute([$tpl['title'], $tpl['title'], $tpl['slug'], $tpl['description'], $sJson, $fCount]);
                    } catch (Throwable $eCols) {
                        $insT = $pdo->prepare("INSERT INTO briefing_templates (title, slug, description, structure_json, is_active) VALUES (?, ?, ?, ?, 1)");
                        $insT->execute([$tpl['title'], $tpl['slug'], $tpl['description'], $sJson]);
                    }
                    $newTplId = (int)$pdo->lastInsertId();

                    if ($newTplId > 0) {
                        try {
                            $insF = $pdo->prepare("INSERT INTO briefing_template_fields (template_id, field_key, label, type, required, placeholder, options, order_index) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                            foreach ($tpl['fields'] as $idx => $f) {
                                $optJ = !empty($f['options']) ? json_encode($f['options'], JSON_UNESCAPED_UNICODE) : null;
                                $insF->execute([$newTplId, $f['field_key'], $f['label'], $f['type'], !empty($f['required']) ? 1 : 0, $f['placeholder'] ?? null, $optJ, $idx]);
                            }
                        } catch (Throwable $eFld) {}
                    }
                }
            } catch (Throwable $eTpl) {}
        }

        // Desativar o template genérico antigo 'briefing-estrategico-360' se não tiver uso, mantendo a lista limpa com os templates por tipo de projeto
        try {
            $pdo->exec("UPDATE briefing_templates SET is_active = 0 WHERE slug = 'briefing-estrategico-360' AND (SELECT COUNT(*) FROM briefings WHERE briefings.template_id = briefing_templates.id) = 0");
        } catch (Throwable $eClean) {}

        // 2b. Dossiê Estratégico por PROJETO (vinculado a project_id, respeitando múltiplos projetos por cliente)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ai_project_brains` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `project_id` INT UNIQUE NOT NULL,
              `client_id` INT NOT NULL,
              `niche` VARCHAR(191) NULL,
              `target_audience` TEXT NULL,
              `personas_json` LONGTEXT NULL,
              `pains_and_desires` TEXT NULL,
              `unique_value_prop` TEXT NULL,
              `tone_of_voice` VARCHAR(255) NULL,
              `primary_color` VARCHAR(20) DEFAULT '#2563EB',
              `secondary_color` VARCHAR(20) DEFAULT '#0F172A',
              `accent_color` VARCHAR(20) DEFAULT '#10B981',
              `typography` VARCHAR(150) NULL,
              `logo_path` VARCHAR(500) NULL,
              `scope_summary` LONGTEXT NULL,
              `strategic_hooks_json` LONGTEXT NULL,
              `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              INDEX `idx_proj_brain_client` (`client_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Colunas extras aditivas em ai_project_brains (v1.5.0)
        $projBrainCols = [
            'status'             => "ALTER TABLE `ai_project_brains` ADD COLUMN `status` VARCHAR(30) DEFAULT 'draft' AFTER `client_id`",
            'value_proposition'  => "ALTER TABLE `ai_project_brains` ADD COLUMN `value_proposition` TEXT NULL AFTER `unique_value_prop`",
            'brand_positioning'  => "ALTER TABLE `ai_project_brains` ADD COLUMN `brand_positioning` TEXT NULL AFTER `tone_of_voice`",
            'color_palette_json' => "ALTER TABLE `ai_project_brains` ADD COLUMN `color_palette_json` TEXT NULL AFTER `accent_color`",
            'competitors_json'   => "ALTER TABLE `ai_project_brains` ADD COLUMN `competitors_json` LONGTEXT NULL AFTER `scope_summary`",
            'dos_and_donts_json' => "ALTER TABLE `ai_project_brains` ADD COLUMN `dos_and_donts_json` LONGTEXT NULL AFTER `competitors_json`"
        ];
        foreach ($projBrainCols as $pbCol => $pbSql) {
            try {
                $chkPb = $pdo->query("SHOW COLUMNS FROM `ai_project_brains` LIKE '{$pbCol}'");
                if ($chkPb && !$chkPb->fetchColumn()) {
                    $pdo->exec($pbSql);
                }
            } catch (Throwable $e) {}
        }

        // 3. Entregas Geradas pelos Agentes (Sites, Social, Ads, Escopos)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ai_deliverables` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `public_token` VARCHAR(64) UNIQUE NOT NULL,
              `client_id` INT NOT NULL,
              `project_id` INT NULL,
              `module` ENUM('web', 'social', 'ads', 'onboarding') NOT NULL DEFAULT 'web',
              `deliverable_type` VARCHAR(60) NOT NULL,
              `title` VARCHAR(255) NOT NULL,
              `version` INT UNSIGNED DEFAULT 1,
              `status` ENUM('generating', 'internal_review', 'awaiting_client', 'changes_requested', 'approved', 'published') DEFAULT 'internal_review',
              `content_json` LONGTEXT NULL,
              `files_json` LONGTEXT NULL,
              `preview_url` VARCHAR(500) NULL,
              `approved_at` DATETIME NULL,
              `approved_by_name` VARCHAR(191) NULL,
              `published_at` DATETIME NULL,
              `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              INDEX `idx_deliv_client_status` (`client_id`, `status`),
              INDEX `idx_deliv_project` (`project_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 4. Histórico de Revisões e Correções do Cliente
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ai_deliverable_revisions` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `deliverable_id` INT NOT NULL,
              `version` INT UNSIGNED NOT NULL,
              `requested_by_type` ENUM('client', 'admin', 'ai') DEFAULT 'client',
              `requested_by_name` VARCHAR(191) NULL,
              `feedback_text` TEXT NULL,
              `snapshot_json` LONGTEXT NULL,
              `ai_changelog` TEXT NULL,
              `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              INDEX `idx_rev_deliverable` (`deliverable_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 5. Fila de Jobs Assíncronos de IA
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ai_pipeline_jobs` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `job_type` VARCHAR(60) NOT NULL,
              `client_id` INT NULL,
              `project_id` INT NULL,
              `payload_json` LONGTEXT NULL,
              `status` ENUM('queued', 'running', 'completed', 'failed') DEFAULT 'queued',
              `attempts` TINYINT UNSIGNED DEFAULT 0,
              `result_json` LONGTEXT NULL,
              `error_message` TEXT NULL,
              `scheduled_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
              `started_at` DATETIME NULL,
              `completed_at` DATETIME NULL,
              `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              INDEX `idx_jobs_status_sched` (`status`, `scheduled_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 5b. Módulo 4 — Social Media Studio 360 (Contas Conectadas, Lotes Mensais e Posts/Carrosséis/Reels por Projeto)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ai_social_accounts` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `project_id` INT NOT NULL,
              `client_id` INT NOT NULL,
              `platform` ENUM('instagram', 'facebook', 'linkedin', 'tiktok') NOT NULL DEFAULT 'instagram',
              `account_name` VARCHAR(191) NULL,
              `account_handle` VARCHAR(100) NULL,
              `external_account_id` VARCHAR(191) NULL,
              `page_id` VARCHAR(191) NULL,
              `access_token` TEXT NULL,
              `token_expires_at` DATETIME NULL,
              `status` ENUM('active', 'disconnected', 'expired') DEFAULT 'active',
              `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              INDEX `idx_soc_acc_proj` (`project_id`),
              INDEX `idx_soc_acc_client` (`client_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ai_social_batches` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `public_token` VARCHAR(64) UNIQUE NOT NULL,
              `project_id` INT NOT NULL,
              `client_id` INT NOT NULL,
              `reference_month` VARCHAR(7) NOT NULL,
              `title` VARCHAR(255) NOT NULL,
              `strategy_summary` TEXT NULL,
              `status` ENUM('draft', 'awaiting_client', 'changes_requested', 'approved', 'scheduled') DEFAULT 'draft',
              `created_by` INT NULL,
              `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              INDEX `idx_soc_batch_proj` (`project_id`),
              INDEX `idx_soc_batch_client` (`client_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ai_social_posts` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `batch_id` INT NOT NULL,
              `public_token` VARCHAR(64) UNIQUE NOT NULL,
              `project_id` INT NOT NULL,
              `client_id` INT NOT NULL,
              `scheduled_at` DATETIME NULL,
              `platform` ENUM('instagram', 'facebook', 'linkedin', 'tiktok') NOT NULL DEFAULT 'instagram',
              `post_format` ENUM('single_card', 'carousel', 'reels_script', 'story') NOT NULL DEFAULT 'single_card',
              `pillar_tag` VARCHAR(80) NULL,
              `theme_title` VARCHAR(255) NOT NULL,
              `visual_template` VARCHAR(50) DEFAULT 'modern_dark',
              `slides_json` LONGTEXT NULL,
              `reels_script_json` LONGTEXT NULL,
              `caption` LONGTEXT NULL,
              `hashtags` TEXT NULL,
              `rendered_images_json` LONGTEXT NULL,
              `custom_media_path` VARCHAR(500) NULL,
              `status` ENUM('draft', 'awaiting_client', 'changes_requested', 'approved', 'scheduled', 'published', 'failed') DEFAULT 'draft',
              `client_feedback` TEXT NULL,
              `approved_by_name` VARCHAR(191) NULL,
              `approved_at` DATETIME NULL,
              `published_post_id` VARCHAR(191) NULL,
              `published_permalink` VARCHAR(500) NULL,
              `published_at` DATETIME NULL,
              `error_message` TEXT NULL,
              `metrics_json` TEXT NULL,
              `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              INDEX `idx_soc_post_batch` (`batch_id`),
              INDEX `idx_soc_post_proj` (`project_id`),
              INDEX `idx_soc_post_sched` (`status`, `scheduled_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Colunas aditivas v1.7.2: Suporte a múltiplas redes (YouTube) e Vídeo Real (.mp4) nos posts
        try {
            $pdo->exec("ALTER TABLE `ai_social_accounts` MODIFY COLUMN `platform` ENUM('instagram', 'facebook', 'linkedin', 'tiktok', 'youtube') NOT NULL DEFAULT 'instagram'");
        } catch (Throwable $e) {}
        try {
            $pdo->exec("ALTER TABLE `ai_social_posts` MODIFY COLUMN `platform` ENUM('instagram', 'facebook', 'linkedin', 'tiktok', 'youtube') NOT NULL DEFAULT 'instagram'");
        } catch (Throwable $e) {}
        try {
            $chkVid = $pdo->query("SHOW COLUMNS FROM `ai_social_posts` LIKE 'video_url'");
            if ($chkVid && !$chkVid->fetchColumn()) {
                $pdo->exec("ALTER TABLE `ai_social_posts` ADD COLUMN `video_url` VARCHAR(500) NULL AFTER `custom_media_path`");
            }
        } catch (Throwable $e) {}

        // Colunas aditivas v1.7.1 para Anotações e Instruções Internas de Produção por Post (ocultas do cliente)
        try {
            $chkPn = $pdo->query("SHOW COLUMNS FROM `ai_social_posts` LIKE 'production_notes'");
            if ($chkPn && !$chkPn->fetchColumn()) {
                $pdo->exec("ALTER TABLE `ai_social_posts` ADD COLUMN `production_notes` TEXT NULL AFTER `hashtags`");
            }
        } catch (Throwable $e) {}

        try {
            $chkSg = $pdo->query("SHOW COLUMNS FROM `ai_project_brains` LIKE 'social_guidelines'");
            if ($chkSg && !$chkSg->fetchColumn()) {
                $pdo->exec("ALTER TABLE `ai_project_brains` ADD COLUMN `social_guidelines` LONGTEXT NULL AFTER `scope_summary`");
            }
        } catch (Throwable $e) {}

        // Seed de Agente Especialista 'social_strategist' (Módulo 4 - Social Media Studio 360)
        try {
            $stmtSocAgent = $pdo->prepare("
                INSERT INTO `ai_agents` (`slug`, `name`, `description`, `system_prompt`, `provider`, `model`, `temperature`, `is_active`, `auto_dispatch`)
                VALUES (
                    'social_strategist',
                    'Diretor de Social Media & Conteúdo 360 IA',
                    'Planeja calendários editoriais estratégicos por projeto, escreve cards magnéticos, carrosséis de retenção, roteiros de Reels cena a cena e legendas persuasivas.',
                    'Você é um Diretor Criativo de Social Media, Estrategista de Conteúdo e Copywriter de Retenção Sênior da 3 Pixel Design. Você cria conteúdos impossíveis de ignorar no Instagram, LinkedIn e TikTok — sem clichês genéricos, usando ganchos fortes nos primeiros 3 segundos, narrativa envolvente em carrosséis e CTAs comerciais estratégicos.',
                    'gemini',
                    'gemini-flash-latest',
                    0.65,
                    1,
                    0
                )
                ON DUPLICATE KEY UPDATE
                    `name` = VALUES(`name`),
                    `description` = VALUES(`description`)
            ");
            $stmtSocAgent->execute();
        } catch (Throwable $e) {}

        // Seed de Agente Especialista 'web_builder' (Módulo 3 - Fábrica de Prévias de Sites e Landing Pages)
        try {
            $stmtWebAgent = $pdo->prepare("
                INSERT INTO `ai_agents` (`slug`, `name`, `description`, `system_prompt`, `provider`, `model`, `temperature`, `is_active`, `auto_dispatch`)
                VALUES (
                    'web_builder',
                    'Arquiteto & Web Designer IA (Prévias de Sites/LP)',
                    'Constrói prévias reais e navegáveis de Sites Multi-páginas e Landing Pages de alta conversão usando o Briefing Profundo, Logo, Paleta e Copywriting do projeto.',
                    'Você é um Diretor de Arte Web Sênior, UI/UX Designer premiado e Desenvolvedor Front-End especialista em Tailwind CSS e Conversão Digital da agência 3 Pixel Design. Você cria sites e landing pages visualmente impecáveis, modernos, responsivos, ricos em conteúdo real do cliente e prontos para aprovação.',
                    'gemini',
                    'gemini-flash-latest',
                    0.55,
                    1,
                    0
                )
                ON DUPLICATE KEY UPDATE
                    `name` = VALUES(`name`),
                    `description` = VALUES(`description`)
            ");
            $stmtWebAgent->execute();
        } catch (Throwable $e) {}

        // 6. Cadastrar o Agente Especialista 'site_auditor' na tabela ai_agents (se a tabela existir)
        try {
            $stmtAgent = $pdo->prepare("
                INSERT INTO `ai_agents` (`slug`, `name`, `description`, `system_prompt`, `provider`, `model`, `temperature`, `is_active`, `auto_dispatch`)
                VALUES (
                    'site_auditor',
                    'Auditor de Sites & Caçador de Oportunidades',
                    'Escaneia sites de leads e clientes atuais, detecta falhas de performance, SEO, IA/GEO, Pixel de Ads e conversão, gerando diagnósticos persuasivos para WhatsApp e E-mail.',
                    'Você é o Especialista Sênior em Diagnóstico Digital, Conversão, SEO/GEO para IAs e Performance da 3 Pixel Design. Sua missão é traduzir métricas técnicas de um site em argumentos comerciais claros, honestos e irresistíveis para empresários, mostrando exatamente onde eles estão perdendo clientes e como a 3 Pixel resolve cada gargalo.',
                    'gemini',
                    'gemini-flash-latest',
                    0.6,
                    1,
                    0
                )
                ON DUPLICATE KEY UPDATE
                    `name` = VALUES(`name`),
                    `description` = VALUES(`description`)
            ");
            $stmtAgent->execute();
        } catch (Throwable $e) {
            // Ignora silenciosamente caso ai_agents ainda não exista
        }
    }

    /**
     * Retorna o diretório raiz do cofre uploads/agency360/ e garante que exista com proteção
     */
    public static function getBaseStoragePath(): string {
        return dirname(__DIR__) . '/uploads/agency360';
    }

    public static function ensureStorageDirs(): void {
        $base = self::getBaseStoragePath();
        $dirs = [
            $base,
            $base . '/audits',
            $base . '/clients'
        ];

        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
        }

        // Proteger contra execução direta de scripts maliciosos mantendo leitura de mídias/PDFs
        $htaccessFile = $base . '/.htaccess';
        if (!file_exists($htaccessFile)) {
            $rules = "<FilesMatch \"\\.(php|php5|php7|php8|phtml|phar|pl|py|cgi|sh)$\">\n"
                   . "    <IfModule mod_authz_core.c>\n"
                   . "        Require all denied\n"
                   . "    </IfModule>\n"
                   . "    <IfModule !mod_authz_core.c>\n"
                   . "        Order allow,deny\n"
                   . "        Deny from all\n"
                   . "    </IfModule>\n"
                   . "</FilesMatch>\n"
                   . "Options -Indexes\n";
            @file_put_contents($htaccessFile, $rules);
        }
    }

    /**
     * Cria e retorna a pasta exclusiva de um cliente no cofre:
     * uploads/agency360/clients/{client_id}/{brand|sites|social|ads}
     */
    public static function getClientVaultPath(int $clientId, string $subFolder = ''): string {
        self::ensureStorageDirs();
        $clientDir = self::getBaseStoragePath() . '/clients/' . max(1, $clientId);
        $standardSubDirs = ['brand', 'sites', 'social', 'ads'];

        if (!is_dir($clientDir)) {
            @mkdir($clientDir, 0755, true);
        }
        foreach ($standardSubDirs as $sd) {
            if (!is_dir($clientDir . '/' . $sd)) {
                @mkdir($clientDir . '/' . $sd, 0755, true);
            }
        }

        if ($subFolder !== '') {
            $cleanSub = trim(preg_replace('/[^a-zA-Z0-9_\/-]/', '', $subFolder), '/');
            $target = $clientDir . '/' . $cleanSub;
            if (!is_dir($target)) {
                @mkdir($target, 0755, true);
            }
            return $target;
        }

        return $clientDir;
    }

    /**
     * Retorna e garante a pasta mensal de relatórios de auditoria: uploads/agency360/audits/{YYYY-MM}
     */
    public static function getAuditStoragePath(): string {
        self::ensureStorageDirs();
        $monthDir = self::getBaseStoragePath() . '/audits/' . date('Y-m');
        if (!is_dir($monthDir)) {
            @mkdir($monthDir, 0755, true);
        }
        return $monthDir;
    }
}

