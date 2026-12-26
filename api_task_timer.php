<?php
/**
 * API para gerenciar o timer (play/pause) de tarefas.
 * O estado do timer é persistido em project_tasks (current_timer_start /
 * current_timer_user_id) em vez de na sessão, para não se perder se a
 * sessão expirar ou o navegador fechar antes de pausar.
 */

header('Content-Type: application/json; charset=utf-8');
session_start();

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Não autorizado']);
    exit;
}

require_once __DIR__ . '/config/database.php';

try {
    $pdo = Database::getInstance()->getConnection();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erro de conexão com o banco: ' . $e->getMessage()]);
    exit;
}

$action = $_GET['action'] ?? '';
$userId = $_SESSION['user_id'];

$body = json_decode(file_get_contents('php://input'), true) ?? [];
$taskId = (int)($body['task_id'] ?? $_REQUEST['task_id'] ?? 0);

switch ($action) {
    case 'start':
        startTimer($pdo, $taskId, $userId);
        break;
    case 'pause':
    case 'stop':
        pauseTimer($pdo, $taskId);
        break;
    case 'get_status':
        getTimerStatus($pdo, (int)($_GET['task_id'] ?? 0));
        break;
    case 'manual_time':
    case 'add_manual':
        handleManualTime($pdo, $taskId, $userId, $body);
        break;
    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Ação inválida']);
        break;
}

function startTimer($pdo, $taskId, $userId) {
    if (!$taskId) {
        echo json_encode(['success' => false, 'message' => 'ID da tarefa não informado']);
        return;
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT time_tracked, current_timer_start, current_timer_user_id FROM project_tasks WHERE id = ? FOR UPDATE");
        $stmt->execute([$taskId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$task) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => 'Tarefa não encontrada']);
            return;
        }

        if (!empty($task['current_timer_start'])) {
            $pdo->rollBack();
            $runningUserName = 'outro usuário';
            if ($task['current_timer_user_id']) {
                $stmtUser = $pdo->prepare("SELECT name FROM users WHERE id = ?");
                $stmtUser->execute([$task['current_timer_user_id']]);
                $runningUserName = $stmtUser->fetchColumn() ?: $runningUserName;
            }
            echo json_encode([
                'success' => false,
                'message' => "Esta tarefa já está com o timer ativo (iniciado por {$runningUserName})."
            ]);
            return;
        }

        // Usa o horário do próprio servidor de banco para não ter desvio de relógio com o PHP
        $now = $pdo->query("SELECT NOW()")->fetchColumn();

        $stmt = $pdo->prepare("UPDATE project_tasks SET current_timer_start = ?, current_timer_user_id = ? WHERE id = ?");
        $stmt->execute([$now, $userId, $taskId]);

        $pdo->commit();

        echo json_encode([
            'success' => true,
            'message' => 'Timer iniciado',
            'start_time' => $now,
            'total_time' => (int)$task['time_tracked']
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Erro: ' . $e->getMessage()]);
    }
}

