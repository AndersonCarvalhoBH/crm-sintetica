<?php
/**
 * api_social_studio.php — API REST do Social Media Studio 360 (Módulo 4)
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
require_once __DIR__ . '/classes/AISocialService.php';

$pdo = Database::getInstance()->getConnection();
Agency360Schema::ensure($pdo);

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$userId = (int)($_SESSION['user_id'] ?? 1);
$service = new AISocialService($pdo);

try {
    switch ($action) {
        case 'list_projects':
            echo json_encode([
                'success'  => true,
                'projects' => $service->listEligibleProjects()
            ]);
            break;

        case 'get_workspace':
            $projectId = (int)($_GET['project_id'] ?? 0);
            $batchId = !empty($_GET['batch_id']) ? (int)$_GET['batch_id'] : null;
            if ($projectId <= 0) throw new Exception('Selecione um projeto.');
            $ws = $service->getProjectSocialWorkspace($projectId, $batchId);
            echo json_encode(array_merge(['success' => true], $ws));
            break;

        case 'generate_calendar':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $projectId = (int)($input['project_id'] ?? 0);
            if ($projectId <= 0) throw new Exception('Selecione um projeto.');

            $res = $service->generateMonthlyCalendar($projectId, [
                'reference_month' => $input['reference_month'] ?? date('Y-m'),
                'posts_qty'       => (int)($input['posts_qty'] ?? 8),
                'platform'        => $input['platform'] ?? 'instagram',
                'post_formats'    => is_array($input['post_formats'] ?? null) ? $input['post_formats'] : [],
                'visual_template' => $input['visual_template'] ?? 'modern_dark',
                'default_time'    => $input['default_time'] ?? '18:00',
                'campaign_focus'  => $input['campaign_focus'] ?? '',
                'user_id'         => $userId
            ]);
            echo json_encode($res);
            break;

        case 'update_post':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $postId = (int)($input['post_id'] ?? 0);
            if ($postId <= 0) throw new Exception('post_id inválido.');
            echo json_encode($service->updatePostManual($postId, $input));
            break;

        case 'save_post_note':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $postId = (int)($input['post_id'] ?? 0);
            if ($postId <= 0) throw new Exception('post_id inválido.');
            echo json_encode($service->savePostProductionNote($postId, (string)($input['production_notes'] ?? '')));
            break;

        case 'save_guidelines':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $projectId = (int)($input['project_id'] ?? 0);
            if ($projectId <= 0) throw new Exception('project_id inválido.');
            echo json_encode($service->saveProjectSocialGuidelines($projectId, (string)($input['social_guidelines'] ?? '')));
            break;

        case 'revise_post_ai':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $postId = (int)($input['post_id'] ?? 0);
            $instruction = trim((string)($input['instruction'] ?? ''));
            if ($postId <= 0 || $instruction === '') throw new Exception('Informe o ajuste desejado.');
            echo json_encode($service->revisePostWithAI($postId, $instruction));
            break;

        case 'save_rendered_pngs':
            $input = json_decode(file_get_contents('php://input'), true) ?: [];
            $postId = (int)($input['post_id'] ?? 0);
            $images = is_array($input['images'] ?? null) ? $input['images'] : [];
            if ($postId <= 0 || empty($images)) throw new Exception('Dados de imagem inválidos.');
            echo json_encode($service->saveRenderedSlidePngs($postId, $images));
            break;

        case 'generate_slide_photo':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $postId = (int)($input['post_id'] ?? 0);
            $slideIndex = (int)($input['slide_index'] ?? 0);
            $prompt = trim((string)($input['prompt'] ?? ''));
            if ($postId <= 0) throw new Exception('post_id inválido.');
            echo json_encode($service->generateSlideAiPhoto($postId, $slideIndex, $prompt));
            break;

        case 'upload_slide_photo':
            $postId = (int)($_POST['post_id'] ?? 0);
            $slideIndex = (int)($_POST['slide_index'] ?? 0);
            if ($postId <= 0 || empty($_FILES['photo'])) throw new Exception('Envie uma imagem válida.');
            echo json_encode($service->uploadSlideCustomPhoto($postId, $slideIndex, $_FILES['photo']));
            break;

        case 'change_slide_layout':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $postId = (int)($input['post_id'] ?? 0);
            $slideIndex = (int)($input['slide_index'] ?? 0);
            $layoutType = trim((string)($input['layout_type'] ?? 'hero_photo_cinema'));
            if ($postId <= 0) throw new Exception('post_id inválido.');
            echo json_encode($service->changeSlideLayout($postId, $slideIndex, $layoutType));
            break;

        case 'upload_post_video':
            $postId = (int)($_POST['post_id'] ?? 0);
            if ($postId <= 0 || empty($_FILES['video'])) throw new Exception('Envie um arquivo de vídeo válido.');
            echo json_encode($service->uploadPostVideo($postId, $_FILES['video']));
            break;

        case 'save_post_video_url':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $postId = (int)($input['post_id'] ?? 0);
            $videoUrl = trim((string)($input['video_url'] ?? ''));
            if ($postId <= 0) throw new Exception('post_id inválido.');
            echo json_encode($service->savePostVideoUrl($postId, $videoUrl));
            break;

        case 'send_batch_to_client':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $batchId = (int)($input['batch_id'] ?? 0);
            if ($batchId <= 0) throw new Exception('batch_id inválido.');
            echo json_encode($service->sendBatchToClient($batchId, [
                'send_whatsapp' => !empty($input['send_whatsapp']),
                'send_email'    => !empty($input['send_email'])
            ]));
            break;

        case 'save_account':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $projectId = (int)($input['project_id'] ?? 0);
            if ($projectId <= 0) throw new Exception('project_id inválido.');
            echo json_encode($service->saveSocialAccount($projectId, $input));
            break;

        case 'publish_now':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $postId = (int)($input['post_id'] ?? 0);
            if ($postId <= 0) throw new Exception('post_id inválido.');
            echo json_encode($service->publishPostNow($postId));
            break;

        case 'delete_post':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $postId = (int)($input['post_id'] ?? 0);
            if ($postId <= 0) throw new Exception('post_id inválido.');
            $pdo->prepare("DELETE FROM ai_social_posts WHERE id = ?")->execute([$postId]);
            echo json_encode(['success' => true]);
            break;

        case 'delete_batch':
            $input = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
            $batchId = (int)($input['batch_id'] ?? 0);
            if ($batchId <= 0) throw new Exception('batch_id inválido.');
            $stTok = $pdo->prepare("SELECT public_token FROM ai_social_batches WHERE id = ?");
            $stTok->execute([$batchId]);
            $tok = $stTok->fetchColumn();
            $pdo->prepare("DELETE FROM ai_social_posts WHERE batch_id = ?")->execute([$batchId]);
            $pdo->prepare("DELETE FROM ai_social_batches WHERE id = ?")->execute([$batchId]);
            if ($tok) {
                $pdo->prepare("DELETE FROM ai_deliverables WHERE public_token = ?")->execute([$tok]);
            }
            echo json_encode(['success' => true]);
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

