<?php
session_start();
header('Content-Type: text/html; charset=utf-8');

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/helpers/permission_restrictions.php';
require_once __DIR__ . '/helpers/client_situacao_helper.php';
require_once __DIR__ . '/helpers/client_alias_helper.php';

if (!isset($_SESSION['user_id']) || !userHasPermission('clientes')) {
    header('Location: login.php');
    exit;
}

$clientId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($clientId <= 0) {
    header('Location: todos_clientes.php');
    exit;
}

$pdo = Database::getInstance()->getConnection();
$config = require __DIR__ . '/config/config.php';
$apiKey = $config['asaas']['api_key'] ?? '';

$scopedToAllocated = userMustScopeToAllocatedProjects();
$allocatedProjectIds = $scopedToAllocated ? getAllocatedProjectIds($pdo, $_SESSION['user_id']) : null;
$hideClientValues = userMustHideClientValues();
$hidePaymentHistory = userMustHidePaymentHistory();
$hideContracts = userMustHideProjectContracts();
$hideProposals = userMustHideProjectProposals();
$hideChecklists = userMustHideProjectTab('checklists');

function pdfTableExists(PDO $pdo, string $table): bool {
    try {
        $pdo->query("SELECT 1 FROM `$table` LIMIT 0");
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function pdfColumnExists(PDO $pdo, string $table, string $column): bool {
    try {
        $pdo->query("SELECT `$column` FROM `$table` LIMIT 0");
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function pdfTempoComoCliente(?string $createdAt): ?string {
    if (empty($createdAt)) return null;
    try {
        $start = new DateTime($createdAt);
        $now = new DateTime();
        if ($start > $now) return null;
        $diff = $start->diff($now);
        $parts = [];
        if ($diff->y > 0) $parts[] = $diff->y . ' ' . ($diff->y === 1 ? 'ano' : 'anos');
        if ($diff->m > 0) $parts[] = $diff->m . ' ' . ($diff->m === 1 ? 'mês' : 'meses');
        if ($diff->y === 0 && $diff->d > 0) $parts[] = $diff->d . ' ' . ($diff->d === 1 ? 'dia' : 'dias');
        if (empty($parts)) return 'menos de 1 dia';
        return implode(' e ', array_slice($parts, 0, 2));
    } catch (Throwable $e) {
        return null;
    }
}

// 1. Buscar dados do cliente
$stmt = $pdo->prepare("SELECT * FROM clients WHERE id = ?");
$stmt->execute([$clientId]);
$client = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$client) {
    header('Location: todos_clientes.php');
    exit;
}

if ($scopedToAllocated) {
    if (empty($allocatedProjectIds)) {
        header('Location: todos_clientes.php');
        exit;
    }
    $inAlloc = implode(',', array_fill(0, count($allocatedProjectIds), '?'));
    $stmtCheck = $pdo->prepare("SELECT 1 FROM projects WHERE client_id = ? AND id IN ($inAlloc) AND deleted_at IS NULL LIMIT 1");
    $stmtCheck->execute(array_merge([$clientId], $allocatedProjectIds));
    if (!$stmtCheck->fetchColumn()) {
        header('Location: todos_clientes.php');
        exit;
    }
}

// 2. Configurações da Agência (3 Pixel)
$companyName  = '3 Pixel Design e Tecnologia';
$companyCnpj  = '';
$companyEmail = 'contato@3pixeldesign.com.br';
$companyPhone = '';
$companyLogo  = 'https://painel.3pixeldesign.com.br/uploads/logo/logo_697b84fb98b8b3.66341393.png';

try {
    $stmtSet = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('company_name', 'company_cnpj', 'company_email', 'company_phone', 'company_logo')");
    $settingsMap = $stmtSet ? $stmtSet->fetchAll(PDO::FETCH_KEY_PAIR) : [];
    if (!empty($settingsMap['company_name']))  $companyName  = $settingsMap['company_name'];
    if (!empty($settingsMap['company_cnpj']))  $companyCnpj  = $settingsMap['company_cnpj'];
    if (!empty($settingsMap['company_email'])) $companyEmail = $settingsMap['company_email'];
    if (!empty($settingsMap['company_phone'])) $companyPhone = $settingsMap['company_phone'];
    if (!empty($settingsMap['company_logo']))  $companyLogo  = $settingsMap['company_logo'];
} catch (Throwable $e) {}

// 3. Gerente de Conta
$managerName = 'Não atribuído';
$managerEmail = '';
if (!empty($client['manager_id'])) {
    try {
        $stmtMng = $pdo->prepare("SELECT name, email FROM users WHERE id = ? LIMIT 1");
        $stmtMng->execute([$client['manager_id']]);
        if ($mngRow = $stmtMng->fetch(PDO::FETCH_ASSOC)) {
            $managerName = $mngRow['name'];
            $managerEmail = $mngRow['email'] ?? '';
        }
    } catch (Throwable $e) {}
}

// 4. Tipo de Pessoa
$personType = 'PF/PJ';
$personTypeLabel = 'Não informado';
if (!empty($client['cpf_cnpj'])) {
    $cpfCnpjClean = preg_replace('/[^0-9]/', '', $client['cpf_cnpj']);
    if (strlen($cpfCnpjClean) === 11) {
        $personType = 'PF';
        $personTypeLabel = 'Pessoa Física';
    } elseif (strlen($cpfCnpjClean) === 14) {
        $personType = 'PJ';
        $personTypeLabel = 'Pessoa Jurídica';
    }
}

// 5. Contatos / Usuários Vinculados
$clientUsers = [];
try {
    $stmtU = $pdo->prepare("SELECT * FROM client_users WHERE client_id = ? ORDER BY is_primary DESC, created_at ASC");
    $stmtU->execute([$clientId]);
    $clientUsers = $stmtU->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

// 6. Projetos do Cliente (com valores avulsos, pagos e recorrência)
$planValueCol = 'price';
if (pdfColumnExists($pdo, 'plans', 'monthly_value')) $planValueCol = 'monthly_value';
elseif (pdfColumnExists($pdo, 'plans', 'monthly_price')) $planValueCol = 'monthly_price';
$hasBilling = pdfTableExists($pdo, 'project_billing');

$clientIds = [(int)$clientId];
try {
    $stmtMerged = $pdo->prepare("SELECT id FROM clients WHERE merged_into_client_id = ?");
    $stmtMerged->execute([$clientId]);
    $childIds = $stmtMerged->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($childIds)) {
        $clientIds = array_unique(array_merge($clientIds, array_map('intval', $childIds)));
    }
} catch (Throwable $e) {}

$projects = [];
$totalDevValue = 0.0;
$totalPaidDevValue = 0.0;
$totalRemainingDevValue = 0.0;
$totalMonthlyRecurrent = 0.0;
$activeProjectsCount = 0;

try {
    $selectFields = [
        "p.*",
        "pl.name as plan_name",
        "pl.`{$planValueCol}` as plan_price"
    ];
    $joins = "LEFT JOIN plans pl ON pl.id = p.plan_id";

    if ($hasBilling) {
        $selectFields[] = "pb.mode as billing_mode_db";
        $selectFields[] = "pb.plan_id as billing_plan_id";
        $selectFields[] = "pb.manual_amount";
        $selectFields[] = "pb.billing_cycle";
        $selectFields[] = "pb.next_billing_date";
        $selectFields[] = "pb.is_active as billing_active";
        $joins = "
            LEFT JOIN (
                SELECT project_id, MAX(id) as max_id
                FROM project_billing
                GROUP BY project_id
            ) pbx ON pbx.project_id = p.id
            LEFT JOIN project_billing pb ON pb.id = pbx.max_id
            LEFT JOIN plans pl ON pl.id = COALESCE(pb.plan_id, p.plan_id)
        ";
    }

    $inClientPlaceholders = implode(',', array_fill(0, count($clientIds), '?'));
    $sqlProj = "SELECT " . implode(', ', $selectFields) . " FROM projects p {$joins} WHERE p.client_id IN ({$inClientPlaceholders}) AND p.deleted_at IS NULL";
    $projParams = array_values($clientIds);

    if ($scopedToAllocated && !empty($allocatedProjectIds)) {
        $sqlProj .= " AND p.id IN (" . implode(',', array_fill(0, count($allocatedProjectIds), '?')) . ")";
        $projParams = array_merge($projParams, $allocatedProjectIds);
    }
    $sqlProj .= " ORDER BY p.created_at DESC";

    $stmtP = $pdo->prepare($sqlProj);
    $stmtP->execute($projParams);
    $rawProjects = $stmtP->fetchAll(PDO::FETCH_ASSOC);

    $projIds = array_column($rawProjects, 'id');
    $paidMap = [];
    if (!empty($projIds) && pdfTableExists($pdo, 'one_time_charges')) {
        $inProj = implode(',', array_fill(0, count($projIds), '?'));
        $stmtPaid = $pdo->prepare("
            SELECT project_id, SUM(COALESCE(paid_value, total_amount)) as total_paid
            FROM one_time_charges
            WHERE project_id IN ({$inProj}) AND status = 'paid'
            GROUP BY project_id
        ");
        $stmtPaid->execute($projIds);
        while ($pRow = $stmtPaid->fetch(PDO::FETCH_ASSOC)) {
            $paidMap[(int)$pRow['project_id']] = (float)$pRow['total_paid'];
        }
    }

    foreach ($rawProjects as $row) {
        $mode = $row['billing_mode_db'] ?? 'PLAN';
        if (!$hasBilling && !empty($row['plan_id'])) $mode = 'PLAN';
        elseif (!$hasBilling) $mode = 'NONE';
        if (empty($mode)) $mode = 'PLAN';

        $monthlyVal = 0.0;
        if ($mode === 'PLAN') {
            $monthlyVal = (float)($row['plan_price'] ?? 0);
        } elseif ($mode === 'MANUAL') {
            $monthlyVal = (float)($row['manual_amount'] ?? 0);
        }

        $devVal = (float)($row['development_value'] ?? 0);
        $paidVal = (float)($paidMap[(int)$row['id']] ?? 0);
        if ($devVal <= 0.0 && $paidVal > 0.0) {
            $devVal = $paidVal;
        }
        $remVal = max(0.0, $devVal - $paidVal);

        $row['billing_mode'] = $mode;
        $row['monthly_value'] = $monthlyVal;
        $row['development_value'] = $devVal;
        $row['paid_amount'] = $paidVal;
        $row['remaining_amount'] = $remVal;

        if (($row['status'] ?? '') === 'active') {
            $activeProjectsCount++;
            $totalMonthlyRecurrent += $monthlyVal;
        }
        $totalDevValue += $devVal;
        $totalPaidDevValue += $paidVal;
        $totalRemainingDevValue += $remVal;

        $projects[] = $row;
    }
} catch (Throwable $e) {}

// 7. Histórico de Pagamentos (Asaas + Manuais/PIX)
$payments = [];
$asaasCustomerId = $client['asaas_customer_id'] ?? $client['asaas_id'] ?? null;
$clientAsaasAccounts = getClientAsaasIds($pdo, (int)$clientId);
if (empty($clientAsaasAccounts) && !empty($asaasCustomerId)) {
    $clientAsaasAccounts[$asaasCustomerId] = $client['name'];
}

$asaasBaseUrl = $config['asaas']['base_url'] ?? '';
if (empty($asaasBaseUrl)) {
    $asaasBaseUrl = ($config['asaas']['env'] ?? 'production') === 'production'
        ? 'https://www.asaas.com/api/v3'
        : 'https://sandbox.asaas.com/api/v3';
}
$asaasBaseUrl = rtrim($asaasBaseUrl, '/');

if (!empty($clientAsaasAccounts) && !empty($apiKey)) {
    $seenPaymentIds = [];
    foreach ($clientAsaasAccounts as $targetCusId => $accLabel) {
        $offset = 0;
        $limit = 100;
        do {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, "{$asaasBaseUrl}/payments?customer={$targetCusId}&limit={$limit}&offset={$offset}&sort=dueDate&order=desc");
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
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
                        $payments[] = $pItem;
                    }
                }
                $hasMore = $paymentsData['hasMore'] ?? false;
                $offset += $limit;
            } else {
                $hasMore = false;
            }
        } while ($hasMore && $offset < 300);
    }
}

