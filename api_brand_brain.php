<?php
/**
 * api_brand_brain.php (V3 Conversational Project-Centric)
 * API do Briefing Conversacional Fluido e Dossiê Estratégico IA por Projeto (project_id)
 */

header('Content-Type: application/json; charset=utf-8');
session_start();

$allowedRoles = ['admin', 'manager', 'support', 'atendimento', 'vendedor', 'designer', 'developer'];
if (!isset($_SESSION['user_id']) || !in_array(($_SESSION['role'] ?? ''), $allowedRoles, true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Acesso restrito à equipe interna.', 'error' => 'Acesso restrito.']);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/classes/Agency360Schema.php';
require_once __DIR__ . '/classes/AIOnboardingService.php';

$pdo = Database::getInstance()->getConnection();
Agency360Schema::ensure($pdo);

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$userId = (int)($_SESSION['user_id'] ?? 1);
$service = new AIOnboardingService($pdo);

try {
    switch ($action) {
        case 'get_project':
            $projectId = (int)($_GET['project_id'] ?? 0);
            if ($projectId <= 0) throw new Exception('project_id obrigatório.');
            $pkg = $service->getProjectBrainPackage($projectId);
            echo json_encode(array_merge(['success' => true], $pkg));
            break;

        case 'get_goals_catalog':
            echo json_encode([
                'success' => true,
                'goals'   => array_values(AIOnboardingService::getBriefingGoalsCatalog())
            ]);
            break;

        case 'create_conversational_briefing':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $projectId = (int)($input['project_id'] ?? 0);
            if ($projectId <= 0) throw new Exception('project_id obrigatório.');

            $res = $service->triggerProjectOnboarding($projectId, [
                'interview_goal'     => $input['interview_goal'] ?? null,
                'title'              => $input['title'] ?? null,
                'agent_instructions' => $input['agent_instructions'] ?? null,
                'send_whatsapp'      => !empty($input['send_whatsapp']),
                'send_email'         => !empty($input['send_email']),
                'user_id'            => $userId
            ]);
            echo json_encode(array_merge(['success' => true], $res));
            break;

        case 'update_briefing_instructions':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $briefingId = (int)($input['briefing_id'] ?? 0);
            if ($briefingId <= 0) throw new Exception('briefing_id inválido.');

            $stB = $pdo->prepare("SELECT * FROM briefings WHERE id = ? LIMIT 1");
            $stB->execute([$briefingId]);
            $rowB = $stB->fetch(PDO::FETCH_ASSOC);
            if (!$rowB) throw new Exception('Briefing não encontrado.');

            $catalog = AIOnboardingService::getBriefingGoalsCatalog();
            $goalKey = strtoupper(trim((string)($input['interview_goal'] ?? ($rowB['interview_goal'] ?? 'WEBSITE'))));
            if (!isset($catalog[$goalKey])) $goalKey = 'WEBSITE';
            $goalInfo = $catalog[$goalKey];

            $snap = !empty($rowB['template_snapshot']) ? (json_decode($rowB['template_snapshot'], true) ?: []) : [];
            $title = trim((string)($input['title'] ?? ''));
            $snap['mode'] = 'conversational_ai';
            $snap['interview_goal'] = $goalKey;
            $snap['goal_label'] = $goalInfo['title'];
            $snap['pillars'] = $goalInfo['pillars'];
            $snap['template_name'] = $title !== '' ? $title : ('Briefing Inteligente — ' . $goalInfo['title']);
            $instructions = trim((string)($input['agent_instructions'] ?? ''));
            $snap['agent_instructions'] = $instructions;

            $pdo->prepare("
                UPDATE briefings
                SET interview_goal = ?, agent_instructions = ?, template_snapshot = ?
                WHERE id = ?
            ")->execute([
                $goalKey,
                $instructions !== '' ? $instructions : null,
                json_encode($snap, JSON_UNESCAPED_UNICODE),
                $briefingId
            ]);

            echo json_encode(['success' => true, 'message' => 'Configurações da entrevista atualizadas!']);
            break;

        case 'send_briefing_link':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $briefingId = (int)($input['briefing_id'] ?? 0);
            if ($briefingId <= 0) throw new Exception('briefing_id inválido.');

            $res = $service->sendExistingBriefingLink($briefingId, [
                'send_whatsapp'  => !empty($input['send_whatsapp']),
                'send_email'     => !empty($input['send_email']),
                'phone'          => $input['phone'] ?? null,
                'email'          => $input['email'] ?? null,
                'custom_message' => $input['custom_message'] ?? null
            ]);
            echo json_encode(array_merge(['success' => true], $res));
            break;

        case 'synthesize_project':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $projectId = (int)($input['project_id'] ?? 0);
            $briefingId = !empty($input['briefing_id']) ? (int)$input['briefing_id'] : null;
            if ($projectId <= 0) throw new Exception('project_id inválido.');

            $pkg = $service->synthesizeProjectBrain($projectId, $briefingId);
            echo json_encode(array_merge([
                'success' => true,
                'message' => 'Dossiê Estratégico do Projeto gerado com sucesso pela IA!'
            ], $pkg));
            break;

        case 'save_project':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $projectId = (int)($input['project_id'] ?? 0);
            if ($projectId <= 0) throw new Exception('project_id inválido.');

            $pkg = $service->saveProjectBrainManual($projectId, $input);
            echo json_encode(array_merge([
                'success' => true,
                'message' => 'Dossiê do Projeto salvo com sucesso!'
            ], $pkg));
            break;

        case 'upload_project_logo':
            $projectId = (int)($_POST['project_id'] ?? $_GET['project_id'] ?? 0);
            if ($projectId <= 0) throw new Exception('project_id inválido.');
            if (empty($_FILES['logo'])) throw new Exception('Nenhum arquivo enviado.');
            $res = $service->uploadProjectLogo($projectId, $_FILES['logo']);
            echo json_encode($res);
            break;

        case 'preview_architect_plan':
            require_once __DIR__ . '/classes/AIProjectService.php';
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $briefingId = (int)($input['briefing_id'] ?? $_GET['briefing_id'] ?? 0);
            if ($briefingId <= 0) throw new Exception('briefing_id inválido.');
            $arch = new AIProjectService($pdo);
            $proposal = $arch->generateProposal($briefingId);
            echo json_encode($proposal);
            break;

        case 'apply_architect_plan':
            require_once __DIR__ . '/classes/AIProjectService.php';
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $projectId = (int)($input['project_id'] ?? 0);
            $briefingId = !empty($input['briefing_id']) ? (int)$input['briefing_id'] : null;
            if ($projectId <= 0) throw new Exception('project_id inválido.');
            $arch = new AIProjectService($pdo);
            $res = $arch->applyApprovedProposal($projectId, $input, $userId, $briefingId);
            echo json_encode($res);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => "Ação inválida: {$action}", 'error' => "Ação inválida: {$action}"]);
            break;
    }
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage(), 'error' => $e->getMessage()]);
}
