<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Reports/ReportResult.php';
require_once __DIR__ . '/classes/Reports/ReportBuilderInterface.php';
require_once __DIR__ . '/classes/Reports/FinanceReportBuilder.php';
require_once __DIR__ . '/classes/Reports/ClientesReportBuilder.php';
require_once __DIR__ . '/classes/Reports/ProjetosReportBuilder.php';
require_once __DIR__ . '/classes/Reports/TarefasReportBuilder.php';
require_once __DIR__ . '/classes/Reports/ChamadosReportBuilder.php';
require_once __DIR__ . '/classes/Reports/AssinaturasReportBuilder.php';

header('Content-Type: application/json');

$pdo = Database::getInstance()->getConnection();
$builders = [
    'fin' => new FinanceReportBuilder($pdo),
    'cli' => new ClientesReportBuilder($pdo),
    'prj' => new ProjetosReportBuilder($pdo),
    'tar' => new TarefasReportBuilder($pdo),
    'cha' => new ChamadosReportBuilder($pdo),
    'ass' => new AssinaturasReportBuilder($pdo),
];

$res = [];
foreach ($builders as $name => $builder) {
    try {
        $r = $builder->fetch(['data_inicial' => '2026-06-01', 'data_final' => '2026-07-31']);
        $res[$name] = "OK (" . count($r->table['rows'] ?? []) . " rows)";
    } catch (Exception $e) {
        $res[$name] = "ERR: " . $e->getMessage();
    }
}

echo json_encode($res, JSON_PRETTY_PRINT);
