<?php

// Ficha do Cliente - Detalhes completos com planos e assinaturas
session_start();
header('Content-Type: text/html; charset=utf-8');

// Verificação de segurança reforçada
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    header('Location: login.php');
    exit;
}

// Se for cliente, redirecionar para dashboard do cliente
if ($_SESSION['role'] === 'client') {
    header('Location: dashboard_cliente.php');
    exit;
}

// Apenas admin pode acessar ficha_cliente.php
if ($_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit;
}

// Carregar configurações ANTES de usar
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/helpers/permission_restrictions.php';

// Faltava esta checagem: qualquer admin (independente do Tipo de Usuário) conseguia
// abrir a ficha de qualquer cliente, mesmo sem a permissão de módulo 'clientes'.
if (!userHasPermission('clientes')) {
    header('Location: admin.php');
    exit;
}

$whmModuleEnabled = isModuleEnabled('hospedagem');
$planosModuleEnabled = isModuleEnabled('planos');

function tempoComoCliente($createdAt) {
    if (empty($createdAt)) return null;
    $inicio = new DateTime($createdAt);
    $agora = new DateTime();
    $diff = $inicio->diff($agora);

    $partes = [];
    if ($diff->y > 0) $partes[] = $diff->y . ($diff->y == 1 ? ' ano' : ' anos');
    if ($diff->m > 0) $partes[] = $diff->m . ($diff->m == 1 ? ' mês' : ' meses');
    if ($diff->d > 0 || empty($partes)) $partes[] = $diff->d . ($diff->d == 1 ? ' dia' : ' dias');

    if (count($partes) <= 1) return $partes[0] ?? '0 dias';
    $ultimo = array_pop($partes);
    return implode(', ', $partes) . ' e ' . $ultimo;
}

// Segurança adicional - verificar se usuário realmente é admin no banco
try {
    $pdo = Database::getInstance()->getConnection();
    $stmt = $pdo->prepare("SELECT role FROM users WHERE id = ? AND role = 'admin'");
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();
    
    if (!$user) {
        // Usuário não é admin ou não existe
        session_destroy();
        header('Location: login.php');
        exit;
    }
} catch (Exception $e) {
    // Se houver erro na verificação, negar acesso
    session_destroy();
    header('Location: login.php');
    exit;
}

$config = require __DIR__ . '/config/config.php';
$apiKey = $config['asaas']['api_key'] ?? '';
$clientUsers = [];
$internalUsers = [];
$defaultGraceDays = 10;

$clientId = $_GET['id'] ?? null;
$message = '';
$error = '';

function getPlanValueColumn(PDO $pdo) {
    $stmt = $pdo->query("SHOW COLUMNS FROM plans LIKE 'price'");
    if ($stmt && $stmt->fetch()) {
        return 'price';
    }
    $stmt = $pdo->query("SHOW COLUMNS FROM plans LIKE 'monthly_value'");
    if ($stmt && $stmt->fetch()) {
        return 'monthly_value';
    }
    $stmt = $pdo->query("SHOW COLUMNS FROM plans LIKE 'monthly_price'");
    if ($stmt && $stmt->fetch()) {
        return 'monthly_price';
    }
    return 'price';
}

function getPlanActiveColumn(PDO $pdo) {
    $stmt = $pdo->query("SHOW COLUMNS FROM plans LIKE 'active'");
    if ($stmt && $stmt->fetch()) {
        return 'active';
    }
    return 'is_active';
}

function columnExists(PDO $pdo, $table, $column) {
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table) || !preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
        return false;
    }
    $stmt = $pdo->query("SHOW COLUMNS FROM `$table` LIKE '{$column}'");
    if (!$stmt) {
        return false;
    }
    return (bool) $stmt->fetchColumn();
}

function tableExists(PDO $pdo, $table) {
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
        return false;
    }
    $stmt = $pdo->query("SHOW TABLES LIKE '{$table}'");
    return (bool) $stmt->fetchColumn();
}

function saveUploadedImage($file, $targetDir, $prefix) {
    if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Erro no upload da imagem');
    }

    if ($file['size'] > 2 * 1024 * 1024) {
        throw new Exception('Imagem excede 2MB');
    }

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp'
    ];

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    if (!isset($allowed[$mime])) {
        throw new Exception('Formato de imagem nao permitido');
    }

    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }

    $filename = $prefix . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowed[$mime];
    $path = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . $filename;

    if (!move_uploaded_file($file['tmp_name'], $path)) {
        throw new Exception('Falha ao salvar imagem');
    }

    $relativeDir = str_replace('\\', '/', str_replace(__DIR__, '', $targetDir));
    $relativeDir = $relativeDir === '' ? '/uploads' : $relativeDir;
    return $relativeDir . '/' . $filename;
}

if (!$clientId) {
    header('Location: admin.php');
    exit;
}