function pauseTimer($pdo, $taskId) {
    if (!$taskId) {
        echo json_encode(['success' => false, 'message' => 'ID da tarefa não informado']);
        return;
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT current_timer_start, current_timer_user_id, hourly_rate FROM project_tasks WHERE id = ? FOR UPDATE");
        $stmt->execute([$taskId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$task || empty($task['current_timer_start'])) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => 'Nenhum timer ativo para esta tarefa']);
            return;
        }

        $timerStart = $task['current_timer_start'];
        $timerUserId = $task['current_timer_user_id'] ?: ($_SESSION['user_id'] ?? null);
        $hourlyRate = (float)($task['hourly_rate'] ?? 0.00);

        // Calcular tempo decorrido usando o relógio do banco
        $stmtDuration = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, ?, NOW()) as duration, NOW() as timer_end");
        $stmtDuration->execute([$timerStart]);
        $durRow = $stmtDuration->fetch(PDO::FETCH_ASSOC);
        $duration = max(0, (int)($durRow['duration'] ?? 0));
        $timerEnd = $durRow['timer_end'] ?? date('Y-m-d H:i:s');

        $stmt = $pdo->prepare("
            UPDATE project_tasks
            SET time_tracked = time_tracked + ?,
                current_timer_start = NULL,
                current_timer_user_id = NULL
            WHERE id = ?
        ");
        $stmt->execute([$duration, $taskId]);

        // Gravar sessão na task_time_logs
        if ($duration > 0) {
            $stmtLog = $pdo->prepare("
                INSERT INTO task_time_logs (task_id, user_id, start_time, end_time, duration_seconds, notes, entry_type, hourly_rate, created_at)
                VALUES (?, ?, ?, ?, ?, 'Sessão de trabalho (timer)', 'timer', ?, NOW())
            ");
            $stmtLog->execute([$taskId, $timerUserId, $timerStart, $timerEnd, $duration, $hourlyRate]);
        }

        $stmt = $pdo->prepare("SELECT time_tracked FROM project_tasks WHERE id = ?");
        $stmt->execute([$taskId]);
        $newTime = (int)$stmt->fetchColumn();

        $pdo->commit();

        echo json_encode([
            'success' => true,
            'message' => 'Timer pausado',
            'session_duration' => $duration,
            'total_time' => $newTime
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Erro: ' . $e->getMessage()]);
    }
}

function getTimerStatus($pdo, $taskId) {
    if (!$taskId) {
        echo json_encode(['success' => false, 'message' => 'ID da tarefa não informado']);
        return;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT t.time_tracked, t.current_timer_start,
                   TIMESTAMPDIFF(SECOND, t.current_timer_start, NOW()) as current_session,
                   u.name as running_user_name
            FROM project_tasks t
            LEFT JOIN users u ON u.id = t.current_timer_user_id
            WHERE t.id = ?
        ");
        $stmt->execute([$taskId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$task) {
            echo json_encode(['success' => false, 'message' => 'Tarefa não encontrada']);
            return;
        }

        $isRunning = !empty($task['current_timer_start']);

        echo json_encode([
            'success' => true,
            'is_running' => $isRunning,
            'total_time' => (int)$task['time_tracked'],
            'current_session' => $isRunning ? (int)$task['current_session'] : 0,
            'start_time' => $task['current_timer_start'],
            'running_user_name' => $task['running_user_name']
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Erro: ' . $e->getMessage()]);
    }
}

function handleManualTime($pdo, $taskId, $userId, $body) {
    if (!$taskId) {
        echo json_encode(['success' => false, 'message' => 'ID da tarefa não informado']);
        return;
    }

    $mode = $body['mode'] ?? 'add'; // 'add' ou 'set'
    $hours = (float)($body['hours'] ?? 0);
    $minutes = (int)($body['minutes'] ?? 0);
    $seconds = isset($body['seconds']) ? (int)$body['seconds'] : (int)round(($hours * 3600) + ($minutes * 60));
    $notes = trim($body['notes'] ?? '');
    $postComment = isset($body['post_comment']) ? (bool)$body['post_comment'] : true;

    if ($mode === 'add' && $seconds <= 0) {
        echo json_encode(['success' => false, 'message' => 'Informe as horas ou minutos a adicionar']);
        return;
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT time_tracked, current_timer_start, title, hourly_rate FROM project_tasks WHERE id = ? FOR UPDATE");
        $stmt->execute([$taskId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$task) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => 'Tarefa não encontrada']);
            return;
        }

        $currentTime = (int)($task['time_tracked'] ?? 0);

        if ($mode === 'set') {
            $newTime = max(0, $seconds);
            $diffSeconds = $newTime - $currentTime;
        } else {
            $diffSeconds = $seconds;
            $newTime = max(0, $currentTime + $diffSeconds);
        }

        $stmtUpdate = $pdo->prepare("UPDATE project_tasks SET time_tracked = ?, updated_at = NOW() WHERE id = ?");
        $stmtUpdate->execute([$newTime, $taskId]);

        // Formatação amigável do intervalo (ex: 1h 30min ou 45min)
        $absDiff = abs($diffSeconds);
        $diffHours = floor($absDiff / 3600);
        $diffMins = floor(($absDiff % 3600) / 60);
        $diffFormatted = '';
        if ($diffHours > 0) {
            $diffFormatted .= "{$diffHours}h ";
        }
        $diffFormatted .= "{$diffMins}min";
        if (empty(trim($diffFormatted))) $diffFormatted = "0min";

        // Obter nome do usuário
        $stmtUser = $pdo->prepare("SELECT name FROM users WHERE id = ?");
        $stmtUser->execute([$userId]);
        $userName = $stmtUser->fetchColumn() ?: 'Usuário';

        // Inserir comentário no histórico da tarefa se solicitado
        if ($postComment && $diffSeconds != 0) {
            $totalHours = floor($newTime / 3600);
            $totalMins = floor(($newTime % 3600) / 60);
            $totalFormatted = sprintf('%02dh%02d', $totalHours, $totalMins);

            if ($mode === 'set') {
                $commentText = "⏱️ **Tempo ajustado manualmente** por {$userName}: Total definido para **{$totalFormatted}**.";
            } else {
                $sign = ($diffSeconds >= 0) ? '+' : '-';
                $commentText = "⏱️ **Tempo manual registrado** por {$userName}: **{$sign}{$diffFormatted}** (Novo total: **{$totalFormatted}**).";
            }

            if (!empty($notes)) {
                $commentText .= "\n📝 *Motivo / Detalhes:* " . htmlspecialchars($notes);
            }

            $stmtComment = $pdo->prepare("
                INSERT INTO task_comments (task_id, user_id, comment, attachments, mentions, created_at)
                VALUES (?, ?, ?, '[]', '[]', NOW())
            ");
            $stmtComment->execute([$taskId, $userId, $commentText]);
        }

        // Registrar na tabela task_time_logs
        try {
            $hourlyRate = (float)($task['hourly_rate'] ?? 0.00);
            $stmtLog = $pdo->prepare("
                INSERT INTO task_time_logs (task_id, user_id, start_time, end_time, duration_seconds, notes, entry_type, hourly_rate, created_at)
                VALUES (?, ?, NOW(), NOW(), ?, ?, 'manual', ?, NOW())
            ");
            $stmtLog->execute([$taskId, $userId, $diffSeconds, $notes ?: 'Lançamento manual de tempo', $hourlyRate]);
        } catch (Exception $eLog) {
            // Ignora silenciosamente se houver falha de log
        }

        $pdo->commit();

        echo json_encode([
            'success' => true,
            'message' => 'Tempo gravado com sucesso!',
            'mode' => $mode,
            'total_time' => $newTime,
            'diff_seconds' => $diffSeconds,
            'formatted_time' => sprintf('%02dh%02d', floor($newTime / 3600), floor(($newTime % 3600) / 60))
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Erro ao gravar tempo: ' . $e->getMessage()]);
    }
}
