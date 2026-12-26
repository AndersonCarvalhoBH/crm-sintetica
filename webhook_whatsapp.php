<?php
/**
 * webhook_whatsapp.php - Endpoint Webhook do WhatsApp da 3 Pixel Design
 * Recebe mensagens de entrada via Evolution API, Z-API ou Gateways Webhook,
 * identifica clientes, responde com IA humanizada e transfere para humanos.
 */

header('Content-Type: application/json; charset=utf-8');

// Resposta rápida para GET (Health Check / Teste de URL)
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode([
        'status' => 'online',
        'service' => '3 Pixel WhatsApp Concierge Webhook',
        'timestamp' => date('Y-m-d H:i:s')
    ]);
    exit;
}

$rawInput = file_get_contents('php://input');
if (empty($rawInput)) {
    echo json_encode(['success' => false, 'error' => 'Payload vazio']);
    exit;
}

$payload = json_decode($rawInput, true);
if (!$payload) {
    echo json_encode(['success' => false, 'error' => 'JSON inválido']);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/WhatsAppConciergeService.php';

try {
    $phone = null;
    $message = null;
    $fromMe = false;

    // =========================================================================
    // 1. Parser para Evolution API (v1 e v2)
    // =========================================================================
    if (isset($payload['data']['key']['remoteJid'])) {
        $remoteJid = $payload['data']['key']['remoteJid'];
        $fromMe = !empty($payload['data']['key']['fromMe']);

        // Ignorar mensagens de grupos (@g.us) ou mensagens enviadas pelo próprio robô
        if (strpos($remoteJid, '@g.us') !== false || $fromMe) {
            echo json_encode(['ignored' => true, 'reason' => 'Grupo ou mensagem enviada pelo próprio número']);
            exit;
        }

        $phone = explode('@', $remoteJid)[0];
        $msgObj = $payload['data']['message'] ?? [];
        $message = $msgObj['conversation'] 
                ?? $msgObj['extendedTextMessage']['text'] 
                ?? $msgObj['buttonsResponseMessage']['selectedDisplayText']
                ?? '';
    }
    // =========================================================================
    // 2. Parser para Z-API
    // =========================================================================
    elseif (isset($payload['phone']) && isset($payload['text'])) {
        $fromMe = !empty($payload['fromMe']);
        if ($fromMe || !empty($payload['isGroup'])) {
            echo json_encode(['ignored' => true, 'reason' => 'Grupo ou mensagem enviada por mim']);
            exit;
        }

        $phone = $payload['phone'];
        $message = $payload['text']['message'] ?? '';
    }
    // =========================================================================
    // 3. Parser Genérico / Custom
    // =========================================================================
    elseif (isset($payload['phone']) && isset($payload['message'])) {
        $phone = $payload['phone'];
        $message = $payload['message'];
    }

    if (empty($phone) || empty(trim($message))) {
        echo json_encode(['ignored' => true, 'reason' => 'Sem texto ou telefone extraído']);
        exit;
    }

    // Processar através do Concierge
    $concierge = WhatsAppConciergeService::getInstance();
    $result = $concierge->handleIncomingMessage($phone, $message);

    echo json_encode($result);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

