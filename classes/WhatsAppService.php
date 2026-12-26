<?php
/**
 * WhatsAppService - Integração Omnichannel de WhatsApp da 3 Pixel Design
 * Compatível com Evolution API, Z-API ou Gateways Webhook REST.
 */

require_once __DIR__ . '/../config/database.php';

class WhatsAppService {
    private static $instance = null;
    private $pdo;
    private $config = null;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?: Database::getInstance()->getConnection();
        $this->loadConfig();
    }

    public static function getInstance(?PDO $pdo = null): self {
        if (self::$instance === null) {
            self::$instance = new self($pdo);
        }
        return self::$instance;
    }

    /**
     * Carrega a configuração ativa da tabela ai_whatsapp_config
     */
    public function loadConfig(): ?array {
        try {
            $stmt = $this->pdo->query("SELECT * FROM ai_whatsapp_config ORDER BY id DESC LIMIT 1");
            $this->config = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            return $this->config;
        } catch (Throwable $e) {
            $this->config = null;
            return null;
        }
    }

    /**
     * Salva ou atualiza as configurações do gateway WhatsApp
     */
    public function saveConfig(array $data): bool {
        $provider = $data['gateway_provider'] ?? 'evolution';
        $url = rtrim($data['api_url'] ?? '', '/');
        $token = $data['api_token'] ?? '';
        $instance = $data['instance_name'] ?? '';
        $isActive = isset($data['is_active']) ? (int)$data['is_active'] : 1;
        $adminPhone = $this->sanitizePhone($data['admin_phone_alerts'] ?? '');

        if ($this->config && isset($this->config['id'])) {
            $stmt = $this->pdo->prepare("
                UPDATE ai_whatsapp_config 
                SET gateway_provider = ?, api_url = ?, api_token = ?, instance_name = ?, is_active = ?, admin_phone_alerts = ?
                WHERE id = ?
            ");
            $res = $stmt->execute([$provider, $url, $token, $instance, $isActive, $adminPhone, $this->config['id']]);
        } else {
            $stmt = $this->pdo->prepare("
                INSERT INTO ai_whatsapp_config 
                (gateway_provider, api_url, api_token, instance_name, is_active, admin_phone_alerts)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $res = $stmt->execute([$provider, $url, $token, $instance, $isActive, $adminPhone]);
        }

        $this->loadConfig();
        return $res;
    }

    /**
     * Higieniza e padroniza números de telefone para formato E.164 (ex: 5511999998888)
     */
    public function sanitizePhone(string $phone): string {
        $digits = preg_replace('/\D/', '', $phone);
        if (empty($digits)) return '';

        // Se tem 10 ou 11 dígitos, adiciona código do Brasil (55)
        if (strlen($digits) === 10 || strlen($digits) === 11) {
            $digits = '55' . $digits;
        }

        return $digits;
    }

    /**
     * Dispara mensagem de texto via WhatsApp
     */
    public function sendMessage(string $phone, string $message): array {
        if (!$this->config || empty($this->config['is_active'])) {
            throw new Exception("Gateway de WhatsApp não está ativo ou configurado.");
        }

        $cleanPhone = $this->sanitizePhone($phone);
        if (empty($cleanPhone)) {
            throw new Exception("Número de telefone inválido.");
        }

        $provider = $this->config['gateway_provider'] ?? 'evolution';
        $apiUrl = rtrim($this->config['api_url'] ?? '', '/');
        $token = $this->config['api_token'] ?? '';
        $instance = $this->config['instance_name'] ?? '';

        if (empty($apiUrl) || empty($token)) {
            throw new Exception("URL da API ou Token do WhatsApp não preenchidos.");
        }

        // Endpoint Evolution API v2: POST /message/sendText/{instance}
        if ($provider === 'evolution') {
            $endpoint = "{$apiUrl}/message/sendText/{$instance}";
            $payload = [
                'number' => $cleanPhone,
                'text' => $message,
                'options' => [
                    'delay' => 1200,
                    'presence' => 'composing'
                ]
            ];
            $headers = [
                'Content-Type: application/json',
                'apikey: ' . $token
            ];
        } 
        // Endpoint Z-API: POST /instances/{instance}/token/{token}/send-text
        elseif ($provider === 'zapi') {
            $endpoint = "{$apiUrl}/instances/{$instance}/token/{$token}/send-text";
            $payload = [
                'phone' => $cleanPhone,
                'message' => $message
            ];
            $headers = ['Content-Type: application/json'];
        } 
        // Gateway genérico
        else {
            $endpoint = "{$apiUrl}/send";
            $payload = [
                'number' => $cleanPhone,
                'message' => $message,
                'token' => $token,
                'instance' => $instance
            ];
            $headers = ['Content-Type: application/json'];
        }

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            throw new Exception("Falha de conexão com gateway WhatsApp: " . $curlError);
        }

        if ($httpCode >= 400) {
            throw new Exception("Erro ao enviar WhatsApp (HTTP {$httpCode}): " . $response);
        }

        return [
            'success' => true,
            'response' => json_decode($response, true) ?: $response
        ];
    }

    /**
     * Testa a conexão do WhatsApp disparando um "ping" ou mensagem de teste
     */
    public function testConnection(?string $targetPhone = null): array {
        $phone = $targetPhone ?: ($this->config['admin_phone_alerts'] ?? '');
        if (empty($phone)) {
            throw new Exception("Informe um número de telefone com DDD para testar o envio.");
        }

        $testMsg = "🚀 *3 Pixel CRM - Teste de Conexão WhatsApp*\n\nSeu motor de IA e comunicação está conectado com sucesso!\n\n_Data: " . date('d/m/Y H:i:s') . "_";
        return $this->sendMessage($phone, $testMsg);
    }
}

