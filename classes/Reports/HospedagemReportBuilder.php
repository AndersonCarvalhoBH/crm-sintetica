<?php

class HospedagemReportBuilder implements ReportBuilderInterface {
    private PDO $pdo;
    private array $cityCache = [];

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function fetch(array $filters): ReportResult {
        [$whereSql, $params] = $this->buildWhere($filters);

        // 1. KPIs
        $kpiSql = "
            SELECT 
                COUNT(*) AS total_hospedagens,
                SUM(CASE WHEN ha.suspended = 0 THEN 1 ELSE 0 END) AS ativas,
                SUM(CASE WHEN ha.suspended = 1 THEN 1 ELSE 0 END) AS suspensas
            FROM hosting_accounts ha
            LEFT JOIN whm_servers ws ON ws.id = ha.whm_server_id
            {$whereSql}
        ";
        $stmt = $this->pdo->prepare($kpiSql);
        $stmt->execute($params);
        $kpiRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $total = (int)($kpiRow['total_hospedagens'] ?? 0);
        $ativas = (int)($kpiRow['ativas'] ?? 0);
        $suspensas = (int)($kpiRow['suspensas'] ?? 0);

        // Buscar total de uso de disco
        $diskSql = "
            SELECT ha.disk_used, ha.disk_limit
            FROM hosting_accounts ha
            LEFT JOIN whm_servers ws ON ws.id = ha.whm_server_id
            {$whereSql}
        ";
        $stmtDisk = $this->pdo->prepare($diskSql);
        $stmtDisk->execute($params);
        $diskRows = $stmtDisk->fetchAll(PDO::FETCH_ASSOC);

        $totalDiskMB = 0;
        foreach ($diskRows as $dr) {
            $u = $dr['disk_used'] ?? '';
            if (preg_match('/([\d\.]+)\s*G/i', $u, $m)) {
                $totalDiskMB += (float)$m[1] * 1024;
            } elseif (preg_match('/([\d\.]+)\s*M/i', $u, $m)) {
                $totalDiskMB += (float)$m[1];
            } elseif (is_numeric($u)) {
                $totalDiskMB += (float)$u;
            }
        }

        $formattedDisk = $totalDiskMB >= 1024 ? round($totalDiskMB / 1024, 2) . ' GB' : round($totalDiskMB, 0) . ' MB';

        $kpis = [
            ['id' => 'total_hospedagens', 'label' => 'Total de Hospedagens', 'value' => $total, 'format' => 'number', 'color' => 'blue'],
            ['id' => 'hospedagens_ativas', 'label' => 'Contas Ativas', 'value' => $ativas, 'format' => 'number', 'color' => 'emerald'],
            ['id' => 'hospedagens_suspensas', 'label' => 'Contas Suspensas', 'value' => $suspensas, 'format' => 'number', 'color' => 'red'],
            ['id' => 'uso_disco_total', 'label' => 'Uso Total de Disco', 'value' => $formattedDisk, 'format' => 'text', 'color' => 'purple'],
        ];

        // 2. Tabela Analítica
        $tableSql = "
            SELECT
                ha.domain AS dominio,
                ha.username AS usuario,
                COALESCE(ha.plan, '-') AS plano,
                COALESCE(ha.ip, '-') AS ip,
                IF(ha.suspended = 1, 'suspensa', 'ativa') AS status,
                CONCAT(COALESCE(ha.disk_used, '0M'), ' / ', COALESCE(ha.disk_limit, 'unlimited')) AS uso_disco,
                COALESCE(ws.name, 'Servidor WHM') AS servidor,
                COALESCE(ha.start_date, DATE_FORMAT(ha.created_at, '%d/%m/%Y')) AS data_inicio
            FROM hosting_accounts ha
            LEFT JOIN whm_servers ws ON ws.id = ha.whm_server_id
            {$whereSql}
            ORDER BY ha.domain ASC
            LIMIT 500
        ";
        $stmtTable = $this->pdo->prepare($tableSql);
        $stmtTable->execute($params);
        $rows = $stmtTable->fetchAll(PDO::FETCH_ASSOC);

        $meta = [
            'type' => 'hospedagem',
            'period' => [
                'start' => $filters['data_inicial'] ?? null,
                'end' => $filters['data_final'] ?? null,
                'preset' => $filters['preset'] ?? 'custom',
            ],
            'filters_applied' => $filters,
        ];

        $table = [
            'columns' => ['dominio', 'usuario', 'plano', 'ip', 'status', 'uso_disco', 'servidor', 'data_inicio'],
            'rows' => $rows,
            'pagination' => ['page' => 1, 'page_size' => 500, 'total' => count($rows)]
        ];

        // 3. Gráficos
        
        // 1. Status Dist (Ativa vs Suspensa)
        $statusSql = "
            SELECT 
                IF(ha.suspended = 1, 'Suspensa', 'Ativa') AS label, 
                COUNT(*) AS value
            FROM hosting_accounts ha
            LEFT JOIN whm_servers ws ON ws.id = ha.whm_server_id
            {$whereSql}
            GROUP BY label
        ";
        $stmtStatus = $this->pdo->prepare($statusSql);
        $stmtStatus->execute($params);
        $statusRows = $stmtStatus->fetchAll(PDO::FETCH_ASSOC);

        // 2. Plan Dist
        $planSql = "
            SELECT 
                COALESCE(NULLIF(ha.plan, ''), 'Sem Plano') AS label, 
                COUNT(*) AS value
            FROM hosting_accounts ha
            LEFT JOIN whm_servers ws ON ws.id = ha.whm_server_id
            {$whereSql}
            GROUP BY label
            ORDER BY value DESC
            LIMIT 10
        ";
        $stmtPlan = $this->pdo->prepare($planSql);
        $stmtPlan->execute($params);
        $planRows = $stmtPlan->fetchAll(PDO::FETCH_ASSOC);

        // 3. Server Dist
        $serverSql = "
            SELECT 
                COALESCE(ws.name, 'Servidor Principal') AS label, 
                COUNT(*) AS value
            FROM hosting_accounts ha
            LEFT JOIN whm_servers ws ON ws.id = ha.whm_server_id
            {$whereSql}
            GROUP BY label
        ";
        $stmtServer = $this->pdo->prepare($serverSql);
        $stmtServer->execute($params);
        $serverRows = $stmtServer->fetchAll(PDO::FETCH_ASSOC);

        $charts = [
            [
                'id' => 'status_dist',
                'type' => 'doughnut',
                'series' => ['value'],
                'data' => $statusRows
            ],
            [
                'id' => 'plan_dist',
                'type' => 'pie',
                'series' => ['value'],
                'data' => $planRows
            ],
            [
                'id' => 'server_dist',
                'type' => 'bar',
                'series' => ['value'],
                'data' => $serverRows
            ]
        ];

        return new ReportResult($meta, $kpis, $table, $charts);
    }

    private function buildWhere(array $filters): array {
        $where = ["1=1"];
        $params = [];

        if (isset($filters['status']) && $filters['status'] !== '') {
            $st = strtolower($filters['status']);
            if ($st === 'ativa' || $st === 'active' || $st === '0') {
                $where[] = "ha.suspended = 0";
            } elseif ($st === 'suspensa' || $st === 'suspended' || $st === '1') {
                $where[] = "ha.suspended = 1";
            }
        }

        if (!empty($filters['whm_server_id']) || !empty($filters['servidor_id'])) {
            $sId = (int)($filters['whm_server_id'] ?? $filters['servidor_id']);
            $where[] = "ha.whm_server_id = ?";
            $params[] = $sId;
        }

        if (!empty($filters['plano'])) {
            $where[] = "ha.plan LIKE ?";
            $params[] = '%' . $filters['plano'] . '%';
        }

        $whereSql = "WHERE " . implode(' AND ', $where);
        return [$whereSql, $params];
    }
}
