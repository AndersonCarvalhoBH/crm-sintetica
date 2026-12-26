<?php
/**
 * AIProjectService - Arquiteto de Projetos, Escopo, Copywriter & Kanban da 3 Pixel Design
 *
 * Fluxo em 2 etapas com revisão humana:
 * 1) generateProposal($briefingId): Lê toda a entrevista conversacional (respostas, resumo,
 *    conversa, transcrições de áudio e tipo do projeto) e devolve um plano completo (Resumo
 *    Executivo, Estrutura/Entregáveis, Copywriting e Lista de Tarefas) para o gestor revisar e editar.
 * 2) applyApprovedProposal($projectId, $data, $userId): Após ajustes e aprovação do gestor,
 *    cria imediatamente as tarefas na coluna 'not_started' do Kanban e salva o Copywriting na aba Notas!
 */

require_once __DIR__ . '/AgentEngine.php';

class AIProjectService {
    private $pdo;
    private $engine;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?: Database::getInstance()->getConnection();
        $this->engine = AgentEngine::getInstance($this->pdo);
    }

    /**
     * Etapa 1: Gera a proposta completa (Resumo + Estrutura + Copy + Tarefas) SEM gravar no Kanban ainda
     */
    public function generateProposal(int $briefingId): array {
        $stmt = $this->pdo->prepare("
            SELECT b.*, p.name as project_name, p.project_type, p.domain, p.description as project_description,
                   c.name as client_name
            FROM briefings b
            LEFT JOIN projects p ON b.project_id = p.id
            LEFT JOIN clients c ON p.client_id = c.id
            WHERE b.id = ?
            LIMIT 1
        ");
        $stmt->execute([$briefingId]);
        $briefing = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$briefing) {
            throw new Exception("Briefing #{$briefingId} não encontrado.");
        }

        $contextParts = [];
        $projectType = strtoupper(trim((string)($briefing['interview_goal'] ?: ($briefing['project_type'] ?? 'WEBSITE'))));
        $contextParts[] = "DADOS DO PROJETO:\n"
            . "- Empresa/Cliente: {$briefing['client_name']}\n"
            . "- Projeto: {$briefing['project_name']}\n"
            . "- Tipo/Objetivo: {$projectType}\n"
            . (!empty($briefing['domain']) ? "- Domínio: {$briefing['domain']}\n" : "")
            . (!empty($briefing['project_description']) ? "- Descrição inicial: {$briefing['project_description']}\n" : "")
            . (!empty($briefing['agent_instructions']) ? "- Instruções do Gestor: {$briefing['agent_instructions']}\n" : "");

        $summary = !empty($briefing['summary_json']) ? (json_decode($briefing['summary_json'], true) ?: []) : [];
        if (!empty($summary['executive_summary'])) {
            $contextParts[] = "VISÃO GERAL EXTRAÍDA:\n" . $summary['executive_summary'];
        }

        $answers = json_decode($briefing['answers_json'] ?? '{}', true) ?: [];
        $detectedTone = 'Profissional, persuasivo e alinhado ao nicho do cliente';
        if (!empty($answers)) {
            $lines = ["TÓPICOS E RESPOSTAS ESTRUTURADAS:"];
            foreach ($answers as $q => $a) {
                $val = is_array($a) ? implode(', ', $a) : (string)$a;
                if (trim($val) === '') continue;
                $lines[] = "- {$q}: {$val}";
                $qLower = mb_strtolower((string)$q);
                if (strpos($qLower, 'tom') !== false || strpos($qLower, 'voz') !== false || strpos($qLower, 'estilo') !== false) {
                    $detectedTone = $val;
                }
            }
            $contextParts[] = implode("\n", $lines);
        }

        if (!empty($briefing['conversation_json'])) {
            $conv = json_decode($briefing['conversation_json'], true) ?: [];
            $chatLines = [];
            foreach ($conv as $m) {
                $who = (($m['role'] ?? '') === 'assistant') ? 'Consultor' : 'Cliente';
                $txt = trim(($m['text'] ?? '') . (!empty($m['transcript']) ? ' [Áudio: ' . $m['transcript'] . ']' : ''));
                if ($txt !== '') $chatLines[] = "{$who}: {$txt}";
            }
            if (!empty($chatLines)) {
                $contextParts[] = "HISTÓRICO DA ENTREVISTA COM O CLIENTE:\n" . implode("\n", $chatLines);
            }
        } elseif (!empty($briefing['audio_transcript'])) {
            $contextParts[] = "TRANSCRIÇÃO DE ÁUDIO DO CLIENTE:\n" . $briefing['audio_transcript'];
        }

        $fullContext = implode("\n\n---\n\n", $contextParts);

        $agent = $this->engine->getAgent('project_architect');
        $systemPrompt = $agent['system_prompt'] ?? 'Você é o Arquiteto Sênior de Projetos, Estrategista e Copywriter da 3 Pixel Design.';
        $baseTone = $agent['tone_of_voice'] ?? 'Alta Conversão, StoryBrand & Magnético';

        $userPrompt = "
Analise todas as informações coletadas no briefing abaixo para o projeto '{$briefing['project_name']}' (Tipo: {$projectType}) da empresa '{$briefing['client_name']}':

{$fullContext}

DIRETRIZES:
- Adapte toda a estrutura, o copywriting/roteiro e as tarefas do Kanban especificamente para o tipo de projeto '{$projectType}' (ex: Site Institucional, Landing Page, E-commerce, Social Media ou Gestão de Tráfego Pago).
- Tom de Voz Base: {$baseTone} | Tom detectado para o cliente: {$detectedTone}.

SUA MISSÃO:
1. Criar um RESUMO EXECUTIVO denso e estratégico do projeto (posicionamento, público, proposta única de valor, estilo visual e metas de conversão).
2. Definir a ESTRUTURA / MAPA COMPLETO DE SEÇÕES E PÁGINAS.
3. Redigir o COPYWRITING COMPLETO E PROFUNDO DE PRODUÇÃO (NÃO RESUMA! Escreva os textos reais completos de cada página/seção em Markdown detalhado: Headline H1, Subheadline, Barra de Números/Autoridade, Dores vs. Solução, Copy individual detalhada de CADA Serviço/Produto, Passo a Passo da Metodologia, História/Sobre Nós completo, Diferenciais, Provas Sociais, pelo menos 5 Perguntas e Respostas completas de FAQ, Chamadas para Ação e Rodapé Comercial).
4. Desdobrar a LISTA DE TAREFAS PRÁTICAS para o KANBAN da equipe (entre 7 e 12 tarefas claras e acionáveis, com prioridade 'high', 'medium' ou 'low' e horas estimadas).

RETORNE APENAS UM JSON VÁLIDO NESTE FORMATO EXATO:
{
  \"executive_summary\": \"Resumo claro e direto do que será feito neste projeto, público, proposta de valor e diretrizes principais\",
  \"applied_tone_of_voice\": \"Resumo curto do tom de voz aplicado\",
  \"sitemap\": [\"Item/Seção/Entregável 1\", \"Item/Seção/Entregável 2\", \"Item/Seção/Entregável 3\"],
  \"copywriting\": \"## Estrutura e Copywriting Completo\\n\\nTexto persuasivo completo em Markdown...\",
  \"tasks\": [
    {
      \"title\": \"Título claro da tarefa\",
      \"description\": \"Descrição prática do que precisa ser executado nesta etapa\",
      \"priority\": \"high\",
      \"estimated_hours\": 2.0
    }
  ]
}
";

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, [
            'provider'    => $agent['provider'] ?? 'gemini',
            'model'       => (!empty($agent['model']) && $agent['model'] !== 'gemini-1.5-flash') ? $agent['model'] : 'gemini-flash-latest',
            'temperature' => 0.6,
            'max_tokens'  => 8192,
            'json_mode'   => true,
            'agent_slug'  => 'project_architect'
        ]);

        if (!$llmRes['success'] || empty($llmRes['content'])) {
            throw new Exception('Falha ao gerar plano com IA: ' . ($llmRes['error'] ?? 'Sem resposta da IA'));
        }

        $parsed = json_decode($this->extractJson($llmRes['content']), true);
        if (!is_array($parsed) || empty($parsed['tasks'])) {
            throw new Exception('A IA retornou um formato inesperado. Tente gerar novamente.');
        }

        return [
            'success'               => true,
            'briefing_id'           => (int)$briefing['id'],
            'project_id'            => (int)$briefing['project_id'],
            'project_name'          => $briefing['project_name'],
            'project_type'          => $projectType,
            'executive_summary'     => $parsed['executive_summary'] ?? '',
            'applied_tone_of_voice' => $parsed['applied_tone_of_voice'] ?? $detectedTone,
            'sitemap'               => is_array($parsed['sitemap'] ?? null) ? $parsed['sitemap'] : [],
            'copywriting'           => $parsed['copywriting'] ?? '',
            'tasks'                 => is_array($parsed['tasks']) ? $parsed['tasks'] : []
        ];
    }

    /**
     * Etapa 2: Grava efetivamente as Tarefas revisadas no Kanban e o Copywriting nas Notas do Projeto!
     */
    public function applyApprovedProposal(int $projectId, array $data, int $userId = 1, ?int $briefingId = null): array {
        if ($projectId <= 0) {
            throw new Exception('ID do projeto inválido.');
        }

        $tasks = is_array($data['tasks'] ?? null) ? $data['tasks'] : [];
        $saveCopy = !empty($data['save_copy']);
        $copywriting = trim((string)($data['copywriting'] ?? ''));
        $execSummary = trim((string)($data['executive_summary'] ?? ''));
        $tone = trim((string)($data['applied_tone_of_voice'] ?? ''));
        $updateDossier = !empty($data['update_dossier']);

        $createdTasks = 0;
        if (!empty($tasks)) {
            $stmtTask = $this->pdo->prepare("
                INSERT INTO project_tasks (
                    project_id, title, description, status, priority, task_type, estimated_hours, created_by, created_at
                ) VALUES (?, ?, ?, 'not_started', ?, 'Desenvolvimento', ?, ?, NOW())
            ");
            foreach ($tasks as $t) {
                $title = trim((string)($t['title'] ?? ''));
                if ($title === '') continue;
                $desc = trim((string)($t['description'] ?? ''));
                $prio = in_array(($t['priority'] ?? ''), ['low', 'medium', 'high', 'urgent'], true) ? $t['priority'] : 'medium';
                $hours = max(0, (float)($t['estimated_hours'] ?? 1.0));

                $stmtTask->execute([$projectId, $title, $desc, $prio, $hours, $userId ?: 1]);
                $createdTasks++;
            }
        }

        $noteId = null;
        if ($saveCopy && ($copywriting !== '' || $execSummary !== '')) {
            $noteBody = '';
            if ($execSummary !== '') {
                $noteBody .= "## Resumo Estratégico do Escopo\n" . $execSummary . "\n\n";
            }
            if ($tone !== '') {
                $noteBody .= "**Tom de Voz Aplicado:** " . $tone . "\n\n---\n\n";
            }
            $noteBody .= $copywriting;

            $stmtNote = $this->pdo->prepare("
                INSERT INTO project_notes (project_id, type, title, content, created_by, created_at)
                VALUES (?, 'public', ?, ?, ?, NOW())
            ");
            $noteTitle = 'Escopo & Copywriting Aprovados (IA) — ' . date('d/m/Y H:i');
            $stmtNote->execute([$projectId, $noteTitle, trim($noteBody), $userId ?: 1]);
            $noteId = (int)$this->pdo->lastInsertId();
        }

        $dossierUpdated = false;
        if ($updateDossier) {
            try {
                require_once __DIR__ . '/AIOnboardingService.php';
                $onb = new AIOnboardingService($this->pdo);
                $onb->synthesizeProjectBrain($projectId, $briefingId);
                $dossierUpdated = true;
            } catch (Throwable $eDoss) {
                error_log('Dossier update warning on applyApprovedProposal: ' . $eDoss->getMessage());
            }
        }

        return [
            'success'         => true,
            'created_tasks'   => $createdTasks,
            'note_id'         => $noteId,
            'dossier_updated' => $dossierUpdated
        ];
    }

    /**
     * Mantido por compatibilidade com chamadas legadas da Central de Agentes
     */
    public function processBriefing(int $briefingId): array {
        $proposal = $this->generateProposal($briefingId);
        $projectId = (int)$proposal['project_id'];
        $appliedTone = $proposal['applied_tone_of_voice'];

        $actionTasksId = $this->engine->createAction(
            'project_architect',
            'create_kanban_tasks',
            'project',
            $projectId,
            "Criar " . count($proposal['tasks']) . " Tarefas no Kanban: {$proposal['project_name']}",
            "Tom de Voz: {$appliedTone}",
            [
                'project_id'    => $projectId,
                'tone_of_voice' => $appliedTone,
                'tasks'         => $proposal['tasks']
            ]
        );

        $actionCopyId = $this->engine->createAction(
            'project_architect',
            'save_project_copy',
            'project',
            $projectId,
            "Salvar Copywriting ({$appliedTone}): {$proposal['project_name']}",
            "Textos persuasivos completos prontos para aplicação.",
            [
                'project_id'    => $projectId,
                'tone_of_voice' => $appliedTone,
                'copywriting'   => $proposal['copywriting']
            ]
        );

        return [
            'success'             => true,
            'action_tasks_id'     => $actionTasksId,
            'action_copy_id'      => $actionCopyId,
            'applied_tone'        => $appliedTone,
            'tasks_count'         => count($proposal['tasks']),
            'copywriting_preview' => substr($proposal['copywriting'], 0, 200) . '...'
        ];
    }

    private function extractJson(string $text): string {
        $text = trim($text);
        if (preg_match('/```json\s*(.*?)\s*```/is', $text, $matches)) {
            return $matches[1];
        }
        if (preg_match('/\{.*\}/s', $text, $matches)) {
            return $matches[0];
        }
        return $text;
    }
}
