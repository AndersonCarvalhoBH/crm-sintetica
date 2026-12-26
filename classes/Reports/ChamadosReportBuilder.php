<?php

class ChamadosReportBuilder implements ReportBuilderInterface {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function fetch(array $filters): ReportResult {
        [$whereSql, $params] = $this->buildWhere($filters);

        $kpiSql = "
            SELECT
                COUNT(*) AS total_chamados,
                SUM(CASE WHEN t.status IN ('aberto', 'open', 'em_atendimento', 'in_progress') THEN 1 ELSE 0 END) AS chamados_abertos,
                SUM(CASE WHEN t.status IN ('fechado', 'closed', 'resolvido', 'resolved') THEN 1 ELSE 0 END) AS chamados_resolvidos,
                AVG(CASE WHEN t.closed_at IS NOT NULL AND t.created_at IS NOT NULL
                    THEN TIMESTAMPDIFF(HOUR, t.created_at, t.closed_at) END) AS tempo_medio_resolucao_h
            FROM support_tickets t
            {$whereSql}
        ";
        $stmt = $this->pdo->prepare($kpiSql);
        $stmt->execute($params);
        $kpiRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $total = (int) ($kpiRow['total_chamados'] ?? 0);
        $abertos = (int) ($kpiRow['chamados_abertos'] ?? 0);
        $resolvidos = (int) ($kpiRow['chamados_resolvidos'] ?? 0);
        $tmr = round((float) ($kpiRow['tempo_medio_resolucao_h'] ?? 0), 1);

        $kpis = [
            ['id' => 'total_chamados', 'label' => 'Total de Chamados', 'value' => $total, 'format' => 'number', 'color' => 'blue'],
            ['id' => 'chamados_abertos', 'label' => 'Em Aberto / Atendimento', 'value' => $abertos, 'format' => 'number', 'color' => 'yellow'],
            ['id' => 'chamados_resolvidos', 'label' => 'Resolvidos / Fechados', 'value' => $resolvidos, 'format' => 'number', 'color' => 'emerald'],
            ['id' => 'tempo_medio_resolucao', 'label' => 'Tempo Médio Resolução (h)', 'value' => $tmr, 'format' => 'number', 'color' => 'purple'],
        ];

        $tableSql = "
            SELECT
                t.subject AS assunto,
                COALESCE(c.name, 'Geral') AS cliente,
                t.status,
                COALESCE(t.priority, 'media') AS prioridade,
                COALESCE(t.category, 'geral') AS categoria,
                t.created_at AS data_abertura,
                t.closed_at AS data_fechamento
            FROM support_tickets t
            LEFT JOIN clients c ON c.id = t.client_id
            {$whereSql}
            ORDER BY t.created_at DESC
            LIMIT 500
        ";
        $stmt = $this->pdo->prepare($tableSql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $meta = [
            'type' => 'chamados',
            'period' => [
                'start' => $filters['data_inicial'] ?? null,
                'end' => $filters['data_final'] ?? null,
                'preset' => $filters['preset'] ?? 'custom',
            ],
            'filters_applied' => $filters,
        ];

        $table = [
            'columns' => ['assunto', 'cliente', 'status', 'prioridade', 'categoria', 'data_abertura', 'data_fechamento'],
            'rows' => $rows,
            'pagination' => ['page' => 1, 'page_size' => 500, 'total' => count($rows)]
        ];

        // Gráficos
        
        // 1. Status Distribution (Pie/Doughnut)
        $statusSql = "
            SELECT COALESCE(status, 'aberto') AS label, COUNT(*) AS value
            FROM support_tickets t
            {$whereSql}
            GROUP BY status
        ";
        $stmt = $this->pdo->prepare($statusSql);
        $stmt->execute($params);
        $statusRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 2. Tickets over time (Line)
        $timelineSql = "
            SELECT 
                DATE_FORMAT(t.created_at, '%Y-%m-%d') AS dia,
                COUNT(*) AS total,
                SUM(CASE WHEN t.status IN ('fechado', 'closed', 'resolvido', 'resolved') THEN 1 ELSE 0 END) AS resolvidos
            FROM support_tickets t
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
                'series' => ['total', 'resolvidos'],
                'data' => $timelineRows
            ]
        ];

        return new ReportResult($meta, $kpis, $table, $charts);
    }

    private function buildWhere(array $filters): array {
        $where = ["1=1"];
        $params = [];

        if (!empty($filters['cliente_id'])) {
            $where[] = "t.client_id = ?";
            $params[] = $filters['cliente_id'];
        }
        if (!empty($filters['status'])) {
            $where[] = "t.status = ?";
            $params[] = $filters['status'];
        }
        if (!empty($filters['prioridade'])) {
            $where[] = "t.priority = ?";
            $params[] = $filters['prioridade'];
        }
        if (!empty($filters['categoria'])) {
            $where[] = "t.category = ?";
            $params[] = $filters['categoria'];
        }
        if (!empty($filters['responsavel_id'])) {
            $where[] = "t.assigned_user_id = ?";
            $params[] = $filters['responsavel_id'];
        }

        $whereSql = "WHERE " . implode(' AND ', $where);
        return [$whereSql, $params];
    }
}
