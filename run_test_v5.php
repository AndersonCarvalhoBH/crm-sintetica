<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/Reports/ReportResult.php';
require_once __DIR__ . '/classes/Reports/ReportBuilderInterface.php';
require_once __DIR__ . '/classes/Reports/FinanceReportBuilder.php';
require_once __DIR__ . '/classes/Reports/ClientesReportBuilder.php';
require_once __DIR__ . '/classes/Reports/ProjetosReportBuilder.php';
require_once __DIR__ . '/classes/Reports/TarefasReportBuilder.php';
require_once __DIR__ . '/classes/Reports/ChamadosReportBuilder.php';
require_once __DIR__ . '/classes/Reports/AssinaturasReportBuilder.php';

header('Content-Type: text/plain');

$pdo = Database::getInstance()->getConnection();
$builders = [
    'F' => new FinanceReportBuilder($pdo),
    'C' => new ClientesReportBuilder($pdo),
    'P' => new ProjetosReportBuilder($pdo),
    'T' => new TarefasReportBuilder($pdo),
    'H' => new ChamadosReportBuilder($pdo),
    'A' => new AssinaturasReportBuilder($pdo),
];

$out = [];
foreach ($builders as $name => $builder) {
    try {
        $r = $builder->fetch(['data_inicial' => '2026-06-01', 'data_final' => '2026-07-31']);
        $out[] = "$name:OK(" . count($r->table['rows'] ?? []) . ")";
    } catch (Exception $e) {
        $out[] = "$name:ERR(" . substr($e->getMessage(), 0, 30) . ")";
    }
}
echo implode(" | ", $out);
