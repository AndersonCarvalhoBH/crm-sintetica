<?php
/**
 * AIWebFactoryService (Módulo 3 - Agência 360 IA)
 *
 * Fábrica de Prévias Navegáveis de Sites Multi-Páginas e Landing Pages:
 * - Consome Dossiê Estratégico (ai_project_brains), Briefings Profundos, Logo real,
 *   Paleta de Cores, Contatos e Copywriting aprovado do Projeto.
 * - Gera arquivos HTML5 + Tailwind CSS reais e completos em:
 *   uploads/agency360/clients/{client_id}/projects/{project_id}/sites/v{N}/
 *   • Multi-páginas (WEBSITE / ECOMMERCE): index.html, sobre.html, servicos.html, contato.html
 *   • Página Única (LANDING_PAGE): index.html de alta conversão
 * - Suporta revisões iterativas com IA (v1 -> v2 -> v3), envio para aprovação do cliente
 *   via WhatsApp/E-mail e registro de aprovação ou pedido de ajuste!
 */

require_once __DIR__ . '/Agency360Schema.php';
require_once __DIR__ . '/AgentEngine.php';
require_once __DIR__ . '/AIOnboardingService.php';
require_once __DIR__ . '/WhatsAppService.php';
require_once __DIR__ . '/MailSender.php';

