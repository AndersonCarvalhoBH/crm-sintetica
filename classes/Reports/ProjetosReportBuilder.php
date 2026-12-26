<?php

class ProjetosReportBuilder implements ReportBuilderInterface {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function fetch(array $filters): ReportResult {
        [$whereSql, $params] = $this->buildWhere($filters);

        $kpiSql = "
            SELECT
                SUM(CASE WHEN p.status IN ('em_andamento','pausado','ativo','em_desenvolvimento') THEN 1 ELSE 0 END) AS projetos_ativos,
                SUM(CASE WHEN p.status IN ('concluido','entregue') THEN 1 ELSE 0 END) AS projetos_concluidos,
                SUM(CASE WHEN p.due_date IS NOT NULL AND p.due_date < NOW() AND p.status NOT IN ('concluido','entregue') THEN 1 ELSE 0 END) AS projetos_atrasados,
                AVG(CASE WHEN p.status IN ('concluido','entregue') AND p.start_date IS NOT NULL
                    THEN DATEDIFF(p.updated_at, p.start_date) END) AS tempo_medio_execucao
            FROM projects p
            {$whereSql}
        ";
        $stmt = $this->pdo->prepare($kpiSql);
        $stmt->execute($params);
        $kpiRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $kpis = [
            ['id' => 'projetos_ativos', 'label' => 'Projetos Ativos', 'value' => (int) ($kpiRow['projetos_ativos'] ?? 0), 'format' => 'number', 'color' => 'blue'],
            ['id' => 'projetos_concluidos', 'label' => 'Concluídos', 'value' => (int) ($kpiRow['projetos_concluidos'] ?? 0), 'format' => 'number', 'color' => 'emerald'],
            ['id' => 'projetos_atrasados', 'label' => 'Atrasados', 'value' => (int) ($kpiRow['projetos_atrasados'] ?? 0), 'format' => 'number', 'color' => 'red'],
            ['id' => 'tempo_medio_execucao', 'label' => 'Tempo Médio (dias)', 'value' => round((float) ($kpiRow['tempo_medio_execucao'] ?? 0), 1), 'format' => 'number', 'color' => 'purple']
        ];

        $tableSql = "
            SELECT
                p.name AS nome,
                COALESCE(c.name, 'Sem Cliente') AS cliente,
                p.status,
                p.due_date AS prazo,
                CASE WHEN p.due_date IS NOT NULL AND p.due_date < NOW() AND p.status NOT IN ('concluido','entregue') THEN 'atrasado' ELSE 'no_prazo' END AS situacao_prazo,
                p.start_date AS data_inicio,
                p.updated_at AS ultima_atualizacao
            FROM projects p
            LEFT JOIN clients c ON c.id = p.client_id
            {$whereSql}
            ORDER BY p.created_at DESC
            LIMIT 500
        ";
        $stmt = $this->pdo->prepare($tableSql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $meta = [
            'type' => 'projetos',
            'period' => [
                'start' => $filters['data_inicial'] ?? null,
                'end' => $filters['data_final'] ?? null,
                'preset' => $filters['preset'] ?? 'custom',
            ],
            'filters_applied' => $filters,
        ];

        $table = [
            'columns' => ['nome', 'cliente', 'status', 'prazo', 'situacao_prazo', 'data_inicio', 'ultima_atualizacao'],
            'rows' => $rows,
            'pagination' => ['page' => 1, 'page_size' => 500, 'total' => count($rows)]
        ];

        // Gráficos
        
        // 1. Status Distribution
        $statusSql = "
            SELECT COALESCE(status, 'em_andamento') AS label, COUNT(*) AS value
            FROM projects p
            {$whereSql}
            GROUP BY status
        ";
        $stmt = $this->pdo->prepare($statusSql);
        $stmt->execute($params);
        $statusRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 2. Timeline
        $timelineSql = "
            SELECT 
                DATE_FORMAT(p.created_at, '%Y-%m-%d') AS dia,
                COUNT(*) AS novos,
                SUM(CASE WHEN p.status IN ('concluido','entregue') THEN 1 ELSE 0 END) AS concluidos
            FROM projects p
            {$whereSql}
            GROUP BY dia
            ORDER BY dia
            LIMIT 30
        ";
        $stmt = $this->pdo->prepare($timelineSql);
        $stmt->execute($params);
        $timelineRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $charts = [
            [
                'id' => 'status_dist',
                'type' => 'doughnut',
                'series' => ['value'],
                'data' => $statusRows
            ],
            [
                'id' => 'evolution',
                'type' => 'line',
                'series' => ['novos', 'concluidos'],
                'data' => $timelineRows
            ]
        ];

        return new ReportResult($meta, $kpis, $table, $charts);
    }

    private function buildWhere(array $filters): array {
        $where = ["1=1"];
        $params = [];

        if (!empty($filters['cliente_id'])) {
            $where[] = "p.client_id = ?";
            $params[] = $filters['cliente_id'];
        }
        if (!empty($filters['status'])) {
            $where[] = "p.status = ?";
            $params[] = $filters['status'];
        }
        if (!empty($filters['prazo'])) {
            if ($filters['prazo'] === 'atrasado') {
                $where[] = "p.due_date < NOW() AND p.status NOT IN ('concluido','entregue')";
            } elseif ($filters['prazo'] === 'no_prazo') {
                $where[] = "(p.due_date >= NOW() OR p.due_date IS NULL)";
            }
        }
        if (!empty($filters['inicio_ini'])) {
            $where[] = "p.start_date >= ?";
            $params[] = $filters['inicio_ini'];
        }
        if (!empty($filters['inicio_fim'])) {
            $where[] = "p.start_date <= ?";
            $params[] = $filters['inicio_fim'];
        }

        $whereSql = "WHERE " . implode(' AND ', $where);
        return [$whereSql, $params];
    }
}