// Pagamentos manuais / PIX locais
try {
    if (pdfTableExists($pdo, 'manual_payments')) {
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
                'is_manual' => true,
                'description' => $mr['description'] ?: 'Pagamento PIX Direto',
                'value' => (float)($mr['paid_value'] > 0 ? $mr['paid_value'] : $mr['original_value']),
                'dueDate' => $mr['due_date'] ?: ($mr['paid_at'] ? substr($mr['paid_at'], 0, 10) : date('Y-m-d')),
                'paidAt' => $mr['paid_at'],
                'status' => $mr['status'] ?: 'RECEIVED',
                'billingType' => $mr['payment_method'] ?: 'PIX_DIRETO',
            ];
        }
    }
} catch (Throwable $e) {}

usort($payments, function($a, $b) {
    $dA = strtotime($a['dueDate'] ?? $a['paidAt'] ?? '1970-01-01');
    $dB = strtotime($b['dueDate'] ?? $b['paidAt'] ?? '1970-01-01');
    return $dB - $dA;
});

// Totais financeiros consolidados
$finStats = [
    'received_total' => 0.0,
    'received_count' => 0,
    'pending_total'  => 0.0,
    'pending_count'  => 0,
    'overdue_total'  => 0.0,
    'overdue_count'  => 0,
];
foreach ($payments as $p) {
    $st = strtoupper($p['status'] ?? '');
    $val = (float)($p['value'] ?? 0);
    if (in_array($st, ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH', 'PAID'], true)) {
        $finStats['received_total'] += $val;
        $finStats['received_count']++;
    } elseif ($st === 'OVERDUE') {
        $finStats['overdue_total'] += $val;
        $finStats['overdue_count']++;
    } elseif (in_array($st, ['PENDING', 'AWAITING_RISK_ANALYSIS'], true)) {
        $finStats['pending_total'] += $val;
        $finStats['pending_count']++;
    }
}

// 8. Documentos vinculados (Contratos, Propostas, Checklists)
$clientDocs = [];
try {
    if (!$hideContracts && pdfTableExists($pdo, 'project_contracts')) {
        $stmtDoc = $pdo->prepare("SELECT c.id, 'Contrato' as type_label, c.title, c.status, c.created_at, p.name as project_name FROM project_contracts c INNER JOIN projects p ON c.project_id = p.id WHERE p.client_id = ? ORDER BY c.created_at DESC");
        $stmtDoc->execute([$clientId]);
        $clientDocs = array_merge($clientDocs, $stmtDoc->fetchAll(PDO::FETCH_ASSOC));
    }
    if (!$hideProposals && pdfTableExists($pdo, 'project_proposals')) {
        $stmtDoc = $pdo->prepare("SELECT pr.id, 'Proposta' as type_label, pr.title, pr.status, pr.created_at, p.name as project_name FROM project_proposals pr INNER JOIN projects p ON pr.project_id = p.id WHERE p.client_id = ? ORDER BY pr.created_at DESC");
        $stmtDoc->execute([$clientId]);
        $clientDocs = array_merge($clientDocs, $stmtDoc->fetchAll(PDO::FETCH_ASSOC));
    }
    if (!$hideChecklists && pdfTableExists($pdo, 'project_checklists')) {
        $stmtDoc = $pdo->prepare("SELECT cl.id, 'Checklist' as type_label, cl.title, cl.status, cl.created_at, p.name as project_name FROM project_checklists cl INNER JOIN projects p ON cl.project_id = p.id WHERE p.client_id = ? ORDER BY cl.created_at DESC");
        $stmtDoc->execute([$clientId]);
        $clientDocs = array_merge($clientDocs, $stmtDoc->fetchAll(PDO::FETCH_ASSOC));
    }
} catch (Throwable $e) {}

// Formatação de Endereço Completo
$addressParts = [];
if (!empty($client['address'])) {
    $street = $client['address'];
    if (!empty($client['address_number'])) $street .= ', ' . $client['address_number'];
    if (!empty($client['complement'])) $street .= ' (' . $client['complement'] . ')';
    $addressParts[] = $street;
}
if (!empty($client['neighborhood'])) $addressParts[] = $client['neighborhood'];
$fullStreetAddress = !empty($addressParts) ? implode(' — ', $addressParts) : 'Não informado';

$cityState = [];
if (!empty($client['city'])) $cityState[] = $client['city'];
if (!empty($client['state'])) $cityState[] = $client['state'];
$fullCityState = !empty($cityState) ? implode(' / ', $cityState) : 'Não informado';

$tempoParceria = pdfTempoComoCliente($client['created_at'] ?? null);
$cleanFileName = 'Ficha_Cliente_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $client['name'] ?? ('ID_' . $clientId));

function formatBillingTypeLabel(string $type): string {
    $map = [
        'BOLETO'      => 'Boleto / PIX',
        'PIX'         => 'PIX',
        'PIX_DIRETO'  => 'PIX Direto',
        'CREDIT_CARD' => 'Cartão de Crédito',
        'DEBIT_CARD'  => 'Cartão de Débito',
        'TRANSFER'    => 'Transferência',
        'UNDEFINED'   => 'Link / Múltiplo',
    ];
    return $map[strtoupper($type)] ?? $type;
}

function formatPaymentStatusBadge(string $status): array {
    $st = strtoupper($status);
    if (in_array($st, ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH', 'PAID'], true)) {
        return ['label' => 'Pago / Recebido', 'bg' => '#dcfce7', 'text' => '#15803d', 'border' => '#bbf7d0'];
    }
    if ($st === 'OVERDUE') {
        return ['label' => 'Vencido', 'bg' => '#fee2e2', 'text' => '#b91c1c', 'border' => '#fecaca'];
    }
    if (in_array($st, ['PENDING', 'AWAITING_RISK_ANALYSIS'], true)) {
        return ['label' => 'Aguardando', 'bg' => '#fef9c3', 'text' => '#a16207', 'border' => '#fde047'];
    }
    if (in_array($st, ['REFUNDED', 'REFUND_REQUESTED'], true)) {
        return ['label' => 'Estornado', 'bg' => '#f3e8ff', 'text' => '#6b21a8', 'border' => '#e9d5ff'];
    }
    return ['label' => $status, 'bg' => '#f1f5f9', 'text' => '#475569', 'border' => '#e2e8f0'];
}

$effectiveSubVal = max((float)($client['current_subscription_value'] ?? 0), $totalMonthlyRecurrent);
$situacaoCliente = resolveClientSituacao($client['status'] ?? null, $effectiveSubVal, !empty($projects));
$effectivePaidDev = $totalPaidDevValue > 0 ? $totalPaidDevValue : min($totalDevValue, $finStats['received_total']);
$effectiveRemainingDev = max(0.0, $totalDevValue - $effectivePaidDev);

$situacaoStyles = [
    'subscription_active'    => ['bg' => '#dcfce7', 'text' => '#166534', 'border' => '#86efac'],
    'avulso'                 => ['bg' => '#dbeafe', 'text' => '#1e40af', 'border' => '#93c5fd'],
    'overdue'                => ['bg' => '#fee2e2', 'text' => '#991b1b', 'border' => '#fca5a5'],
    'suspended'              => ['bg' => '#ffedd5', 'text' => '#9a3412', 'border' => '#fdba74'],
    'subscription_cancelled' => ['bg' => '#f1f5f9', 'text' => '#475569', 'border' => '#cbd5e1'],
];
$sitStyle = $situacaoStyles[$situacaoCliente['key'] ?? ''] ?? $situacaoStyles['subscription_cancelled'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ficha Cadastral - <?= htmlspecialchars($client['name']) ?> | <?= htmlspecialchars($companyName) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    <style>
        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background-color: #0f172a;
            color: #1e293b;
            margin: 0;
            padding: 0;
        }
        .a4-sheet {
            width: 210mm;
            min-height: 297mm;
            margin: 84px auto 48px auto;
            background: #ffffff;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.5);
            border-radius: 12px;
            overflow: hidden;
            position: relative;
        }
        .section-card {
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            background: #ffffff;
            margin-bottom: 16px;
            page-break-inside: avoid;
            break-inside: avoid;
        }
        .section-header {
            background: linear-gradient(90deg, #f8fafc 0%, #f1f5f9 100%);
            border-bottom: 1px solid #e2e8f0;
            padding: 10px 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-radius: 9px 9px 0 0;
        }
        .section-title {
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: #0f172a;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .section-title i {
            color: #2563eb;
            font-size: 12px;
        }
        .data-grid {
            display: grid;
            grid-template-columns: repeat(12, 1fr);
            gap: 1px;
            background-color: #e2e8f0;
        }
        .data-cell {
            background-color: #ffffff;
            padding: 10px 14px;
        }
        .data-label {
            font-size: 9.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #64748b;
            margin-bottom: 3px;
            display: block;
        }
        .data-value {
            font-size: 12px;
            font-weight: 600;
            color: #0f172a;
            word-break: break-word;
        }
        table.pdf-table {
            width: 100%;
            border-collapse: collapse;
        }
        table.pdf-table th {
            background-color: #f8fafc;
            color: #475569;
            font-size: 9.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 8px 12px;
            text-align: left;
            border-bottom: 1px solid #e2e8f0;
        }
        table.pdf-table td {
            padding: 9px 12px;
            font-size: 11px;
            color: #1e293b;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: middle;
        }
        table.pdf-table tr:last-child td {
            border-bottom: none;
        }
        table.pdf-table tr {
            page-break-inside: avoid;
            break-inside: avoid;
        }
        @page {
            size: A4 portrait;
            margin: 8mm;
        }
        @media print {
            body {
                background: #ffffff !important;
            }
            .no-print {
                display: none !important;
            }
            .a4-sheet {
                width: 100% !important;
                min-height: auto !important;
                margin: 0 !important;
                box-shadow: none !important;
                border-radius: 0 !important;
            }
        }
    </style>
</head>
<body>

    <!-- Top Action Toolbar (Não sai na impressão) -->
    <div class="no-print fixed top-0 left-0 right-0 z-50 bg-slate-900/95 backdrop-blur border-b border-slate-800 px-4 py-3 shadow-xl">
        <div class="max-w-5xl mx-auto flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <a href="ficha_cliente.php?id=<?= (int)$clientId ?>" class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-200 text-xs font-semibold transition border border-slate-700">
                    <i class="fas fa-arrow-left"></i>
                    <span>Voltar à Ficha</span>
                </a>
                <div class="hidden sm:block">
                    <h1 class="text-sm font-bold text-white leading-tight">Visualização de Ficha Cadastral (A4 / PDF)</h1>
                    <p class="text-[11px] text-slate-400"><?= htmlspecialchars($client['name']) ?> • Código #<?= (int)$clientId ?></p>
                </div>
            </div>

            <!-- Filtros Rápidos de Seções para Impressão -->
            <div class="hidden lg:flex items-center gap-4 bg-slate-800/90 border border-slate-700 px-3.5 py-1.5 rounded-xl text-xs text-slate-300">
                <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Seções:</span>
                <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                    <input type="checkbox" checked onchange="togglePdfSection('sec-contatos', this.checked)" class="rounded text-blue-600 focus:ring-0">
                    <span>Contatos</span>
                </label>
                <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                    <input type="checkbox" checked onchange="togglePdfSection('sec-projetos', this.checked)" class="rounded text-blue-600 focus:ring-0">
                    <span>Projetos</span>
                </label>
                <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                    <input type="checkbox" checked onchange="togglePdfSection('sec-financeiro', this.checked)" class="rounded text-blue-600 focus:ring-0">
                    <span>Financeiro</span>
                </label>
                <?php if (!empty($clientDocs)): ?>
                <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                    <input type="checkbox" checked onchange="togglePdfSection('sec-documentos', this.checked)" class="rounded text-blue-600 focus:ring-0">
                    <span>Documentos</span>
                </label>
                <?php endif; ?>
            </div>

            <div class="flex items-center gap-2">
                <button id="btnDownloadPdf" onclick="baixarPdfDireto()" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 active:bg-emerald-700 text-white text-xs font-bold flex items-center gap-2 shadow-lg shadow-emerald-900/30 transition">
                    <i class="fas fa-file-arrow-down"></i>
                    <span>Baixar PDF</span>
                </button>
                <button onclick="window.print()" class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 active:bg-blue-700 text-white text-xs font-bold flex items-center gap-2 shadow-lg shadow-blue-900/30 transition">
                    <i class="fas fa-print"></i>
                    <span>Imprimir / Salvar PDF</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Folha A4 Diagramada -->
    <div id="ficha-pdf-container" class="a4-sheet">
        
        <!-- CABEÇALHO EXECUTIVO 3 PIXEL -->
        <div style="background: linear-gradient(135deg, #0a192f 0%, #1e3a8a 60%, #2563eb 100%); padding: 24px 28px; color: #ffffff;">
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 20px;">
                <!-- Logo + Dados da Agência -->
                <div style="display: flex; align-items: center; gap: 16px;">
                    <div style="background: #ffffff; padding: 8px 14px; border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.18); display: flex; align-items: center; justify-content: center;">
                        <img src="<?= htmlspecialchars($companyLogo) ?>" alt="<?= htmlspecialchars($companyName) ?>" style="height: 36px; width: auto; object-fit: contain; display: block;" crossorigin="anonymous">
                    </div>
                    <div>
                        <div style="font-size: 14px; font-weight: 800; letter-spacing: -0.01em; color: #ffffff;"><?= htmlspecialchars($companyName) ?></div>
                        <div style="font-size: 10.5px; color: #bfdbfe; margin-top: 2px;">
                            <?= htmlspecialchars($companyEmail) ?>
                            <?php if (!empty($companyPhone)): ?> • <?= htmlspecialchars($companyPhone) ?><?php endif; ?>
                            <?php if (!empty($companyCnpj)): ?> • CNPJ: <?= htmlspecialchars($companyCnpj) ?><?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Selo do Documento -->
                <div style="text-align: right;">
                    <div style="display: inline-block; background: rgba(255,255,255,0.14); border: 1px solid rgba(255,255,255,0.25); padding: 4px 10px; border-radius: 999px; font-size: 9.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: #e0f2fe; margin-bottom: 5px;">
                        Dossiê Cadastral & Financeiro
                    </div>
                    <div style="font-size: 16px; font-weight: 800; color: #ffffff; letter-spacing: -0.02em;">
                        FICHA DO CLIENTE #<?= str_pad((string)$clientId, 4, '0', STR_PAD_LEFT) ?>
                    </div>
                    <div style="font-size: 10px; color: #93c5fd; margin-top: 2px;">
                        Emitido em <?= date('d/m/Y \à\s H:i') ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- CONTEÚDO INTERNO DA FICHA -->
        <div style="padding: 22px 28px 28px 28px;">

            <!-- FAIXA DE DESTAQUE DO CLIENTE (HERO PROFILE) -->
            <div style="background: linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%); border: 1px solid #cbd5e1; border-radius: 12px; padding: 16px 20px; margin-bottom: 18px; display: flex; align-items: center; justify-content: space-between; gap: 16px;">
                <div style="display: flex; align-items: center; gap: 14px; min-width: 0;">
                    <?php if (!empty($client['logo_url']) && file_exists(__DIR__ . '/' . $client['logo_url'])): ?>
                        <img src="<?= htmlspecialchars($client['logo_url']) ?>" alt="Logo Cliente" style="width: 54px; height: 54px; border-radius: 12px; object-fit: contain; background: #ffffff; border: 1px solid #e2e8f0; padding: 4px; flex-shrink: 0;">
                    <?php else: ?>
                        <div style="width: 52px; height: 52px; border-radius: 12px; background: linear-gradient(135deg, #1e40af, #3b82f6); color: #ffffff; display: flex; align-items: center; justify-content: center; font-size: 20px; font-weight: 800; flex-shrink: 0;">
                            <?= htmlspecialchars(mb_strtoupper(mb_substr(trim($client['name'] ?? 'C'), 0, 1, 'UTF-8'), 'UTF-8')) ?>
                        </div>
                    <?php endif; ?>

                    <div style="min-width: 0;">
                        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                            <h2 style="font-size: 18px; font-weight: 800; color: #0f172a; margin: 0; letter-spacing: -0.02em;">
                                <?= htmlspecialchars($client['name']) ?>
                            </h2>
                            <span style="padding: 2px 8px; border-radius: 6px; font-size: 10px; font-weight: 700; background: <?= $personType === 'PJ' ? '#f3e8ff' : '#dbeafe' ?>; color: <?= $personType === 'PJ' ? '#6b21a8' : '#1e40af' ?>; border: 1px solid <?= $personType === 'PJ' ? '#d8b4fe' : '#93c5fd' ?>;">
                                <?= htmlspecialchars($personType) ?> • <?= htmlspecialchars($personTypeLabel) ?>
                            </span>
                        </div>
                        <div style="font-size: 11px; color: #475569; margin-top: 4px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
                            <span><i class="far fa-calendar-check" style="color: #2563eb; margin-right: 4px;"></i>Cliente desde <strong><?= !empty($client['created_at']) ? date('d/m/Y', strtotime($client['created_at'])) : '-' ?></strong><?= $tempoParceria ? " ({$tempoParceria})" : '' ?></span>
                            <span>•</span>
                            <span><i class="far fa-user-circle" style="color: #2563eb; margin-right: 4px;"></i>Gerente: <strong><?= htmlspecialchars($managerName) ?></strong></span>
                        </div>
                    </div>
                </div>

                <!-- Badge de Situação Atual -->
                <div style="text-align: right; flex-shrink: 0;">
                    <div style="font-size: 9px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #64748b; margin-bottom: 4px;">Situação da Conta</div>
                    <span style="display: inline-block; padding: 5px 12px; border-radius: 999px; font-size: 11px; font-weight: 800; background: <?= $sitStyle['bg'] ?>; color: <?= $sitStyle['text'] ?>; border: 1px solid <?= $sitStyle['border'] ?>;">
                        <?= htmlspecialchars($situacaoCliente['label'] ?? 'Ativo') ?>
                    </span>
                </div>
            </div>

            <!-- SEÇÃO 1: DADOS CADASTRAIS, CONTATO E ENDEREÇO -->
            <div class="section-card">
                <div class="section-header">
                    <div class="section-title">
                        <i class="fas fa-id-card"></i>
                        <span>1. Dados Cadastrais & Endereço</span>
                    </div>
                    <span style="font-size: 10px; color: #64748b; font-weight: 600;">
                        <?= $personType === 'PJ' ? 'Razão Social / CNPJ' : 'Dados Pessoais / CPF' ?>
                    </span>
                </div>
                <div class="data-grid">
                    <div class="data-cell" style="grid-column: span 5;">
                        <span class="data-label"><?= $personType === 'PJ' ? 'Razão Social / Nome Empresarial' : 'Nome Completo' ?></span>
                        <div class="data-value"><?= htmlspecialchars($client['name'] ?: 'Não informado') ?></div>
                    </div>
                    <div class="data-cell" style="grid-column: span 3;">
                        <span class="data-label"><?= $personType === 'PJ' ? 'CNPJ' : 'CPF / Documento' ?></span>
                        <div class="data-value" style="font-family: monospace; font-size: 12.5px;"><?= htmlspecialchars($client['cpf_cnpj'] ?: 'Não informado') ?></div>
                    </div>
                    <div class="data-cell" style="grid-column: span 4;">
                        <span class="data-label">E-mail Principal</span>
                        <div class="data-value"><?= htmlspecialchars($client['email'] ?: 'Não informado') ?></div>
                    </div>

                    <div class="data-cell" style="grid-column: span 3;">
                        <span class="data-label">Celular / WhatsApp</span>
                        <div class="data-value"><?= htmlspecialchars($client['mobile_phone'] ?: ($client['phone'] ?: 'Não informado')) ?></div>
                    </div>
                    <div class="data-cell" style="grid-column: span 3;">
                        <span class="data-label">Telefone Fixo</span>
                        <div class="data-value"><?= htmlspecialchars($client['phone'] ?: '—') ?></div>
                    </div>
                    <div class="data-cell" style="grid-column: span 6;">
                        <span class="data-label">Logradouro / Endereço</span>
                        <div class="data-value"><?= htmlspecialchars($fullStreetAddress) ?></div>
                    </div>

                    <div class="data-cell" style="grid-column: span 4;">
                        <span class="data-label">Cidade / UF</span>
                        <div class="data-value"><?= htmlspecialchars($fullCityState) ?></div>
                    </div>
                    <div class="data-cell" style="grid-column: span 2;">
                        <span class="data-label">CEP</span>
                        <div class="data-value"><?= htmlspecialchars($client['postal_code'] ?: '—') ?></div>
                    </div>
                    <div class="data-cell" style="grid-column: span 3;">
                        <span class="data-label">ID Asaas Principal</span>
                        <div class="data-value" style="font-family: monospace; font-size: 11px;"><?= htmlspecialchars($asaasCustomerId ?: 'Não vinculado') ?></div>
                    </div>
                    <div class="data-cell" style="grid-column: span 3;">
                        <span class="data-label">Conta WHM / Hospedagem</span>
                        <div class="data-value" style="font-family: monospace; font-size: 11px;"><?= htmlspecialchars($client['whm_account_ref'] ?? $client['whm_account'] ?? 'Não vinculado') ?></div>
                    </div>

                    <?php if (isset($client['requires_nfe'])): ?>
                    <div class="data-cell" style="grid-column: span 4;">
                        <span class="data-label">Emissão Automática de NFS-e</span>
                        <div class="data-value">
                            <?php if (!empty($client['requires_nfe'])): ?>
                                <span style="color: #15803d; font-weight: 700;">Sim (Ativa)</span>
                                <span style="font-size: 10.5px; color: #475569;"> • <?= ($client['nfe_trigger'] ?? 'on_payment') === 'on_creation' ? 'Ao gerar fatura' : 'Ao confirmar pagamento' ?></span>
                            <?php else: ?>
                                <span style="color: #64748b;">Não configurada</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="data-cell" style="grid-column: span 8;">
                        <span class="data-label">Descrição Fiscal Padrão (NFS-e) / Pasta Google Drive</span>
                        <div class="data-value" style="font-size: 11px; color: #334155;">
                            <?= !empty($client['nfe_service_description']) ? htmlspecialchars($client['nfe_service_description']) : 'Descrição padrão do sistema' ?>
                            <?php if (!empty($client['drive_folder_url'])): ?>
                                <span style="color: #2563eb; margin-left: 8px;">[Drive Vinculado]</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- SEÇÃO 2: CONTATOS E USUÁRIOS VINCULADOS -->
            <div id="sec-contatos" class="section-card">
                <div class="section-header">
                    <div class="section-title">
                        <i class="fas fa-users"></i>
                        <span>2. Contatos & Acessos ao Painel (<?= count($clientUsers) ?>)</span>
                    </div>
                    <span style="font-size: 10px; color: #64748b; font-weight: 600;">Usuários habilitados na conta do cliente</span>
                </div>
                <?php if (empty($clientUsers)): ?>
                    <div style="padding: 14px 16px; font-size: 11px; color: #64748b;">Nenhum usuário adicional vinculado.</div>
                <?php else: ?>
                    <table class="pdf-table">
                        <thead>
                            <tr>
                                <th>Nome do Contato</th>
                                <th>Cargo / Perfil</th>
                                <th>E-mail de Acesso</th>
                                <th>Telefone / WhatsApp</th>
                                <th style="text-align: center;">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($clientUsers as $u): ?>
                                <tr>
                                    <td style="font-weight: 700; color: #0f172a;">
                                        <?= htmlspecialchars($u['name']) ?>
                                        <?php if (!empty($u['is_primary'])): ?>
                                            <span style="margin-left: 6px; padding: 1px 6px; border-radius: 4px; font-size: 9px; font-weight: 700; background: #dbeafe; color: #1e40af;">Principal</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars(ucfirst($u['role'] ?? 'Contato')) ?></td>
                                    <td><?= htmlspecialchars($u['email'] ?: '—') ?></td>
                                    <td><?= htmlspecialchars($u['mobile_phone'] ?: ($u['phone'] ?: '—')) ?></td>
                                    <td style="text-align: center;">
                                        <?php if (!empty($u['is_active'])): ?>
                                            <span style="padding: 2px 8px; border-radius: 999px; font-size: 9.5px; font-weight: 700; background: #dcfce7; color: #15803d;">Ativo</span>
                                        <?php else: ?>
                                            <span style="padding: 2px 8px; border-radius: 999px; font-size: 9.5px; font-weight: 700; background: #fee2e2; color: #b91c1c;">Inativo</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <!-- SEÇÃO 3: PROJETOS DO CLIENTE & RECORRÊNCIA -->
            <div id="sec-projetos" class="section-card">
                <div class="section-header">
                    <div class="section-title">
                        <i class="fas fa-laptop-code"></i>
                        <span>3. Projetos Contratados & Recorrência (<?= count($projects) ?>)</span>
                    </div>
                    <span style="font-size: 10px; color: #64748b; font-weight: 600;">
                        <?= $activeProjectsCount ?> ativo(s) de <?= count($projects) ?> projeto(s)
                    </span>
                </div>

                <?php if (!$hideClientValues): ?>
                <!-- Mini KPIs de Projetos & Investimento -->
                <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; padding: 12px 14px; background: #f8fafc; border-bottom: 1px solid #e2e8f0;">
                    <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 12px;">
                        <div style="font-size: 9px; font-weight: 700; text-transform: uppercase; color: #64748b;">Desenvolvimento (Avulso)</div>
                        <div style="font-size: 14px; font-weight: 800; color: #0f172a; margin-top: 2px;">R$ <?= number_format($totalDevValue, 2, ',', '.') ?></div>
                    </div>
                    <div style="background: #ffffff; border: 1px solid #93c5fd; border-radius: 8px; padding: 8px 12px;">
                        <div style="font-size: 9px; font-weight: 700; text-transform: uppercase; color: #1d4ed8;">Recorrência Mensal Ativa</div>
                        <div style="font-size: 14px; font-weight: 800; color: #1e40af; margin-top: 2px;">R$ <?= number_format($totalMonthlyRecurrent, 2, ',', '.') ?><span style="font-size: 10px; font-weight: 600; color: #64748b;">/mês</span></div>
                    </div>
                    <div style="background: #ffffff; border: 1px solid #bbf7d0; border-radius: 8px; padding: 8px 12px;">
                        <div style="font-size: 9px; font-weight: 700; text-transform: uppercase; color: #15803d;">Total Já Pago (Investido)</div>
                        <div style="font-size: 14px; font-weight: 800; color: #15803d; margin-top: 2px;">R$ <?= number_format($finStats['received_total'], 2, ',', '.') ?><span style="font-size: 9.5px; font-weight: 600; color: #166534;"> (<?= (int)$finStats['received_count'] ?>x)</span></div>
                    </div>
                    <div style="background: #ffffff; border: 1px solid <?= $effectiveRemainingDev > 0 ? '#fde047' : '#e2e8f0' ?>; border-radius: 8px; padding: 8px 12px;">
                        <div style="font-size: 9px; font-weight: 700; text-transform: uppercase; color: #a16207;">Saldo Restante (Projetos)</div>
                        <div style="font-size: 14px; font-weight: 800; color: <?= $effectiveRemainingDev > 0 ? '#b45309' : '#64748b' ?>; margin-top: 2px;">R$ <?= number_format($effectiveRemainingDev, 2, ',', '.') ?></div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (empty($projects)): ?>
                    <div style="padding: 16px; font-size: 11px; color: #64748b; text-align: center;">Nenhum projeto cadastrado para este cliente.</div>
                <?php else: ?>
                    <table class="pdf-table">
                        <thead>
                            <tr>
                                <th>Projeto / Domínio</th>
                                <th>Tipo</th>
                                <th>Plano / Cobrança</th>
                                <?php if (!$hideClientValues): ?>
                                    <th style="text-align: right;">Valor Projeto (Avulso)</th>
                                    <th style="text-align: right;">Recorrência</th>
                                <?php endif; ?>
                                <th style="text-align: center;">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($projects as $proj): ?>
                                <?php
                                $pStatus = strtolower($proj['status'] ?? 'active');
                                $pStatusLabel = 'Ativo';
                                $pStatusBg = '#dcfce7';
                                $pStatusText = '#15803d';
                                if ($pStatus === 'suspended') {
                                    $pStatusLabel = 'Suspenso';
                                    $pStatusBg = '#ffedd5';
                                    $pStatusText = '#c2410c';
                                } elseif ($pStatus === 'inactive' || $pStatus === 'cancelled') {
                                    $pStatusLabel = 'Inativo';
                                    $pStatusBg = '#f1f5f9';
                                    $pStatusText = '#475569';
                                }

                                $planLabel = 'Sem Recorrência';
                                if (($proj['billing_mode'] ?? '') === 'PLAN' && !empty($proj['plan_name'])) {
                                    $planLabel = $proj['plan_name'];
                                } elseif (($proj['billing_mode'] ?? '') === 'MANUAL' && ($proj['monthly_value'] ?? 0) > 0) {
                                    $planLabel = 'Recorrência Personalizada';
                                }
                                ?>
                                <tr>
                                    <td>
                                        <div style="font-weight: 700; color: #0f172a;"><?= htmlspecialchars($proj['name']) ?></div>
                                        <?php if (!empty($proj['domain'])): ?>
                                            <div style="font-size: 10px; color: #2563eb;"><?= htmlspecialchars($proj['domain']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($proj['project_type'] ?: 'Geral') ?></td>
                                    <td>
                                        <div style="font-weight: 600;"><?= htmlspecialchars($planLabel) ?></div>
                                        <?php if (!empty($proj['next_billing_date'])): ?>
                                            <div style="font-size: 9.5px; color: #64748b;">Próx. venc: <?= date('d/m/Y', strtotime($proj['next_billing_date'])) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <?php if (!$hideClientValues): ?>
                                        <td style="text-align: right;">
                                            <?php if (($proj['development_value'] ?? 0) > 0): ?>
                                                <div style="font-weight: 700; color: #0f172a;">R$ <?= number_format((float)$proj['development_value'], 2, ',', '.') ?></div>
                                                <div style="font-size: 9.5px; color: <?= ($proj['remaining_amount'] ?? 0) > 0 ? '#b45309' : '#15803d' ?>;">
                                                    Pago: R$ <?= number_format((float)$proj['paid_amount'], 2, ',', '.') ?>
                                                </div>
                                            <?php else: ?>
                                                <span style="color: #94a3b8;">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="text-align: right; font-weight: 700; color: #1e40af;">
                                            <?php if (($proj['monthly_value'] ?? 0) > 0): ?>
                                                R$ <?= number_format((float)$proj['monthly_value'], 2, ',', '.') ?>/mês
                                            <?php else: ?>
                                                <span style="color: #94a3b8; font-weight: 500;">Isento / Avulso</span>
                                            <?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                    <td style="text-align: center;">
                                        <span style="padding: 2px 8px; border-radius: 999px; font-size: 9.5px; font-weight: 700; background: <?= $pStatusBg ?>; color: <?= $pStatusText ?>;">
                                            <?= htmlspecialchars($pStatusLabel) ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <!-- SEÇÃO 4: RESUMO FINANCEIRO CONSOLIDADO -->
            <?php if (!$hideClientValues && !$hidePaymentHistory): ?>
            <div id="sec-financeiro" class="section-card">
                <div class="section-header">
                    <div class="section-title">
                        <i class="fas fa-file-invoice-dollar"></i>
                        <span>4. Resumo Financeiro Consolidado</span>
                    </div>
                    <span style="font-size: 10px; color: #64748b; font-weight: 600;">
                        Total de <?= count($payments) ?> cobrança(s) registrada(s)
                    </span>
                </div>

                <!-- Mini KPIs Financeiros -->
                <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; padding: 12px 14px; background: #f8fafc; border-radius: 0 0 9px 9px;">
                    <div style="background: #ffffff; border: 1px solid #bbf7d0; border-radius: 8px; padding: 8px 12px; display: flex; align-items: center; justify-content: space-between;">
                        <div>
                            <div style="font-size: 9px; font-weight: 700; text-transform: uppercase; color: #15803d;">Total Recebido / Confirmado</div>
                            <div style="font-size: 14px; font-weight: 800; color: #15803d; margin-top: 2px;">R$ <?= number_format($finStats['received_total'], 2, ',', '.') ?></div>
                        </div>
                        <span style="font-size: 10px; font-weight: 700; background: #dcfce7; color: #15803d; padding: 2px 8px; border-radius: 999px;"><?= $finStats['received_count'] ?> fatura(s)</span>
                    </div>
                    <div style="background: #ffffff; border: 1px solid #fde047; border-radius: 8px; padding: 8px 12px; display: flex; align-items: center; justify-content: space-between;">
                        <div>
                            <div style="font-size: 9px; font-weight: 700; text-transform: uppercase; color: #a16207;">Aguardando Pagamento</div>
                            <div style="font-size: 14px; font-weight: 800; color: #a16207; margin-top: 2px;">R$ <?= number_format($finStats['pending_total'], 2, ',', '.') ?></div>
                        </div>
                        <span style="font-size: 10px; font-weight: 700; background: #fef9c3; color: #a16207; padding: 2px 8px; border-radius: 999px;"><?= $finStats['pending_count'] ?> fatura(s)</span>
                    </div>
                    <div style="background: #ffffff; border: 1px solid <?= $finStats['overdue_count'] > 0 ? '#fca5a5' : '#e2e8f0' ?>; border-radius: 8px; padding: 8px 12px; display: flex; align-items: center; justify-content: space-between;">
                        <div>
                            <div style="font-size: 9px; font-weight: 700; text-transform: uppercase; color: <?= $finStats['overdue_count'] > 0 ? '#b91c1c' : '#64748b' ?>;">Vencido / Em Atraso</div>
                            <div style="font-size: 14px; font-weight: 800; color: <?= $finStats['overdue_count'] > 0 ? '#b91c1c' : '#64748b' ?>; margin-top: 2px;">R$ <?= number_format($finStats['overdue_total'], 2, ',', '.') ?></div>
                        </div>
                        <span style="font-size: 10px; font-weight: 700; background: <?= $finStats['overdue_count'] > 0 ? '#fee2e2' : '#f1f5f9' ?>; color: <?= $finStats['overdue_count'] > 0 ? '#b91c1c' : '#64748b' ?>; padding: 2px 8px; border-radius: 999px;"><?= $finStats['overdue_count'] ?> fatura(s)</span>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- SEÇÃO 5: DOCUMENTOS VINCULADOS (SE HOUVER) -->
            <?php if (!empty($clientDocs)): ?>
            <div id="sec-documentos" class="section-card">
                <div class="section-header">
                    <div class="section-title">
                        <i class="fas fa-file-signature"></i>
                        <span>5. Contratos, Propostas e Checklists (<?= count($clientDocs) ?>)</span>
                    </div>
                    <span style="font-size: 10px; color: #64748b; font-weight: 600;">Documentos emitidos no CRM</span>
                </div>
                <table class="pdf-table">
                    <thead>
                        <tr>
                            <th>Tipo</th>
                            <th>Título do Documento</th>
                            <th>Projeto Vinculado</th>
                            <th>Data de Emissão</th>
                            <th style="text-align: center;">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($clientDocs as $doc): ?>
                            <tr>
                                <td style="font-weight: 700; color: #1e40af;"><?= htmlspecialchars($doc['type_label']) ?></td>
                                <td style="font-weight: 600; color: #0f172a;"><?= htmlspecialchars($doc['title']) ?></td>
                                <td><?= htmlspecialchars($doc['project_name'] ?? '—') ?></td>
                                <td><?= !empty($doc['created_at']) ? date('d/m/Y', strtotime($doc['created_at'])) : '—' ?></td>
                                <td style="text-align: center; font-weight: 600; font-size: 10px; text-transform: uppercase;">
                                    <?= htmlspecialchars($doc['status'] ?? 'Emitido') ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

            <!-- RODAPÉ INSTITUCIONAL -->
            <div style="margin-top: 22px; padding-top: 14px; border-top: 2px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between; font-size: 10px; color: #64748b;">
                <div>
                    <strong style="color: #0f172a;"><?= htmlspecialchars($companyName) ?></strong> • Documento gerado eletronicamente pelo Painel CRM 3 Pixel.
                </div>
                <div style="text-align: right;">
                    Ficha #<?= (int)$clientId ?> • Emitido por <?= htmlspecialchars($_SESSION['user_name'] ?? 'Administrador') ?> em <?= date('d/m/Y H:i') ?>
                </div>
            </div>

        </div>
    </div>

    <script>
        function togglePdfSection(sectionId, visible) {
            const el = document.getElementById(sectionId);
            if (el) {
                el.style.display = visible ? '' : 'none';
            }
        }

        function baixarPdfDireto() {
            const btn = document.getElementById('btnDownloadPdf');
            const originalHtml = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i><span>Gerando PDF...</span>';

            const element = document.getElementById('ficha-pdf-container');
            const opt = {
                margin:       [6, 6, 6, 6],
                filename:     <?= json_encode($cleanFileName . '.pdf') ?>,
                image:        { type: 'jpeg', quality: 0.98 },
                html2canvas:  { scale: 2, useCORS: true, logging: false, scrollY: 0 },
                jsPDF:        { unit: 'mm', format: 'a4', orientation: 'portrait' },
                pagebreak:    { mode: ['avoid-all', 'css', 'legacy'] }
            };

            html2pdf().set(opt).from(element).save().then(() => {
                btn.disabled = false;
                btn.innerHTML = originalHtml;
            }).catch(() => {
                btn.disabled = false;
                btn.innerHTML = originalHtml;
                window.print();
            });
        }

        <?php if (!empty($_GET['autoprint'])): ?>
        window.addEventListener('load', function() {
            setTimeout(function() { window.print(); }, 400);
        });
        <?php endif; ?>
    </script>
</body>
</html>