class AIWebFactoryService {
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
     * Lista todas as prévias web geradas para um Projeto + histórico de revisões
     */
    public function listProjectDeliverables(int $projectId): array {
        $stmt = $this->pdo->prepare("
            SELECT * FROM ai_deliverables
            WHERE project_id = ? AND module = 'web'
            ORDER BY id DESC
        ");
        $stmt->execute([$projectId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $r['content'] = !empty($r['content_json']) ? (json_decode($r['content_json'], true) ?: []) : [];
            $r['files'] = !empty($r['files_json']) ? (json_decode($r['files_json'], true) ?: []) : [];
            $r['studio_url'] = $this->onboarding->getBaseAppUrl() . '/preview_entrega.php?token=' . urlencode($r['public_token']);

            $stRev = $this->pdo->prepare("
                SELECT id, version, requested_by_type, requested_by_name, feedback_text, ai_changelog, created_at
                FROM ai_deliverable_revisions
                WHERE deliverable_id = ?
                ORDER BY id DESC
            ");
            $stRev->execute([(int)$r['id']]);
            $r['revisions'] = $stRev->fetchAll(PDO::FETCH_ASSOC);
        }

        return $rows;
    }

    /**
     * Busca uma entrega pelo public_token (usado em preview_entrega.php)
     */
    public function getDeliverableByToken(string $token): ?array {
        $stmt = $this->pdo->prepare("
            SELECT d.*, p.name as project_name, p.project_type, p.domain,
                   c.name as client_name, c.email as client_email, c.phone as client_phone, c.mobile_phone as client_mobile
            FROM ai_deliverables d
            JOIN projects p ON p.id = d.project_id
            JOIN clients c ON c.id = d.client_id
            WHERE d.public_token = ?
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;

        $row['content'] = !empty($row['content_json']) ? (json_decode($row['content_json'], true) ?: []) : [];
        $row['files'] = !empty($row['files_json']) ? (json_decode($row['files_json'], true) ?: []) : [];

        $stRev = $this->pdo->prepare("
            SELECT * FROM ai_deliverable_revisions
            WHERE deliverable_id = ?
            ORDER BY version DESC, id DESC
        ");
        $stRev->execute([(int)$row['id']]);
        $row['revisions'] = $stRev->fetchAll(PDO::FETCH_ASSOC);

        return $row;
    }

    /**
     * Gera a v1 completa da Prévia do Site (Multi-página ou Landing Page)
     */
    public function generateSitePreview(int $projectId, array $options = []): array {
        @set_time_limit(240);

        $ctx = $this->collectFullProjectContext($projectId);
        $project = $ctx['project'];
        $clientId = (int)$project['client_id'];

        $defaultMode = (($project['project_type'] ?? 'WEBSITE') === 'LANDING_PAGE') ? 'landing_page' : 'multipage_site';
        $mode = in_array(($options['mode'] ?? ''), ['multipage_site', 'landing_page'], true)
            ? $options['mode']
            : $defaultMode;

        $visualStyle = trim((string)($options['visual_style'] ?? 'auto'));
        $customInstructions = trim((string)($options['custom_instructions'] ?? ''));

        $version = 1;
        $publicToken = bin2hex(random_bytes(24));
        $title = trim((string)($options['title'] ?? '')) ?: (
            ($mode === 'landing_page' ? 'Prévia Landing Page — ' : 'Prévia Site Completo — ') . $project['name']
        );

        // Criar registro inicial da entrega
        $stmtIns = $this->pdo->prepare("
            INSERT INTO ai_deliverables (
                public_token, client_id, project_id, module, deliverable_type, title, version, status, created_at
            ) VALUES (?, ?, ?, 'web', ?, ?, 1, 'generating', NOW())
        ");
        $stmtIns->execute([$publicToken, $clientId, $projectId, $mode, $title]);
        $deliverableId = (int)$this->pdo->lastInsertId();

        $versionRelDir = "uploads/agency360/clients/{$clientId}/projects/{$projectId}/sites/d{$deliverableId}_v{$version}";
        $versionAbsDir = dirname(__DIR__) . '/' . $versionRelDir;
        if (!is_dir($versionAbsDir)) {
            @mkdir($versionAbsDir, 0755, true);
        }

        try {
            // 1. Gerar index.html completo (Home ou Landing Page completa)
            $indexHtml = $this->generateMasterIndexHtml($ctx, $mode, $visualStyle, $customInstructions);
            @file_put_contents($versionAbsDir . '/index.html', $indexHtml);

            $pagesMeta = [
                ['file' => 'index.html', 'label' => ($mode === 'landing_page' ? 'Landing Page' : 'Início (Home)'), 'url' => $this->onboarding->resolvePublicUrl($versionRelDir . '/index.html')]
            ];

            // 2. Se for Multi-páginas, gerar sobre.html, servicos.html e contato.html herdando o exato Header/Footer/Design
            if ($mode === 'multipage_site') {
                $internalPages = $this->generateInternalPagesFromMaster($indexHtml, $ctx, $visualStyle, $customInstructions);
                $mapLabels = [
                    'sobre.html'    => 'Sobre Nós',
                    'servicos.html' => 'Serviços & Soluções',
                    'contato.html'  => 'Contato & Orçamento'
                ];
                foreach ($mapLabels as $fileName => $pageLabel) {
                    if (!empty($internalPages[$fileName])) {
                        @file_put_contents($versionAbsDir . '/' . $fileName, $internalPages[$fileName]);
                        $pagesMeta[] = [
                            'file'  => $fileName,
                            'label' => $pageLabel,
                            'url'   => $this->onboarding->resolvePublicUrl($versionRelDir . '/' . $fileName)
                        ];
                    }
                }
            }

            $filesData = [
                'current_version' => 1,
                'versions' => [
                    '1' => [
                        'rel_dir'    => $versionRelDir,
                        'pages'      => $pagesMeta,
                        'created_at' => date('c')
                    ]
                ]
            ];

            $contentMeta = [
                'mode'                => $mode,
                'visual_style'        => $visualStyle,
                'custom_instructions' => $customInstructions,
                'generated_at'        => date('c')
            ];

            $studioUrl = $this->onboarding->getBaseAppUrl() . '/preview_entrega.php?token=' . urlencode($publicToken);

            $this->pdo->prepare("
                UPDATE ai_deliverables
                SET status = 'internal_review',
                    content_json = ?,
                    files_json = ?,
                    preview_url = ?
                WHERE id = ?
            ")->execute([
                json_encode($contentMeta, JSON_UNESCAPED_UNICODE),
                json_encode($filesData, JSON_UNESCAPED_UNICODE),
                $studioUrl,
                $deliverableId
            ]);

            $this->pdo->prepare("
                INSERT INTO ai_deliverable_revisions (
                    deliverable_id, version, requested_by_type, requested_by_name, feedback_text, snapshot_json, ai_changelog, created_at
                ) VALUES (?, 1, 'ai', 'Arquiteto Web IA', ?, ?, ?, NOW())
            ")->execute([
                $deliverableId,
                $customInstructions ?: 'Geração inicial a partir do Briefing e Dossiê Estratégico.',
                json_encode($filesData['versions']['1'], JSON_UNESCAPED_UNICODE),
                $mode === 'multipage_site'
                    ? 'Versão v1 criada com 4 páginas navegáveis (Início, Sobre Nós, Serviços e Contato).'
                    : 'Versão v1 criada como Landing Page completa de alta conversão.'
            ]);

            return [
                'success'        => true,
                'deliverable_id' => $deliverableId,
                'public_token'   => $publicToken,
                'studio_url'     => $studioUrl,
                'pages'          => $pagesMeta
            ];
        } catch (Throwable $e) {
            $this->pdo->prepare("DELETE FROM ai_deliverables WHERE id = ? AND status = 'generating'")->execute([$deliverableId]);
            throw $e;
        }
    }

    /**
     * Aplica ajustes solicitados (pelo Admin ou pelo Cliente) gerando uma nova versão (v2, v3...)
     */
    public function reviseSitePreview(int $deliverableId, string $feedbackText, array $options = []): array {
        @set_time_limit(240);

        $feedbackText = trim($feedbackText);
        if ($feedbackText === '') {
            throw new Exception('Descreva quais ajustes deseja realizar na prévia.');
        }

        $stmt = $this->pdo->prepare("SELECT * FROM ai_deliverables WHERE id = ? LIMIT 1");
        $stmt->execute([$deliverableId]);
        $deliv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$deliv) {
            throw new Exception('Prévia não encontrada.');
        }

        $projectId = (int)$deliv['project_id'];
        $clientId = (int)$deliv['client_id'];
        $ctx = $this->collectFullProjectContext($projectId);

        $filesData = !empty($deliv['files_json']) ? (json_decode($deliv['files_json'], true) ?: []) : [];
        $curVer = (int)($deliv['version'] ?? 1);
        $nextVer = $curVer + 1;

        $curVerInfo = $filesData['versions'][(string)$curVer] ?? null;
        if (!$curVerInfo || empty($curVerInfo['rel_dir'])) {
            throw new Exception('Arquivos da versão anterior não encontrados.');
        }

        $oldAbsDir = dirname(__DIR__) . '/' . $curVerInfo['rel_dir'];
        $newRelDir = "uploads/agency360/clients/{$clientId}/projects/{$projectId}/sites/d{$deliverableId}_v{$nextVer}";
        $newAbsDir = dirname(__DIR__) . '/' . $newRelDir;
        if (!is_dir($newAbsDir)) {
            @mkdir($newAbsDir, 0755, true);
        }

        $targetPage = trim((string)($options['target_page'] ?? 'all'));
        $oldPages = $curVerInfo['pages'] ?? [];
        $newPagesMeta = [];

        // Copiar todos os arquivos existentes primeiro
        foreach ($oldPages as $pg) {
            $f = $pg['file'];
            if (is_file($oldAbsDir . '/' . $f)) {
                @copy($oldAbsDir . '/' . $f, $newAbsDir . '/' . $f);
            }
        }

        $agent = $this->engine->getAgent('web_builder');
        $systemPrompt = ($agent['system_prompt'] ?? 'Você é Diretor de Arte Web e Desenvolvedor Front-End Sênior da 3 Pixel Design.')
            . "\nSua função é aplicar com precisão cirúrgica os ajustes pedidos na página HTML mantendo 100% do funcionamento, responsividade Tailwind CSS, links entre páginas e scripts interativos. Retorne APENAS o código HTML5 completo atualizado (começando com <!DOCTYPE html> e terminando com </html>), sem blocos markdown extras.";

        foreach ($oldPages as $pg) {
            $fileName = $pg['file'];
            $filePath = $newAbsDir . '/' . $fileName;
            $shouldRevise = ($targetPage === 'all' || $targetPage === '' || $targetPage === $fileName);

            if ($shouldRevise && is_file($filePath)) {
                $currentHtml = file_get_contents($filePath);
                $userPrompt = "
PROJETO: {$ctx['project']['name']} ({$ctx['project']['client_name']})
ARQUIVO ATUAL: {$fileName} ({$pg['label']})

PEDIDO DE AJUSTE PARA APLICAR AGORA (Versão v{$nextVer}):
\"{$feedbackText}\"

CONTEXTO DE APOIO DO PROJETO (use caso precise de dados reais, logo, cores ou contatos):
{$ctx['summary_prompt']}

CÓDIGO HTML ATUAL DE {$fileName}:
{$currentHtml}

INSTRUÇÃO OBRIGATÓRIA:
Aplique todos os ajustes solicitados acima que se apliquem a {$fileName} e devolva o arquivo HTML5 COMPLETO e válido (<!DOCTYPE html> ... </html>). Não remova seções existentes a menos que o ajuste peça explicitamente!
";
                $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, [
                    'provider'    => $agent['provider'] ?? 'gemini',
                    'model'       => $agent['model'] ?? 'gemini-flash-latest',
                    'temperature' => 0.4,
                    'max_tokens'  => 24576,
                    'timeout'     => 120,
                    'agent_slug'  => 'web_builder'
                ]);

                if ($llmRes['success'] && !empty($llmRes['content'])) {
                    $cleanHtml = $this->extractHtmlDocument($llmRes['content']);
                    if (stripos($cleanHtml, '<html') !== false && strlen($cleanHtml) > 500) {
                        @file_put_contents($filePath, $cleanHtml);
                    }
                }
            }

            $newPagesMeta[] = [
                'file'  => $fileName,
                'label' => $pg['label'],
                'url'   => $this->onboarding->resolvePublicUrl($newRelDir . '/' . $fileName)
            ];
        }

        $filesData['current_version'] = $nextVer;
        $filesData['versions'][(string)$nextVer] = [
            'rel_dir'    => $newRelDir,
            'pages'      => $newPagesMeta,
            'created_at' => date('c')
        ];

        $this->pdo->prepare("
            UPDATE ai_deliverables
            SET version = ?, status = 'internal_review', files_json = ?
            WHERE id = ?
        ")->execute([
            $nextVer,
            json_encode($filesData, JSON_UNESCAPED_UNICODE),
            $deliverableId
        ]);

        $reqByName = $options['requested_by_name'] ?? 'Equipe 3 Pixel';
        $this->pdo->prepare("
            INSERT INTO ai_deliverable_revisions (
                deliverable_id, version, requested_by_type, requested_by_name, feedback_text, snapshot_json, ai_changelog, created_at
            ) VALUES (?, ?, 'admin', ?, ?, ?, ?, NOW())
        ")->execute([
            $deliverableId,
            $nextVer,
            $reqByName,
            $feedbackText,
            json_encode($filesData['versions'][(string)$nextVer], JSON_UNESCAPED_UNICODE),
            "Versão v{$nextVer} gerada pela IA aplicando os ajustes solicitados."
        ]);

        return [
            'success' => true,
            'version' => $nextVer,
            'pages'   => $newPagesMeta
        ];
    }

