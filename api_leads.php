<?php
header('Content-Type: application/json; charset=utf-8');
session_start();

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Não autorizado']);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers/notification_helper.php';
require_once __DIR__ . '/classes/EmailQueueService.php';
require_once __DIR__ . '/classes/EmailTemplateRenderer.php';

try {
    $pdo = Database::getInstance()->getConnection();
    ensureLeadsSchema($pdo);
    $emailQueue = new EmailQueueService($pdo);
    $renderer = new EmailTemplateRenderer($pdo);
} catch (Exception $e) {
    http_response_code(200);
    echo json_encode(['success' => false, 'message' => 'Erro de conexão com banco de dados']);
    exit;
}

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'list':
        listLeads();
        break;
    case 'get':
        getLead();
        break;
    case 'create':
        createLead();
        break;
    case 'update':
        updateLead();
        break;
    case 'delete':
        deleteLead();
        break;
    case 'add_interaction':
        addInteraction();
        break;
    case 'get_users':
        getUsers();
        break;
    case 'get_sources':
        getSources();
        break;
    case 'get_stats':
        getStats();
        break;
    case 'upload_file':
        uploadFile();
        break;
    case 'delete_file':
        deleteFile();
        break;
    case 'list_files':
        listFiles();
        break;
    case 'get_kanban_columns':
        getKanbanColumns();
        break;
    case 'toggle_kanban_column_visibility':
        toggleKanbanColumnVisibility();
        break;
    case 'create_kanban_column':
        createKanbanColumn();
        break;
    case 'update_kanban_column':
        updateKanbanColumn();
        break;
    case 'delete_kanban_column':
        deleteKanbanColumn();
        break;
    case 'reorder_kanban_columns':
        reorderKanbanColumns();
        break;
    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Ação inválida']);
        break;
}

