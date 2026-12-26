<?php
/**
 * admin_impersonate.php
 * Impersonação de cliente ou membro da equipe (staff) — permite ao Super Admin
 * visualizar o painel exatamente com as permissões do usuário sem precisar da senha.
 * Somente Super Administradores autenticados podem iniciar impersonação.
 *
 * Uso:
 *   GET  admin_impersonate.php?client_id=XXX   → entra como cliente
 *   GET  admin_impersonate.php?staff_id=XXX    → entra como usuário da equipe
 *   GET  admin_impersonate.php?stop=1          → sai da impersonação e restaura o super admin
 */

session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';

// ─── 1. Parar impersonação: restaurar sessão do Super Admin ─────────────────
if (isset($_GET['stop'])) {
    $returnUrl = 'usuarios.php';
    if (!empty($_SESSION['_return_url'])) {
        $returnUrl = $_SESSION['_return_url'];
    }
    
    if (!empty($_SESSION['_impersonating_admin'])) {
        $admin = $_SESSION['_impersonating_admin'];
        if (!empty($admin['_return_url'])) {
            $returnUrl = $admin['_return_url'];
        }
        session_regenerate_id(true);
        $_SESSION = $admin; // Restaura TODA a sessão original do admin
    }
    
    header('Location: ' . $returnUrl);
    exit;
}

// ─── 2. Para iniciar qualquer impersonação: deve estar autenticado como admin ──
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    die('Acesso negado: Requer privilégios de administrador.');
}

// Não permitir impersonação aninhada (já em modo impersonação)
if (!empty($_SESSION['_impersonating'])) {
    http_response_code(403);
    die('Você já está em modo de impersonação. Retorne à sua conta de administrador primeiro.');
}

// Verificar se é Super Admin no banco de dados
try {
    $pdo = Database::getInstance()->getConnection();
    $currentAdminAccess = getUserAccess($pdo, (int)$_SESSION['user_id']);
    
    $stmt = $pdo->prepare("SELECT id, name, email, role, user_type_id FROM users WHERE id = ? AND role = 'admin' LIMIT 1");
    $stmt->execute([$_SESSION['user_id']]);
    $admin = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$admin) {
        http_response_code(403);
        die('Acesso negado.');
    }
} catch (Exception $e) {
    http_response_code(500);
    die('Erro de servidor ao validar permissões.');
}

$isSuperAdmin = empty($currentAdminAccess['user_type_id']) || (($currentAdminAccess['slug'] ?? '') === 'admin');

$clientId = (int)($_GET['client_id'] ?? 0);
$staffId = (int)($_GET['staff_id'] ?? $_GET['user_id'] ?? 0);

if ($clientId <= 0 && $staffId <= 0) {
    http_response_code(400);
    die('Parâmetro inválido.');
}

