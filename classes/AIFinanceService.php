<?php
/**
 * AIFinanceService - Sentinela de Caixa & Cobrança Omnichannel da 3 Pixel Design
 * Gera comunicações empáticas e eficazes via WhatsApp para faturas a vencer, vencidas ou pré-suspensão.
 */

require_once __DIR__ . '/AgentEngine.php';

class AIFinanceService {
    private $pdo;
    private $engine;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?: Database::getInstance()->getConnection();
        $this->engine = AgentEngine::getInstance($this->pdo);
    }

    /**
     * Gera mensagem humanizada de cobrança para um cliente/fatura específica
     * @param string $stage 'd_minus_3', 'd_day', 'd_plus_3', 'pre_suspension'
     */
    public function generateChargeMessage(int $clientId, string $stage = 'd_minus_3', array $chargeInfo = []): array {
        $stmt = $this->pdo->prepare("SELECT * FROM clients WHERE id = ?");
        $stmt->execute([$clientId]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$client) {
            throw new Exception("Cliente #{$clientId} não encontrado.");
        }

        if (isset($client['billing_notify_whatsapp']) && (int)$client['billing_notify_whatsapp'] === 0) {
            throw new Exception("O cliente '{$client['name']}' está configurado para NÃO receber cobranças ou lembretes via WhatsApp.");
        }

        $phone = $client['mobile_phone'] ?: $client['phone'] ?: '';
        $clientName = explode(' ', trim($client['name']))[0]; // Primeiro nome
        $val = number_format($chargeInfo['amount'] ?? $client['current_subscription_value'] ?? 0, 2, ',', '.');
        $dueDate = !empty($chargeInfo['due_date']) ? date('d/m/Y', strtotime($chargeInfo['due_date'])) : date('d/m/Y');
        $paymentUrl = $chargeInfo['invoice_url'] ?? "https://painel.3pixeldesign.com.br/cobrancas.php";
        $pixCode = $chargeInfo['pix_code'] ?? 'PIX disponível no link da fatura';

        $agent = $this->engine->getAgent('finance_sentinel');
        $systemPrompt = $agent['system_prompt'] ?? 'Você é o Sentinela de Caixa da 3 Pixel Design.';

        $stageContext = [
            'd_minus_3' => "A fatura vencerá daqui a 3 dias (em {$dueDate}). Seja cortês, amigável e ofereça praticidade com a chave PIX.",
            'd_day' => "A fatura vence HOJE ({$dueDate}). Lembrete pontual, amigável e focado em manter o site do cliente sempre ativo.",
            'd_plus_3' => "A fatura venceu há 3 dias ({$dueDate}). Seja empático, pergunte se houve algum imprevisto com o banco e ofereça ajuda sem constranger.",
            'pre_suspension' => "ALERTA CRÍTICO: A hospedagem/site do cliente está na iminência de ser suspensa tecnicamente nas próximas 24h. Seja firme porém muito profissional, alertando sobre a suspensão iminente e facilitando o pagamento imediato via PIX para manter o site no ar."
        ][$stage] ?? "Lembrete de cobrança.";

        $userPrompt = "
Redija uma mensagem personalizada para o WhatsApp do cliente para a régua financeira:

DADOS DO CLIENTE:
- Primeiro Nome: {$clientName}
- Empresa: {$client['name']}
- Telefone: {$phone}
- Valor: R$ {$val}
- Data de Vencimento: {$dueDate}
- Link da Fatura: {$paymentUrl}
- Código PIX Copia-e-Cola: {$pixCode}

ESTÁGIO DA COBRANÇA:
{$stageContext}

REGRAS OBRIGATÓRIAS:
- Formate para o WhatsApp brasileiro (use emojis moderados, negritos *texto* e quebras de linha limpas).
- Não seja robótico. Fale em nome da equipe de relacionamento da 3 Pixel Design.
- Inclua o Link da Fatura e o PIX Copia-e-Cola de forma muito clara.

RETORNE APENAS A MENSAGEM FINAL PRONTA PARA ENVIO NO WHATSAPP, sem introduções ou explicações.
";

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, [
            'provider' => $agent['provider'] ?? 'gemini',
            'model' => $agent['model'] ?? 'gemini-1.5-flash',
            'temperature' => 0.6,
            'agent_slug' => 'finance_sentinel'
        ]);

        if (!$llmRes['success']) {
            throw new Exception("Falha ao gerar mensagem de cobrança: " . $llmRes['error']);
        }

        $messageText = trim($llmRes['content']);

        // Criar ação pendente no Copiloto
        $actionId = $this->engine->createAction(
            'finance_sentinel',
            'whatsapp_charge',
            'client',
            $clientId,
            "Cobrança WhatsApp ({$stage}): {$client['name']}",
            "Fatura de R$ {$val} (Vencimento: {$dueDate}) — Envio para {$phone}",
            [
                'client_id' => $clientId,
                'phone' => $phone,
                'stage' => $stage,
                'amount' => $val,
                'due_date' => $dueDate,
                'message' => $messageText
            ]
        );

        return [
            'success' => true,
            'action_id' => $actionId,
            'phone' => $phone,
            'message' => $messageText
        ];
    }
}

