<?php
/**
 * AISdrService - Agente SDR Comercial & Propostas da 3 Pixel Design
 */

require_once __DIR__ . '/AgentEngine.php';

class AISdrService {
    private $pdo;
    private $engine;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?: Database::getInstance()->getConnection();
        $this->engine = AgentEngine::getInstance($this->pdo);
    }

    /**
     * Analisa um lead e gera proposta comercial personalizada + mensagem de WhatsApp
     */
    public function analyzeLead(int $leadId): array {
        $stmt = $this->pdo->prepare("SELECT * FROM leads WHERE id = ?");
        $stmt->execute([$leadId]);
        $lead = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$lead) {
            throw new Exception("Lead #{$leadId} não encontrado.");
        }

        $agent = $this->engine->getAgent('sdr_leads');
        $systemPrompt = $agent['system_prompt'] ?? 'Você é o Agente SDR da 3 Pixel Design.';

        // Carregar planos disponíveis para a IA saber o que oferecer
        $stmtPlans = $this->pdo->query("SELECT name, monthly_value, description FROM plans WHERE active = 1 ORDER BY monthly_value ASC");
        $plans = $stmtPlans->fetchAll(PDO::FETCH_ASSOC);
        $plansText = "";
        foreach ($plans as $p) {
            $val = number_format($p['monthly_value'] ?? 0, 2, ',', '.');
            $plansText .= "- Plano {$p['name']}: R$ {$val}/mês. {$p['description']}\n";
        }

        $userPrompt = "
Analise as informações do seguinte LEAD comercial e elabore:
1. Um breve Raio-X com diagnóstico e oportunidades de melhoria digital.
2. Recomendação do melhor plano da 3 Pixel Design para este cliente.
3. Roteiro de Proposta Comercial resumida e atraente.
4. Mensagem amigável de abordagem via WhatsApp pronta para envio.

DADOS DO LEAD:
- Nome: {$lead['name']}
- Empresa: " . ($lead['company'] ?? 'Não informada') . "
- E-mail: " . ($lead['email'] ?? 'Não informado') . "
- Telefone: " . ($lead['phone'] ?? 'Não informado') . "
- Observações/Necessidades: " . ($lead['notes'] ?? $lead['message'] ?? 'Interesse em criação de site') . "

PLANOS DISPONÍVEIS DA 3 PIXEL:
{$plansText}

RETORNE SUA RESPOSTA EM FORMATO JSON VÁLIDO com a seguinte estrutura:
{
  \"diagnostic\": \"resumo da análise do lead e oportunidades\",
  \"recommended_plan\": \"Nome do Plano Recomendado\",
  \"proposal_summary\": \"Texto da proposta com escopo e benefícios\",
  \"whatsapp_message\": \"Texto completo e formatado para WhatsApp (com emojis e negrito)\"
}
";

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, [
            'provider' => $agent['provider'] ?? 'gemini',
            'model' => $agent['model'] ?? 'gemini-1.5-flash',
            'temperature' => 0.7,
            'agent_slug' => 'sdr_leads'
        ]);

        if (!$llmRes['success']) {
            throw new Exception("Falha na geração de proposta com IA: " . $llmRes['error']);
        }

        // Parse do JSON da IA
        $cleanJson = $this->extractJson($llmRes['content']);
        $parsed = json_decode($cleanJson, true);

        if (!$parsed) {
            $parsed = [
                'diagnostic' => 'Diagnóstico gerado em texto livre.',
                'recommended_plan' => 'Plano sob medida',
                'proposal_summary' => $llmRes['content'],
                'whatsapp_message' => "Olá {$lead['name']}, tudo bem? Aqui é da 3 Pixel Design! Analisamos o seu projeto..."
            ];
        }

        // Criar ação pendente no Copiloto para o gestor aprovar o disparo do WhatsApp
        $actionId = $this->engine->createAction(
            'sdr_leads',
            'whatsapp_lead',
            'lead',
            $leadId,
            "Proposta Comercial & Abordagem: {$lead['name']}",
            "Recomendação: {$parsed['recommended_plan']} | {$parsed['diagnostic']}",
            [
                'lead_id' => $leadId,
                'phone' => $lead['phone'] ?? '',
                'message' => $parsed['whatsapp_message'],
                'proposal_summary' => $parsed['proposal_summary'],
                'diagnostic' => $parsed['diagnostic']
            ]
        );

        return [
            'action_id' => $actionId,
            'diagnostic' => $parsed['diagnostic'],
            'recommended_plan' => $parsed['recommended_plan'],
            'proposal' => $parsed['proposal_summary'],
            'whatsapp_message' => $parsed['whatsapp_message']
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

