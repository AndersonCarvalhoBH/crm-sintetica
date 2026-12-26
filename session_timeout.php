<?php
/**
 * session_timeout.php — Controle e Keep-Alive de Sessão (12 Horas = 43.200s)
 *
 * Impede que a limpeza automática de /tmp do cPanel derrube a sessão em 15-24 min,
 * mantendo o usuário conectado por 12 horas de inatividade real.
 */
header('Content-Type: application/json; charset=utf-8');
ini_set('session.gc_maxlifetime', '43200');
session_start();

$timeout_duration = 43200; // 12 horas em segundos

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['status' => 'not_logged_in']);
    exit;
}

$now = time();
if (!isset($_SESSION['last_activity'])) {
    $_SESSION['last_activity'] = $now;
}

// Expirar apenas se passou de 12 horas sem atividade real
if (($now - (int)$_SESSION['last_activity']) > $timeout_duration) {
    session_unset();
    session_destroy();
    echo json_encode(['status' => 'timeout']);
    exit;
}

// Se houve interação real do usuário na aba, renova o relógio de 12h e o cookie
$hadUserInteraction = !empty($_POST['user_active']) || !empty($_GET['user_active']);
if ($hadUserInteraction) {
    $_SESSION['last_activity'] = $now;
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    @setcookie(session_name(), session_id(), [
        'expires'  => $now + $timeout_duration,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}

// Toca a sessão no disco (_heartbeat) para que o GC do cPanel nunca apague o arquivo em 15 min
$_SESSION['_heartbeat'] = $now;

$remaining_time = max(0, $timeout_duration - ($now - (int)$_SESSION['last_activity']));
echo json_encode([
    'status'         => 'active',
    'remaining_time' => $remaining_time
]);