try {
    $pdo = Database::getInstance()->getConnection();
    $hasLogoColumn = columnExists($pdo, 'clients', 'logo_url');
    
    // Buscar dados do cliente
    $stmt = $pdo->prepare("SELECT * FROM clients WHERE id = ?");
    $stmt->execute([$clientId]);
    $client = $stmt->fetch();

    if (!$client) {
        header('Location: admin.php');
        exit;
    }

    // Restrição "Ver só clientes/projetos alocados": bloqueia acesso direto pela
    // URL a um cliente em que o usuário não tem nenhum projeto alocado. A lista
    // "Projetos do Cliente" em si é filtrada em api_projects.php?action=list.
    $scopedToAllocated = userMustScopeToAllocatedProjects();
    if ($scopedToAllocated) {
        $allocatedClientIds = getAllocatedClientIds($pdo, $_SESSION['user_id']);
        if (!in_array((int) $clientId, $allocatedClientIds, true)) {
            header('Location: admin.php');
            exit;
        }
    }

    // Restrição "Ocultar valores financeiros" e controles granulares de visualização
    $hideClientValues = userMustHideClientValues();
    $hidePaymentHistory = userMustHidePaymentHistory();
    $hideContracts = userMustHideProjectContracts();
    $hideProposals = userMustHideProjectProposals();
    $hideChecklists = userMustHideProjectTab('checklists');

    // Situação do cliente (Assinatura Ativa/Cancelada, Avulso, Suspenso, Inadimplente)
    require_once __DIR__ . '/helpers/client_situacao_helper.php';
    $hadBillingHistory = false;
    try {
        $stmtHist = $pdo->prepare("
            SELECT EXISTS (
                SELECT 1 FROM projects p2
                LEFT JOIN (
                    SELECT project_id, MAX(id) AS max_id FROM project_billing GROUP BY project_id
                ) pbx2 ON pbx2.project_id = p2.id
                LEFT JOIN project_billing pb2 ON pb2.id = pbx2.max_id
                WHERE p2.client_id = ?
                  AND (pb2.id IS NULL OR pb2.mode IN ('PLAN', 'MANUAL'))
            ) AS teve
        ");
        $stmtHist->execute([$clientId]);
        $hadBillingHistory = (bool) $stmtHist->fetchColumn();
    } catch (Throwable $e) {
        // project_billing pode não existir em ambientes antigos — degrada para "sem histórico".
    }
    $situacaoCliente = resolveClientSituacao($client['status'], $client['current_subscription_value'] ?? 0, $hadBillingHistory);

    // Buscar planos disponíveis
    $planValueColumn = getPlanValueColumn($pdo);
    $planActiveColumn = getPlanActiveColumn($pdo);
    $stmt = $pdo->query("SELECT * FROM plans WHERE {$planActiveColumn} = 1 ORDER BY {$planValueColumn} ASC");
    $plans = $stmt->fetchAll();

    // Buscar servidores WHM ativos
    $whmServers = [];
    if (tableExists($pdo, 'whm_servers')) {
        try {
            $stmt = $pdo->query("SELECT id, name, api_base_url FROM whm_servers WHERE is_active = 1 ORDER BY name");
            $whmServers = $stmt->fetchAll();
        } catch (Throwable $e) {
            $whmServers = [];
        }
    }
    
    // Buscar assinatura atual do cliente
    $stmt = $pdo->prepare("
        SELECT s.*, p.name as plan_name, p.description as plan_description 
        FROM subscriptions s 
        LEFT JOIN plans p ON s.plan_id = p.id 
        WHERE s.client_id = ? 
        ORDER BY s.created_at DESC 
        LIMIT 1
    ");
    $stmt->execute([$clientId]);
    $subscription = $stmt->fetch();
    
    // Buscar histórico de cobranças do Asaas
    $payments = [];
    $asaasBaseUrl = $config['asaas']['base_url'] ?? '';
    if (empty($asaasBaseUrl)) {
        $asaasBaseUrl = ($config['asaas']['env'] ?? 'production') === 'production'
            ? 'https://www.asaas.com/api/v3'
            : 'https://sandbox.asaas.com/api/v3';
    }
    $asaasBaseUrl = rtrim($asaasBaseUrl, '/');
    $asaasWebBase = ($config['asaas']['env'] ?? 'production') === 'production'
        ? 'https://www.asaas.com'
        : 'https://sandbox.asaas.com';
    require_once __DIR__ . '/helpers/client_alias_helper.php';
    $asaasCustomerId = $client['asaas_customer_id'] ?? $client['asaas_id'] ?? null;
    $clientAsaasAccounts = getClientAsaasIds($pdo, (int)$clientId);
    if (empty($clientAsaasAccounts) && !empty($asaasCustomerId)) {
        $clientAsaasAccounts[$asaasCustomerId] = $client['name'];
    }

    if (!empty($clientAsaasAccounts) && !empty($apiKey)) {
        $allPayments = [];
        $seenPaymentIds = [];
        
        foreach ($clientAsaasAccounts as $targetCusId => $accLabel) {
            $offset = 0;
            $limit = 100;
            do {
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, "{$asaasBaseUrl}/payments?customer={$targetCusId}&limit={$limit}&offset={$offset}&sort=dueDate&order=desc");
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'access_token: ' . $apiKey,
                    'Content-Type: application/json'
                ]);
                
                $response = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                
                if ($httpCode === 200) {
                    $paymentsData = json_decode($response, true);
                    $batch = $paymentsData['data'] ?? [];
                    foreach ($batch as $pItem) {
                        if (!isset($seenPaymentIds[$pItem['id']])) {
                            $seenPaymentIds[$pItem['id']] = true;
                            $pItem['source_account_label'] = (count($clientAsaasAccounts) > 1) ? $accLabel : '';
                            $allPayments[] = $pItem;
                        }
                    }
                    $hasMore = $paymentsData['hasMore'] ?? false;
                    $offset += $limit;
                } else {
                    $hasMore = false;
                }
            } while ($hasMore);
        }
        
        usort($allPayments, function($a, $b) {
            return strcmp($b['dueDate'] ?? '', $a['dueDate'] ?? '');
        });
        
        $payments = $allPayments;
        
        // Buscar notes locais
        if (!empty($payments)) {
                $paymentIds = array_column($payments, 'id');
                $placeholders = implode(',', array_fill(0, count($paymentIds), '?'));
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS payment_notes (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        asaas_payment_id VARCHAR(50) NOT NULL UNIQUE,
                        note TEXT NULL,
                        receipt_url VARCHAR(500) NULL,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        INDEX idx_asaas_pymt_note (asaas_payment_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                    
                    $stmt = $pdo->prepare("SELECT asaas_payment_id, note, receipt_url FROM payment_notes WHERE asaas_payment_id IN ($placeholders)");
                    $stmt->execute($paymentIds);
                    $notesResult = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    
                    $notesMap = [];
                    foreach ($notesResult as $nr) {
                        $notesMap[$nr['asaas_payment_id']] = [
                            'note' => $nr['note'],
                            'receipt_url' => $nr['receipt_url']
                        ];
                    }
                    
                    foreach ($payments as &$p) {
                        $p['local_note'] = $notesMap[$p['id']]['note'] ?? '';
                        $p['receipt_url'] = $notesMap[$p['id']]['receipt_url'] ?? '';
                    }
                    unset($p);
                } catch (\Exception $e) {
                    // fall back
                }
            }
        }

    // Buscar pagamentos manuais / PIX cadastrados localmente
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS manual_payments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            asaas_payment_id VARCHAR(50) NULL,
            asaas_customer_id VARCHAR(50) NULL,
            client_id INT NULL,
            charge_id INT NULL,
            client_name VARCHAR(200) NOT NULL,
            client_email VARCHAR(200) NULL,
            client_document VARCHAR(20) NULL,
            description VARCHAR(500) NULL,
            billing_type VARCHAR(50) NULL,
            original_value DECIMAL(10,2) NOT NULL,
            paid_value DECIMAL(10,2) NOT NULL,
            due_date DATE NULL,
            paid_at DATETIME NULL,
            payment_method VARCHAR(50) DEFAULT 'PIX_DIRETO',
            status VARCHAR(20) DEFAULT 'RECEIVED',
            notes TEXT NULL,
            receipt_url VARCHAR(500) NULL,
            asaas_deleted TINYINT(1) DEFAULT 0,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_asaas_payment (asaas_payment_id),
            INDEX idx_client (client_id),
            INDEX idx_paid_at (paid_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        
        $sqlManual = "SELECT * FROM manual_payments WHERE client_id = ?";
        $paramsManual = [$clientId];
        if (!empty($clientAsaasAccounts)) {
            $custPlaceholders = implode(',', array_fill(0, count($clientAsaasAccounts), '?'));
            $sqlManual .= " OR (asaas_customer_id IN ($custPlaceholders))";
            $paramsManual = array_merge($paramsManual, array_keys($clientAsaasAccounts));
        } elseif (!empty($asaasCustomerId)) {
            $sqlManual .= " OR (asaas_customer_id = ? AND asaas_customer_id IS NOT NULL AND asaas_customer_id <> '')";
            $paramsManual[] = $asaasCustomerId;
        }
        $sqlManual .= " ORDER BY due_date DESC, id DESC";
        $stmtM = $pdo->prepare($sqlManual);
        $stmtM->execute($paramsManual);
        $manualRows = $stmtM->fetchAll(PDO::FETCH_ASSOC);

        $existingAsaasIds = array_column($payments, 'id');
        foreach ($manualRows as $mr) {
            if (!empty($mr['asaas_payment_id']) && in_array($mr['asaas_payment_id'], $existingAsaasIds)) {
                continue;
            }
            $payments[] = [
                'id' => 'PIX-' . $mr['id'],
                'manual_id' => $mr['id'],
                'is_manual' => true,
                'origin' => 'manual',
                'description' => $mr['description'] ?: 'Pagamento PIX Direto',
                'value' => (float)($mr['paid_value'] > 0 ? $mr['paid_value'] : $mr['original_value']),
                'dueDate' => $mr['due_date'] ?: ($mr['paid_at'] ? substr($mr['paid_at'], 0, 10) : date('Y-m-d')),
                'paidAt' => $mr['paid_at'],
                'status' => $mr['status'] ?: 'RECEIVED',
                'billingType' => $mr['payment_method'] ?: 'PIX_DIRETO',
                'local_note' => $mr['notes'] ?? '',
                'receipt_url' => $mr['receipt_url'] ?? ''
            ];
        }
        
        usort($payments, function($a, $b) {
            $dA = strtotime($a['dueDate'] ?? $a['paidAt'] ?? '1970-01-01');
            $dB = strtotime($b['dueDate'] ?? $b['paidAt'] ?? '1970-01-01');
            return $dB - $dA;
        });

    } catch (Exception $e) {
        // Ignora falha de tabela local
    }
    
    // Buscar usuarios (contatos) do cliente
    $stmt = $pdo->prepare("SELECT * FROM client_users WHERE client_id = ? ORDER BY is_primary DESC, created_at ASC");
    $stmt->execute([$clientId]);
    $clientUsers = $stmt->fetchAll();

    // Buscar usuarios internos (nao clientes) para membros do projeto
    try {
        $stmt = $pdo->query("SELECT id, name, email FROM users WHERE role <> 'client' AND status = 'active' ORDER BY name ASC");
        $internalUsers = $stmt->fetchAll();
    } catch (Throwable $e) {
        $internalUsers = [];
    }

    try {
        $stmt = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'billing.grace_days_default' LIMIT 1");
        $value = $stmt ? $stmt->fetchColumn() : null;
        if ($value !== null && $value !== false && $value !== '') {
            $defaultGraceDays = (int)$value;
        }
    } catch (Throwable $e) {
        try {
            $stmt = $pdo->query("SELECT `value` FROM app_settings WHERE `key` = 'billing.grace_days_default' LIMIT 1");
            $value = $stmt ? $stmt->fetchColumn() : null;
            if ($value !== null && $value !== false && $value !== '') {
                $defaultGraceDays = (int)$value;
            }
        } catch (Throwable $e2) {}
    }

    // Resumo financeiro consolidado (Total já pago / investido pelo cliente, pendente e vencido)
    $clientFinancialStats = [
        'paid_total'    => 0.0,
        'paid_count'    => 0,
        'pending_total' => 0.0,
        'pending_count' => 0,
        'overdue_total' => 0.0,
        'overdue_count' => 0,
    ];
    $seenPaidAsaasIds = [];
    foreach ($payments as $pmtItem) {
        $pmtStatus = strtoupper($pmtItem['status'] ?? '');
        $pmtVal = (float)($pmtItem['value'] ?? 0);
        if (!empty($pmtItem['id'])) {
            $seenPaidAsaasIds[$pmtItem['id']] = true;
        }
        if (!empty($pmtItem['manual_id'])) {
            $seenPaidAsaasIds['PIX-' . $pmtItem['manual_id']] = true;
            $seenPaidAsaasIds[(string)$pmtItem['manual_id']] = true;
        }
        if (in_array($pmtStatus, ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH', 'PAID'], true)) {
            $clientFinancialStats['paid_total'] += $pmtVal;
            $clientFinancialStats['paid_count']++;
        } elseif ($pmtStatus === 'OVERDUE') {
            $clientFinancialStats['overdue_total'] += $pmtVal;
            $clientFinancialStats['overdue_count']++;
        } elseif (in_array($pmtStatus, ['PENDING', 'AWAITING_RISK_ANALYSIS'], true)) {
            $clientFinancialStats['pending_total'] += $pmtVal;
            $clientFinancialStats['pending_count']++;
        }
    }

    // Incluir cobranças avulsas locais (one_time_charges) pagas que não estejam duplicadas na lista do Asaas
    try {
        if (tableExists($pdo, 'one_time_charges')) {
            $stmtOtc = $pdo->prepare("SELECT id, asaas_payment_id, COALESCE(paid_value, total_amount) AS val, status, due_date, paid_at FROM one_time_charges WHERE client_id = ?");
            $stmtOtc->execute([$clientId]);
            $otcRows = $stmtOtc->fetchAll(PDO::FETCH_ASSOC);

            // Mapear pagamentos recebidos (valor e data) já computados no Asaas/manual para evitar dupla contagem
            $matchedPmtIndices = [];

            foreach ($otcRows as $otcRow) {
                $otcStatus = strtolower($otcRow['status'] ?? '');
                $otcVal = (float)($otcRow['val'] ?? 0);
                if ($otcStatus !== 'paid' || $otcVal <= 0.0) {
                    continue;
                }

                // 1. Deduplicação direta por ID do Asaas ou PIX manual
                if (!empty($otcRow['asaas_payment_id']) && isset($seenPaidAsaasIds[$otcRow['asaas_payment_id']])) {
                    continue;
                }

                // 2. Deduplicação inteligente por correspondência de valor e data aproximada (<= 3 dias)
                $otcDate = $otcRow['paid_at'] ? substr($otcRow['paid_at'], 0, 10) : ($otcRow['due_date'] ?: '');
                $isDuplicate = false;
                if (!empty($otcDate)) {
                    foreach ($payments as $idx => $pmt) {
                        if (isset($matchedPmtIndices[$idx])) continue;
                        $pStatus = strtoupper($pmt['status'] ?? '');
                        if (!in_array($pStatus, ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH', 'PAID'], true)) continue;

                        $pVal = (float)($pmt['value'] ?? 0);
                        $pDate = $pmt['paidAt'] ? substr($pmt['paidAt'], 0, 10) : ($pmt['dueDate'] ?: '');

                        if (abs($pVal - $otcVal) < 0.01) {
                            $diffDays = (!empty($pDate) && !empty($otcDate)) ? abs(strtotime($pDate) - strtotime($otcDate)) / 86400 : 0;
                            if ($diffDays <= 3) {
                                $matchedPmtIndices[$idx] = true;
                                $isDuplicate = true;
                                break;
                            }
                        }
                    }
                }

                if ($isDuplicate) {
                    continue;
                }

                $clientFinancialStats['paid_total'] += $otcVal;
                $clientFinancialStats['paid_count']++;
            }
        }
    } catch (Throwable $e) {}

    // Resumo dos projetos (quantidade e valor total, incluindo contas mescladas)
    $projectsSummary = [
        'total' => 0,
        'active' => 0,
        'value' => 0.0,
        'dev_value' => 0.0
    ];
    try {
        $mergedClientIds = [(int)$clientId];
        try {
            $stmtMerged = $pdo->prepare("SELECT id FROM clients WHERE merged_into_client_id = ?");
            $stmtMerged->execute([$clientId]);
            $childIds = $stmtMerged->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($childIds)) {
                $mergedClientIds = array_unique(array_merge($mergedClientIds, array_map('intval', $childIds)));
            }
        } catch (Throwable $eM) {}
        $inClientPlaceholders = implode(',', array_fill(0, count($mergedClientIds), '?'));

        if (tableExists($pdo, 'project_billing')) {
            $stmt = $pdo->prepare("
                SELECT 
                    COUNT(DISTINCT p.id) AS total,
                    SUM(CASE WHEN p.status = 'active' THEN 1 ELSE 0 END) AS active_count,
                    SUM(
                        CASE WHEN p.status = 'active' THEN
                            CASE
                                WHEN pb.mode = 'MANUAL' THEN COALESCE(pb.manual_amount, 0)
                                WHEN pb.mode IN ('NONE', 'PIX') THEN 0
                                ELSE COALESCE(pl.{$planValueColumn}, pl.price, 0)
                            END
                        ELSE 0 END
                    ) AS active_value,
                    SUM(CASE WHEN p.status = 'active' THEN COALESCE(p.development_value, 0) ELSE 0 END) AS dev_value
                FROM projects p
                LEFT JOIN (
                    SELECT project_id, MAX(id) AS latest_id
                    FROM project_billing
                    GROUP BY project_id
                ) pbx ON pbx.project_id = p.id
                LEFT JOIN project_billing pb ON pb.id = pbx.latest_id
                LEFT JOIN plans pl ON pl.id = COALESCE(pb.plan_id, p.plan_id)
                WHERE p.client_id IN ({$inClientPlaceholders}) AND p.deleted_at IS NULL
            ");
        } else {
            $stmt = $pdo->prepare("
                SELECT 
                    COUNT(*) AS total,
                    SUM(CASE WHEN p.status = 'active' THEN 1 ELSE 0 END) AS active_count,
                    SUM(CASE WHEN p.status = 'active' THEN COALESCE(pl.{$planValueColumn}, pl.price, 0) ELSE 0 END) AS active_value,
                    SUM(CASE WHEN p.status = 'active' THEN COALESCE(p.development_value, 0) ELSE 0 END) AS dev_value
                FROM projects p
                LEFT JOIN plans pl ON p.plan_id = pl.id
                WHERE p.client_id IN ({$inClientPlaceholders}) AND p.deleted_at IS NULL
            ");
        }
        $stmt->execute(array_values($mergedClientIds));
        $row = $stmt->fetch();
        if ($row) {
            $projectsSummary['total'] = (int)$row['total'];
            $projectsSummary['active'] = (int)$row['active_count'];
            $projectsSummary['value'] = (float)$row['active_value'];
            $projectsSummary['dev_value'] = (float)($row['dev_value'] ?? 0);
        }
        // Garantir que a situação do cliente reflita a recorrência real dos projetos ativos
        $effectiveSubValue = max((float)($client['current_subscription_value'] ?? 0), $projectsSummary['value']);
        $situacaoCliente = resolveClientSituacao($client['status'], $effectiveSubValue, $hadBillingHistory || $projectsSummary['total'] > 0);
    } catch (Throwable $e) {
        // tabela pode nao existir ainda
    }

    // Garantir contato principal (usuario)
    if (empty($clientUsers)) {
        if (!empty($client['email'])) {
            $defaultPassword = preg_replace('/\D/', '', $client['cpf_cnpj'] ?? '');
            if (empty($defaultPassword)) {
                $defaultPassword = bin2hex(random_bytes(4));
            }
            $hashedPassword = password_hash($defaultPassword, PASSWORD_DEFAULT);

            $stmt = $pdo->prepare("
                INSERT INTO client_users (
                    client_id, name, email, phone, mobile_phone, password,
                    role, is_primary, is_active, must_change_password,
                    created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, 'principal', 1, 1, 1, NOW(), NOW())
            ");

            $stmt->execute([
                $clientId,
                $client['name'],
                $client['email'],
                $client['phone'] ?? null,
                $client['mobile_phone'] ?? null,
                $hashedPassword
            ]);

            $primaryUserId = $pdo->lastInsertId();
            try {
                $stmt = $pdo->prepare("UPDATE clients SET primary_user_id = ? WHERE id = ?");
                $stmt->execute([$primaryUserId, $clientId]);
            } catch (Exception $e) {
                // coluna pode nao existir
            }

            $stmt = $pdo->prepare("SELECT * FROM client_users WHERE client_id = ? ORDER BY is_primary DESC, created_at ASC");
            $stmt->execute([$clientId]);
            $clientUsers = $stmt->fetchAll();
        } else {
            if (empty($error)) {
                $error = 'Cliente sem email. Cadastre um email para criar o contato principal.';
            }
        }
    }
    
    if (!empty($clientUsers)) {
        $hasPrimary = false;
        foreach ($clientUsers as $user) {
            if (!empty($user['is_primary'])) {
                $hasPrimary = true;
                break;
            }
        }

        if (!$hasPrimary) {
            $stmt = $pdo->prepare("UPDATE client_users SET is_primary = 1 WHERE id = ?");
            $stmt->execute([$clientUsers[0]['id']]);

            $stmt = $pdo->prepare("SELECT * FROM client_users WHERE client_id = ? ORDER BY is_primary DESC, created_at ASC");
            $stmt->execute([$clientId]);
            $clientUsers = $stmt->fetchAll();
        }
    }
} catch (Exception $e) {
    $error = $e->getMessage();
}

// Processar atualização do cliente
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_client') {
    try {
        $name = trim($_POST['name']);
        $email = trim($_POST['email']);
        $cpfCnpj = trim($_POST['cpf_cnpj'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $mobilePhone = trim($_POST['mobile_phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $addressNumber = trim($_POST['address_number'] ?? '');
        $complement = trim($_POST['complement'] ?? '');
        $neighborhood = trim($_POST['neighborhood'] ?? '');
        $city = trim($_POST['city'] ?? '');
        $state = trim($_POST['state'] ?? '');
        $postalCode = trim($_POST['postal_code'] ?? '');
        $whmAccountRef = trim($_POST['whm_account_ref'] ?? '');
        $managerId = !empty($_POST['manager_id']) ? (int)$_POST['manager_id'] : null;
        
        $logoUrl = $client['logo_url'] ?? null;
        if ($hasLogoColumn && isset($_FILES['logo']) && $_FILES['logo']['error'] !== UPLOAD_ERR_NO_FILE) {
            $logoUrl = saveUploadedImage($_FILES['logo'], __DIR__ . '/uploads/clients', 'client');
        }

        // Atualizar no banco local
        $fields = "
            name = ?, email = ?, cpf_cnpj = ?, phone = ?, mobile_phone = ?,
            address = ?, address_number = ?, complement = ?, neighborhood = ?,
            city = ?, state = ?, postal_code = ?, manager_id = ?, updated_at = NOW()
        ";
        $params = [$name, $email, $cpfCnpj, $phone, $mobilePhone,
            $address, $addressNumber, $complement, $neighborhood,
            $city, $state, $postalCode, $managerId
        ];

        if (columnExists($pdo, 'clients', 'whm_account_ref')) {
            $fields .= ", whm_account_ref = ?";
            $params[] = $whmAccountRef ?: null;
        }

        $driveFolderUrl = trim($_POST['drive_folder_url'] ?? '');
        if (columnExists($pdo, 'clients', 'requires_nfe')) {
            $requiresNfeClient = isset($_POST['requires_nfe']) ? 1 : 0;
            $nfeTriggerClient = in_array($_POST['nfe_trigger'] ?? '', ['on_payment', 'on_creation']) ? $_POST['nfe_trigger'] : 'on_payment';
            $nfeDescClient = trim($_POST['nfe_service_description'] ?? '');
            $fields .= ", requires_nfe = ?, nfe_trigger = ?, nfe_service_description = ?";
            $params[] = $requiresNfeClient;
            $params[] = $nfeTriggerClient;
            $params[] = $nfeDescClient ?: null;
        }

        if (columnExists($pdo, 'clients', 'drive_folder_url')) {
            $fields .= ", drive_folder_url = ?";
            $params[] = $driveFolderUrl ?: null;
        }

        // Canais de Notificação e Cobrança (E-mail e WhatsApp)
        $billingNotifyEmail = isset($_POST['billing_notify_email']) ? 1 : 0;
        $billingNotifyWhatsapp = isset($_POST['billing_notify_whatsapp']) ? 1 : 0;
        if (columnExists($pdo, 'clients', 'billing_notify_email')) {
            $fields .= ", billing_notify_email = ?, billing_notify_whatsapp = ?";
            $params[] = $billingNotifyEmail;
            $params[] = $billingNotifyWhatsapp;
        }

        if ($hasLogoColumn) {
            $fields .= ", logo_url = ?";
            $params[] = $logoUrl;
        }

        $params[] = $clientId;

        $stmt = $pdo->prepare("UPDATE clients SET {$fields} WHERE id = ?");
        $stmt->execute($params);
        
        // Atualizar no Asaas se tiver ID
        $asaasCustomerIdLocal = $client['asaas_customer_id'] ?? $client['asaas_id'] ?? null;
        if (!empty($asaasCustomerIdLocal) && !empty($apiKey)) {
            $customerData = [
                'name' => $name,
                'email' => $email,
                'cpfCnpj' => $cpfCnpj,
                'phone' => $phone,
                'mobilePhone' => $mobilePhone,
                'address' => $address,
                'addressNumber' => $addressNumber,
                'complement' => $complement,
                'province' => $neighborhood,
                'city' => $city,
                'state' => $state,
                'postalCode' => $postalCode,
                'notificationDisabled' => ($billingNotifyEmail === 0 && $billingNotifyWhatsapp === 0)
            ];
            
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, "{$asaasBaseUrl}/customers/{$asaasCustomerIdLocal}");
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($customerData));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'access_token: ' . $apiKey,
                'Content-Type: application/json'
            ]);
            
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            
            if ($httpCode !== 200) {
                throw new Exception("Erro ao atualizar cliente no Asaas: $response");
            }
        }
        
        $message = "Cliente atualizado com sucesso!";
        
        // Recarregar dados
        $stmt = $pdo->prepare("SELECT * FROM clients WHERE id = ?");
        $stmt->execute([$clientId]);
        $client = $stmt->fetch();
        
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// Processar criação/alteração de assinatura
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_subscription') {
    try {
        $planId = $_POST['plan_id'];
        $billingCycle = $_POST['billing_cycle'];
        
        // Buscar dados do plano
        $planValueColumn = getPlanValueColumn($pdo);
        $stmt = $pdo->prepare("SELECT * FROM plans WHERE id = ?");
        $stmt->execute([$planId]);
        $plan = $stmt->fetch();
        
        if (!$plan) {
            throw new Exception("Plano inválido");
        }
        
        // Calcular valor baseado no ciclo
        $baseValue = (float)($plan['price'] ?? 0);
        $amount = $baseValue;
        if ($billingCycle === 'yearly') {
            $amount = $baseValue * 10; // 10x de desconto para anual
        }
        
        // Criar assinatura no Asaas
        $asaasSubscriptionId = null;
        $asaasCustomerIdLocal = $client['asaas_customer_id'] ?? $client['asaas_id'] ?? null;
        if (!empty($asaasCustomerIdLocal) && !empty($apiKey)) {
            $subscriptionData = [
                'customer' => $asaasCustomerIdLocal,
                'billingType' => 'BOLETO',
                'value' => $amount,
                'cycle' => strtoupper($billingCycle),
                'description' => "Assinatura - Plano " . $plan['name'] . " - " . ucfirst($billingCycle),
                'nextDueDate' => date('Y-m-d', strtotime('+1 month'))
            ];
            
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $asaasBaseUrl . '/subscriptions');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($subscriptionData));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'access_token: ' . $apiKey,
                'Content-Type: application/json'
            ]);
            
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            
            if ($httpCode === 200) {
                $asaasSubscription = json_decode($response, true);
                $asaasSubscriptionId = $asaasSubscription['id'];
            } else {
                throw new Exception("Erro ao criar assinatura no Asaas: $response");
            }
        }
        
        // Atualizar ou criar assinatura no banco
        if ($subscription) {
            // Atualizar existente
            $stmt = $pdo->prepare("
                UPDATE subscriptions SET 
                    plan_id = ?, asaas_subscription_id = ?, amount = ?, 
                    billing_cycle = ?, status = 'active', updated_at = NOW()
                WHERE client_id = ?
            ");
            $stmt->execute([$planId, $asaasSubscriptionId, $amount, $billingCycle, $clientId]);
        } else {
            // Criar nova
            $nextBillingDate = date('Y-m-d', strtotime('+1 month'));
            if ($billingCycle === 'yearly') {
                $nextBillingDate = date('Y-m-d', strtotime('+1 year'));
            }
            
            $stmt = $pdo->prepare("
                INSERT INTO subscriptions (
                    client_id, plan_id, asaas_subscription_id, status, 
                    next_billing_date, amount, billing_cycle
                ) VALUES (?, ?, ?, 'active', ?, ?, ?)
            ");
            $stmt->execute([$clientId, $planId, $asaasSubscriptionId, $nextBillingDate, $amount, $billingCycle]);
        }
        
        $message = "Assinatura atualizada com sucesso!";
        
        // Recarregar assinatura
        $stmt = $pdo->prepare("
            SELECT s.*, p.name as plan_name, p.description as plan_description 
            FROM subscriptions s 
            LEFT JOIN plans p ON s.plan_id = p.id 
            WHERE s.client_id = ? 
            ORDER BY s.created_at DESC 
            LIMIT 1
        ");
        $stmt->execute([$clientId]);
        $subscription = $stmt->fetch();
        
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// Resetar senha do cliente
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reset_password') {
    try {
        if (empty($client['user_id'])) {
            throw new Exception("Cliente não possui usuário criado");
        }
        
        // Resetar para CPF/CNPJ
        $defaultPassword = preg_replace('/[^0-9]/', '', $client['cpf_cnpj']);
        if (empty($defaultPassword)) {
            throw new Exception("Cliente não possui CPF/CNPJ cadastrado");
        }
        
        $hashedPassword = password_hash($defaultPassword, PASSWORD_DEFAULT);
        
        $stmt = $pdo->prepare("UPDATE users SET password = ?, must_change_password = 1, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$hashedPassword, $client['user_id']]);
        
        $message = "Senha resetada para o CPF/CNPJ: $defaultPassword";
        
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// Identificar tipo de pessoa
$personType = '';
$personTypeLabel = '';
$personTypeColor = '';
if (!empty($client['cpf_cnpj'])) {
    $cpfCnpjClean = preg_replace('/[^0-9]/', '', $client['cpf_cnpj']);
    if (strlen($cpfCnpjClean) === 11) {
        $personType = 'PF';
        $personTypeLabel = 'Pessoa Física';
        $personTypeColor = 'bg-blue-100 text-blue-700';
    } elseif (strlen($cpfCnpjClean) === 14) {
        $personType = 'PJ';
        $personTypeLabel = 'Pessoa Jurídica';
        $personTypeColor = 'bg-purple-100 text-purple-700';
    }
}

?>
<?php
$pageTitle = 'Ficha do Cliente - ' . ($client['name'] ?? '');
$activeMenu = 'clientes';
include __DIR__ . '/partials/admin_layout_start.php';
?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.6.0/jquery.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jquery.mask/1.14.16/jquery.mask.min.js"></script>
    <div class="min-h-screen">
        <!-- Header -->
        <header class="bg-white border-b border-gray-200 px-4 md:px-8 py-3.5 shadow-sm">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <!-- Título e Voltar -->
                <div class="flex items-center gap-3 min-w-0">
                    <a href="todos_clientes" class="inline-flex items-center justify-center w-9 h-9 bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-xl transition shrink-0" title="Voltar para Clientes">
                        <i class="fas fa-arrow-left text-sm"></i>
                    </a>
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-2 flex-wrap">
                            <h1 class="text-lg md:text-2xl font-extrabold text-gray-900 truncate tracking-tight">Ficha do Cliente</h1>
                            <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-blue-50 text-blue-700 border border-blue-100 truncate max-w-[180px]">
                                <?= htmlspecialchars($client['name'] ?? '') ?>
                            </span>
                        </div>
                        <p class="text-xs text-gray-500 font-medium truncate">Gerenciamento completo do cliente</p>
                    </div>
                </div>

                <!-- Botões de Ação Otimizados -->
                <div class="flex items-center gap-2 overflow-x-auto pb-1 sm:pb-0 shrink-0">
                    <?php if (!empty($client['user_id']) || !empty($clientUsers)): ?>
                        <!-- Impersonação -->
                        <a href="admin_impersonate.php?client_id=<?= (int)$clientId ?>"
                           onclick="return confirm('Você vai acessar o painel como <?= addslashes(htmlspecialchars($client['name'])) ?>.\n\nUm banner aparecerá para lembrar que você está em modo de visualização.\n\nContinuar?')"
                           class="h-9 px-3 bg-indigo-600 hover:bg-indigo-700 active:bg-indigo-800 text-white rounded-xl transition-all text-xs font-semibold flex items-center justify-center gap-1.5 shadow-sm shrink-0 whitespace-nowrap" title="Ver painel como este cliente">
                            <i class="fas fa-eye text-xs"></i>
                            <span>Ver como Cliente</span>
                        </a>
                        <button onclick="resetPassword()" class="h-9 px-3 bg-amber-500 hover:bg-amber-600 active:bg-amber-700 text-white rounded-xl transition-all text-xs font-semibold flex items-center justify-center gap-1.5 shadow-sm shrink-0 whitespace-nowrap" title="Redefinir ou forçar senha do cliente">
                            <i class="fas fa-key text-xs"></i>
                            <span>Resetar Senha</span>
                        </button>
                    <?php endif; ?>
                    <button onclick="openMergeClientModal()" class="h-9 px-3 bg-purple-600 hover:bg-purple-700 active:bg-purple-800 text-white rounded-xl transition-all text-xs font-semibold flex items-center justify-center gap-1.5 shadow-sm shrink-0 whitespace-nowrap" title="Mesclar com outro perfil de cliente">
                        <i class="fas fa-compress-arrows-alt text-xs"></i>
                        <span>Mesclar Perfil</span>
                    </button>
                    <a href="ficha_cliente_pdf.php?id=<?= (int)$clientId ?>" target="_blank" class="h-9 px-3 bg-slate-700 hover:bg-slate-800 active:bg-slate-900 text-white rounded-xl transition-all text-xs font-semibold flex items-center justify-center gap-1.5 shadow-sm shrink-0 whitespace-nowrap" title="Gerar PDF diagramado ou imprimir a Ficha Cadastral e Financeira do Cliente">
                        <i class="fas fa-file-pdf text-xs text-rose-300"></i>
                        <span>Ficha PDF / Imprimir</span>
                    </a>
                    <button onclick="openMeetScheduleForClient()" class="h-9 px-3 bg-red-600 hover:bg-red-700 active:bg-red-800 text-white rounded-xl transition-all text-xs font-bold flex items-center justify-center gap-1.5 shadow-sm shrink-0 whitespace-nowrap">
                        <i class="fab fa-google text-xs"></i>
                        <span>Agendar Meet</span>
                    </button>
                </div>
            </div>
        </header>

        <?php if ($message): ?>
            <div class="bg-green-50 border border-green-200 text-green-800 px-4 py-3 mx-4 md:mx-8 mt-4 rounded-lg">
                <i class="fas fa-check-circle mr-2"></i><?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="bg-red-50 border border-red-200 text-red-800 px-4 py-3 mx-4 md:mx-8 mt-4 rounded-lg">
                <i class="fas fa-exclamation-circle mr-2"></i><?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <div class="p-4 md:p-8">
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <!-- Coluna Principal -->
                <div class="lg:col-span-2 space-y-6">
                    <!-- Card de Tipo de Pessoa -->
                    <?php if ($personType): ?>
                        <div class="bg-white rounded-xl border border-gray-200 p-6">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center space-x-4">
                                    <div class="w-12 h-12 <?= $personTypeColor ?> rounded-full flex items-center justify-center">
                                        <i class="fas fa-<?= $personType === 'PF' ? 'user' : 'building' ?> text-xl"></i>
                                    </div>
                                    <div>
                                        <p class="text-sm text-gray-600">Tipo de Pessoa</p>
                                        <p class="text-lg font-bold text-gray-900"><?= $personTypeLabel ?></p>
                                        <?php if ($personType === 'PJ'): ?>
                                            <p class="text-sm text-gray-600 mt-1">
                                                <i class="fas fa-building mr-1"></i>
                                                Empresa: <?= htmlspecialchars($client['name']) ?>
                                            </p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <span class="px-3 py-1 <?= $personTypeColor ?> rounded-full text-sm font-medium">
                                    <?= $personType ?>
                                </span>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Informações do Cliente -->
                    <div class="bg-white rounded-xl border border-gray-200 p-6 mb-6">
                        <div class="flex items-center justify-between mb-6">
                            <h2 class="text-lg font-semibold text-gray-900">Informações do Cliente</h2>
                            <button onclick="toggleEditForm()" class="text-blue-600 hover:text-blue-700">
                                <i class="fas fa-edit mr-1"></i>Editar
                            </button>
                        </div>

                        <!-- Visualização -->
                        <div id="clientView" class="space-y-4">
                            <div class="flex items-center space-x-4">
                                <?php if (!empty($client['logo_url'])): ?>
                                    <img src="<?= htmlspecialchars($client['logo_url']) ?>" alt="Logo do cliente" class="w-14 h-14 rounded-full object-cover border border-gray-200">
                                <?php else: ?>
                                    <div class="w-14 h-14 bg-blue-100 rounded-full flex items-center justify-center">
                                        <span class="text-blue-600 font-semibold text-lg"><?= strtoupper(substr($client['name'], 0, 1)) ?></span>
                                    </div>
                                <?php endif; ?>
                                <div>
                                    <p class="text-sm text-gray-600">Logo / Cliente</p>
                                    <p class="font-medium text-gray-900"><?= htmlspecialchars($client['name']) ?></p>
                                </div>
                            </div>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <p class="text-sm text-gray-600">Nome</p>
                                    <p class="font-medium"><?= htmlspecialchars($client['name']) ?></p>
                                </div>
                                <div>
                                    <p class="text-sm text-gray-600">E-mail</p>
                                    <p class="font-medium"><?= htmlspecialchars($client['email']) ?></p>
                                </div>
                                <div>
                                    <p class="text-sm text-gray-600">CPF/CNPJ</p>
                                    <p class="font-medium"><?= htmlspecialchars($client['cpf_cnpj'] ?? 'Não informado') ?></p>
                                </div>
                                <div>
                                    <p class="text-sm text-gray-600">Celular</p>
                                    <p class="font-medium"><?= htmlspecialchars($client['mobile_phone'] ?? $client['phone'] ?? 'Não informado') ?></p>
                                </div>
                                <div>
                                    <p class="text-sm text-gray-600">Endereço</p>
                                    <p class="font-medium">
                                        <?= htmlspecialchars($client['address'] ?? '') ?>, 
                                        <?= htmlspecialchars($client['address_number'] ?? '') ?>
                                        <?= !empty($client['complement']) ? '- ' . htmlspecialchars($client['complement']) : '' ?>
                                    </p>
                                    <p class="font-medium text-sm">
                                        <?= htmlspecialchars($client['neighborhood'] ?? '') ?> - 
                                        <?= htmlspecialchars($client['city'] ?? '') ?>/<?= htmlspecialchars($client['state'] ?? '') ?>
                                    </p>
                                    <p class="font-medium text-sm"><?= htmlspecialchars($client['postal_code'] ?? '') ?></p>
                                </div>
                                <div>
                                    <p class="text-sm text-gray-600">Origem</p>
                                    <span class="px-2 py-1 <?= $client['origin'] === 'asaas' ? 'bg-blue-100 text-blue-700' : 'bg-gray-100 text-gray-700' ?> rounded-full text-xs font-medium">
                                        <?= htmlspecialchars($client['origin']) ?>
                                    </span>
                                </div>
                                <?php if ($whmModuleEnabled): ?>
                                <div>
                                    <p class="text-sm text-gray-600">WHM Account</p>
                                    <p class="font-medium"><?= htmlspecialchars($client['whm_account_ref'] ?? 'Não informado') ?></p>
                                </div>
                                <?php endif; ?>
                                <div>
                                    <p class="text-sm text-gray-600">Google Drive</p>
                                    <?php if (!empty($client['drive_folder_url'])): ?>
                                        <a href="<?= htmlspecialchars($client['drive_folder_url']) ?>" target="_blank" class="text-sm text-blue-600 font-bold hover:underline flex items-center gap-1">
                                            <i class="fab fa-google-drive text-amber-600"></i> Abrir Pasta
                                        </a>
                                    <?php else: ?>
                                        <p class="text-sm text-gray-400">Nao informado</p>
                                    <?php endif; ?>
                                </div>
                                <div class="md:col-span-2 pt-3 border-t border-gray-100 mt-1">
                                    <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider mb-2 flex items-center gap-1.5">
                                        <i class="fas fa-bell text-gray-400"></i> Canais de Notificação & Cobrança
                                    </p>
                                    <div class="flex flex-wrap items-center gap-2">
                                        <?php 
                                            $emailActive = (int)($client['billing_notify_email'] ?? 1) === 1;
                                            $whatsappActive = (int)($client['billing_notify_whatsapp'] ?? 1) === 1;
                                        ?>
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-semibold border <?= $emailActive ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-gray-100 text-gray-400 border-gray-200 line-through' ?>">
                                            <i class="fas fa-envelope <?= $emailActive ? 'text-emerald-600' : 'text-gray-400' ?>"></i>
                                            E-mail: <?= $emailActive ? 'Ativo' : 'Desativado' ?>
                                        </span>
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-semibold border <?= $whatsappActive ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-gray-100 text-gray-400 border-gray-200 line-through' ?>">
                                            <i class="fab fa-whatsapp <?= $whatsappActive ? 'text-emerald-600' : 'text-gray-400' ?>"></i>
                                            WhatsApp: <?= $whatsappActive ? 'Ativo' : 'Desativado' ?>
                                        </span>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider <?= ($emailActive && $whatsappActive) ? 'bg-blue-100 text-blue-700' : ((!$emailActive && !$whatsappActive) ? 'bg-rose-100 text-rose-700' : 'bg-amber-100 text-amber-800') ?>">
                                            <?= ($emailActive && $whatsappActive) ? 'Ambos os Canais' : ($emailActive ? 'Somente E-mail' : ($whatsappActive ? 'Somente WhatsApp' : 'Silenciado')) ?>
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Formulário de Edição -->
                        <form id="editForm" method="POST" enctype="multipart/form-data" class="space-y-4 hidden">
                            <input type="hidden" name="action" value="update_client">
                            
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div class="md:col-span-2">
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Logo do cliente</label>
                                    <input type="file" name="logo" accept="image/png,image/jpeg,image/webp" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                                    <?php if (!empty($client['logo_url'])): ?>
                                        <p class="text-xs text-gray-500 mt-1">Logo atual: <?= htmlspecialchars($client['logo_url']) ?></p>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Nome *</label>
                                    <input type="text" name="name" id="client_name" value="<?= htmlspecialchars($client['name']) ?>" required
                                           class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">E-mail *</label>
                                    <input type="email" name="email" id="client_email" value="<?= htmlspecialchars($client['email']) ?>" required
                                           class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">
                                        CPF/CNPJ
                                        <span id="cpfCnpjType" class="text-xs text-gray-500"></span>
                                    </label>
                                    <input type="text" name="cpf_cnpj" id="cpf_cnpj" value="<?= htmlspecialchars($client['cpf_cnpj'] ?? '') ?>"
                                           class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                           placeholder="000.000.000-00 ou 00.000.000/0000-00">
                                    <p id="cpfCnpjError" class="text-xs text-red-600 mt-1 hidden"></p>
                                </div>

                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Celular</label>
                                    <input type="text" name="mobile_phone" id="mobile_phone" value="<?= htmlspecialchars($client['mobile_phone'] ?? '') ?>"
                                           class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                           placeholder="(00) 00000-0000">
                                </div>
                                <?php if ($whmModuleEnabled): ?>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">WHM Account</label>
                                    <input type="text" name="whm_account_ref" value="<?= htmlspecialchars($client['whm_account_ref'] ?? '') ?>"
                                           class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                           placeholder="usuario da conta no WHM">
                                </div>
                                <?php else: ?>
                                <input type="hidden" name="whm_account_ref" value="<?= htmlspecialchars($client['whm_account_ref'] ?? '') ?>">
                                <?php endif; ?>
                                <div class="md:col-span-2 bg-emerald-50/60 border border-emerald-200 rounded-xl p-4 my-2">
                                    <div class="flex items-center justify-between">
                                        <div class="flex items-center gap-2.5">
                                            <div class="w-8 h-8 rounded-lg bg-emerald-600 text-white flex items-center justify-center text-sm shrink-0">
                                                <i class="fas fa-file-invoice"></i>
                                            </div>
                                            <div>
                                                <p class="text-xs font-bold text-gray-900 uppercase tracking-wide">Padrão de NFS-e (Nota Fiscal)</p>
                                                <p class="text-[11px] text-gray-500">Configuração padrão deste cliente (pode ser personalizada individualmente em cada projeto)</p>
                                            </div>
                                        </div>
                                        <label class="relative inline-flex items-center cursor-pointer">
                                            <input type="checkbox" name="requires_nfe" value="1" <?= (!empty($client['requires_nfe']) && (int)$client['requires_nfe'] === 1) ? 'checked' : '' ?> class="sr-only peer">
                                            <div class="w-9 h-5 bg-gray-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-4 after:w-4 after:transition-all peer-checked:bg-emerald-600"></div>
                                            <span class="ml-2 text-xs font-semibold text-gray-800">Emitir NFS-e</span>
                                        </label>
                                    </div>
                                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mt-3 pt-3 border-t border-emerald-200/60">
                                        <div>
                                            <label class="block text-[11px] font-semibold text-gray-700 mb-1">Momento da Emissão Padrão</label>
                                            <select name="nfe_trigger" class="w-full px-2.5 py-1.5 border border-gray-300 rounded-lg text-xs bg-white">
                                                <option value="on_payment" <?= (($client['nfe_trigger'] ?? '') === 'on_payment') ? 'selected' : '' ?>>Ao Confirmar Pagamento (Recomendado)</option>
                                                <option value="on_creation" <?= (($client['nfe_trigger'] ?? '') === 'on_creation') ? 'selected' : '' ?>>Ao Gerar Cobrança</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label class="block text-[11px] font-semibold text-gray-700 mb-1">Descrição do Serviço Padrão</label>
                                            <input type="text" name="nfe_service_description" value="<?= htmlspecialchars($client['nfe_service_description'] ?? '') ?>" class="w-full px-2.5 py-1.5 border border-gray-300 rounded-lg text-xs bg-white" placeholder="Ex: Prestação de serviços de web design">
                                        </div>
                                    </div>
                                </div>

                                <!-- Canais de Notificação e Cobrança -->
                                <div class="md:col-span-2 bg-indigo-50/60 border border-indigo-200 rounded-xl p-4 my-2">
                                    <div class="flex items-center gap-2.5 mb-3">
                                        <div class="w-8 h-8 rounded-lg bg-indigo-600 text-white flex items-center justify-center text-sm shrink-0">
                                            <i class="fas fa-bell"></i>
                                        </div>
                                        <div>
                                            <p class="text-xs font-bold text-gray-900 uppercase tracking-wide">Canais de Notificação & Cobrança</p>
                                            <p class="text-[11px] text-gray-500">Defina os canais autorizados pelo cliente para recebimento de faturas, lembretes de vencimento e avisos de cobrança.</p>
                                        </div>
                                    </div>
                                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 pt-3 border-t border-indigo-200/60">
                                        <!-- Toggle E-mail -->
                                        <div class="flex items-center justify-between p-3 bg-white rounded-lg border border-indigo-100 shadow-2xs">
                                            <div class="flex items-center gap-2.5">
                                                <div class="w-7 h-7 rounded-md bg-blue-100 text-blue-600 flex items-center justify-center text-xs">
                                                    <i class="fas fa-envelope"></i>
                                                </div>
                                                <div>
                                                    <label class="text-xs font-semibold text-gray-800 block cursor-pointer" for="edit_billing_notify_email">Cobrança por E-mail</label>
                                                    <p class="text-[10px] text-gray-500">Faturas a vencer, no dia e atrasadas</p>
                                                </div>
                                            </div>
                                            <label class="relative inline-flex items-center cursor-pointer">
                                                <input type="checkbox" id="edit_billing_notify_email" name="billing_notify_email" value="1" <?= ((int)($client['billing_notify_email'] ?? 1) === 1) ? 'checked' : '' ?> class="sr-only peer">
                                                <div class="w-9 h-5 bg-gray-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-4 after:w-4 after:transition-all peer-checked:bg-indigo-600"></div>
                                            </label>
                                        </div>

                                        <!-- Toggle WhatsApp -->
                                        <div class="flex items-center justify-between p-3 bg-white rounded-lg border border-indigo-100 shadow-2xs">
                                            <div class="flex items-center gap-2.5">
                                                <div class="w-7 h-7 rounded-md bg-emerald-100 text-emerald-600 flex items-center justify-center text-xs">
                                                    <i class="fab fa-whatsapp"></i>
                                                </div>
                                                <div>
                                                    <label class="text-xs font-semibold text-gray-800 block cursor-pointer" for="edit_billing_notify_whatsapp">Cobrança por WhatsApp</label>
                                                    <p class="text-[10px] text-gray-500">Lembretes e mensagens do Sentinela IA</p>
                                                </div>
                                            </div>
                                            <label class="relative inline-flex items-center cursor-pointer">
                                                <input type="checkbox" id="edit_billing_notify_whatsapp" name="billing_notify_whatsapp" value="1" <?= ((int)($client['billing_notify_whatsapp'] ?? 1) === 1) ? 'checked' : '' ?> class="sr-only peer">
                                                <div class="w-9 h-5 bg-gray-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-4 after:w-4 after:transition-all peer-checked:bg-emerald-600"></div>
                                            </label>
                                        </div>
                                    </div>
                                </div>

                                <div class="md:col-span-2">
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Pasta Google Drive</label>
                                    <input type="url" name="drive_folder_url" value="<?= htmlspecialchars($client['drive_folder_url'] ?? '') ?>"
                                           class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 text-sm"
                                           placeholder="https://drive.google.com/drive/folders/...">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Gerente de Conta</label>
                                    <select name="manager_id" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                                        <option value="">Selecione um gerente...</option>
                                        <?php foreach ($internalUsers as $u): ?>
                                            <option value="<?= $u['id'] ?>" <?= ($client['manager_id'] ?? '') == $u['id'] ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($u['name']) ?> (<?= htmlspecialchars($u['email']) ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">CEP</label>
                                    <input type="text" name="postal_code" id="postal_code" value="<?= htmlspecialchars($client['postal_code'] ?? '') ?>"
                                           class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                           placeholder="00000-000">
                                    <p class="text-xs text-gray-500 mt-1">
                                        <i class="fas fa-info-circle mr-1"></i>Digite o CEP para buscar o endereço
                                    </p>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Endereço</label>
                                    <input type="text" name="address" id="address" value="<?= htmlspecialchars($client['address'] ?? '') ?>"
                                           class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Número</label>
                                    <input type="text" name="address_number" id="address_number" value="<?= htmlspecialchars($client['address_number'] ?? '') ?>"
                                           class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Complemento</label>
                                    <input type="text" name="complement" id="complement" value="<?= htmlspecialchars($client['complement'] ?? '') ?>"
                                           class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Bairro</label>
                                    <input type="text" name="neighborhood" id="neighborhood" value="<?= htmlspecialchars($client['neighborhood'] ?? '') ?>"
                                           class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Cidade</label>
                                    <input type="text" name="city" id="city" value="<?= htmlspecialchars($client['city'] ?? '') ?>"
                                           class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Estado</label>
                                    <select name="state" id="state" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                                        <option value="">Selecione</option>
                                        <option value="AC" <?= $client['state'] === 'AC' ? 'selected' : '' ?>>AC</option>
                                        <option value="AL" <?= $client['state'] === 'AL' ? 'selected' : '' ?>>AL</option>
                                        <option value="AP" <?= $client['state'] === 'AP' ? 'selected' : '' ?>>AP</option>
                                        <option value="AM" <?= $client['state'] === 'AM' ? 'selected' : '' ?>>AM</option>
                                        <option value="BA" <?= $client['state'] === 'BA' ? 'selected' : '' ?>>BA</option>
                                        <option value="CE" <?= $client['state'] === 'CE' ? 'selected' : '' ?>>CE</option>
                                        <option value="DF" <?= $client['state'] === 'DF' ? 'selected' : '' ?>>DF</option>
                                        <option value="ES" <?= $client['state'] === 'ES' ? 'selected' : '' ?>>ES</option>
                                        <option value="GO" <?= $client['state'] === 'GO' ? 'selected' : '' ?>>GO</option>
                                        <option value="MA" <?= $client['state'] === 'MA' ? 'selected' : '' ?>>MA</option>
                                        <option value="MT" <?= $client['state'] === 'MT' ? 'selected' : '' ?>>MT</option>
                                        <option value="MS" <?= $client['state'] === 'MS' ? 'selected' : '' ?>>MS</option>
                                        <option value="MG" <?= $client['state'] === 'MG' ? 'selected' : '' ?>>MG</option>
                                        <option value="PA" <?= $client['state'] === 'PA' ? 'selected' : '' ?>>PA</option>
                                        <option value="PB" <?= $client['state'] === 'PB' ? 'selected' : '' ?>>PB</option>
                                        <option value="PR" <?= $client['state'] === 'PR' ? 'selected' : '' ?>>PR</option>
                                        <option value="PE" <?= $client['state'] === 'PE' ? 'selected' : '' ?>>PE</option>
                                        <option value="PI" <?= $client['state'] === 'PI' ? 'selected' : '' ?>>PI</option>
                                        <option value="RJ" <?= $client['state'] === 'RJ' ? 'selected' : '' ?>>RJ</option>
                                        <option value="RN" <?= $client['state'] === 'RN' ? 'selected' : '' ?>>RN</option>
                                        <option value="RS" <?= $client['state'] === 'RS' ? 'selected' : '' ?>>RS</option>
                                        <option value="RO" <?= $client['state'] === 'RO' ? 'selected' : '' ?>>RO</option>
                                        <option value="RR" <?= $client['state'] === 'RR' ? 'selected' : '' ?>>RR</option>
                                        <option value="SC" <?= $client['state'] === 'SC' ? 'selected' : '' ?>>SC</option>
                                        <option value="SP" <?= $client['state'] === 'SP' ? 'selected' : '' ?>>SP</option>
                                        <option value="SE" <?= $client['state'] === 'SE' ? 'selected' : '' ?>>SE</option>
                                        <option value="TO" <?= $client['state'] === 'TO' ? 'selected' : '' ?>>TO</option>
                                    </select>
                                </div>
                            </div>
                            
                            <div class="flex space-x-3 pt-4">
                                <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition text-sm font-medium">
                                    <i class="fas fa-save mr-2"></i>Salvar Alterações
                                </button>
                                <button type="button" onclick="toggleEditForm()" class="px-4 py-2 bg-gray-300 text-gray-700 rounded-lg hover:bg-gray-400 transition text-sm font-medium">
                                    Cancelar
                                </button>
                            </div>
                        </form>
                    </div>

                    <!-- Contatos / Usuarios -->
                    <div class="bg-white rounded-xl border border-gray-200 p-6">
                        <div class="flex items-center justify-between mb-6">
                            <h2 class="text-lg font-semibold text-gray-900">
                                <i class="fas fa-address-book mr-2"></i>Contatos / Usuarios
                            </h2>
                            <button onclick="showModalNovoSubUsuario()" class="text-blue-600 hover:text-blue-700">
                                <i class="fas fa-plus mr-1"></i>Novo Contato
                            </button>
                        </div>

                        <div id="contactsList" class="space-y-3">
                            <?php if (empty($clientUsers)): ?>
                                <p class="text-sm text-gray-500 text-center py-4">Nenhum contato cadastrado</p>
                            <?php else: ?>
                                <?php foreach ($clientUsers as $user): ?>
                                    <?php
                                        $whatsRaw = $user['mobile_phone'] ?? $user['phone'] ?? '';
                                        $whatsDigits = preg_replace('/\D+/', '', $whatsRaw);
                                        if ($whatsDigits && strpos($whatsDigits, '55') !== 0 && strlen($whatsDigits) <= 11) {
                                            $whatsDigits = '55' . $whatsDigits;
                                        }
                                    ?>
                                    <div class="flex items-center justify-between p-3 bg-gray-50 rounded-lg">
                                        <div class="flex items-center space-x-3">
                                            <?php if (!empty($user['avatar_url'])): ?>
                                                <img src="<?= htmlspecialchars($user['avatar_url']) ?>" alt="Foto do contato" class="w-10 h-10 rounded-full object-cover border border-gray-200">
                                            <?php else: ?>
                                                <div class="w-10 h-10 bg-blue-100 rounded-full flex items-center justify-center">
                                                    <span class="text-blue-600 font-semibold"><?= strtoupper(substr($user['name'], 0, 1)) ?></span>
                                                </div>
                                            <?php endif; ?>
                                            <div>
                                                <p class="font-medium text-gray-900">
                                                    <?= htmlspecialchars($user['name']) ?>
                                                <?php if ($user['is_primary']): ?>
                                                    <span class="ml-2 px-2 py-0.5 bg-blue-100 text-blue-700 text-xs rounded-full">Principal</span>
                                                <?php endif; ?>
                                                <?php if (!$user['is_active']): ?>
                                                    <span class="ml-2 px-2 py-0.5 bg-red-100 text-red-700 text-xs rounded-full">Inativo</span>
                                                <?php endif; ?>
                                                </p>
                                                <p class="text-sm text-gray-600">
                                                    <i class="fas fa-envelope mr-1"></i><?= htmlspecialchars($user['email']) ?>
                                                    <?php if (!empty($user['mobile_phone']) || !empty($user['phone'])): ?>
                                                        <i class="fas fa-phone ml-3 mr-1"></i><?= htmlspecialchars($user['mobile_phone'] ?? $user['phone']) ?>
                                                    <?php endif; ?>
                                                </p>
                                                <?php if (!empty($user['role'])): ?>
                                                    <p class="text-xs text-gray-500"><?= htmlspecialchars($user['role']) ?></p>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <div class="flex items-center space-x-2">
                                            <button onclick="editarContato(<?= (int)$user['id'] ?>)" class="text-indigo-600 hover:text-indigo-700 text-lg p-2 rounded-full hover:bg-indigo-50 transition" title="Editar contato">
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <button onclick="showModalFotoContato(<?= (int)$user['id'] ?>, <?= htmlspecialchars(json_encode($user['name'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>)" class="text-blue-600 hover:text-blue-700 text-lg p-2 rounded-full hover:bg-blue-50 transition" title="Editar foto">
                                                <i class="fas fa-camera"></i>
                                            </button>
                                            <?php if (!empty($whatsDigits)): ?>
                                                <a href="https://wa.me/<?= htmlspecialchars($whatsDigits) ?>" target="_blank" class="text-green-600 hover:text-green-700 text-lg p-2 rounded-full hover:bg-green-50 transition" title="Falar no WhatsApp">
                                                    <i class="fab fa-whatsapp"></i>
                                                </a>
                                            <?php endif; ?>
                                            <button onclick="abrirModalResetSenha(<?= (int)$user['id'] ?>, <?= htmlspecialchars(json_encode($user['name'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($user['email'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>)" class="text-orange-600 hover:text-orange-700 text-lg p-2 rounded-full hover:bg-orange-50 transition" title="Redefinir / Forçar senha">
                                                <i class="fas fa-key"></i>
                                            </button>
                                            <a href="admin_impersonate.php?client_id=<?= (int)$clientId ?>&contact_id=<?= (int)$user['id'] ?>"
                                               onclick="return confirm('Acessar o portal do cliente exatamente como <?= addslashes(htmlspecialchars($user['name'])) ?>?')"
                                               class="text-purple-600 hover:text-purple-700 text-lg p-2 rounded-full hover:bg-purple-50 transition" title="Entrar no painel como <?= htmlspecialchars($user['name']) ?>">
                                                <i class="fas fa-user-secret"></i>
                                            </a>
                                            <?php if (!$user['is_primary']): ?>
                                                <button onclick="toggleUsuarioStatus(<?= (int)$user['id'] ?>, <?= $user['is_active'] ? 'false' : 'true' ?>)" class="text-gray-600 hover:text-gray-700 text-lg p-2 rounded-full hover:bg-gray-100 transition" title="<?= $user['is_active'] ? 'Desativar' : 'Ativar' ?>">
                                                    <i class="fas fa-<?= $user['is_active'] ? 'ban' : 'check' ?>"></i>
                                                </button>
                                                <button onclick="excluirUsuario(<?= (int)$user['id'] ?>, <?= htmlspecialchars(json_encode($user['name'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>)" class="text-red-600 hover:text-red-700 text-lg p-2 rounded-full hover:bg-red-50 transition" title="Excluir">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>


                    <!-- Projetos -->
                    <div class="bg-white rounded-xl border border-gray-200 p-6 mb-6">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
                            <div>
                                <h2 class="text-lg font-semibold text-gray-900">Projetos do Cliente</h2>
                                <p class="text-xs text-gray-500">Gestão de desenvolvimento avulso e recorrências do cliente</p>
                            </div>
                            <button onclick="showModalNovoProjeto()" class="px-3.5 py-2 bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white rounded-xl transition text-xs font-semibold shrink-0 whitespace-nowrap self-start sm:self-auto flex items-center gap-1.5 shadow-sm">
                                <i class="fas fa-plus"></i>
                                <span>Novo Projeto</span>
                            </button>
                        </div>
                        
                        <!-- Resumo dos Valores de Projeto (Avulso), Recorrência e Total Já Investido -->
                        <?php if (!$hideClientValues && !$hidePaymentHistory): ?>
                        <div class="mb-5 grid grid-cols-1 sm:grid-cols-3 gap-3" id="projectsTotal">
                            <div class="bg-blue-50/50 border border-blue-100 rounded-xl p-3.5 flex items-center justify-between">
                                <div class="flex items-center gap-3">
                                    <div class="w-9 h-9 rounded-lg bg-blue-100 text-blue-600 flex items-center justify-center text-sm shrink-0">
                                        <i class="fas fa-laptop-code"></i>
                                    </div>
                                    <div>
                                        <p class="text-[11px] font-semibold text-blue-700 uppercase tracking-wider">Desenvolvimento Avulso</p>
                                        <p class="text-base font-bold text-gray-900" id="totalDevValueLabel"><?= $hideClientValues ? '•••' : ('R$ ' . number_format($projectsSummary['dev_value'] ?? 0, 2, ',', '.')) ?></p>
                                    </div>
                                </div>
                            </div>
                            <div class="bg-emerald-50/50 border border-emerald-100 rounded-xl p-3.5 flex items-center justify-between">
                                <div class="flex items-center gap-3">
                                    <div class="w-9 h-9 rounded-lg bg-emerald-100 text-emerald-600 flex items-center justify-center text-sm shrink-0">
                                        <i class="fas fa-sync-alt"></i>
                                    </div>
                                    <div>
                                        <p class="text-[11px] font-semibold text-emerald-700 uppercase tracking-wider">Recorrência Mensal</p>
                                        <p class="text-base font-bold text-gray-900" id="totalRecurrentValueLabel"><?= $hideClientValues ? '•••' : ('R$ ' . number_format($projectsSummary['value'] ?? 0, 2, ',', '.') . '/mês') ?></p>
                                    </div>
                                </div>
                            </div>
                            <div class="bg-indigo-50/60 border border-indigo-100 rounded-xl p-3.5 flex items-center justify-between" title="Soma de todas as cobranças e mensalidades já pagas por este cliente">
                                <div class="flex items-center gap-3">
                                    <div class="w-9 h-9 rounded-lg bg-indigo-100 text-indigo-600 flex items-center justify-center text-sm shrink-0">
                                        <i class="fas fa-hand-holding-dollar"></i>
                                    </div>
                                    <div>
                                        <p class="text-[11px] font-semibold text-indigo-700 uppercase tracking-wider">Total Já Pago (Investido)</p>
                                        <div class="flex items-baseline gap-1.5">
                                            <p class="text-base font-bold text-indigo-950" id="totalClientInvestedLabel"><?= $hideClientValues ? '•••' : ('R$ ' . number_format($clientFinancialStats['paid_total'] ?? 0, 2, ',', '.')) ?></p>
                                            <?php if (!$hideClientValues): ?>
                                                <span class="text-[10px] font-semibold text-indigo-600">(<?= (int)($clientFinancialStats['paid_count'] ?? 0) ?> pagos)</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="overflow-x-auto">
                            <table class="w-full">
                                <thead>
                                    <tr class="border-b border-gray-200">
                                        <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Projeto</th>
                                        <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Plano</th>
                                        <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Valor Projeto (Avulso)</th>
                                        <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Recorrência (Mensal)</th>
                                        <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Status</th>
                                        <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Ações</th>
                                    </tr>
                                </thead>
                                <tbody id="projectsTableBody" class="divide-y divide-gray-200">
                                    <tr>
                                        <td colspan="6" class="py-6 text-center text-gray-500">Carregando projetos...</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Paginação dos Projetos -->
                        <div id="projectsPaginationControls" class="flex flex-col sm:flex-row items-center justify-between gap-3 mt-4 pt-4 border-t border-gray-100 hidden">
                            <div class="text-xs text-gray-500 font-medium" id="projectsPaginationText">
                                Exibindo projetos...
                            </div>
                            <div class="flex items-center gap-1" id="projectsPaginationButtons">
                            </div>
                        </div>
                    </div>

                    <?php if (!$hidePaymentHistory): ?>
                    <!-- Histórico de Pagamentos -->
                    <div class="bg-white rounded-xl border border-gray-200 p-6">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-5">
                            <div>
                                <h2 class="text-lg font-semibold text-gray-900">Histórico de Pagamentos</h2>
                                <p class="text-xs text-gray-500 mt-0.5">Cobranças do Asaas e pagamentos manuais/PIX</p>
                            </div>
                            <div class="flex items-center gap-2 shrink-0">
                                <span class="text-xs text-gray-500 bg-gray-50 border border-gray-200 px-3 py-1.5 rounded-xl">
                                    Total: <?= count($payments) ?> registros
                                </span>
                                <?php if (!$hideClientValues): ?>
                                <button onclick="openModalNovoPagamentoManual()" class="px-3.5 py-1.5 bg-purple-600 hover:bg-purple-700 active:bg-purple-800 text-white rounded-xl transition text-xs font-semibold flex items-center gap-1.5 shadow-sm">
                                    <i class="fas fa-plus"></i>
                                    <span>Registrar PIX / Manual</span>
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if (!$hideClientValues): ?>
                        <!-- Resumo Financeiro Geral do Cliente (Investimento Realizado) -->
                        <div class="mb-5 grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div class="bg-emerald-50/70 border border-emerald-200 rounded-xl p-3.5 flex items-center justify-between">
                                <div>
                                    <p class="text-[10px] font-bold text-emerald-700 uppercase tracking-wider">Total Já Pago (Investido)</p>
                                    <p class="text-base font-extrabold text-emerald-800 mt-0.5">R$ <?= number_format($clientFinancialStats['paid_total'] ?? 0, 2, ',', '.') ?></p>
                                </div>
                                <span class="px-2 py-0.5 bg-emerald-100 text-emerald-800 rounded-full text-[11px] font-bold">
                                    <?= (int)($clientFinancialStats['paid_count'] ?? 0) ?> pago(s)
                                </span>
                            </div>
                            <div class="bg-amber-50/70 border border-amber-200 rounded-xl p-3.5 flex items-center justify-between">
                                <div>
                                    <p class="text-[10px] font-bold text-amber-700 uppercase tracking-wider">Aguardando Pagamento</p>
                                    <p class="text-base font-extrabold text-amber-800 mt-0.5">R$ <?= number_format($clientFinancialStats['pending_total'] ?? 0, 2, ',', '.') ?></p>
                                </div>
                                <span class="px-2 py-0.5 bg-amber-100 text-amber-800 rounded-full text-[11px] font-bold">
                                    <?= (int)($clientFinancialStats['pending_count'] ?? 0) ?> pendente(s)
                                </span>
                            </div>
                            <div class="<?= ($clientFinancialStats['overdue_count'] ?? 0) > 0 ? 'bg-red-50/70 border-red-200' : 'bg-gray-50 border-gray-200' ?> border rounded-xl p-3.5 flex items-center justify-between">
                                <div>
                                    <p class="text-[10px] font-bold <?= ($clientFinancialStats['overdue_count'] ?? 0) > 0 ? 'text-red-700' : 'text-gray-500' ?> uppercase tracking-wider">Em Atraso / Vencido</p>
                                    <p class="text-base font-extrabold <?= ($clientFinancialStats['overdue_count'] ?? 0) > 0 ? 'text-red-700' : 'text-gray-700' ?> mt-0.5">R$ <?= number_format($clientFinancialStats['overdue_total'] ?? 0, 2, ',', '.') ?></p>
                                </div>
                                <span class="px-2 py-0.5 <?= ($clientFinancialStats['overdue_count'] ?? 0) > 0 ? 'bg-red-100 text-red-800' : 'bg-gray-200 text-gray-600' ?> rounded-full text-[11px] font-bold">
                                    <?= (int)($clientFinancialStats['overdue_count'] ?? 0) ?> vencido(s)
                                </span>
                            </div>
                        </div>
                        <?php endif; ?>
                        
                        <div class="overflow-x-auto">
                            <table class="w-full">
                                <thead>
                                    <tr class="border-b border-gray-200">
                                        <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">ID</th>
                                        <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Descrição</th>
                                        <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Valor</th>
                                        <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Vencimento</th>
                                        <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Status</th>
                                        <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase text-center">Ações</th>
                                    </tr>
                                </thead>
                                <tbody id="paymentsTableBody" class="divide-y divide-gray-200">
                                    <tr>
                                        <td colspan="6" class="py-6 text-center text-gray-500">Carregando pagamentos...</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Paginação do Histórico -->
                        <div id="paymentsPaginationControls" class="flex flex-col sm:flex-row items-center justify-between gap-3 mt-4 pt-4 border-t border-gray-100">
                            <div class="text-xs text-gray-500 font-medium" id="paymentsPaginationText">
                                Exibindo pagamentos...
                            </div>
                            <div class="flex items-center gap-1" id="paymentsPaginationButtons">
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Sidebar (Coluna 2) -->
                <div class="space-y-6">
                    <!-- Status do Cliente -->
                    <div class="bg-white rounded-xl border border-gray-200 p-6">
                        <h3 class="text-lg font-semibold text-gray-900 mb-4">Status do Cliente</h3>
                        <div class="space-y-3">
                            <div class="flex items-center justify-between">
                                <span class="text-sm text-gray-600">Situação</span>
                                <div class="flex items-center gap-2">
                                    <?php
                                    // Situação (Assinatura Ativa/Cancelada, Avulso, Suspenso, Inadimplente) —
                                    // ver helpers/client_situacao_helper.php::resolveClientSituacao().
                                    $situacaoBadgeClass = [
                                        'suspended'              => 'bg-orange-100 text-orange-700',
                                        'overdue'                => 'bg-red-100 text-red-700',
                                        'subscription_active'    => 'bg-green-100 text-green-700',
                                        'subscription_cancelled' => 'bg-gray-100 text-gray-700',
                                        'avulso'                 => 'bg-blue-100 text-blue-700',
                                    ];
                                    $badgeClass = $situacaoBadgeClass[$situacaoCliente['key']] ?? 'bg-gray-100 text-gray-700';
                                    $badgeLabel = $situacaoCliente['label'];
                                    ?>
                                    <span id="clientStatusBadge" class="px-2 py-1 <?= $badgeClass ?> rounded-full text-xs font-medium" title="Status bruto: <?= htmlspecialchars($client['status'] ?? '-') ?>">
                                        <?= htmlspecialchars($badgeLabel) ?>
                                    </span>
                                    <!-- Dropdown para alterar status manualmente -->
                                    <div class="relative" id="statusDropdownWrapper">
                                        <button onclick="document.getElementById('statusDropdown').classList.toggle('hidden')"
                                                class="text-gray-500 hover:text-gray-700 text-sm p-1 rounded hover:bg-gray-100"
                                                title="Alterar status">
                                            <i class="fas fa-cog"></i>
                                        </button>
                                        <div id="statusDropdown" class="hidden absolute right-0 top-8 bg-white border border-gray-200 rounded-lg shadow-lg z-20 w-44">
                                            <p class="text-xs font-semibold text-gray-500 px-3 pt-3 pb-1 uppercase tracking-wide">Alterar para:</p>
                                            <button onclick="alterarStatusCliente('active')"
                                                    class="w-full text-left px-3 py-2 text-sm text-green-700 hover:bg-green-50 flex items-center gap-2">
                                                <i class="fas fa-check-circle"></i> Ativo
                                            </button>
                                            <button onclick="alterarStatusCliente('inactive')"
                                                    class="w-full text-left px-3 py-2 text-sm text-gray-700 hover:bg-gray-50 flex items-center gap-2">
                                                <i class="fas fa-minus-circle"></i> Inativo
                                            </button>
                                            <button onclick="alterarStatusCliente('suspended')"
                                                    class="w-full text-left px-3 py-2 text-sm text-orange-700 hover:bg-orange-50 flex items-center gap-2">
                                                <i class="fas fa-pause-circle"></i> Suspenso
                                            </button>
                                            <button onclick="alterarStatusCliente('overdue')"
                                                    class="w-full text-left px-3 py-2 text-sm text-red-700 hover:bg-red-50 flex items-center gap-2 border-t border-gray-100">
                                                <i class="fas fa-exclamation-circle"></i> Inadimplente
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="text-sm text-gray-600">Cadastro</span>
                                <span class="text-sm text-gray-900"><?= date('d/m/Y', strtotime($client['created_at'])) ?></span>
                            </div>
                            <?php if ($tempoCliente = tempoComoCliente($client['created_at'] ?? null)): ?>
                            <div class="flex items-center justify-between">
                                <span class="text-sm text-gray-600">Cliente há</span>
                                <span class="text-sm font-medium text-blue-600"><?= htmlspecialchars($tempoCliente) ?></span>
                            </div>
                            <?php endif; ?>
                            <div class="flex items-center justify-between">
                                <span class="text-sm text-gray-600">Integrações</span>
                                <div class="flex items-center gap-2">
                                    <div class="flex items-center gap-1" title="<?= !empty($asaasCustomerId) ? 'Conectado ao Asaas' : 'Não conectado ao Asaas' ?>">
                                        <i class="fas fa-circle text-xs <?= !empty($asaasCustomerId) ? 'text-green-500' : 'text-gray-300' ?>"></i>
                                        <span class="text-xs text-gray-600">Asaas</span>
                                    </div>
                                    <?php if ($whmModuleEnabled): ?>
                                    <div class="flex items-center gap-1" title="<?= !empty($client['whm_account']) ? 'Conectado ao WHM' : 'Não conectado ao WHM' ?>">
                                        <i class="fas fa-circle text-xs <?= !empty($client['whm_account']) ? 'text-green-500' : 'text-gray-300' ?>"></i>
                                        <span class="text-xs text-gray-600">WHM</span>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if (!$hidePaymentHistory): ?>
                            <?php if (!empty($asaasCustomerId)): ?>
                                <div class="flex items-center justify-between">
                                    <span class="text-sm text-gray-600">ID Asaas</span>
                                    <span class="text-sm text-gray-900 font-mono"><?= htmlspecialchars($asaasCustomerId) ?></span>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($clientAsaasAccounts) && count($clientAsaasAccounts) > 1): ?>
                                <div class="pt-2 border-t border-gray-100">
                                    <span class="text-xs font-semibold text-gray-500 uppercase tracking-wider block mb-2">Contas Pagadoras Vinculadas (<?= count($clientAsaasAccounts) ?>)</span>
                                    <div class="space-y-1.5">
                                        <?php foreach ($clientAsaasAccounts as $accCusId => $accDesc): ?>
                                            <div class="flex items-center justify-between text-xs bg-gray-50 px-2.5 py-1.5 rounded-lg border border-gray-100">
                                                <div class="min-w-0 flex-1 mr-2">
                                                    <span class="font-medium text-gray-800 block truncate" title="<?= htmlspecialchars($accDesc) ?>"><?= htmlspecialchars($accDesc) ?></span>
                                                    <span class="text-[10px] text-gray-500 font-mono"><?= htmlspecialchars($accCusId) ?></span>
                                                </div>
                                                <?php if ($accCusId === $asaasCustomerId): ?>
                                                    <span class="px-1.5 py-0.5 bg-blue-100 text-blue-700 rounded text-[9px] font-bold shrink-0">Principal</span>
                                                <?php else: ?>
                                                    <span class="px-1.5 py-0.5 bg-purple-100 text-purple-700 rounded text-[9px] font-semibold shrink-0">Vinculada</span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Resumo de Projetos -->
                    <div class="bg-white rounded-xl border border-gray-200 p-6">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-lg font-semibold text-gray-900">Resumo de Projetos</h3>
                            <button onclick="showModalNovoProjeto()" class="text-blue-600 hover:text-blue-700 text-sm">
                                <i class="fas fa-plus mr-1"></i>Novo Projeto
                            </button>
                        </div>

                        <?php if (($projectsSummary['total'] ?? 0) > 0): ?>
                            <div class="space-y-3">
                                <div class="flex items-center justify-between">
                                    <p class="text-sm text-gray-600">Projetos ativos</p>
                                    <p class="font-semibold text-gray-900"><?= (int)$projectsSummary['active'] ?> de <?= (int)$projectsSummary['total'] ?></p>
                                </div>
                                <?php if (!$hideClientValues): ?>
                                <div class="flex items-center justify-between">
                                    <p class="text-sm text-gray-600">Recorrência mensal</p>
                                    <p class="font-bold text-emerald-700" id="sidebarRecurrentValueLabel">R$ <?= number_format($projectsSummary['value'] ?? 0, 2, ',', '.') ?>/mês</p>
                                </div>
                                <div class="flex items-center justify-between pt-2 border-t border-gray-100">
                                    <p class="text-sm text-gray-600">Total já pago (Investido)</p>
                                    <p class="font-bold text-indigo-700">R$ <?= number_format($clientFinancialStats['paid_total'] ?? 0, 2, ',', '.') ?> <span class="text-xs font-normal text-gray-500">(<?= (int)($clientFinancialStats['paid_count'] ?? 0) ?>x)</span></p>
                                </div>
                                <?php endif; ?>
                                <?php if (!$hidePaymentHistory && !empty($client['asaas_subscription_id'])): ?>
                                    <div class="pt-2 border-t border-gray-100">
                                        <p class="text-xs text-gray-500">Assinatura Asaas</p>
                                        <p class="text-xs font-mono font-medium text-gray-800"><?= htmlspecialchars($client['asaas_subscription_id']) ?></p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <div class="text-center py-4 text-gray-500">
                                <i class="fas fa-folder-open text-2xl mb-2"></i>
                                <p class="text-sm">Nenhum projeto ativo</p>
                                <button onclick="showModalNovoProjeto()" class="mt-2 text-blue-600 hover:text-blue-700 text-sm">
                                    Criar primeiro projeto
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!$hideClientValues && !$hidePaymentHistory): ?>
                    <!-- Investimento do Cliente & Valor de Desenvolvimento -->
                    <div class="bg-white rounded-xl border border-gray-200 p-6">
                        <h3 class="text-lg font-semibold text-gray-900 mb-4">Investimento & Desenvolvimento</h3>
                        <p class="text-xs text-gray-500 -mt-3 mb-3">Total já investido pelo cliente e saldo de projetos contratados.</p>
                        <div id="devValueClientSummary" class="space-y-2.5">
                            <p class="text-sm text-gray-400">Carregando...</p>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Agendamentos / Reuniões -->
                    <div class="bg-white rounded-xl border border-gray-200 p-6">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-lg font-semibold text-gray-900">Reuniões</h3>
                            <button onclick="openMeetScheduleForClient()" class="text-red-600 hover:text-red-700 text-sm font-medium">
                                <i class="fab fa-google mr-1"></i>Agendar Meet
                            </button>
                        </div>
                        <div id="clientMeetingsList" class="space-y-4">
                            <div class="text-center py-4 text-gray-400 text-xs">Carregando agendamentos...</div>
                        </div>
                    </div>

                    <?php if (!$hideContracts || !$hideProposals || !$hideChecklists): ?>
                    <!-- SEÇÃO DE DOCUMENTOS (CONTRATOS, PROPOSTAS E CHECKLISTS) -->
                    <div class="bg-white rounded-xl border border-gray-200 p-6">
                        <div class="mb-4">
                            <?php
                            $docPartsLabel = [];
                            if (!$hideContracts) $docPartsLabel[] = 'contratos';
                            if (!$hideProposals) $docPartsLabel[] = 'propostas';
                            if (!$hideChecklists) $docPartsLabel[] = 'checklists';
                            ?>
                            <h3 class="text-base font-bold text-gray-900">Documentos</h3>
                            <p class="text-xs text-gray-500"><?= ucfirst(implode(', ', $docPartsLabel)) ?></p>
                            
                            <div class="flex flex-wrap gap-2 mt-3">
                                <?php if (!$hideContracts): ?>
                                <button onclick="openClientDocModal('CONTRACT')" class="px-2.5 py-1.5 bg-blue-50 text-blue-700 border border-blue-100 rounded-xl hover:bg-blue-100 transition text-xs font-semibold whitespace-nowrap inline-flex items-center gap-1">
                                    <i class="fas fa-file-contract text-blue-600"></i>
                                    <span>Contrato</span>
                                </button>
                                <?php endif; ?>
                                <?php if (!$hideProposals): ?>
                                <button onclick="openClientDocModal('PROPOSAL')" class="px-2.5 py-1.5 bg-purple-50 text-purple-700 border border-purple-100 rounded-xl hover:bg-purple-100 transition text-xs font-semibold whitespace-nowrap inline-flex items-center gap-1">
                                    <i class="fas fa-file-invoice-dollar text-purple-600"></i>
                                    <span>Proposta</span>
                                </button>
                                <?php endif; ?>
                                <?php if (!$hideChecklists): ?>
                                <button onclick="openClientDocModal('CHECKLIST')" class="px-2.5 py-1.5 bg-green-50 text-green-700 border border-green-100 rounded-xl hover:bg-green-100 transition text-xs font-semibold whitespace-nowrap inline-flex items-center gap-1">
                                    <i class="fas fa-tasks text-green-600"></i>
                                    <span>Checklist</span>
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Lista de Documentos -->
                        <div id="documentsList" class="space-y-3">
                            <div class="text-center py-6 text-gray-400">
                                <i class="fas fa-spinner fa-spin text-xl"></i>
                                <p class="mt-2 text-xs">Carregando documentos...</p>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Ações Rápidas -->
                    <div class="bg-white rounded-xl border border-gray-200 p-6">
                        <h3 class="text-lg font-semibold text-gray-900 mb-4">Ações Rápidas</h3>
                        <div class="space-y-2">
                            <?php if (!$hidePaymentHistory && !$hideClientValues && !empty($asaasCustomerId) && !empty($apiKey)): ?>
                                <button onclick="syncAsaasSubscription()" class="w-full px-4 py-2 bg-orange-600 text-white rounded-lg hover:bg-orange-700 transition text-sm font-medium mb-2">
                                    <i class="fas fa-sync-alt mr-2"></i>Atualizar Assinatura Asaas
                                </button>
                            <?php endif; ?>
                            <button onclick="sendEmail()" class="w-full px-4 py-2 bg-purple-600 text-white rounded-lg hover:bg-purple-700 transition text-sm font-medium">
                                <i class="fas fa-envelope mr-2"></i>Enviar E-mail
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>


    <!-- SCRIPTS para Documentos -->
    <script>
    const CLIENT_ID = <?= json_encode($clientId) ?>;
    
    // Funções de Documentos
    function loadClientDocuments() {
        const container = document.getElementById('documentsList');
        
        // Chamada real
        fetch(`api_client_documents.php?client_id=${CLIENT_ID}`)
        .then(r => r.json())
        .then(data => {
            if(data.success && data.documents.length > 0) {
                renderDocumentsList(data.documents);
            } else {
                container.innerHTML = '<p class="text-center text-gray-500 text-sm py-4">Nenhum documento gerado.</p>';
            }
        })
        .catch(err => {
            console.error('Erro docs:', err);
            container.innerHTML = '<p class="text-center text-red-500 text-sm py-4">Erro ao carregar documentos.</p>';
        });
    }

    function renderDocumentsList(docs) {
        const container = document.getElementById('documentsList');
        container.innerHTML = docs.map(doc => {
            let iconClass = 'bg-gray-100 text-gray-600';
            let iconCode = 'fa-file-alt';
            if (doc.type === 'CONTRACT') {
                iconClass = 'bg-blue-100 text-blue-600';
                iconCode = 'fa-file-signature';
            } else if (doc.type === 'PROPOSAL') {
                iconClass = 'bg-purple-100 text-purple-600';
                iconCode = 'fa-file-invoice-dollar';
            } else if (doc.type === 'CHECKLIST') {
                iconClass = 'bg-green-100 text-green-600';
                iconCode = 'fa-tasks';
            }
            return `
            <div class="flex items-center justify-between p-3 bg-gray-50 rounded-lg border border-gray-200 hover:bg-white transition">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-full flex items-center justify-center ${iconClass}">
                        <i class="fas ${iconCode}"></i>
                    </div>
                    <div>
                        <p class="text-sm font-medium text-gray-900">${doc.title}</p>
                        <div class="flex gap-2 text-xs text-gray-500">
                            <span>${doc.created_at_formatted}</span>
                            <span class="px-1.5 rounded ${getStatusColor(doc.status)}">${doc.status_label}</span>
                        </div>
                    </div>
                </div>
                <div class="flex gap-2">
                    <a href="${doc.edit_url || ('document_editor.php?id=' + doc.id + '&type=' + doc.type)}" class="p-2 text-gray-500 hover:text-blue-600" title="Editar">
                        <i class="fas fa-edit"></i>
                    </a>
                    <a href="view_document.php?h=${doc.hash}" target="_blank" class="p-2 text-gray-500 hover:text-blue-600" title="Ver Link Público">
                        <i class="fas fa-external-link-alt"></i>
                    </a>
                    <button onclick="copyLink('${doc.hash}')" class="p-2 text-gray-500 hover:text-green-600" title="Copiar Link">
                        <i class="fas fa-copy"></i>
                    </button>
                    <button onclick="deleteDocument(${doc.id}, '${doc.type}', '${doc.source || ''}')" class="p-2 text-red-400 hover:text-red-600" title="Excluir">
                        <i class="fas fa-trash"></i>
                    </button>
                </div>
            </div>
        `}).join('');
    }

    function deleteDocument(id, type, source) {
        Swal.fire({
            title: 'Excluir documento?',
            text: "Esta ação não pode ser desfeita!",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            cancelButtonColor: '#3085d6',
            confirmButtonText: 'Sim, excluir!',
            cancelButtonText: 'Cancelar'
        }).then((result) => {
            if (result.isConfirmed) {
                fetch('api_client_documents.php?action=delete', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({ id, type, source: source || '' })
                })
                .then(r => r.json())
                .then(data => {
                    if(data.success) {
                        Swal.fire('Excluído!', data.message, 'success');
                        loadClientDocuments();
                    } else {
                        Swal.fire('Erro', data.message, 'error');
                    }
                });
            }
        });
    }

    function getStatusColor(status) {
        // Simple mapping
        const map = {
            'DRAFT': 'bg-gray-200 text-gray-700',
            'SENT': 'bg-yellow-100 text-yellow-800',
            'SIGNED': 'bg-green-100 text-green-800',
            'ACCEPTED': 'bg-green-100 text-green-800',
            'REJECTED': 'bg-red-100 text-red-800'
        };
        return map[status] || 'bg-gray-100';
    }

    function copyLink(hash) {
        const url = `${window.location.origin}/view_document.php?h=${hash}`;
        navigator.clipboard.writeText(url).then(() => {
            const Toast = Swal.mixin({
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 3000
            });
            Toast.fire({ icon: 'success', title: 'Link copiado!' });
        });
    }

    // --- Meetings Logic ---
    function openMeetScheduleForClient() {
        if (typeof openMeetScheduleForLead === 'function') {
            // Reusing the lead function concept but for client
            openMeetScheduleAPI('client', <?= (int)$clientId ?>);
        } else {
            // Simple direct prompt if lead modal helper not available
            Swal.fire({
                title: 'Agendar com Google Meet',
                html: `
                    <input id="meet_title" class="swal2-input" placeholder="Assunto da Reunião" value="Reunião com <?= addslashes($client['name']) ?>">
                    <textarea id="meet_desc" class="swal2-textarea" placeholder="Descrição/Pauta"></textarea>
                    <div style="margin-top:10px; text-align:left; font-size:12px; color:#666;">Início:</div>
                    <input type="datetime-local" id="meet_start" class="swal2-input" value="<?= date('Y-m-d\TH:i', strtotime('+1 hour')) ?>">
                    <div style="margin-top:10px; text-align:left; font-size:12px; color:#666;">Fim:</div>
                    <input type="datetime-local" id="meet_end" class="swal2-input" value="<?= date('Y-m-d\TH:i', strtotime('+2 hours')) ?>">
                `,
                showCancelButton: true,
                confirmButtonText: 'Agendar Agora',
                confirmButtonColor: '#ef4444',
                preConfirm: () => {
                    return {
                        title: document.getElementById('meet_title').value,
                        description: document.getElementById('meet_desc').value,
                        start_time: document.getElementById('meet_start').value,
                        end_time: document.getElementById('meet_end').value,
                        client_id: <?= (int)$clientId ?>
                    }
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    saveMeeting(result.value);
                }
            });
        }
    }

    function saveMeeting(data) {
        Swal.fire({title: 'Agendando...', didOpen: () => Swal.showLoading()});
        fetch('api_calendar.php?action=schedule_meeting', {
            method: 'POST',
            body: JSON.stringify(data),
            headers: {'Content-Type': 'application/json'}
        })
        .then(r => r.json())
        .then(res => {
            if(res.success) {
                Swal.fire('Sucesso!', 'Reunião agendada e e-mails enviados.', 'success');
                loadClientMeetings();
            } else {
                Swal.fire('Erro', res.message, 'error');
            }
        });
    }

    function loadClientMeetings() {
        const list = document.getElementById('clientMeetingsList');
        fetch('api_calendar.php?action=get_meetings&client_id=<?= $clientId ?>')
        .then(r => r.json())
        .then(res => {
            if(res.success && res.meetings.length > 0) {
                list.innerHTML = '';
                res.meetings.forEach(m => {
                    const start = new Date(m.start_time).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' });
                    const div = document.createElement('div');
                    div.className = 'p-3 bg-gray-50 rounded-lg border border-gray-100';
                    div.innerHTML = `
                        <div class="flex justify-between items-start mb-2">
                             <div class="font-bold text-sm text-gray-800">${m.title}</div>
                             <span class="text-[10px] font-bold px-1.5 py-0.5 bg-blue-100 text-blue-600 rounded">${m.status.toUpperCase()}</span>
                        </div>
                        <div class="text-[11px] text-gray-500 mb-3">
                             <i class="far fa-calendar-alt mr-1"></i> ${start}
                        </div>
                        <a href="${m.meet_link}" target="_blank" class="block w-full text-center py-1.5 bg-red-600 hover:bg-red-700 text-white text-[10px] font-bold rounded transition">
                             <i class="fab fa-google mr-1"></i> ENTRAR NO MEET
                        </a>
                    `;
                    list.appendChild(div);
                });
            } else {
                list.innerHTML = '<div class="text-center py-4 text-gray-400 text-xs">Nenhuma reunião agendada.</div>';
            }
        });
    }

    // Init on load
    document.addEventListener('DOMContentLoaded', () => {
        loadClientDocuments();
        loadClientMeetings();
    });
    </script>

        <!-- Modal Novo Projeto -->
    <div id="modalNovoProjeto" class="hidden mt-6">
        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-xl font-bold text-gray-900">Novo Projeto</h2>
                <button type="button" onclick="fecharModalNovoProjeto()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>
            <form id="formNovoProjeto" onsubmit="saveProjeto(event)" class="p-6">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div class="md:col-span-2">
                        <label class="block text-sm font-medium text-gray-700 mb-2">Tipo de Projeto</label>
                        <select name="project_type" id="projectTypeSelect" onchange="toggleWebFieldsByType()" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                            <option value="WEBSITE" selected>Site / Sistema Web</option>
                            <option value="LANDING_PAGE">Landing Page de Alta Conversão</option>
                            <option value="ECOMMERCE">Loja Virtual / E-commerce</option>
                            <option value="SOCIAL_MEDIA">Social Media & Conteúdo</option>
                            <option value="ADS_TRAFEGO">Tráfego Pago (Google & Meta Ads)</option>
                            <option value="GRAFICO">Identidade Visual / Projeto Gráfico</option>
                            <option value="REVISTA">Revista / Editorial</option>
                            <option value="OUTRO">Outro</option>
                        </select>
                        <p class="text-xs text-gray-500 mt-1">Campos de domínio, URL, repositório e WHM aparecem apenas para projetos Web (Site, Landing Page ou E-commerce).</p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Nome do Projeto *</label>
                        <input type="text" name="name" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Status (lifecycle)</label>
                        <select name="lifecycle_status" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                            <option value="IN_PROGRESS">Em andamento</option>
                            <option value="PENDING_APPROVAL">Em aprovação</option>
                            <option value="PLANNED">Planejado</option>
                            <option value="ON_HOLD">Pausado</option>
                            <option value="COMPLETED">Concluido</option>
                            <option value="CANCELED">Cancelado</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Data de inicio</label>
                        <input type="date" name="start_date" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Prazo (due date)</label>
                        <input type="date" name="due_date" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-sm font-medium text-gray-700 mb-2">Descricao</label>
                        <textarea name="description" rows="3" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent"></textarea>
                    </div>
                    <div class="web-only-field">
                        <label class="block text-sm font-medium text-gray-700 mb-2">Dominio</label>
                        <input type="text" name="domain" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent" placeholder="ex: meusite.com.br">
                    </div>
                    <div class="web-only-field">
                        <label class="block text-sm font-medium text-gray-700 mb-2">URL principal</label>
                        <input type="url" name="main_url" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent" placeholder="https://site.com.br">
                    </div>
                    <div class="web-only-field">
                        <label class="block text-sm font-medium text-gray-700 mb-2">Repositorio</label>
                        <input type="url" name="repository_url" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent" placeholder="https://github.com/...">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Plano de manutencao</label>
                        <select name="maintenance_plan_type" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                            <option value="NONE">Sem manutencao</option>
                            <option value="MONTHLY">Mensal</option>
                            <option value="QUARTERLY">Trimestral</option>
                            <option value="ADHOC">Avulso</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">SLA prioridade</label>
                        <select name="sla_priority" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                            <option value="P3">P3</option>
                            <option value="P1">P1</option>
                            <option value="P2">P2</option>
                            <option value="P4">P4</option>
                        </select>
                    </div>
                    <!-- Valor de Desenvolvimento (Avulso) -->
                    <div class="md:col-span-2 bg-blue-50/60 p-4 rounded-xl border border-blue-100 mb-2">
                        <label class="block text-sm font-semibold text-gray-900 mb-1">
                            <i class="fas fa-coins text-blue-600 mr-1.5"></i>Valor do Projeto (Desenvolvimento Avulso)
                        </label>
                        <p class="text-xs text-gray-500 mb-2.5">Valor único/fechado cobrado para criar ou desenvolver este projeto.</p>
                        <div class="relative max-w-xs">
                            <span class="absolute inset-y-0 left-0 pl-3 flex items-center text-gray-500 text-sm font-medium">R$</span>
                            <input type="number" step="0.01" min="0" name="development_value" class="w-full pl-9 pr-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent bg-white text-sm" placeholder="0,00">
                        </div>
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-sm font-medium text-gray-700 mb-2">Membros</label>
                        <input type="text" id="projectMembersSearch" class="w-full mb-2 px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent" placeholder="Buscar usuario...">
                        <select id="projectMembers" name="members" multiple class="w-full h-40 px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                            <?php if (!empty($internalUsers)): ?>
                                <?php foreach ($internalUsers as $user): ?>
                                    <option value="<?= (int)$user['id'] ?>">
                                        <?= htmlspecialchars($user['name']) ?> (<?= htmlspecialchars($user['email']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </select>
                        <p class="text-xs text-gray-500 mt-1">Somente usuarios internos (nao clientes).</p>
                    </div>

                    <?php if ($whmModuleEnabled): ?>
                    <div class="md:col-span-2 border-t border-gray-200 pt-4 mt-2 web-only-field">
                        <h3 class="text-sm font-semibold text-gray-900 mb-3">WHM / Hosting</h3>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">WHM Account (usuario cPanel)</label>
                                <input type="text" name="whm_account_ref" list="whmAccountsList" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent" placeholder="ex: cliente123">
                                <datalist id="whmAccountsList"></datalist>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Servidor WHM</label>
                                <select id="projectWhmServer" name="whm_server_id" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent" onchange="loadWhmPackages()">
                                    <option value="">Usar configuracao global</option>
                                    <?php if (!empty($whmServers)): ?>
                                        <?php foreach ($whmServers as $server): ?>
                                            <option value="<?= (int)$server['id'] ?>">
                                                <?= htmlspecialchars($server['name']) ?> - <?= htmlspecialchars($server['api_base_url']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </select>
                            </div>
                            <div class="md:col-span-2">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Plano WHM</label>
                                <select id="projectWhmPlan" name="whm_plan" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                                    <option value="">Carregando planos do WHM...</option>
                                </select>
                                <p class="text-xs text-gray-500 mt-1">Lista lida do WHM (listpkgs). Se estiver vazio, verifique token e permissao.</p>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="md:col-span-2 border-t border-gray-200 pt-4 mt-2">
                        <h3 class="text-sm font-semibold text-gray-900 mb-3">Cobranca</h3>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Modo</label>
                                <select id="projectBillingMode" name="billing_mode" onchange="toggleCreateBillingFields()" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                                    <?php if ($planosModuleEnabled): ?>
                                    <option value="PLAN">Plano (Asaas Auto)</option>
                                    <?php endif; ?>
                                    <option value="MANUAL" <?= !$planosModuleEnabled ? 'selected' : '' ?>>Manual (Asaas Auto)</option>
                                    <option value="NONE">Sem cobrança</option>
                                </select>
                            </div>
                                <!-- PIX financial fields removed -->
                    </div>
                            <div id="projectPlanWrapper">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Plano *</label>
                                <select id="projectPlanId" name="plan_id" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                                    <option value="">Carregando planos...</option>
                                </select>
                            </div>
                            <div id="projectManualWrapper" class="hidden">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Valor manual</label>
                                <input type="number" step="0.01" id="projectManualAmount" name="manual_amount" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                            </div>
                            <div id="projectCycleWrapper" class="hidden">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Ciclo</label>
                                <select id="projectBillingCycle" name="billing_cycle" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                                    <option value="MONTHLY">Mensal</option>
                                    <option value="QUARTERLY">Trimestral</option>
                                    <option value="YEARLY">Anual</option>
                                    <option value="ONE_TIME">Unico</option>
                                </select>
                            </div>
                            <div id="projectNextDateWrapper">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Proxima cobranca</label>
                                <input type="date" id="projectNextBillingDate" name="next_billing_date" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                            </div>
                            <div id="projectAsaasFieldsWrapper" class="space-y-4"><div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Tolerancia (dias)</label>
                                <input type="number" id="projectGraceDays" name="grace_period_days" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent" value="<?= (int)$defaultGraceDays ?>">
                            </div>
                            <div class="flex items-center gap-2 mt-2">
                                <input type="checkbox" id="projectBillingActive" class="rounded border-gray-300" checked>
                                <label for="projectBillingActive" class="text-sm text-gray-700">Cobranca ativa</label>
                            </div></div>
                        </div>
                    </div>

                    <!-- Entrevista de Briefing Conversacional IA ao Criar Projeto (Opcional) -->
                    <div class="md:col-span-2 border-t border-gray-200 pt-4 mt-2">
                        <div class="bg-purple-50/70 border border-purple-200 rounded-xl p-4 space-y-3">
                            <label class="flex items-start gap-3 cursor-pointer">
                                <input type="checkbox" id="newProjEnableConversationalBriefing" onchange="toggleNewProjBriefingDispatch()" class="mt-1 rounded border-purple-300 text-purple-600 focus:ring-purple-500">
                                <div>
                                    <span class="text-sm font-semibold text-purple-950 flex items-center gap-2">
                                        <i class="fas fa-comments text-purple-600"></i>
                                        Já criar Entrevista de Briefing Fluida com IA para este projeto
                                    </span>
                                    <span class="block text-xs text-purple-700 mt-0.5">Nosso Agente IA conduzirá um bate-papo fluido com o cliente (1 pergunta por vez, aceitando texto, áudio e anexos) adaptado ao tipo deste projeto.</span>
                                </div>
                            </label>

                            <div id="newProjBriefingDispatchBox" class="hidden space-y-3 pt-2 border-t border-purple-200/60">
                                <div>
                                    <label class="block text-xs font-semibold text-purple-950 mb-1">Instruções / Contexto extra para o Agente conduzir a conversa (Opcional)</label>
                                    <textarea id="newProjAgentInstructions" rows="2" class="w-full px-3 py-2 border border-purple-200 rounded-lg bg-white text-xs focus:ring-2 focus:ring-purple-500 outline-none" placeholder="Ex: O cliente é médico ortopedista; pergunte se atende convênios ou só particular e peça a logo atual..."></textarea>
                                </div>
                                <div class="flex flex-wrap items-center gap-4 bg-white px-3 py-2 rounded-lg border border-purple-100">
                                    <label class="inline-flex items-center gap-2 text-xs font-medium text-gray-700 cursor-pointer">
                                        <input type="checkbox" id="newProjSendWa" class="rounded border-gray-300 text-green-600" checked>
                                        <span><i class="fab fa-whatsapp text-green-600 mr-1"></i>Enviar link no WhatsApp do cliente</span>
                                    </label>
                                    <label class="inline-flex items-center gap-2 text-xs font-medium text-gray-700 cursor-pointer">
                                        <input type="checkbox" id="newProjSendEmail" class="rounded border-gray-300 text-blue-600" checked>
                                        <span><i class="fas fa-envelope text-blue-600 mr-1"></i>Enviar por E-mail</span>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                

                <div class="flex justify-end space-x-3 mt-6">
                    <button type="button" onclick="fecharModalNovoProjeto()" class="px-6 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 transition">
                        Cancelar
                    </button>
                    <button type="submit" class="px-6 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition">
                        <i class="fas fa-save mr-2"></i>Salvar Projeto
                    </button>
                </div>
            </form>
        </div>
    </div>

        <!-- Modal Alterar Plano -->
<!-- Modal Alterar Plano -->
    <div id="modalAlterarPlano" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-md mx-4">
            <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
                <h2 class="text-xl font-bold text-gray-900">Alterar Plano</h2>
                <button type="button" onclick="fecharModalAlterarPlano()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>
            <form id="formAlterarPlano" onsubmit="updateProjectPlan(event)" class="p-6">
                <input type="hidden" id="alterProjectId" name="project_id">
                <p id="alterProjectName" class="text-sm text-gray-600 mb-4"></p>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Novo Plano *</label>
                    <select id="alterPlanId" name="plan_id" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                        <option value="">Carregando planos...</option>
                    </select>
                </div>
                <div class="flex justify-end space-x-3 mt-6">
                    <button type="button" onclick="fecharModalAlterarPlano()" class="px-6 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 transition">
                        Cancelar
                    </button>
                    <button type="submit" class="px-6 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition">
                        <i class="fas fa-check mr-2"></i>Atualizar
                    </button>
                </div>
            </form>
        </div>
    </div>

        <!-- Modal Novo Contato -->
    <div id="modalNovoSubUsuario" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-md mx-4">
            <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
                <h2 class="text-xl font-bold text-gray-900">Novo Contato</h2>
                <button onclick="fecharModalNovoSubUsuario()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>

            <form id="formNovoSubUsuario" onsubmit="criarSubUsuario(event)" class="p-6">
                <div class="space-y-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Foto (opcional)</label>
                        <input type="file" name="avatar" accept="image/png,image/jpeg,image/webp" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Nome Completo *</label>
                        <input type="text" name="name" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">E-mail *</label>
                        <input type="email" name="email" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Telefone</label>
                        <input type="text" name="phone" id="sub_user_phone" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Celular</label>
                        <input type="text" name="mobile_phone" id="sub_user_mobile" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Funcao / Departamento *</label>
                        <select name="role" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                            <option value="">Selecione...</option>
                            <option value="principal">Principal</option>
                            <option value="financeiro">Financeiro</option>
                            <option value="ti">TI / Tecnico</option>
                            <option value="gerente">Gerente</option>
                            <option value="suporte">Suporte</option>
                            <option value="outros">Outros</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Senha de Acesso (opcional)</label>
                        <div class="relative">
                            <input type="password" name="password" id="sub_user_password" placeholder="Padrão: CPF/CNPJ do cliente" class="w-full px-4 py-2 pr-10 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent text-sm">
                            <button type="button" onclick="togglePasswordVisibility('sub_user_password', this)" class="absolute right-3 top-2.5 text-gray-400 hover:text-gray-600">
                                <i class="fas fa-eye"></i>
                            </button>
                        </div>
                    </div>

                    <div class="bg-blue-50 border border-blue-200 rounded-lg p-3">
                        <p class="text-xs text-blue-800">
                            <i class="fas fa-info-circle mr-1"></i>
                            Deixe a senha em branco para usar automaticamente o CPF/CNPJ cadastrado do cliente.
                        </p>
                    </div>
                </div>
                <div class="flex justify-end space-x-3 mt-6">
                    <button type="button" onclick="fecharModalNovoSubUsuario()" class="px-6 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 transition">
                        Cancelar
                    </button>
                    <button type="submit" class="px-6 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition">
                        <i class="fas fa-plus mr-2"></i>Criar Contato
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Editar Contato -->
    <div id="modalEditarContato" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-md mx-4">
            <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
                <h2 class="text-xl font-bold text-gray-900">Editar Contato</h2>
                <button onclick="fecharModalEditarContato()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>

            <form id="formEditarContato" onsubmit="salvarEdicaoContato(event)" class="p-6">
                <input type="hidden" id="editContactId">
                <div class="space-y-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Nome *</label>
                        <input type="text" id="editContactName" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Email *</label>
                        <input type="email" id="editContactEmail" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Telefone</label>
                        <input type="text" id="editContactPhone" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Celular</label>
                        <input type="text" id="editContactMobile" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Cargo/Função</label>
                        <input type="text" id="editContactRole" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
                    </div>

                    <div class="border-t border-gray-100 pt-4 mt-2">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Nova Senha (opcional)</label>
                        <div class="relative">
                            <input type="password" id="editContactPassword" placeholder="Deixe em branco para não alterar" class="w-full px-4 py-2 pr-10 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent text-sm">
                            <button type="button" onclick="togglePasswordVisibility('editContactPassword', this)" class="absolute right-3 top-2.5 text-gray-400 hover:text-gray-600">
                                <i class="fas fa-eye"></i>
                            </button>
                        </div>
                        <p class="text-xs text-gray-500 mt-1">Preencha apenas se quiser forçar uma nova senha para este contato.</p>
                    </div>
                </div>

                <div class="flex justify-end space-x-3 mt-6">
                    <button type="button" onclick="fecharModalEditarContato()" class="px-6 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 transition">
                        Cancelar
                    </button>
                    <button type="submit" class="px-6 py-2 bg-indigo-600 text-white rounded-lg hover:bg-indigo-700 transition">
                        <i class="fas fa-save mr-2"></i>Salvar Alterações
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Resetar / Forçar Senha do Usuário -->
    <div id="modalResetSenhaUsuario" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden transform transition-all">
            <div class="bg-gradient-to-r from-orange-500 to-amber-600 px-6 py-4 flex items-center justify-between text-white">
                <div class="flex items-center space-x-3">
                    <div class="w-9 h-9 bg-white/20 rounded-xl flex items-center justify-center">
                        <i class="fas fa-key text-lg"></i>
                    </div>
                    <div>
                        <h2 class="text-base font-bold">Redefinir Senha de Acesso</h2>
                        <p id="resetModalUserName" class="text-xs text-orange-100 truncate max-w-[220px]"></p>
                    </div>
                </div>
                <button type="button" onclick="fecharModalResetSenha()" class="text-white/80 hover:text-white p-1 rounded-lg hover:bg-white/10 transition">
                    <i class="fas fa-times text-lg"></i>
                </button>
            </div>

            <div class="p-6 space-y-5">
                <input type="hidden" id="resetModalUserId">

                <!-- Opção 1: Resetar para CPF/CNPJ -->
                <div class="border border-orange-200 bg-orange-50/50 rounded-xl p-4">
                    <div class="flex items-start gap-3">
                        <div class="w-8 h-8 rounded-lg bg-orange-100 text-orange-600 flex items-center justify-center shrink-0 mt-0.5">
                            <i class="fas fa-id-card"></i>
                        </div>
                        <div class="flex-1">
                            <h3 class="text-sm font-bold text-gray-900">Resetar para CPF / CNPJ</h3>
                            <p class="text-xs text-gray-600 mt-0.5">Define a senha padrão com apenas os números do documento do cliente.</p>
                            
                            <div id="resetClientDocInfo" class="mt-2.5 text-xs bg-white p-2.5 rounded-lg border border-orange-100 text-gray-700">
                                <!-- Preenchido via JS com o documento formatado e limpo -->
                            </div>

                            <button type="button" id="btnResetToDoc" onclick="executarResetSenhaDocumento()" class="mt-3 w-full py-2.5 px-3 bg-orange-600 hover:bg-orange-700 active:bg-orange-800 text-white rounded-lg text-xs font-semibold transition flex items-center justify-center gap-1.5 shadow-sm">
                                <i class="fas fa-sync-alt"></i>
                                <span>Resetar para CPF/CNPJ do Cliente</span>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Divisor -->
                <div class="relative flex items-center justify-center">
                    <div class="border-t border-gray-200 w-full"></div>
                    <span class="bg-white px-3 text-xs text-gray-400 font-medium uppercase tracking-wider absolute">ou forçar senha manual</span>
                </div>

                <!-- Opção 2: Forçar Senha Manual -->
                <div class="border border-indigo-100 bg-indigo-50/40 rounded-xl p-4">
                    <div class="flex items-start gap-3 mb-3">
                        <div class="w-8 h-8 rounded-lg bg-indigo-100 text-indigo-600 flex items-center justify-center shrink-0 mt-0.5">
                            <i class="fas fa-user-shield"></i>
                        </div>
                        <div class="flex-1">
                            <h3 class="text-sm font-bold text-gray-900">Forçar Senha Manual (Admin)</h3>
                            <p class="text-xs text-gray-600 mt-0.5">Como administrador, defina qualquer senha personalizada para o cliente.</p>
                        </div>
                    </div>

                    <div class="space-y-3">
                        <div class="relative">
                            <input type="password" id="forcePasswordInput" placeholder="Digite a nova senha desejada" class="w-full px-3.5 py-2.5 pr-20 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500">
                            <div class="absolute right-2 top-2 flex items-center space-x-1">
                                <button type="button" onclick="gerarSenhaAleatoria()" title="Gerar senha aleatória" class="text-gray-400 hover:text-indigo-600 p-1 rounded">
                                    <i class="fas fa-magic text-xs"></i>
                                </button>
                                <button type="button" onclick="togglePasswordVisibility('forcePasswordInput', this)" title="Ver/Ocultar" class="text-gray-400 hover:text-gray-600 p-1 rounded">
                                    <i class="fas fa-eye text-xs"></i>
                                </button>
                            </div>
                        </div>

                        <label class="flex items-center space-x-2 text-xs text-gray-700 cursor-pointer">
                            <input type="checkbox" id="forceMustChange" checked class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                            <span>Exigir que o cliente troque a senha no próximo acesso</span>
                        </label>

                        <button type="button" id="btnForcePassword" onclick="executarForcarSenhaManual()" class="w-full py-2.5 px-3 bg-indigo-600 hover:bg-indigo-700 active:bg-indigo-800 text-white rounded-lg text-xs font-semibold transition flex items-center justify-center gap-1.5 shadow-sm">
                            <i class="fas fa-check"></i>
                            <span>Definir e Salvar Senha Manual</span>
                        </button>
                    </div>
                </div>
            </div>

            <div class="bg-gray-50 px-6 py-3 border-t border-gray-100 flex justify-end">
                <button type="button" onclick="fecharModalResetSenha()" class="px-4 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-200 rounded-lg transition">
                    Fechar
                </button>
            </div>
        </div>
    </div>

    <!-- Modal Editar Foto Contato -->
    <div id="modalFotoContato" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-md mx-4">
            <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
                <h2 class="text-xl font-bold text-gray-900">Atualizar Foto do Contato</h2>
                <button type="button" onclick="fecharModalFotoContato()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>

            <form id="formFotoContato" onsubmit="atualizarFotoContato(event)" class="p-6">
                <input type="hidden" name="id" id="fotoContatoId">
                <p id="fotoContatoNome" class="text-sm text-gray-600 mb-4"></p>
                <div class="space-y-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Nova foto *</label>
                        <input type="file" name="avatar" accept="image/png,image/jpeg,image/webp" required class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    </div>
                    <div class="bg-blue-50 border border-blue-200 rounded-lg p-3">
                        <p class="text-sm text-blue-800">
                            <i class="fas fa-info-circle mr-1"></i>
                            Imagens até 2MB (JPG, PNG ou WebP).
                        </p>
                    </div>
                </div>

                <div class="flex justify-end space-x-3 mt-6">
                    <button type="button" onclick="fecharModalFotoContato()" class="px-6 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 transition">
                        Cancelar
                    </button>
                    <button type="submit" class="px-6 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition">
                        <i class="fas fa-save mr-2"></i>Salvar Foto
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Cobrança do Projeto -->
    <div id="modalBilling" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-xl mx-4">
            <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
                <h2 class="text-xl font-bold text-gray-900">Cobrança do Projeto</h2>
                <button type="button" onclick="fecharModalBilling()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>

            <form id="formBilling" onsubmit="saveProjectBilling(event)" class="p-6">
                <input type="hidden" id="billingProjectId" name="project_id">
                <p id="billingProjectName" class="text-sm text-gray-600 mb-4"></p>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div class="md:col-span-2">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Modo de cobrança</label>
                        <select id="billingMode" name="mode" onchange="toggleBillingFields()" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                            <option value="PLAN">Plano (Asaas Auto)</option>
                            <option value="MANUAL">Manual (Asaas Auto)</option>
                            <option value="NONE">Sem cobrança</option>
                            <option value="PIX">PIX / Manual (Fora Asaas)</option>
                        </select>
                    </div>

                    

                    <div id="billingPlanWrapper" class="md:col-span-2">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Plano</label>
                        <select id="billingPlanId" name="plan_id" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"></select>
                    </div>

                    <div id="billingManualAmountWrapper">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Valor manual</label>
                        <input type="number" step="0.01" id="billingManualAmount" name="manual_amount" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                    </div>

                    <div id="billingCycleWrapper">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Ciclo</label>
                        <select id="billingCycle" name="billing_cycle" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                            <option value="MONTHLY">Mensal</option>
                            <option value="QUARTERLY">Trimestral</option>
                            <option value="YEARLY">Anual</option>
                            <option value="ONE_TIME">Única</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Próxima cobrança</label>
                        <input type="date" id="billingNextDate" name="next_billing_date" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Dias de tolerância</label>
                        <input type="number" id="billingGraceDays" name="grace_period_days" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500" value="0">
                    </div>
                    <div class="md:col-span-2">
                        <label class="inline-flex items-center space-x-2">
                            <input type="checkbox" id="billingIsActive" class="rounded border-gray-300">
                            <span class="text-sm text-gray-700">Cobrança ativa</span>
                        </label>
                    </div>
                </div>

                <!-- Payments History removed -->

                <div class="flex justify-end space-x-3 mt-6">
                    <button type="button" onclick="fecharModalBilling()" class="px-6 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 transition">Cancelar</button>
                    <button type="submit" class="px-6 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition">
                        <i class="fas fa-save mr-2"></i>Salvar
                    </button>
                </div>
            </form>

                <div class="border-t border-gray-200 pt-4">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-gray-500">
                                <th class="py-2">Título</th>
                                <th>Status</th>
                                <th>Arquivo</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody id="contractsList"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Proposals -->
    <div id="modalProposals" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-3xl mx-4">
            <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
                <h2 class="text-xl font-bold text-gray-900">Propostas</h2>
                <button type="button" onclick="fecharModalProposals()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>

            <div class="p-6 space-y-4">
                <p id="proposalsProjectName" class="text-sm text-gray-600"></p>

                <form id="formProposal" onsubmit="createProposal(event)" class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <input type="hidden" id="proposalProjectId" name="project_id">
                    <div class="md:col-span-2">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Título</label>
                        <input type="text" name="title" required class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Status</label>
                        <select name="status" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                            <option value="DRAFT">Rascunho</option>
                            <option value="SENT">Enviada</option>
                            <option value="ACCEPTED">Aceita</option>
                            <option value="REJECTED">Rejeitada</option>
                            <option value="EXPIRED">Expirada</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Valor</label>
                        <input type="number" step="0.01" name="amount" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Válida até</label>
                        <input type="date" name="valid_until" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Arquivo</label>
                        <input type="file" name="file" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Conteúdo</label>
                        <textarea name="content_html" rows="3" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"></textarea>
                    </div>
                    <div class="md:col-span-2 flex justify-end">
                        <button type="submit" class="px-6 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition">Adicionar</button>
                    </div>
                </form>

                <div class="border-t border-gray-200 pt-4">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-gray-500">
                                <th class="py-2">Título</th>
                                <th>Status</th>
                                <th>Arquivo</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody id="proposalsList"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <script>
        const clientId = <?= (int)$clientId ?>;
        // Pagina restrita a admin, entao sempre true. Se mudar logica, ajustar aqui.
        const isAdmin = true;


        async function createManualCharge(projectId) {
             const { value: confirm } = await Swal.fire({
                title: 'Criar cobrança?',
                text: "Deseja gerar uma cobrança manual no Asaas para este projeto?",
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#3085d6',
                cancelButtonColor: '#d33',
                confirmButtonText: 'Sim, criar!',
                cancelButtonText: 'Cancelar'
            });

            if (confirm) {
                try {
                    const data = await fetchJson(`api_projects.php?action=create_asaas_manual_charge&id=${projectId}`, { method: 'POST' });
                    if (data.success) {
                        Swal.fire('Criada!', 'Cobrança gerada com sucesso no Asaas.', 'success');
                        loadProjects();
                    } else {
                        Swal.fire('Erro', data.message || 'Erro ao criar cobrança', 'error');
                    }
                } catch (err) {
                    Swal.fire('Erro', err.message, 'error');
                }
            }
        }
        const defaultGraceDays = <?= (int)$defaultGraceDays ?>;
        let projectsPlansCache = null;

        function formatCurrency(value) {
            const number = Number(value || 0);
            return number.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
        }

        function escapeHtml(value) {
            return String(value ?? '').replace(/[&<>"']/g, (char) => {
                const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
                return map[char] || char;
            });
        }

        async function fetchJson(url, options) {
            const response = await fetch(url, options);
            const data = await response.json();
            if (!response.ok || data.success === false) {
                throw new Error(data.message || 'Erro ao processar a solicitação');
            }
            return data;
        }

        async function loadProjectPlans() {
            if (projectsPlansCache) {
                return projectsPlansCache;
            }
            try {
                console.log('Fetching plans from api_projects.php?action=get_plans...');
                const data = await fetchJson('api_projects.php?action=get_plans');
                console.log('Plans received:', data);
                projectsPlansCache = data.plans || [];
                return projectsPlansCache;
            } catch (err) {
                console.error('loadProjectPlans failed:', err);
                // Fallback attempt with api_planos.php if api_projects failed
                try {
                    console.log('Attempting fallback to api_planos.php?action=list...');
                    const data = await fetchJson('api_planos.php?action=list');
                    console.log('Plans received (fallback):', data);
                    projectsPlansCache = data.plans || [];
                    return projectsPlansCache;
                } catch (fallbackErr) {
                    console.error('Fallback failed:', fallbackErr);
                    // If both fail, at least stop the "Carregando" state
                    const select = document.getElementById('projectPlanId');
                    if (select) select.innerHTML = '<option value="">Erro ao carregar planos</option>';
                    throw err;
                }
            }
        }

        function fillPlanSelect(selectId, selectedId = null) {
            return loadProjectPlans().then((plans) => {
                const select = document.getElementById(selectId);
                if (!select) return;
                select.innerHTML = '<option value=\"\">Selecione um plano</option>';
                plans.forEach((plan) => {
                    const option = document.createElement('option');
                    option.value = plan.id;
                    option.textContent = `${plan.name} - ${formatCurrency(plan.price)}`;
                    if (selectedId && String(plan.id) === String(selectedId)) {
                        option.selected = true;
                    }
                    select.appendChild(option);
                });
            });
        }

        async function showModalBilling(projectId, projectName) {
            const modal = document.getElementById('modalBilling');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            document.getElementById('billingProjectId').value = projectId;
            document.getElementById('billingProjectName').textContent = projectName ? `Projeto: ${projectName}` : '';
            await fillPlanSelect('billingPlanId');

            try {
                const data = await fetchJson(`api_projects.php?action=get&id=${projectId}`);
                const project = data.project || {};
                document.getElementById('billingMode').value = project.billing_mode || 'PLAN';
                document.getElementById('billingPlanId').value = project.billing_plan_id || project.plan_id || '';
                document.getElementById('billingManualAmount').value = project.manual_amount || '';
                document.getElementById('billingCycle').value = project.billing_cycle || 'MONTHLY';
                document.getElementById('billingNextDate').value = project.next_billing_date || '';
                document.getElementById('billingGraceDays').value = project.grace_period_days || 0;
                document.getElementById('billingIsActive').checked = project.billing_active === undefined ? true : Boolean(Number(project.billing_active));
                
                // Fields for Tracking Values

                loadProjectPayments(projectId);
            } catch (err) {
                // se n?o existir, usar defaults
                document.getElementById('billingMode').value = 'PLAN';
                document.getElementById('billingPlanId').value = '';
                document.getElementById('billingManualAmount').value = '';
                document.getElementById('billingCycle').value = 'MONTHLY';
                document.getElementById('billingNextDate').value = '';
                document.getElementById('billingGraceDays').value = 0;
                document.getElementById('billingIsActive').checked = true;
            }

            toggleBillingFields();
        }

        function fecharModalBilling() {
            const modal = document.getElementById('modalBilling');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }

        function toggleBillingFields() {
            const mode = document.getElementById('billingMode').value;
            const planWrapper = document.getElementById('billingPlanWrapper');
            const manualWrapper = document.getElementById('billingManualAmountWrapper');
            const cycleWrapper = document.getElementById('billingCycleWrapper');

            if (planWrapper) planWrapper.classList.add('hidden');
            if (manualWrapper) manualWrapper.classList.add('hidden');
            if (cycleWrapper) cycleWrapper.classList.add('hidden');

            if (mode === 'PLAN') {
                if (planWrapper) planWrapper.classList.remove('hidden');
            } else if (mode === 'MANUAL') {
                if (manualWrapper) manualWrapper.classList.remove('hidden');
                if (cycleWrapper) cycleWrapper.classList.remove('hidden');
            }
        }

        async function saveProjectBilling(event) {
            event.preventDefault();
            const projectId = document.getElementById('billingProjectId').value;
            const mode = document.getElementById('billingMode').value;
            const payload = {
                project_id: projectId,
                mode: mode,
                plan_id: document.getElementById('billingPlanId').value || null,
                manual_amount: document.getElementById('billingManualAmount').value ? Number(document.getElementById('billingManualAmount').value) : null,
                billing_cycle: document.getElementById('billingCycle').value || null,
                next_billing_date: document.getElementById('billingNextDate').value || null,
                grace_period_days: Number(document.getElementById('billingGraceDays').value || 0),
                is_active: document.getElementById('billingIsActive').checked ? 1 : 0,
                // New Tracking Values
            };

            await fetchJson('api_projects.php?action=update_billing', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });

            fecharModalBilling();
            await loadProjects();
        }

        async function loadProjectPayments(projectId) {
            const list = document.getElementById('projectPaymentsList');
            list.innerHTML = '<p class="text-sm text-gray-500">Carregando pagamentos...</p>';
            try {
                const data = await fetchJson(`api_projects.php?action=list_project_payments&project_id=${projectId}`);
                if (data.payments && data.payments.length > 0) {
                    list.innerHTML = data.payments.map(p => `
                        <div class="flex items-center justify-between p-2 bg-white border border-gray-100 rounded-lg shadow-sm">
                            <div class="flex flex-col">
                                <span class="text-sm font-medium text-gray-900">${escapeHtml(p.description || 'Pagamento')}</span>
                                <span class="text-xs text-gray-500">${p.payment_date ? new Date(p.payment_date).toLocaleDateString() : '-'}</span>
                            </div>
                            <div class="flex items-center gap-3">
                                <span class="text-sm font-bold text-gray-900">${formatCurrency(p.amount)}</span>
                                <button type="button" onclick="deleteProjectPayment(${p.id}, ${projectId})" class="text-red-400 hover:text-red-600 p-1">
                                    <i class="fas fa-trash-alt text-xs"></i>
                                </button>
                            </div>
                        </div>
                    `).join('');
                } else {
                    list.innerHTML = '<p class="text-sm text-gray-400 italic">Nenhum pagamento registrado.</p>';
                }
            } catch (err) {
                list.innerHTML = '<p class="text-sm text-red-500">Erro ao carregar pagamentos</p>';
            }
        }

        async function addProjectPayment() {
            const projectId = document.getElementById('billingProjectId').value;
            const amount = parseFloat(document.getElementById('newPaymentAmount').value);
            const description = document.getElementById('newPaymentDesc').value;
            const date = document.getElementById('newPaymentDate').value;

            if (!amount || amount <= 0) {
                alert('Informe um valor válido');
                return;
            }

            try {
                const res = await fetchJson('api_projects.php?action=add_project_payment', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ project_id: projectId, amount, description, payment_date: date })
                });
                
                if (res.success) {
                    document.getElementById('newPaymentAmount').value = '';
                    document.getElementById('newPaymentDesc').value = '';
                    loadProjectPayments(projectId);
                    
                    // Atualizar resumo no topo do modal (action=get pegaria o novo pago/restante)
                    const projData = await fetchJson(`api_projects.php?action=get&id=${projectId}`);
                    if (projData.project) {
                    }
                    loadProjects(); // Atualizar lista atrás do modal
                }
            } catch (err) {
                alert('Erro: ' + err.message);
            }
        }

        async function deleteProjectPayment(paymentId, projectId) {
            if (!confirm('Excluir este pagamento?')) return;
            try {
                const res = await fetchJson('api_projects.php?action=delete_project_payment', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ payment_id: paymentId })
                });
                if (res.success) {
                    loadProjectPayments(projectId);
                    const projData = await fetchJson(`api_projects.php?action=get&id=${projectId}`);
                    if (projData.project) {
                    }
                    loadProjects();
                }
            } catch (err) {
                alert('Erro: ' + err.message);
            }
        }

        let briefingProjectId = null;
        let briefingProjectName = null;
        let briefingClientName = '<?= htmlspecialchars($client['name'] ?? '') ?>';
        
        async function showModalBriefing(projectId, projectName) {
            briefingProjectId = projectId;
            briefingProjectName = projectName;
            
            const modal = document.getElementById('modalBriefing');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            
            document.getElementById('briefingProjectName').textContent = projectName || '';
            document.getElementById('briefingClientName').textContent = briefingClientName || '';

            // Carregar templates disponíveis
            try {
                const res = await fetch('api_briefing.php?action=list_templates');
                const data = await res.json();
                const select = document.getElementById('briefingTemplateSelect');
                
                if (data.success && data.templates) {
                    select.innerHTML = '<option value="">Selecione um template...</option>' + 
                        data.templates.map(t => `<option value="${t.id}">${t.title} (${t.fields_count} campos)</option>`).join('');
                } else {
                    select.innerHTML = '<option value="">Erro ao carregar templates</option>';
                }
            } catch (err) {
                console.error('Erro ao carregar templates:', err);
            }
        }

        function fecharModalBriefing() {
            const modal = document.getElementById('modalBriefing');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }

        async function saveDraftBriefing() {
            const templateId = document.getElementById('briefingTemplateSelect').value;
            if (!templateId) {
                alert('Selecione um template');
                return;
            }
            if (!briefingProjectId) {
                alert('Projeto não identificado');
                return;
            }

            try {
                const res = await fetch('api_briefings.php?action=create', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        project_id: briefingProjectId,
                        template_id: templateId,
                        status: 'draft'
                    })
                });
                const data = await res.json();
                
                if (data.success) {
                    alert('Briefing criado como rascunho!');
                    fecharModalBriefing();
                    loadProjectBriefings(briefingProjectId);
                } else {
                    alert('Erro: ' + data.message);
                }
            } catch (err) {
                console.error(err);
                alert('Erro ao criar briefing');
            }
        }

        async function createAndSendBriefing() {
            const templateId = document.getElementById('briefingTemplateSelect').value;
            if (!templateId) {
                alert('Selecione um template');
                return;
            }
            if (!briefingProjectId) {
                alert('Projeto não identificado');
                return;
            }

            try {
                // Criar briefing
                const res = await fetch('api_briefings.php?action=create', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        project_id: briefingProjectId,
                        template_id: templateId,
                        status: 'sent'
                    })
                });
                const data = await res.json();
                
                if (data.success) {
                    // Gerar link público para o cliente preencher
                    const linkRes = await fetch('api_briefing.php?action=create_briefing_link', {
                        method: 'POST',
                        body: new URLSearchParams({
                            template_id: templateId,
                            client_id: <?= $clientId ?>
                        })
                    });
                    const linkData = await linkRes.json();
                    
                    if (linkData.success) {
                        // Mostrar link gerado
                        const link = linkData.link;
                        const copyText = `Briefing criado!\n\nLink para o cliente preencher:\n${link}`;
                        
                        if (confirm(copyText + '\n\nDeseja copiar o link?')) {
                            navigator.clipboard.writeText(link);
                            alert('Link copiado para área de transferência!');
                        }
                        
                        fecharModalBriefing();
                        loadProjectBriefings(briefingProjectId);
                    } else {
                        alert('Briefing criado, mas erro ao gerar link: ' + linkData.message);
                    }
                } else {
                    alert('Erro: ' + data.message);
                }
            } catch (err) {
                console.error(err);
                alert('Erro ao criar briefing');
            }
        }

        async function loadProjectBriefings(projectId) {
            // Função para recarregar a lista de briefings do projeto
            // Implementar conforme necessário
            console.log('Recarregar briefings do projeto', projectId);
        }
    </script>

