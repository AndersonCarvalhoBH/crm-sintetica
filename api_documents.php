<?php
header('Content-Type: application/json; charset=utf-8');
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

require_once __DIR__ . '/config/database.php';
// Mail Helper? Later.

try {
    $pdo = Database::getInstance()->getConnection();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Conexão DB falhou']);
    exit;
}

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'list':
        listDocuments();
        break;
    case 'list_templates':
        listTemplates();
        break;
    case 'create':
        createDocument();
        break;
    case 'get':
        getDocument();
        break;
    case 'update':
        updateDocument();
        break;
    case 'delete':
        deleteDocument();
        break;
    case 'search_leads_clients':
        searchLeadsClients();
        break;
    case 'get_target_email':
        getTargetEmail();
        break;
    case 'send_email':
        sendEmail();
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

function listDocuments() {
    global $pdo;
    $type = $_GET['type'] ?? 'proposal';
    $search = trim($_GET['search'] ?? '');
    $leadId = $_GET['lead_id'] ?? null;
    $clientId = $_GET['client_id'] ?? null;
    $statusFilter = strtolower(trim($_GET['status'] ?? ''));

    $docs = [];

    // 1. Documents table
    $sql1 = "SELECT d.id, d.title, d.type, d.status, d.value, d.created_at, d.hash, 
                    c.name as client_name, c.id as client_id,
                    l.name as lead_name, l.id as lead_id,
                    NULL as project_id, NULL as project_name,
                    'documents' as source
             FROM documents d
             LEFT JOIN clients c ON d.client_id = c.id
             LEFT JOIN leads l ON d.lead_id = l.id
             WHERE 1=1";
    $params1 = [];

    if ($type) {
        $sql1 .= " AND d.type = ?";
        $params1[] = $type;
    }

    if ($leadId) {
        $sql1 .= " AND d.lead_id = ?";
        $params1[] = $leadId;
    }

    if ($clientId) {
        $sql1 .= " AND d.client_id = ?";
        $params1[] = $clientId;
    }
    
    if ($search !== '') {
        $sql1 .= " AND (d.title LIKE ? OR c.name LIKE ? OR l.name LIKE ?)";
        $term = "%$search%";
        $params1[] = $term;
        $params1[] = $term;
        $params1[] = $term;
    }

    try {
        $stmt1 = $pdo->prepare($sql1);
        $stmt1->execute($params1);
        $rows1 = $stmt1->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows1 as $row) {
            $row['target_name'] = $row['client_name'] ?? $row['lead_name'] ?? 'Sem Nome';
            $row['target_type'] = $row['client_id'] ? 'client' : ($row['lead_id'] ? 'lead' : 'unknown');
            $row['value'] = (float)($row['value'] ?? 0);
            $row['status'] = strtolower($row['status'] ?? 'draft');
            if ($row['status'] === 'signed') $row['status'] = 'accepted';
            $row['edit_url'] = 'document_edit.php?id=' . $row['id'];
            $docs[] = $row;
        }
    } catch (Exception $e) {
        // Fallback or ignore table read error
    }

    // 2. Project Proposals table (proposals created in client/project sheets)
    if (($type === '' || $type === 'proposal') && !$leadId) {
        $sql2 = "SELECT pr.id, pr.title, 'proposal' as type, LOWER(pr.status) as status, pr.amount as value, pr.created_at, pr.hash,
                        c.name as client_name, c.id as client_id,
                        NULL as lead_name, NULL as lead_id,
                        p.id as project_id, p.name as project_name,
                        'project_proposals' as source
                 FROM project_proposals pr
                 INNER JOIN projects p ON pr.project_id = p.id
                 LEFT JOIN clients c ON p.client_id = c.id
                 WHERE 1=1";
        $params2 = [];

        if ($clientId) {
            $sql2 .= " AND (c.id = ? OR p.client_id = ?)";
            $params2[] = $clientId;
            $params2[] = $clientId;
        }

        if ($search !== '') {
            $sql2 .= " AND (pr.title LIKE ? OR c.name LIKE ? OR p.name LIKE ?)";
            $term = "%$search%";
            $params2[] = $term;
            $params2[] = $term;
            $params2[] = $term;
        }

        try {
            $stmt2 = $pdo->prepare($sql2);
            $stmt2->execute($params2);
            $rows2 = $stmt2->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows2 as $row) {
                $row['target_name'] = $row['client_name'] ?? 'Cliente Desconhecido';
                $row['target_type'] = 'client';
                $row['value'] = (float)($row['value'] ?? 0);
                $row['status'] = strtolower($row['status'] ?? 'draft');
                if ($row['status'] === 'signed') $row['status'] = 'accepted';
                $row['edit_url'] = 'document_editor.php?id=' . $row['id'] . '&type=PROPOSAL';
                $docs[] = $row;
            }
        } catch (Exception $e) {
            // Silently continue if project_proposals fails
        }
    }

    // Backend status filter if explicitly supplied
    if ($statusFilter !== '') {
        $docs = array_values(array_filter($docs, function($d) use ($statusFilter) {
            return $d['status'] === $statusFilter;
        }));
    }

    // Sort by created_at DESC
    usort($docs, function($a, $b) {
        return strtotime($b['created_at']) - strtotime($a['created_at']);
    });

    // Buscar colunas do Kanban de Propostas
    checkProposalKanbanSchema();
    $kanbanColumns = [];
    try {
        $stmtCols = $pdo->query("SELECT * FROM proposal_kanban_columns ORDER BY position ASC, id ASC");
        if ($stmtCols) {
            $kanbanColumns = $stmtCols->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Exception $e) {}
    
    echo json_encode([
        'success' => true, 
        'documents' => $docs,
        'kanban_columns' => $kanbanColumns
    ]);
}

