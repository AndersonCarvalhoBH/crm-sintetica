<?php
/**
 * api_web_factory.php — API da Fábrica de Prévias Web & Revisões IA (Módulo 3)
 */

header('Content-Type: application/json; charset=utf-8');
session_start();

$allowedRoles = ['admin', 'manager', 'support', 'atendimento', 'vendedor', 'designer', 'developer'];
if (!isset($_SESSION['user_id']) || !in_array(($_SESSION['role'] ?? ''), $allowedRoles, true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Acesso restrito à equipe interna.']);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Agency360Schema.php';
require_once __DIR__ . '/classes/AIWebFactoryService.php';

$pdo = Database::getInstance()->getConnection();
Agency360Schema::ensure($pdo);

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$service = new AIWebFactoryService($pdo);

try {
    switch ($action) {
        case 'list':
            $projectId = (int)($_GET['project_id'] ?? 0);
            if ($projectId <= 0) throw new Exception('project_id obrigatório.');
            $items = $service->listProjectDeliverables($projectId);
            echo json_encode(['success' => true, 'deliverables' => $items]);
            break;

        case 'generate':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $projectId = (int)($input['project_id'] ?? 0);
            if ($projectId <= 0) throw new Exception('project_id obrigatório.');

            $res = $service->generateSitePreview($projectId, [
                'mode'                => $input['mode'] ?? null,
                'visual_style'        => $input['visual_style'] ?? 'auto',
                'title'               => $input['title'] ?? '',
                'custom_instructions' => $input['custom_instructions'] ?? ''
            ]);
            echo json_encode($res);
            break;

        case 'revise':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $deliverableId = (int)($input['deliverable_id'] ?? 0);
            $feedbackText = trim((string)($input['feedback_text'] ?? ''));
            if ($deliverableId <= 0) throw new Exception('deliverable_id obrigatório.');

            $res = $service->reviseSitePreview($deliverableId, $feedbackText, [
                'target_page'       => $input['target_page'] ?? 'all',
                'requested_by_name' => $_SESSION['user_name'] ?? 'Admin 3 Pixel'
            ]);
            echo json_encode($res);
            break;

        case 'send_to_client':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $deliverableId = (int)($input['deliverable_id'] ?? 0);
            if ($deliverableId <= 0) throw new Exception('deliverable_id obrigatório.');

            $res = $service->sendPreviewToClient($deliverableId, [
                'send_whatsapp' => !empty($input['send_whatsapp']),
                'send_email'    => !empty($input['send_email']),
                'phone'         => $input['phone'] ?? null,
                'email'         => $input['email'] ?? null
            ]);
            echo json_encode($res);
            break;

        case 'delete':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $deliverableId = (int)($input['deliverable_id'] ?? 0);
            if ($deliverableId <= 0) throw new Exception('deliverable_id obrigatório.');
            $pdo->prepare("DELETE FROM ai_deliverable_revisions WHERE deliverable_id = ?")->execute([$deliverableId]);
            $pdo->prepare("DELETE FROM ai_deliverables WHERE id = ?")->execute([$deliverableId]);
            echo json_encode(['success' => true, 'message' => 'Prévia removida com sucesso.']);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => "Ação inválida: {$action}"]);
            break;
    }
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}

