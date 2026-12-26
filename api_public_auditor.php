<?php
/**
 * api_public_auditor.php - Endpoint Público Protegido da Landing Page Captadora (/analisar-site)
 * Recebe URL + Nome + WhatsApp + E-mail, bloqueia robôs/abusos, cria o Lead no CRM,
 * executa (ou recupera cache 24h) o Raio-X Visual e devolve o link /raio-x/{slug}.
 */

header('Content-Type: application/json; charset=utf-8');
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Método não permitido.']);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Agency360Schema.php';
require_once __DIR__ . '/classes/AISiteAuditorService.php';

try {
    $input = $_POST;
    if (empty($input)) {
        $raw = file_get_contents('php://input');
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $input = $decoded;
        }
    }

    // 1. Proteção Honeypot Anti-Bot (campo oculto website_confirm deve vir vazio)
    if (!empty($input['website_confirm'])) {
        echo json_encode(['success' => false, 'error' => 'Solicitação bloqueada pelo filtro anti-spam.']);
        exit;
    }

    $pdo = Database::getInstance()->getConnection();
    Agency360Schema::ensure($pdo);

    $clientIp = $_SERVER['HTTP_CF_CONNECTING_IP']
             ?? ($_SERVER['HTTP_X_FORWARDED_FOR'] ? trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]) : '')
             ?: ($_SERVER['REMOTE_ADDR'] ?? '');

    $isAdminSession = !empty($_SESSION['user_id']) && (($_SESSION['role'] ?? '') === 'admin');

    $service = new AISiteAuditorService($pdo);
    $audit = $service->runPublicLeadMagnetAudit($input, $clientIp, $isAdminSession);

    echo json_encode([
        'success'      => true,
        'redirect_url' => $audit['public_url'],
        'score'        => $audit['overall_score'],
        'grade'        => $audit['grade']['letter'] ?? 'B'
    ]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => $e->getMessage()
    ]);
}