<!-- MODAL: Gerenciar Documentos (Unificado com Seleção de Projeto) -->
<div id="modalClientCreateDoc" class="fixed inset-0 z-50 hidden overflow-y-auto" aria-labelledby="modal-title" role="dialog" aria-modal="true">
    <div class="flex items-end justify-center min-h-screen pt-4 px-4 pb-20 text-center sm:block sm:p-0">
        <div class="fixed inset-0 bg-gray-500 bg-opacity-75 transition-opacity" aria-hidden="true" onclick="closeClientDocModal()"></div>
        <span class="hidden sm:inline-block sm:align-middle sm:h-screen" aria-hidden="true">&#8203;</span>
        <div class="inline-block align-bottom bg-white rounded-lg text-left overflow-hidden shadow-xl transform transition-all sm:my-8 sm:align-middle sm:max-w-lg w-full">
            <div class="bg-white px-4 pt-5 pb-4 sm:p-6 sm:pb-4">
                <div class="sm:flex sm:items-start">
                    <div class="mt-3 text-center sm:mt-0 sm:ml-4 sm:text-left w-full">
                        <h3 class="text-lg leading-6 font-medium text-gray-900" id="modalClientDocTitle">Novo Documento</h3>
                        <div class="mt-4">
                            <form id="formClientCreateDoc" onsubmit="generateClientDocument(event)">
                                <input type="hidden" id="clientDocType" name="type">
                                <input type="hidden" name="client_id" value="<?= $clientId ?>">

                                <div class="mb-4">
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Projeto *</label>
                                    <select id="clientDocProjectId" name="project_id" required class="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500 p-2 border">
                                        <option value="">Selecione um projeto...</option>
                                    </select>
                                    <p class="text-xs text-gray-500 mt-1">O documento será vinculado a este projeto.</p>
                                </div>

                                <div class="mb-4">
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Modelo (Template) *</label>
                                    <select id="clientDocTemplateId" name="template_id" required class="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500 p-2 border">
                                        <option value="">Carregando modelos...</option>
                                    </select>
                                </div>

                                <div class="mb-4">
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Título do Documento *</label>
                                    <input type="text" name="title" required class="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500 p-2 border" placeholder="Ex: Contrato Site Institucional">
                                </div>
                                
                                <div id="clientDocDynamicFields" class="space-y-3 bg-gray-50 p-3 rounded-md border border-gray-200">
                                    <p class="text-xs text-gray-500 font-medium uppercase mb-2">Dados Variáveis</p>
                                    <div class="grid grid-cols-2 gap-3">
                                        <div>
                                            <label class="text-xs text-gray-600 block">Valor (R$)</label>
                                            <input type="number" step="0.01" name="amount" class="w-full text-sm border-gray-300 rounded p-1">
                                        </div>
                                        <div>
                                            <label class="text-xs text-gray-600 block">Validade/Fim</label>
                                            <input type="date" name="valid_until" class="w-full text-sm border-gray-300 rounded p-1">
                                        </div>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
            <div class="bg-gray-50 px-4 py-3 sm:px-6 sm:flex sm:flex-row-reverse">
                <button type="button" onclick="generateClientDocument()" class="w-full inline-flex justify-center rounded-md border border-transparent shadow-sm px-4 py-2 bg-blue-600 text-base font-medium text-white hover:bg-blue-700 focus:outline-none sm:ml-3 sm:w-auto sm:text-sm">
                    Gerar Documento
                </button>
                <button type="button" onclick="closeClientDocModal()" class="mt-3 w-full inline-flex justify-center rounded-md border border-gray-300 shadow-sm px-4 py-2 bg-white text-base font-medium text-gray-700 hover:bg-gray-50 focus:outline-none sm:mt-0 sm:ml-3 sm:w-auto sm:text-sm">
                    Cancelar
                </button>
            </div>
        </div>
    </div>
