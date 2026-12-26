<?php

class AssinaturasReportBuilder implements ReportBuilderInterface {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function fetch(array $filters): ReportResult {
        [$whereSql, $params] = $this->buildWhere($filters);

        $kpiSql = "
            SELECT
                SUM(CASE WHEN s.status IN ('ativa', 'active') THEN s.amount ELSE 0 END) AS mrr,
                COUNT(CASE WHEN s.status IN ('ativa', 'active') THEN 1 END) AS assinaturas_ativas,
                COUNT(DISTINCT CASE WHEN s.status IN ('ativa', 'active') THEN s.client_id END) AS clientes_ativos,
                COUNT(CASE WHEN s.status IN ('cancelada', 'inactive', 'canceled') THEN 1 END) AS canceladas
            FROM subscriptions s
            {$whereSql}
        ";
        $stmt = $this->pdo->prepare($kpiSql);
        $stmt->execute($params);
        $kpiRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $mrr = (float) ($kpiRow['mrr'] ?? 0);
        $ativas = (int) ($kpiRow['assinaturas_ativas'] ?? 0);
        $canceladas = (int) ($kpiRow['canceladas'] ?? 0);
        $clientesAtivos = (int) ($kpiRow['clientes_ativos'] ?? 0);

        $kpis = [
            ['id' => 'mrr', 'label' => 'MRR Recorrente', 'value' => $mrr, 'currency' => 'BRL', 'format' => 'currency', 'color' => 'emerald'],
            ['id' => 'churn_rate', 'label' => 'Churn Rate (%)', 'value' => $ativas > 0 ? round(($canceladas / max(1, $ativas)) * 100, 2) : 0, 'unit' => '%', 'format' => 'percent', 'color' => 'red'],
            ['id' => 'arpu', 'label' => 'ARPU (Ticket Médio)', 'value' => $clientesAtivos > 0 ? round($mrr / $clientesAtivos, 2) : 0, 'currency' => 'BRL', 'format' => 'currency', 'color' => 'purple'],
            ['id' => 'assinaturas_ativas', 'label' => 'Assinaturas Ativas', 'value' => $ativas, 'format' => 'number', 'color' => 'blue'],
        ];

        $tableSql = "
            SELECT
                COALESCE(c.name, 'Cliente') AS cliente,
                COALESCE(s.plan_id, 'Padrão') AS plano,
                s.status,
                s.next_billing_date AS proxima_cobranca,
                s.amount AS valor,
                s.created_at AS data_inicio
            FROM subscriptions s
            LEFT JOIN clients c ON c.id = s.client_id
            {$whereSql}
            ORDER BY s.created_at DESC
            LIMIT 500
        ";
        $stmt = $this->pdo->prepare($tableSql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $meta = [
            'type' => 'assinaturas',
            'period' => [
                'start' => $filters['data_inicial'] ?? null,
                'end' => $filters['data_final'] ?? null,
                'preset' => $filters['preset'] ?? 'custom',
            ],
            'filters_applied' => $filters,
        ];

        $table = [
            'columns' => ['cliente', 'plano', 'status', 'proxima_cobranca', 'valor', 'data_inicio'],
            'rows' => $rows,
            'pagination' => ['page' => 1, 'page_size' => 500, 'total' => count($rows)]
        ];

        // Gráficos
        
        // 1. Status Dist
        $statusSql = "
            SELECT COALESCE(status, 'ativa') AS label, COUNT(*) AS value
            FROM subscriptions s
            {$whereSql}
            GROUP BY status
        ";
        $stmt = $this->pdo->prepare($statusSql);
        $stmt->execute($params);
        $statusRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 2. Timeline
        $timelineSql = "
            SELECT 
                DATE_FORMAT(s.created_at, '%Y-%m-%d') AS dia,
                COUNT(*) AS novas,
                SUM(CASE WHEN s.status IN ('cancelada', 'canceled') THEN 1 ELSE 0 END) AS canceladas
            FROM subscriptions s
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
                'series' => ['novas', 'canceladas'],
                'data' => $timelineRows
            ]
        ];

        return new ReportResult($meta, $kpis, $table, $charts);
    }

    private function buildWhere(array $filters): array {
        $where = ["1=1"];
        $params = [];

        if (!empty($filters['cliente_id'])) {
            $where[] = "s.client_id = ?";
            $params[] = $filters['cliente_id'];
        }
        if (!empty($filters['status'])) {
            $where[] = "s.status = ?";
            $params[] = $filters['status'];
        }
        if (!empty($filters['renovacao_ini'])) {
            $where[] = "s.next_billing_date >= ?";
            $params[] = $filters['renovacao_ini'];
        }
        if (!empty($filters['renovacao_fim'])) {
            $where[] = "s.next_billing_date <= ?";
            $params[] = $filters['renovacao_fim'];
        }

        $whereSql = "WHERE " . implode(' AND ', $where);
        return [$whereSql, $params];
    }
}
