<?php
// API DE PAGAMENTOS E CHECKOUT (PRODUÇÃO - ASAAS V3)
header('Content-Type: application/json; charset=utf-8');
session_start();

// 1. Segurança e Sessão
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Sessão expirada.']);
    exit;
}

// 1.1 Bloqueio para usuários com perfil de Produção / Suporte / Técnico (sem permissão financeira)
$clientRole = strtolower(trim($_SESSION['client_role'] ?? ''));
if (empty($clientRole) && !empty($_SESSION['user_id']) && ($_SESSION['role'] ?? '') === 'client') {
    try {
        require_once __DIR__ . '/config/database.php';
        $pdoCheck = Database::getInstance()->getConnection();
        $stmtCu = $pdoCheck->prepare("SELECT role FROM client_users WHERE id = ? LIMIT 1");
        $stmtCu->execute([$_SESSION['user_id']]);
        $clientRole = strtolower(trim((string)$stmtCu->fetchColumn()));
    } catch (Exception $eR) {}
}

$isProducao = (strpos($clientRole, 'prod') !== false || strpos($clientRole, 'suport') !== false || strpos($clientRole, 'ti') !== false || strpos($clientRole, 'tecnic') !== false || strpos($clientRole, 'operac') !== false || strpos($clientRole, 'desenv') !== false);

if ($isProducao) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Acesso negado: seu usuário não possui permissão para acessar o módulo financeiro.']);
    exit;
}

require_once __DIR__ . '/config/database.php';

// 2. Carregar API Key (Produção)
$envFile = __DIR__ . '/.env';
$apiKey = '';
if (file_exists($envFile)) {
    $envContent = file_get_contents($envFile);
    if (preg_match('/ASAAS_API_KEY=(.*)/', $envContent, $matches)) {
        $apiKey = trim($matches[1]);
    }
}

if (empty($apiKey)) {
    echo json_encode(['success' => false, 'message' => 'Erro Crítico: Chave de API de Produção não configurada no servidor.']);
    exit;
}

// Helper para chamadas CURL
function asaasRequest($endpoint, $method, $data, $apiKey) {
    $ch = curl_init('https://www.asaas.com/api/v3' . $endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'access_token: ' . $apiKey,
        'Content-Type: application/json'
    ]);
    if ($data) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    }
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $httpCode, 'body' => json_decode($response, true)];
}

$input = json_decode(file_get_contents('php://input'), true);
$action = $_GET['action'] ?? '';