</div>

<script>
// --- Logic for Document Selection in Client Page ---

function openClientDocModal(type) {
    const modal = document.getElementById('modalClientCreateDoc');
    modal.classList.remove('hidden');
    document.getElementById('clientDocType').value = type;
    document.getElementById('modalClientDocTitle').innerText = 
        type === 'CONTRACT' ? 'Novo Contrato' : 
        type === 'PROPOSAL' ? 'Nova Proposta' : 'Novo Checklist';
        
    const dynamicFields = document.getElementById('clientDocDynamicFields');
    if (dynamicFields) {
        if (type === 'CHECKLIST') {
            dynamicFields.style.display = 'none';
        } else {
            dynamicFields.style.display = 'block';
        }
    }
    
    // Reset inputs
    document.querySelector('#formClientCreateDoc input[name="title"]').value = '';
    
    // Load Projects
    const selectProject = document.getElementById('clientDocProjectId');
    selectProject.innerHTML = '<option>Carregando projetos...</option>';
    
    // Assuming API Project List exists or reuse caching loaded in this page
    // Using fetchJson helper already defined in ficha_cliente
    fetchJson(`api_projects.php?action=list&client_id=${clientId}`)
        .then(data => {
            if(data.projects && data.projects.length > 0) {
                selectProject.innerHTML = '<option value="">Selecione um projeto...</option>' + 
                    data.projects.map(p => `<option value="${p.id}">${p.name}</option>`).join('');
            } else {
                selectProject.innerHTML = '<option value="">Nenhum projeto encontrado</option>';
            }
        })
        .catch(() => selectProject.innerHTML = '<option>Erro ao carregar</option>');

    // Load Templates
    const selectTemplate = document.getElementById('clientDocTemplateId');
    selectTemplate.innerHTML = '<option>Carregando...</option>';
    
    fetchJson(`api_document_templates.php?action=list&type=${type}`)
        .then(data => {
             selectTemplate.innerHTML = '<option value="">Selecione um modelo...</option>' + 
                data.templates.map(t => `<option value="${t.id}">${t.name}</option>`).join('');
        });
}

