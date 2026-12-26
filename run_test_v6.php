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
    'Financeiro' => new FinanceReportBuilder($pdo),
    'Clientes' => new ClientesReportBuilder($pdo),
    'Projetos' => new ProjetosReportBuilder($pdo),
    'Tarefas' => new TarefasReportBuilder($pdo),
    'Chamados' => new ChamadosReportBuilder($pdo),
    'Assinaturas' => new AssinaturasReportBuilder($pdo),
];

foreach ($builders as $name => $builder) {
    try {
        $r = $builder->fetch(['data_inicial' => '2026-06-01', 'data_final' => '2026-07-31']);
        echo "$name: OK (" . count($r->table['rows'] ?? []) . " registros)\n";
    } catch (Exception $e) {
        echo "$name: ERRO (" . $e->getMessage() . ")\n";
    }
}
