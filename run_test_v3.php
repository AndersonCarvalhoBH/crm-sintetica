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

header('Content-Type: text/plain');

$pdo = Database::getInstance()->getConnection();
$builders = [
    'financeiro' => new FinanceReportBuilder($pdo),
    'clientes' => new ClientesReportBuilder($pdo),
    'projetos' => new ProjetosReportBuilder($pdo),
    'tarefas' => new TarefasReportBuilder($pdo),
    'chamados' => new ChamadosReportBuilder($pdo),
    'assinaturas' => new AssinaturasReportBuilder($pdo),
];

foreach ($builders as $name => $builder) {
    try {
        $res = $builder->fetch(['data_inicial' => '2026-06-01', 'data_final' => '2026-07-31']);
        echo "[$name] OK: " . count($res->table['rows'] ?? []) . " rows, " . count($res->kpis ?? []) . " kpis\n";
    } catch (Exception $e) {
        echo "[$name] ERR: " . $e->getMessage() . "\n";
    }
}