// ─── 3. IMPERSONAÇÃO DE STAFF (EQUIPE) ──────────────────────────────────────
if ($staffId > 0) {
    if (!$isSuperAdmin) {
        http_response_code(403);
        die('Acesso negado: Somente Super Administradores podem logar como outro usuário da equipe.');
    }

    if ($staffId === (int)$_SESSION['user_id']) {
        header('Location: usuarios.php');
        exit;
    }

    // Buscar o usuário de staff
    try {
        $stmt = $pdo->prepare("
            SELECT u.id, u.name, u.email, u.role, u.user_type_id, u.status,
                   t.name AS type_name, t.slug AS type_slug
            FROM users u
            LEFT JOIN user_types t ON t.id = u.user_type_id
            WHERE u.id = ? AND u.role != 'client'
            LIMIT 1
        ");
        $stmt->execute([$staffId]);
        $targetUser = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        die('Erro ao buscar usuário da equipe.');
    }

    if (!$targetUser) {
        die('Usuário da equipe não encontrado ou inválido.');
    }
    if ($targetUser['status'] !== 'active') {
        die('Este usuário está inativo no momento e não pode ser acessado.');
    }

    // Registrar no Log de auditoria
    try {
        require_once __DIR__ . '/classes/Logger.php';
        $logger = new Logger($pdo);
        $logger->log(
            'warning',
            'STAFF_IMPERSONATE',
            'Super Admin iniciou impersonação de membro da equipe',
            [
                'target_user_id' => $targetUser['id'],
                'target_name'    => $targetUser['name'],
                'target_email'   => $targetUser['email'],
                'target_type'    => $targetUser['type_name'] ?? 'Sem tipo'
            ],
            $_SESSION['user_id'],
            $_SESSION['user_name'] ?? 'Super Admin'
        );
    } catch (Exception $e) { /* não interromper */ }

    // Salvar sessão do admin original
    $adminSession = $_SESSION;
    $returnUrl    = 'usuarios.php';

    // Regenerar ID de sessão por segurança
    session_regenerate_id(true);

    // Definir sessão do usuário impersonado
    $_SESSION = [
        'user_id'              => (int)$targetUser['id'],
        'user_name'            => $targetUser['name'],
        'user_email'           => $targetUser['email'],
        'role'                 => $targetUser['role'] ?: 'admin',
        'user_type_id'         => $targetUser['user_type_id'],
        'last_activity'        => time(),

        // Metadados de impersonação
        '_impersonating_admin' => $adminSession,
        '_impersonating'       => true,
        '_impersonated_by'     => ($adminSession['user_name'] ?? 'Super Admin'),
        '_impersonated_type'   => 'staff',
        '_target_role_title'   => ($targetUser['type_name'] ?? 'Equipe'),
        '_return_url'          => $returnUrl,
    ];

    header('Location: admin.php');
    exit;
}

// ─── 4. IMPERSONAÇÃO DE CLIENTE ─────────────────────────────────────────────
if ($clientId > 0) {
    // 1. Buscar o cliente
    try {
        $stmtClient = $pdo->prepare("SELECT * FROM clients WHERE id = ?");
        $stmtClient->execute([$clientId]);
        $client = $stmtClient->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        die('Erro ao buscar cliente: ' . $e->getMessage());
    }

    if (!$client) {
        die('Cliente não encontrado.');
    }

    $userId = 0;
    $userName = $client['name'];
    $userEmail = $client['email'];
    $userRole = 'principal';

    // Se informou um contato específico para impersonar
    $contactId = (int)($_GET['contact_id'] ?? $_GET['client_user_id'] ?? 0);
    if ($contactId > 0) {
        try {
            $stmtSpec = $pdo->prepare("SELECT id, name, email, role FROM client_users WHERE id = ? AND client_id = ? AND is_active = 1 LIMIT 1");
            $stmtSpec->execute([$contactId, $clientId]);
            $specRow = $stmtSpec->fetch(PDO::FETCH_ASSOC);
            if ($specRow) {
                $userId = (int)$specRow['id'];
                $userName = $specRow['name'] ?: $userName;
                $userEmail = $specRow['email'] ?: $userEmail;
                $userRole = $specRow['role'] ?: 'principal';
            }
        } catch (Exception $eSpec) {}
    }

    // 2. Tentar vincular com usuário em `users` via c.user_id
    if (!$userId && !empty($client['user_id'])) {
        try {
            $stmtU = $pdo->prepare("SELECT id, name, email FROM users WHERE id = ? AND role = 'client' LIMIT 1");
            $stmtU->execute([$client['user_id']]);
            $uRow = $stmtU->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                $userId = (int)$uRow['id'];
                $userName = $uRow['name'] ?: $userName;
                $userEmail = $uRow['email'] ?: $userEmail;
                $userRole = 'principal';
            }
        } catch (Exception $eU) {}
    }

    // 3. Tentar em `client_users` (contato/usuário do portal do cliente)
    if (!$userId) {
        try {
            $stmtCu = $pdo->prepare("
                SELECT id, name, email, role 
                FROM client_users 
                WHERE client_id = ? AND is_active = 1 
                ORDER BY is_primary DESC, id ASC 
                LIMIT 1
            ");
            $stmtCu->execute([$clientId]);
            $cuRow = $stmtCu->fetch(PDO::FETCH_ASSOC);
            if ($cuRow) {
                $userId = (int)$cuRow['id'];
                $userName = $cuRow['name'] ?: $userName;
                $userEmail = $cuRow['email'] ?: $userEmail;
                $userRole = $cuRow['role'] ?: 'principal';
            }
        } catch (Exception $eCu) {}
    }

    // 4. Tentar em `users` por email do cliente
    if (!$userId && !empty($client['email'])) {
        try {
            $stmtUe = $pdo->prepare("SELECT id, name, email FROM users WHERE email = ? AND role = 'client' LIMIT 1");
            $stmtUe->execute([$client['email']]);
            $ueRow = $stmtUe->fetch(PDO::FETCH_ASSOC);
            if ($ueRow) {
                $userId = (int)$ueRow['id'];
                $userName = $ueRow['name'] ?: $userName;
                $userEmail = $ueRow['email'] ?: $userEmail;
            }
        } catch (Exception $eUe) {}
    }

    // 5. Se não houver nenhum usuário criado para este cliente, cria um usuário automaticamente em client_users
    if (!$userId) {
        try {
            $defaultPassword = password_hash(bin2hex(random_bytes(6)), PASSWORD_DEFAULT);
            $clientEmail = !empty($client['email']) ? $client['email'] : ('cliente_' . $clientId . '@3pixel.com.br');
            $stmtNewCu = $pdo->prepare("
                INSERT INTO client_users (
                    client_id, name, email, phone, mobile_phone, password,
                    role, is_primary, is_active, must_change_password,
                    created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, 'principal', 1, 1, 1, NOW(), NOW())
            ");
            $stmtNewCu->execute([
                $clientId,
                $client['name'],
                $clientEmail,
                $client['phone'] ?? null,
                $client['mobile_phone'] ?? null,
                $defaultPassword
            ]);
            $userId = (int)$pdo->lastInsertId();
            $userName = $client['name'];
            $userEmail = $clientEmail;

            // Atualiza primary_user_id no cliente se coluna existir
            try {
                $pdo->prepare("UPDATE clients SET primary_user_id = ? WHERE id = ?")->execute([$userId, $clientId]);
            } catch (Exception $eCol) {}
        } catch (Exception $eCreate) {
            $userId = (int)$client['id'];
        }
    }

    $clientData = [
        'client_id'   => (int)$client['id'],
        'client_name' => $client['name'],
        'user_id'     => $userId,
        'user_name'   => $userName,
        'user_email'  => $userEmail,
        'client_role' => strtolower(trim($userRole)),
    ];

    // Registrar log da ação
    try {
        require_once __DIR__ . '/classes/Logger.php';
        $logger = new Logger($pdo);
        $logger->log(
            'warning',
            'ADMIN_IMPERSONATE',
            'Admin iniciou impersonação de cliente',
            ['client_id' => $clientId, 'client_name' => $clientData['client_name'], 'contact_role' => $clientData['client_role']],
            $_SESSION['user_id'],
            $_SESSION['user_name'] ?? 'Admin'
        );
    } catch (Exception $e) { /* não bloquear */ }

    // Salvar sessão do admin completa para restaurar depois
    $adminSession = $_SESSION;
    $returnUrl    = $_SERVER['HTTP_REFERER'] ?? ('ficha_cliente.php?id=' . $clientId);

    // Regenerar ID de sessão por segurança
    session_regenerate_id(true);

    // Substituir sessão para o cliente
    $_SESSION = [
        'user_id'              => $clientData['user_id'],
        'role'                 => 'client',
        'client_role'          => $clientData['client_role'],
        'client_id'            => $clientData['client_id'],
        'client_name'          => $clientData['client_name'],
        'user_name'            => $clientData['user_name'],
        'user_email'           => $clientData['user_email'],

        // Metadados de impersonação
        '_impersonating_admin' => $adminSession,
        '_impersonating'       => true,
        '_impersonated_by'     => ($adminSession['user_name'] ?? 'Admin'),
        '_impersonated_type'   => 'client',
        '_return_url'          => $returnUrl,
    ];

    header('Location: dashboard_cliente_enhanced.php');
    exit;
}