function closeClientDocModal() {
    document.getElementById('modalClientCreateDoc').classList.add('hidden');
}

function generateClientDocument(e) {
    if(e) e.preventDefault();
    
    const form = document.getElementById('formClientCreateDoc');
    const formData = new FormData(form);
    const jsonData = Object.fromEntries(formData.entries());

    if(!jsonData.project_id) {
        alert('Selecione um projeto vinculado!');
        return;
    }

    const btn = document.querySelector('#modalClientCreateDoc button[onclick="generateClientDocument()"]');
    const originalText = btn.innerText;
    btn.disabled = true;
    btn.innerText = 'Gerando...';

    fetch('api_client_documents.php?action=create', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify(jsonData)
    })
    .then(r => r.json())
    .then(data => {
        if(data.success) {
            Swal.fire('Sucesso!', 'Documento gerado com sucesso.', 'success');
            closeClientDocModal();
            location.reload(); // Reload to show in the list
        } else {
            Swal.fire('Erro', data.message, 'error');
        }
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerText = originalText;
    });
}
</script>

    <script>
        async function marcarComoPago() {
            if (!confirm('Deseja marcar o cliente como pago e reativar?')) return;
            await fetchJson('api_projects.php?action=mark_paid', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ client_id: clientId })
            });
        }

        async function syncAsaasSubscription() {
            if (!confirm('Deseja sincronizar a assinatura no Asaas com o valor atual dos projetos ativos?')) {
                return;
            }
            await fetchJson('api_projects.php?action=sync_subscription', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ client_id: clientId })
            });
            location.reload();
        }

        function openProjectPage(projectId, tab = 'overview') {
            const url = new URL('project_admin.php', window.location.origin);
            url.searchParams.set('project_id', String(projectId));
            url.searchParams.set('tab', tab);
            window.location.href = url.toString();
        }

        function goToProjectTab(projectId, tab) {
            openProjectPage(projectId, tab);
        }

        let editingProjectId = null;
        async function showEditProjectModal(projectId) {
            editingProjectId = projectId;
            const data = await fetchJson(`api_projects.php?action=get&id=${projectId}`);
            if (!data.success || !data.project) {
                alert('Erro ao carregar projeto');
                return;
            }
            const project = data.project;
            
            const modal = document.createElement('div');
            modal.id = 'modalEditProject';
            modal.className = 'fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4';
            modal.innerHTML = `
                <div class="bg-white rounded-xl shadow-2xl max-w-2xl w-full max-h-[90vh] overflow-y-auto">
                    <div class="sticky top-0 bg-white border-b border-gray-200 px-6 py-4 flex items-center justify-between">
                        <h2 class="text-xl font-bold text-gray-900">Editar Projeto: ${escapeHtml(project.name)}</h2>
                        <button onclick="closeEditProjectModal()" class="text-gray-400 hover:text-gray-600">
                            <i class="fas fa-times text-xl"></i>
                        </button>
                    </div>
                    <div class="p-6 space-y-6">
                        <!-- Informações básicas -->
                        <div class="bg-gray-50 rounded-lg p-4">
                            <h3 class="text-sm font-semibold text-gray-900 mb-2">Informações</h3>
                            <div class="grid grid-cols-2 gap-3 text-sm">
                                <div>
                                    <span class="text-gray-600">Status:</span>
                                    <span class="ml-2 font-medium">${project.status === 'active' ? 'Ativo' : project.status === 'suspended' ? 'Suspenso' : 'Inativo'}</span>
                                </div>
                                <div>
                                    <span class="text-gray-600">Tipo:</span>
                                    <span class="ml-2 font-medium">${(PROJECT_TYPE_MAP[project.project_type] || PROJECT_TYPE_MAP.WEBSITE).label}</span>
                                </div>
                                <div>
                                    <span class="text-gray-600">Domínio:</span>
                                    <span class="ml-2 font-medium">${escapeHtml(project.domain || '-')}</span>
                                </div>
                                <?php if ($whmModuleEnabled): ?>
                                <div>
                                    <span class="text-gray-600">WHM Account:</span>
                                    <span class="ml-2 font-medium">${escapeHtml(project.whm_account_ref || '-')}</span>
                                </div>
                                <?php endif; ?>
                                <div>
                                    <span class="text-gray-600">Plano Atual:</span>
                                    <span class="ml-2 font-medium">${escapeHtml(project.plan_name || 'Sem plano')}</span>
                                </div>
                            </div>
                        </div>

                        <?php if ($whmModuleEnabled): ?>
                        <!-- Ações WHM -->
                        ${project.whm_account_ref ? `
                        <div class="border border-gray-200 rounded-lg p-4">
                            <h3 class="text-sm font-semibold text-gray-900 mb-3 flex items-center">
                                <i class="fas fa-server text-blue-600 mr-2"></i>
                                Gerenciar Hospedagem (WHM)
                            </h3>
                            <div class="flex gap-3">
                                ${project.status === 'suspended' ? `
                                    <button onclick="whmUnsuspendProject(${projectId})" class="flex-1 px-4 py-2 bg-green-600 text-white rounded-lg hover:bg-green-700 transition font-medium">
                                        <i class="fas fa-play mr-2"></i>Reativar Conta
                                    </button>
                                ` : `
                                    <button onclick="whmSuspendProject(${projectId})" class="flex-1 px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-red-700 transition font-medium">
                                        <i class="fas fa-pause mr-2"></i>Suspender Conta
                                    </button>
                                `}
                            </div>
                            <p class="text-xs text-gray-500 mt-2">Suspender/reativar a conta no servidor WHM</p>
                        </div>
                        ` : ''}
                        <?php endif; ?>

                        <!-- Mudar de Plano -->
                        <div class="border border-gray-200 rounded-lg p-4">
                            <h3 class="text-sm font-semibold text-gray-900 mb-3 flex items-center">
                                <i class="fas fa-exchange-alt text-purple-600 mr-2"></i>
                                Mudar de Plano
                            </h3>
                            <div class="space-y-3">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Novo Plano</label>
                                    <select id="editProjectNewPlan" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        <option value="">Carregando planos...</option>
                                    </select>
                                </div>
                                <button onclick="changeProjectPlan(${projectId})" class="w-full px-4 py-2 bg-purple-600 text-white rounded-lg hover:bg-purple-700 transition font-medium">
                                    <i class="fas fa-sync-alt mr-2"></i>Atualizar Plano e Assinatura Asaas
                                </button>
                                <p class="text-xs text-gray-500">Ao mudar o plano, a assinatura no Asaas será atualizada automaticamente</p>
                            </div>
                        </div>

                        <!-- Outras ações -->
                        <div class="border border-gray-200 rounded-lg p-4">
                            <h3 class="text-sm font-semibold text-gray-900 mb-3">Outras Ações</h3>
                            <div class="flex gap-3 flex-wrap">
                                <button onclick="goToProjectTab(${projectId}, 'overview')" class="flex-1 px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition">
                                    <i class="fas fa-external-link-alt mr-2"></i>Abrir Projeto
                                </button>
                            </div>
                        </div>

                        <!-- Cancelar Assinatura -->
                        <div class="border border-red-200 bg-red-50 rounded-lg p-4">
                            <h3 class="text-sm font-semibold text-red-800 mb-2 flex items-center">
                                <i class="fas fa-times-circle text-red-600 mr-2"></i>
                                Zona de Perigo
                            </h3>
                            <p class="text-xs text-red-600 mb-3">
                                O cancelamento irá: cancelar a assinatura no Asaas, suspender ou excluir a conta WHM, e marcar o projeto como inativo.
                            </p>
                            <button onclick="confirmCancelSubscription(${projectId}, '${escapeHtml(project.name).replace(/'/g, "\\'")}')" 
                                    class="w-full px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-red-700 transition font-medium">
                                <i class="fas fa-ban mr-2"></i>Cancelar Assinatura
                            </button>
                        </div>
                    </div>
                </div>
            `;
            document.body.appendChild(modal);
            await fillPlanSelect('editProjectNewPlan', project.plan_id);
            // Opção "Sem Plano" (avulso) — não vem de fillPlanSelect pois não é um plano real,
            // é um jeito de zerar a cobrança recorrente deste projeto.
            const noPlanOption = document.createElement('option');
            noPlanOption.value = 'NONE';
            noPlanOption.textContent = '— Sem Plano (Avulso) —';
            const editProjectSelect = document.getElementById('editProjectNewPlan');
            if (editProjectSelect) {
                editProjectSelect.appendChild(noPlanOption);
                if (project.billing_mode === 'NONE') {
                    noPlanOption.selected = true;
                }
            }
        }

        function closeEditProjectModal() {
            const modal = document.getElementById('modalEditProject');
            if (modal) modal.remove();
            editingProjectId = null;
        }

        async function confirmCancelSubscription(projectId, projectName) {
            // --- Passo 1: Confirmar cancelamento com opção de deletar WHM ---
            const { value: formValues, isConfirmed } = await Swal.fire({
                title: '⚠️ Cancelar Assinatura',
                html: `
                    <p class="text-sm text-gray-600 mb-4">
                        Você está prestes a cancelar a assinatura do projeto:<br>
                        <strong>${projectName}</strong>
                    </p>
                    <div class="text-left bg-yellow-50 border border-yellow-200 rounded-lg p-3 mb-3">
                        <p class="text-xs text-yellow-800 font-semibold mb-2">Ações que serão executadas:</p>
                        <ul class="text-xs text-yellow-700 space-y-1">
                            <li>✅ Cancelar assinatura no <strong>Asaas</strong></li>
                            <li>✅ Suspender/excluir conta <strong>WHM</strong> (se vinculada)</li>
                            <li>✅ Marcar projeto como <strong>inativo</strong></li>
                            <li>✅ Marcar cliente como <strong>cancelado</strong> (se não tiver outros projetos ativos)</li>
                        </ul>
                    </div>
                    <label class="flex items-center gap-2 mt-3 text-sm text-red-700 cursor-pointer">
                        <input type="checkbox" id="swal-delete-whm" class="w-4 h-4 rounded border-red-300">
                        <span>Também <strong>DELETAR</strong> a conta WHM permanentemente (sem recuperação)</span>
                    </label>
                `,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Sim, cancelar assinatura',
                cancelButtonText: 'Não, manter ativo',
                focusCancel: true,
                preConfirm: () => {
                    return {
                        deleteWhm: document.getElementById('swal-delete-whm')?.checked || false
                    };
                }
            });

            if (!isConfirmed) return;

            const deleteWhm = formValues?.deleteWhm || false;

            // --- Passo 2: Confirmação final (irreversível) ---
            const finalConfirm = await Swal.fire({
                title: 'Tem absoluta certeza?',
                text: deleteWhm
                    ? 'A conta WHM será DELETADA permanentemente e a assinatura no Asaas será cancelada. Esta ação NÃO pode ser desfeita!'
                    : 'A assinatura no Asaas será cancelada e a conta WHM será suspensa. Tem certeza?',
                icon: 'error',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#6b7280',
                confirmButtonText: deleteWhm ? '🗑️ Sim, deletar e cancelar' : '✅ Sim, cancelar assinatura',
                cancelButtonText: 'Não, voltar'
            });

            if (!finalConfirm.isConfirmed) return;

            // --- Executar cancelamento ---
            try {
                Swal.fire({
                    title: 'Processando...',
                    html: 'Cancelando assinatura, aguarde...',
                    allowOutsideClick: false,
                    didOpen: () => { Swal.showLoading(); }
                });

                const response = await fetch('api_projects.php?action=cancel_subscription', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        project_id: projectId,
                        delete_whm: deleteWhm
                    })
                });
                const data = await response.json();

                if (data.success) {
                    const logHtml = (data.log || []).map(line => {
                        const isWarning = line.startsWith('AVISO:');
                        return `<li class="text-xs ${isWarning ? 'text-orange-600' : 'text-green-700'}">${line}</li>`;
                    }).join('');

                    await Swal.fire({
                        title: '✅ Assinatura Cancelada',
                        html: `
                            <p class="text-sm text-gray-600 mb-3">${data.message}</p>
                            <div class="text-left bg-gray-50 rounded-lg p-3 max-h-40 overflow-y-auto">
                                <p class="text-xs font-semibold text-gray-700 mb-2">Log de execução:</p>
                                <ul class="space-y-1">${logHtml}</ul>
                            </div>
                        `,
                        icon: 'success',
                        confirmButtonText: 'Ok'
                    });

                    closeEditProjectModal();
                    await loadProjects();
                    // Recarregar a página para atualizar o status do cliente
                    setTimeout(() => location.reload(), 800);
                } else {
                    Swal.fire('Erro', data.message || 'Erro ao cancelar assinatura', 'error');
                }
            } catch (err) {
                Swal.fire('Erro de conexão', err.message || 'Não foi possível processar o cancelamento.', 'error');
            }
        }

        async function whmSuspendProject(projectId) {
            if (!confirm('Deseja suspender a conta WHM deste projeto?\n\nIsso irá desativar o acesso ao cPanel/site.')) {
                return;
            }
            await fetchJson('api_projects.php?action=whm_suspend', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ project_id: projectId })
            });
            closeEditProjectModal();
            await loadProjects();
        }

        async function whmUnsuspendProject(projectId) {
            if (!confirm('Deseja reativar a conta WHM deste projeto?')) {
                return;
            }
            await fetchJson('api_projects.php?action=whm_unsuspend', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ project_id: projectId })
            });
            closeEditProjectModal();
            await loadProjects();
        }

        async function changeProjectPlan(projectId) {
            const newPlanId = document.getElementById('editProjectNewPlan').value;
            if (!newPlanId) {
                alert('Selecione um plano');
                return;
            }
            const isNoPlan = newPlanId === 'NONE';
            const confirmMsg = isNoPlan
                ? 'Deseja marcar este projeto como avulso (sem plano)?\n\nA cobrança recorrente deste projeto será zerada. Se o cliente não tiver outros projetos com plano, a assinatura no Asaas será cancelada.'
                : 'Deseja mudar o plano deste projeto?\n\nA assinatura no Asaas será atualizada automaticamente com o novo valor.';
            if (!confirm(confirmMsg)) {
                return;
            }
            await fetchJson('api_projects.php?action=change_plan', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ project_id: projectId, new_plan_id: newPlanId })
            });
            closeEditProjectModal();
            await loadProjects();
        }


        // Situação de assinatura por PROJETO (Assinatura Ativa/Cancelada, Avulso, Suspenso) —
        // mesma taxonomia de helpers/client_situacao_helper.php, mas aplicada a um projeto
        // individual em vez do total agregado do cliente. Um projeto "Avulso" (sem cobrança
        // recorrente) não impede outro projeto do mesmo cliente de ser "Assinatura Ativa" —
        // o badge do cliente reflete a soma de todos os projetos, este badge reflete só este.
        function computeProjectSituacao(project) {
            // Preferir a situação já calculada no servidor (api_projects.php) — ela
            // continua correta mesmo quando o valor monetário vem oculto da resposta
            // (permissão 'clientes_ocultar_valores' zera monthly_value no JSON, o que
            // faria o cálculo abaixo achar "Avulso" incorretamente).
            if (project.situacao_key) {
                const classMap = {
                    suspended: 'bg-orange-100 text-orange-700',
                    subscription_cancelled: 'bg-gray-100 text-gray-700',
                    subscription_active: 'bg-emerald-100 text-emerald-700',
                    avulso: 'bg-blue-100 text-blue-700'
                };
                return { label: project.situacao_label, className: classMap[project.situacao_key] || classMap.avulso };
            }
            if (project.status === 'suspended') {
                return { label: 'Suspenso', className: 'bg-orange-100 text-orange-700' };
            }
            if (project.status === 'inactive') {
                return { label: 'Assinatura Cancelada', className: 'bg-gray-100 text-gray-700' };
            }
            const value = parseFloat(project.monthly_value) || 0;
            if (value > 0) {
                return { label: 'Assinatura Ativa', className: 'bg-emerald-100 text-emerald-700' };
            }
            return { label: 'Avulso', className: 'bg-blue-100 text-blue-700' };
        }

        let allProjectsData = [];
        let currentProjPage = 1;
        const projPerPage = 10;

        function renderProjects(arg = 1) {
            if (Array.isArray(arg)) {
                allProjectsData = arg;
                currentProjPage = 1;
            } else if (typeof arg === 'number') {
                currentProjPage = arg;
            }

            const tbody = document.getElementById('projectsTableBody');
            const controls = document.getElementById('projectsPaginationControls');
            const info = document.getElementById('projectsPaginationText');
            const nav = document.getElementById('projectsPaginationButtons');
            if (!tbody) return;

            if (!allProjectsData || allProjectsData.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" class="py-6 text-center text-gray-500">Nenhum projeto cadastrado</td></tr>';
                if (controls) controls.classList.add('hidden');
                return;
            }

            const total = allProjectsData.length;
            const totalPages = Math.ceil(total / projPerPage) || 1;
            if (currentProjPage < 1) currentProjPage = 1;
            if (currentProjPage > totalPages) currentProjPage = totalPages;

            const start = (currentProjPage - 1) * projPerPage;
            const end = Math.min(start + projPerPage, total);
            const pageItems = allProjectsData.slice(start, end);

            tbody.innerHTML = pageItems.map((project) => {
                const statusMap = {
                    active: { label: 'Ativo', className: 'bg-green-100 text-green-700' },
                    inactive: { label: 'Inativo', className: 'bg-gray-100 text-gray-700' },
                    suspended: { label: 'Suspenso', className: 'bg-red-100 text-red-700' }
                };
                const statusInfo = statusMap[project.status] || statusMap.inactive;
                const typeInfo = PROJECT_TYPE_MAP[project.project_type] || PROJECT_TYPE_MAP.WEBSITE;
                const typeBadge = `<span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-medium ${typeInfo.cls}"><i class="fas ${typeInfo.icon}"></i>${typeInfo.label}</span>`;
                const safeName = escapeHtml(project.name);
                const safeProjectName = (project.name || '').replace(/'/g, "\\'");
                const overviewUrl = `project_admin.php?project_id=${project.id}&tab=overview`;

                let billingLabel = project.plan_name ? escapeHtml(project.plan_name) : 'Plano';
                let billingValue = project.monthly_value;
                if (project.billing_mode === 'MANUAL') {
                    billingLabel = 'Cobrança Manual';
                    billingValue = project.manual_amount;
                } else if (project.billing_mode === 'NONE') {
                    billingLabel = 'Sem cobrança';
                    billingValue = 0;
                } else if (project.billing_mode === 'PIX') {
                    billingLabel = '<span class="text-orange-600 font-bold">PIX / Manual</span>';
                    billingValue = 0;
                }

                const projectSituacao = computeProjectSituacao(project);

                const devVal = parseFloat(project.development_value) || 0;
                const devValDisplay = devVal > 0 
                    ? `<span class="text-sm font-semibold text-gray-900">${formatCurrency(devVal)}</span>`
                    : `<span class="text-xs text-gray-400">—</span>`;

                const recVal = parseFloat(billingValue) || 0;
                const recValDisplay = recVal > 0 
                    ? `<span class="text-sm font-medium text-emerald-700">${formatCurrency(recVal)}<span class="text-[10px] text-gray-500 font-normal">/mês</span></span>`
                    : `<span class="text-xs text-gray-400">Sem recorrência</span>`;

                const billingBtn = isAdmin ? `
                    <button onclick="showModalBilling(${project.id}, '${safeProjectName}')" class="text-green-600 hover:text-green-700 mr-2" title="Financeiro e Parcelas">
                         <i class="fas fa-file-invoice-dollar"></i>
                    </button>` : '';

                const editAction = isAdmin ? `
                    ${billingBtn}
                    <button onclick="showEditProjectModal(${project.id})" class="text-blue-600 hover:text-blue-700 mr-2" title="Editar">
                         <i class="fas fa-pen"></i>
                    </button>` : '';

                const deleteAction = isAdmin ? `
                    <button onclick="deleteProject(${project.id}, '${safeProjectName}')" class="text-red-600 hover:text-red-700" title="Excluir">
                        <i class="fas fa-trash"></i>
                    </button>` : '';

                return `
                    <tr class="hover:bg-gray-50 transition">
                        <td class="py-4 px-4">
                            <div class="flex flex-col gap-1">
                                <div class="flex items-center gap-2">
                                    <a href="${overviewUrl}" class="text-sm font-medium text-gray-900 hover:text-blue-600 transition">
                                        ${safeName}
                                    </a>
                                    ${typeBadge}
                                    ${parseInt(project.requires_nfe) === 1 ? '<span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold bg-emerald-100 text-emerald-800 border border-emerald-300" title="NFS-e Automática Ativa para este projeto"><i class="fas fa-file-invoice mr-1 text-emerald-600"></i>NFS-e</span>' : ''}
                                </div>
                                <span class="text-xs text-gray-500">${escapeHtml(project.domain || '')}</span>
                            </div>
                        </td>
                        <td class="py-4 px-4 whitespace-nowrap">
                            <div class="flex flex-col gap-1">
                                <span class="text-sm text-gray-700">${billingLabel}</span>
                                <span class="inline-flex w-fit px-1.5 py-0.5 rounded text-[10px] font-semibold ${projectSituacao.className}">
                                    ${projectSituacao.label}
                                </span>
                            </div>
                        </td>
                        <td class="py-4 px-4 whitespace-nowrap">
                            ${devValDisplay}
                        </td>
                        <td class="py-4 px-4 whitespace-nowrap">
                            ${recValDisplay}
                        </td>
                        <td class="py-4 px-4 whitespace-nowrap">
                            <span class="px-2 py-1 text-xs font-semibold rounded-full ${statusInfo.className}">
                                ${statusInfo.label}
                            </span>
                        </td>
                        <td class="py-4 px-4 whitespace-nowrap text-right text-sm font-medium">
                            <div class="flex items-center justify-end space-x-2">
                                ${editAction}
                                ${deleteAction}
                            </div>
                        </td>
                    </tr>
                `;
            }).join('');

            if (controls) {
                if (total > projPerPage) {
                    controls.classList.remove('hidden');
                } else {
                    controls.classList.add('hidden');
                }
            }

            if (info) {
                info.innerText = `Mostrando ${start + 1} a ${end} de ${total} projetos`;
            }

            if (nav) {
                let navHtml = '';
                navHtml += `<button onclick="renderProjects(${currentProjPage - 1})" ${currentProjPage === 1 ? 'disabled class="px-2.5 py-1 text-xs rounded-lg border border-gray-200 text-gray-300 cursor-not-allowed"' : 'class="px-2.5 py-1 text-xs rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 transition"'}>Anterior</button>`;

                for (let p = 1; p <= totalPages; p++) {
                    if (p === 1 || p === totalPages || (p >= currentProjPage - 1 && p <= currentProjPage + 1)) {
                        if (p === currentProjPage) {
                            navHtml += `<button class="px-3 py-1 text-xs rounded-lg bg-blue-600 text-white font-semibold shadow-sm">${p}</button>`;
                        } else {
                            navHtml += `<button onclick="renderProjects(${p})" class="px-3 py-1 text-xs rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 transition">${p}</button>`;
                        }
                    } else if (p === currentProjPage - 2 || p === currentProjPage + 2) {
                        navHtml += `<span class="px-1 text-xs text-gray-400">...</span>`;
                    }
                }

                navHtml += `<button onclick="renderProjects(${currentProjPage + 1})" ${currentProjPage === totalPages ? 'disabled class="px-2.5 py-1 text-xs rounded-lg border border-gray-200 text-gray-300 cursor-not-allowed"' : 'class="px-2.5 py-1 text-xs rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 transition"'}>Próximo</button>`;
                nav.innerHTML = navHtml;
            }
        }
        window.renderProjects = renderProjects;

        async function loadProjects() {
            console.log('Starting loadProjects...');
            const tbody = document.getElementById('projectsTableBody');
            if (!tbody) {
                console.error('Critical: projectsTableBody not found!');
                return;
            }

            try {
                tbody.innerHTML = '<tr><td colspan="6" class="py-6 text-center text-gray-500"><i class="fas fa-spinner fa-spin mr-2"></i>Buscando projetos...</td></tr>';
                
                const url = `api_projects.php?action=list&client_id=${clientId}`;
                console.log('Fetching URL:', url);

                const response = await fetch(url);
                const text = await response.text();

                let data;
                try {
                    data = JSON.parse(text);
                } catch (e) {
                     console.error('JSON Parse Error. Response was:', text);
                     tbody.innerHTML = '<tr><td colspan="6" class="py-6 text-center text-red-600">Erro: Resposta inválida do servidor. Verifique o console.</td></tr>';
                     return;
                }

                if (!data.success) {
                    console.error('API returned error:', data.message);
                    tbody.innerHTML = `<tr><td colspan="6" class="py-6 text-center text-red-600">Erro API: ${data.message}</td></tr>`;
                    return;
                }

                console.log('Projects found:', data.projects ? data.projects.length : 0);

                if (data.projects && data.projects.length > 0) {
                    renderProjects(data.projects);
                } else {
                    allProjectsData = [];
                    tbody.innerHTML = '<tr><td colspan="6" class="py-6 text-center text-gray-500">Nenhum projeto encontrado para este cliente.</td></tr>';
                    const controls = document.getElementById('projectsPaginationControls');
                    if (controls) controls.classList.add('hidden');
                }

                const devLabel = document.getElementById('totalDevValueLabel');
                const recLabel = document.getElementById('totalRecurrentValueLabel');
                const sideRecLabel = document.getElementById('sidebarRecurrentValueLabel');

                const fmt = (v) => typeof formatCurrency === 'function' ? formatCurrency(v) : `R$ ${parseFloat(v || 0).toFixed(2)}`;

                const projectsList = data.projects || [];
                const calcDevSum = projectsList.reduce((acc, p) => acc + (parseFloat(p.development_value) || 0), 0);
                const calcRecSum = projectsList
                    .filter(p => (p.status || 'active') === 'active')
                    .reduce((acc, p) => {
                        const mVal = parseFloat(p.monthly_value) || parseFloat(p.manual_amount) || parseFloat(p.plan_price) || 0;
                        return acc + (p.billing_mode === 'NONE' || p.billing_mode === 'PIX' ? 0 : mVal);
                    }, 0);

                const finalDevVal = (data.total_development_value !== null && data.total_development_value !== undefined && parseFloat(data.total_development_value) > 0)
                    ? parseFloat(data.total_development_value)
                    : calcDevSum;

                const finalRecVal = (data.total_value !== null && data.total_value !== undefined && parseFloat(data.total_value) > 0)
                    ? parseFloat(data.total_value)
                    : calcRecSum;

                if (devLabel) {
                    devLabel.textContent = (data.total_development_value !== null || !hideClientValues)
                        ? fmt(finalDevVal)
                        : '—';
                }
                if (recLabel) {
                    recLabel.textContent = (data.total_value !== null || !hideClientValues)
                        ? `${fmt(finalRecVal)}/mês`
                        : '—';
                }
                if (sideRecLabel && !hideClientValues) {
                    sideRecLabel.textContent = `${fmt(finalRecVal)}/mês`;
                }

            } catch (err) {
                console.error('loadProjects Exception:', err);
                tbody.innerHTML = `<tr><td colspan="6" class="py-6 text-center text-red-600">Erro de conexão: ${err.message}</td></tr>`;
            }
        }

        function toggleNewProjBriefingDispatch() {
            const chk = document.getElementById('newProjEnableConversationalBriefing');
            const box = document.getElementById('newProjBriefingDispatchBox');
            if (!chk || !box) return;
            box.classList.toggle('hidden', !chk.checked);
        }

        function showModalNovoProjeto() {
            const modal = document.getElementById('modalNovoProjeto');
            modal.classList.remove('hidden');
            document.getElementById('formNovoProjeto').reset();
            fillPlanSelect('projectPlanId');
            document.getElementById('projectBillingMode').value = 'PLAN';
            document.getElementById('projectBillingCycle').value = 'MONTHLY';
            document.getElementById('projectGraceDays').value = defaultGraceDays;
            document.getElementById('projectBillingActive').checked = true;
            toggleCreateBillingFields();
            toggleWebFieldsByType();
            toggleNewProjBriefingDispatch();
            loadWhmPackages();
            loadWhmAccounts();
            modal.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        function fecharModalNovoProjeto() {
            const modal = document.getElementById('modalNovoProjeto');
            modal.classList.add('hidden');
        }

        // Tipos de projeto
        const PROJECT_TYPE_MAP = {
            WEBSITE: { label: 'Site / Sistema', icon: 'fa-globe', cls: 'bg-blue-100 text-blue-700' },
            LANDING_PAGE: { label: 'Landing Page', icon: 'fa-bullseye', cls: 'bg-indigo-100 text-indigo-700' },
            ECOMMERCE: { label: 'E-commerce', icon: 'fa-shopping-cart', cls: 'bg-emerald-100 text-emerald-700' },
            SOCIAL_MEDIA: { label: 'Social Media', icon: 'fa-share-alt', cls: 'bg-purple-100 text-purple-700' },
            ADS_TRAFEGO: { label: 'Tráfego Pago', icon: 'fa-chart-line', cls: 'bg-orange-100 text-orange-700' },
            REVISTA: { label: 'Revista', icon: 'fa-book-open', cls: 'bg-pink-100 text-pink-700' },
            GRAFICO: { label: 'Projeto Gráfico', icon: 'fa-palette', cls: 'bg-amber-100 text-amber-700' },
            OUTRO: { label: 'Outro', icon: 'fa-tag', cls: 'bg-gray-100 text-gray-700' }
        };

        function toggleWebFieldsByType() {
            const select = document.getElementById('projectTypeSelect');
            const isWeb = !select || ['WEBSITE', 'LANDING_PAGE', 'ECOMMERCE'].includes(select.value);
            document.querySelectorAll('#formNovoProjeto .web-only-field').forEach(function(el) {
                el.classList.toggle('hidden', !isWeb);
            });
        }

                function toggleCreateBillingFields() {
            const mode = document.getElementById('projectBillingMode').value;
            const planWrapper = document.getElementById('projectPlanWrapper');
            const manualWrapper = document.getElementById('projectManualWrapper');
            const cycleWrapper = document.getElementById('projectCycleWrapper');
            const nextWrapper = document.getElementById('projectNextDateWrapper');
            const asaasWrapper = document.getElementById('projectAsaasFieldsWrapper');
            const pixWrapper = document.getElementById('projectPixFieldsWrapper');
            
            const planSelect = document.getElementById('projectPlanId');
            const manualInput = document.getElementById('projectManualAmount');

            // Reset all
            if(planSelect) planSelect.required = false;
            if(manualInput) manualInput.required = false;

            [planWrapper, manualWrapper, cycleWrapper, nextWrapper, asaasWrapper, pixWrapper].forEach(el => {
                if(el) el.classList.add('hidden');
            });

            if (mode === 'PLAN') {
                if(planWrapper) planWrapper.classList.remove('hidden');
                if(nextWrapper) nextWrapper.classList.remove('hidden');
                if(asaasWrapper) asaasWrapper.classList.remove('hidden');
                if(planSelect) planSelect.required = true;
            } else if (mode === 'MANUAL') {
                if(manualWrapper) manualWrapper.classList.remove('hidden');
                if(cycleWrapper) cycleWrapper.classList.remove('hidden');
                if(nextWrapper) nextWrapper.classList.remove('hidden');
                if(asaasWrapper) asaasWrapper.classList.remove('hidden');
                if(manualInput) manualInput.required = true;
            } else if (mode === 'PIX') {
                if(pixWrapper) pixWrapper.classList.remove('hidden');
            } else {
                // sem cobranca
            }
        }


                function loadWhmAccounts() {
            const list = document.getElementById('whmAccountsList');
            if (!list) {
                return;
            }
            list.innerHTML = '';
            fetch('api_hosting.php?action=list')
                .then((res) => res.json())
                .then((data) => {
                    if (!data || !data.success) {
                        throw new Error(data && data.message ? data.message : 'Falha ao carregar contas');
                    }
                    const accounts = data.accounts || [];
                    accounts.forEach((acc) => {
                        if (!acc.username) return;
                        const opt = document.createElement('option');
                        opt.value = acc.username;
                        opt.label = acc.domain ? `${acc.domain}` : '';
                        list.appendChild(opt);
                    });
                })
                .catch((err) => {
                    console.error(err);
                });
        }

function loadWhmPackages() {
            const select = document.getElementById('projectWhmPlan');
            if (!select) {
                return;
            }
            const serverId = document.getElementById('projectWhmServer') ? document.getElementById('projectWhmServer').value : '';
            select.innerHTML = '<option value="">Carregando planos do WHM...</option>';
            const url = serverId ? `api_hosting.php?action=packages&server_id=${serverId}` : 'api_hosting.php?action=packages';
            fetch(url)
                .then((res) => res.json())
                .then((data) => {
                    if (!data || !data.success) {
                        throw new Error(data && data.message ? data.message : 'Falha ao carregar planos');
                    }
                    const packages = data.packages || [];
                    if (packages.length === 0) {
                        select.innerHTML = '<option value="">Nenhum plano encontrado</option>';
                        return;
                    }
                    select.innerHTML = '<option value="">Selecione um plano</option>';
                    packages.forEach((pkg) => {
                        const name = pkg.name || '';
                        if (!name) return;
                        const option = document.createElement('option');
                        option.value = name;
                        option.textContent = name;
                        select.appendChild(option);
                    });
                })
                .catch((err) => {
                    console.error(err);
                    select.innerHTML = '<option value="">Erro ao carregar planos</option>';
                });
        }


        function showModalAlterarPlano(projectId, planId, projectName) {
            const modal = document.getElementById('modalAlterarPlano');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            document.getElementById('alterProjectId').value = projectId;
            document.getElementById('alterProjectName').textContent = projectName ? `Projeto: ${projectName}` : '';
            fillPlanSelect('alterPlanId', planId);
        }

        function fecharModalAlterarPlano() {
            const modal = document.getElementById('modalAlterarPlano');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }

        let creatingProject = false;

        async function saveProjeto(event) {
            event.preventDefault();
            if (creatingProject) {
                return;
            }
            creatingProject = true;
            const submitBtn = event.target && event.target.querySelector ? event.target.querySelector('button[type="submit"]') : null;
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.classList.add('opacity-70', 'cursor-not-allowed');
            }
            const formData = new FormData(event.target);

            const billingMode = document.getElementById('projectBillingMode').value;
            const planIdValue = formData.get('plan_id');
            const manualAmountValue = document.getElementById('projectManualAmount').value;
            const billingCycleValue = document.getElementById('projectBillingCycle').value;
            const nextBillingValue = document.getElementById('projectNextBillingDate').value;
            const graceDaysValue = document.getElementById('projectGraceDays').value;
            const billingActive = document.getElementById('projectBillingActive').checked ? 1 : 0;

            const membersSelect = document.getElementById('projectMembers');
            const members = membersSelect
                ? Array.from(membersSelect.selectedOptions)
                    .map((opt) => Number(opt.value))
                    .filter((id) => Number.isFinite(id) && id > 0)
                : null;

            const payload = {
                client_id: clientId,
                name: formData.get('name'),
                project_type: formData.get('project_type') || 'WEBSITE',
                description: formData.get('description'),
                domain: formData.get('domain'),
                start_date: formData.get('start_date') || null,
                due_date: formData.get('due_date') || null,
                lifecycle_status: formData.get('lifecycle_status') || 'IN_PROGRESS',
                main_url: formData.get('main_url') || null,
                repository_url: formData.get('repository_url') || null,
                maintenance_plan_type: formData.get('maintenance_plan_type') || 'NONE',
                sla_priority: formData.get('sla_priority') || 'P3',
                whm_account_ref: formData.get('whm_account_ref') || null,
                whm_server_id: formData.get('whm_server_id') || null,
                whm_plan: formData.get('whm_plan') || null,
                development_value: formData.get('development_value') ? parseFloat(formData.get('development_value')) : null,
                members: members,
                billing_mode: billingMode,
                plan_id: planIdValue || null,
                manual_amount: manualAmountValue ? Number(manualAmountValue) : null,
                billing_cycle: billingCycleValue || null,
                next_billing_date: nextBillingValue || null,
                grace_period_days: Number(graceDaysValue || 0),
                billing_active: billingActive,
                onboarding_enabled: Boolean(document.getElementById('newProjEnableConversationalBriefing')?.checked),
                onboarding_agent_instructions: document.getElementById('newProjAgentInstructions')?.value?.trim() || '',
                onboarding_send_whatsapp: Boolean(document.getElementById('newProjSendWa')?.checked),
                onboarding_send_email: Boolean(document.getElementById('newProjSendEmail')?.checked),
            };

            try {
                const createRes = await fetchJson('api_projects.php?action=create', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });

                fecharModalNovoProjeto();
                await loadProjects();
                if (createRes && createRes.onboarding && createRes.onboarding.success) {
                    const sentChannels = [];
                    if (createRes.onboarding.whatsapp_sent) sentChannels.push('WhatsApp');
                    if (createRes.onboarding.email_sent) sentChannels.push('E-mail');
                    if (typeof showToast === 'function') {
                        showToast(sentChannels.length
                            ? `Projeto e Briefing criados! Link enviado via ${sentChannels.join(' e ')}.`
                            : 'Projeto e Briefing criados com sucesso!', 'success');
                    }
                }
            } finally {
                creatingProject = false;
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.classList.remove('opacity-70', 'cursor-not-allowed');
                }
            }
        }

        async function updateProjectPlan(event) {
            event.preventDefault();
            const projectId = document.getElementById('alterProjectId').value;
            const newPlanId = document.getElementById('alterPlanId').value;

            await fetchJson('api_projects.php?action=change_plan', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    project_id: projectId,
                    new_plan_id: newPlanId
                })
            });

            fecharModalAlterarPlano();
            await loadProjects();
        }

        async function toggleProjectStatus(projectId, currentStatus) {
            const action = currentStatus === 'active' ? 'deactivate' : 'activate';
            await fetchJson(`api_projects.php?action=${action}`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: projectId })
            });
            await loadProjects();
        }

        async function deleteProject(projectId, projectName) {
            if (!confirm(`Deseja excluir o projeto ${projectName}?`)) {
                return;
            }
            try {
                await fetchJson('api_projects.php?action=delete', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: projectId })
                });
                await loadProjects();
            } catch (err) {
                alert('Erro ao excluir projeto: ' + (err.message || 'Falha inesperada'));
            }
        }

        document.addEventListener('DOMContentLoaded', () => {
            loadProjects().catch((err) => console.error(err));
            const memberSearch = document.getElementById('projectMembersSearch');
            const memberSelect = document.getElementById('projectMembers');
            if (memberSearch && memberSelect) {
                memberSearch.addEventListener('input', () => {
                    const term = memberSearch.value.trim().toLowerCase();
                    Array.from(memberSelect.options).forEach((opt) => {
                        const text = (opt.textContent || '').toLowerCase();
                        opt.hidden = term ? !text.includes(term) : false;
                    });
                });
            }
        });

        // Toggle formulário de edição
        function toggleEditForm() {
            const view = document.getElementById('clientView');
            const form = document.getElementById('editForm');
            
            if (form.classList.contains('hidden')) {
                view.classList.add('hidden');
                form.classList.remove('hidden');
            } else {
                view.classList.remove('hidden');
                form.classList.add('hidden');
            }
        }

        function togglePlanForm() {
            const form = document.getElementById('planForm');
            form.classList.toggle('hidden');
        }

        // Resetar senha do cliente pelo cabeçalho
        function resetPassword() {
            const primaryUserId = <?= json_encode(!empty($clientUsers[0]['id']) ? (int)$clientUsers[0]['id'] : (!empty($client['user_id']) ? (int)$client['user_id'] : null)) ?>;
            const clientName = <?= json_encode($client['name'] ?? 'Cliente', JSON_UNESCAPED_UNICODE) ?>;
            const clientEmail = <?= json_encode($client['email'] ?? '', JSON_UNESCAPED_UNICODE) ?>;
            if (primaryUserId) {
                abrirModalResetSenha(primaryUserId, clientName, clientEmail);
            } else {
                alert('Nenhum usuário encontrado para este cliente. Adicione um contato primeiro.');
            }
        }

        function showModalNovoSubUsuario() {
            const modal = document.getElementById('modalNovoSubUsuario');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            if (window.$ && $.fn && $.fn.mask) {
            $('#sub_user_phone').mask('(00) 0000-0000');
            $('#sub_user_mobile').mask('(00) 00000-0000');
            }
        }
        function fecharModalNovoSubUsuario() {
            const modal = document.getElementById('modalNovoSubUsuario');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.getElementById('formNovoSubUsuario').reset();
        }

        function showModalFotoContato(userId, userName) {
            const modal = document.getElementById('modalFotoContato');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            document.getElementById('fotoContatoId').value = userId;
            document.getElementById('fotoContatoNome').textContent = userName ? `Contato: ${userName}` : '';
            document.getElementById('formFotoContato').reset();
        }

        function fecharModalFotoContato() {
            const modal = document.getElementById('modalFotoContato');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.getElementById('formFotoContato').reset();
        }

        function criarSubUsuario(event) {
            event.preventDefault();

            const formData = new FormData(event.target);
            formData.append('client_id', clientId);

            fetch('api_client_users.php?action=create', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert(`Usuario criado com sucesso!\n\nSenha de acesso: ${data.default_password}\n\nAnote esta senha.`);
                    location.reload();
                } else {
                    alert('Erro: ' + data.message);
                }
            })
            .catch(error => {
                alert('Erro ao criar usuario: ' + error);
            });
        }

        function atualizarFotoContato(event) {
            event.preventDefault();
            const formData = new FormData(event.target);

            fetch('api_client_users.php?action=update_avatar', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Foto atualizada com sucesso!');
                    location.reload();
                } else {
                    alert('Erro: ' + data.message);
                }
            })
            .catch(error => {
                alert('Erro ao atualizar foto: ' + error);
            });
        }

        function abrirModalResetSenha(userId, userName, userEmail) {
            document.getElementById('resetModalUserId').value = userId;
            document.getElementById('resetModalUserName').textContent = userName + (userEmail ? ` (${userEmail})` : '');
            
            const passwordInput = document.getElementById('forcePasswordInput');
            passwordInput.value = '';
            passwordInput.type = 'password';
            document.getElementById('forceMustChange').checked = true;

            const docContainer = document.getElementById('resetClientDocInfo');
            const btnResetDoc = document.getElementById('btnResetToDoc');
            
            const rawDoc = <?= json_encode($client['cpf_cnpj'] ?? '', JSON_UNESCAPED_UNICODE) ?>;
            const docDigits = String(rawDoc || '').replace(/\D/g, '');

            if (docDigits.length > 0) {
                let formattedDoc = rawDoc;
                if (docDigits.length === 11) {
                    formattedDoc = docDigits.replace(/(\d{3})(\d{3})(\d{3})(\d{2})/, '$1.$2.$3-$4');
                } else if (docDigits.length === 14) {
                    formattedDoc = docDigits.replace(/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/, '$1.$2.$3/$4-$5');
                }
                docContainer.innerHTML = `
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <span class="text-gray-500 text-xs block">Documento cadastrado:</span>
                            <span class="font-bold text-gray-900">${escapeHtml(formattedDoc)}</span>
                        </div>
                        <div class="text-right">
                            <span class="text-gray-500 text-xs block">Nova senha será:</span>
                            <span class="font-mono font-bold text-orange-600 bg-orange-100/70 px-2 py-0.5 rounded text-xs select-all inline-block">${escapeHtml(docDigits)}</span>
                        </div>
                    </div>
                `;
                btnResetDoc.disabled = false;
                btnResetDoc.classList.remove('opacity-50', 'cursor-not-allowed');
            } else {
                docContainer.innerHTML = `
                    <div class="text-amber-800 bg-amber-50 p-2.5 rounded-lg border border-amber-200">
                        <i class="fas fa-exclamation-triangle mr-1 text-amber-600"></i>
                        <strong>Atenção:</strong> Este cliente não possui CPF ou CNPJ cadastrado. Cadastre o documento do cliente ou use a opção abaixo para <strong>forçar uma senha manual</strong>.
                    </div>
                `;
                btnResetDoc.disabled = true;
                btnResetDoc.classList.add('opacity-50', 'cursor-not-allowed');
            }

            const modal = document.getElementById('modalResetSenhaUsuario');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
        }

        function fecharModalResetSenha() {
            const modal = document.getElementById('modalResetSenhaUsuario');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }

        function resetarSenhaUsuario(userId, userName) {
            abrirModalResetSenha(userId, userName, '');
        }

        function executarResetSenhaDocumento() {
            const userId = document.getElementById('resetModalUserId').value;
            if (!userId) return;

            const btn = document.getElementById('btnResetToDoc');
            const originalHtml = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Resetando...';

            fetch(`api_client_users.php?action=reset_password&id=${userId}`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ reset_to_document: true })
            })
            .then(res => res.json())
            .then(data => {
                btn.disabled = false;
                btn.innerHTML = originalHtml;
                if (data.success) {
                    alert(`✅ Senha resetada com sucesso para o CPF/CNPJ do cliente!\n\nNova senha: ${data.new_password}\n\nO cliente já pode acessar o portal com este documento.`);
                    fecharModalResetSenha();
                } else {
                    alert('Erro ao resetar senha: ' + data.message);
                }
            })
            .catch(err => {
                btn.disabled = false;
                btn.innerHTML = originalHtml;
                alert('Erro ao resetar senha: ' + err);
            });
        }

        function executarForcarSenhaManual() {
            const userId = document.getElementById('resetModalUserId').value;
            const passwordInput = document.getElementById('forcePasswordInput');
            const password = passwordInput.value.trim();
            const mustChange = document.getElementById('forceMustChange').checked ? 1 : 0;

            if (!password) {
                alert('Por favor, digite a nova senha desejada.');
                passwordInput.focus();
                return;
            }

            if (password.length < 4) {
                alert('A senha deve conter no mínimo 4 caracteres.');
                passwordInput.focus();
                return;
            }

            const btn = document.getElementById('btnForcePassword');
            const originalHtml = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Salvando senha...';

            fetch(`api_client_users.php?action=reset_password&id=${userId}`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    password: password,
                    must_change_password: mustChange
                })
            })
            .then(res => res.json())
            .then(data => {
                btn.disabled = false;
                btn.innerHTML = originalHtml;
                if (data.success) {
                    alert(`✅ Senha definida com sucesso pelo Administrador!\n\nNova senha: ${password}\n\nAnote ou envie esta senha para o cliente.`);
                    fecharModalResetSenha();
                } else {
                    alert('Erro ao definir senha: ' + data.message);
                }
            })
            .catch(err => {
                btn.disabled = false;
                btn.innerHTML = originalHtml;
                alert('Erro ao definir senha: ' + err);
            });
        }

        function togglePasswordVisibility(inputId, btn) {
            const input = document.getElementById(inputId);
            if (!input) return;
            const icon = btn.querySelector('i');
            if (input.type === 'password') {
                input.type = 'text';
                if (icon) {
                    icon.classList.remove('fa-eye');
                    icon.classList.add('fa-eye-slash');
                }
            } else {
                input.type = 'password';
                if (icon) {
                    icon.classList.remove('fa-eye-slash');
                    icon.classList.add('fa-eye');
                }
            }
        }

        function gerarSenhaAleatoria() {
            const chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#$';
            let pass = '';
            for (let i = 0; i < 10; i++) {
                pass += chars.charAt(Math.floor(Math.random() * chars.length));
            }
            const input = document.getElementById('forcePasswordInput');
            input.type = 'text';
            input.value = pass;
        }

        function toggleUsuarioStatus(userId, newStatus) {
            fetch(`api_client_users.php?action=toggle_status&id=${userId}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({ is_active: newStatus })
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Status atualizado com sucesso!');
                    location.reload();
                } else {
                    alert('Erro: ' + data.message);
                }
            })
            .catch(error => {
                alert('Erro ao atualizar status: ' + error);
            });
        }

        // Fechar dropdown ao clicar fora
        document.addEventListener('click', function(e) {
            const wrapper = document.getElementById('statusDropdownWrapper');
            const dropdown = document.getElementById('statusDropdown');
            if (wrapper && dropdown && !wrapper.contains(e.target)) {
                dropdown.classList.add('hidden');
            }
        });

        async function alterarStatusCliente(novoStatus) {
            // Fechar dropdown
            document.getElementById('statusDropdown')?.classList.add('hidden');

            const labels = {
                'active': 'Ativo',
                'inactive': 'Inativo',
                'suspended': 'Suspenso',
                'overdue': 'Inadimplente'
            };

            const confirm = await Swal.fire({
                title: 'Alterar Status?',
                html: `O status do cliente será alterado para <strong>${labels[novoStatus] || novoStatus}</strong>.`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Sim, alterar',
                cancelButtonText: 'Cancelar'
            });

            if (!confirm.isConfirmed) return;

            try {
                const res = await fetch('api_clients.php?action=update_status', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ client_id: clientId, status: novoStatus })
                });
                const data = await res.json();
                if (data.success) {
                    // O badge mostra a "situação" (Assinatura Ativa/Cancelada, Avulso, Suspenso,
                    // Inadimplente), que depende do status bruto + valor de assinatura do cliente —
                    // recarrega a página para recalcular certo em vez de tentar adivinhar no JS.
                    await Swal.fire('Atualizado!', `Status alterado para ${labels[novoStatus]}.`, 'success');
                    location.reload();
                } else {
                    Swal.fire('Erro', data.message || 'Falha ao alterar status.', 'error');
                }
            } catch (e) {
                Swal.fire('Erro', 'Erro de conexão ao alterar status.', 'error');
            }
        }

        function editarContato(userId) {
            // Buscar dados do contato via API
            fetch(`api_client_users.php?action=get&id=${userId}`)
                .then(response => response.json())
                .then(data => {
                    if (!data.success) {
                        alert('Erro ao carregar contato: ' + data.message);
                        return;
                    }
                    
                    const user = data.user;
                    
                    // Preencher modal com dados do contato
                    document.getElementById('editContactId').value = user.id;
                    document.getElementById('editContactName').value = user.name || '';
                    document.getElementById('editContactEmail').value = user.email || '';
                    document.getElementById('editContactPhone').value = user.phone || '';
                    document.getElementById('editContactMobile').value = user.mobile_phone || '';
                    document.getElementById('editContactRole').value = user.role || '';
                    const editPass = document.getElementById('editContactPassword');
                    if (editPass) {
                        editPass.value = '';
                        editPass.type = 'password';
                    }
                    
                    // Mostrar modal
                    document.getElementById('modalEditarContato').classList.remove('hidden');
                    document.getElementById('modalEditarContato').classList.add('flex');
                })
                .catch(error => {
                    alert('Erro ao carregar contato: ' + error);
                });
        }

        function fecharModalEditarContato() {
            document.getElementById('modalEditarContato').classList.add('hidden');
            document.getElementById('modalEditarContato').classList.remove('flex');
        }

        function salvarEdicaoContato(event) {
            event.preventDefault();
            
            const userId = document.getElementById('editContactId').value;
            const newPassword = document.getElementById('editContactPassword')?.value?.trim() || '';
            const data = {
                id: userId,
                name: document.getElementById('editContactName').value,
                email: document.getElementById('editContactEmail').value,
                phone: document.getElementById('editContactPhone').value,
                mobile_phone: document.getElementById('editContactMobile').value,
                role: document.getElementById('editContactRole').value
            };

            if (newPassword) {
                if (newPassword.length < 4) {
                    alert('A nova senha deve conter no mínimo 4 caracteres.');
                    document.getElementById('editContactPassword').focus();
                    return;
                }
                data.password = newPassword;
            }
            
            fetch('api_client_users.php?action=update', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(data)
            })
            .then(response => response.json())
            .then(result => {
                if (!result.success) {
                    alert('Erro ao salvar: ' + result.message);
                    return;
                }
                
                alert('Contato atualizado com sucesso!');
                fecharModalEditarContato();
                location.reload();
            })
            .catch(error => {
                alert('Erro ao salvar contato: ' + error);
            });
        }

        function excluirUsuario(userId, userName) {
            if (!confirm(`Tem certeza que deseja excluir o usuario:\n\n${userName}\n\nEsta acao nao pode ser desfeita!`)) {
                return;
            }

            fetch(`api_client_users.php?action=delete&id=${userId}`, {
                method: 'DELETE'
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Usuario excluido com sucesso!');
                    location.reload();
                } else {
                    alert('Erro: ' + data.message);
                }
            })
            .catch(error => {
                alert('Erro ao excluir usuario: ' + error);
            });
        }

        // Máscaras e validações
        $(document).ready(function() {
            // Máscara de CPF/CNPJ dinâmica (formatação manual — o plugin jQuery Mask
            // trava o campo no tamanho da máscara de CPF e impede digitar o CNPJ)
            $('#cpf_cnpj').on('input', function() {
                let digits = $(this).val().replace(/\D/g, '').slice(0, 14);
                $(this).val(formatCpfCnpj(digits));

                if (digits.length <= 11) {
                    $('#cpfCnpjType').text(digits.length ? '(CPF - Pessoa Física)' : '');
                    if (digits.length === 11) {
                        validateCPF(digits);
                    } else {
                        $('#cpfCnpjError').addClass('hidden');
                    }
                } else {
                    $('#cpfCnpjType').text('(CNPJ - Pessoa Jurídica)');
                    if (digits.length === 14) {
                        validateCNPJ(digits);
                    } else {
                        $('#cpfCnpjError').addClass('hidden');
                    }
                }
            });

            // Busca automática de dados quando for CNPJ
            $('#cpf_cnpj').on('blur', function() {
                let value = $(this).val().replace(/\D/g, '');
                if (value.length === 14) {
                    buscarCNPJ(value);
                }
            });

            // Máscara de telefone
            $('#phone').mask('(00) 0000-0000');
            $('#mobile_phone').mask('(00) 00000-0000');
            $('#sub_user_phone').mask('(00) 0000-0000');
            $('#sub_user_mobile').mask('(00) 00000-0000');

            // Máscara de CEP e busca automática
            $('#postal_code').mask('00000-000');
            $('#postal_code').on('blur', function() {
                let cep = $(this).val().replace(/\D/g, '');
                if (cep.length === 8) {
                    buscarCEP(cep);
                }
            });

            // Aplicar máscara nos displays existentes
            <?php if (!empty($client['cpf_cnpj'])): ?>
                let cpfCnpj = '<?= preg_replace('/[^0-9]/', '', $client['cpf_cnpj']) ?>';
                $('#cpf_cnpj').val(formatCpfCnpj(cpfCnpj));
                $('#cpfCnpjType').text(cpfCnpj.length <= 11 ? '(CPF - Pessoa Física)' : '(CNPJ - Pessoa Jurídica)');
            <?php endif; ?>

            <?php if (!empty($client['phone'])): ?>
                $('#phone').val('<?= preg_replace('/[^0-9]/', '', $client['phone']) ?>');
            <?php endif; ?>

            <?php if (!empty($client['mobile_phone'])): ?>
                $('#mobile_phone').val('<?= preg_replace('/[^0-9]/', '', $client['mobile_phone']) ?>');
            <?php endif; ?>

            <?php if (!empty($client['postal_code'])): ?>
                let cep = '<?= preg_replace('/[^0-9]/', '', $client['postal_code']) ?>';
                $('#postal_code').val(cep.replace(/(\d{5})(\d{3})/, '$1-$2'));
            <?php endif; ?>
        });

        // Formata CPF (000.000.000-00) ou CNPJ (00.000.000/0000-00) conforme a quantidade de dígitos
        function formatCpfCnpj(digits) {
            digits = digits.replace(/\D/g, '').slice(0, 14);

            if (digits.length <= 11) {
                let p1 = digits.slice(0, 3);
                let p2 = digits.slice(3, 6);
                let p3 = digits.slice(6, 9);
                let p4 = digits.slice(9, 11);
                let out = p1;
                if (p2) out += '.' + p2;
                if (p3) out += '.' + p3;
                if (p4) out += '-' + p4;
                return out;
            }

            let p1 = digits.slice(0, 2);
            let p2 = digits.slice(2, 5);
            let p3 = digits.slice(5, 8);
            let p4 = digits.slice(8, 12);
            let p5 = digits.slice(12, 14);
            let out = p1;
            if (p2) out += '.' + p2;
            if (p3) out += '.' + p3;
            if (p4) out += '/' + p4;
            if (p5) out += '-' + p5;
            return out;
        }

        // Validar CPF
        function validateCPF(cpf) {
            cpf = cpf.replace(/\D/g, '');
            if (cpf.length !== 11) return false;

            let sum = 0;
            let remainder;

            if (cpf === "00000000000") {
                $('#cpfCnpjError').text('CPF inválido').removeClass('hidden');
                return false;
            }

            for (let i = 1; i <= 9; i++) {
                sum += parseInt(cpf.substring(i-1, i)) * (11 - i);
            }
            remainder = (sum * 10) % 11;

            if ((remainder === 10) || (remainder === 11)) remainder = 0;
            if (remainder !== parseInt(cpf.substring(9, 10))) {
                $('#cpfCnpjError').text('CPF inválido').removeClass('hidden');
                return false;
            }

            sum = 0;
            for (let i = 1; i <= 10; i++) {
                sum += parseInt(cpf.substring(i-1, i)) * (12 - i);
            }
            remainder = (sum * 10) % 11;

            if ((remainder === 10) || (remainder === 11)) remainder = 0;
            if (remainder !== parseInt(cpf.substring(10, 11))) {
                $('#cpfCnpjError').text('CPF inválido').removeClass('hidden');
                return false;
            }

            $('#cpfCnpjError').addClass('hidden');
            return true;
        }

        // Validar CNPJ
        function validateCNPJ(cnpj) {
            cnpj = cnpj.replace(/\D/g, '');
            if (cnpj.length !== 14) return false;

            if (/^(\d)\1+$/.test(cnpj)) {
                $('#cpfCnpjError').text('CNPJ inválido').removeClass('hidden');
                return false;
            }

            let size = cnpj.length - 2;
            let numbers = cnpj.substring(0, size);
            let digits = cnpj.substring(size);
            let sum = 0;
            let pos = size - 7;

            for (let i = size; i >= 1; i--) {
                sum += numbers.charAt(size - i) * pos--;
                if (pos < 2) pos = 9;
            }

            let result = sum % 11 < 2 ? 0 : 11 - sum % 11;
            if (result != digits.charAt(0)) {
                $('#cpfCnpjError').text('CNPJ inválido').removeClass('hidden');
                return false;
            }

            size = size + 1;
            numbers = cnpj.substring(0, size);
            sum = 0;
            pos = size - 7;

            for (let i = size; i >= 1; i--) {
                sum += numbers.charAt(size - i) * pos--;
                if (pos < 2) pos = 9;
            }

            result = sum % 11 < 2 ? 0 : 11 - sum % 11;
            if (result != digits.charAt(1)) {
                $('#cpfCnpjError').text('CNPJ inválido').removeClass('hidden');
                return false;
            }

            $('#cpfCnpjError').addClass('hidden');
            return true;
        }

        // Buscar CEP
        function buscarCEP(cep) {
            $.ajax({
                url: `https://viacep.com.br/ws/${cep}/json/`,
                type: 'GET',
                success: function(data) {
                    if (!data.erro) {
                        $('#address').val(data.logradouro);
                        $('#neighborhood').val(data.bairro);
                        $('#city').val(data.localidade);
                        $('#state').val(data.uf);
                        $('#address_number').focus();
                    } else {
                        alert('CEP não encontrado');
                    }
                },
                error: function() {
                    alert('Erro ao buscar CEP');
                }
            });
        }

        // Buscar dados do CNPJ e completar os campos automaticamente
        function buscarCNPJ(cnpj) {
            $.ajax({
                url: `https://brasilapi.com.br/api/cnpj/v1/${cnpj}`,
                type: 'GET',
                success: function(data) {
                    $('#client_name').val(data.nome_fantasia || data.razao_social || $('#client_name').val());

                    if (!$('#client_email').val() && data.email) {
                        $('#client_email').val(data.email);
                    }

                    if (data.cep) {
                        $('#postal_code').val(String(data.cep).replace(/(\d{5})(\d{3})/, '$1-$2'));
                    }
                    $('#address').val(data.logradouro || '');
                    $('#address_number').val(data.numero || '');
                    $('#complement').val(data.complemento || '');
                    $('#neighborhood').val(data.bairro || '');
                    $('#city').val(data.municipio || '');
                    $('#state').val(data.uf || '');
                },
                error: function() {
                    alert('CNPJ não encontrado na Receita Federal');
                }
            });
        }

        function createPayment() {
            alert('Funcionalidade de criar cobrança será implementada em breve');
        }

        async function toggleClientStatus() {
            const currentStatus = <?= ($client['status'] === 'active') ? 'true' : 'false' ?>;
            const action = currentStatus ? 'desativar' : 'ativar';
            
            if (!confirm(`Deseja realmente ${action} este cliente?\n\n${currentStatus ? 'O cliente será marcado como inativo mas seus dados não serão deletados.' : 'O cliente será reativado.'}`)) {
                return;
            }
            
            try {
                const response = await fetch('api_clients.php?action=toggle_status', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ 
                        client_id: clientId,
                        is_active: !currentStatus
                    })
                });
                
                const data = await response.json();
                
                if (data.success) {
                    showNotification(`Cliente ${action}do com sucesso!`, 'success');
                    setTimeout(() => location.reload(), 1000);
                } else {
                    alert('Erro ao alterar status: ' + (data.message || 'Erro desconhecido'));
                }
            } catch (error) {
                console.error('Erro:', error);
                alert('Erro ao alterar status do cliente');
            }
        }

        function sendEmail() {
            alert('Funcionalidade de enviar e-mail será implementada em breve');
        }

        function openMeetScheduleForClient() {
            if (typeof openScheduleMeetingModal === 'function') {
                openScheduleMeetingModal('client', <?= (int)$clientId ?>, '<?= addslashes($client['name']) ?>', '<?= addslashes($client['email']) ?>');
            }
        }

        // Inicialização Garantida
        document.addEventListener('DOMContentLoaded', () => {
             console.log('Ã¢Å“â€¦ DOMContentLoaded: Iniciando carregamento de projetos...');
             loadClientDevelopmentValueSummary();
             if (typeof loadProjects === 'function') {
                 loadProjects();
             } else {
                 console.error('Ã¢ÂÅ’ Erro Crítico: Função loadProjects não definida.');
                 alert('Erro interno: Função de carregar projetos não encontrada.');
             }
        });

        const clientFinancialStats = <?= json_encode($hideClientValues ? null : $clientFinancialStats, JSON_UNESCAPED_UNICODE) ?>;

        // Investimento Total do Cliente & Valor de Desenvolvimento consolidado
        async function loadClientDevelopmentValueSummary() {
            const el = document.getElementById('devValueClientSummary');
            if (!el) return;

            if (hideClientValues) {
                el.innerHTML = '<p class="text-sm text-gray-400">Valores financeiros ocultos para seu perfil de acesso.</p>';
                return;
            }

            try {
                const [projData, chargesData] = await Promise.all([
                    fetch(`api_projects.php?action=list&client_id=${clientId}`).then(r => r.json()),
                    fetch(`api_charges.php?action=list&client_id=${clientId}`).then(r => r.json())
                ]);

                const projects = (projData && projData.projects) || [];
                const totalDevValue = projects.reduce((sum, p) => sum + (parseFloat(p.development_value) || 0), 0);
                const activeRecurrent = projects
                    .filter(p => (p.status || 'active') === 'active')
                    .reduce((sum, p) => {
                        const m = parseFloat(p.monthly_value) || parseFloat(p.manual_amount) || parseFloat(p.plan_price) || 0;
                        return sum + (p.billing_mode === 'NONE' || p.billing_mode === 'PIX' ? 0 : m);
                    }, 0);

                const oneTimePaid = parseFloat((chargesData && chargesData.stats && chargesData.stats.paid_amount) || 0);
                const totalPaidAll = parseFloat((clientFinancialStats && clientFinancialStats.paid_total) || 0);
                const totalPaidCount = parseInt((clientFinancialStats && clientFinancialStats.paid_count) || 0, 10);
                const totalPendingAll = parseFloat((clientFinancialStats && clientFinancialStats.pending_total) || 0);
                const totalOverdueAll = parseFloat((clientFinancialStats && clientFinancialStats.overdue_total) || 0);

                // Se o projeto avulso foi cobrado via Asaas/parcelas gerais (sem registro isolado em one_time_charges),
                // considera o valor já recebido pelo cliente para abater o saldo de desenvolvimento
                const effectivePaidDev = oneTimePaid > 0 ? oneTimePaid : Math.min(totalDevValue, totalPaidAll);
                const devBalance = Math.max(0, totalDevValue - effectivePaidDev);

                const fmt = (v) => 'R$ ' + Number(v || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

                let html = `
                    <div class="p-3 rounded-xl bg-emerald-50 border border-emerald-200 mb-3">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-bold uppercase tracking-wider text-emerald-800">Total Já Investido (Pago)</span>
                            <span class="text-[11px] font-semibold bg-emerald-100 text-emerald-800 px-2 py-0.5 rounded-full">${totalPaidCount} fatura(s)</span>
                        </div>
                        <div class="text-xl font-extrabold text-emerald-700 mt-1">${fmt(totalPaidAll)}</div>
                        <p class="text-[11px] text-emerald-700/80 mt-0.5">Soma de todas as cobranças já pagas pelo cliente</p>
                    </div>
                `;

                if (activeRecurrent > 0) {
                    html += `
                        <div class="flex items-center justify-between text-sm py-1">
                            <span class="text-gray-600">Recorrência mensal ativa</span>
                            <span class="font-bold text-blue-700">${fmt(activeRecurrent)}/mês</span>
                        </div>
                    `;
                }

                if (totalDevValue > 0) {
                    html += `
                        <div class="pt-2 mt-1 border-t border-gray-100 space-y-1.5">
                            <div class="flex items-center justify-between text-sm">
                                <span class="text-gray-600">Projetos fechados (Avulso)</span>
                                <span class="font-semibold text-gray-900">${fmt(totalDevValue)}</span>
                            </div>
                            <div class="flex items-center justify-between text-sm">
                                <span class="text-gray-600">Recebido de projetos</span>
                                <span class="font-semibold text-emerald-600">${fmt(effectivePaidDev)}</span>
                            </div>
                            <div class="flex items-center justify-between text-sm">
                                <span class="text-gray-600">Saldo restante (Projetos)</span>
                                <span class="font-bold ${devBalance > 0 ? 'text-amber-600' : 'text-emerald-600'}">${fmt(devBalance)}</span>
                            </div>
                        </div>
                    `;
                }

                if (totalPendingAll > 0 || totalOverdueAll > 0) {
                    html += `<div class="pt-2 mt-1 border-t border-gray-100 space-y-1.5">`;
                    if (totalPendingAll > 0) {
                        html += `
                            <div class="flex items-center justify-between text-xs">
                                <span class="text-gray-500">Faturas a vencer (Pendente)</span>
                                <span class="font-semibold text-amber-700">${fmt(totalPendingAll)}</span>
                            </div>
                        `;
                    }
                    if (totalOverdueAll > 0) {
                        html += `
                            <div class="flex items-center justify-between text-xs">
                                <span class="text-red-600 font-medium">Faturas em atraso (Vencido)</span>
                                <span class="font-bold text-red-600">${fmt(totalOverdueAll)}</span>
                            </div>
                        `;
                    }
                    html += `</div>`;
                }

                el.innerHTML = html;
            } catch (err) {
                el.innerHTML = '<p class="text-sm text-red-500">Erro ao carregar.</p>';
            }
        }

        // ==========================================
        // EDITAR NOTA/DESCRIÇÃO DE PAGAMENTO ASAAS
        // ==========================================
        function editPaymentNote(paymentId, currentDesc, receiptUrl) {
            Swal.fire({
                title: 'Anotações do Pagamento',
                html: `
                    <div style="text-align: left; font-size: 14px; margin-bottom: 5px; color: #4b5563;">Anotação interna / do cliente:</div>
                    <textarea id="swal-input-note" class="swal2-textarea" style="margin:0; width:100%; height:80px; font-size:14px; padding:10px; border-radius:8px;" placeholder="Ex: Pagamento referente ao mês 02...">${currentDesc}</textarea>
                    
                    <div style="text-align: left; font-size: 14px; margin-bottom: 5px; margin-top: 15px; color: #4b5563;">Anexar comprovante (opcional):</div>
                    <input type="file" id="swal-input-file" class="swal2-file" style="margin:0; padding:10px; border:1px solid #d1d5db; border-radius:8px; width:100%;" accept="image/*,application/pdf">
                    ${receiptUrl ? `<div style="text-align:left; font-size: 13px; margin-top: 5px;"><a href="${receiptUrl}" target="_blank" class="text-blue-600 underline font-medium"><i class="fas fa-external-link-alt mr-1"></i>Ver comprovante atual</a></div>` : ''}
                `,
                showCancelButton: true,
                confirmButtonText: 'Salvar',
                cancelButtonText: 'Cancelar',
                preConfirm: () => {
                    return [
                        document.getElementById('swal-input-note').value,
                        document.getElementById('swal-input-file').files[0]
                    ]
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    const note = result.value[0];
                    const file = result.value[1];
                    const formData = new FormData();
                    formData.append('id', paymentId);
                    formData.append('note', note);
                    if (file) {
                        formData.append('receipt', file);
                    }
                    
                    Swal.fire({ title: 'Salvando...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
                    
                    fetch('api_financeiro.php?action=save_payment_note', {
                        method: 'POST',
                        body: formData
                    })
                    .then(r => r.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire('Salvo!', 'A nota foi atualizada com sucesso localmente.', 'success')
                            .then(() => location.reload()); // reload to see changes
                        } else {
                            Swal.fire('Erro', data.message || 'Erro ao salvar anotação.', 'error');
                        }
                    })
                    .catch(err => {
                        console.error(err);
                        Swal.fire('Erro', 'Falha na comunicação com o servidor.', 'error');
                    });
                }
            });
        }

        // --- PAGINAÇÃO DINÂMICA DO HISTÓRICO DE PAGAMENTOS ---
        <?php
        // Restrição "Ocultar histórico de pagamentos" ou "Ocultar valores financeiros"
        $paymentsForJs = $hidePaymentHistory ? [] : array_values($payments);
        if ($hideClientValues && !$hidePaymentHistory) {
            foreach ($paymentsForJs as &$__p) {
                unset($__p['value'], $__p['netValue'], $__p['originalValue']);
            }
            unset($__p);
        }
        ?>
        const rawPaymentsData = <?= json_encode($paymentsForJs, JSON_UNESCAPED_UNICODE) ?>;
        const hideClientValues = <?= $hideClientValues ? 'true' : 'false' ?>;
        let currentPmtPage = 1;
        const pmtPerPage = 5;

        function renderFichaPaymentsTable(page = 1) {
            currentPmtPage = page;
            const tbody = document.getElementById('paymentsTableBody');
            const info = document.getElementById('paymentsPaginationText');
            const nav = document.getElementById('paymentsPaginationButtons');
            if (!tbody) return;

            if (!rawPaymentsData || rawPaymentsData.length === 0) {
                tbody.innerHTML = `<tr><td colspan="6" class="py-8 text-center text-gray-400"><i class="fas fa-receipt text-3xl mb-2"></i><p>Nenhum pagamento encontrado</p></td></tr>`;
                if (info) info.innerText = '0 pagamentos';
                if (nav) nav.innerHTML = '';
                return;
            }

            const total = rawPaymentsData.length;
            const totalPages = Math.ceil(total / pmtPerPage);
            if (currentPmtPage < 1) currentPmtPage = 1;
            if (currentPmtPage > totalPages) currentPmtPage = totalPages;

            const start = (currentPmtPage - 1) * pmtPerPage;
            const end = Math.min(start + pmtPerPage, total);
            const pageItems = rawPaymentsData.slice(start, end);

            let html = '';
            pageItems.forEach(payment => {
                const statusClass = payment.status === 'RECEIVED' ? 'bg-green-100 text-green-700' :
                                    (payment.status === 'PENDING' ? 'bg-yellow-100 text-yellow-700' :
                                    (payment.status === 'OVERDUE' ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-700'));
                
                const statusLabel = payment.status === 'RECEIVED' ? 'Pago' :
                                    (payment.status === 'PENDING' ? 'Pendente' :
                                    (payment.status === 'OVERDUE' ? 'Vencido' : payment.status));

                const valFmt = hideClientValues ? '•••' : new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(payment.value || 0);
                let dueFmt = payment.dueDate || '-';
                if (dueFmt.includes('-')) {
                    const parts = dueFmt.split('T')[0].split('-');
                    if (parts.length === 3) dueFmt = `${parts[2]}/${parts[1]}/${parts[0]}`;
                }

                let originBadge = '';
                if (payment.is_manual) {
                    originBadge = `<span class="px-2 py-0.5 bg-purple-100 text-purple-700 rounded text-[10px] font-bold uppercase tracking-wide mr-1.5 inline-block"><i class="fas fa-wallet mr-1"></i>PIX / Manual</span>`;
                }

                let accountBadge = '';
                if (payment.source_account_label) {
                    accountBadge = `<span class="px-2 py-0.5 bg-blue-50 text-blue-700 border border-blue-200 rounded text-[10px] font-semibold mr-1.5 inline-block" title="Conta Asaas: ${payment.customer || ''}"><i class="fas fa-university mr-1"></i>${payment.source_account_label}</span>`;
                }

                let receiptBtn = '';
                if (payment.receipt_url) {
                    receiptBtn = `<a href="${payment.receipt_url}" target="_blank" class="text-gray-500 hover:text-green-600 transition p-2 rounded-full hover:bg-green-50 mr-1" title="Ver Comprovante"><i class="fas fa-file-invoice dollar-sign"></i></a>`;
                }

                let deleteBtn = '';
                if (payment.is_manual && payment.manual_id) {
                    deleteBtn = `<button onclick="deleteManualPayment(${payment.manual_id})" class="text-gray-400 hover:text-red-600 transition p-2 rounded-full hover:bg-red-50 ml-1" title="Excluir Pagamento Manual"><i class="fas fa-trash"></i></button>`;
                }

                let noteDiv = '';
                if (payment.local_note) {
                    noteDiv = `<div class="text-xs text-gray-500 mt-1 italic whitespace-pre-wrap"><i class="fas fa-sticky-note mr-1 text-gray-400"></i>${payment.local_note}</div>`;
                }

                html += `
                    <tr class="hover:bg-gray-50 transition-colors">
                        <td class="py-3.5 px-4 text-xs font-mono text-gray-600">${payment.id || ''}</td>
                        <td class="py-3.5 px-4 text-sm text-gray-900 font-medium">
                            ${accountBadge}${originBadge}${payment.description || 'Cobrança'}
                            ${noteDiv}
                        </td>
                        <td class="py-3.5 px-4 text-sm text-gray-900 font-semibold">${valFmt}</td>
                        <td class="py-3.5 px-4 text-xs text-gray-600">${dueFmt}</td>
                        <td class="py-3.5 px-4">
                            <span class="px-2.5 py-1 ${statusClass} rounded-full text-xs font-semibold">
                                ${statusLabel}
                            </span>
                        </td>
                        <td class="py-3.5 px-4 text-center">
                            ${receiptBtn}
                            ${payment.is_manual ? '' : `<button onclick="editPaymentNote('${payment.id}', '${(payment.local_note || '').replace(/'/g, "\\'")}', '${(payment.receipt_url || '').replace(/'/g, "\\'")}')" class="text-gray-500 hover:text-blue-600 transition p-2 rounded-full hover:bg-blue-50" title="Editar Nota"><i class="fas fa-pen"></i></button>`}
                            ${deleteBtn}
                        </td>
                    </tr>
                `;
            });
            tbody.innerHTML = html;

            if (info) {
                info.innerText = `Mostrando ${start + 1} a ${end} de ${total} pagamentos`;
            }

            if (nav) {
                let navHtml = '';
                navHtml += `<button onclick="renderFichaPaymentsTable(${currentPmtPage - 1})" ${currentPmtPage === 1 ? 'disabled class="px-2.5 py-1 text-xs rounded-lg border border-gray-200 text-gray-300 cursor-not-allowed"' : 'class="px-2.5 py-1 text-xs rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 transition"'}>Anterior</button>`;

                for (let p = 1; p <= totalPages; p++) {
                    if (p === 1 || p === totalPages || (p >= currentPmtPage - 1 && p <= currentPmtPage + 1)) {
                        if (p === currentPmtPage) {
                            navHtml += `<button class="px-3 py-1 text-xs rounded-lg bg-blue-600 text-white font-semibold shadow-sm">${p}</button>`;
                        } else {
                            navHtml += `<button onclick="renderFichaPaymentsTable(${p})" class="px-3 py-1 text-xs rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 transition">${p}</button>`;
                        }
                    } else if (p === currentPmtPage - 2 || p === currentPmtPage + 2) {
                        navHtml += `<span class="px-1 text-xs text-gray-400">...</span>`;
                    }
                }

                navHtml += `<button onclick="renderFichaPaymentsTable(${currentPmtPage + 1})" ${currentPmtPage === totalPages ? 'disabled class="px-2.5 py-1 text-xs rounded-lg border border-gray-200 text-gray-300 cursor-not-allowed"' : 'class="px-2.5 py-1 text-xs rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 transition"'}>Próximo</button>`;

                nav.innerHTML = navHtml;
            }
        }

        function openModalNovoPagamentoManual() {
            const today = new Date().toISOString().split('T')[0];
            Swal.fire({
                title: 'Registrar Pagamento PIX / Manual',
                html: `
                    <div style="text-align: left; font-size: 13px;" class="space-y-3">
                        <div style="margin-bottom: 10px;">
                            <label style="display:block; font-weight:600; color:#374151; margin-bottom:4px;">Descrição do Pagamento *</label>
                            <input id="swal-manual-desc" class="swal2-input" style="margin:0; width:100%; font-size:14px; padding:8px 12px; border-radius:8px;" placeholder="Ex: Mensalidade PIX Banco Santander">
                        </div>
                        <div style="display:flex; gap:10px; margin-bottom: 10px;">
                            <div style="flex:1;">
                                <label style="display:block; font-weight:600; color:#374151; margin-bottom:4px;">Valor (R$) *</label>
                                <input id="swal-manual-val" class="swal2-input" style="margin:0; width:100%; font-size:14px; padding:8px 12px; border-radius:8px;" placeholder="569,90">
                            </div>
                            <div style="flex:1;">
                                <label style="display:block; font-weight:600; color:#374151; margin-bottom:4px;">Vencimento / Data *</label>
                                <input type="date" id="swal-manual-date" value="${today}" class="swal2-input" style="margin:0; width:100%; font-size:14px; padding:8px 12px; border-radius:8px;">
                            </div>
                        </div>
                        <div style="display:flex; gap:10px; margin-bottom: 10px;">
                            <div style="flex:1;">
                                <label style="display:block; font-weight:600; color:#374151; margin-bottom:4px;">Forma de Pagamento</label>
                                <select id="swal-manual-method" class="swal2-select" style="margin:0; width:100%; font-size:14px; padding:8px; border-radius:8px;">
                                    <option value="PIX_DIRETO">PIX Direto (Outra Conta)</option>
                                    <option value="TRANSFERENCIA">Transferência Bancária</option>
                                    <option value="DINHEIRO">Dinheiro / Presencial</option>
                                    <option value="DEPOSITO">Depósito Bancário</option>
                                    <option value="OUTRO">Outro</option>
                                </select>
                            </div>
                            <div style="flex:1;">
                                <label style="display:block; font-weight:600; color:#374151; margin-bottom:4px;">Status</label>
                                <select id="swal-manual-status" class="swal2-select" style="margin:0; width:100%; font-size:14px; padding:8px; border-radius:8px;">
                                    <option value="RECEIVED">Pago / Confirmado</option>
                                    <option value="PENDING">Pendente / A Receber</option>
                                </select>
                            </div>
                        </div>
                        <div style="margin-bottom: 10px;">
                            <label style="display:block; font-weight:600; color:#374151; margin-bottom:4px;">Comprovante (opcional)</label>
                            <input type="file" id="swal-manual-receipt" class="swal2-file" style="margin:0; width:100%; padding:8px; border:1px solid #d1d5db; border-radius:8px;" accept="image/*,application/pdf">
                        </div>
                        <div>
                            <label style="display:block; font-weight:600; color:#374151; margin-bottom:4px;">Observações / Anotações</label>
                            <textarea id="swal-manual-notes" class="swal2-textarea" style="margin:0; width:100%; height:60px; font-size:13px; padding:8px; border-radius:8px;" placeholder="Detalhes da transação..."></textarea>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Salvar Pagamento',
                cancelButtonText: 'Cancelar',
                preConfirm: () => {
                    const desc = document.getElementById('swal-manual-desc').value.trim();
                    const val = document.getElementById('swal-manual-val').value.trim();
                    const date = document.getElementById('swal-manual-date').value;
                    if (!desc || !val) {
                        Swal.showValidationMessage('Por favor, informe a descrição e o valor.');
                        return false;
                    }
                    return {
                        desc: desc,
                        val: val,
                        date: date,
                        method: document.getElementById('swal-manual-method').value,
                        status: document.getElementById('swal-manual-status').value,
                        receipt: document.getElementById('swal-manual-receipt').files[0],
                        notes: document.getElementById('swal-manual-notes').value.trim()
                    };
                }
            }).then((res) => {
                if (res.isConfirmed && res.value) {
                    const v = res.value;
                    const formData = new FormData();
                    formData.append('client_id', CLIENT_ID);
                    formData.append('description', v.desc);
                    formData.append('value', v.val);
                    formData.append('due_date', v.date);
                    formData.append('payment_method', v.method);
                    formData.append('status', v.status);
                    formData.append('notes', v.notes);
                    if (v.receipt) formData.append('receipt', v.receipt);

                    Swal.fire({ title: 'Salvando pagamento...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });

                    fetch('api_financeiro.php?action=create_manual_client_payment', {
                        method: 'POST',
                        body: formData
                    })
                    .then(r => r.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire('Registrado!', data.message, 'success').then(() => location.reload());
                        } else {
                            Swal.fire('Erro', data.message || 'Erro ao registrar pagamento.', 'error');
                        }
                    })
                    .catch(err => {
                        console.error(err);
                        Swal.fire('Erro', 'Falha na comunicação com o servidor.', 'error');
                    });
                }
            });
        }

        function deleteManualPayment(manualId) {
            Swal.fire({
                title: 'Excluir Pagamento Manual?',
                text: 'Esta ação não poderá ser desfeita.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#d33',
                cancelButtonColor: '#3085d6',
                confirmButtonText: 'Sim, excluir',
                cancelButtonText: 'Cancelar'
            }).then((res) => {
                if (res.isConfirmed) {
                    const formData = new FormData();
                    formData.append('id', manualId);

                    Swal.fire({ title: 'Removendo...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });

                    fetch('api_financeiro.php?action=delete_manual_client_payment', {
                        method: 'POST',
                        body: formData
                    })
                    .then(r => r.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire('Excluído!', data.message, 'success').then(() => location.reload());
                        } else {
                            Swal.fire('Erro', data.message || 'Erro ao excluir.', 'error');
                        }
                    })
                    .catch(err => {
                        console.error(err);
                        Swal.fire('Erro', 'Falha ao conectar com o servidor.', 'error');
                    });
                }
            });
        }

        function openMergeClientModal() {
            const modal = document.getElementById('modalMergeClient');
            const select = document.getElementById('mergeSourceClientId');
            if (!modal || !select) return;
            
            modal.classList.remove('hidden');
            select.innerHTML = '<option value="">Buscando clientes...</option>';
            
            fetch('api_clientes.php?action=list&exclude_merged=1')
                .then(r => r.json())
                .then(data => {
                    if (data.success && data.clients) {
                        const currentId = <?= (int)$clientId ?>;
                        const otherClients = data.clients.filter(c => parseInt(c.id) !== currentId);
                        
                        if (otherClients.length === 0) {
                            select.innerHTML = '<option value="">Nenhum outro cliente disponível para mesclar</option>';
                            return;
                        }
                        
                        let opts = '<option value="">-- Selecione o cliente a ser incorporado --</option>';
                        otherClients.forEach(c => {
                            const doc = c.cpf_cnpj ? ` (${c.cpf_cnpj})` : '';
                            const asaas = c.asaas_customer_id || c.asaas_id ? ` [Asaas: ${c.asaas_customer_id || c.asaas_id}]` : '';
                            opts += `<option value="${c.id}">${c.name}${doc}${asaas}</option>`;
                        });
                        select.innerHTML = opts;
                    } else {
                        select.innerHTML = '<option value="">Erro ao carregar lista de clientes</option>';
                    }
                })
                .catch(() => {
                    select.innerHTML = '<option value="">Erro na requisição</option>';
                });
        }

        function closeMergeClientModal() {
            const modal = document.getElementById('modalMergeClient');
            if (modal) modal.classList.add('hidden');
        }

        function executeMergeClient() {
            const select = document.getElementById('mergeSourceClientId');
            const sourceId = select ? parseInt(select.value) : 0;
            const targetId = <?= (int)$clientId ?>;
            
            if (!sourceId) {
                alert('Por favor, selecione um cliente para mesclar.');
                return;
            }
            
            const clientText = select.options[select.selectedIndex].text;
            if (!confirm(`Tem certeza que deseja mesclar o perfil:\n"${clientText}"\n\nNesta ficha atual? Todos os projetos e pagamentos serão consolidados aqui.`)) {
                return;
            }
            
            const btn = document.getElementById('btnConfirmMerge');
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Mesclando...';
            }
            
            fetch('api_clientes.php?action=merge', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    target_client_id: targetId,
                    source_client_ids: [sourceId]
                })
            })
            .then(r => r.json())
            .then(res => {
                if (res.success) {
                    alert(res.message || 'Perfis mesclados com sucesso!');
                    window.location.reload();
                } else {
                    alert('Erro: ' + (res.message || 'Não foi possível mesclar os perfis.'));
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="fas fa-check mr-1"></i> Confirmar Mesclagem';
                    }
                }
            })
            .catch(err => {
                alert('Erro ao conectar com o servidor: ' + err.message);
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-check mr-1"></i> Confirmar Mesclagem';
                }
            });
        }

        document.addEventListener('DOMContentLoaded', () => {
            renderFichaPaymentsTable(1);
        });
    </script>

    <!-- Modal Mesclar Cliente -->
    <div id="modalMergeClient" class="fixed inset-0 bg-black/50 z-50 hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl max-w-lg w-full p-6 shadow-2xl space-y-4">
            <div class="flex items-center justify-between border-b pb-3">
                <h3 class="text-lg font-bold text-gray-900 flex items-center gap-2">
                    <i class="fas fa-compress-arrows-alt text-purple-600"></i>
                    Mesclar Perfil de Cliente
                </h3>
                <button onclick="closeMergeClientModal()" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg">
                    <i class="fas fa-times text-lg"></i>
                </button>
            </div>

            <div class="bg-purple-50 border border-purple-200 rounded-xl p-3.5 text-xs text-purple-900 space-y-1">
                <p class="font-semibold flex items-center gap-1.5">
                    <i class="fas fa-info-circle"></i> O que acontece ao mesclar?
                </p>
                <p>Todos os projetos, cobranças, histórico financeiro e tickets do perfil selecionado serão transferidos para esta ficha (<strong><?= htmlspecialchars($client['name']) ?></strong>).</p>
                <p>O ID do Asaas do outro perfil será registrado como conta pagadora vinculada (Alias), evitando duplicações futuras.</p>
            </div>

            <div class="space-y-3">
                <label class="block text-sm font-semibold text-gray-700">Selecione o perfil secundário para unificar:</label>
                <select id="mergeSourceClientId" class="w-full border border-gray-300 rounded-xl px-3 py-2 text-sm focus:ring-2 focus:ring-purple-500 focus:outline-none">
                    <option value="">Carregando clientes...</option>
                </select>
            </div>

            <div class="flex items-center justify-end gap-2 pt-3 border-t">
                <button onclick="closeMergeClientModal()" class="px-4 py-2 text-sm font-medium text-gray-600 hover:bg-gray-100 rounded-xl transition">Cancelar</button>
                <button onclick="executeMergeClient()" id="btnConfirmMerge" class="px-4 py-2 text-sm font-bold text-white bg-purple-600 hover:bg-purple-700 rounded-xl shadow-sm transition flex items-center gap-2">
                    <i class="fas fa-check"></i>
                    <span>Confirmar Mesclagem</span>
                </button>
            </div>
        </div>
    </div>

    <?php include __DIR__ . '/partials/modal_schedule_meeting.php'; ?>
<?php include __DIR__ . '/partials/admin_layout_end.php'; ?>












