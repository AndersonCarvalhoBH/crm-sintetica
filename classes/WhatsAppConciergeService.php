<?php
/**
 * WhatsAppConciergeService - Atendente Virtual Humano da 3 Pixel Design
 * Atende clientes pelo nome, consulta projetos, faturas e tickets em tempo real,
 * e transfere para o responsável humano imediatamente quando solicitado.
 */

require_once __DIR__ . '/AgentEngine.php';
require_once __DIR__ . '/WhatsAppService.php';

class WhatsAppConciergeService {
    private static $instance = null;
    private $pdo;
    private $engine;
    private $wa;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?: Database::getInstance()->getConnection();
        $this->engine = AgentEngine::getInstance($this->pdo);
        $this->wa = WhatsAppService::getInstance($this->pdo);
    }

    public static function getInstance(?PDO $pdo = null): self {
        if (self::$instance === null) {
            self::$instance = new self($pdo);
        }
        return self::$instance;
    }

    /**
     * Processa mensagem recebida via Webhook do WhatsApp
     */
    public function handleIncomingMessage(string $rawPhone, string $messageText): array {
        $cleanPhone = $this->wa->sanitizePhone($rawPhone);
        if (empty($cleanPhone) || empty(trim($messageText))) {
            return ['success' => false, 'error' => 'Telefone ou mensagem vazios'];
        }

        // 0. IDENTIFICAR SE É O GESTOR / DONO DA AGÊNCIA (Comandos Executivos do Copiloto)
        $waConfig = $this->wa->loadConfig();
        $adminPhone = $this->wa->sanitizePhone($waConfig['admin_phone_alerts'] ?? '');
        if (!empty($adminPhone) && substr($cleanPhone, -8) === substr($adminPhone, -8)) {
            require_once __DIR__ . '/AICopilotService.php';
            $copilot = AICopilotService::getInstance($this->pdo);
            $chat = $this->getOrCreateChat($cleanPhone, ['name' => 'Gestor 3 Pixel', 'type' => 'admin']);
            $this->logMessage($chat['id'], 'inbound', 'client', $messageText);

            $copilotRes = $copilot->processCommand($messageText, 'whatsapp', 1);
            $replyText = $copilotRes['whatsapp'] ?? 'Comando processado com sucesso.';

            $this->wa->sendMessage($cleanPhone, $replyText);
            $this->logMessage($chat['id'], 'outbound', 'ai', $replyText);

            return [
                'success' => true,
                'action' => 'admin_command_executed',
                'reply' => $replyText
            ];
        }

        // 1. Identificar se o contato já é cliente cadastrado ou lead
        $contact = $this->identifyContact($cleanPhone);
        $chat = $this->getOrCreateChat($cleanPhone, $contact);

        // 2. Se a conversa já estiver sob controle humano, registrar mensagem e não intervir
        if ($chat['status'] === 'human_takeover') {
            $this->logMessage($chat['id'], 'inbound', 'client', $messageText);
            return [
                'success' => true,
                'action' => 'human_in_control',
                'message' => 'Conversa em modo humano. IA silenciada.'
            ];
        }

        // 3. Registrar a mensagem de entrada do cliente
        $this->logMessage($chat['id'], 'inbound', 'client', $messageText);

        $contactName = $contact['name'] ?? 'Amigo(a)';
        $firstName = explode(' ', trim($contactName))[0];

        // 4. Verificar se o cliente pediu atendimento humano
        if ($this->isHumanRequested($messageText)) {
            // Pausar IA nesta conversa
            $stmtPause = $this->pdo->prepare("UPDATE ai_whatsapp_chats SET status = 'human_takeover', human_requested_at = NOW() WHERE id = ?");
            $stmtPause->execute([$chat['id']]);

            // Mensagem calorosa de transferência para o cliente
            $handoverText = "Com certeza, {$firstName}! Já avisei o Fernando e a nossa equipe aqui na 3 Pixel. Em instantes ele vai te responder diretamente por aqui. Enquanto isso, fique à vontade! 😊";
            
            $this->wa->sendMessage($cleanPhone, $handoverText);
            $this->logMessage($chat['id'], 'outbound', 'ai', $handoverText);

            // Notificar o gestor/dono no WhatsApp dele
            $waConfig = $this->wa->loadConfig();
            $adminPhone = $waConfig['admin_phone_alerts'] ?? '';
            if (!empty($adminPhone)) {
                $alertAdmin = "🔔 *Atenção: Transferência para Humano*\n\n"
                            . "O contato *{$contactName}* solicitou falar diretamente com você no WhatsApp.\n"
                            . "• *Telefone:* +{$cleanPhone}\n"
                            . "• *Mensagem:* \"{$messageText}\"\n\n"
                            . "_A IA foi pausada para esta conversa até você reativar no painel._";
                try {
                    $this->wa->sendMessage($adminPhone, $alertAdmin);
                } catch (Throwable $e) {}
            }

            return [
                'success' => true,
                'action' => 'transferred_to_human',
                'handover_message' => $handoverText
            ];
        }

        // 5. Coletar contexto completo do cliente no banco de dados
        $clientContext = "";
        if (!empty($contact['client_id'])) {
            $clientContext = $this->buildClientContext($contact['client_id'], $contact);
        } elseif (!empty($contact['lead_id'])) {
            $clientContext = "STATUS DO CONTATO: Lead em prospecção (interesse registrado). Trate com cortesia, entenda o objetivo do site e recomende os planos por assinatura da 3 Pixel.";
        } else {
            $clientContext = "STATUS DO CONTATO: Novo visitante (ainda não cadastrado). Seja acolhedor, pergunte o nome da empresa ou o tipo de site que procura e tire dúvidas sobre os planos de sites da 3 Pixel.";
        }

        // 6. Carregar histórico recente da conversa (últimas 6 mensagens)
        $historyText = $this->getChatHistory($chat['id'], 6);

        // 7. Chamar o Agente Concierge com tom de voz humanizado
        $agent = $this->engine->getAgent('whatsapp_concierge');
        $systemPrompt = $agent['system_prompt'] ?? 'Você é a atendente virtual da 3 Pixel Design.';

        $userPrompt = "
HISTÓRICO DA CONVERSA RECENTE:
{$historyText}

INFORMAÇÕES E CONTEXTO DO CONTATO:
- Nome do Contato: {$contactName}
- Telefone: {$cleanPhone}
{$clientContext}

ÚLTIMA MENSAGEM DO CLIENTE:
\"{$messageText}\"

SUA INSTRUÇÃO:
- Responda como uma pessoa real da equipe da 3 Pixel Design.
- Se for cliente antigo, chame pelo primeiro nome ({$firstName}) e pergunte com carinho qual é a demanda dele hoje (se é ajuste no site, dúvida financeira, novo projeto ou suporte).
- Seja breve, prestativo e simpático.
- Não envie listas gigantescas nem pareça um menu de robô telefônico.

RESPONDA APENAS COM O TEXTO EXATO DA MENSAGEM PARA O WHATSAPP:
";

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, [
            'provider' => $agent['provider'] ?? 'gemini',
            'model' => $agent['model'] ?? 'gemini-1.5-flash',
            'temperature' => 0.6,
            'agent_slug' => 'whatsapp_concierge'
        ]);

        if (!$llmRes['success']) {
            throw new Exception("Falha na geração de resposta IA: " . $llmRes['error']);
        }

        $replyMessage = trim($llmRes['content']);

        // 8. Enviar resposta via WhatsApp
        $this->wa->sendMessage($cleanPhone, $replyMessage);
        $this->logMessage($chat['id'], 'outbound', 'ai', $replyMessage);

        // Atualizar timestamp da conversa
        $stmtUpChat = $this->pdo->prepare("UPDATE ai_whatsapp_chats SET last_message_at = NOW() WHERE id = ?");
        $stmtUpChat->execute([$chat['id']]);

        return [
            'success' => true,
            'action' => 'ai_replied',
            'reply' => $replyMessage
        ];
    }

    /**
     * Identifica se o número pertence a um cliente cadastrado ou lead
     */
    private function identifyContact(string $cleanPhone): array {
        // Obter últimos 8 dígitos para matching resiliente
        $last8 = substr($cleanPhone, -8);

        // 1. Buscar na tabela clients
        $stmt = $this->pdo->prepare("
            SELECT id, name, email, phone, mobile_phone, status, current_subscription_value
            FROM clients
            WHERE REPLACE(REPLACE(REPLACE(REPLACE(mobile_phone, ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?
               OR REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?
            LIMIT 1
        ");
        $stmt->execute(["%{$last8}", "%{$last8}"]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($client) {
            return [
                'client_id' => (int)$client['id'],
                'name' => $client['name'],
                'email' => $client['email'],
                'type' => 'client',
                'status' => $client['status'],
                'subscription_value' => $client['current_subscription_value']
            ];
        }

        // 2. Buscar em client_users (sub-usuários do cliente)
        $stmtUser = $this->pdo->prepare("
            SELECT u.id, u.name, u.email, u.client_id, c.name as company_name
            FROM client_users u
            JOIN clients c ON u.client_id = c.id
            WHERE REPLACE(REPLACE(REPLACE(REPLACE(u.mobile_phone, ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?
               OR REPLACE(REPLACE(REPLACE(REPLACE(u.phone, ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?
            LIMIT 1
        ");
        $stmtUser->execute(["%{$last8}", "%{$last8}"]);
        $clientUser = $stmtUser->fetch(PDO::FETCH_ASSOC);

        if ($clientUser) {
            return [
                'client_id' => (int)$clientUser['client_id'],
                'name' => $clientUser['name'],
                'company' => $clientUser['company_name'],
                'type' => 'client_user'
            ];
        }

        // 3. Buscar na tabela leads
        $stmtLead = $this->pdo->prepare("
            SELECT id, name, company, email, status
            FROM leads
            WHERE REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?
            LIMIT 1
        ");
        $stmtLead->execute(["%{$last8}"]);
        $lead = $stmtLead->fetch(PDO::FETCH_ASSOC);

        if ($lead) {
            return [
                'lead_id' => (int)$lead['id'],
                'name' => $lead['name'],
                'company' => $lead['company'],
                'type' => 'lead'
            ];
        }

        return ['name' => 'Visitante', 'type' => 'unknown'];
    }

    /**
     * Monta o dossiê contextual de um cliente cadastrado
     */
    private function buildClientContext(int $clientId, array $contact): string {
        $context = "DADOS COMPLETOS DO CLIENTE NO SISTEMA (3 PIXEL):\n";
        $context .= "- Nome da Empresa/Cliente: {$contact['name']}\n";
        if (!empty($contact['subscription_value'])) {
            $context .= "- Mensalidade Ativa: R$ " . number_format($contact['subscription_value'], 2, ',', '.') . "\n";
        }

        // Projetos / Sites
        $stmtProj = $this->pdo->prepare("SELECT id, name, domain, status FROM projects WHERE client_id = ?");
        $stmtProj->execute([$clientId]);
        $projects = $stmtProj->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($projects)) {
            $context .= "- Sites/Projetos Cadastrados:\n";
            foreach ($projects as $p) {
                $dom = $p['domain'] ? " ({$p['domain']})" : "";
                $context .= "  • Projeto '{$p['name']}'{$dom} - Status: {$p['status']}\n";
            }
        }

        // Chamados / Tickets de Suporte Abertos
        $stmtTickets = $this->pdo->prepare("
            SELECT id, subject, status, created_at 
            FROM support_tickets 
            WHERE client_id = ? AND status != 'closed' 
            ORDER BY created_at DESC LIMIT 2
        ");
        $stmtTickets->execute([$clientId]);
        $tickets = $stmtTickets->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($tickets)) {
            $context .= "- Chamados de Suporte em Andamento:\n";
            foreach ($tickets as $t) {
                $context .= "  • Ticket #{$t['id']}: {$t['subject']} (Status: {$t['status']})\n";
            }
        }

        // Briefings Pendentes
        $stmtBrief = $this->pdo->prepare("SELECT id, status FROM briefings WHERE client_id = ? AND status != 'completed' LIMIT 1");
        $stmtBrief->execute([$clientId]);
        $briefing = $stmtBrief->fetch(PDO::FETCH_ASSOC);
        if ($briefing) {
            $context .= "- Pendência de Briefing: O cliente possui um formulário de briefing em aberto aguardando preenchimento.\n";
        }

        return $context;
    }

    /**
     * Detecta se o cliente pediu explicitamente para falar com um humano/dono
     */
    private function isHumanRequested(string $text): bool {
        $pattern = '/\b(falar com (um |uma )?(atendente|humano|pessoa|alguem|alguém|fernando|voce|você|responsavel|responsável|dono)|atendente humano|humano por favor|quero falar com você|quero falar com voce|passa pra alguem|passa para alguem|passa para alguém|me liga|falar com fernando|atendimento humano)\b/i';
        return (bool)preg_match($pattern, $text);
    }

    /**
     * Recupera ou cria registro da conversa
     */
    private function getOrCreateChat(string $cleanPhone, array $contact): array {
        $stmt = $this->pdo->prepare("SELECT * FROM ai_whatsapp_chats WHERE phone = ? LIMIT 1");
        $stmt->execute([$cleanPhone]);
        $chat = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$chat) {
            $stmtIns = $this->pdo->prepare("
                INSERT INTO ai_whatsapp_chats 
                (phone, client_id, lead_id, contact_name, status, last_message_at)
                VALUES (?, ?, ?, ?, 'ai_active', NOW())
            ");
            $stmtIns->execute([
                $cleanPhone,
                $contact['client_id'] ?? null,
                $contact['lead_id'] ?? null,
                $contact['name'] ?? null
            ]);
            $chatId = (int)$this->pdo->lastInsertId();
            return [
                'id' => $chatId,
                'phone' => $cleanPhone,
                'status' => 'ai_active',
                'contact_name' => $contact['name'] ?? null
            ];
        }

        // Se o contato antes era desconhecido e agora foi identificado, atualiza
        if (empty($chat['client_id']) && !empty($contact['client_id'])) {
            $stmtUp = $this->pdo->prepare("UPDATE ai_whatsapp_chats SET client_id = ?, contact_name = ? WHERE id = ?");
            $stmtUp->execute([$contact['client_id'], $contact['name'], $chat['id']]);
        }

        return $chat;
    }

    /**
     * Registra mensagem no histórico
     */
    private function logMessage(int $chatId, string $direction, string $senderType, string $message): void {
        try {
            $stmt = $this->pdo->prepare("
                INSERT INTO ai_whatsapp_messages (chat_id, direction, sender_type, message, created_at)
                VALUES (?, ?, ?, ?, NOW())
            ");
            $stmt->execute([$chatId, $direction, $senderType, $message]);
        } catch (Throwable $e) {}
    }

    /**
     * Carrega as últimas mensagens formatadas para contexto
     */
    private function getChatHistory(int $chatId, int $limit = 6): string {
        $stmt = $this->pdo->prepare("
            SELECT direction, sender_type, message, created_at
            FROM ai_whatsapp_messages
            WHERE chat_id = ?
            ORDER BY id DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, $chatId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $msgs = array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));

        if (empty($msgs)) return "Nenhuma conversa anterior registrada.";

        $out = "";
        foreach ($msgs as $m) {
            $label = $m['direction'] === 'inbound' ? 'Cliente' : 'Atendente (3 Pixel)';
            $out .= "{$label}: \"{$m['message']}\"\n";
        }
        return trim($out);
    }

    /**
     * Reativa a IA em um chat que estava em modo humano
     */
    public function resumeAi(int $chatId): bool {
        $stmt = $this->pdo->prepare("UPDATE ai_whatsapp_chats SET status = 'ai_active', human_requested_at = NULL WHERE id = ?");
        return $stmt->execute([$chatId]);
    }
}