function ensureLeadsSchema($pdo) {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    try {
        $cols = [
            'website' => "VARCHAR(255) NULL",
            'address' => "TEXT NULL",
            'city' => "VARCHAR(100) NULL",
            'state' => "VARCHAR(50) NULL",
            'country' => "VARCHAR(50) DEFAULT 'Brasil'",
            'zip_code' => "VARCHAR(20) NULL",
            'service_type_id' => "INT NULL",
            'cpf_cnpj' => "VARCHAR(20) NULL"
        ];
        
        foreach ($cols as $col => $def) {
            $stmt = $pdo->query("SHOW COLUMNS FROM leads LIKE '$col'");
            if ($stmt && $stmt->rowCount() === 0) {
                $pdo->exec("ALTER TABLE leads ADD COLUMN $col $def");
            }
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS lead_files (
                id INT AUTO_INCREMENT PRIMARY KEY,
                lead_id INT NOT NULL,
                user_id INT NOT NULL,
                filename VARCHAR(255) NOT NULL,
                original_filename VARCHAR(255) NOT NULL,
                file_path VARCHAR(255) NOT NULL,
                file_size INT NOT NULL,
                mime_type VARCHAR(100) NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        // Garantir que a coluna status seja VARCHAR(50) para aceitar etapas personalizadas
        try {
            $stmtColSt = $pdo->query("SHOW COLUMNS FROM leads WHERE Field = 'status'");
            if ($colRow = $stmtColSt->fetch(PDO::FETCH_ASSOC)) {
                if (stripos($colRow['Type'], 'enum') !== false) {
                    $pdo->exec("ALTER TABLE leads MODIFY COLUMN status VARCHAR(50) DEFAULT 'new'");
                }
            }
        } catch (Throwable $eStatus) {}

        // Criar tabela de colunas do Kanban de Leads
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS lead_kanban_columns (
                id INT AUTO_INCREMENT PRIMARY KEY,
                key_name VARCHAR(50) NOT NULL UNIQUE,
                label VARCHAR(100) NOT NULL,
                color VARCHAR(30) DEFAULT 'blue',
                icon VARCHAR(50) DEFAULT 'circle',
                is_system TINYINT(1) DEFAULT 0,
                is_visible TINYINT(1) DEFAULT 1,
                position INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        // Seed colunas padrão se estiver vazia
        $stmtCount = $pdo->query("SELECT COUNT(*) FROM lead_kanban_columns");
        if ($stmtCount && (int)$stmtCount->fetchColumn() === 0) {
            $defaultLeadCols = [
                ['new', 'Novo', 'blue', 'circle', 1, 1, 1],
                ['contacted', 'Contatado', 'yellow', 'phone', 1, 1, 2],
                ['qualified', 'Qualificado', 'purple', 'check', 1, 1, 3],
                ['proposal', 'Proposta', 'indigo', 'file-invoice', 1, 1, 4],
                ['negotiation', 'Negociação', 'orange', 'handshake', 1, 1, 5],
                ['won', 'Ganho', 'emerald', 'trophy', 1, 1, 6],
                ['lost', 'Perdido', 'rose', 'times-circle', 1, 1, 7]
            ];
            $stmtIns = $pdo->prepare("
                INSERT INTO lead_kanban_columns (key_name, label, color, icon, is_system, is_visible, position)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($defaultLeadCols as $dc) {
                $stmtIns->execute($dc);
            }
        }

        $uploadDir = __DIR__ . '/uploads/leads';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0755, true);
        }
    } catch (Exception $e) {
        error_log("Schema auto-update error in api_leads.php: " . $e->getMessage());
    }
}

function listLeads() {
    global $pdo;
    $status = $_GET['status'] ?? null;
    $search = $_GET['search'] ?? null;
    
    $sql = "SELECT l.*, u.name as assigned_to_name, c.name as converted_client_name
            FROM leads l 
            LEFT JOIN users u ON l.assigned_to = u.id 
            LEFT JOIN clients c ON l.converted_client_id = c.id 
            WHERE 1=1";
    $params = [];
    
    if ($status) {
        $sql .= " AND l.status = ?";
        $params[] = $status;
    }
    
    if ($search) {
        $sql .= " AND (l.name LIKE ? OR l.company_name LIKE ? OR l.email LIKE ?)";
        $term = "%$search%";
        $params[] = $term;
        $params[] = $term;
        $params[] = $term;
    }
    
    $sql .= " ORDER BY l.created_at DESC";
    
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $leads = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Buscar colunas do Kanban de Leads
        $stmtCols = $pdo->query("SELECT * FROM lead_kanban_columns ORDER BY position ASC, id ASC");
        $kanbanColumns = $stmtCols->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true, 
            'leads' => $leads,
            'kanban_columns' => $kanbanColumns
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function getUsers() {
    global $pdo;
    $stmt = $pdo->query("SELECT id, name FROM users WHERE status = 'active' AND role != 'client' ORDER BY name ASC");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['success' => true, 'users' => $users]);
}

function getSources() {
    global $pdo;
    $sources = ['manual', 'site', 'indicacao', 'facebook', 'google', 'outros', 'whatsapp', 'instagram', 'linkedin'];
    
    try {
        $stmt = $pdo->query("SELECT DISTINCT source FROM leads ORDER BY source ASC");
        $dbSources = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        $allSources = array_unique(array_merge($sources, $dbSources));
        sort($allSources);
        $allSources = array_filter($allSources, function($v) { return !empty($v); });
        
        echo json_encode(['success' => true, 'sources' => array_values($allSources)]);
    } catch (Exception $e) {
        echo json_encode(['success' => true, 'sources' => $sources]);
    }
}

function getLead() {
    global $pdo;
    $id = $_GET['id'] ?? 0;
    
    try {
        $stmt = $pdo->prepare("SELECT * FROM leads WHERE id = ?");
        $stmt->execute([$id]);
        $lead = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$lead) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Lead não encontrado']);
            return;
        }
        
        $stmt = $pdo->prepare("SELECT li.*, u.name as user_name FROM lead_interactions li LEFT JOIN users u ON li.user_id = u.id WHERE li.lead_id = ? ORDER BY li.created_at DESC");
        $stmt->execute([$id]);
        $interactions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $lead['interactions'] = $interactions;

        // Fetch files
        $stmt = $pdo->prepare("SELECT lf.*, u.name as uploaded_by_name FROM lead_files lf LEFT JOIN users u ON lf.user_id = u.id WHERE lf.lead_id = ? ORDER BY lf.created_at DESC");
        $stmt->execute([$id]);
        $files = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $lead['files'] = $files;
        
        echo json_encode(['success' => true, 'lead' => $lead]);
    } catch (Exception $e) {
         http_response_code(500);
         echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function createLead() {
    global $pdo, $emailQueue, $renderer;
    
    ini_set('log_errors', 1);
    ini_set('error_log', 'debug_lead_errors.log');

    $data = [];
    if (!empty($_POST)) {
        $data = $_POST;
    } else {
        $input = file_get_contents('php://input');
        if (!empty($input)) {
            $data = json_decode($input, true) ?: [];
        }
    }
    
    if (empty($data['name'])) {
        http_response_code(200);
        echo json_encode(['success' => false, 'message' => 'Nome é obrigatório']);
        return;
    }
    
    try {
        $pdo->beginTransaction();
        
        $sql = "INSERT INTO leads (
            name, company_name, email, website, phone, mobile_phone, 
            status, source, value, notes, assigned_to, 
            address, city, state, country, zip_code, service_type_id,
            created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())";

        $serviceTypeId = !empty($data['service_type_id']) ? $data['service_type_id'] : null;
        $source = !empty($data['source']) ? $data['source'] : 'manual';
        $assignedTo = !empty($data['assigned_to']) ? $data['assigned_to'] : $_SESSION['user_id'];
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $data['name'],
            $data['company_name'] ?? null,
            $data['email'] ?? null,
            $data['website'] ?? null,
            $data['phone'] ?? null,
            $data['mobile_phone'] ?? null,
            $data['status'] ?? 'new',
            $source,
            $data['value'] ?? 0.00,
            $data['notes'] ?? null, 
            $assignedTo,
            $data['address'] ?? null,
            $data['city'] ?? null,
            $data['state'] ?? null,
            $data['country'] ?? 'Brasil',
            $data['zip_code'] ?? null,
            $serviceTypeId
        ]);
        
        $leadId = $pdo->lastInsertId();
        
        // Initial Note
        if (!empty($data['notes'])) {
            try {
                $stmt = $pdo->prepare("INSERT INTO lead_interactions (lead_id, user_id, type, description, created_at) VALUES (?, ?, 'note', 'Lead criado com descrição inicial.', NOW())");
                $stmt->execute([$leadId, $_SESSION['user_id']]);
            } catch (Exception $e) {
                // Ignore
            }
        }

        // Save uploaded files if present
        $uploadedFiles = saveUploadedFiles($pdo, $leadId, $_SESSION['user_id']);
        
        $pdo->commit();
        
        // Notifications (Isolated)
        try {
            $stmt = $pdo->query("SELECT id, email FROM users WHERE role IN ('admin','manager') AND status = 'active'");
            $admins = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            foreach ($admins as $admin) {
                @sendNotification($admin['id'], 'Novo Lead', "Lead {$data['name']} criado por {$_SESSION['user_name']}", 'info', '/leads.php?id=' . $leadId);
            }
            
            $stmt = $pdo->prepare("SELECT id, subject, body_html FROM email_templates WHERE template_key = 'lead_new_admin'");
            $stmt->execute();
            $tpl = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($tpl) {
                $context = [
                    'name' => $data['name'],
                    'email' => $data['email'] ?? 'N/A', 
                    'source' => $source,
                    'value' => $data['value'] ?? '0.00',
                    'app_url' => 'https://painel.3pixeldesign.com.br'
                ];
                
                try {
                    $renderResult = $renderer->render($tpl, $context);
                    foreach ($admins as $admin) {
                        if (!empty($admin['email'])) {
                            $emailQueue->enqueue([
                                'template_id' => $tpl['id'],
                                'to' => [$admin['email']],
                                'subject' => $renderResult['subject'],
                                'html' => $renderResult['html']
                            ]);
                        }
                    }
                } catch (Exception $e) {
                    error_log("Render/Queue Error: " . $e->getMessage());
                }
            }
            
        } catch (Exception $e) {
            error_log("Notification Error: " . $e->getMessage());
        }
        
        echo json_encode([
            'success' => true, 
            'lead_id' => $leadId, 
            'files_count' => count($uploadedFiles),
            'message' => 'Lead criado com sucesso'
        ]);
        
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Create Lead Error: " . $e->getMessage());
        file_put_contents('debug_lead_error.txt', date('Y-m-d H:i:s') . ' ' . $e->getMessage() . "\n", FILE_APPEND);
        
        http_response_code(200);
        echo json_encode(['success' => false, 'message' => 'Erro ao criar: ' . $e->getMessage()]);
    }
}