    /**
     * Dispara o link da Prévia para o Cliente aprovar (WhatsApp + E-mail + Portal do Cliente)
     */
    public function sendPreviewToClient(int $deliverableId, array $options = []): array {
        $stmt = $this->pdo->prepare("
            SELECT d.*, p.name as project_name,
                   c.name as client_name, c.email as client_email, c.phone as client_phone, c.mobile_phone as client_mobile
            FROM ai_deliverables d
            JOIN projects p ON p.id = d.project_id
            JOIN clients c ON c.id = d.client_id
            WHERE d.id = ?
            LIMIT 1
        ");
        $stmt->execute([$deliverableId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new Exception('Prévia não encontrada.');
        }

        $this->pdo->prepare("UPDATE ai_deliverables SET status = 'awaiting_client' WHERE id = ?")->execute([$deliverableId]);

        $link = $this->onboarding->getBaseAppUrl() . '/preview_entrega.php?token=' . urlencode($row['public_token']);
        $firstName = explode(' ', trim($row['client_name'] ?? 'Cliente'))[0];
        $projName = $row['project_name'] ?? 'seu projeto';
        $ver = (int)($row['version'] ?? 1);

        $waSent = false;
        $emailSent = false;
        $warnings = [];

        if (!empty($options['send_whatsapp'])) {
            $phone = trim((string)($options['phone'] ?? ($row['client_mobile'] ?: ($row['client_phone'] ?? ''))));
            if ($phone === '') {
                $warnings[] = 'Cliente sem WhatsApp cadastrado.';
            } else {
                try {
                    $wa = WhatsAppService::getInstance($this->pdo);
                    $msg = "Olá, *{$firstName}*! Temos uma ótima novidade! 🚀✨\n\n"
                         . "A *Prévia Navegável (v{$ver})* do seu projeto *{$projName}* já está pronta para você navegar no computador e no celular!\n\n"
                         . "👉 Lá no topo da tela você pode alternar entre as páginas e clicar em *Aprovar Prévia* ou *Pedir Ajustes* direto pra nossa equipe:\n{$link}";
                    $wa->sendMessage($phone, $msg);
                    $waSent = true;
                } catch (Throwable $eWa) {
                    $warnings[] = 'WhatsApp: ' . $eWa->getMessage();
                }
            }
        }

        if (!empty($options['send_email'])) {
            $email = trim((string)($options['email'] ?? ($row['client_email'] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $warnings[] = 'Cliente sem e-mail válido.';
            } else {
                try {
                    $mailer = new MailSender();
                    $safeClient = htmlspecialchars($row['client_name']);
                    $safeProj = htmlspecialchars($projName);
                    $html = "
                    <div style='font-family:Arial,sans-serif;max-width:600px;margin:0 auto;background:#fff;border-radius:16px;overflow:hidden;border:1px solid #e2e8f0;'>
                        <div style='background:linear-gradient(135deg,#0f172a,#4f46e5);padding:28px 32px;color:#fff;'>
                            <p style='margin:0;font-size:11px;text-transform:uppercase;letter-spacing:1.5px;color:#c7d2fe;font-weight:700;'>3 Pixel Design • Central de Aprovação</p>
                            <h1 style='margin:8px 0 0;font-size:22px;'>Prévia Pronta: {$safeProj} (v{$ver})</h1>
                        </div>
                        <div style='padding:28px 32px;color:#334155;line-height:1.6;'>
                            <p>Olá, <strong>{$safeClient}</strong>!</p>
                            <p>A prévia interativa do seu projeto <strong>{$safeProj}</strong> está pronta para sua avaliação. Navegue pelas páginas, teste a versão celular e registre sua aprovação ou eventuais ajustes diretamente na barra superior.</p>
                            <p style='text-align:center;margin:28px 0;'>
                                <a href='{$link}' target='_blank' style='background:#10b981;color:#fff;text-decoration:none;font-weight:700;padding:14px 28px;border-radius:12px;display:inline-block;'>Visualizar & Aprovar Prévia →</a>
                            </p>
                            <p style='font-size:12px;color:#94a3b8;text-align:center;'>{$link}</p>
                        </div>
                    </div>";
                    $resM = $mailer->send([
                        'to'      => [$email],
                        'subject' => "Prévia Pronta para Aprovação (v{$ver}): {$projName} — 3 Pixel Design",
                        'html'    => $html,
                        'text'    => "Olá {$firstName}! Acesse e aprove a prévia (v{$ver}) do projeto {$projName}: {$link}"
                    ]);
                    if (!empty($resM['success'])) $emailSent = true;
                } catch (Throwable $eEm) {
                    $warnings[] = 'E-mail: ' . $eEm->getMessage();
                }
            }
        }

        return [
            'success'       => true,
            'studio_url'    => $link,
            'whatsapp_sent' => $waSent,
            'email_sent'    => $emailSent,
            'warnings'      => $warnings
        ];
    }

    /**
     * Registra a decisão do Cliente na tela de Prévia (Aprovar ou Pedir Ajustes)
     */
    public function recordClientDecision(string $token, string $decision, string $authorName, string $feedbackText = ''): array {
        $deliv = $this->getDeliverableByToken($token);
        if (!$deliv) {
            throw new Exception('Entrega não encontrada.');
        }

        $deliverableId = (int)$deliv['id'];
        $projectId = (int)$deliv['project_id'];
        $ver = (int)$deliv['version'];
        $authorName = trim($authorName) ?: ($deliv['client_name'] ?? 'Cliente');

        if ($decision === 'approve') {
            $this->pdo->prepare("
                UPDATE ai_deliverables
                SET status = 'approved', approved_at = NOW(), approved_by_name = ?
                WHERE id = ?
            ")->execute([$authorName, $deliverableId]);

            $this->pdo->prepare("
                INSERT INTO ai_deliverable_revisions (
                    deliverable_id, version, requested_by_type, requested_by_name, feedback_text, ai_changelog, created_at
                ) VALUES (?, ?, 'client', ?, ?, 'Prévia aprovada oficialmente pelo cliente!', NOW())
            ")->execute([$deliverableId, $ver, $authorName, $feedbackText ?: 'Layout e conteúdo aprovados!']);

            // Criar tarefa automática de Publicação Final no Kanban do Projeto
            try {
                $this->pdo->prepare("
                    INSERT INTO project_tasks (project_id, title, description, status, priority, task_type, estimated_hours, created_by, created_at)
                    VALUES (?, ?, ?, 'not_started', 'high', 'Publicação', 2.0, 1, NOW())
                ")->execute([
                    $projectId,
                    "Publicar Prévia Aprovada (v{$ver}) — {$deliv['title']}",
                    "O cliente {$authorName} aprovou oficialmente a versão v{$ver}. Realizar deploy definitivo no domínio/hospedagem."
                ]);
            } catch (Throwable $eT) {}

            return ['success' => true, 'status' => 'approved', 'message' => 'Prévia aprovada com sucesso! Nossa equipe já foi acionada para a publicação final.'];
        }

        if (trim($feedbackText) === '') {
            throw new Exception('Por favor, descreva os ajustes que gostaria de solicitar.');
        }

        $this->pdo->prepare("UPDATE ai_deliverables SET status = 'changes_requested' WHERE id = ?")->execute([$deliverableId]);
        $this->pdo->prepare("
            INSERT INTO ai_deliverable_revisions (
                deliverable_id, version, requested_by_type, requested_by_name, feedback_text, ai_changelog, created_at
            ) VALUES (?, ?, 'client', ?, ?, 'Ajustes solicitados pelo cliente — aguardando geração da próxima versão.', NOW())
        ")->execute([$deliverableId, $ver, $authorName, trim($feedbackText)]);

        return ['success' => true, 'status' => 'changes_requested', 'message' => 'Seus ajustes foram registrados! Nossa equipe já foi notificada e enviará a nova versão em breve.'];
    }

    // =========================================================================
    // MÉTODOS INTERNOS DE ENGENHARIA DE PROMPT E COMPILAÇÃO MULTI-PÁGINAS
    // =========================================================================

    private function collectFullProjectContext(int $projectId): array {
        $stmtP = $this->pdo->prepare("
            SELECT p.*, c.name as client_name, c.email as client_email, c.phone as client_phone, c.mobile_phone as client_mobile
            FROM projects p
            JOIN clients c ON c.id = p.client_id
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmtP->execute([$projectId]);
        $project = $stmtP->fetch(PDO::FETCH_ASSOC);
        if (!$project) {
            throw new Exception('Projeto não encontrado.');
        }

        $stB = $this->pdo->prepare("SELECT * FROM ai_project_brains WHERE project_id = ? LIMIT 1");
        $stB->execute([$projectId]);
        $brain = $stB->fetch(PDO::FETCH_ASSOC) ?: [];

        $logoUrl = '';
        if (!empty($brain['logo_path'])) {
            $logoUrl = $this->onboarding->resolvePublicUrl($brain['logo_path']);
        }

        $blocks = [];
        $rawPhone = preg_replace('/\D+/', '', (string)($project['client_mobile'] ?: ($project['client_phone'] ?? '')));
        if ($rawPhone !== '' && strlen($rawPhone) <= 11) $rawPhone = '55' . $rawPhone;

        $blocks[] = "IDENTIFICAÇÃO DO PROJETO E CLIENTE:\n"
            . "- Empresa / Marca: {$project['client_name']}\n"
            . "- Nome do Projeto: {$project['name']}\n"
            . "- Domínio: " . ($project['domain'] ?: 'Não informado') . "\n"
            . "- E-mail do Cliente: " . ($project['client_email'] ?: '') . "\n"
            . "- WhatsApp Oficial p/ links wa.me: " . ($rawPhone ?: '5531999999999') . "\n"
            . ($logoUrl ? "- URL REAL DA LOGO DO CLIENTE (USE EM <img src=\"{$logoUrl}\"> NO HEADER E FOOTER!): {$logoUrl}\n" : "- Logo em imagem ainda não enviada: crie um logotipo tipográfico/ícone elegante em HTML/SVG com o nome '{$project['client_name']}'.\n");

        if (!empty($brain)) {
            $pal = !empty($brain['color_palette_json']) ? $brain['color_palette_json'] : json_encode([
                $brain['primary_color'] ?? '#2563EB',
                $brain['secondary_color'] ?? '#0F172A',
                $brain['accent_color'] ?? '#10B981'
            ]);
            $blocks[] = "DOSSIÊ ESTRATÉGICO & IDENTIDADE VISUAL:\n"
                . "- Nicho: " . ($brain['niche'] ?? '') . "\n"
                . "- Público-Alvo: " . ($brain['target_audience'] ?? '') . "\n"
                . "- Proposta de Valor: " . ($brain['value_proposition'] ?: ($brain['unique_value_prop'] ?? '')) . "\n"
                . "- Tom de Voz: " . ($brain['tone_of_voice'] ?? '') . "\n"
                . "- Posicionamento: " . ($brain['brand_positioning'] ?? '') . "\n"
                . "- Paleta de Cores (HEX): {$pal}\n"
                . "- Tipografia sugerida: " . ($brain['typography'] ?? 'Plus Jakarta Sans + Inter') . "\n"
                . "- Escopo resumido: " . ($brain['scope_summary'] ?? '');
        }

        // Briefings do projeto (tópicos + conversa + imagens enviadas)
        $stBr = $this->pdo->prepare("SELECT * FROM briefings WHERE project_id = ? ORDER BY id DESC");
        $stBr->execute([$projectId]);
        $clientImages = [];
        foreach ($stBr->fetchAll(PDO::FETCH_ASSOC) as $br) {
            $ans = !empty($br['answers_json']) ? (json_decode($br['answers_json'], true) ?: []) : [];
            if (!empty($ans)) {
                $lines = ["INFORMAÇÕES REAIS DO BRIEFING:"];
                foreach ($ans as $k => $v) {
                    $val = is_array($v) ? implode(', ', $v) : (string)$v;
                    if (trim($val) !== '') $lines[] = "• {$k}: {$val}";
                }
                $blocks[] = implode("\n", $lines);
            }
            if (!empty($br['conversation_json'])) {
                $conv = json_decode($br['conversation_json'], true) ?: [];
                $cLines = [];
                foreach ($conv as $m) {
                    if (($m['role'] ?? '') === 'user') {
                        $t = trim(($m['text'] ?? '') . (!empty($m['transcript']) ? ' ' . $m['transcript'] : ''));
                        if ($t !== '') $cLines[] = "- Fala do cliente: {$t}";
                    }
                }
                if (!empty($cLines)) {
                    $blocks[] = "FALAS LITERAIS DO CLIENTE NA ENTREVISTA:\n" . implode("\n", $cLines);
                }
            }
            if (!empty($br['attachments_json'])) {
                foreach ((json_decode($br['attachments_json'], true) ?: []) as $att) {
                    if (!empty($att['is_image']) && !empty($att['url'])) {
                        $clientImages[] = $att['name'] . ': ' . $att['url'];
                        if (!$logoUrl && stripos($att['name'] ?? '', 'logo') !== false) {
                            $logoUrl = $att['url'];
                        }
                    }
                }
            }
        }
        if (!empty($clientImages)) {
            $blocks[] = "IMAGENS ENVIADAS PELO CLIENTE (USE SE PERTINENTE):\n" . implode("\n", $clientImages);
        }

        // Última nota de Copywriting aprovada do projeto (se houver)
        try {
            $stN = $this->pdo->prepare("SELECT title, content FROM project_notes WHERE project_id = ? ORDER BY id DESC LIMIT 2");
            $stN->execute([$projectId]);
            foreach ($stN->fetchAll(PDO::FETCH_ASSOC) as $note) {
                if (!empty($note['content'])) {
                    $blocks[] = "NOTA / COPYWRITING DO PROJETO ({$note['title']}):\n" . mb_substr($note['content'], 0, 8000);
                }
            }
        } catch (Throwable $eN) {}

        return [
            'project'        => $project,
            'brain'          => $brain,
            'logo_url'       => $logoUrl,
            'whatsapp_clean' => $rawPhone ?: '5531999999999',
            'summary_prompt' => implode("\n\n====================\n\n", $blocks)
        ];
    }

    private function generateMasterIndexHtml(array $ctx, string $mode, string $visualStyle, string $customInstructions): string {
        $agent = $this->engine->getAgent('web_builder');
        $isMulti = ($mode === 'multipage_site');

        $navRule = $isMulti
            ? "ESTE É UM SITE INSTITUCIONAL MULTI-PÁGINAS COMPLETO! No <header> (desktop e menu mobile) e no <footer>, os links de navegação DEVEM apontar EXATAMENTE para estes arquivos relativos:\n"
              . "  • `index.html` (Início)\n"
              . "  • `sobre.html` (Sobre Nós)\n"
              . "  • `servicos.html` (Serviços / Soluções)\n"
              . "  • `contato.html` (Contato)\n"
              . "Envolva o cabeçalho em `<header id=\"site-header\">...</header>`, o conteúdo principal em `<main id=\"site-main\">...</main>` e o rodapé em `<footer id=\"site-footer\">...</footer>`!"
            : "ESTA É UMA LANDING PAGE DE ALTA CONVERSÃO EM PÁGINA ÚNICA! Todos os links do menu superior devem rolar suavemente para âncoras da própria página (`#beneficios`, `#servicos`, `#como-funciona`, `#depoimentos`, `#faq`, `#contato`).";

        $styleGuide = [
            'auto'            => 'Escolha o melhor estilo visual de alto padrão (Dark Premium ou Clean Sofisticado) coerente com o nicho e a paleta do cliente.',
            'dark_premium'    => 'Visual Dark Mode Sofisticado (fundo slate-950/zinc-950, glassmorphism sutil, gradientes elegantes, alto contraste e tipografia imponente).',
            'light_corporate' => 'Visual Clean Corporativo Claro (fundo branco/slate-50, cards com sombras macias, azul/cor da marca vibrante, máxima legibilidade e confiança).',
            'modern_vibrant'  => 'Visual Moderno e Vibrante (gradientes contemporâneos, bento grids dinâmicos, badges modernas e forte energia comercial).',
            'minimal_luxury'  => 'Visual Editorial Minimalista de Alto Padrão (muito respiro, tipografia nobre, bordas finas e estética boutique).'
        ][$visualStyle] ?? 'Visual de alto padrão digno de uma agência digital premiada.';

        $systemPrompt = ($agent['system_prompt'] ?? 'Você é um Diretor de Arte Web Sênior e Desenvolvedor Tailwind CSS premiado.')
            . "\n\nREGRAS TÉCNICAS OBRIGATÓRIAS:\n"
            . "1. Retorne APENAS o documento HTML5 completo (`<!DOCTYPE html>` até `</html>`), sem texto explicativo antes ou depois.\n"
            . "2. Inclua no `<head>`: Tailwind CSS CDN (`https://cdn.tailwindcss.com`), FontAwesome 6.4 (`https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css`), Google Fonts elegantes e configuração `tailwind.config` com as cores exatas da marca.\n"
            . "3. PROIBIDO CONTEÚDO RASO OU LOREM IPSUM! Escreva textos ricos, persuasivos, reais e completos em português brasileiro usando TODOS os dados do cliente.\n"
            . "4. Inclua pelo menos 8 a 10 seções ricas e completas na página:\n"
            . "   - Header fixo com backdrop-blur, Logo real do cliente (ou monograma elegante), menu responsivo (com menu mobile funcional em JS!) e botão CTA.\n"
            . "   - Hero impactante com badge de autoridade, Headline magnética H1, Subheadline densa, 2 botões CTA, prova social rápida e composição visual rica (cards flutuantes/métricas ou foto contextual Unsplash de alta qualidade).\n"
            . "   - Faixa de Números / Autoridade / Diferenciais rápidos.\n"
            . "   - Seção Dores do Mercado vs. A Transformação que a empresa entrega.\n"
            . "   - Grade Completa de Serviços / Soluções (com ícone, descrição rica, entregáveis em bullet points e link/CTA em cada card).\n"
            . "   - Metodologia / Como Funciona passo a passo numerado (Etapas 01, 02, 03, 04).\n"
            . "   - Seção Sobre / Autoridade & Diferenciais Competitivos (Bento Grid ou Split Layout).\n"
            . "   - Seção de Depoimentos / Cases de Clientes.\n"
            . "   - Perguntas Frequentes (FAQ) em Acordeão interativo funcional em JavaScript (mínimo 5 perguntas reais).\n"
            . "   - Seção de Conversão Final + Rodapé Comercial completo + Botão Flutuante de WhatsApp no canto inferior direito apontando para `https://wa.me/{$ctx['whatsapp_clean']}`!";

        $userPrompt = "
{$navRule}

ESTILO VISUAL SOLICITADO:
{$styleGuide}
" . ($customInstructions !== '' ? "\nINSTRUÇÕES EXTRAS DO DIRETOR DE CRIAÇÃO:\n{$customInstructions}\n" : "") . "

DADOS COMPLETOS DO PROJETO, DOSSIÊ E BRIEFING DO CLIENTE:
{$ctx['summary_prompt']}

Construa agora o arquivo `index.html` COMPLETO, RICO EM CONTEÚDO, 100% RESPONSIVO e PRONTO PARA APROVAÇÃO DO CLIENTE!
";

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, [
            'provider'    => $agent['provider'] ?? 'gemini',
            'model'       => $agent['model'] ?? 'gemini-flash-latest',
            'temperature' => 0.55,
            'max_tokens'  => 24576,
            'timeout'     => 120,
            'agent_slug'  => 'web_builder'
        ]);

        if (!$llmRes['success'] || empty($llmRes['content'])) {
            throw new Exception('Não foi possível gerar o HTML principal: ' . ($llmRes['error'] ?? 'Sem resposta da IA'));
        }

        $html = $this->extractHtmlDocument($llmRes['content']);
        if (stripos($html, '<html') === false || strlen($html) < 800) {
            throw new Exception('A IA retornou um HTML incompleto. Tente clicar em Gerar Prévia novamente.');
        }

        return $html;
    }

    /**
     * Gera as 3 páginas internas (sobre.html, servicos.html, contato.html) reaproveitando o exato Shell (Head + Header + Footer) da Home!
     */
    private function generateInternalPagesFromMaster(string $masterHtml, array $ctx, string $visualStyle, string $customInstructions): array {
        // Extrair shell antes e depois de <main ...>...</main>
        $beforeMain = '';
        $afterMain = '';
        if (preg_match('/^(.*?)<main\b[^>]*>.*<\/main>(.*)$/is', $masterHtml, $m)) {
            $beforeMain = $m[1];
            $afterMain = $m[2];
        } else {
            // Fallback: extrair entre </header> e <footer
            if (preg_match('/^(.*?<\/header>)(.*)(<footer\b.*)$/is', $masterHtml, $m2)) {
                $beforeMain = $m2[1];
                $afterMain = $m2[3];
            } else {
                return [];
            }
        }

        // Pegar snippet do header/classes da Home para a IA seguir exatamente a mesma estética (dark/light, cores, fontes)
        $themeSample = mb_substr($beforeMain, 0, 3500);

        $agent = $this->engine->getAgent('web_builder');
        $systemPrompt = "Você é Diretor de Arte Web e Copywriter Sênior da 3 Pixel Design. Gere o conteúdo HTML interno (`<main id=\"site-main\">...</main>`) das 3 páginas internas (`sobre.html`, `servicos.html` e `contato.html`) seguindo EXATAMENTE o mesmo tema visual (mesmo fundo claro ou escuro, mesmas cores Tailwind, mesma tipografia e mesmo nível de riqueza) da página inicial.";

        $userPrompt = "
AMOSTRA DO HEAD E HEADER DA HOME (SIGA EXATAMENTE AS MESMAS CLASSES DE COR/TEMA CLARO OU ESCURO!):
{$themeSample}

" . ($customInstructions !== '' ? "INSTRUÇÕES EXTRAS: {$customInstructions}\n" : "") . "

DADOS DO PROJETO E BRIEFING DO CLIENTE:
{$ctx['summary_prompt']}

Gere o HTML rico de `<main id=\"site-main\">...</main>` para cada uma das 3 páginas internas:
1. `sobre_main`: Hero interno Sobre Nós + História completa da empresa + Números e Marcos + Missão, Visão e Valores em cards + Por que somos diferentes + Chamada final para `contato.html` ou WhatsApp (`https://wa.me/{$ctx['whatsapp_clean']}`).
2. `servicos_main`: Hero interno Nossos Serviços + Seção detalhada de CADA serviço do cliente (com explicação profunda, o que inclui, para quem é indicado e botão de solicitar orçamento daquele serviço no WhatsApp) + Metodologia Passo a Passo + FAQ específico de contratação.
3. `contato_main`: Hero interno Fale Conosco + Cards diretos de atendimento (WhatsApp `https://wa.me/{$ctx['whatsapp_clean']}`, Telefone, E-mail, Endereço/Região, Horário e Redes Sociais) + Formulário Comercial Completo de Orçamento (com script inline simples `onsubmit` que abre o WhatsApp da empresa já com Nome, Serviço de interesse e Mensagem preenchidos!).

RETORNE APENAS UM JSON VÁLIDO NESTE FORMATO:
{
  \"sobre_main\": \"<main id=\\\"site-main\\\">...</main>\",
  \"servicos_main\": \"<main id=\\\"site-main\\\">...</main>\",
  \"contato_main\": \"<main id=\\\"site-main\\\">...</main>\"
}
";

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, [
            'provider'    => $agent['provider'] ?? 'gemini',
            'model'       => $agent['model'] ?? 'gemini-flash-latest',
            'temperature' => 0.5,
            'max_tokens'  => 24576,
            'timeout'     => 120,
            'json_mode'   => true,
            'agent_slug'  => 'web_builder'
        ]);

        if (!$llmRes['success'] || empty($llmRes['content'])) {
            return [];
        }

        $parsed = json_decode($this->extractJson($llmRes['content']), true);
        if (!is_array($parsed)) {
            return [];
        }

        $pages = [];
        $titleSuffix = htmlspecialchars($ctx['project']['client_name'] ?? $ctx['project']['name']);
        $map = [
            'sobre.html'    => ['key' => 'sobre_main',    'title' => "Sobre Nós | {$titleSuffix}"],
            'servicos.html' => ['key' => 'servicos_main', 'title' => "Serviços & Soluções | {$titleSuffix}"],
            'contato.html'  => ['key' => 'contato_main',  'title' => "Contato & Orçamento | {$titleSuffix}"]
        ];

        foreach ($map as $file => $cfg) {
            $mainBlock = trim((string)($parsed[$cfg['key']] ?? ''));
            if ($mainBlock === '') continue;
            if (stripos($mainBlock, '<main') === false) {
                $mainBlock = "<main id=\"site-main\">\n{$mainBlock}\n</main>";
            }
            $headAdjusted = preg_replace('/<title>.*?<\/title>/is', '<title>' . $cfg['title'] . '</title>', $beforeMain, 1);
            $pages[$file] = $headAdjusted . "\n" . $mainBlock . "\n" . $afterMain;
        }

        return $pages;
    }

    private function extractHtmlDocument(string $raw): string {
        $raw = trim($raw);
        if (preg_match('/```html\s*(.*?)\s*```/is', $raw, $m)) {
            $raw = trim($m[1]);
        } elseif (preg_match('/```\s*(<!DOCTYPE.*?)\s*```/is', $raw, $m2)) {
            $raw = trim($m2[1]);
        }
        if (preg_match('/(<!DOCTYPE html.*<\/html>)/is', $raw, $mDoc)) {
            return $mDoc[1];
        }
        if (preg_match('/(<html.*<\/html>)/is', $raw, $mHtml)) {
            return "<!DOCTYPE html>\n" . $mHtml[1];
        }
        return $raw;
    }

    private function extractJson(string $text): string {
        $text = trim($text);
        if (preg_match('/```json\s*(.*?)\s*```/is', $text, $matches)) return $matches[1];
        if (preg_match('/\{.*\}/s', $text, $matches)) return $matches[0];
        return $text;
    }
}

