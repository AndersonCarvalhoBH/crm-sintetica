<?php
/**
 * cron_social_publisher.php — Agendador Automático de Publicações de Social Media (Módulo 4)
 *
 * Como configurar no cPanel > Cron Jobs (a cada 5 ou 15 minutos):
 * /usr/local/bin/php /home/SEU_USUARIO/public_html/cron_social_publisher.php >/dev/null 2>&1
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    session_start();
    if (($_SESSION['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('Acesso restrito.');
    }
    header('Content-Type: application/json; charset=utf-8');
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Agency360Schema.php';
require_once __DIR__ . '/classes/AISocialService.php';

try {
    $pdo = Database::getInstance()->getConnection();
    Agency360Schema::ensure($pdo);
    $service = new AISocialService($pdo);
    $report = $service->processScheduledQueue();

    if ($isCli) {
        echo "[" . date('Y-m-d H:i:s') . "] Social Publisher: processados={$report['processed']}, publicados={$report['published']}, falhas={$report['failed']}\n";
    } else {
        echo json_encode(['success' => true, 'report' => $report]);
    }
} catch (Throwable $e) {
    if ($isCli) {
        fwrite(STDERR, "ERRO cron_social_publisher: " . $e->getMessage() . "\n");
        exit(1);
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

