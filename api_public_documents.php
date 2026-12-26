<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers/notification_helper.php';

// Allow CORS if needed, or just same origin
// header("Access-Control-Allow-Origin: *");

$action = $_GET['action'] ?? '';

$action = $_GET['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_GET['action'] ?? '';
    if (!$action) {
        $data = json_decode(file_get_contents('php://input'), true);
        $action = $data['action'] ?? '';
    }
}

try {
    $pdo = Database::getInstance()->getConnection();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erro de conexão']);
    exit;
}

switch ($action) {
    case 'get':
        getDocumentByHash();
        break;
    case 'accept':
        acceptDocument();
        break;
    case 'reject':
        rejectDocument();
        break;
    case 'save_checklist':
        saveChecklist();
        break;
    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Ação inválida']);
        break;
}

function getDocumentByHash() {
    global $pdo;
    $hash = $_GET['h'] ?? '';
    
    if (!$hash) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Hash não fornecido']);
        return;
    }
    
    $doc = null;

    $stmt = $pdo->prepare("SELECT id, title, content_html as content, amount as value, valid_until, status, 'CHECKLIST' as type, created_at, accepted_at, accepted_ip FROM project_checklists WHERE hash = ?");
    $stmt->execute([$hash]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doc) {
        $stmt = $pdo->prepare("SELECT id, title, content_html as content, amount as value, valid_until, status, 'PROPOSAL' as type, created_at, accepted_at, accepted_ip FROM project_proposals WHERE hash = ?");
        $stmt->execute([$hash]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$doc) {
        $stmt = $pdo->prepare("SELECT id, title, content_html as content, amount as value, NULL as valid_until, status, 'CONTRACT' as type, created_at, COALESCE(signed_at, accepted_at) as accepted_at, COALESCE(ip_address, accepted_ip) as accepted_ip FROM project_contracts WHERE hash = ?");
        $stmt->execute([$hash]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$doc) {
        $stmt = $pdo->prepare("SELECT id, title, content, value, valid_until, status, type, created_at FROM documents WHERE hash = ?");
        $stmt->execute([$hash]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    if (!$doc) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Documento não encontrado ou inválido']);
        return;
    }
    
    echo json_encode(['success' => true, 'document' => $doc]);
}

function saveChecklist() {
    global $pdo;
    
    $input = json_decode(file_get_contents('php://input'), true);
    $hash = $input['hash'] ?? '';
    $checkDataJson = $input['check_data'] ?? '{}';
    
    if (!$hash) {
        echo json_encode(['success' => false, 'message' => 'Hash não fornecido']);
        exit;
    }
    
    try {
        $stmt = $pdo->prepare("UPDATE project_checklists SET check_data = ? WHERE hash = ?");
        $stmt->execute([$checkDataJson, $hash]);
        echo json_encode(['success' => true, 'message' => 'Checklist salvo com sucesso']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Erro ao salvar checklist: ' . $e->getMessage()]);
    }
    exit;
}

function updateDocumentStatus($hash, $status, $ip = null, $reason = null) {
    global $pdo;
    
    // Tentar checklists
    try {
        $stmt = $pdo->prepare("SELECT id, title, project_id, 'CHECKLIST' as type FROM project_checklists WHERE hash = ?");
        $stmt->execute([$hash]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($doc) {
            if ($status === 'ACCEPTED') {
                $update = $pdo->prepare("UPDATE project_checklists SET status = ?, accepted_at = NOW(), accepted_ip = ? WHERE id = ?");
                $update->execute([$status, $ip, $doc['id']]);
            } else {
                $update = $pdo->prepare("UPDATE project_checklists SET status = ? WHERE id = ?");
                $update->execute([$status, $doc['id']]);
            }
            return $doc;
        }
    } catch (Exception $e) {}
    
    // Tentar propostas
    try {
        $stmt = $pdo->prepare("SELECT id, title, project_id, 'PROPOSAL' as type FROM project_proposals WHERE hash = ?");
        $stmt->execute([$hash]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($doc) {
            if ($status === 'ACCEPTED') {
                try {
                    $update = $pdo->prepare("UPDATE project_proposals SET status = ?, accepted_at = NOW(), accepted_ip = ? WHERE id = ?");
                    $update->execute([$status, $ip, $doc['id']]);
                } catch (Exception $e) {
                    $update = $pdo->prepare("UPDATE project_proposals SET status = ?, accepted_at = NOW() WHERE id = ?");
                    $update->execute([$status, $doc['id']]);
                }
            } else {
                try {
                    $update = $pdo->prepare("UPDATE project_proposals SET status = ?, rejection_reason = ? WHERE id = ?");
                    $update->execute([$status, $reason, $doc['id']]);
                } catch (Exception $e) {
                    $update = $pdo->prepare("UPDATE project_proposals SET status = ? WHERE id = ?");
                    $update->execute([$status, $doc['id']]);
                }
            }
            return $doc;
        }
    } catch (Exception $e) {}

    // Tentar contratos
    try {
        $stmt = $pdo->prepare("SELECT id, title, project_id, 'CONTRACT' as type FROM project_contracts WHERE hash = ?");
        $stmt->execute([$hash]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($doc) {
            if ($status === 'ACCEPTED') {
                try {
                    $update = $pdo->prepare("UPDATE project_contracts SET status = 'SIGNED', signed_at = NOW(), ip_address = ?, accepted_at = NOW(), accepted_ip = ? WHERE id = ?");
                    $update->execute([$ip, $ip, $doc['id']]);
                } catch (Exception $e) {
                    try {
                        $update = $pdo->prepare("UPDATE project_contracts SET status = 'SIGNED', signed_at = NOW(), ip_address = ? WHERE id = ?");
                        $update->execute([$ip, $doc['id']]);
                    } catch (Exception $e2) {
                        $update = $pdo->prepare("UPDATE project_contracts SET status = 'SIGNED' WHERE id = ?");
                        $update->execute([$doc['id']]);
                    }
                }
            } else {
                try {
                    $update = $pdo->prepare("UPDATE project_contracts SET status = 'REJECTED', rejection_reason = ?, ip_address = ? WHERE id = ?");
                    $update->execute([$reason, $ip, $doc['id']]);
                } catch (Exception $e) {
                    $update = $pdo->prepare("UPDATE project_contracts SET status = 'REJECTED' WHERE id = ?");
                    $update->execute([$doc['id']]);
                }
            }
            return $doc;
        }
    } catch (Exception $e) {}

    // Tentar tabela antiga
    try {
        $stmt = $pdo->prepare("SELECT id, title, client_id, lead_id, 'OLD' as type FROM documents WHERE hash = ?");
        $stmt->execute([$hash]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($doc) {
            if ($status === 'ACCEPTED') {
                try {
                    $update = $pdo->prepare("UPDATE documents SET status = 'accepted', accepted_at = NOW(), accepted_ip = ? WHERE id = ?");
                    $update->execute([$ip, $doc['id']]);
                } catch (Exception $e) {
                    $update = $pdo->prepare("UPDATE documents SET status = 'accepted' WHERE id = ?");
                    $update->execute([$doc['id']]);
                }
            } else {
                $update = $pdo->prepare("UPDATE documents SET status = 'rejected' WHERE id = ?");
                $update->execute([$doc['id']]);
            }
            return $doc;
        }
    } catch (Exception $e) {}

    return null;
}

function acceptDocument() {
    global $pdo;
    
    try {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true) ?: [];
        $hash = $data['hash'] ?? ($_POST['hash'] ?? ($_GET['hash'] ?? ''));
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        
        if (!$hash) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Hash inválido ou não fornecido']);
            return;
        }
        
        // Update
        $doc = updateDocumentStatus($hash, 'ACCEPTED', $ip);
        
        if (!$doc) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Documento não encontrado']);
            return;
        }
        
        // Notify Admins
        try {
            $stmt = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active'");
            $admins = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $docTypeLabel = ($doc['type'] === 'CONTRACT') ? 'Contrato' : 'Proposta';
            $docTitle = $doc['title'] ?? 'Documento';
            
            foreach ($admins as $adminId) {
                if (function_exists('sendNotification')) {
                    sendNotification($adminId, "{$docTypeLabel} Aceita", "O documento '{$docTitle}' foi aceito pelo cliente.", 'success');
                }
            }
        } catch (Exception $e) {}

        // Try to auto-convert Lead if needed (apenas OLD context)
        if (!empty($doc['lead_id'])) {
            try {
                $stmt = $pdo->prepare("UPDATE leads SET status = 'won' WHERE id = ?");
                $stmt->execute([$doc['lead_id']]);
            } catch (Exception $e) {}
        }
        
        echo json_encode(['success' => true, 'message' => 'Documento aceito com sucesso!']);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro interno ao aceitar documento: ' . $e->getMessage()]);
    }
}

function rejectDocument() {
    global $pdo;
    
    try {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true) ?: [];
        $hash = $data['hash'] ?? ($_POST['hash'] ?? ($_GET['hash'] ?? ''));
        $reason = $data['reason'] ?? ($_POST['reason'] ?? null);
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        
        if (!$hash) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Hash inválido ou não fornecido']);
            return;
        }
        
        $doc = updateDocumentStatus($hash, 'REJECTED', $ip, $reason);
        
        if (!$doc) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Documento não encontrado']);
            return;
        }
        
        // Notify Admins
        try {
            $stmt = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active'");
            $admins = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $docTitle = $doc['title'] ?? 'Documento';
            $msg = "A proposta '{$docTitle}' foi recusada.";
            if ($reason) $msg .= " Motivo: " . $reason;
            
            foreach ($admins as $adminId) {
                if (function_exists('sendNotification')) {
                    sendNotification($adminId, 'Documento Recusado', $msg, 'error');
                }
            }
        } catch (Exception $e) {}
        
        echo json_encode(['success' => true, 'message' => 'Documento recusado.']);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro interno ao recusar documento: ' . $e->getMessage()]);
    }
}