function listTemplates() {
    global $pdo;
    $type = $_GET['type'] ?? 'proposal';
    
    $stmt = $pdo->prepare("SELECT id, name FROM document_templates WHERE type = ? ORDER BY name ASC");
    $stmt->execute([$type]);
    $templates = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode(['success' => true, 'templates' => $templates]);
}

function createDocument() {
    global $pdo;
    $data = json_decode(file_get_contents('php://input'), true);
    
    $type = $data['type'] ?? 'proposal';
    $templateId = $data['template_id'] ?? 0;
    
    $targetType = $data['target_type']; // 'client' or 'lead'
    $targetId = $data['target_id'];
    
    if (!$targetType || !$targetId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Dados incompletos']);
        return;
    }
    
    // Fetch Template
    $tpl = null;
    if ($templateId > 0) {
        $stmt = $pdo->prepare("SELECT * FROM document_templates WHERE id = ?");
        $stmt->execute([$templateId]);
        $tpl = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    if (!$tpl) {
        // Fallback Default
        $tpl = [
            'name' => 'Documento Padrão',
            'content' => '
                <h1 style="text-align: center;">Proposta Comercial</h1>
                <p><strong>Cliente:</strong> {{client_name}}</p>
                <p><strong>Data:</strong> {{date}}</p>
                <hr>
                <p>Prezado(a),</p>
                <p>Segue proposta conforme solicitado.</p>
                <h3>Valor Total: R$ {{total_value}}</h3>
                <p>Validade: {{valid_until}}</p>
            ',
            'type' => $type
        ];
    }

    // Fetch Target Data
    $targetName = "N/A";
    $targetValue = 0.00;
    
    if ($targetType === 'client') {
        $stmt = $pdo->prepare("SELECT name FROM clients WHERE id = ?");
        $stmt->execute([$targetId]);
        $client = $stmt->fetch();
        $targetName = $client['name'] ?? 'Cliente Desconhecido';
    } else { // lead
        $stmt = $pdo->prepare("SELECT name, value FROM leads WHERE id = ?");
        $stmt->execute([$targetId]);
        $lead = $stmt->fetch();
        $targetName = $lead['name'] ?? 'Lead Desconhecido';
        $targetValue = $lead['value'] ?? 0.00;
    }

    // Prepare Content (Variable substitution)
    $content = $tpl['content'];
    $valFormatted = number_format($targetValue, 2, ',', '.');
    $validDate = date('d/m/Y', strtotime('+15 days')); // Default validity
    $formattedTitle = $tpl['name'] . " - " . $targetName;

    // Common Replacements
    $replacements = [
        '{{client_name}}' => $targetName,
        '{{lead_name}}' => $targetName,
        '{{name}}' => $targetName,
        '{{value}}' => $valFormatted,
        '{{total_value}}' => $valFormatted,
        '{{project_name}}' => $formattedTitle, // Assuming title as project name context
        '{{title}}' => $formattedTitle,
        '{{created_at}}' => date('d/m/Y'),
        '{{date}}' => date('d/m/Y'),
        '{{valid_until}}' => $validDate
    ];
    
    foreach ($replacements as $key => $val) {
        $content = str_replace($key, $val, $content);
    }
    
    // Insert
    $title = $formattedTitle;
    $hash = bin2hex(random_bytes(16)); // Secure hash 
    
    $sql = "INSERT INTO documents (
        type, client_id, lead_id, title, status, content, value, valid_until, hash, created_at
    ) VALUES (?, ?, ?, ?, 'draft', ?, ?, ?, ?, NOW())";
    
    $clientId = ($targetType === 'client') ? $targetId : null;
    $leadId = ($targetType === 'lead') ? $targetId : null;
    
    $validSqlDate = date('Y-m-d', strtotime('+15 days'));
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        $type,
        $clientId,
        $leadId,
        $title,
        $content,
        $targetValue,
        $validSqlDate,
        $hash
    ]);
    
    echo json_encode(['success' => true, 'id' => $pdo->lastInsertId(), 'message' => 'Documento criado']);
}

