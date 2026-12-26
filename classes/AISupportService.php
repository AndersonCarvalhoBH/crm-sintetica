<?php
/**
 * AISupportService - Triagem de Suporte N1 & Upsell da 3 Pixel Design
 */

require_once __DIR__ . '/AgentEngine.php';

class AISupportService {
    private $pdo;
    private $engine;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?: Database::getInstance()->getConnection();
        $this->engine = AgentEngine::getInstance($this->pdo);
    }

    /**
     * Analisa um chamado de suporte e elabora minuta de resposta técnica + detecção de fora de escopo
     */
    public function triageTicket(int $ticketId): array {
        $stmt = $this->pdo->prepare("
            SELECT t.*, c.name as client_name, p.name as project_name
            FROM support_tickets t
            LEFT JOIN clients c ON t.client_id = c.id
            LEFT JOIN projects p ON t.project_id = p.id
            WHERE t.id = ?
        ");
        $stmt->execute([$ticketId]);
        $ticket = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$ticket) {
            throw new Exception("Chamado #{$ticketId} não encontrado.");
        }

        $agent = $this->engine->getAgent('support_triage');
        $systemPrompt = $agent['system_prompt'] ?? 'Você é o Agente de Suporte Técnico N1 da 3 Pixel Design.';

        $userPrompt = "
Analise o seguinte CHAMADO DE SUPORTE aberto pelo cliente:

DADOS DO CHAMADO:
- Cliente: {$ticket['client_name']}
- Projeto/Site: {$ticket['project_name']}
- Assunto: {$ticket['subject']}
- Mensagem do Cliente: {$ticket['message']}

SUA MISSÃO:
1. Avaliar a categoria (Dúvida Operacional, Erro de E-mail/DNS, Solicitação de Ajuste Visual, Nova Funcionalidade).
2. Redigir uma MINUTA DE RESPOSTA TÉCNICA pronta, cordial, didática e resolutiva para a equipe enviar ao cliente.
3. DETECÇÃO DE ESCOPO: Avaliar se o pedido é manutenção rotineira (coberta no plano) OU se é uma nova funcionalidade (ex: criação de nova página complexa, integração externa, e-commerce) que exige cobrança avulsa. Se for extra, estime o valor sugerido.

RETORNE SUA RESPOSTA EM FORMATO JSON VÁLIDO:
{
  \"category\": \"Nome da Categoria\",
  \"is_out_of_scope\": false,
  \"upsell_suggestion\": \"Se for fora de escopo, explique e sugira valor (ex: R$ 350,00). Se não for, deixe vazio.\",
  \"draft_reply\": \"Texto completo e amigável da resposta ao cliente assinando como Suporte 3 Pixel Design\"
}
";

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, [
            'provider' => $agent['provider'] ?? 'gemini',
            'model' => $agent['model'] ?? 'gemini-1.5-flash',
            'temperature' => 0.6,
            'agent_slug' => 'support_triage'
        ]);

        if (!$llmRes['success']) {
            throw new Exception("Falha na triagem do chamado: " . $llmRes['error']);
        }

        $cleanJson = $this->extractJson($llmRes['content']);
        $parsed = json_decode($cleanJson, true);

        if (!$parsed) {
            $parsed = [
                'category' => 'Suporte Geral',
                'is_out_of_scope' => false,
                'upsell_suggestion' => '',
                'draft_reply' => $llmRes['content']
            ];
        }

        // Criar Ação Pendente no Copiloto
        $summary = "Categoria: {$parsed['category']}";
        if (!empty($parsed['is_out_of_scope'])) {
            $summary .= " | ⚠️ FORA DE ESCOPO: " . ($parsed['upsell_suggestion'] ?? 'Cobrança avulsa recomendada');
        }

        $actionId = $this->engine->createAction(
            'support_triage',
            'ticket_reply',
            'ticket',
            $ticketId,
            "Minuta de Suporte: #{$ticketId} - {$ticket['subject']}",
            $summary,
            [
                'ticket_id' => $ticketId,
                'category' => $parsed['category'],
                'is_out_of_scope' => $parsed['is_out_of_scope'],
                'upsell_suggestion' => $parsed['upsell_suggestion'] ?? '',
                'draft_reply' => $parsed['draft_reply']
            ]
        );

        return [
            'success' => true,
            'action_id' => $actionId,
            'category' => $parsed['category'],
            'is_out_of_scope' => $parsed['is_out_of_scope'],
            'draft_reply' => $parsed['draft_reply']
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

