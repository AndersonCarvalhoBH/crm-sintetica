<?php
/**
 * Script de Sincronização de Saídas do Asaas (Transferências e Pagamentos de Contas)
 * Importa todas as movimentações de saída do Asaas para a tabela `expenses`
 * Pode ser executado diretamente via HTTP/CLI ou chamado programaticamente via runAsaasOutflowSync()
 */

require_once __DIR__ . '/config/database.php';

if (!function_exists('logOutflowMessage')) {
    function logOutflowMessage($message) {
        $logFile = __DIR__ . '/logs/sync_outflows.log';
        $logDir = dirname($logFile);
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $timestamp = date('Y-m-d H:i:s');
        @file_put_contents($logFile, "[$timestamp] $message\n", FILE_APPEND);
    }
}

if (!function_exists('fetchAsaasOutflow')) {
    function fetchAsaasOutflow($endpoint, $apiKey, $baseUrl) {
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

if (!function_exists('runAsaasOutflowSync')) {
    function runAsaasOutflowSync($pdo = null, $apiKey = null, $baseUrl = null, $outflowDateFrom = null) {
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
            logOutflowMessage("❌ API Key do Asaas não encontrada");
            return ['success' => false, 'message' => 'API Key do Asaas não encontrada'];
        }

        if (empty($outflowDateFrom)) {
            $outflowDateFrom = !empty($_GET['start_date']) ? $_GET['start_date'] : '2020-01-01';
        }

        try {
            // Garantir que a tabela expenses tem asaas_id
            $pdo->exec("CREATE TABLE IF NOT EXISTS expenses (
                id INT AUTO_INCREMENT PRIMARY KEY, 
                asaas_id VARCHAR(50) NULL,
                description VARCHAR(255), 
                amount DECIMAL(10,2), 
                date DATE, 
                category VARCHAR(100), 
                recurring TINYINT(1) DEFAULT 0, 
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_asaas_id (asaas_id)
            )");

            // 1. Sincronizar Transferências
            logOutflowMessage("--- Sincronizando Transferências ---");
            $transferOffset = 0;
            $transferLimit = 100;
            $totalTransfers = 0;

            do {
                $transfersRes = fetchAsaasOutflow("/transfers?limit=$transferLimit&offset=$transferOffset&dateCreated[ge]=$outflowDateFrom", $apiKey, $baseUrl);
                
                $transferHasMore = false;
                if (isset($transfersRes['data'])) {
                    $transferHasMore = $transfersRes['hasMore'] ?? false;
                    foreach ($transfersRes['data'] as $transfer) {
                        $okStatuses = ['DONE', 'CONFIRMED', 'PENDING', 'BANK_PROCESSING'];
                        if (!in_array($transfer['status'], $okStatuses)) continue;
                        
                        $asaasId = $transfer['id'];
                        
                        $stmt = $pdo->prepare("SELECT id FROM expenses WHERE asaas_id = ?");
                        $stmt->execute([$asaasId]);
                        $exists = $stmt->fetch(PDO::FETCH_ASSOC);

                        $amount = abs((float)($transfer['value'] ?? 0));
                        $rawDate = $transfer['effectiveDate'] ?? $transfer['dateCreated'] ?? date('Y-m-d');
                        $date = date('Y-m-d', strtotime($rawDate));
                        $description = 'Transferência Pix / TED - ' . ($transfer['description'] ?? $transfer['type'] ?? 'Asaas Outflow');

                        if ($exists) {
                            $stmt = $pdo->prepare("UPDATE expenses SET description = ?, amount = ?, date = ?, category = 'Asaas' WHERE id = ?");
                            $stmt->execute([$description, $amount, $date, $exists['id']]);
                        } else {
                            $stmt = $pdo->prepare("INSERT INTO expenses (asaas_id, description, amount, date, category, recurring) VALUES (?, ?, ?, ?, 'Asaas', 0)");
                            $stmt->execute([$asaasId, $description, $amount, $date]);
                            $totalTransfers++;
                        }
                    }
                    $transferOffset += $transferLimit;
                } else {
                    break;
                }
            } while ($transferHasMore);

            logOutflowMessage("✅ Total de transferências novas inseridas: $totalTransfers");

            // 2. Sincronizar Pagamentos de Contas (Bill Payments)
            logOutflowMessage("--- Sincronizando Pagamentos de Contas ---");
            $billOffset = 0;
            $billLimit = 100;
            $totalBills = 0;

            do {
                $billsRes = fetchAsaasOutflow("/bill?limit=$billLimit&offset=$billOffset", $apiKey, $baseUrl);
                
                $billHasMore = false;
                if (isset($billsRes['data'])) {
                    $billHasMore = $billsRes['hasMore'] ?? false;
                    foreach ($billsRes['data'] as $bill) {
                        $okStatuses = ['PAID', 'DONE', 'BANK_PROCESSING', 'REFUNDED'];
                        if (!in_array($bill['status'] ?? '', $okStatuses)) continue;

                        $asaasId = $bill['id'];
                        
                        $stmt = $pdo->prepare("SELECT id FROM expenses WHERE asaas_id = ?");
                        $stmt->execute([$asaasId]);
                        $exists = $stmt->fetch(PDO::FETCH_ASSOC);

                        $amount = abs((float)($bill['value'] ?? 0));
                        $rawDate = $bill['paymentDate'] ?? $bill['scheduleDate'] ?? $bill['dateCreated'] ?? date('Y-m-d');
                        $date = date('Y-m-d', strtotime($rawDate));

                        if (!empty($outflowDateFrom) && $date < $outflowDateFrom) {
                            continue;
                        }

                        $beneficiary = !empty($bill['beneficiaryName']) ? $bill['beneficiaryName'] : (!empty($bill['companyName']) ? $bill['companyName'] : '');
                        $desc = !empty($bill['description']) ? $bill['description'] : $beneficiary;
                        $description = 'Pagamento de conta' . ($desc ? ' - ' . $desc : '');

                        if ($exists) {
                            $stmt = $pdo->prepare("UPDATE expenses SET description = ?, amount = ?, date = ?, category = 'Asaas' WHERE id = ?");
                            $stmt->execute([$description, $amount, $date, $exists['id']]);
                        } else {
                            $stmt = $pdo->prepare("INSERT INTO expenses (asaas_id, description, amount, date, category, recurring) VALUES (?, ?, ?, ?, 'Asaas', 0)");
                            $stmt->execute([$asaasId, $description, $amount, $date]);
                            $totalBills++;
                        }
                    }
                    $billOffset += $billLimit;
                } else {
                    break;
                }
            } while ($billHasMore);

            logOutflowMessage("✅ Total de pagamentos de contas novos inseridos: $totalBills");

            // 3. Sincronizar Débitos Avulsos do Extrato (/financialTransactions)
            logOutflowMessage("--- Sincronizando Débitos Avulsos do Extrato (/financialTransactions) ---");
            $ftnOffset = 0;
            $ftnLimit = 50;
            $totalFtn = 0;
            $ignoreFtnTypes = ['PAYMENT_RECEIVED', 'PAYMENT_FEE', 'PAYMENT_MESSAGING_NOTIFICATION_FEE', 'TRANSFER', 'BILL_PAYMENT'];

            do {
                $ftnRes = fetchAsaasOutflow("/financialTransactions?limit=$ftnLimit&offset=$ftnOffset", $apiKey, $baseUrl);
                $ftnHasMore = false;
                if (isset($ftnRes['data'])) {
                    $ftnHasMore = $ftnRes['hasMore'] ?? false;
                    foreach ($ftnRes['data'] as $ftn) {
                        $val = floatval($ftn['value'] ?? 0);
                        if ($val >= 0 || in_array($ftn['type'] ?? '', $ignoreFtnTypes)) continue;

                        $asaasId = $ftn['id'];
                        $stmt = $pdo->prepare("SELECT id FROM expenses WHERE asaas_id = ?");
                        $stmt->execute([$asaasId]);
                        $exists = $stmt->fetch(PDO::FETCH_ASSOC);

                        $amount = abs($val);
                        $date = !empty($ftn['date']) ? substr($ftn['date'], 0, 10) : date('Y-m-d');
                        if (!empty($outflowDateFrom) && $date < $outflowDateFrom) continue;

                        $description = $ftn['description'] ?? ('Débito Asaas - ' . ($ftn['type'] ?? 'Outflow'));

                        if ($exists) {
                            $stmt = $pdo->prepare("UPDATE expenses SET description = ?, amount = ?, date = ?, category = 'Asaas' WHERE id = ?");
                            $stmt->execute([$description, $amount, $date, $exists['id']]);
                        } else {
                            $stmt = $pdo->prepare("INSERT INTO expenses (asaas_id, description, amount, date, category, recurring) VALUES (?, ?, ?, ?, 'Asaas', 0)");
                            $stmt->execute([$asaasId, $description, $amount, $date]);
                            $totalFtn++;
                        }
                    }
                    $ftnOffset += $ftnLimit;
                } else {
                    break;
                }
            } while ($ftnHasMore);

            logOutflowMessage("✅ Total de débitos avulsos inseridos: $totalFtn");

            return [
                'success' => true, 
                'message' => "Sincronização de saídas concluída com sucesso (histórico desde $outflowDateFrom)",
                'transfers_inserted' => $totalTransfers,
                'bills_inserted' => $totalBills,
                'other_debits_inserted' => $totalFtn
            ];

        } catch (Exception $e) {
            logOutflowMessage("❌ Erro na sincronização: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
}

// Execução direta (via browser ou cron)
if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $result = runAsaasOutflowSync();
    echo json_encode($result);
    exit;
}