function getDocument() {
    global $pdo;
    $id = $_GET['id'] ?? 0;
    
    $stmt = $pdo->prepare("SELECT * FROM documents WHERE id = ?");
    $stmt->execute([$id]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$doc) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Documento não encontrado']);
        return;
    }
    
    echo json_encode(['success' => true, 'document' => $doc]);
}

function updateDocument() {
    global $pdo;
    $data = json_decode(file_get_contents('php://input'), true);
    $id = $data['id'] ?? 0;
    $source = $data['source'] ?? '';
    
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ID inválido']);
        return;
    }

    if ($source === 'project_proposals') {
        $fields = [];
        $params = [];
        if (isset($data['title'])) {
            $fields[] = "title = ?";
            $params[] = $data['title'];
        }
        if (isset($data['value']) || isset($data['amount'])) {
            $fields[] = "amount = ?";
            $params[] = (float)($data['value'] ?? $data['amount']);
        }
        if (isset($data['status'])) {
            $statusUpper = strtoupper($data['status']);
            $fields[] = "status = ?";
            $params[] = $statusUpper;
            if ($statusUpper === 'ACCEPTED') {
                $fields[] = "accepted_at = NOW()";
            }
        }
        if (empty($fields)) {
            echo json_encode(['success' => true, 'message' => 'Nada para atualizar']);
            return;
        }
        $params[] = $id;
        $sql = "UPDATE project_proposals SET " . implode(', ', $fields) . ", updated_at = NOW() WHERE id = ?";
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        } catch (Exception $e) {
            $sqlNoUp = "UPDATE project_proposals SET " . implode(', ', $fields) . " WHERE id = ?";
            $stmt = $pdo->prepare($sqlNoUp);
            $stmt->execute($params);
        }
        echo json_encode(['success' => true, 'message' => 'Proposta atualizada']);
        return;
    }
    
    // Allowed fields for documents
    $allowed = ['title', 'content', 'value', 'status', 'valid_until'];
    $fields = [];
    $params = [];
    
    foreach ($allowed as $field) {
        if (array_key_exists($field, $data)) {
            $fields[] = "$field = ?";
            $val = $data[$field];
            if ($field === 'status') {
                $val = strtolower($val);
            }
            $params[] = $val;
        }
    }
    
    if (empty($fields)) {
        echo json_encode(['success' => true, 'message' => 'Nada para atualizar']);
        return;
    }
    
    $params[] = $id;
    $sql = "UPDATE documents SET " . implode(', ', $fields) . ", updated_at = NOW() WHERE id = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    
    echo json_encode(['success' => true, 'message' => 'Documento salvo']);
}