// --- PROCESSAR PAGAMENTO CARTÃO ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'process_card') {
    
    // Validar Inputs do Form
    $cardName = $input['cardName'] ?? '';
    $cardNumber = str_replace(' ', '', $input['cardNumber'] ?? '');
    $expiry = $input['expiry'] ?? ''; 
    $cvv = $input['cvv'] ?? '';
    $isRecurrent = $input['recurrence'] ?? false;
    $amount = floatval($input['amount'] ?? 0);
    
    if (empty($cardNumber) || empty($cvv) || $amount <= 0) {
        echo json_encode(['success' => false, 'message' => 'Dados inválidos. Verifique o cartão e o valor.']);
        exit;
    }

    try {
        $pdo = Database::getInstance()->getConnection();
        
        // 1. Buscar Dados Completos do Cliente Local
        $client = null;
        if (!empty($_SESSION['client_id'])) {
            $stmt = $pdo->prepare("SELECT * FROM clients WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$_SESSION['client_id']]);
            $client = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        if (!$client && isset($_SESSION['user_id'])) {
            try {
                $stmtCu = $pdo->prepare("SELECT client_id FROM client_users WHERE id = ?");
                $stmtCu->execute([$_SESSION['user_id']]);
                $cId = $stmtCu->fetchColumn();
                if ($cId) {
                    $stmt = $pdo->prepare("SELECT * FROM clients WHERE id = ? LIMIT 1");
                    $stmt->execute([(int)$cId]);
                    $client = $stmt->fetch(PDO::FETCH_ASSOC);
                }
            } catch (Throwable $eCu) {}
        }
        if (!$client && isset($_SESSION['user_id'])) {
            $stmt = $pdo->prepare("SELECT * FROM clients WHERE user_id = ? LIMIT 1");
            $stmt->execute([$_SESSION['user_id']]);
            $client = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$client) {
            echo json_encode(['success' => false, 'message' => 'Cliente não encontrado no banco de dados.']);
            exit;
        }

        // 2. Verificar ou Criar Cliente no Asaas
        $asaasId = $client['asaas_customer_id'] ?? null;

        if (empty($asaasId)) {
            // Cliente novo no Asaas -> CRIAR
            $newCustomerData = [
                'name' => $client['name'],
                'cpfCnpj' => $client['cpf_cnpj'] ?? $client['document'] ?? '00000000000',
                'email' => $client['email'] ?? $_SESSION['email'] ?? 'pagamento@cliente.com',
                'mobilePhone' => $client['phone'] ?? $client['whatsapp'] ?? null
            ];

            $resCreate = asaasRequest('/customers', 'POST', $newCustomerData, $apiKey);
            
            if ($resCreate['code'] === 200) {
                $asaasId = $resCreate['body']['id'];
                // Salvar ID no banco para futuras transações
                $update = $pdo->prepare("UPDATE clients SET asaas_customer_id = ? WHERE id = ?");
                $update->execute([$asaasId, $client['id']]);
            } else {
                $err = $resCreate['body']['errors'][0]['description'] ?? 'Erro desconhecido ao cadastrar cliente.';
                echo json_encode(['success' => false, 'message' => 'Erro ao criar cadastro Asaas: ' . $err]);
                exit;
            }
        }

        // 3. Preparar Dados do Cartão
        $parts = explode('/', $expiry); // MM/AA
        $expiryMonth = $parts[0] ?? '';
        $expiryYear = '20' . ($parts[1] ?? '');

        $payload = [
            'customer' => $asaasId,
            'billingType' => 'CREDIT_CARD',
            'value' => $amount,
            'dueDate' => date('Y-m-d'),
            'creditCard' => [
                'holderName' => $cardName,
                'number' => $cardNumber,
                'expiryMonth' => $expiryMonth,
                'expiryYear' => $expiryYear,
                'ccv' => $cvv
            ],
            'creditCardHolderInfo' => [
                'name' => $cardName,
                'email' => $client['email'] ?? 'email@exemplo.com',
                'cpfCnpj' => $client['cpf_cnpj'] ?? '00000000000',
                'postalCode' => '30000000', // Padrão se vazio
                'addressNumber' => '0',
                'phone' => $client['phone'] ?? '11999999999'
            ],
            'remoteIp' => $_SERVER['REMOTE_ADDR']
        ];

        // 4. Enviar Pagamento ou Assinatura
        $endpoint = '/payments';
        if ($isRecurrent) {
            $endpoint = '/subscriptions';
            $payload['cycle'] = 'MONTHLY';
            $payload['nextDueDate'] = date('Y-m-d');
        }

        $resPay = asaasRequest($endpoint, 'POST', $payload, $apiKey);

        if ($resPay['code'] === 200) {
            // Sucesso!
            echo json_encode([
                'success' => true, 
                'message' => $isRecurrent ? 'Assinatura ativada com sucesso!' : 'Pagamento aprovado!',
                'data' => $resPay['body']
            ]);
        } else {
            // Erro do Asaas (Ex: Cartão recusado)
            $msg = $resPay['body']['errors'][0]['description'] ?? 'Transação recusada pela operadora.';
            echo json_encode(['success' => false, 'message' => $msg]);
        }

    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Erro interno: ' . $e->getMessage()]);
    }
} 

// --- BUSCAR DADOS DE PAGAMENTO REAL (PIX/BOLETO) ---
elseif ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'get_pending_info') {
    try {
        $pdo = Database::getInstance()->getConnection();
        require_once __DIR__ . '/helpers/client_alias_helper.php';
        
        $clientId = !empty($_GET['client_id']) ? (int)$_GET['client_id'] : 0;
        if (!$clientId && !empty($_SESSION['client_id'])) {
            $clientId = (int)$_SESSION['client_id'];
        }
        if (!$clientId && isset($_SESSION['user_id'])) {
            try {
                $stmtCu = $pdo->prepare("SELECT client_id FROM client_users WHERE id = ?");
                $stmtCu->execute([$_SESSION['user_id']]);
                $cId = $stmtCu->fetchColumn();
                if ($cId) {
                    $clientId = (int)$cId;
                }
            } catch (Throwable $eCu) {}
        }
        if (!$clientId && isset($_SESSION['user_id'])) {
            $stmt = $pdo->prepare("SELECT id, merged_into_client_id FROM clients WHERE user_id = ? LIMIT 1");
            $stmt->execute([$_SESSION['user_id']]);
            $rowC = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($rowC) {
                $clientId = !empty($rowC['merged_into_client_id']) ? (int)$rowC['merged_into_client_id'] : (int)$rowC['id'];
            }
        }

        $clientAccounts = $clientId ? getClientAsaasIds($pdo, $clientId) : [];
        if (empty($clientAccounts)) {
            echo json_encode(['success' => false, 'message' => 'Cliente sem contas Asaas cadastradas.']);
            exit;
        }

        // Buscar cobrança pendente mais próxima do vencimento em todas as contas
        $foundPayment = null;
        foreach ($clientAccounts as $cusId => $accountLabel) {
            $endpoint = "/payments?customer={$cusId}&status=PENDING,OVERDUE&limit=1&sort=dueDate&order=asc";
            $res = asaasRequest($endpoint, 'GET', null, $apiKey);
            if ($res['code'] === 200 && !empty($res['body']['data'])) {
                $cand = $res['body']['data'][0];
                if (!$foundPayment || strcmp($cand['dueDate'] ?? '', $foundPayment['dueDate'] ?? '') < 0) {
                    $foundPayment = $cand;
                }
            }
        }

        if ($foundPayment) {
            $id = $foundPayment['id'];
            
            // 3. Buscar Código Pix e Boleto
            $pixData = asaasRequest("/payments/{$id}/pixQrCode", 'GET', null, $apiKey);
            $boletoData = asaasRequest("/payments/{$id}/identificationField", 'GET', null, $apiKey);

            echo json_encode([
                'success' => true,
                'amount' => $foundPayment['value'],
                'due_date' => $foundPayment['dueDate'],
                'invoice_url' => $foundPayment['bankSlipUrl'] ?? $foundPayment['invoiceUrl'],
                'boleto_code' => $boletoData['body']['identificationField'] ?? null,
                'pix_copy_paste' => $pixData['body']['payload'] ?? null,
                'pix_encoded_image' => $pixData['body']['encodedImage'] ?? null 
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Nenhuma cobrança pendente encontrada.']);
        }

    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Erro ao buscar cobrança: ' . $e->getMessage()]);
    }
}
// --- HISTÓRICO DE PAGAMENTOS ---
elseif ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'get_history') {
    try {
        $pdo = Database::getInstance()->getConnection();
        require_once __DIR__ . '/helpers/client_alias_helper.php';
        
        $clientId = !empty($_GET['client_id']) ? (int)$_GET['client_id'] : 0;
        if (!$clientId && !empty($_SESSION['client_id'])) {
            $clientId = (int)$_SESSION['client_id'];
        }
        if (!$clientId && isset($_SESSION['user_id'])) {
            try {
                $stmtCu = $pdo->prepare("SELECT client_id FROM client_users WHERE id = ?");
                $stmtCu->execute([$_SESSION['user_id']]);
                $cId = $stmtCu->fetchColumn();
                if ($cId) {
                    $clientId = (int)$cId;
                }
            } catch (Throwable $eCu) {}
        }
        if (!$clientId && isset($_SESSION['user_id'])) {
            $stmt = $pdo->prepare("SELECT id, merged_into_client_id FROM clients WHERE user_id = ? LIMIT 1");
            $stmt->execute([$_SESSION['user_id']]);
            $rowC = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($rowC) {
                $clientId = !empty($rowC['merged_into_client_id']) ? (int)$rowC['merged_into_client_id'] : (int)$rowC['id'];
            }
        }

        if (!$clientId) {
            echo json_encode(['success' => true, 'data' => []]);
            exit;
        }

        // Obter todas as contas Asaas vinculadas ao cliente e contas mescladas
        $allClientIds = [(int)$clientId];
        try {
            $stmtM = $pdo->prepare("SELECT id FROM clients WHERE merged_into_client_id = ? UNION SELECT merged_into_client_id FROM clients WHERE id = ?");
            $stmtM->execute([$clientId, $clientId]);
            $mIds = $stmtM->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($mIds)) {
                $allClientIds = array_unique(array_merge($allClientIds, array_map('intval', array_filter($mIds))));
            }
        } catch (Throwable $eM) {}

        $clientAccounts = getClientAsaasIds($pdo, $clientId);

        $allInvoices = [];
        $seenIds = [];
        
        if (!empty($clientAccounts)) {
            foreach ($clientAccounts as $cusId => $accountLabel) {
                $endpoint = "/payments?customer={$cusId}&limit=100&sort=dueDate&order=desc";
                $res = asaasRequest($endpoint, 'GET', null, $apiKey);
                
                if ($res['code'] === 200 && !empty($res['body']['data'])) {
                    foreach ($res['body']['data'] as $p) {
                        if (!isset($seenIds[$p['id']])) {
                            $seenIds[$p['id']] = true;
                            $p['account_label'] = (count($clientAccounts) > 1) ? $accountLabel : '';
                            $allInvoices[] = $p;
                        }
                    }
                }
            }
        }

        // Buscar pagamentos manuais / PIX cadastrados localmente (fora do Asaas)
        try {
            $inClients = implode(',', array_fill(0, count($allClientIds), '?'));
            $sqlManual = "SELECT * FROM manual_payments WHERE client_id IN ($inClients)";
            $paramsManual = $allClientIds;
            if (!empty($clientAccounts)) {
                $custPlaceholders = implode(',', array_fill(0, count($clientAccounts), '?'));
                $sqlManual .= " OR asaas_customer_id IN ($custPlaceholders)";
                $paramsManual = array_merge($paramsManual, array_keys($clientAccounts));
            }
            $sqlManual .= " ORDER BY due_date DESC, id DESC";
            $stmtM = $pdo->prepare($sqlManual);
            $stmtM->execute($paramsManual);
            $manualRows = $stmtM->fetchAll(PDO::FETCH_ASSOC);

            foreach ($manualRows as $mr) {
                if (!empty($mr['asaas_payment_id']) && isset($seenIds[$mr['asaas_payment_id']])) {
                    continue;
                }
                $mIdStr = 'PIX-' . $mr['id'];
                if (isset($seenIds[$mIdStr])) {
                    continue;
                }
                $seenIds[$mIdStr] = true;

                $due = $mr['due_date'] ?: ($mr['paid_at'] ? substr($mr['paid_at'], 0, 10) : date('Y-m-d'));
                $dateCreated = $mr['paid_at'] ? substr($mr['paid_at'], 0, 10) : ($mr['due_date'] ?: date('Y-m-d'));
                $val = (float)($mr['paid_value'] > 0 ? $mr['paid_value'] : $mr['original_value']);

                $allInvoices[] = [
                    'id' => $mIdStr,
                    'invoiceNumber' => $mIdStr,
                    'manual_id' => (int)$mr['id'],
                    'is_manual' => true,
                    'origin' => 'manual',
                    'customer' => $mr['asaas_customer_id'] ?? '',
                    'account_label' => 'PIX / Manual',
                    'description' => $mr['description'] ?: 'Pagamento PIX Direto',
                    'value' => $val,
                    'dateCreated' => $dateCreated,
                    'dueDate' => $due,
                    'paidAt' => $mr['paid_at'],
                    'status' => $mr['status'] ?: 'RECEIVED',
                    'billingType' => $mr['payment_method'] ?: 'PIX_DIRETO',
                    'local_note' => $mr['notes'] ?? '',
                    'receipt_url' => $mr['receipt_url'] ?? '',
                    'invoiceUrl' => $mr['receipt_url'] ?: '#',
                    'bankSlipUrl' => $mr['receipt_url'] ?: '#'
                ];
            }
        } catch (Throwable $eManual) {
            error_log("Erro ao buscar pagamentos manuais em api_payments: " . $eManual->getMessage());
        }
        
        // Ordenar por dueDate decrescente
        usort($allInvoices, function($a, $b) {
            $da = $a['dueDate'] ?? $a['dateCreated'] ?? '';
            $db = $b['dueDate'] ?? $b['dateCreated'] ?? '';
            return strcmp($db, $da);
        });

        // Anexar notas manuais (payment_notes) e recibos para faturas do Asaas
        if (!empty($allInvoices)) {
            $paymentIds = [];
            foreach ($allInvoices as $inv) {
                if (empty($inv['is_manual']) && !empty($inv['id'])) {
                    $paymentIds[] = $inv['id'];
                }
            }

            if (!empty($paymentIds)) {
                try {
                    $placeholders = implode(',', array_fill(0, count($paymentIds), '?'));
                    $stmtNotes = $pdo->prepare("SELECT asaas_payment_id, note, receipt_url FROM payment_notes WHERE asaas_payment_id IN ($placeholders)");
                    $stmtNotes->execute($paymentIds);
                    $notesResult = $stmtNotes->fetchAll(PDO::FETCH_ASSOC);

                    $notesMap = [];
                    foreach ($notesResult as $nr) {
                        $notesMap[$nr['asaas_payment_id']] = [
                            'note' => $nr['note'] ?? '',
                            'receipt_url' => $nr['receipt_url'] ?? ''
                        ];
                    }

                    foreach ($allInvoices as &$inv) {
                        if (!empty($inv['is_manual'])) continue;
                        $pId = $inv['id'] ?? '';
                        $inv['local_note'] = $notesMap[$pId]['note'] ?? ($inv['local_note'] ?? '');
                        $inv['receipt_url'] = $notesMap[$pId]['receipt_url'] ?? ($inv['receipt_url'] ?? '');
                    }
                    unset($inv);
                } catch (\Exception $e) {
                    // Ignora falhas de consulta caso a tabela não exista temporariamente
                }
            }
        }

        echo json_encode([
            'success' => true, 
            'data' => $allInvoices,
            'accounts' => $clientAccounts
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}
else {
    echo json_encode(['success' => false, 'message' => 'Ação inválida.']);
}
