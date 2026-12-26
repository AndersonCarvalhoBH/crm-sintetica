<?php
header('Content-Type: application/json; charset=utf-8');

session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Nao autorizado']);
    exit;
}

require_once __DIR__ . '/config/database.php';

function columnExists(PDO $pdo, $table, $column) {
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table) || !preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
        return false;
    }
    $stmt = $pdo->query("SHOW COLUMNS FROM `$table` LIKE '{$column}'");
    if (!$stmt) {
        return false;
    }
    return (bool) $stmt->fetchColumn();
}

try {
    $pdo = Database::getInstance()->getConnection();
    $hasAvatarColumn = columnExists($pdo, 'client_users', 'avatar_url');
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erro de conexao com o banco']);
    exit;
}

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'list':
        listarUsuarios();
        break;
    case 'get':
        obterUsuario();
        break;
    case 'create':
        criarUsuario();
        break;
    case 'update':
        atualizarUsuario();
        break;
    case 'delete':
        excluirUsuario();
        break;
    case 'reset_password':
        resetarSenha();
        break;
    case 'toggle_status':
        alternarStatus();
        break;
    case 'update_avatar':
        atualizarAvatar();
        break;
    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Acao invalida']);
        break;
}

function obterUsuario() {
    global $pdo, $hasAvatarColumn;

    $id = $_GET['id'] ?? null;
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ID do usuario nao informado']);
        return;
    }

    try {
        $selectColumns = "id, client_id, name, email, phone, mobile_phone, role, is_primary, is_active, last_login, created_at";
        if ($hasAvatarColumn) {
            $selectColumns .= ", avatar_url";
        }
        $stmt = $pdo->prepare("SELECT {$selectColumns} FROM client_users WHERE id = ?");
        $stmt->execute([$id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Usuario nao encontrado']);
            return;
        }

        echo json_encode(['success' => true, 'user' => $user]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao obter usuario: ' . $e->getMessage()]);
    }
}

function listarUsuarios() {
    global $pdo, $hasAvatarColumn;

    $clientId = $_GET['client_id'] ?? null;
    if (!$clientId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ID do cliente nao informado']);
        return;
    }

    try {
        $selectColumns = "id, name, email, phone, mobile_phone, role, is_primary, is_active, last_login, created_at";
        if ($hasAvatarColumn) {
            $selectColumns .= ", avatar_url";
        }
        $stmt = $pdo->prepare("
            SELECT {$selectColumns}
            FROM client_users
            WHERE client_id = ?
            ORDER BY is_primary DESC, name ASC
        ");
        $stmt->execute([$clientId]);
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['success' => true, 'users' => $users]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao listar usuarios: ' . $e->getMessage()]);
    }
}

function syncUserPasswordHelper(PDO $pdo, $email, $clientUserId, $hashedPassword, $mustChange = 1) {
    if (!empty($clientUserId)) {
        try {
            $stmt = $pdo->prepare("UPDATE users SET password = ?, must_change_password = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([$hashedPassword, $mustChange, $clientUserId]);
        } catch (Exception $e) {}
    }
    if (!empty($email)) {
        try {
            $stmt = $pdo->prepare("UPDATE users SET password = ?, must_change_password = ?, updated_at = NOW() WHERE email = ?");
            $stmt->execute([$hashedPassword, $mustChange, $email]);
        } catch (Exception $e) {}
    }
}

function criarUsuario() {
    global $pdo, $hasAvatarColumn;

    $isMultipart = !empty($_FILES) || (isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'multipart/form-data') !== false);
    if ($isMultipart) {
        $data = $_POST;
    } else {
        $data = json_decode(file_get_contents('php://input'), true);
    }

    if (!$data || !isset($data['client_id'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Dados incompletos']);
        return;
    }

    $required = ['name', 'email', 'role'];
    foreach ($required as $field) {
        if (empty($data[$field])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => "Campo obrigatorio: $field"]);
            return;
        }
    }

    try {
        $stmt = $pdo->prepare("SELECT id FROM client_users WHERE email = ?");
        $stmt->execute([$data['email']]);
        if ($stmt->fetch()) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'E-mail ja cadastrado']);
            return;
        }

        $avatarUrl = null;
        if ($hasAvatarColumn && isset($_FILES['avatar']) && $_FILES['avatar']['error'] !== UPLOAD_ERR_NO_FILE) {
            $avatarUrl = saveUploadedImage($_FILES['avatar'], __DIR__ . '/uploads/users', 'user');
        }

        // Senha: se admin digitou, usa ela. Senão busca CPF/CNPJ do cliente. Senão gera aleatória.
        $defaultPassword = null;
        if (!empty($data['password'])) {
            $defaultPassword = trim($data['password']);
        } else {
            $stmtCli = $pdo->prepare("SELECT cpf_cnpj FROM clients WHERE id = ?");
            $stmtCli->execute([$data['client_id']]);
            $cliDoc = $stmtCli->fetchColumn();
            $docDigits = preg_replace('/\D/', '', $cliDoc ?? '');
            if (!empty($docDigits)) {
                $defaultPassword = $docDigits;
            } else {
                $defaultPassword = bin2hex(random_bytes(4));
            }
        }
        $hashedPassword = password_hash($defaultPassword, PASSWORD_DEFAULT);

        if ($hasAvatarColumn) {
            $stmt = $pdo->prepare("
                INSERT INTO client_users (
                    client_id, name, email, phone, mobile_phone, avatar_url, password,
                    role, is_primary, is_active, must_change_password,
                    created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 1, 1, NOW(), NOW())
            ");

            $stmt->execute([
                $data['client_id'],
                $data['name'],
                $data['email'],
                $data['phone'] ?? null,
                $data['mobile_phone'] ?? null,
                $avatarUrl,
                $hashedPassword,
                $data['role']
            ]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO client_users (
                    client_id, name, email, phone, mobile_phone, password,
                    role, is_primary, is_active, must_change_password,
                    created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, 0, 1, 1, NOW(), NOW())
            ");

            $stmt->execute([
                $data['client_id'],
                $data['name'],
                $data['email'],
                $data['phone'] ?? null,
                $data['mobile_phone'] ?? null,
                $hashedPassword,
                $data['role']
            ]);
        }

        $userId = $pdo->lastInsertId();

        echo json_encode([
            'success' => true,
            'message' => 'Usuario criado com sucesso',
            'user_id' => $userId,
            'default_password' => $defaultPassword,
            'avatar_url' => $avatarUrl
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao criar usuario: ' . $e->getMessage()]);
    }
}

function atualizarUsuario() {
    global $pdo;

    $data = json_decode(file_get_contents('php://input'), true);
    if (!$data || !isset($data['id'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ID do usuario nao informado']);
        return;
    }

    try {
        $stmtCu = $pdo->prepare("
            SELECT cu.email, c.user_id as client_user_id 
            FROM client_users cu 
            LEFT JOIN clients c ON c.id = cu.client_id 
            WHERE cu.id = ?
        ");
        $stmtCu->execute([$data['id']]);
        $currentCu = $stmtCu->fetch(PDO::FETCH_ASSOC);

        $hasPassword = !empty($data['password']);
        $hashedPassword = null;
        if ($hasPassword) {
            $forcedPass = trim($data['password']);
            if (strlen($forcedPass) < 4) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'A nova senha deve ter pelo menos 4 caracteres']);
                return;
            }
            $hashedPassword = password_hash($forcedPass, PASSWORD_DEFAULT);
        }

        if ($hasPassword) {
            $mustChange = isset($data['must_change_password']) ? (int)$data['must_change_password'] : 1;
            if (isset($data['is_active'])) {
                $stmt = $pdo->prepare("
                    UPDATE client_users
                    SET name = ?, email = ?, phone = ?, mobile_phone = ?, role = ?,
                        is_active = ?, password = ?, must_change_password = ?, updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([
                    $data['name'],
                    $data['email'],
                    $data['phone'] ?? null,
                    $data['mobile_phone'] ?? null,
                    $data['role'],
                    $data['is_active'],
                    $hashedPassword,
                    $mustChange,
                    $data['id']
                ]);
            } else {
                $stmt = $pdo->prepare("
                    UPDATE client_users
                    SET name = ?, email = ?, phone = ?, mobile_phone = ?, role = ?,
                        password = ?, must_change_password = ?, updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([
                    $data['name'],
                    $data['email'],
                    $data['phone'] ?? null,
                    $data['mobile_phone'] ?? null,
                    $data['role'],
                    $hashedPassword,
                    $mustChange,
                    $data['id']
                ]);
            }
            syncUserPasswordHelper($pdo, $data['email'] ?? ($currentCu['email'] ?? null), $currentCu['client_user_id'] ?? null, $hashedPassword, $mustChange);
        } else {
            if (isset($data['is_active'])) {
                $stmt = $pdo->prepare("
                    UPDATE client_users
                    SET name = ?, email = ?, phone = ?, mobile_phone = ?, role = ?,
                        is_active = ?, updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([
                    $data['name'],
                    $data['email'],
                    $data['phone'] ?? null,
                    $data['mobile_phone'] ?? null,
                    $data['role'],
                    $data['is_active'],
                    $data['id']
                ]);
            } else {
                $stmt = $pdo->prepare("
                    UPDATE client_users
                    SET name = ?, email = ?, phone = ?, mobile_phone = ?, role = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([
                    $data['name'],
                    $data['email'],
                    $data['phone'] ?? null,
                    $data['mobile_phone'] ?? null,
                    $data['role'],
                    $data['id']
                ]);
            }
        }

        echo json_encode(['success' => true, 'message' => 'Usuario atualizado com sucesso']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao atualizar usuario: ' . $e->getMessage()]);
    }
}

function excluirUsuario() {
    global $pdo;

    $id = $_GET['id'] ?? null;
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ID do usuario nao informado']);
        return;
    }

    try {
        $stmt = $pdo->prepare("SELECT is_primary FROM client_users WHERE id = ?");
        $stmt->execute([$id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user && $user['is_primary']) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Nao e possivel excluir o usuario principal']);
            return;
        }

        $stmt = $pdo->prepare("DELETE FROM client_users WHERE id = ?");
        $stmt->execute([$id]);

        echo json_encode(['success' => true, 'message' => 'Usuario excluido com sucesso']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao excluir usuario: ' . $e->getMessage()]);
    }
}

function resetarSenha() {
    global $pdo;

    $raw = file_get_contents('php://input');
    $data = !empty($raw) ? json_decode($raw, true) : [];
    $id = $data['id'] ?? ($_GET['id'] ?? ($_POST['id'] ?? null));

    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ID do usuario nao informado']);
        return;
    }

    try {
        // Buscar dados do usuário e do cliente associado
        $stmt = $pdo->prepare("
            SELECT cu.id, cu.client_id, cu.name, cu.email, cu.role, cu.is_primary,
                   c.cpf_cnpj, c.user_id as client_user_id, c.name as client_name
            FROM client_users cu
            INNER JOIN clients c ON c.id = cu.client_id
            WHERE cu.id = ?
        ");
        $stmt->execute([$id]);
        $targetUser = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetUser) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Usuario nao encontrado']);
            return;
        }

        $newPassword = null;
        $isForced = false;

        // Se o admin forneceu uma senha específica manualmente (forçar senha)
        if (!empty($data['password']) || !empty($_POST['password'])) {
            $inputPassword = trim($data['password'] ?? $_POST['password']);
            if (strlen($inputPassword) < 4) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'A senha deve conter pelo menos 4 caracteres']);
                return;
            }
            $newPassword = $inputPassword;
            $isForced = true;
        } else {
            // Resetar para CPF/CNPJ do cliente cadastrado (apenas números)
            $docDigits = preg_replace('/\D/', '', $targetUser['cpf_cnpj'] ?? '');
            if (!empty($docDigits)) {
                $newPassword = $docDigits;
                $isForced = false;
            } else {
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'message' => 'O cliente nao possui CPF ou CNPJ cadastrado. Por favor, cadastre o documento do cliente ou defina uma senha manualmente.'
                ]);
                return;
            }
        }

        $mustChange = isset($data['must_change_password']) ? (int)$data['must_change_password'] : 1;
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

        // 1. Atualizar em client_users
        $stmtCu = $pdo->prepare("
            UPDATE client_users
            SET password = ?, must_change_password = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $stmtCu->execute([$hashedPassword, $mustChange, $id]);

        // 2. Sincronizar na tabela users se houver registro com mesmo e-mail ou client_user_id
        syncUserPasswordHelper($pdo, $targetUser['email'] ?? null, $targetUser['client_user_id'] ?? null, $hashedPassword, $mustChange);

        echo json_encode([
            'success' => true,
            'message' => $isForced ? 'Senha manual definida com sucesso!' : 'Senha resetada para o CPF/CNPJ do cliente com sucesso!',
            'new_password' => $newPassword,
            'is_forced' => $isForced,
            'user_name' => $targetUser['name'],
            'user_email' => $targetUser['email'],
            'document' => $targetUser['cpf_cnpj'] ?? null
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao resetar senha: ' . $e->getMessage()]);
    }
}

function alternarStatus() {
    global $pdo;

    $data = json_decode(file_get_contents('php://input'), true);
    $id = $data['id'] ?? ($_GET['id'] ?? null);
    $isActive = $data['is_active'] ?? null;

    if (!$id || $isActive === null) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Dados incompletos']);
        return;
    }

    try {
        $stmt = $pdo->prepare("
            UPDATE client_users
            SET is_active = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([(int)$isActive, $id]);

        echo json_encode(['success' => true, 'message' => 'Status atualizado com sucesso']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao atualizar status: ' . $e->getMessage()]);
    }
}

function atualizarAvatar() {
    global $pdo, $hasAvatarColumn;

    if (!$hasAvatarColumn) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Coluna avatar_url nao existe']);
        return;
    }

    $id = $_POST['id'] ?? null;
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ID do usuario nao informado']);
        return;
    }

    if (!isset($_FILES['avatar']) || $_FILES['avatar']['error'] === UPLOAD_ERR_NO_FILE) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Arquivo de imagem nao enviado']);
        return;
    }

    try {
        $avatarUrl = saveUploadedImage($_FILES['avatar'], __DIR__ . '/uploads/users', 'user');

        $stmt = $pdo->prepare("UPDATE client_users SET avatar_url = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$avatarUrl, $id]);

        echo json_encode([
            'success' => true,
            'message' => 'Foto atualizada',
            'avatar_url' => $avatarUrl
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao atualizar foto: ' . $e->getMessage()]);
    }
}

function saveUploadedImage($file, $targetDir, $prefix) {
    if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Erro no upload da imagem');
    }

    if ($file['size'] > 2 * 1024 * 1024) {
        throw new Exception('Imagem excede 2MB');
    }

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp'
    ];

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    if (!isset($allowed[$mime])) {
        throw new Exception('Formato de imagem nao permitido');
    }

    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }

    $filename = $prefix . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowed[$mime];
    $path = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . $filename;

    if (!move_uploaded_file($file['tmp_name'], $path)) {
        throw new Exception('Falha ao salvar imagem');
    }

    $relativeDir = str_replace('\\', '/', str_replace(__DIR__, '', $targetDir));
    $relativeDir = $relativeDir === '' ? '/uploads' : $relativeDir;
    return $relativeDir . '/' . $filename;
}
?>
