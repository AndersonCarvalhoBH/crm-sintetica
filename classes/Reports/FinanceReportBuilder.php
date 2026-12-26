<?php

class FinanceReportBuilder implements ReportBuilderInterface {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    private function getAsaasApiKey(): string {
        $envPaths = [
            __DIR__ . '/../../.env',
            __DIR__ . '/../.env',
            __DIR__ . '/.env'
        ];
        foreach ($envPaths as $envFile) {
            if (file_exists($envFile)) {
                $content = file_get_contents($envFile);
                if (preg_match('/ASAAS_API_KEY\s*=\s*(.*)/', $content, $matches)) {
                    $key = trim($matches[1]);
                    return trim($key, '"\'');
                }
            }
        }
        return '';
    }

    private function fetchAsaas(string $endpoint, string $apiKey): array {
        if (empty($apiKey)) return [];
        $ch = curl_init('https://www.asaas.com/api/v3' . $endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'access_token: ' . $apiKey,
            'Content-Type: application/json'
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 12);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            $data = json_decode($response, true);
            return is_array($data['data'] ?? null) ? $data['data'] : [];
        }
        return [];
    }

    public function fetch(array $filters): ReportResult {
        $dtIniStr = $filters['data_inicial'] ?? date('Y-m-01');
        $dtFimStr = $filters['data_final'] ?? date('Y-m-t');

        $clientId = !empty($filters['cliente_id']) ? (int)$filters['cliente_id'] : null;
        $tipoMov = !empty($filters['tipo_mov']) ? strtolower($filters['tipo_mov']) : null;

        // Mapeamento local de clientes
        $clientsMap = [];
        try {
            $stmt = $this->pdo->query("SELECT id, name, asaas_customer_id, asaas_id FROM clients");
            while ($c = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($c['asaas_customer_id'])) {
                    $clientsMap[$c['asaas_customer_id']] = $c['name'];
                }
                if (!empty($c['asaas_id'])) {
                    $clientsMap[$c['asaas_id']] = $c['name'];
                }
                $clientsMap['id_' . $c['id']] = $c['name'];
            }
        } catch (Exception $e) {}

        $rows = [];
        $taxasAsaas = 0.0;
        $apiKey = $this->getAsaasApiKey();

        // 1. Buscar Pagamentos do Asaas (Recebidos no período)
        if (!empty($apiKey)) {
            $asaasReceived = $this->fetchAsaas("/payments?paymentDate[ge]={$dtIniStr}&paymentDate[le]={$dtFimStr}&status=RECEIVED,CONFIRMED,RECEIVED_IN_CASH&limit=500", $apiKey);
            foreach ($asaasReceived as $p) {
                $cId = $p['customer'] ?? '';
                $clientName = $clientsMap[$cId] ?? ($p['customerName'] ?? 'Cliente Asaas');
                $grossVal = (float)($p['value'] ?? 0);
                $netFromAsaas = isset($p['netValue']) ? (float)$p['netValue'] : $grossVal;
                
                // Taxa de notificação/mensagem Asaas + taxa de processamento
                $notifFee = 0.99;
                $processingFee = $grossVal - $netFromAsaas;
                $totalFee = $processingFee + $notifFee;
                $realNetVal = $netFromAsaas - $notifFee;
                $taxasAsaas += $totalFee;

                $rows[] = [
                    'data' => $p['paymentDate'] ?? $p['clientPaymentDate'] ?? $p['dueDate'] ?? $dtIniStr,
                    'tipo' => 'receita',
                    'categoria' => 'Cobrança Asaas',
                    'forma_pagamento' => $p['billingType'] ?? 'ASAAS',
                    'status' => $p['status'] ?? 'RECEIVED',
                    'cliente' => $clientName,
                    'plano' => '-',
                    'valor' => $grossVal,
                    'taxa' => $totalFee,
                    'valor_liquido' => $realNetVal
                ];
            }

            // 2. Buscar Pagamentos Pendentes/Vencidos do Asaas no período
            $asaasDue = $this->fetchAsaas("/payments?dueDate[ge]={$dtIniStr}&dueDate[le]={$dtFimStr}&status=PENDING,OVERDUE&limit=500", $apiKey);
            foreach ($asaasDue as $p) {
                $cId = $p['customer'] ?? '';
                $clientName = $clientsMap[$cId] ?? ($p['customerName'] ?? 'Cliente Asaas');

                $rows[] = [
                    'data' => $p['dueDate'] ?? $dtIniStr,
                    'tipo' => 'receita',
                    'categoria' => 'Cobrança Asaas',
                    'forma_pagamento' => $p['billingType'] ?? 'ASAAS',
                    'status' => $p['status'] ?? 'PENDING',
                    'cliente' => $clientName,
                    'plano' => '-',
                    'valor' => (float)($p['value'] ?? 0),
                    'taxa' => 0,
                    'valor_liquido' => (float)($p['value'] ?? 0)
                ];
            }
        }

        // 3. Buscar Pagamentos Manuais no banco local
        try {
            $sqlMp = "
                SELECT 
                    DATE(COALESCE(mp.paid_at, mp.due_date, mp.created_at)) AS data,
                    'receita' AS tipo,
                    'PIX / Manual' AS categoria,
                    COALESCE(mp.payment_method, 'PIX_DIRETO') AS forma_pagamento,
                    CASE WHEN mp.paid_at IS NOT NULL THEN 'RECEIVED' ELSE 'PENDING' END AS status,
                    COALESCE(mp.client_name, c.name, 'Cliente') AS cliente,
                    '-' AS plano,
                    COALESCE(mp.paid_value, mp.original_value, 0) AS valor,
                    0 AS taxa,
                    COALESCE(mp.paid_value, mp.original_value, 0) AS valor_liquido
                FROM manual_payments mp
                LEFT JOIN clients c ON c.id = mp.client_id
                WHERE DATE(COALESCE(mp.paid_at, mp.due_date, mp.created_at)) BETWEEN ? AND ?
                ORDER BY mp.id DESC LIMIT 500
            ";
            $stmt = $this->pdo->prepare($sqlMp);
            $stmt->execute([$dtIniStr, $dtFimStr]);
            $mpRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (is_array($mpRows)) {
                $rows = array_merge($rows, $mpRows);
            }
        } catch (Exception $e) {}

        // 4. Buscar Cobranças Avulsas no banco local
        try {
            $sqlOt = "
                SELECT 
                    DATE(COALESCE(ot.paid_at, ot.due_date, ot.created_at)) AS data,
                    'receita' AS tipo,
                    'Cobrança Avulsa' AS categoria,
                    COALESCE(ot.payment_method, 'ASAAS') AS forma_pagamento,
                    COALESCE(ot.status, 'PENDING') AS status,
                    COALESCE(c.name, ot.customer_name, 'Cliente') AS cliente,
                    '-' AS plano,
                    COALESCE(ot.total_amount, 0) AS valor,
                    0 AS taxa,
                    COALESCE(ot.total_amount, 0) AS valor_liquido
                FROM one_time_charges ot
                LEFT JOIN clients c ON c.id = ot.client_id
                WHERE DATE(COALESCE(ot.paid_at, ot.due_date, ot.created_at)) BETWEEN ? AND ?
                ORDER BY ot.id DESC LIMIT 500
            ";
            $stmt = $this->pdo->prepare($sqlOt);
            $stmt->execute([$dtIniStr, $dtFimStr]);
            $otRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (is_array($otRows)) {
                $rows = array_merge($rows, $otRows);
            }
        } catch (Exception $e) {}

        // 5. Buscar Despesas no banco local
        try {
            $sqlExp = "
                SELECT 
                    COALESCE(ex.date, DATE(ex.created_at)) AS data,
                    'despesa' AS tipo,
                    COALESCE(ex.category, 'Despesa Operacional') AS categoria,
                    'Transferência' AS forma_pagamento,
                    'pago' AS status,
                    'Empresa' AS cliente,
                    '-' AS plano,
                    COALESCE(ex.amount, 0) AS valor,
                    0 AS taxa,
                    COALESCE(ex.amount, 0) AS valor_liquido
                FROM expenses ex
                WHERE (COALESCE(ex.date, DATE(ex.created_at)) BETWEEN ? AND ?)
                ORDER BY ex.date DESC LIMIT 500
            ";
            $stmt = $this->pdo->prepare($sqlExp);
            $stmt->execute([$dtIniStr, $dtFimStr]);
            $expRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (is_array($expRows)) {
                $rows = array_merge($rows, $expRows);
            }
        } catch (Exception $e) {}

        // Filtrar por tipo de movimentação se selecionado
        if ($tipoMov) {
            $rows = array_filter($rows, function($r) use ($tipoMov) {
                return strtolower($r['tipo']) === $tipoMov;
            });
        }

        // Ordenar por data decrescente
        usort($rows, function($a, $b) {
            return strtotime($b['data'] ?? '1970-01-01') - strtotime($a['data'] ?? '1970-01-01');
        });

        $totalReceitasBruto = 0.0;
        $totalReceitasLiquido = 0.0;
        $totalDespesas = 0.0;
        $valorEmAberto = 0.0;
        $valorOverdue = 0.0;
        $qtdReceitasPagas = 0;
        $dailyChart = [];

        foreach ($rows as $r) {
            $v = (float)$r['valor'];
            $st = strtoupper($r['status']);
            $tipo = strtolower($r['tipo']);
            $dStr = substr($r['data'] ?? date('Y-m-d'), 0, 10);

            if (!isset($dailyChart[$dStr])) {
                $dailyChart[$dStr] = ['dia' => $dStr, 'receita' => 0, 'despesa' => 0];
            }

            if ($tipo === 'receita') {
                if (in_array($st, ['PAID', 'RECEIVED', 'CONFIRMED', 'PAGO', 'RECEIVED_IN_CASH'])) {
                    $totalReceitasBruto += $v;
                    $vLiq = (float)($r['valor_liquido'] ?? $v);
                    $totalReceitasLiquido += $vLiq;
                    $qtdReceitasPagas++;
                    $dailyChart[$dStr]['receita'] += $v;
                } else if (in_array($st, ['PENDING', 'OVERDUE', 'VENCIDO', 'PENDENTE'])) {
                    $valorEmAberto += $v;
                    if (in_array($st, ['OVERDUE', 'VENCIDO'])) {
                        $valorOverdue += $v;
                    }
                }
            } else if ($tipo === 'despesa') {
                if (in_array($st, ['PAID', 'RECEIVED', 'PAGO', 'CONCLUIDO'])) {
                    $totalDespesas += $v;
                    $dailyChart[$dStr]['despesa'] += $v;
                }
            }
        }

        ksort($dailyChart);
        $chartRows = array_values($dailyChart);

        $saldoLiquido = $totalReceitasLiquido - $totalDespesas;

        $kpis = [
            ['id' => 'total_receitas', 'label' => 'Total de Receitas', 'value' => $totalReceitasBruto, 'currency' => 'BRL', 'format' => 'currency', 'color' => 'emerald'],
            ['id' => 'entradas_liquidas', 'label' => 'Entradas (Líquido)', 'value' => $totalReceitasLiquido, 'currency' => 'BRL', 'format' => 'currency', 'color' => 'emerald'],
            ['id' => 'total_despesas', 'label' => 'Total de Despesas', 'value' => $totalDespesas, 'currency' => 'BRL', 'format' => 'currency', 'color' => 'red'],
            ['id' => 'saldo_liquido', 'label' => 'Saldo Líquido', 'value' => $saldoLiquido, 'currency' => 'BRL', 'format' => 'currency', 'color' => 'blue'],
            ['id' => 'taxas_asaas', 'label' => 'Taxas Asaas', 'value' => $taxasAsaas, 'currency' => 'BRL', 'format' => 'currency', 'color' => 'yellow'],
            ['id' => 'ticket_medio', 'label' => 'Ticket Médio', 'value' => $qtdReceitasPagas > 0 ? $totalReceitasBruto / $qtdReceitasPagas : 0, 'currency' => 'BRL', 'format' => 'currency', 'color' => 'purple'],
            ['id' => 'valor_em_aberto', 'label' => 'Valor em Aberto', 'value' => $valorEmAberto, 'currency' => 'BRL', 'format' => 'currency', 'color' => 'yellow'],
            ['id' => 'inadimplencia', 'label' => 'Inadimplência', 'value' => ($totalReceitasBruto + $valorOverdue) > 0 ? ($valorOverdue / ($totalReceitasBruto + $valorOverdue)) * 100 : 0, 'unit' => '%', 'format' => 'percent', 'color' => 'red'],
        ];

        $meta = [
            'type' => 'financeiro',
            'period' => [
                'start' => $filters['data_inicial'] ?? null,
                'end' => $filters['data_final'] ?? null,
                'preset' => $filters['preset'] ?? 'custom',
            ],
            'filters_applied' => $filters,
        ];

        $table = [
            'columns' => ['data', 'tipo', 'categoria', 'forma_pagamento', 'status', 'cliente', 'valor'],
            'rows' => array_values($rows),
            'pagination' => ['page' => 1, 'page_size' => 500, 'total' => count($rows)]
        ];

        $charts = [
            [
                'id' => 'financial_evolution',
                'type' => 'line',
                'series' => ['receita', 'despesa'],
                'data' => $chartRows
            ]
        ];

        return new ReportResult($meta, $kpis, $table, $charts);
    }

    private function buildWhere(array $filters): array {
        return ["1=1", []];
    }
}
