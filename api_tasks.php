<?php
session_start();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Não autenticado']);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/helpers/permission_restrictions.php';

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

function autoStopTaskTimerIfRunning($pdo, $taskId) {
    if (!$taskId) return;
    try {
        $stmt = $pdo->prepare("SELECT current_timer_start, current_timer_user_id, hourly_rate FROM project_tasks WHERE id = ?");
        $stmt->execute([$taskId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($task && !empty($task['current_timer_start'])) {
            $timerStart = $task['current_timer_start'];
            $timerUserId = $task['current_timer_user_id'] ?: ($_SESSION['user_id'] ?? null);
            $hourlyRate = (float)($task['hourly_rate'] ?? 0.00);

            $stmtDuration = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, ?, NOW()) as duration, NOW() as timer_end");
            $stmtDuration->execute([$timerStart]);
            $durRow = $stmtDuration->fetch(PDO::FETCH_ASSOC);
            $duration = max(0, (int)($durRow['duration'] ?? 0));
            $timerEnd = $durRow['timer_end'] ?? date('Y-m-d H:i:s');

            $stmtUpdate = $pdo->prepare("
                UPDATE project_tasks
                SET time_tracked = time_tracked + ?,
                    current_timer_start = NULL,
                    current_timer_user_id = NULL
                WHERE id = ?
            ");
            $stmtUpdate->execute([$duration, $taskId]);

            if ($duration > 0) {
                try {
                    $stmtLog = $pdo->prepare("
                        INSERT INTO task_time_logs (task_id, user_id, start_time, end_time, duration_seconds, notes, entry_type, hourly_rate, created_at)
                        VALUES (?, ?, ?, ?, ?, 'Finalizada automaticamente (conclusão da tarefa)', 'timer', ?, NOW())
                    ");
                    $stmtLog->execute([$taskId, $timerUserId, $timerStart, $timerEnd, $duration, $hourlyRate]);
                } catch (Exception $e) {}
            }
        }
    } catch (Exception $e) {
        error_log("autoStopTaskTimerIfRunning error: " . $e->getMessage());
    }
}

try {
    $pdo = Database::getInstance()->getConnection();
    $userId = (int)$_SESSION['user_id'];
    $scopedTarefas = userMustScopeTarefasToAllocated();
    $relatedProjectIds = $scopedTarefas ? getUserRelatedProjectIds($pdo, $userId) : [];

    // ==========================================
    // 1. BUSCAR UMA TAREFA ESPECÍFICA (GET)
    // ==========================================
    if ($action === 'get' && $method === 'GET') {
        $taskId = (int)($_GET['id'] ?? 0);
        
        $stmt = $pdo->prepare("
            SELECT t.*, 
                   u.name as assigned_name,
                   u.avatar_url as assigned_avatar,
                   creator.name as created_by_name,
                   creator.avatar_url as created_by_avatar,
                   p.name as project_name,
                   c.id as client_id,
                   c.name as client_name
            FROM project_tasks t
            LEFT JOIN users u ON u.id = t.assigned_to
            LEFT JOIN users creator ON creator.id = t.created_by
            LEFT JOIN projects p ON p.id = t.project_id
            LEFT JOIN clients c ON c.id = p.client_id
            WHERE t.id = ?
        ");
        $stmt->execute([$taskId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$task) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Tarefa não encontrada']);
            exit;
        }

        // Buscar múltiplos colaboradores alocados (task_assignees)
        $stmtAssignees = $pdo->prepare("
            SELECT u.id, u.name, u.email, u.avatar_url, ut.name as role_name
            FROM task_assignees ta
            JOIN users u ON u.id = ta.user_id
            LEFT JOIN user_types ut ON ut.id = u.user_type_id
            WHERE ta.task_id = ?
            ORDER BY u.name ASC
        ");
        $stmtAssignees->execute([$taskId]);
        $assignees = $stmtAssignees->fetchAll(PDO::FETCH_ASSOC);

        if (empty($assignees) && !empty($task['assigned_to'])) {
            $assignees[] = [
                'id' => (int)$task['assigned_to'],
                'name' => $task['assigned_name'] ?? 'Colaborador',
                'email' => '',
                'avatar_url' => $task['assigned_avatar'] ?? null,
                'role_name' => ''
            ];
        }
        $task['assignees'] = $assignees;
        $task['assigned_users'] = array_map('intval', array_column($assignees, 'id'));

        // Buscar contagem de comentários
        $stmtComments = $pdo->prepare("SELECT COUNT(*) FROM task_comments WHERE task_id = ?");
        $stmtComments->execute([$taskId]);
        $task['comments_count'] = (int)$stmtComments->fetchColumn();

        // Buscar contagem e tempo de subtarefas
        $stmtSub = $pdo->prepare("
            SELECT COUNT(*) as total, 
                   SUM(CASE WHEN completed = 1 THEN 1 ELSE 0 END) as completed_count,
                   COALESCE(SUM(time_tracked), 0) as subtasks_time
            FROM task_subtasks 
            WHERE task_id = ?
        ");
        $stmtSub->execute([$taskId]);
        $subStats = $stmtSub->fetch(PDO::FETCH_ASSOC);
        $task['subtasks_total'] = (int)$subStats['total'];
        $task['subtasks_completed'] = (int)$subStats['completed_count'];
        $task['subtasks_time_tracked'] = (int)$subStats['subtasks_time'];

        echo json_encode(['success' => true, 'task' => $task]);
        exit;
    }

    // ==========================================
    // METADADOS DE CLIENTES E PROJETOS
    // ==========================================
    if ($action === 'meta_clients_projects' && $method === 'GET') {
        if ($scopedTarefas) {
            if (!empty($relatedProjectIds)) {
                $inP = implode(',', array_fill(0, count($relatedProjectIds), '?'));
                $stmtP = $pdo->prepare("SELECT id, name, client_id FROM projects WHERE deleted_at IS NULL AND id IN ($inP) ORDER BY name ASC");
                $stmtP->execute($relatedProjectIds);
                $projects = $stmtP->fetchAll(PDO::FETCH_ASSOC);

                $clientIds = array_values(array_filter(array_unique(array_map('intval', array_column($projects, 'client_id')))));
                if (!empty($clientIds)) {
                    $inC = implode(',', array_fill(0, count($clientIds), '?'));
                    $stmtC = $pdo->prepare("SELECT id, name FROM clients WHERE (status != 'deleted' OR status IS NULL) AND id IN ($inC) ORDER BY name ASC");
                    $stmtC->execute($clientIds);
                    $clients = $stmtC->fetchAll(PDO::FETCH_ASSOC);
                } else {
                    $clients = [];
                }
            } else {
                $projects = [];
                $clients = [];
            }
        } else {
            $stmtC = $pdo->query("SELECT id, name FROM clients WHERE status != 'deleted' OR status IS NULL ORDER BY name ASC");
            $clients = $stmtC->fetchAll(PDO::FETCH_ASSOC);

            $stmtP = $pdo->query("SELECT id, name, client_id FROM projects WHERE deleted_at IS NULL ORDER BY name ASC");
            $projects = $stmtP->fetchAll(PDO::FETCH_ASSOC);
        }

        echo json_encode(['success' => true, 'clients' => $clients, 'projects' => $projects]);
        exit;
    }

    // ==========================================
    // 2. LISTAR COMENTÁRIOS DA TAREFA
    // ==========================================
    if ($action === 'get_comments' && $method === 'GET') {
        $taskId = (int)($_GET['task_id'] ?? 0);
        if (!$taskId) {
            echo json_encode(['success' => false, 'message' => 'ID da tarefa obrigatório']);
            exit;
        }

        $stmt = $pdo->prepare("
            SELECT tc.*, 
                   u.name as user_name,
                   u.avatar_url,
                   u.role as user_role
            FROM task_comments tc
            JOIN users u ON u.id = tc.user_id
            WHERE tc.task_id = ?
            ORDER BY tc.created_at ASC
        ");
        $stmt->execute([$taskId]);
        $comments = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Formatar para o cliente
        foreach ($comments as &$comm) {
            $comm['is_mine'] = ($comm['user_id'] == $userId);
            $comm['reactions'] = !empty($comm['reactions']) ? json_decode($comm['reactions'], true) : [];
            $comm['attachments'] = !empty($comm['attachments']) ? json_decode($comm['attachments'], true) : [];
        }

        echo json_encode(['success' => true, 'comments' => $comments, 'count' => count($comments)]);
        exit;
    }

    // ==========================================
    // 3. ADICIONAR COMENTÁRIO
    // ==========================================
    if ($action === 'add_comment' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $taskId = (int)($data['task_id'] ?? 0);
        $comment = trim($data['comment'] ?? '');

        if (!$taskId || empty($comment)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Tarefa e comentário são obrigatórios']);
            exit;
        }

        $attachments = !empty($data['attachments']) ? json_encode($data['attachments']) : null;
        $mentions = !empty($data['mentions']) ? json_encode($data['mentions']) : null;

        $stmt = $pdo->prepare("
            INSERT INTO task_comments (task_id, user_id, comment, attachments, mentions, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$taskId, $userId, $comment, $attachments, $mentions]);
        $commentId = $pdo->lastInsertId();

        // Buscar dados do usuário para resposta imediata
        $stmtUser = $pdo->prepare("SELECT name, avatar_url, role FROM users WHERE id = ?");
        $stmtUser->execute([$userId]);
        $user = $stmtUser->fetch(PDO::FETCH_ASSOC);

        // Disparar automação de novo comentário na tarefa
        triggerTaskEmail($pdo, $taskId, 'task.comment_added', [
            'comment' => $comment,
            'author_name' => $user['name'] ?? 'Colaborador'
        ]);

        echo json_encode([
            'success' => true,
            'message' => 'Comentário adicionado!',
            'comment' => [
                'id' => $commentId,
                'task_id' => $taskId,
                'user_id' => $userId,
                'user_name' => $user['name'] ?? 'Usuário',
                'avatar_url' => $user['avatar_url'] ?? '',
                'user_role' => $user['role'] ?? '',
                'comment' => $comment,
                'attachments' => !empty($data['attachments']) ? $data['attachments'] : [],
                'reactions' => [],
                'is_mine' => true,
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit;
    }

    // ==========================================
    // 4. ALTERNAR REAÇÃO EM COMENTÁRIO (EMOJI)
    // ==========================================
    if ($action === 'toggle_reaction' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $commentId = (int)($data['comment_id'] ?? 0);
        $emoji = trim($data['emoji'] ?? '👍');

        if (!$commentId || empty($emoji)) {
            echo json_encode(['success' => false, 'message' => 'Dados inválidos']);
            exit;
        }

        $stmt = $pdo->prepare("SELECT reactions FROM task_comments WHERE id = ?");
        $stmt->execute([$commentId]);
        $curr = $stmt->fetchColumn();
        $reactions = !empty($curr) ? json_decode($curr, true) : [];

        if (!isset($reactions[$emoji])) {
            $reactions[$emoji] = [];
        }

        $idx = array_search($userId, $reactions[$emoji]);
        if ($idx !== false) {
            unset($reactions[$emoji][$idx]);
            $reactions[$emoji] = array_values($reactions[$emoji]);
            if (empty($reactions[$emoji])) {
                unset($reactions[$emoji]);
            }
        } else {
            $reactions[$emoji][] = $userId;
        }

        $jsonReactions = !empty($reactions) ? json_encode($reactions) : null;
        $upStmt = $pdo->prepare("UPDATE task_comments SET reactions = ? WHERE id = ?");
        $upStmt->execute([$jsonReactions, $commentId]);

        echo json_encode(['success' => true, 'reactions' => $reactions]);
        exit;
    }

    // ==========================================
    // 5. DELETAR COMENTÁRIO
    // ==========================================
    if ($action === 'delete_comment' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $commentId = (int)($data['comment_id'] ?? 0);

        $stmt = $pdo->prepare("DELETE FROM task_comments WHERE id = ? AND (user_id = ? OR ? = 'admin')");
        $role = $_SESSION['user_role'] ?? '';
        $stmt->execute([$commentId, $userId, $role]);

        echo json_encode(['success' => true, 'message' => 'Comentário removido']);
        exit;
    }

    // ==========================================
    // 6. SUBTAREFAS (LISTAR, ADICIONAR, TOGGLE, DELETAR)
    // ==========================================
    if ($action === 'get_subtasks' && $method === 'GET') {
        $taskId = (int)($_GET['task_id'] ?? 0);
        $stmt = $pdo->prepare("
            SELECT ts.*, u.name as assigned_name 
            FROM task_subtasks ts
            LEFT JOIN users u ON u.id = ts.assigned_to
            WHERE ts.task_id = ?
            ORDER BY ts.id ASC
        ");
        $stmt->execute([$taskId]);
        $subtasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['success' => true, 'subtasks' => $subtasks]);
        exit;
    }

    if ($action === 'add_subtask' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $taskId = (int)($data['task_id'] ?? 0);
        $title = trim($data['title'] ?? '');

        if (!$taskId || empty($title)) {
            echo json_encode(['success' => false, 'message' => 'Título obrigatório']);
            exit;
        }

        $stmt = $pdo->prepare("INSERT INTO task_subtasks (task_id, title, completed, created_at) VALUES (?, ?, 0, NOW())");
        $stmt->execute([$taskId, $title]);
        $subId = $pdo->lastInsertId();

        echo json_encode(['success' => true, 'subtask' => ['id' => $subId, 'task_id' => $taskId, 'title' => $title, 'completed' => 0]]);
        exit;
    }

    if ($action === 'toggle_subtask' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $subId = (int)($data['id'] ?? 0);
        $completed = !empty($data['completed']) ? 1 : 0;

        $stmt = $pdo->prepare("UPDATE task_subtasks SET completed = ? WHERE id = ?");
        $stmt->execute([$completed, $subId]);

        echo json_encode(['success' => true, 'completed' => $completed]);
        exit;
    }

    if ($action === 'delete_subtask' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $subId = (int)($data['id'] ?? 0);

        $stmt = $pdo->prepare("DELETE FROM task_subtasks WHERE id = ?");
        $stmt->execute([$subId]);

        echo json_encode(['success' => true, 'message' => 'Subtarefa removida']);
        exit;
    }

    // ==========================================
    // 7. LISTAR TAREFAS DE UM PROJETO (LIST)
    // ==========================================
    if ($action === 'list' && $method === 'GET') {
        $projectId = (int)($_GET['project_id'] ?? 0);
        
        if ($scopedTarefas && !in_array($projectId, $relatedProjectIds, true)) {
            echo json_encode(['success' => true, 'tasks' => []]);
            exit;
        }

        $stmt = $pdo->prepare("
            SELECT t.*, 
                   u.name as assigned_name,
                   u.avatar_url as assigned_avatar,
                   (SELECT COUNT(*) FROM task_comments tc WHERE tc.task_id = t.id) as comments_count,
                   (SELECT COUNT(*) FROM task_subtasks ts WHERE ts.task_id = t.id) as subtasks_count,
                   (SELECT SUM(CASE WHEN ts.completed=1 THEN 1 ELSE 0 END) FROM task_subtasks ts WHERE ts.task_id = t.id) as subtasks_completed
            FROM project_tasks t
            LEFT JOIN users u ON u.id = t.assigned_to
            WHERE t.project_id = ?
            ORDER BY t.position ASC, t.created_at DESC
        ");
        $stmt->execute([$projectId]);
        $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($tasks)) {
            $taskIds = array_column($tasks, 'id');
            $inTaskIds = implode(',', array_fill(0, count($taskIds), '?'));
            $stmtAllAssignees = $pdo->prepare("
                SELECT ta.task_id, u.id, u.name, u.email, u.avatar_url, ut.name as role_name
                FROM task_assignees ta
                JOIN users u ON u.id = ta.user_id
                LEFT JOIN user_types ut ON ut.id = u.user_type_id
                WHERE ta.task_id IN ($inTaskIds)
                ORDER BY u.name ASC
            ");
            $stmtAllAssignees->execute($taskIds);
            $assigneesByTask = [];
            while ($row = $stmtAllAssignees->fetch(PDO::FETCH_ASSOC)) {
                $tId = (int)$row['task_id'];
                unset($row['task_id']);
                $assigneesByTask[$tId][] = $row;
            }

            foreach ($tasks as &$task) {
                $tId = (int)$task['id'];
                $assignees = $assigneesByTask[$tId] ?? [];
                if (empty($assignees) && !empty($task['assigned_to'])) {
                    $assignees[] = [
                        'id' => (int)$task['assigned_to'],
                        'name' => $task['assigned_name'] ?? 'Colaborador',
                        'email' => '',
                        'avatar_url' => $task['assigned_avatar'] ?? null,
                        'role_name' => ''
                    ];
                }
                $task['assignees'] = $assignees;
                $task['assigned_users'] = array_map('intval', array_column($assignees, 'id'));
            }
            unset($task);
        }
        
        echo json_encode(['success' => true, 'tasks' => $tasks]);
        exit;
    }

    // ==========================================
    // 8. CRIAR NOVA TAREFA (CREATE)
    // ==========================================
    if ($action === 'create' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        
        $projectId = !empty($data['project_id']) ? (int)$data['project_id'] : null;
        $title = trim($data['title'] ?? '');

        if (empty($title)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'O título da tarefa é obrigatório']);
            exit;
        }

        // Processar múltiplos colaboradores alocados
        $assignedUsers = [];
        if (isset($data['assigned_users']) && is_array($data['assigned_users'])) {
            $assignedUsers = array_values(array_unique(array_filter(array_map('intval', $data['assigned_users']))));
        } elseif (!empty($data['assigned_to'])) {
            $assignedUsers = [(int)$data['assigned_to']];
        }
        $primaryAssignee = !empty($assignedUsers) ? $assignedUsers[0] : (!empty($data['assigned_to']) ? (int)$data['assigned_to'] : null);
        $assignedUsersJson = !empty($assignedUsers) ? json_encode($assignedUsers) : null;

        $stmt = $pdo->prepare("
            INSERT INTO project_tasks (
                project_id, title, description, status, priority, task_type, assigned_to, assigned_users,
                start_date, due_date, desired_start, desired_due, estimated_hours, 
                points, is_billable, hourly_rate, checklist, tags, attachments, 
                followers, time_tracked, created_by, created_at
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        
        $hourlyRate = !empty($data['hourly_rate']) ? (float)$data['hourly_rate'] : 0.00;
        $isBillable = (!empty($data['is_billable']) || $hourlyRate > 0) ? 1 : 0;

        $stmt->execute([
            $projectId,
            $title,
            $data['description'] ?? null,
            $data['status'] ?? 'not_started',
            $data['priority'] ?? 'medium',
            $data['task_type'] ?? 'Ajustes no site',
            $primaryAssignee,
            $assignedUsersJson,
            !empty($data['start_date']) ? $data['start_date'] : null,
            !empty($data['due_date']) ? $data['due_date'] : null,
            !empty($data['desired_start']) ? $data['desired_start'] : null,
            !empty($data['desired_due']) ? $data['desired_due'] : null,
            !empty($data['estimated_hours']) ? (float)$data['estimated_hours'] : 0.00,
            !empty($data['points']) ? (int)$data['points'] : 0,
            $isBillable,
            $hourlyRate,
            !empty($data['checklist']) ? (is_string($data['checklist']) ? $data['checklist'] : json_encode($data['checklist'])) : null,
            !empty($data['tags']) ? (is_string($data['tags']) ? $data['tags'] : json_encode($data['tags'])) : null,
            !empty($data['attachments']) ? (is_string($data['attachments']) ? $data['attachments'] : json_encode($data['attachments'])) : null,
            !empty($data['followers']) ? (is_string($data['followers']) ? $data['followers'] : json_encode($data['followers'])) : null,
            $data['time_tracked'] ?? 0,
            $userId
        ]);
        
        $taskId = $pdo->lastInsertId();

        // Salvar na tabela de relacionamento task_assignees
        if (!empty($assignedUsers)) {
            $insStmt = $pdo->prepare("INSERT IGNORE INTO task_assignees (task_id, user_id) VALUES (?, ?)");
            foreach ($assignedUsers as $uId) {
                $insStmt->execute([$taskId, $uId]);
            }
        }

        // Disparar automações de nova tarefa e atribuição
        if ($taskId > 0) {
            triggerTaskEmail($pdo, (int)$taskId, 'task.created');
            if (!empty($primaryAssignee)) {
                triggerTaskEmail($pdo, (int)$taskId, 'task.assigned');
            }
        }
        
        echo json_encode(['success' => true, 'task_id' => $taskId, 'message' => 'Tarefa criada com sucesso!']);
        exit;
    }

    // ==========================================
    // 9. ATUALIZAR TAREFA (UPDATE)
    // ==========================================
    if ($action === 'update' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $taskId = (int)($data['id'] ?? 0);

        if (!$taskId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'ID da tarefa é obrigatório']);
            exit;
        }

        // Consultar status e responsável anteriores para detectar mudanças
        $stmtPrev = $pdo->prepare("SELECT status, assigned_to FROM project_tasks WHERE id = ?");
        $stmtPrev->execute([$taskId]);
        $prevRow = $stmtPrev->fetch(PDO::FETCH_ASSOC);
        $prevStatus = $prevRow['status'] ?? null;
        $prevAssignee = $prevRow['assigned_to'] ?? null;

        // Processar múltiplos colaboradores alocados
        $hasAssignedUsers = isset($data['assigned_users']) || isset($data['assigned_to']);
        $assignedUsers = [];
        if (isset($data['assigned_users']) && is_array($data['assigned_users'])) {
            $assignedUsers = array_values(array_unique(array_filter(array_map('intval', $data['assigned_users']))));
        } elseif (!empty($data['assigned_to'])) {
            $assignedUsers = [(int)$data['assigned_to']];
        }
        $primaryAssignee = !empty($assignedUsers) ? $assignedUsers[0] : (!empty($data['assigned_to']) ? (int)$data['assigned_to'] : null);
        $assignedUsersJson = !empty($assignedUsers) ? json_encode($assignedUsers) : null;
        
        $stmt = $pdo->prepare("
            UPDATE project_tasks 
            SET title = ?, 
                description = ?, 
                priority = ?, 
                task_type = ?,
                assigned_to = ?, 
                assigned_users = ?,
                start_date = ?,
                due_date = ?, 
                desired_start = ?,
                desired_due = ?,
                status = ?, 
                project_id = ?,
                is_billable = ?,
                hourly_rate = ?,
                estimated_hours = ?,
                points = ?,
                checklist = ?,
                tags = ?,
                attachments = ?,
                followers = ?,
                time_tracked = COALESCE(?, time_tracked),
                updated_at = NOW()
            WHERE id = ?
        ");
        
        $hourlyRate = !empty($data['hourly_rate']) ? (float)$data['hourly_rate'] : 0.00;
        $isBillable = (!empty($data['is_billable']) || $hourlyRate > 0) ? 1 : 0;

        $stmt->execute([
            $data['title'],
            $data['description'] ?? null,
            $data['priority'] ?? 'medium',
            $data['task_type'] ?? 'Ajustes no site',
            $primaryAssignee,
            $assignedUsersJson,
            !empty($data['start_date']) ? $data['start_date'] : null,
            !empty($data['due_date']) ? $data['due_date'] : null,
            !empty($data['desired_start']) ? $data['desired_start'] : null,
            !empty($data['desired_due']) ? $data['desired_due'] : null,
            $data['status'] ?? 'not_started',
            !empty($data['project_id']) ? (int)$data['project_id'] : null,
            $isBillable,
            $hourlyRate,
            !empty($data['estimated_hours']) ? (float)$data['estimated_hours'] : 0.00,
            !empty($data['points']) ? (int)$data['points'] : 0,
            !empty($data['checklist']) ? (is_string($data['checklist']) ? $data['checklist'] : json_encode($data['checklist'])) : null,
            !empty($data['tags']) ? (is_string($data['tags']) ? $data['tags'] : json_encode($data['tags'])) : null,
            !empty($data['attachments']) ? (is_string($data['attachments']) ? $data['attachments'] : json_encode($data['attachments'])) : null,
            !empty($data['followers']) ? (is_string($data['followers']) ? $data['followers'] : json_encode($data['followers'])) : null,
            isset($data['time_tracked']) ? (int)$data['time_tracked'] : null,
            $taskId
        ]);

        // Atualização retroativa das horas trabalhadas nesta tarefa
        if ($hourlyRate > 0) {
            try {
                $stmtUpdLogs = $pdo->prepare("
                    UPDATE task_time_logs 
                    SET hourly_rate = ? 
                    WHERE task_id = ?
                ");
                $stmtUpdLogs->execute([$hourlyRate, $taskId]);
            } catch (Exception $eUpd) {
                // Tabela de logs pode não existir em ambiente de teste
            }
        }

        if ($hasAssignedUsers) {
            $pdo->prepare("DELETE FROM task_assignees WHERE task_id = ?")->execute([$taskId]);
            if (!empty($assignedUsers)) {
                $insStmt = $pdo->prepare("INSERT IGNORE INTO task_assignees (task_id, user_id) VALUES (?, ?)");
                foreach ($assignedUsers as $uId) {
                    $insStmt->execute([$taskId, $uId]);
                }
            }
        }

        // Se status foi alterado para concluído, parar timer e disparar e-mail
        $isUpdateCompleted = (($data['status'] ?? '') === 'completed' || stripos($data['status'] ?? '', 'concluid') !== false);
        if ($isUpdateCompleted) {
            autoStopTaskTimerIfRunning($pdo, $taskId);
            if ($prevStatus !== 'completed') {
                $pdo->prepare("UPDATE project_tasks SET completed_at = COALESCE(completed_at, NOW()) WHERE id = ?")->execute([$taskId]);
                triggerTaskCompletedEmail($pdo, $taskId);
            }
        }
        
        echo json_encode(['success' => true, 'message' => 'Tarefa atualizada com sucesso!']);
        exit;
    }

    // ==========================================
    // 10. MOVER TAREFA (DRAG AND DROP)
    // ==========================================
    if ($action === 'move' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $taskId = (int)($data['id'] ?? 0);
        $newStatus = $data['status'] ?? '';

        $stmtPrev = $pdo->prepare("SELECT status FROM project_tasks WHERE id = ?");
        $stmtPrev->execute([$taskId]);
        $prevStatus = $stmtPrev->fetchColumn();

        $isCompleted = ($newStatus === 'completed' || stripos($newStatus, 'concluid') !== false);

        if ($isCompleted) {
            autoStopTaskTimerIfRunning($pdo, $taskId);
        }

        $stmt = $pdo->prepare("
            UPDATE project_tasks 
            SET status = ?, 
                position = ?, 
                completed_at = CASE WHEN ? THEN COALESCE(completed_at, NOW()) ELSE completed_at END,
                updated_at = NOW()
            WHERE id = ?
        ");
        
        $stmt->execute([
            $newStatus,
            $data['position'] ?? 0,
            $isCompleted ? 1 : 0,
            $taskId
        ]);

        if ($prevStatus !== 'completed' && $isCompleted) {
            triggerTaskCompletedEmail($pdo, $taskId);
        }
        
        echo json_encode(['success' => true, 'message' => 'Tarefa movida com sucesso']);
        exit;
    }

    // ==========================================
    // 11. ATUALIZAR STATUS
    // ==========================================
    if ($action === 'update_status' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        
        if (!isset($data['id']) || !isset($data['status'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'ID e status são obrigatórios']);
            exit;
        }

        $taskId = (int)$data['id'];
        $newStatus = $data['status'];

        $stmtPrev = $pdo->prepare("SELECT status FROM project_tasks WHERE id = ?");
        $stmtPrev->execute([$taskId]);
        $prevStatus = $stmtPrev->fetchColumn();
        
        $isCompleted = ($newStatus === 'completed' || stripos($newStatus, 'concluid') !== false);

        if ($isCompleted) {
            autoStopTaskTimerIfRunning($pdo, $taskId);
        }

        $stmt = $pdo->prepare("
            UPDATE project_tasks 
            SET status = ?, 
                completed_at = CASE WHEN ? THEN NOW() ELSE NULL END,
                updated_at = NOW()
            WHERE id = ?
        ");
        
        $stmt->execute([
            $newStatus,
            $isCompleted ? 1 : 0,
            $taskId
        ]);

        // Dispara automações de mudança de status
        if ($prevStatus !== $newStatus) {
            if ($isCompleted) {
                triggerTaskEmail($pdo, $taskId, 'task.completed');
            } elseif ($newStatus === 'in_progress') {
                triggerTaskEmail($pdo, $taskId, 'task.in_progress');
            } elseif (in_array($newStatus, ['testing', 'in_review', 'review'])) {
                triggerTaskEmail($pdo, $taskId, 'task.in_review');
            }
        }
        
        echo json_encode(['success' => true, 'message' => 'Status atualizado com sucesso']);
        exit;
    }

    // ==========================================
    // 12. ATUALIZAR TEMPO
    // ==========================================
    if ($action === 'update_time' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $mode = $data['mode'] ?? 'add';
        $seconds = (int)($data['seconds'] ?? 0);
        $taskId = (int)($data['id'] ?? $data['task_id'] ?? 0);
        
        if ($mode === 'set') {
            $stmt = $pdo->prepare("UPDATE project_tasks SET time_tracked = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([max(0, $seconds), $taskId]);
        } else {
            $stmt = $pdo->prepare("UPDATE project_tasks SET time_tracked = GREATEST(0, time_tracked + ?), updated_at = NOW() WHERE id = ?");
            $stmt->execute([$seconds, $taskId]);
        }
        
        $stmtTotal = $pdo->prepare("SELECT time_tracked FROM project_tasks WHERE id = ?");
        $stmtTotal->execute([$taskId]);
        $total = (int)$stmtTotal->fetchColumn();

        echo json_encode(['success' => true, 'message' => 'Tempo atualizado com sucesso', 'total_time' => $total]);
        exit;
    }

    // ==========================================
    // 13. DELETAR TAREFA
    // ==========================================
    if ($action === 'delete' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $taskId = (int)($data['id'] ?? 0);
        
        // Deletar comentários e subtarefas associados
        $pdo->prepare("DELETE FROM task_comments WHERE task_id = ?")->execute([$taskId]);
        $pdo->prepare("DELETE FROM task_subtasks WHERE task_id = ?")->execute([$taskId]);
        
        $stmt = $pdo->prepare("DELETE FROM project_tasks WHERE id = ?");
        $stmt->execute([$taskId]);
        
        echo json_encode(['success' => true, 'message' => 'Tarefa deletada com sucesso']);
        exit;
    }
    
    // ==========================================
    // 14. LISTAR TODAS AS TAREFAS (PARA TAREFAS.PHP)
    // ==========================================
    if ($action === 'list_all' && $method === 'GET') {
        $whereSql = "";
        $params = [];

        if ($scopedTarefas) {
            if (!empty($relatedProjectIds)) {
                $inProjects = implode(',', array_fill(0, count($relatedProjectIds), '?'));
                $whereSql = "WHERE (t.project_id IN ($inProjects) OR t.assigned_to = ? OR t.created_by = ? OR EXISTS (SELECT 1 FROM task_assignees ta WHERE ta.task_id = t.id AND ta.user_id = ?))";
                $params = array_merge($relatedProjectIds, [$userId, $userId, $userId]);
            } else {
                $whereSql = "WHERE (t.assigned_to = ? OR t.created_by = ? OR EXISTS (SELECT 1 FROM task_assignees ta WHERE ta.task_id = t.id AND ta.user_id = ?))";
                $params = [$userId, $userId, $userId];
            }
        }

        $stmt = $pdo->prepare("
            SELECT t.*, 
                   u.name as assigned_name,
                   u.avatar_url as assigned_avatar,
                   p.name as project_name,
                   COALESCE(c.id, p.client_id) as client_id,
                   c.name as client_name,
                   (SELECT COUNT(*) FROM task_comments tc WHERE tc.task_id = t.id) as comments_count,
                   (SELECT COUNT(*) FROM task_subtasks ts WHERE ts.task_id = t.id) as subtasks_count,
                   (SELECT SUM(CASE WHEN ts.completed=1 THEN 1 ELSE 0 END) FROM task_subtasks ts WHERE ts.task_id = t.id) as subtasks_completed
            FROM project_tasks t
            LEFT JOIN users u ON u.id = t.assigned_to
            LEFT JOIN projects p ON p.id = t.project_id
            LEFT JOIN clients c ON c.id = p.client_id
            {$whereSql}
            ORDER BY t.created_at DESC
            LIMIT 500
        ");
        $stmt->execute($params);
        $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Associar múltiplos colaboradores alocados para cada tarefa
        if (!empty($tasks)) {
            $taskIds = array_column($tasks, 'id');
            $inTaskIds = implode(',', array_fill(0, count($taskIds), '?'));
            $stmtAllAssignees = $pdo->prepare("
                SELECT ta.task_id, u.id, u.name, u.email, u.avatar_url, ut.name as role_name
                FROM task_assignees ta
                JOIN users u ON u.id = ta.user_id
                LEFT JOIN user_types ut ON ut.id = u.user_type_id
                WHERE ta.task_id IN ($inTaskIds)
                ORDER BY u.name ASC
            ");
            $stmtAllAssignees->execute($taskIds);
            $assigneesByTask = [];
            while ($row = $stmtAllAssignees->fetch(PDO::FETCH_ASSOC)) {
                $tId = (int)$row['task_id'];
                unset($row['task_id']);
                $assigneesByTask[$tId][] = $row;
            }

            foreach ($tasks as &$task) {
                $tId = (int)$task['id'];
                $assignees = $assigneesByTask[$tId] ?? [];
                if (empty($assignees) && !empty($task['assigned_to'])) {
                    $assignees[] = [
                        'id' => (int)$task['assigned_to'],
                        'name' => $task['assigned_name'] ?? 'Colaborador',
                        'email' => '',
                        'avatar_url' => $task['assigned_avatar'] ?? null,
                        'role_name' => ''
                    ];
                }
                $task['assignees'] = $assignees;
                $task['assigned_users'] = array_map('intval', array_column($assignees, 'id'));
            }
            unset($task);
        }

        // Buscar colunas do Kanban
        $stmtCols = $pdo->query("SELECT * FROM task_kanban_columns ORDER BY position ASC, id ASC");
        $kanbanColumns = $stmtCols->fetchAll(PDO::FETCH_ASSOC);
        
        echo json_encode([
            'success' => true, 
            'tasks' => $tasks,
            'kanban_columns' => $kanbanColumns
        ]);
        exit;
    }

    // ==========================================
    // 15. LISTAR COLUNAS DO KANBAN
    // ==========================================
    if ($action === 'get_kanban_columns' && $method === 'GET') {
        $stmt = $pdo->query("SELECT * FROM task_kanban_columns ORDER BY position ASC, id ASC");
        $cols = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'columns' => $cols]);
        exit;
    }

    // ==========================================
    // 16. ALTERAR VISIBILIDADE DE COLUNA KANBAN (OCULTAR / EXIBIR)
    // ==========================================
    if ($action === 'toggle_kanban_column_visibility' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $keyName = trim($data['key_name'] ?? '');
        $isVisible = isset($data['is_visible']) ? (int)$data['is_visible'] : 1;

        if (empty($keyName)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Identificador da coluna é obrigatório']);
            exit;
        }

        $stmt = $pdo->prepare("UPDATE task_kanban_columns SET is_visible = ? WHERE key_name = ?");
        $stmt->execute([$isVisible, $keyName]);

        echo json_encode(['success' => true, 'message' => 'Visibilidade da coluna atualizada']);
        exit;
    }

    // ==========================================
    // 17. CRIAR NOVA COLUNA KANBAN (INCLUIR)
    // ==========================================
    if ($action === 'create_kanban_column' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $label = trim($data['label'] ?? '');
        $color = trim($data['color'] ?? 'blue');
        $icon = trim($data['icon'] ?? 'circle');

        if (empty($label)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'O nome da coluna é obrigatório']);
            exit;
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
            $stmtCheck = $pdo->prepare("SELECT id FROM task_kanban_columns WHERE key_name = ?");
            $stmtCheck->execute([$keyName]);
            if (!$stmtCheck->fetch()) {
                break;
            }
            $counter++;
            $keyName = $baseKey . '_' . $counter;
        }

        $stmtPos = $pdo->query("SELECT COALESCE(MAX(position), 0) + 1 FROM task_kanban_columns");
        $nextPos = (int)$stmtPos->fetchColumn();

        $stmt = $pdo->prepare("
            INSERT INTO task_kanban_columns (key_name, label, color, icon, is_system, is_visible, position, created_at)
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
        exit;
    }

    // ==========================================
    // 18. ATUALIZAR COLUNA KANBAN (EDITAR)
    // ==========================================
    if ($action === 'update_kanban_column' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $keyName = trim($data['key_name'] ?? '');
        $label = trim($data['label'] ?? '');
        $color = trim($data['color'] ?? 'blue');

        if (empty($keyName) || empty($label)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Dados incompletos']);
            exit;
        }

        $stmt = $pdo->prepare("UPDATE task_kanban_columns SET label = ?, color = ? WHERE key_name = ?");
        $stmt->execute([$label, $color, $keyName]);

        echo json_encode(['success' => true, 'message' => 'Coluna atualizada com sucesso']);
        exit;
    }

    // ==========================================
    // 19. EXCLUIR COLUNA KANBAN (EXCLUIR)
    // ==========================================
    if ($action === 'delete_kanban_column' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $keyName = trim($data['key_name'] ?? '');
        $fallbackStatus = trim($data['fallback_status'] ?? 'not_started');

        if (empty($keyName)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Identificador da coluna é obrigatório']);
            exit;
        }

        // Verificar se é coluna de sistema
        $stmtCol = $pdo->prepare("SELECT * FROM task_kanban_columns WHERE key_name = ?");
        $stmtCol->execute([$keyName]);
        $col = $stmtCol->fetch(PDO::FETCH_ASSOC);

        if (!$col) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Coluna não encontrada']);
            exit;
        }

        if ((int)$col['is_system'] === 1) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Colunas padrão do sistema não podem ser excluídas, apenas ocultadas']);
            exit;
        }

        // Mover tarefas existentes para fallbackStatus
        $stmtMove = $pdo->prepare("UPDATE project_tasks SET status = ? WHERE status = ?");
        $stmtMove->execute([$fallbackStatus, $keyName]);
        $movedCount = $stmtMove->rowCount();

        // Deletar coluna
        $stmtDel = $pdo->prepare("DELETE FROM task_kanban_columns WHERE key_name = ?");
        $stmtDel->execute([$keyName]);

        echo json_encode([
            'success' => true, 
            'message' => 'Coluna excluída com sucesso',
            'moved_tasks' => $movedCount
        ]);
        exit;
    }

    // ==========================================
    // 20. REORDENAR COLUNAS KANBAN
    // ==========================================
    if ($action === 'reorder_kanban_columns' && $method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $order = $data['order'] ?? [];

        if (is_array($order)) {
            $stmt = $pdo->prepare("UPDATE task_kanban_columns SET position = ? WHERE key_name = ?");
            foreach ($order as $pos => $kName) {
                $stmt->execute([$pos + 1, $kName]);
            }
        }

        echo json_encode(['success' => true, 'message' => 'Ordem salva com sucesso']);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Ação inválida']);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}


/**
 * Limpa e formata a descrição da tarefa para renderização limpa no HTML do e-mail.
 * Elimina <font color="#cccccc">, inline styles que tornam o texto ilegível e tags nocivas,
 * preservando a estrutura de parágrafos/quebras sem exibir tags brutas ao usuário.
 */
function cleanTaskDescriptionForEmailHtml(?string $desc): string {
    $desc = trim((string)$desc);
    if ($desc === '') {
        return '<em style="color:#94a3b8;">Sem descrição adicional.</em>';
    }

    // Se estiver com entidades HTML escapadas (&lt;div&gt; etc.), decodifica
    if (preg_match('/&lt;(div|p|span|font|b|strong|br|ul|li|ol|table)[^&]*&gt;/i', $desc)) {
        $desc = html_entity_decode($desc, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    // Se for texto puro (sem nenhuma tag HTML)
    if (strip_tags($desc) === $desc) {
        return nl2br(htmlspecialchars($desc, ENT_QUOTES, 'UTF-8'));
    }

    // 1. Remove tags executáveis ou estruturais perigosas
    $desc = preg_replace('/<(script|style|iframe|object|embed|applet|meta|link)[^>]*>.*?<\/\1>/is', '', $desc);
    $desc = preg_replace('/<(script|style|iframe|object|embed|applet|meta|link)[^>]*>/is', '', $desc);

    // 2. Remove handlers de eventos JS
    $desc = preg_replace('/\s+on[a-z]+\s*=\s*(["\'][^"\']*["\']|[^\s>]+)/i', '', $desc);

    // 3. Remove tags <font ...> e </font> completamente (elimina o <font color="#cccccc">)
    $desc = preg_replace('/<\/?font[^>]*>/i', '', $desc);

    // 4. Limpa cores inline e fundos que conflitam com o card do e-mail
    $desc = preg_replace_callback('/style=(["\'])(.*?)\1/i', function ($m) {
        $style = $m[2];
        $style = preg_replace('/\bcolor\s*:\s*([^;]+);?/i', '', $style);
        $style = preg_replace('/\bbackground(-color)?\s*:\s*([^;]+);?/i', '', $style);
        $style = preg_replace('/\bfont-family\s*:\s*([^;]+);?/i', '', $style);
        $style = trim($style);
        return $style !== '' ? 'style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"' : '';
    }, $desc);

    // 5. Permite apenas tags seguras de formatação
    $allowedTags = '<p><div><br><span><strong><b><em><i><u><s><strike><ul><ol><li><a><blockquote><code><pre><table><tr><td><th><tbody><thead><tfoot><hr><h1><h2><h3><h4><h5><h6>';
    $desc = strip_tags($desc, $allowedTags);

    // 6. Melhora legibilidade de <div> e <p>
    $desc = preg_replace('/<div(?![^>]*style=)([^>]*)>/i', '<div style="margin: 0 0 6px 0; line-height: 1.6;" $1>', $desc);
    $desc = preg_replace('/<p(?![^>]*style=)([^>]*)>/i', '<p style="margin: 0 0 8px 0; line-height: 1.6;" $1>', $desc);

    // 7. Garante que links abram em nova aba e tenham estilo visível
    $desc = preg_replace('/<a\s+(?![^>]*target=)([^>]+)>/i', '<a target="_blank" style="color:#2563eb;text-decoration:underline;" $1>', $desc);

    $desc = trim($desc);
    return $desc !== '' ? $desc : '<em style="color:#94a3b8;">Sem descrição adicional.</em>';
}

/**
 * Converte a descrição da tarefa para texto puro limpo (sem tags HTML).
 */
function cleanTaskDescriptionForEmailText(?string $desc): string {
    $desc = trim((string)$desc);
    if ($desc === '') {
        return 'Sem descrição adicional.';
    }
    if (preg_match('/&lt;(div|p|span|font|b|strong|br|ul|li|ol|table)[^&]*&gt;/i', $desc)) {
        $desc = html_entity_decode($desc, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $desc = preg_replace('/<(p|div|tr|li|h[1-6])[^>]*>/i', "\n", $desc);
    $desc = preg_replace('/<br\s*\/?>/i', "\n", $desc);
    $text = strip_tags($desc);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace("/\n{3,}/", "\n\n", $text);
    return trim($text) ?: 'Sem descrição adicional.';
}

/**
 * Dispara notificações automáticas de tarefas para cliente, gestor e responsável via EmailEventDispatcher
 */
function triggerTaskEmail(PDO $pdo, int $taskId, string $eventCode = 'task.completed', array $extra = []) {
    try {
        require_once __DIR__ . '/classes/EmailEventDispatcher.php';
        require_once __DIR__ . '/classes/EmailQueueService.php';

        $stmt = $pdo->prepare("
            SELECT 
                t.id AS task_id,
                t.title AS task_title,
                t.description AS task_description,
                t.status AS task_status,
                t.priority AS task_priority,
                t.due_date AS task_due_date,
                t.completed_at,
                p.id AS project_id,
                p.name AS project_name,
                c.id AS client_id,
                c.name AS client_name,
                c.email AS client_email,
                c.mobile_phone AS client_phone,
                u_mgr.id AS manager_id,
                u_mgr.name AS manager_name,
                u_mgr.email AS manager_email,
                u_assign.id AS assignee_id,
                u_assign.name AS assignee_name,
                u_assign.email AS assignee_email
            FROM project_tasks t
            INNER JOIN projects p ON p.id = t.project_id
            INNER JOIN clients c ON c.id = p.client_id
            LEFT JOIN users u_mgr ON u_mgr.id = c.manager_id
            LEFT JOIN users u_assign ON u_assign.id = t.assigned_to
            WHERE t.id = ?
            LIMIT 1
        ");
        $stmt->execute([$taskId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return false;
        }

        $clientEmail = trim((string)($row['client_email'] ?? ''));
        if (empty($clientEmail)) {
            $stmtCu = $pdo->prepare("SELECT email FROM client_users WHERE client_id = ? AND is_active = 1 ORDER BY is_primary DESC, id ASC LIMIT 1");
            $stmtCu->execute([$row['client_id']]);
            $clientEmail = trim((string)$stmtCu->fetchColumn());
        }

        $managerName = trim((string)($row['manager_name'] ?? ''));
        $managerEmail = trim((string)($row['manager_email'] ?? ''));
        if (empty($managerEmail)) {
            $stmtAdm = $pdo->query("SELECT name, email FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id ASC LIMIT 1");
            $adm = $stmtAdm->fetch(PDO::FETCH_ASSOC);
            if ($adm) {
                $managerName = $adm['name'] ?? 'Gestor do Projeto';
                $managerEmail = $adm['email'] ?? '';
            }
        }

        $completedAtStr = !empty($row['completed_at']) ? date('d/m/Y H:i', strtotime($row['completed_at'])) : date('d/m/Y H:i');
        $rawDesc = trim((string)($row['task_description'] ?? ''));

        $priorityLabels = [
            'low' => 'Baixa',
            'medium' => 'Média',
            'high' => 'Alta',
            'urgent' => 'Urgente'
        ];
        $priorityStr = $priorityLabels[$row['task_priority'] ?? 'medium'] ?? 'Média';
        $dueDateStr = !empty($row['task_due_date']) ? date('d/m/Y', strtotime($row['task_due_date'])) : 'Não definido';

        $context = [
            'cliente' => [
                'id'       => $row['client_id'],
                'nome'     => $row['client_name'],
                'email'    => $clientEmail,
                'telefone' => $row['client_phone'] ?? ''
            ],
            'client' => [
                'id'    => $row['client_id'],
                'name'  => $row['client_name'],
                'email' => $clientEmail
            ],
            'projeto' => [
                'id'   => $row['project_id'],
                'nome' => $row['project_name']
            ],
            'project' => [
                'id'   => $row['project_id'],
                'name' => $row['project_name']
            ],
            'gestor' => [
                'id'    => $row['manager_id'] ?? null,
                'nome'  => $managerName,
                'email' => $managerEmail
            ],
            'manager' => [
                'id'    => $row['manager_id'] ?? null,
                'name'  => $managerName,
                'email' => $managerEmail
            ],
            'responsavel' => [
                'id'    => $row['assignee_id'] ?? null,
                'nome'  => $row['assignee_name'] ?? $managerName,
                'email' => $row['assignee_email'] ?? $managerEmail
            ],
            'tarefa' => [
                'id'             => $row['task_id'],
                'titulo'         => $row['task_title'],
                'prioridade'     => $priorityStr,
                'prazo'          => $dueDateStr,
                'descricao'      => cleanTaskDescriptionForEmailText($rawDesc),
                'descricao_html' => cleanTaskDescriptionForEmailHtml($rawDesc),
                'concluida_em'   => $completedAtStr
            ],
            'task' => [
                'id'             => $row['task_id'],
                'title'          => $row['task_title'],
                'priority'       => $priorityStr,
                'due_date'       => $dueDateStr,
                'description'    => cleanTaskDescriptionForEmailText($rawDesc),
                'descricao_html' => cleanTaskDescriptionForEmailHtml($rawDesc),
                'completed_at'   => $completedAtStr
            ],
            'comentario' => [
                'texto' => $extra['comment'] ?? '',
                'autor' => $extra['author_name'] ?? 'Colaborador'
            ],
            'data_atual' => date('d/m/Y'),
            'app_url'    => 'https://painel.3pixeldesign.com.br'
        ];

        $dispatcher = new EmailEventDispatcher($pdo);
        $queued = $dispatcher->dispatch($eventCode, $context);

        if ($queued > 0) {
            $queueService = new EmailQueueService($pdo);
            $queueService->processQueue(5);
        }

        return true;
    } catch (Throwable $e) {
        error_log("Erro ao disparar email de tarefa ({$eventCode}): " . $e->getMessage());
        return false;
    }
}

function triggerTaskCompletedEmail(PDO $pdo, int $taskId) {
    return triggerTaskEmail($pdo, $taskId, 'task.completed');
}