function deleteDocument() {
    global $pdo;
    $data = json_decode(file_get_contents('php://input'), true);
    $id = $data['id'] ?? 0;
    $source = $data['source'] ?? '';
    
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ID inválido']);
        return;
    }

    if ($source === 'project_proposals') {
        $stmt = $pdo->prepare("DELETE FROM project_proposals WHERE id = ?");
        $stmt->execute([$id]);
        echo json_encode(['success' => true, 'message' => 'Proposta excluída']);
        return;
    }

    $stmt = $pdo->prepare("DELETE FROM documents WHERE id = ?");
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0 && $source !== 'documents') {
        $stmt2 = $pdo->prepare("DELETE FROM project_proposals WHERE id = ?");
        $stmt2->execute([$id]);
    }
    
    echo json_encode(['success' => true, 'message' => 'Documento excluído']);
}

function searchLeadsClients() {
    global $pdo;
    $term = $_GET['term'] ?? '';
    
    if (strlen($term) < 2) {
        echo json_encode([]);
        return;
    }
    
    $results = [];
    
    // Search Clients
    $stmt = $pdo->prepare("SELECT id, name, 'client' as type FROM clients WHERE name LIKE ? LIMIT 5");
    $stmt->execute(["%$term%"]);
    $clients = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Search Leads
    $stmt = $pdo->prepare("SELECT id, name, 'lead' as type FROM leads WHERE name LIKE ? LIMIT 5");
    $stmt->execute(["%$term%"]);
    $leads = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $merged = array_merge($clients, $leads);
    echo json_encode($merged); 
}

