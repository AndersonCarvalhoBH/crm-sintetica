<?php
session_start();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Sessão expirada. Faça login novamente.']);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/GitHubService.php';

$pdo = Database::getInstance()->getConnection();
$action = $_GET['action'] ?? $_POST['action'] ?? '';

$rawInput = file_get_contents('php://input');
$jsonBody = json_decode($rawInput, true) ?: [];

try {
    switch ($action) {
        case 'save_config':
            if ($_SESSION['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Acesso negado']);
                exit;
            }

            $token = trim($jsonBody['token'] ?? $_POST['token'] ?? '');
            $defaultOwner = trim($jsonBody['default_owner'] ?? $_POST['default_owner'] ?? '');

            if (empty($token)) {
                $stmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'github_config'");
                $stmt->execute();
                if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $prev = json_decode($row['setting_value'] ?? '{}', true);
                    $token = $prev['token'] ?? '';
                }
            }

            if (empty($token)) {
                echo json_encode(['success' => false, 'message' => 'O Personal Access Token (PAT) do GitHub é obrigatório.']);
                exit;
            }

            // Test token first
            $ghTest = new GitHubService($pdo, $token, $defaultOwner);
            $testRes = $ghTest->testConnection();
            if (!$testRes['success']) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Falha ao validar token no GitHub: ' . ($testRes['message'] ?? 'Credenciais inválidas.')
                ]);
                exit;
            }

            if (empty($defaultOwner) && !empty($testRes['user']['login'])) {
                $defaultOwner = $testRes['user']['login'];
            }

            $configJson = json_encode([
                'token' => $token,
                'default_owner' => $defaultOwner,
                'user' => $testRes['user'],
                'updated_at' => date('Y-m-d H:i:s')
            ], JSON_UNESCAPED_UNICODE);

            $stmt = $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('github_config', ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = ?, updated_at = NOW()");
            $stmt->execute([$configJson, $configJson]);

            echo json_encode([
                'success' => true,
                'message' => 'Integração GitHub configurada com sucesso!',
                'user' => $testRes['user'],
                'default_owner' => $defaultOwner
            ]);
            break;

        case 'test_connection':
            $token = trim($jsonBody['token'] ?? $_POST['token'] ?? '');
            $defaultOwner = trim($jsonBody['default_owner'] ?? $_POST['default_owner'] ?? '');

            $gh = new GitHubService($pdo, !empty($token) ? $token : null, !empty($defaultOwner) ? $defaultOwner : null);
            if (!$gh->isConfigured()) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Nenhum token configurado para o GitHub.'
                ]);
                exit;
            }

            $res = $gh->testConnection();
            echo json_encode($res);
            break;

        case 'get_repo_info':
            $projectId = (int)($_GET['project_id'] ?? $jsonBody['project_id'] ?? 0);
            $repoUrl = trim($_GET['repo_url'] ?? $jsonBody['repo_url'] ?? '');

            if ($projectId > 0 && empty($repoUrl)) {
                $stmt = $pdo->prepare("SELECT repository_url, name FROM projects WHERE id = ?");
                $stmt->execute([$projectId]);
                $proj = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($proj) {
                    $repoUrl = trim($proj['repository_url'] ?? '');
                }
            }

            if (empty($repoUrl)) {
                echo json_encode([
                    'success' => false,
                    'is_linked' => false,
                    'message' => 'Nenhum repositório vinculado a este projeto.'
                ]);
                exit;
            }

            $gh = new GitHubService($pdo);
            $parsed = $gh->parseRepoUrl($repoUrl);

            if (!$parsed) {
                echo json_encode([
                    'success' => false,
                    'is_linked' => true,
                    'invalid_url' => true,
                    'repo_url' => $repoUrl,
                    'message' => 'URL do repositório não parece ser um repositório GitHub válido.'
                ]);
                exit;
            }

            $detailsRes = $gh->getRepoDetails($parsed['owner'], $parsed['repo']);
            if (!$detailsRes['success']) {
                echo json_encode([
                    'success' => false,
                    'is_linked' => true,
                    'parsed' => $parsed,
                    'repo_url' => $repoUrl,
                    'message' => 'Não foi possível acessar o repositório (' . ($detailsRes['message'] ?? '404 Não encontrado ou sem permissão') . '). Verifique o token e as permissões de acesso.'
                ]);
                exit;
            }

            $commitsRes = $gh->getLatestCommits($parsed['owner'], $parsed['repo'], 5);

            echo json_encode([
                'success' => true,
                'is_linked' => true,
                'parsed' => $parsed,
                'repo' => $detailsRes['repo'],
                'commits' => $commitsRes['commits'] ?? [],
                'repo_url' => $repoUrl
            ]);
            break;

        case 'create_repo':
            $projectId = (int)($jsonBody['project_id'] ?? $_POST['project_id'] ?? 0);
            $name = trim($jsonBody['name'] ?? $_POST['name'] ?? '');
            $description = trim($jsonBody['description'] ?? $_POST['description'] ?? '');
            $isPrivate = isset($jsonBody['private']) ? (bool)$jsonBody['private'] : true;
            $org = trim($jsonBody['org'] ?? $_POST['org'] ?? '');

            if ($projectId <= 0) {
                echo json_encode(['success' => false, 'message' => 'ID do projeto é obrigatório.']);
                exit;
            }

            $stmt = $pdo->prepare("SELECT id, name, description FROM projects WHERE id = ?");
            $stmt->execute([$projectId]);
            $project = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$project) {
                echo json_encode(['success' => false, 'message' => 'Projeto não encontrado.']);
                exit;
            }

            if (empty($name)) {
                $name = $project['name'];
            }
            if (empty($description)) {
                $description = 'Repositório do projeto ' . $project['name'] . ' - 3 Pixel Design';
            }

            $gh = new GitHubService($pdo);
            if (!$gh->isConfigured()) {
                echo json_encode([
                    'success' => false,
                    'message' => 'GitHub não configurado. Adicione o Personal Access Token em Configurações > Integrações.'
                ]);
                exit;
            }

            $createRes = $gh->createRepository($name, $description, $isPrivate, $org);
            if (!$createRes['success']) {
                echo json_encode($createRes);
                exit;
            }

            $htmlUrl = $createRes['repo']['html_url'];

            // Update project
            $upStmt = $pdo->prepare("UPDATE projects SET repository_url = ?, updated_at = NOW() WHERE id = ?");
            $upStmt->execute([$htmlUrl, $projectId]);

            echo json_encode([
                'success' => true,
                'message' => 'Repositório criado e vinculado com sucesso!',
                'repository_url' => $htmlUrl,
                'repo' => $createRes['repo']
            ]);
            break;

        default:
            echo json_encode([
                'success' => false,
                'message' => 'Ação não especificada.'
            ]);
            break;
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Erro interno: ' . $e->getMessage()
    ]);
}

