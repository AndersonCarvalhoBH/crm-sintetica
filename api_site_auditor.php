<?php
/**
 * api_site_auditor.php - Endpoint JSON do Módulo 1 (Motor Auditor de Sites & Oportunidades)
 */

header('Content-Type: application/json; charset=utf-8');
session_start();

if (!isset($_SESSION['user_id']) || (($_SESSION['role'] ?? '') !== 'admin')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Acesso restrito a administradores.']);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/classes/Agency360Schema.php';
require_once __DIR__ . '/classes/AISiteAuditorService.php';

$pdo = Database::getInstance()->getConnection();
Agency360Schema::ensure($pdo);

if (!userHasPermission('leads') && !userHasPermission('clientes') && !userHasPermission('configuracoes')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Sem permissão para acessar o Auditor de Sites.']);
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$userId = (int)($_SESSION['user_id'] ?? 1);
$service = new AISiteAuditorService($pdo);

try {
    switch ($action) {
        case 'list':
            $limit = (int)($_GET['limit'] ?? 50);
            $audits = $service->listAudits($limit);
            echo json_encode(['success' => true, 'audits' => $audits]);
            break;

        case 'get':
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) {
                throw new Exception('ID da auditoria inválido.');
            }
            $audit = $service->getAuditById($id);
            if (!$audit) {
                throw new Exception('Auditoria não encontrada.');
            }
            echo json_encode(['success' => true, 'audit' => $audit]);
            break;

        case 'run_audit':
            $input = $_POST;
            if (empty($input)) {
                $jsonBody = json_decode(file_get_contents('php://input'), true);
                if (is_array($jsonBody)) {
                    $input = $jsonBody;
                }
            }
            $audit = $service->runAudit($input, $userId);
            echo json_encode([
                'success' => true,
                'message' => 'Auditoria concluída com sucesso!',
                'audit'   => $audit
            ]);
            break;

        case 'send_whatsapp':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $auditId = (int)($input['audit_id'] ?? 0);
            $phone = trim((string)($input['phone'] ?? ''));
            $message = $input['message'] ?? null;

            $res = $service->sendViaWhatsApp($auditId, $phone, $message, $userId);
            echo json_encode($res);
            break;

        case 'send_email':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $auditId = (int)($input['audit_id'] ?? 0);
            $email = trim((string)($input['email'] ?? ''));
            $subject = $input['subject'] ?? null;
            $intro = $input['intro'] ?? null;

            $res = $service->sendViaEmail($auditId, $email, $subject, $intro, $userId);
            echo json_encode($res);
            break;

        case 'delete':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $id = (int)($input['id'] ?? 0);
            if ($id <= 0) {
                throw new Exception('ID inválido.');
            }
            $stmtDel = $pdo->prepare("DELETE FROM ai_site_audits WHERE id = ?");
            $stmtDel->execute([$id]);
            echo json_encode(['success' => true, 'message' => 'Auditoria removida com sucesso.']);
            break;

        case 'targets_suggestions':
            // Retorna lista rápida de Clientes (com domínio de projetos) e Leads para seleção rápida em 1 clique
            $clients = [];
            try {
                $stmtC = $pdo->query("
                    SELECT c.id, c.name, c.email, c.phone, c.mobile_phone,
                           (SELECT p.domain FROM projects p WHERE p.client_id = c.id AND p.domain IS NOT NULL AND p.domain != '' ORDER BY p.id DESC LIMIT 1) as domain
                    FROM clients c
                    ORDER BY c.name ASC
                    LIMIT 250
                ");
                $clients = $stmtC->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {}

            $leads = [];
            try {
                $stmtL = $pdo->query("
                    SELECT id, name, company_name, email, phone, mobile_phone, notes
                    FROM leads
                    WHERE status NOT IN ('lost')
                    ORDER BY id DESC
                    LIMIT 150
                ");
                $leads = $stmtL->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {}

            echo json_encode([
                'success' => true,
                'clients' => $clients,
                'leads'   => $leads
            ]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => "Ação inválida: {$action}"]);
            break;
    }
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