function getTargetEmail() {
    global $pdo;
    $id = $_GET['id'] ?? 0;
    $source = $_GET['source'] ?? '';
    
    $email = '';
    if ($source === 'project_proposals') {
        $stmt = $pdo->prepare("SELECT c.email 
                                FROM project_proposals pr 
                                JOIN projects p ON pr.project_id = p.id 
                                JOIN clients c ON p.client_id = c.id 
                                WHERE pr.id = ?");
        $stmt->execute([$id]);
        $email = $stmt->fetchColumn() ?: '';
    } else {
        $stmt = $pdo->prepare("SELECT client_id, lead_id FROM documents WHERE id = ?");
        $stmt->execute([$id]);
        $doc = $stmt->fetch();
        
        if ($doc && !empty($doc['client_id'])) {
            $stmt = $pdo->prepare("SELECT email FROM clients WHERE id = ?");
            $stmt->execute([$doc['client_id']]);
            $email = $stmt->fetchColumn() ?: '';
        } elseif ($doc && !empty($doc['lead_id'])) {
            $stmt = $pdo->prepare("SELECT email FROM leads WHERE id = ?");
            $stmt->execute([$doc['lead_id']]);
            $email = $stmt->fetchColumn() ?: '';
        }

        // If not found in documents, check project_proposals as fallback
        if (!$email && !$source) {
            $stmtPr = $pdo->prepare("SELECT c.email 
                                    FROM project_proposals pr 
                                    JOIN projects p ON pr.project_id = p.id 
                                    JOIN clients c ON p.client_id = c.id 
                                    WHERE pr.id = ?");
            $stmtPr->execute([$id]);
            $email = $stmtPr->fetchColumn() ?: '';
        }
    }
    
    echo json_encode(['success' => true, 'email' => $email]);
}

function sendEmail() {
    require_once __DIR__ . '/classes/MailSender.php';
    
    $data = json_decode(file_get_contents('php://input'), true);
    $recipient = $data['email'] ?? '';
    $link = $data['link'] ?? '';
    $id = $data['id'] ?? 0;
    $source = $data['source'] ?? '';
    
    if (!$recipient || !$link) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Email e link são obrigatórios']);
        return;
    }
    
    global $pdo;
    $docTitle = 'Proposta Comercial';
    $typeLabel = 'Proposta';

    if ($source === 'project_proposals') {
        $stmt = $pdo->prepare("SELECT title FROM project_proposals WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row && !empty($row['title'])) $docTitle = $row['title'];
    } else {
        $stmt = $pdo->prepare("SELECT title, type FROM documents WHERE id = ?");
        $stmt->execute([$id]);
        $doc = $stmt->fetch();
        if ($doc) {
            $docTitle = $doc['title'] ?? 'Proposta Comercial';
            $typeLabel = ($doc['type'] === 'proposal') ? 'Proposta' : 'Contrato';
        } else {
            // Check project_proposals
            $stmtPr = $pdo->prepare("SELECT title FROM project_proposals WHERE id = ?");
            $stmtPr->execute([$id]);
            $rowPr = $stmtPr->fetch();
            if ($rowPr && !empty($rowPr['title'])) {
                $docTitle = $rowPr['title'];
                $source = 'project_proposals';
            }
        }
    }
    
    $subject = "$typeLabel: " . $docTitle;
    $html = "
    <h2>Olá,</h2>
    <p>Segue o link para visualizar sua $typeLabel:</p>
    <p><a href='$link' style='background:#2563eb;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;'>Visualizar $typeLabel</a></p>
    <p>Ou acesse: $link</p>
    <p>Atenciosamente,<br>Equipe 3Pixel Designer</p>
    ";

    try {
        $mailer = new MailSender();
        $mailer->send([
            'to' => $recipient,
            'subject' => $subject,
            'html' => $html
        ]);
        
        // Update status to 'sent' if draft
        if ($source === 'project_proposals') {
            $stmt = $pdo->prepare("UPDATE project_proposals SET status = 'SENT' WHERE id = ? AND status = 'DRAFT'");
            $stmt->execute([$id]);
        } else {
            $stmt = $pdo->prepare("UPDATE documents SET status = 'sent' WHERE id = ? AND status = 'draft'");
            $stmt->execute([$id]);
        }
        
        echo json_encode(['success' => true, 'message' => 'Email enviado com sucesso']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao enviar: ' . $e->getMessage()]);
    }
}

function checkProposalKanbanSchema() {
    global $pdo;
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS proposal_kanban_columns (
                id INT AUTO_INCREMENT PRIMARY KEY,
                key_name VARCHAR(50) NOT NULL UNIQUE,
                label VARCHAR(100) NOT NULL,
                color VARCHAR(30) DEFAULT 'blue',
                icon VARCHAR(50) DEFAULT 'file-contract',
                is_system TINYINT(1) DEFAULT 0,
                is_visible TINYINT(1) DEFAULT 1,
                position INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        $stmtCount = $pdo->query("SELECT COUNT(*) FROM proposal_kanban_columns");
        if ($stmtCount && (int)$stmtCount->fetchColumn() === 0) {
            $defaultProposalCols = [
                ['draft', 'Rascunho', 'slate', 'pen', 1, 1, 1],
                ['sent', 'Enviada', 'blue', 'paper-plane', 1, 1, 2],
                ['accepted', 'Aceita', 'emerald', 'check-circle', 1, 1, 3],
                ['rejected', 'Recusada', 'rose', 'times-circle', 1, 1, 4]
            ];
            $stmtIns = $pdo->prepare("
                INSERT INTO proposal_kanban_columns (key_name, label, color, icon, is_system, is_visible, position)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($defaultProposalCols as $dc) {
                $stmtIns->execute($dc);
            }
        }
    } catch (Exception $e) {
        error_log("Schema auto-update error in api_documents.php: " . $e->getMessage());
    }
}

function getKanbanColumns() {
    global $pdo;
    checkProposalKanbanSchema();
    try {
        $stmt = $pdo->query("SELECT * FROM proposal_kanban_columns ORDER BY position ASC, id ASC");
        $cols = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'columns' => $cols]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function toggleKanbanColumnVisibility() {
    global $pdo;
    checkProposalKanbanSchema();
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
        $stmt = $pdo->prepare("UPDATE proposal_kanban_columns SET is_visible = ? WHERE key_name = ?");
        $stmt->execute([$isVisible, $keyName]);

        echo json_encode(['success' => true, 'message' => 'Visibilidade da coluna atualizada']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function createKanbanColumn() {
    global $pdo;
    checkProposalKanbanSchema();
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?: $_POST;
    $label = trim($data['label'] ?? '');
    $color = trim($data['color'] ?? 'blue');
    $icon = trim($data['icon'] ?? 'file-contract');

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
        $stmtCheck = $pdo->prepare("SELECT id FROM proposal_kanban_columns WHERE key_name = ?");
        $stmtCheck->execute([$keyName]);
        if (!$stmtCheck->fetch()) {
            break;
        }
        $counter++;
        $keyName = $baseKey . '_' . $counter;
    }

    try {
        $stmtPos = $pdo->query("SELECT COALESCE(MAX(position), 0) + 1 FROM proposal_kanban_columns");
        $nextPos = (int)$stmtPos->fetchColumn();

        $stmt = $pdo->prepare("
            INSERT INTO proposal_kanban_columns (key_name, label, color, icon, is_system, is_visible, position, created_at)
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
    checkProposalKanbanSchema();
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
        $stmt = $pdo->prepare("UPDATE proposal_kanban_columns SET label = ?, color = ? WHERE key_name = ?");
        $stmt->execute([$label, $color, $keyName]);

        echo json_encode(['success' => true, 'message' => 'Coluna atualizada com sucesso']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function deleteKanbanColumn() {
    global $pdo;
    checkProposalKanbanSchema();
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?: $_POST;
    $keyName = trim($data['key_name'] ?? '');
    $fallbackStatus = trim($data['fallback_status'] ?? 'draft');

    if (empty($keyName)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Identificador da coluna é obrigatório']);
        return;
    }

    try {
        $stmtCol = $pdo->prepare("SELECT * FROM proposal_kanban_columns WHERE key_name = ?");
        $stmtCol->execute([$keyName]);
        $col = $stmtCol->fetch(PDO::FETCH_ASSOC);

        if (!$col) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Coluna não encontrada']);
            return;
        }

        if ((int)$col['is_system'] === 1) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Colunas padrão do sistema não podem ser excluídas, apenas ocultadas']);
            return;
        }

        // Mover propostas existentes em documents e project_proposals para o fallback
        $stmtMove1 = $pdo->prepare("UPDATE documents SET status = ? WHERE LOWER(status) = ?");
        $stmtMove1->execute([strtolower($fallbackStatus), strtolower($keyName)]);
        $movedCount = $stmtMove1->rowCount();

        try {
            $stmtMove2 = $pdo->prepare("UPDATE project_proposals SET status = ? WHERE UPPER(status) = ?");
            $stmtMove2->execute([strtoupper($fallbackStatus), strtoupper($keyName)]);
            $movedCount += $stmtMove2->rowCount();
        } catch (Exception $e) {}

        // Deletar coluna
        $stmtDel = $pdo->prepare("DELETE FROM proposal_kanban_columns WHERE key_name = ?");
        $stmtDel->execute([$keyName]);

        echo json_encode([
            'success' => true, 
            'message' => 'Coluna excluída com sucesso',
            'moved_proposals' => $movedCount
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function reorderKanbanColumns() {
    global $pdo;
    checkProposalKanbanSchema();
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?: $_POST;
    $order = $data['order'] ?? [];

    if (is_array($order)) {
        try {
            $stmt = $pdo->prepare("UPDATE proposal_kanban_columns SET position = ? WHERE key_name = ?");
            foreach ($order as $pos => $kName) {
                $stmt->execute([$pos + 1, $kName]);
            }
        } catch (Exception $e) {}
    }

    echo json_encode(['success' => true, 'message' => 'Ordem salva com sucesso']);
}