function updateLead() {
    global $pdo;
    $data = [];
    if (!empty($_POST)) {
        $data = $_POST;
    } else {
        $input = file_get_contents('php://input');
        if (!empty($input)) {
            $data = json_decode($input, true) ?: [];
        }
    }
    
    $id = $data['id'] ?? 0;
    
    if (!$id) {
        http_response_code(200);
        echo json_encode(['success' => false, 'message' => 'ID inválido']);
        return;
    }
    
    try {
        $stmt = $pdo->prepare("SELECT status, assigned_to FROM leads WHERE id = ?");
        $stmt->execute([$id]);
        $currentLead = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $allowedFields = [
            'name', 'company_name', 'email', 'website', 
            'phone', 'mobile_phone', 'status', 'source', 'value', 'notes', 
            'assigned_to', 'address', 'city', 'state', 'country', 'zip_code', 'service_type_id',
            'cpf_cnpj'
        ];
        
        $fields = [];
        $params = [];
        
        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $data)) {
                $fields[] = "$field = ?";
                $params[] = $data[$field];
            }
        }
        
        if (!empty($fields)) {
            $params[] = $id;
            $sql = "UPDATE leads SET " . implode(', ', $fields) . ", updated_at = NOW() WHERE id = ?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        }

        // Process uploaded files if any
        $uploadedFiles = saveUploadedFiles($pdo, $id, $_SESSION['user_id']);
        
        // Logging Status Change
        if ($currentLead && isset($data['status']) && $data['status'] !== $currentLead['status']) {
            try {
                $stmt = $pdo->prepare("INSERT INTO lead_interactions (lead_id, user_id, type, description, created_at) VALUES (?, ?, 'status', ?, NOW())");
                $desc = "Status alterado de '{$currentLead['status']}' para '{$data['status']}'";
                $stmt->execute([$id, $_SESSION['user_id'], $desc]);
            } catch (Exception $e) {}
        }
        
        echo json_encode([
            'success' => true, 
            'files_count' => count($uploadedFiles),
            'message' => 'Lead atualizado com sucesso'
        ]);
        
    } catch (Exception $e) {
        http_response_code(200);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function deleteLead() {
    global $pdo;
    $data = json_decode(file_get_contents('php://input'), true);
    $id = $data['id'] ?? 0;
    
    try {
        // Delete attached physical files first
        $stmt = $pdo->prepare("SELECT file_path FROM lead_files WHERE lead_id = ?");
        $stmt->execute([$id]);
        $files = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($files as $f) {
            $full = __DIR__ . '/' . $f['file_path'];
            if (file_exists($full)) {
                @unlink($full);
            }
        }

        $stmt = $pdo->prepare("DELETE FROM leads WHERE id = ?");
        $stmt->execute([$id]);
        echo json_encode(['success' => true, 'message' => 'Lead excluído']);
    } catch (Exception $e) {
        http_response_code(200);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function addInteraction() {
    global $pdo;
    $data = json_decode(file_get_contents('php://input'), true);
    
    if (empty($data['lead_id']) || empty($data['description'])) {
        http_response_code(200);
        echo json_encode(['success' => false, 'message' => 'Dados incompletos']);
        return;
    }
    
    try {
        $stmt = $pdo->prepare("INSERT INTO lead_interactions (lead_id, user_id, type, description, created_at) VALUES (?, ?, ?, ?, NOW())");
        $stmt->execute([
            $data['lead_id'],
            $_SESSION['user_id'],
            $data['type'] ?? 'note',
            $data['description']
        ]);
        
        echo json_encode(['success' => true, 'message' => 'Interação registrada']);
    } catch (Exception $e) {
        http_response_code(200);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function uploadFile() {
    global $pdo;
    $leadId = (int)($_POST['lead_id'] ?? 0);
    
    if (!$leadId) {
        echo json_encode(['success' => false, 'message' => 'Lead ID inválido']);
        return;
    }
    
    $uploaded = saveUploadedFiles($pdo, $leadId, $_SESSION['user_id']);
    if (empty($uploaded)) {
        echo json_encode(['success' => false, 'message' => 'Nenhum arquivo válido enviado']);
        return;
    }
    
    echo json_encode([
        'success' => true,
        'message' => count($uploaded) . ' arquivo(s) enviado(s) com sucesso',
        'files' => $uploaded
    ]);
}

function listFiles() {
    global $pdo;
    $leadId = (int)($_GET['lead_id'] ?? 0);
    
    try {
        $stmt = $pdo->prepare("SELECT lf.*, u.name as uploaded_by_name FROM lead_files lf LEFT JOIN users u ON lf.user_id = u.id WHERE lf.lead_id = ? ORDER BY lf.created_at DESC");
        $stmt->execute([$leadId]);
        $files = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo json_encode(['success' => true, 'files' => $files]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function deleteFile() {
    global $pdo;
    $data = json_decode(file_get_contents('php://input'), true);
    $fileId = (int)($data['file_id'] ?? 0);
    
    if (!$fileId) {
        echo json_encode(['success' => false, 'message' => 'ID de arquivo inválido']);
        return;
    }
    
    try {
        $stmt = $pdo->prepare("SELECT * FROM lead_files WHERE id = ?");
        $stmt->execute([$fileId]);
        $file = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$file) {
            echo json_encode(['success' => false, 'message' => 'Arquivo não encontrado']);
            return;
        }
        
        $fullPath = __DIR__ . '/' . $file['file_path'];
        if (file_exists($fullPath)) {
            @unlink($fullPath);
        }
        
        $stmt = $pdo->prepare("DELETE FROM lead_files WHERE id = ?");
        $stmt->execute([$fileId]);
        
        echo json_encode(['success' => true, 'message' => 'Arquivo excluído com sucesso']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function saveUploadedFiles($pdo, $leadId, $userId) {
    if (empty($_FILES['files']) && empty($_FILES['file'])) {
        return [];
    }

    if (empty($_FILES['files']) && !empty($_FILES['file'])) {
        $_FILES['files'] = [
            'name' => [$_FILES['file']['name']],
            'type' => [$_FILES['file']['type']],
            'tmp_name' => [$_FILES['file']['tmp_name']],
            'error' => [$_FILES['file']['error']],
            'size' => [$_FILES['file']['size']],
        ];
    }

    $uploadDir = __DIR__ . '/uploads/leads';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }

    $savedFiles = [];
    $names = $_FILES['files']['name'];
    $tmpNames = $_FILES['files']['tmp_name'];
    $errors = $_FILES['files']['error'];
    $sizes = $_FILES['files']['size'];
    $types = $_FILES['files']['type'];

    if (is_array($names)) {
        $count = count($names);
        for ($i = 0; $i < $count; $i++) {
            if ($errors[$i] === UPLOAD_ERR_OK && $sizes[$i] > 0) {
                $origName = basename($names[$i]);
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                
                $allowed = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'txt', 'xls', 'xlsx', 'zip', 'rar', 'csv'];
                if (!in_array($ext, $allowed)) {
                    continue;
                }

                $newFilename = uniqid('lead_' . $leadId . '_') . '.' . $ext;
                $targetPath = $uploadDir . '/' . $newFilename;
                $relativePath = 'uploads/leads/' . $newFilename;

                if (move_uploaded_file($tmpNames[$i], $targetPath)) {
                    $stmt = $pdo->prepare("
                        INSERT INTO lead_files (lead_id, user_id, filename, original_filename, file_path, file_size, mime_type, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                    ");
                    $stmt->execute([
                        $leadId,
                        $userId,
                        $newFilename,
                        $origName,
                        $relativePath,
                        $sizes[$i],
                        $types[$i] ?? null
                    ]);
                    $savedFiles[] = [
                        'id' => $pdo->lastInsertId(),
                        'filename' => $newFilename,
                        'original_filename' => $origName,
                        'file_path' => $relativePath,
                        'file_size' => $sizes[$i]
                    ];
                }
            }
        }
    }

    return $savedFiles;
}

function getStats() {
    global $pdo;
    
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM leads");
        $total = $stmt->fetchColumn();
        
        $stmt = $pdo->query("SELECT COUNT(*) FROM leads WHERE status NOT IN ('won', 'lost')");
        $active = $stmt->fetchColumn();
        
        $stmt = $pdo->query("SELECT COUNT(*) FROM leads WHERE status = 'won'");
        $won = $stmt->fetchColumn();

        $stmt = $pdo->query("SELECT SUM(value) FROM leads WHERE status NOT IN ('won', 'lost')");
        $pipelineValue = $stmt->fetchColumn() ?: 0.00;
        
        $conversionRate = $total > 0 ? ($won / $total) * 100 : 0;
        
        echo json_encode([
            'success' => true,
            'stats' => [
                'total' => $total,
                'active' => $active,
                'won' => $won,
                'pipeline_value' => (float)$pipelineValue,
                'conversion_rate' => round($conversionRate, 1)
            ]
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

// ==========================================
// FUNÇÕES DE GERENCIAMENTO DE COLUNAS DO FUNIL DE LEADS
// ==========================================

function getKanbanColumns() {
    global $pdo;
    try {
        $stmt = $pdo->query("SELECT * FROM lead_kanban_columns ORDER BY position ASC, id ASC");
        $cols = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'columns' => $cols]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function toggleKanbanColumnVisibility() {
    global $pdo;
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?: $_POST;
    $keyName = trim($data['key_name'] ?? '');
    $isVisible = isset($data['is_visible']) ? (int)$data['is_visible'] : 1;

    if (empty($keyName)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Identificador da coluna é obrigatório']);
        return;
    }

    try {
        $stmt = $pdo->prepare("UPDATE lead_kanban_columns SET is_visible = ? WHERE key_name = ?");
        $stmt->execute([$isVisible, $keyName]);

        echo json_encode(['success' => true, 'message' => 'Visibilidade da coluna atualizada']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function createKanbanColumn() {
    global $pdo;
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?: $_POST;
    $label = trim($data['label'] ?? '');
    $color = trim($data['color'] ?? 'blue');
    $icon = trim($data['icon'] ?? 'circle');

    if (empty($label)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'O nome da coluna é obrigatório']);
        return;
    }

    // Gerar key_name único
    $clean = preg_replace('~[^\pL\d]+~u', '_', $label);
    if (function_exists('iconv')) {
        $clean = iconv('utf-8', 'us-ascii//TRANSLIT', $clean);
    }
    $clean = strtolower(preg_replace('~[^-\w]+~', '', $clean));
    $clean = trim($clean, '_');
    if (empty($clean)) {
        $clean = 'col_' . time();
    }

    $baseKey = substr($clean, 0, 35);
    $keyName = $baseKey;
    $counter = 1;
    while (true) {
        $stmtCheck = $pdo->prepare("SELECT id FROM lead_kanban_columns WHERE key_name = ?");
        $stmtCheck->execute([$keyName]);
        if (!$stmtCheck->fetch()) {
            break;
        }
        $counter++;
        $keyName = $baseKey . '_' . $counter;
    }

    try {
        $stmtPos = $pdo->query("SELECT COALESCE(MAX(position), 0) + 1 FROM lead_kanban_columns");
        $nextPos = (int)$stmtPos->fetchColumn();

        $stmt = $pdo->prepare("
            INSERT INTO lead_kanban_columns (key_name, label, color, icon, is_system, is_visible, position, created_at)
            VALUES (?, ?, ?, ?, 0, 1, ?, NOW())
        ");
        $stmt->execute([$keyName, $label, $color, $icon, $nextPos]);
        $newId = $pdo->lastInsertId();

        echo json_encode([
            'success' => true,
            'message' => 'Coluna criada com sucesso',
            'column' => [
                'id' => (int)$newId,
                'key_name' => $keyName,
                'label' => $label,
                'color' => $color,
                'icon' => $icon,
                'is_system' => 0,
                'is_visible' => 1,
                'position' => $nextPos
            ]
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function updateKanbanColumn() {
    global $pdo;
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?: $_POST;
    $keyName = trim($data['key_name'] ?? '');
    $label = trim($data['label'] ?? '');
    $color = trim($data['color'] ?? 'blue');

    if (empty($keyName) || empty($label)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Dados incompletos']);
        return;
    }

    try {
        $stmt = $pdo->prepare("UPDATE lead_kanban_columns SET label = ?, color = ? WHERE key_name = ?");
        $stmt->execute([$label, $color, $keyName]);

        echo json_encode(['success' => true, 'message' => 'Coluna atualizada com sucesso']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function deleteKanbanColumn() {
    global $pdo;
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?: $_POST;
    $keyName = trim($data['key_name'] ?? '');
    $fallbackStatus = trim($data['fallback_status'] ?? 'new');

    if (empty($keyName)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Identificador da coluna é obrigatório']);
        return;
    }

    try {
        // Verificar se é coluna de sistema
        $stmtCol = $pdo->prepare("SELECT * FROM lead_kanban_columns WHERE key_name = ?");
        $stmtCol->execute([$keyName]);
        $col = $stmtCol->fetch(PDO::FETCH_ASSOC);

        if (!$col) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Coluna não encontrada']);
            return;
        }

        // Garantir que reste pelo menos 1 coluna no funil
        $totalCols = (int)$pdo->query("SELECT COUNT(*) FROM lead_kanban_columns")->fetchColumn();
        if ($totalCols <= 1) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'O funil precisa ter pelo menos uma coluna ativa.']);
            return;
        }

        // Garantir fallbackStatus válido (diferente da coluna excluída)
        if ($fallbackStatus === $keyName || empty($fallbackStatus)) {
            $stFb = $pdo->prepare("SELECT key_name FROM lead_kanban_columns WHERE key_name <> ? ORDER BY position ASC, id ASC LIMIT 1");
            $stFb->execute([$keyName]);
            $fallbackStatus = $stFb->fetchColumn() ?: 'new';
        }

        // Mover leads existentes para fallbackStatus
        $stmtMove = $pdo->prepare("UPDATE leads SET status = ? WHERE status = ?");
        $stmtMove->execute([$fallbackStatus, $keyName]);
        $movedCount = $stmtMove->rowCount();

        // Deletar coluna
        $stmtDel = $pdo->prepare("DELETE FROM lead_kanban_columns WHERE key_name = ?");
        $stmtDel->execute([$keyName]);

        echo json_encode([
            'success' => true, 
            'message' => 'Coluna excluída com sucesso',
            'moved_leads' => $movedCount
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function reorderKanbanColumns() {
    global $pdo;
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?: $_POST;
    $order = $data['order'] ?? [];

    if (is_array($order)) {
        try {
            $stmt = $pdo->prepare("UPDATE lead_kanban_columns SET position = ? WHERE key_name = ?");
            foreach ($order as $pos => $kName) {
                $stmt->execute([$pos + 1, $kName]);
            }
        } catch (Exception $e) {}
    }

    echo json_encode(['success' => true, 'message' => 'Ordem salva com sucesso']);
}
