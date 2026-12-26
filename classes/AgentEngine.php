<?php
/**
 * AgentEngine - Motor Central dos Agentes de IA da 3 Pixel Design
 * Gerencia execução de LLMs (Gemini / OpenAI), auditoria de tokens,
 * criação de ações proativas e orquestração do Human-in-the-Loop.
 */

require_once __DIR__ . '/../config/database.php';

class AgentEngine {
    private static $instance = null;
    private $pdo;
    private $geminiKey = null;
    private $openaiKey = null;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?: Database::getInstance()->getConnection();
        $this->loadApiKeys();
    }

    public static function getInstance(?PDO $pdo = null): self {
        if (self::$instance === null) {
            self::$instance = new self($pdo);
        }
        return self::$instance;
    }

    /**
     * Carrega chaves de API salvas na tabela system_config ou app_settings
     */
    private function loadApiKeys() {
        try {
            // 1. Tentar ler de app_settings
            try {
                $stmt = $this->pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('gemini_api_key', 'openai_api_key')");
                $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
                $this->geminiKey = $rows['gemini_api_key'] ?? '';
                $this->openaiKey = $rows['openai_api_key'] ?? '';
            } catch (Throwable $e1) {}

            // 2. Se vazio, tentar ler de system_config
            if (empty($this->geminiKey) || empty($this->openaiKey)) {
                try {
                    $stmt2 = $this->pdo->query("SELECT config_key, config_value FROM system_config WHERE config_key IN ('gemini_api_key', 'openai_api_key')");
                    $rows2 = $stmt2->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
                    if (empty($this->geminiKey)) $this->geminiKey = $rows2['gemini_api_key'] ?? '';
                    if (empty($this->openaiKey)) $this->openaiKey = $rows2['openai_api_key'] ?? '';
                } catch (Throwable $e2) {}
            }
        } catch (Throwable $e) {
            $this->geminiKey = '';
            $this->openaiKey = '';
        }
    }

    /**
     * Retorna lista de todos os agentes cadastrados com contadores de ações
     */
    public function listAgents(): array {
        $sql = "
            SELECT a.*,
                   COUNT(CASE WHEN act.status = 'pending' THEN 1 END) as pending_actions,
                   COUNT(CASE WHEN act.status = 'executed' THEN 1 END) as executed_actions,
                   COUNT(act.id) as total_actions
            FROM ai_agents a
            LEFT JOIN ai_agent_actions act ON a.slug = act.agent_slug
            GROUP BY a.id
            ORDER BY a.id ASC
        ";
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Busca dados de um agente específico
     */
    public function getAgent(string $slug): ?array {
        $stmt = $this->pdo->prepare("SELECT * FROM ai_agents WHERE slug = ? LIMIT 1");
        $stmt->execute([$slug]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        return $res ?: null;
    }

    /**
     * Atualiza configurações de um agente
     */
    public function updateAgent(string $slug, array $data): bool {
        $fields = [];
        $values = [];
        
        $allowed = ['name', 'description', 'tone_of_voice', 'system_prompt', 'provider', 'model', 'temperature', 'is_active', 'auto_dispatch'];
        foreach ($allowed as $field) {
            if (isset($data[$field])) {
                $fields[] = "`$field` = ?";
                $values[] = $data[$field];
            }
        }
        
        if (empty($fields)) return false;
        
        $values[] = $slug;
        $sql = "UPDATE ai_agents SET " . implode(', ', $fields) . " WHERE slug = ?";
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute($values);
    }

    /**
     * Chamada unificada para o provedor LLM configurado
     */
    public function callLLM(string $systemPrompt, string $userPrompt, array $options = []): array {
        $provider = $options['provider'] ?? 'gemini';
        $model = $options['model'] ?? ($provider === 'gemini' ? 'gemini-flash-latest' : 'gpt-4o-mini');
        $temperature = $options['temperature'] ?? 0.7;
        $agentSlug = $options['agent_slug'] ?? 'custom';

        // Se houver tom de voz nas opções ou no agente, injetar como reforço no system prompt
        if (!empty($options['tone_of_voice'])) {
            $systemPrompt .= "\n\nDIRETRIZ OBRIGATÓRIA DE TOM DE VOZ:\n" . $options['tone_of_voice'];
        }

        $startTime = microtime(true);
        $result = [
            'success' => false,
            'content' => '',
            'tokens' => 0,
            'execution_time_ms' => 0,
            'error' => null
        ];

        try {
            if ($provider === 'gemini') {
                $result = $this->callGemini($systemPrompt, $userPrompt, $model, $temperature, $options);
            } else {
                $result = $this->callOpenAI($systemPrompt, $userPrompt, $model, $temperature);
            }
        } catch (Throwable $e) {
            $result['success'] = false;
            $result['error'] = $e->getMessage();
        }

        $endTime = microtime(true);
        $result['execution_time_ms'] = round(($endTime - $startTime) * 1000);

        // Registrar auditoria
        $this->logExecution($agentSlug, $result);

        return $result;
    }

    /**
     * Conexão nativa com a API do Google Gemini (suporta texto, visão multimodal e JSON mode)
     */
    private function callGemini(string $systemPrompt, string $userPrompt, string $model, float $temperature, array $options = []): array {
        if (empty($this->geminiKey)) {
            throw new Exception("Chave da API do Google Gemini não está configurada no painel.");
        }

        // Mapeamento automático de modelos legados para as versões ativas do Google
        $legacyMap = [
            'gemini-1.5-flash' => 'gemini-flash-latest',
            'gemini-2.0-flash' => 'gemini-flash-latest',
            'gemini-2.5-flash' => 'gemini-flash-latest',
            'gemini-1.5-pro'   => 'gemini-pro-latest',
            'gemini-2.0-pro'   => 'gemini-pro-latest',
            'gemini-2.5-pro'   => 'gemini-pro-latest'
        ];
        if (isset($legacyMap[$model])) {
            $model = $legacyMap[$model];
        }

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . $this->geminiKey;

        $userParts = [
            ['text' => $userPrompt]
        ];

        // Suporte Multimodal (Imagem ou Áudio via inline_image / inline_media)
        $mediaItem = $options['inline_media'] ?? ($options['inline_image'] ?? null);
        if (!empty($mediaItem['data']) && !empty($mediaItem['mime_type'])) {
            $userParts[] = [
                'inline_data' => [
                    'mime_type' => $mediaItem['mime_type'],
                    'data'      => $mediaItem['data']
                ]
            ];
        }

        $genConfig = [
            'temperature'     => (float)$temperature,
            'maxOutputTokens' => (int)($options['max_tokens'] ?? 4096)
        ];
        if (!empty($options['json_mode'])) {
            $genConfig['responseMimeType'] = 'application/json';
        }

        $body = [
            'contents' => [
                [
                    'role'  => 'user',
                    'parts' => $userParts
                ]
            ],
            'systemInstruction' => [
                'parts' => [
                    ['text' => $systemPrompt]
                ]
            ],
            'generationConfig' => $genConfig
        ];

        $timeoutSec = max(30, (int)($options['timeout'] ?? 90));
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSec);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            throw new Exception("Falha de conexão com Gemini: " . $curlError);
        }

        $json = json_decode($response, true);
        if ($httpCode !== 200) {
            $msg = $json['error']['message'] ?? ("Código HTTP " . $httpCode);
            throw new Exception("Erro retornado pelo Gemini: " . $msg);
        }

        $parts = $json['candidates'][0]['content']['parts'] ?? [];
        $text = '';
        foreach ($parts as $part) {
            if (empty($part['thought']) && isset($part['text'])) {
                $text .= $part['text'];
            }
        }
        if ($text === '' && isset($parts[0]['text'])) {
            $text = $parts[0]['text'];
        }
        $tokens = ($json['usageMetadata']['totalTokenCount'] ?? 0);

        return [
            'success' => true,
            'content' => trim($text),
            'tokens' => $tokens,
            'error' => null
        ];
    }

    /**
     * Gera fotografia comercial hiper-realista (pessoas, ambientes, produtos) usando Gemini Image / Imagen / DALL-E
     * Retorna ['success' => true, 'binary' => string, 'mime_type' => 'image/png', 'provider_model' => string]
     */
    public function generateImage(string $prompt, array $options = []): array {
        $startTime = microtime(true);
        $cleanPrompt = "Generate a pure clean photograph ONLY (zero typography or signage anywhere): " . trim($prompt) . ". Photorealistic commercial editorial photography, shot on Sony A7R V 85mm f/1.8 lens, natural cinematic lighting, clean architectural background with zero wall text, zero words, zero letters, zero signs, zero watermarks, zero logos.";

        // 1. Tentar modelos nativos de imagem do Google Gemini (usando a mesma geminiKey já configurada!)
        if (!empty($this->geminiKey)) {
            $geminiImageModels = [
                'gemini-2.5-flash-image',
                'gemini-2.0-flash-exp-image-generation'
            ];

            foreach ($geminiImageModels as $imgModel) {
                try {
                    $url = "https://generativelanguage.googleapis.com/v1beta/models/{$imgModel}:generateContent?key=" . $this->geminiKey;
                    $body = [
                        'contents' => [
                            ['parts' => [['text' => $cleanPrompt]]]
                        ],
                        'generationConfig' => [
                            'responseModalities' => ['TEXT', 'IMAGE']
                        ]
                    ];

                    $ch = curl_init($url);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_POST, true);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
                    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                    $raw = curl_exec($ch);
                    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);

                    if ($code === 200 && $raw) {
                        $json = json_decode($raw, true);
                        $parts = $json['candidates'][0]['content']['parts'] ?? [];
                        foreach ($parts as $p) {
                            $inline = $p['inlineData'] ?? ($p['inline_data'] ?? null);
                            if (!empty($inline['data'])) {
                                $bin = base64_decode($inline['data']);
                                if ($bin && strlen($bin) > 1000) {
                                    $this->logExecution('social_image_gen', [
                                        'success' => true,
                                        'tokens' => $json['usageMetadata']['totalTokenCount'] ?? 1290,
                                        'execution_time_ms' => round((microtime(true) - $startTime) * 1000)
                                    ]);
                                    return [
                                        'success'        => true,
                                        'binary'         => $bin,
                                        'mime_type'      => $inline['mimeType'] ?? ($inline['mime_type'] ?? 'image/png'),
                                        'provider_model' => $imgModel
                                    ];
                                }
                            }
                        }
                    }
                } catch (Throwable $eG) {}
            }

            // 1b. Tentar endpoint Imagen 3 / Imagen 4 (:predict) na mesma chave Gemini
            foreach (['imagen-3.0-generate-002', 'imagen-4.0-fast-generate-001'] as $imagenModel) {
                try {
                    $url = "https://generativelanguage.googleapis.com/v1beta/models/{$imagenModel}:predict?key=" . $this->geminiKey;
                    $body = [
                        'instances'  => [['prompt' => $cleanPrompt]],
                        'parameters' => [
                            'sampleCount' => 1,
                            'aspectRatio' => $options['aspect_ratio'] ?? '3:4'
                        ]
                    ];
                    $ch = curl_init($url);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_POST, true);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
                    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                    $raw = curl_exec($ch);
                    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);

                    if ($code === 200 && $raw) {
                        $json = json_decode($raw, true);
                        $b64 = $json['predictions'][0]['bytesBase64Encoded'] ?? '';
                        if ($b64 !== '') {
                            $bin = base64_decode($b64);
                            if ($bin && strlen($bin) > 1000) {
                                return [
                                    'success'        => true,
                                    'binary'         => $bin,
                                    'mime_type'      => $json['predictions'][0]['mimeType'] ?? 'image/png',
                                    'provider_model' => $imagenModel
                                ];
                            }
                        }
                    }
                } catch (Throwable $eIm) {}
            }
        }

        // 2. Fallback OpenAI DALL-E 3 caso configurada
        if (!empty($this->openaiKey)) {
            try {
                $ch = curl_init('https://api.openai.com/v1/images/generations');
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
                    'model'           => 'dall-e-3',
                    'prompt'          => $cleanPrompt,
                    'n'               => 1,
                    'size'            => '1024x1024',
                    'response_format' => 'b64_json'
                ]));
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $this->openaiKey
                ]);
                curl_setopt($ch, CURLOPT_TIMEOUT, 60);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                $raw = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($code === 200 && $raw) {
                    $json = json_decode($raw, true);
                    $b64 = $json['data'][0]['b64_json'] ?? '';
                    if ($b64 !== '') {
                        return [
                            'success'        => true,
                            'binary'         => base64_decode($b64),
                            'mime_type'      => 'image/png',
                            'provider_model' => 'dall-e-3'
                        ];
                    }
                }
            } catch (Throwable $eOa) {}
        }

        return [
            'success' => false,
            'error'   => 'Não foi possível gerar imagem via API de IA no momento.'
        ];
    }

    /**
     * Conexão nativa com a API da OpenAI
     */
    private function callOpenAI(string $systemPrompt, string $userPrompt, string $model, float $temperature): array {
        if (empty($this->openaiKey)) {
            throw new Exception("Chave da API da OpenAI não está configurada no painel.");
        }

        $url = "https://api.openai.com/v1/chat/completions";

        $body = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt]
            ],
            'temperature' => (float)$temperature
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->openaiKey
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            throw new Exception("Falha de conexão com OpenAI: " . $curlError);
        }

        $json = json_decode($response, true);
        if ($httpCode !== 200) {
            $msg = $json['error']['message'] ?? ("Código HTTP " . $httpCode);
            throw new Exception("Erro retornado pela OpenAI: " . $msg);
        }

        $text = $json['choices'][0]['message']['content'] ?? '';
        $tokens = ($json['usage']['total_tokens'] ?? 0);

        return [
            'success' => true,
            'content' => trim($text),
            'tokens' => $tokens,
            'error' => null
        ];
    }

    /**
     * Registra auditoria de execução de IA
     */
    private function logExecution(string $agentSlug, array $result): void {
        try {
            $stmt = $this->pdo->prepare("
                INSERT INTO ai_execution_logs 
                (agent_slug, total_tokens, execution_time_ms, status, error_message)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $agentSlug,
                $result['tokens'] ?? 0,
                $result['execution_time_ms'] ?? 0,
                $result['success'] ? 'success' : 'error',
                $result['error'] ?? null
            ]);
        } catch (Throwable $e) {}
    }

    /**
     * Cria uma Ação Proativa no Feed do Copiloto
     */
    public function createAction(
        string $agentSlug,
        string $actionType,
        ?string $entityType,
        ?int $entityId,
        string $title,
        string $summary,
        $payload
    ): int {
        $payloadJson = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_UNICODE);

        // Checar se o agente está configurado para auto-dispatch (100% autônomo)
        $agent = $this->getAgent($agentSlug);
        $isAuto = $agent && !empty($agent['auto_dispatch']);

        $stmt = $this->pdo->prepare("
            INSERT INTO ai_agent_actions 
            (agent_slug, action_type, related_entity_type, related_entity_id, title, summary, payload_json, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $agentSlug,
            $actionType,
            $entityType,
            $entityId,
            $title,
            $summary,
            $payloadJson,
            $isAuto ? 'approved' : 'pending'
        ]);

        $actionId = (int)$this->pdo->lastInsertId();

        // Se for autônomo, já dispara a execução imediatamente
        if ($isAuto) {
            $this->executeAction($actionId, null);
        }

        return $actionId;
    }

    /**
     * Retorna ações registradas com filtros
     */
    public function getActions(string $status = 'all', int $limit = 50): array {
        $where = [];
        $params = [];

        if ($status !== 'all') {
            $where[] = "act.status = ?";
            $params[] = $status;
        }

        $whereClause = !empty($where) ? "WHERE " . implode(' AND ', $where) : "";

        $sql = "
            SELECT act.*, a.name as agent_name, a.provider, a.model
            FROM ai_agent_actions act
            LEFT JOIN ai_agents a ON act.agent_slug = a.slug
            $whereClause
            ORDER BY act.created_at DESC
            LIMIT ?
        ";

        $stmt = $this->pdo->prepare($sql);
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx, $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Aprova e executa uma ação do Copiloto (1-Click)
     */
    public function approveAction(int $actionId, ?int $userId = null): array {
        $stmt = $this->pdo->prepare("SELECT * FROM ai_agent_actions WHERE id = ?");
        $stmt->execute([$actionId]);
        $action = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$action) {
            throw new Exception("Ação não encontrada.");
        }

        if ($action['status'] === 'executed') {
            return ['success' => true, 'message' => 'Esta ação já foi executada.'];
        }

        return $this->executeAction($actionId, $userId);
    }

    /**
     * Rejeita/descarta uma ação
     */
    public function rejectAction(int $actionId, ?int $userId = null): bool {
        $stmt = $this->pdo->prepare("UPDATE ai_agent_actions SET status = 'rejected', approved_by = ? WHERE id = ?");
        return $stmt->execute([$userId, $actionId]);
    }

    /**
     * Executa concretamente a ação aprovada de acordo com o action_type
     */
    private function executeAction(int $actionId, ?int $userId = null): array {
        $stmt = $this->pdo->prepare("SELECT * FROM ai_agent_actions WHERE id = ?");
        $stmt->execute([$actionId]);
        $action = $stmt->fetch(PDO::FETCH_ASSOC);

        $payload = json_decode($action['payload_json'], true) ?: [];
        $dispatchResult = ['success' => true, 'message' => 'Ação processada com sucesso.'];

        try {
            switch ($action['action_type']) {
                case 'whatsapp_charge':
                case 'whatsapp_alert':
                case 'whatsapp_lead':
                    require_once __DIR__ . '/WhatsAppService.php';
                    $wa = WhatsAppService::getInstance($this->pdo);
                    $phone = $payload['phone'] ?? '';
                    $message = $payload['message'] ?? '';
                    if (!empty($phone) && !empty($message)) {
                        $wa->sendMessage($phone, $message);
                        $dispatchResult['message'] = "Mensagem WhatsApp enviada com sucesso para {$phone}.";
                    }
                    break;

                case 'create_kanban_tasks':
                    // Inserir tarefas no Kanban do projeto (status nativo: not_started)
                    $projectId = (int)($action['related_entity_id'] ?? $payload['project_id'] ?? 0);
                    $tasks = $payload['tasks'] ?? [];
                    if ($projectId > 0 && !empty($tasks)) {
                        $inserted = 0;
                        $stmtTask = $this->pdo->prepare("
                            INSERT INTO project_tasks (project_id, title, description, status, priority, estimated_hours, created_by, created_at)
                            VALUES (?, ?, ?, 'not_started', ?, ?, ?, NOW())
                        ");
                        foreach ($tasks as $t) {
                            $prio = in_array(($t['priority'] ?? ''), ['low', 'medium', 'high', 'urgent'], true) ? $t['priority'] : 'medium';
                            $stmtTask->execute([
                                $projectId,
                                $t['title'] ?? 'Nova Tarefa',
                                $t['description'] ?? '',
                                $prio,
                                (float)($t['estimated_hours'] ?? 1.0),
                                $userId ?: 1
                            ]);
                            $inserted++;
                        }
                        $dispatchResult['message'] = "{$inserted} tarefas criadas com sucesso no Kanban do projeto #{$projectId}.";
                    }
                    break;

                case 'save_project_copy':
                    // Salvar o copywriting gerado nas notas do projeto (schema real: type, title, content, created_by)
                    $projectId = (int)($action['related_entity_id'] ?? $payload['project_id'] ?? 0);
                    $copyContent = $payload['copywriting'] ?? '';
                    if ($projectId > 0 && !empty($copyContent)) {
                        $stmtNote = $this->pdo->prepare("
                            INSERT INTO project_notes (project_id, type, title, content, created_by, created_at)
                            VALUES (?, 'public', 'Copywriting & Estrutura Gerados por IA', ?, ?, NOW())
                        ");
                        $stmtNote->execute([$projectId, $copyContent, $userId ?: 1]);
                        $dispatchResult['message'] = "Copywriting vinculado com sucesso às notas do projeto #{$projectId}.";
                    }
                    break;

                default:
                    $dispatchResult['message'] = "Ação marcada como executada.";
                    break;
            }

            // Atualizar status para executed
            $stmtUp = $this->pdo->prepare("
                UPDATE ai_agent_actions 
                SET status = 'executed', approved_by = ?, executed_at = NOW()
                WHERE id = ?
            ");
            $stmtUp->execute([$userId, $actionId]);

        } catch (Throwable $e) {
            $dispatchResult = ['success' => false, 'message' => "Erro ao despachar ação: " . $e->getMessage()];
        }

        return $dispatchResult;
    }
}
