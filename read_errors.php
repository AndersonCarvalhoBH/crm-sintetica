<?php
header('Content-Type: text/plain; charset=utf-8');
ini_set('display_errors', 1);
error_reporting(E_ALL);

$logs = ['error_log', '../error_log', 'uploads/error_log'];
foreach ($logs as $log) {
    if (file_exists($log)) {
        echo "=== LOG: $log ===\n";
        echo file_get_contents($log);
        echo "\n\n";
    }
}
