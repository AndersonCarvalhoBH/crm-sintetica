<?php

class TarefasReportBuilder implements ReportBuilderInterface {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function fetch(array $filters): ReportResult {
        [$whereSql, $params] = $this->buildWhere($filters);

        $kpiSql = "
            SELECT
                COUNT(*) AS total_tarefas,
                SUM(CASE WHEN t.status IN ('concluida', 'concluido', 'done') THEN 1 ELSE 0 END) AS tarefas_concluidas,
                SUM(CASE WHEN t.status NOT IN ('concluida', 'concluido', 'done') THEN 1 ELSE 0 END) AS tarefas_pendentes,
                SUM(CASE WHEN t.due_date IS NOT NULL AND t.due_date < NOW() AND t.status NOT IN ('concluida', 'concluido', 'done') THEN 1 ELSE 0 END) AS tarefas_atrasadas
            FROM project_tasks t
            {$whereSql}
        ";
        $stmt = $this->pdo->prepare($kpiSql);
        $stmt->execute($params);
        $kpiRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $total = (int) ($kpiRow['total_tarefas'] ?? 0);
        $concluidas = (int) ($kpiRow['tarefas_concluidas'] ?? 0);
        $pendentes = (int) ($kpiRow['tarefas_pendentes'] ?? 0);
        $atrasadas = (int) ($kpiRow['tarefas_atrasadas'] ?? 0);

        $kpis = [
            ['id' => 'total_tarefas', 'label' => 'Total de Tarefas', 'value' => $total, 'format' => 'number', 'color' => 'blue'],
            ['id' => 'tarefas_concluidas', 'label' => 'Concluídas', 'value' => $concluidas, 'format' => 'number', 'color' => 'emerald'],
            ['id' => 'tarefas_pendentes', 'label' => 'Pendentes', 'value' => $pendentes, 'format' => 'number', 'color' => 'yellow'],
            ['id' => 'tarefas_atrasadas', 'label' => 'Atrasadas', 'value' => $atrasadas, 'format' => 'number', 'color' => 'red']
        ];

        $tableSql = "
            SELECT
                t.title AS titulo,
                COALESCE(p.name, 'Geral') AS projeto,
                COALESCE(t.assigned_to, '-') AS responsavel,
                t.status,
                COALESCE(t.priority, 'media') AS prioridade,
                t.due_date AS vencimento,
                t.created_at AS data_criacao
            FROM project_tasks t
            LEFT JOIN projects p ON p.id = t.project_id
            {$whereSql}
            ORDER BY t.created_at DESC
            LIMIT 500
        ";
        $stmt = $this->pdo->prepare($tableSql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $meta = [
            'type' => 'tarefas',
            'period' => [
                'start' => $filters['data_inicial'] ?? null,
                'end' => $filters['data_final'] ?? null,
                'preset' => $filters['preset'] ?? 'custom',
            ],
            'filters_applied' => $filters,
        ];

        $table = [
            'columns' => ['titulo', 'projeto', 'responsavel', 'status', 'prioridade', 'vencimento', 'data_criacao'],
            'rows' => $rows,
            'pagination' => ['page' => 1, 'page_size' => 500, 'total' => count($rows)]
        ];

        // Gráficos
        
        // 1. Status Dist
        $statusSql = "
            SELECT COALESCE(status, 'pendente') AS label, COUNT(*) AS value
            FROM project_tasks t
            {$whereSql}
            GROUP BY status
        ";
        $stmt = $this->pdo->prepare($statusSql);
        $stmt->execute($params);
        $statusRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 2. Priority Dist
        $prioritySql = "
             SELECT COALESCE(priority, 'normal') AS label, COUNT(*) AS value
             FROM project_tasks t
             {$whereSql}
             GROUP BY priority
        ";
        $stmt = $this->pdo->prepare($prioritySql);
        $stmt->execute($params);
        $priorityRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $charts = [
            [
                'id' => 'status_dist',
                'type' => 'doughnut',
                'series' => ['value'],
                'data' => $statusRows
            ],
            [
                'id' => 'prioridade_dist',
                'type' => 'bar',
                'series' => ['value'],
                'data' => $priorityRows
            ]
        ];

        return new ReportResult($meta, $kpis, $table, $charts);
    }

    private function buildWhere(array $filters): array {
        $where = ["1=1"];
        $params = [];

        if (!empty($filters['status'])) {
            $where[] = "t.status = ?";
            $params[] = $filters['status'];
        }
        if (!empty($filters['prioridade'])) {
            $where[] = "t.priority = ?";
            $params[] = $filters['prioridade'];
        }
        if (!empty($filters['responsavel_id'])) {
            $where[] = "t.assigned_to = ?";
            $params[] = $filters['responsavel_id'];
        }
        if (!empty($filters['projeto_id'])) {
            $where[] = "t.project_id = ?";
            $params[] = $filters['projeto_id'];
        }
        if (!empty($filters['vencimento_ini'])) {
            $where[] = "t.due_date >= ?";
            $params[] = $filters['vencimento_ini'];
        }
        if (!empty($filters['vencimento_fim'])) {
            $where[] = "t.due_date <= ?";
            $params[] = $filters['vencimento_fim'];
        }

        $whereSql = "WHERE " . implode(' AND ', $where);
        return [$whereSql, $params];
    }
}
