<?php
/**
 * Script de Sincronização de Entradas/Receitas do Asaas
 * Importa todas as cobranças do Asaas para a tabela local `payments`
 * Pode ser executado diretamente via HTTP/CLI ou chamado programaticamente via runAsaasInflowSync()
 */

require_once __DIR__ . '/config/database.php';

if (!function_exists('logInflowMessage')) {
    function logInflowMessage($message) {
        $logFile = __DIR__ . '/logs/sync_inflows.log';
        $logDir = dirname($logFile);
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $timestamp = date('Y-m-d H:i:s');
        @file_put_contents($logFile, "[$timestamp] $message\n", FILE_APPEND);
    }
}

if (!function_exists('fetchAsaasInflow')) {
    function fetchAsaasInflow($endpoint, $apiKey, $baseUrl) {
        $url = $baseUrl . $endpoint;
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'access_token: ' . $apiKey
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200) {
            return null;
        }
        return json_decode($response, true);
    }
}

if (!function_exists('runAsaasInflowSync')) {
    function runAsaasInflowSync($pdo = null, $apiKey = null, $baseUrl = null) {
        if (!$pdo) {
            $pdo = Database::getInstance()->getConnection();
        }

        // Carregar API Key e Base URL se não fornecidos
        if (empty($apiKey) || empty($baseUrl)) {
            $envFile = __DIR__ . '/.env';
            $defaultBaseUrl = 'https://www.asaas.com/api/v3';
            if (file_exists($envFile)) {
                $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                foreach ($lines as $line) {
                    $line = trim($line);
                    if (strpos($line, 'ASAAS_API_KEY=') === 0 && empty($apiKey)) {
                        $apiKey = trim(substr($line, strlen('ASAAS_API_KEY=')));
                    } elseif (strpos($line, 'ASAAS_ENV=') === 0 && empty($baseUrl)) {
                        $env = trim(substr($line, strlen('ASAAS_ENV=')));
                        if ($env !== 'production') {
                            $defaultBaseUrl = 'https://sandbox.asaas.com/api/v3';
                        }
                    }
                }
            }
            if (empty($baseUrl)) {
                $baseUrl = $defaultBaseUrl;
            }
        }

        if (empty($apiKey)) {
            logInflowMessage("❌ API Key do Asaas não encontrada");
            return ['success' => false, 'message' => 'API Key do Asaas não encontrada'];
        }

        try {
            // 1. Garantir que a tabela payments existe com todos os campos necessários
            $pdo->exec("CREATE TABLE IF NOT EXISTS payments (
                id INT AUTO_INCREMENT PRIMARY KEY,
                asaas_id VARCHAR(100) NOT NULL UNIQUE,
                client_id INT NULL,
                customer_asaas_id VARCHAR(100) NULL,
                customer_name VARCHAR(255) NULL,
                value DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                net_value DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                description TEXT NULL,
                billing_type VARCHAR(50) NULL,
                status VARCHAR(50) NOT NULL,
                due_date DATE NULL,
                payment_date DATE NULL,
                client_payment_date DATE NULL,
                invoice_url TEXT NULL,
                bank_slip_url TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_asaas_id (asaas_id),
                INDEX idx_client_id (client_id),
                INDEX idx_customer (customer_asaas_id),
                INDEX idx_status (status),
                INDEX idx_payment_date (payment_date),
                INDEX idx_due_date (due_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 2. Cache local de clientes para mapeamento rápido
            $clientsMap = [];
            $stmtC = $pdo->query("SELECT id, asaas_id, asaas_customer_id, merged_into_client_id, name FROM clients");
            while ($c = $stmtC->fetch(PDO::FETCH_ASSOC)) {
                $targetId = !empty($c['merged_into_client_id']) ? (int)$c['merged_into_client_id'] : (int)$c['id'];
                if (!empty($c['asaas_customer_id'])) {
                    $clientsMap[$c['asaas_customer_id']] = ['id' => $targetId, 'name' => $c['name']];
                }
                if (!empty($c['asaas_id'])) {
                    $clientsMap[$c['asaas_id']] = ['id' => $targetId, 'name' => $c['name']];
                }
            }

            // Aliases de clientes
            try {
                $stmtA = $pdo->query("SELECT a.client_id, a.asaas_customer_id, c.name FROM client_asaas_aliases a LEFT JOIN clients c ON c.id = a.client_id");
                while ($a = $stmtA->fetch(PDO::FETCH_ASSOC)) {
                    $clientsMap[$a['asaas_customer_id']] = ['id' => (int)$a['client_id'], 'name' => $a['name']];
                }
            } catch (Exception $e) {}

            logInflowMessage("--- Sincronizando Cobranças/Receitas ---");

            $offset = 0;
            $limit = 100;
            $totalInserted = 0;
            $totalUpdated = 0;
            $hasMore = true;
            $maxPages = 50; // Até 5.000 cobranças
            $pages = 0;

            $stmtCheck = $pdo->prepare("SELECT id, status, value, net_value FROM payments WHERE asaas_id = ? LIMIT 1");
            $stmtDelete = $pdo->prepare("DELETE FROM payments WHERE asaas_id = ?");

            $stmtInsert = $pdo->prepare("
                INSERT INTO payments (
                    asaas_id, client_id, customer_asaas_id, customer_name,
                    value, net_value, description, billing_type, status,
                    due_date, payment_date, client_payment_date, invoice_url, bank_slip_url,
                    created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
            ");

            $stmtUpdate = $pdo->prepare("
                UPDATE payments SET
                    client_id = ?,
                    customer_asaas_id = ?,
                    customer_name = ?,
                    value = ?,
                    net_value = ?,
                    description = ?,
                    billing_type = ?,
                    status = ?,
                    due_date = ?,
                    payment_date = ?,
                    client_payment_date = ?,
                    invoice_url = ?,
                    bank_slip_url = ?,
                    updated_at = NOW()
                WHERE asaas_id = ?
            ");

            while ($hasMore && $pages < $maxPages) {
                $url = "/payments?limit=$limit&offset=$offset";
                $res = fetchAsaasInflow($url, $apiKey, $baseUrl);

                if (!$res || !isset($res['data'])) {
                    break;
                }

                foreach ($res['data'] as $p) {
                    $asaasId = $p['id'];

                    // Se a cobrança foi deletada no Asaas, remove do banco local
                    if (!empty($p['deleted']) || ($p['status'] ?? '') === 'DELETED') {
                        $stmtDelete->execute([$asaasId]);
                        continue;
                    }

                    $custAsaasId = $p['customer'] ?? null;
                    $clientId = null;
                    $clientName = null;

                    if ($custAsaasId && isset($clientsMap[$custAsaasId])) {
                        $clientId = $clientsMap[$custAsaasId]['id'];
                        $clientName = $clientsMap[$custAsaasId]['name'];
                    }

                    $custName = !empty($p['customerName']) ? $p['customerName'] : ($clientName ?: null);
                    $val = floatval($p['value'] ?? 0);
                    $netVal = isset($p['netValue']) ? floatval($p['netValue']) : $val;
                    $desc = $p['description'] ?? 'Cobrança';
                    $billingType = $p['billingType'] ?? null;
                    $status = $p['status'] ?? 'PENDING';
                    $dueDate = !empty($p['dueDate']) ? substr($p['dueDate'], 0, 10) : null;
                    $paymentDate = !empty($p['paymentDate']) ? substr($p['paymentDate'], 0, 10) : (!empty($p['clientPaymentDate']) ? substr($p['clientPaymentDate'], 0, 10) : null);
                    $clientPmtDate = !empty($p['clientPaymentDate']) ? substr($p['clientPaymentDate'], 0, 10) : null;
                    $invoiceUrl = $p['invoiceUrl'] ?? null;
                    $bankSlipUrl = $p['bankSlipUrl'] ?? null;

                    $stmtCheck->execute([$asaasId]);
                    $exists = $stmtCheck->fetch(PDO::FETCH_ASSOC);

                    if ($exists) {
                        $stmtUpdate->execute([
                            $clientId, $custAsaasId, $custName,
                            $val, $netVal, $desc, $billingType, $status,
                            $dueDate, $paymentDate, $clientPmtDate, $invoiceUrl, $bankSlipUrl,
                            $asaasId
                        ]);
                        $totalUpdated++;
                    } else {
                        $stmtInsert->execute([
                            $asaasId, $clientId, $custAsaasId, $custName,
                            $val, $netVal, $desc, $billingType, $status,
                            $dueDate, $paymentDate, $clientPmtDate, $invoiceUrl, $bankSlipUrl
                        ]);
                        $totalInserted++;
                    }
                }

                $hasMore = !empty($res['hasMore']) && count($res['data']) === $limit;
                $offset += $limit;
                $pages++;
            }

            logInflowMessage("✅ Sincronização concluída: $totalInserted novas inseridas, $totalUpdated atualizadas.");

            return [
                'success' => true,
                'message' => 'Sincronização de receitas concluída.',
                'payments_inserted' => $totalInserted,
                'payments_updated' => $totalUpdated,
                'total_processed' => $totalInserted + $totalUpdated
            ];

        } catch (Exception $e) {
            logInflowMessage("❌ Erro na sincronização de receitas: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
}

// Execução direta (via browser ou cron)
if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $result = runAsaasInflowSync();
    echo json_encode($result);
    exit;
}
