<?php
/**
 * API de Cobranças Avulsas
 * Gerencia cobranças pontuais fora dos planos de assinatura
 */

// Iniciar output buffering para evitar problemas HTTP2
ob_start();

// Desabilitar output de erros para não quebrar JSON
ini_set('display_errors', 0);
error_reporting(E_ALL);

// Log de erros em arquivo
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/logs/api_charges_errors.log');

session_start();

// Limpar qualquer output anterior
ob_clean();

header('Content-Type: application/json');
header('Cache-Control: no-cache, must-revalidate');

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/helpers/permission_restrictions.php';

// Verificar autenticação
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Não autenticado']);
    exit;
}

// Esta API é usada tanto pelo módulo Financeiro (financeiro_criar_cobranca.php,
// financeiro_historico_cobrancas.php) quanto de dentro de Clientes/Projetos
// (ficha_cliente.php, project_admin.php) — antes desta checagem, QUALQUER
// usuário logado (inclusive um cliente) conseguia criar, cancelar ou deletar
// cobrança direto pela API, sem checagem nenhuma de permissão de módulo.
if (!userHasPermission('clientes') && !userHasPermission('financeiro')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Acesso negado']);
    exit;
}

$action = $_GET['action'] ?? '';
$userId = $_SESSION['user_id'];

try {
    $pdo = Database::getInstance()->getConnection();

    // Auto-migration defensiva: garantir que colunas de cliente permitam NULL / DEFAULT ''
    try {
        $pdo->exec("ALTER TABLE one_time_charges MODIFY customer_email VARCHAR(200) NULL DEFAULT ''");
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE one_time_charges MODIFY customer_phone VARCHAR(20) NULL DEFAULT ''");
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE one_time_charges MODIFY customer_name VARCHAR(200) NULL DEFAULT ''");
    } catch (Exception $e) {}

    // Restrições de permissão (ver helpers/permission_restrictions.php) —
    // lidas via `global` dentro de cada função abaixo.
    $hideValues = userMustHideClientValues();
    $scopedToAllocated = userMustScopeToAllocatedProjects();
    $allocatedProjectIds = $scopedToAllocated ? getAllocatedProjectIds($pdo, $userId) : [];
    
    switch($action) {
        case 'search_clients':
            try {
                searchClients($pdo);
            } catch (Exception $e) {
                throw new Exception('Erro ao buscar clientes: ' . $e->getMessage());
            }
            break;
            
        case 'get_projects':
            try {
                getProjects($pdo);
            } catch (Exception $e) {
                throw new Exception('Erro ao buscar projetos: ' . $e->getMessage());
            }
            break;
            
        case 'save_draft':
            try {
                saveCharge($pdo, $userId, 'draft');
            } catch (Exception $e) {
                throw new Exception('Erro ao salvar rascunho: ' . $e->getMessage());
            }
            break;
            
        case 'create':
            try {
                createCharge($pdo, $userId);
            } catch (Exception $e) {
                throw new Exception('Erro ao criar cobrança: ' . $e->getMessage());
            }
            break;

        case 'register_manual':
            // Cliente já pagou por fora (PIX direto, dinheiro, etc.) — só registra pra
            // controle, sem gerar cobrança nenhuma no Asaas.
            try {
                registerManualCharge($pdo, $userId);
            } catch (Exception $e) {
                throw new Exception('Erro ao registrar pagamento: ' . $e->getMessage());
            }
            break;
            
        case 'list':
            try {
                listCharges($pdo);
            } catch (Exception $e) {
                throw new Exception('Erro ao listar cobranças: ' . $e->getMessage());
            }
            break;
            
        case 'get':
            try {
                getCharge($pdo);
            } catch (Exception $e) {
                throw new Exception('Erro ao buscar cobrança: ' . $e->getMessage());
            }
            break;
            
        case 'update':
            try {
                updateCharge($pdo, $userId);
            } catch (Exception $e) {
                throw new Exception('Erro ao atualizar cobrança: ' . $e->getMessage());
            }
            break;
            
        case 'cancel':
            try {
                cancelCharge($pdo);
            } catch (Exception $e) {
                throw new Exception('Erro ao cancelar cobrança: ' . $e->getMessage());
            }
            break;
            
        case 'delete':
            try {
                deleteCharge($pdo);
            } catch (Exception $e) {
                throw new Exception('Erro ao deletar cobrança: ' . $e->getMessage());
            }
            break;
            
        case 'stats':
            try {
                getStats($pdo);
            } catch (Exception $e) {
                throw new Exception('Erro ao buscar estatísticas: ' . $e->getMessage());
            }
            break;

        case 'preview_invoice_email':
            try {
                previewInvoiceEmail($pdo);
            } catch (Exception $e) {
                throw new Exception('Erro ao gerar prévia do e-mail: ' . $e->getMessage());
            }
            break;

        case 'send_invoice_email':
            try {
                sendInvoiceEmail($pdo, $userId);
            } catch (Exception $e) {
                throw new Exception('Erro ao enviar fatura por e-mail: ' . $e->getMessage());
            }
            break;
            
        default:
            throw new Exception('Ação inválida: ' . $action);
    }
    
} catch (Exception $e) {
    error_log("API Charges Error: " . $e->getMessage() . " | Trace: " . $e->getTraceAsString());
    http_response_code(400);
    ob_clean(); // Limpar qualquer output anterior
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'error_type' => get_class($e),
        'file' => basename($e->getFile()),
        'line' => $e->getLine()
    ]);
} catch (Error $e) {
    error_log("API Charges Fatal Error: " . $e->getMessage() . " | Trace: " . $e->getTraceAsString());
    http_response_code(500);
    ob_clean(); // Limpar qualquer output anterior
    echo json_encode([
        'success' => false,
        'message' => 'Erro interno do servidor: ' . $e->getMessage(),
        'error_type' => get_class($e),
        'file' => basename($e->getFile()),
        'line' => $e->getLine()
    ]);
}

// Flush do buffer
ob_end_flush();

/**
 * Buscar clientes (autocomplete)
 */
function searchClients($pdo) {
    global $scopedToAllocated, $allocatedProjectIds;

    $query = $_GET['q'] ?? '';

    if (strlen($query) < 2) {
        echo json_encode(['success' => false, 'message' => 'Query muito curta']);
        return;
    }

    $sql = "SELECT id, name, email, phone, cpf_cnpj FROM clients WHERE (name LIKE ? OR email LIKE ?)";
    $params = ["%{$query}%", "%{$query}%"];

    // Restrição "ver só alocados": autocomplete não pode revelar clientes fora
    // dos projetos em que o usuário está alocado.
    if ($scopedToAllocated) {
        require_once __DIR__ . '/helpers/permission_restrictions.php';
        $allocatedClientIds = getAllocatedClientIds($pdo, $_SESSION['user_id']);
        if (empty($allocatedClientIds)) {
            echo json_encode(['success' => true, 'clients' => []]);
            return;
        }
        $sql .= " AND id IN (" . implode(',', array_fill(0, count($allocatedClientIds), '?')) . ")";
        $params = array_merge($params, $allocatedClientIds);
    }

    $sql .= " ORDER BY name LIMIT 10";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $clients = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'clients' => $clients
    ]);
}

/**
 * Buscar projetos de um cliente
 */
function getProjects($pdo) {
    global $scopedToAllocated, $allocatedProjectIds;

    $clientId = $_GET['client_id'] ?? 0;

    error_log("getProjects chamado com client_id: " . $clientId);

    if (!$clientId) {
        error_log("Cliente não informado");
        echo json_encode(['success' => false, 'message' => 'Cliente não informado']);
        return;
    }

    // Verificar se o cliente existe
    $stmt = $pdo->prepare("SELECT name FROM clients WHERE id = ?");
    $stmt->execute([$clientId]);
    $client = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$client) {
        error_log("Cliente ID $clientId não encontrado");
        echo json_encode(['success' => false, 'message' => 'Cliente não encontrado']);
        return;
    }

    error_log("Cliente encontrado: " . $client['name']);

    $sql = "SELECT id, name, status FROM projects WHERE client_id = ?";
    $params = [$clientId];

    if ($scopedToAllocated) {
        if (empty($allocatedProjectIds)) {
            echo json_encode(['success' => true, 'projects' => [], 'client_name' => $client['name']]);
            return;
        }
        $sql .= " AND id IN (" . implode(',', array_fill(0, count($allocatedProjectIds), '?')) . ")";
        $params = array_merge($params, $allocatedProjectIds);
    }

    $sql .= " ORDER BY name";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);

    error_log("Projetos encontrados: " . count($projects));

    echo json_encode([
        'success' => true,
        'projects' => $projects,
        'client_name' => $client['name']
    ]);
}

/**
 * Salvar cobrança (rascunho ou criar)
 */
function saveCharge($pdo, $userId, $status = 'draft') {
    global $hideValues, $scopedToAllocated, $allocatedProjectIds;
    if ($hideValues) {
        throw new Exception('Seu perfil de acesso não permite criar ou alterar cobranças.');
    }

    $chargeType = $_POST['charge_type'] ?? 'existing_client';
    $clientId = $_POST['client_id'] ?? null;
    $projectId = $_POST['project_id'] ?? null;

    // Converter strings vazias para null (evita erro de foreign key)
    if (empty($clientId)) $clientId = null;
    if (empty($projectId)) $projectId = null;

    // Converter para inteiro se não for null
    if ($clientId !== null) $clientId = intval($clientId);
    if ($projectId !== null) $projectId = intval($projectId);

    if ($scopedToAllocated && (!$projectId || !in_array($projectId, $allocatedProjectIds, true))) {
        throw new Exception('Acesso negado: projeto fora da sua alocação.');
    }
    
    // Dados do cliente
    $customerName = trim($_POST['customer_name'] ?? '');
    $customerEmail = trim($_POST['customer_email'] ?? '');
    $customerPhone = trim($_POST['customer_phone'] ?? '');
    $customerDocument = trim($_POST['customer_document'] ?? '');
    
    // Se for cliente existente, buscar dados
    if (($chargeType === 'existing_client' || $chargeType === 'client_project') && $clientId) {
        $stmt = $pdo->prepare("SELECT name, email, phone, cpf_cnpj FROM clients WHERE id = ?");
        $stmt->execute([$clientId]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($client) {
            $customerName = trim($client['name'] ?? '') !== '' ? $client['name'] : $customerName;
            $customerEmail = trim($client['email'] ?? '') !== '' ? $client['email'] : $customerEmail;
            $customerPhone = trim($client['phone'] ?? '') !== '' ? $client['phone'] : $customerPhone;
            $customerDocument = trim($client['cpf_cnpj'] ?? '') !== '' ? $client['cpf_cnpj'] : $customerDocument;
        }
    }
    
    // Validações
    if (empty($customerName) || empty($customerEmail)) {
        throw new Exception('Nome e e-mail do cliente são obrigatórios');
    }
    
    $description = $_POST['description'] ?? '';
    $notes = $_POST['notes'] ?? '';
    $dueDate = $_POST['due_date'] ?? '';
    $paymentMethod = $_POST['payment_method'] ?? 'UNDEFINED';
    
    if (empty($description) || empty($dueDate)) {
        throw new Exception('Descrição e data de vencimento são obrigatórios');
    }
    
    // Calcular total dos itens
    $items = $_POST['items'] ?? [];
    $totalAmount = 0;
    
    foreach ($items as $item) {
        $quantity = floatval($item['quantity'] ?? 1);
        $unitPrice = floatval($item['unit_price'] ?? 0);
        $totalAmount += $quantity * $unitPrice;
    }
    
    if ($totalAmount <= 0) {
        throw new Exception('O valor total deve ser maior que zero');
    }
    
    $pdo->beginTransaction();
    
    try {
        // Inserir cobrança
        $stmt = $pdo->prepare("
            INSERT INTO one_time_charges (
                client_id, project_id, charge_type,
                customer_name, customer_email, customer_phone, customer_document,
                description, notes, total_amount, due_date,
                status, payment_method, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        
        $stmt->execute([
            $clientId, $projectId, $chargeType,
            $customerName, $customerEmail, $customerPhone, $customerDocument ?: null,
            $description, $notes, $totalAmount, $dueDate,
            $status, $paymentMethod, $userId
        ]);
        
        $chargeId = $pdo->lastInsertId();
        
        // Inserir itens
        $stmtItem = $pdo->prepare("
            INSERT INTO charge_items (charge_id, description, quantity, unit_price, total_price, sort_order)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        
        $sortOrder = 0;
        foreach ($items as $item) {
            $quantity = floatval($item['quantity'] ?? 1);
            $unitPrice = floatval($item['unit_price'] ?? 0);
            $totalPrice = $quantity * $unitPrice;
            
            $stmtItem->execute([
                $chargeId,
                $item['description'] ?? '',
                $quantity,
                $unitPrice,
                $totalPrice,
                $sortOrder++
            ]);
        }
        
        $pdo->commit();

        // Disparar emissão de NFS-e no Asaas se o projeto exigir emissão 'on_creation'
        if (!empty($projectId) && !empty($asaasPayment['id'])) {
            try {
                $stmtProj = $pdo->prepare("SELECT requires_nfe, nfe_trigger, nfe_service_description FROM projects WHERE id = ?");
                $stmtProj->execute([$projectId]);
                $projNfe = $stmtProj->fetch(PDO::FETCH_ASSOC);

                if ($projNfe && (int)$projNfe['requires_nfe'] === 1 && ($projNfe['nfe_trigger'] ?? 'on_payment') === 'on_creation') {
                    require_once __DIR__ . '/classes/BillingManager.php';
                    $bm = new BillingManager($pdo, $apiKey, $envType);
                    $bm->emitAsaasInvoiceForProject(
                        $asaasPayment['id'],
                        $projectId,
                        $totalAmount,
                        $projNfe['nfe_service_description'] ?: $description
                    );
                }
            } catch (Throwable $e) {
                error_log("Aviso: Falha ao disparar NFS-e on_creation: " . $e->getMessage());
            }
        }
        
        echo json_encode([
            'success' => true,
            'message' => $status === 'draft' ? 'Rascunho salvo com sucesso' : 'Cobrança criada com sucesso',
            'charge_id' => $chargeId
        ]);
        
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Registra um pagamento que o cliente já fez por fora (PIX direto, dinheiro, etc.),
 * sem gerar nenhuma cobrança no Asaas. Cria a linha em one_time_charges direto com
 * status='paid', pra contar no "recebido" do Valor do Projeto (ver getProjectValueSummary()).
 */
function registerManualCharge($pdo, $userId) {
    global $hideValues, $scopedToAllocated, $allocatedProjectIds;
    if ($hideValues) {
        throw new Exception('Seu perfil de acesso não permite registrar pagamentos.');
    }

    $clientId = $_POST['client_id'] ?? null;
    $projectId = $_POST['project_id'] ?? null;

    if (empty($clientId)) {
        throw new Exception('Cliente é obrigatório');
    }
    $clientId = intval($clientId);
    $projectId = !empty($projectId) ? intval($projectId) : null;

    if ($scopedToAllocated && (!$projectId || !in_array($projectId, $allocatedProjectIds, true))) {
        throw new Exception('Acesso negado: projeto fora da sua alocação.');
    }

    $stmt = $pdo->prepare("SELECT name, email, phone, cpf_cnpj FROM clients WHERE id = ?");
    $stmt->execute([$clientId]);
    $client = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$client) {
        throw new Exception('Cliente não encontrado');
    }

    $description = trim($_POST['description'] ?? '');
    $amount = floatval($_POST['amount'] ?? 0);
    $paidAt = $_POST['paid_at'] ?? date('Y-m-d');
    $paymentMethod = $_POST['payment_method'] ?? 'PIX';

    if ($description === '') {
        throw new Exception('Descrição é obrigatória (ex: "Entrada", "Parcela 2")');
    }
    if ($amount <= 0) {
        throw new Exception('Valor deve ser maior que zero');
    }

    $customerName = trim($client['name'] ?? '') !== '' ? $client['name'] : ('Cliente #' . $clientId);
    $customerEmail = trim($client['email'] ?? '') !== '' ? $client['email'] : '';
    $customerPhone = trim($client['phone'] ?? '') !== '' ? $client['phone'] : '';
    $customerDocument = trim($client['cpf_cnpj'] ?? '') !== '' ? $client['cpf_cnpj'] : null;

    $stmt = $pdo->prepare("
        INSERT INTO one_time_charges (
            client_id, project_id, charge_type,
            customer_name, customer_email, customer_phone, customer_document,
            description, notes, total_amount, due_date,
            status, payment_method, paid_at, paid_value, created_by
        ) VALUES (?, ?, 'client_project', ?, ?, ?, ?, ?, ?, ?, ?, 'paid', ?, ?, ?, ?)
    ");
    $stmt->execute([
        $clientId, $projectId,
        $customerName, $customerEmail, $customerPhone, $customerDocument,
        $description, 'Registrado manualmente — pagamento recebido fora do Asaas', $amount, $paidAt,
        $paymentMethod, $paidAt . ' 00:00:00', $amount, $userId
    ]);

    echo json_encode([
        'success' => true,
        'message' => 'Pagamento registrado com sucesso',
        'charge_id' => $pdo->lastInsertId()
    ]);
}

/**
 * Criar cobrança e gerar no Asaas
 */
function createCharge($pdo, $userId) {
    global $hideValues, $scopedToAllocated, $allocatedProjectIds;
    if ($hideValues) {
        throw new Exception('Seu perfil de acesso não permite criar cobranças.');
    }

    error_log("createCharge iniciado");

    // Verificar se arquivos necessários existem
    if (!file_exists(__DIR__ . '/checkout/AsaasAPI.php')) {
        throw new Exception('Arquivo AsaasAPI.php não encontrado');
    }
    if (!file_exists(__DIR__ . '/load_asaas_config.php')) {
        throw new Exception('Arquivo load_asaas_config.php não encontrado');
    }
    
    require_once __DIR__ . '/checkout/AsaasAPI.php';
    require_once __DIR__ . '/load_asaas_config.php';
    
    // Verificar se constantes do Asaas existem
    if (!defined('ASAAS_API_KEY')) {
        throw new Exception('ASAAS_API_KEY não configurada - verifique o arquivo .env');
    }
    if (!defined('ASAAS_SANDBOX')) {
        throw new Exception('ASAAS_SANDBOX não configurada');
    }
    
    if (empty(ASAAS_API_KEY)) {
        throw new Exception('ASAAS_API_KEY está vazia - configure em Configurações → Asaas');
    }
    
    $chargeType = $_POST['charge_type'] ?? 'existing_client';
    $clientId = $_POST['client_id'] ?? null;
    $projectId = $_POST['project_id'] ?? null;
    
    // Converter strings vazias para null (evita erro de foreign key)
    if (empty($clientId)) $clientId = null;
    if (empty($projectId)) $projectId = null;
    
    // Converter para inteiro se não for null
    if ($clientId !== null) $clientId = intval($clientId);
    if ($projectId !== null) $projectId = intval($projectId);

    if ($scopedToAllocated && (!$projectId || !in_array($projectId, $allocatedProjectIds, true))) {
        throw new Exception('Acesso negado: projeto fora da sua alocação.');
    }

    error_log("Tipo: $chargeType, Cliente ID: " . ($clientId ?? 'NULL') . ", Projeto ID: " . ($projectId ?? 'NULL'));
    
    // Dados do cliente
    $customerName = trim($_POST['customer_name'] ?? '');
    $customerEmail = trim($_POST['customer_email'] ?? '');
    $customerPhone = trim($_POST['customer_phone'] ?? '');
    $customerDocument = trim($_POST['customer_document'] ?? '');
    
    // Se for cliente existente, buscar dados
    if (($chargeType === 'existing_client' || $chargeType === 'client_project') && $clientId) {
        $stmt = $pdo->prepare("SELECT name, email, phone, cpf_cnpj FROM clients WHERE id = ?");
        $stmt->execute([$clientId]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($client) {
            $customerName = trim($client['name'] ?? '') !== '' ? $client['name'] : $customerName;
            $customerEmail = trim($client['email'] ?? '') !== '' ? $client['email'] : $customerEmail;
            $customerPhone = trim($client['phone'] ?? '') !== '' ? $client['phone'] : $customerPhone;
            $customerDocument = trim($client['cpf_cnpj'] ?? '') !== '' ? $client['cpf_cnpj'] : $customerDocument;
            error_log("Cliente encontrado: $customerName");
        } else {
            throw new Exception("Cliente ID $clientId não encontrado");
        }
    }
    
    // Validações
    if (empty($customerName) || empty($customerEmail)) {
        throw new Exception('Nome e e-mail do cliente são obrigatórios para gerar cobrança no Asaas. Preencha o e-mail no cadastro do cliente.');
    }
    
    $description = $_POST['description'] ?? '';
    $notes = $_POST['notes'] ?? '';
    $dueDate = $_POST['due_date'] ?? '';
    $paymentMethod = $_POST['payment_method'] ?? 'UNDEFINED';
    
    if (empty($description) || empty($dueDate)) {
        throw new Exception('Descrição e data de vencimento são obrigatórios');
    }
    
    // Calcular total dos itens
    $items = $_POST['items'] ?? [];
    $totalAmount = 0;
    
    foreach ($items as $item) {
        $quantity = floatval($item['quantity'] ?? 1);
        $unitPrice = floatval($item['unit_price'] ?? 0);
        $totalAmount += $quantity * $unitPrice;
    }
    
    if ($totalAmount <= 0) {
        throw new Exception('O valor total deve ser maior que zero');
    }
    
    $pdo->beginTransaction();
    
    try {
        // 1. Criar/buscar cliente no Asaas
        $asaas = new AsaasAPI(ASAAS_API_KEY, ASAAS_SANDBOX);
        
        $asaasCustomerId = null;
        
        // Tentar buscar cliente existente por CPF/CNPJ
        if (!empty($customerDocument)) {
            $existingCustomer = $asaas->findCustomerByCpfCnpj($customerDocument);
            if ($existingCustomer) {
                $asaasCustomerId = $existingCustomer['id'];
            }
        }
        
        // Se não encontrou, criar novo cliente
        if (!$asaasCustomerId) {
            $customerData = [
                'name' => $customerName,
                'email' => $customerEmail,
                'phone' => $customerPhone,
                'cpf_cnpj' => $customerDocument,
                'address' => []
            ];
            
            $asaasCustomer = $asaas->createCustomer($customerData);
            
            if (!isset($asaasCustomer['id'])) {
                throw new Exception('Erro ao criar cliente no Asaas: ' . ($asaasCustomer['errors'][0]['description'] ?? 'Erro desconhecido'));
            }
            
            $asaasCustomerId = $asaasCustomer['id'];
        }
        
        // 2. Criar cobrança no Asaas
        $paymentData = [
            'billing_type' => $paymentMethod === 'UNDEFINED' ? 'BOLETO' : $paymentMethod,
            'value' => $totalAmount,
            'due_date' => $dueDate,
            'description' => $description,
            'external_reference' => 'charge_' . time()
        ];
        
        $asaasPayment = $asaas->createPayment($asaasCustomerId, $paymentData);
        
        if (!isset($asaasPayment['id'])) {
            throw new Exception('Erro ao criar cobrança no Asaas: ' . ($asaasPayment['errors'][0]['description'] ?? 'Erro desconhecido'));
        }
        
        // 3. Salvar cobrança no banco
        $stmt = $pdo->prepare("
            INSERT INTO one_time_charges (
                client_id, project_id, charge_type,
                customer_name, customer_email, customer_phone, customer_document,
                description, notes, total_amount, due_date,
                status, payment_method, 
                asaas_customer_id, asaas_payment_id, asaas_invoice_url, asaas_invoice_number,
                created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        
        $stmt->execute([
            $clientId, $projectId, $chargeType,
            $customerName, $customerEmail, $customerPhone, $customerDocument,
            $description, $notes, $totalAmount, $dueDate,
            'pending', $paymentMethod,
            $asaasCustomerId, $asaasPayment['id'], 
            $asaasPayment['invoiceUrl'] ?? null, 
            $asaasPayment['invoiceNumber'] ?? null,
            $userId
        ]);
        
        $chargeId = $pdo->lastInsertId();
        
        // 4. Inserir itens
        $stmtItem = $pdo->prepare("
            INSERT INTO charge_items (charge_id, description, quantity, unit_price, total_price, sort_order)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        
        $sortOrder = 0;
        foreach ($items as $item) {
            $quantity = floatval($item['quantity'] ?? 1);
            $unitPrice = floatval($item['unit_price'] ?? 0);
            $totalPrice = $quantity * $unitPrice;
            
            $stmtItem->execute([
                $chargeId,
                $item['description'] ?? '',
                $quantity,
                $unitPrice,
                $totalPrice,
                $sortOrder++
            ]);
        }
        
        $pdo->commit();

        // 5. Emissão automática de Nota Fiscal (NFS-e) ao gerar a fatura (on_creation / on_invoice_created)
        $nfseNumero = '';
        $nfseLink   = '';
        $nfseStatus = '';
        $targetProjectId = $projectId;

        try {
            $projNfe = null;
            if (!empty($targetProjectId)) {
                $stmtProj = $pdo->prepare("
                    SELECT p.id, p.requires_nfe, p.nfe_trigger, p.nfe_service_description,
                           c.requires_nfe AS client_requires_nfe, c.nfe_trigger AS client_nfe_trigger, c.nfe_service_description AS client_nfe_desc
                    FROM projects p
                    LEFT JOIN clients c ON c.id = p.client_id
                    WHERE p.id = ? LIMIT 1
                ");
                $stmtProj->execute([$targetProjectId]);
                $projNfe = $stmtProj->fetch(PDO::FETCH_ASSOC);
            } elseif (!empty($clientId)) {
                $stmtProj = $pdo->prepare("
                    SELECT p.id, p.requires_nfe, p.nfe_trigger, p.nfe_service_description,
                           c.requires_nfe AS client_requires_nfe, c.nfe_trigger AS client_nfe_trigger, c.nfe_service_description AS client_nfe_desc
                    FROM projects p
                    LEFT JOIN clients c ON c.id = p.client_id
                    WHERE p.client_id = ? AND (p.requires_nfe = 1 OR c.requires_nfe = 1) AND p.status = 'active'
                    ORDER BY p.requires_nfe DESC, p.id DESC LIMIT 1
                ");
                $stmtProj->execute([$clientId]);
                $projNfe = $stmtProj->fetch(PDO::FETCH_ASSOC);
                if ($projNfe) {
                    $targetProjectId = (int)$projNfe['id'];
                }
            }

            if ($projNfe) {
                $reqNfe = ((int)($projNfe['requires_nfe'] ?? 0) === 1) || ((int)($projNfe['client_requires_nfe'] ?? 0) === 1);
                $triggerNfe = !empty($projNfe['requires_nfe'])
                    ? ($projNfe['nfe_trigger'] ?? 'on_payment')
                    : ($projNfe['client_nfe_trigger'] ?? 'on_payment');
                $serviceDescNfe = !empty($projNfe['nfe_service_description'])
                    ? $projNfe['nfe_service_description']
                    : ($projNfe['client_nfe_desc'] ?: $description);

                if ($reqNfe) {
                    if (in_array($triggerNfe, ['on_creation', 'on_invoice_created'], true) && !empty($asaasPayment['id']) && !empty($targetProjectId)) {
                        require_once __DIR__ . '/classes/BillingManager.php';
                        $envType = (defined('ASAAS_SANDBOX') && ASAAS_SANDBOX) ? 'sandbox' : 'production';
                        $bm = new BillingManager($pdo, ASAAS_API_KEY, $envType);
                        $nfeRes = $bm->emitAsaasInvoiceForProject(
                            $asaasPayment['id'],
                            $targetProjectId,
                            $totalAmount,
                            $serviceDescNfe
                        );
                        if (!empty($nfeRes['success']) && empty($nfeRes['skipped'])) {
                            $nfseNumero = $nfeRes['invoice_number'] ?? '';
                            $nfseLink   = $nfeRes['pdf_url'] ?? '';
                            $nfseStatus = $nfeRes['status'] ?? 'SCHEDULED';
                        } elseif (!empty($nfeRes['invoice_number']) || !empty($nfeRes['pdf_url'])) {
                            $nfseNumero = $nfeRes['invoice_number'] ?? '';
                            $nfseLink   = $nfeRes['pdf_url'] ?? '';
                            $nfseStatus = $nfeRes['status'] ?? 'SCHEDULED';
                        }
                    } else {
                        $nfseStatus = 'ON_PAYMENT';
                    }
                }
            }
        } catch (Throwable $e) {
            error_log("Aviso: Falha ao processar NFS-e em createCharge: " . $e->getMessage());
        }

        if (!empty($customerEmail)) {
            if (file_exists(__DIR__ . '/helpers/automation_helper.php')) {
                require_once __DIR__ . '/helpers/automation_helper.php';
            }
            if (function_exists('triggerAutomation')) {
                $payload = [
                    'client' => ['id' => $clientId, 'name' => $customerName, 'email' => $customerEmail],
                    'invoice' => [
                        'id'               => $chargeId,
                        'project_id'       => $targetProjectId,
                        'asaas_payment_id' => $asaasPayment['id'] ?? '',
                        'amount'           => number_format($totalAmount, 2, ',', '.'),
                        'due_date'         => date('d/m/Y', strtotime($dueDate)),
                        'description'      => $description,
                        'url'              => 'https://painel.3pixeldesign.com.br/pagar.php?id=' . $chargeId,
                        'asaas_url'        => $asaasPayment['invoiceUrl'] ?? '',
                        'nfse_numero'      => $nfseNumero,
                        'nfse_link'        => $nfseLink,
                        'nfse_status'      => $nfseStatus,
                    ],
                    'email' => $customerEmail
                ];
                triggerAutomation('INVOICE_CREATED', $payload);
                triggerAutomation('invoice.created', $payload);
            }
        }

        echo json_encode([
            'success' => true,
            'message' => 'Cobrança criada com sucesso no Asaas',
            'charge_id' => $chargeId,
            'asaas_payment_id' => $asaasPayment['id'],
            'invoice_url' => $asaasPayment['invoiceUrl'] ?? null,
            'bankslip_url' => $asaasPayment['bankSlipUrl'] ?? null,
            'pix_qrcode' => $asaasPayment['encodedImage'] ?? null
        ]);

    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Listar cobranças
 */
function listCharges($pdo) {
    global $hideValues, $scopedToAllocated, $allocatedProjectIds;

    $status = $_GET['status'] ?? 'all';
    $type = $_GET['type'] ?? 'all';
    $dateStart = $_GET['date_start'] ?? '';
    $dateEnd = $_GET['date_end'] ?? '';
    $projectId = $_GET['project_id'] ?? '';
    $clientId = $_GET['client_id'] ?? '';

    $emptyStats = [
        'total_amount' => 0, 'total_count' => 0,
        'pending_amount' => 0, 'pending_count' => 0,
        'paid_amount' => 0, 'paid_count' => 0,
        'overdue_amount' => 0, 'overdue_count' => 0
    ];

    // Restrição "ver só alocados": sem project_id explícito não dá pra saber se
    // a cobrança é de um projeto do usuário, então restringe a lista aos
    // projetos alocados (ou, se um project_id específico foi pedido e não é
    // alocado, nega de vez).
    if ($scopedToAllocated) {
        if ($projectId !== '' && !in_array((int) $projectId, $allocatedProjectIds, true)) {
            echo json_encode(['success' => true, 'charges' => [], 'stats' => $emptyStats]);
            return;
        }
        if ($projectId === '') {
            if (empty($allocatedProjectIds)) {
                echo json_encode(['success' => true, 'charges' => [], 'stats' => $emptyStats]);
                return;
            }
        }
    }

    $where = ['1=1'];
    $params = [];

    if ($scopedToAllocated && $projectId === '') {
        $where[] = 'project_id IN (' . implode(',', array_fill(0, count($allocatedProjectIds), '?')) . ')';
        $params = array_merge($params, $allocatedProjectIds);
    }

    if ($status !== 'all') {
        $where[] = 'status = ?';
        $params[] = $status;
    }

    if ($type !== 'all') {
        $where[] = 'charge_type = ?';
        $params[] = $type;
    }

    if ($dateStart) {
        $where[] = 'due_date >= ?';
        $params[] = $dateStart;
    }

    if ($dateEnd) {
        $where[] = 'due_date <= ?';
        $params[] = $dateEnd;
    }

    if ($projectId !== '') {
        $where[] = 'project_id = ?';
        $params[] = (int) $projectId;
    }

    if ($clientId !== '') {
        $where[] = 'client_id = ?';
        $params[] = (int) $clientId;
    }
    
    $sql = "SELECT * FROM charges_view WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $charges = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Calcular estatísticas
    $stats = [
        'total_amount' => 0,
        'total_count' => 0,
        'pending_amount' => 0,
        'pending_count' => 0,
        'paid_amount' => 0,
        'paid_count' => 0,
        'overdue_amount' => 0,
        'overdue_count' => 0
    ];
    
    foreach ($charges as $charge) {
        $stats['total_amount'] += $charge['total_amount'];
        $stats['total_count']++;
        
        if ($charge['status'] === 'pending') {
            $stats['pending_amount'] += $charge['total_amount'];
            $stats['pending_count']++;
        } elseif ($charge['status'] === 'paid') {
            $stats['paid_amount'] += $charge['total_amount'];
            $stats['paid_count']++;
        } elseif ($charge['status'] === 'overdue') {
            $stats['overdue_amount'] += $charge['total_amount'];
            $stats['overdue_count']++;
        }
    }

    if ($hideValues) {
        foreach ($charges as &$c) {
            unset($c['total_amount'], $c['paid_value']);
        }
        unset($c);
        $stats['total_amount'] = null;
        $stats['pending_amount'] = null;
        $stats['paid_amount'] = null;
        $stats['overdue_amount'] = null;
    }

    echo json_encode([
        'success' => true,
        'charges' => $charges,
        'stats' => $stats
    ]);
}

/**
 * Buscar cobrança específica
 */
function getCharge($pdo) {
    global $hideValues, $scopedToAllocated, $allocatedProjectIds;

    $id = $_GET['id'] ?? 0;

    if (!$id) {
        throw new Exception('ID não informado');
    }

    $stmt = $pdo->prepare("SELECT * FROM charges_view WHERE id = ?");
    $stmt->execute([$id]);
    $charge = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$charge) {
        throw new Exception('Cobrança não encontrada');
    }

    if ($scopedToAllocated && !in_array((int) ($charge['project_id'] ?? 0), $allocatedProjectIds, true)) {
        throw new Exception('Acesso negado');
    }

    // Buscar itens
    $stmt = $pdo->prepare("SELECT * FROM charge_items WHERE charge_id = ? ORDER BY sort_order");
    $stmt->execute([$id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $charge['items'] = $items;

    if ($hideValues) {
        unset($charge['total_amount'], $charge['paid_value']);
        foreach ($charge['items'] as &$item) {
            unset($item['unit_price'], $item['total_price']);
        }
        unset($item);
    }

    echo json_encode([
        'success' => true,
        'charge' => $charge
    ]);
}

/**
 * Atualizar cobrança
 */
function updateCharge($pdo, $userId) {
    global $hideValues, $scopedToAllocated, $allocatedProjectIds;
    if ($hideValues) {
        throw new Exception('Seu perfil de acesso não permite alterar cobranças.');
    }

    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput, true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $id = intval($input['id'] ?? $_GET['id'] ?? 0);

    if (!$id) {
        throw new Exception('ID não informado');
    }

    // Verificar se existe e dados atuais
    $stmt = $pdo->prepare("SELECT * FROM one_time_charges WHERE id = ?");
    $stmt->execute([$id]);
    $charge = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$charge) {
        throw new Exception('Cobrança não encontrada');
    }

    if ($scopedToAllocated && !in_array((int) ($charge['project_id'] ?? 0), $allocatedProjectIds, true)) {
        throw new Exception('Acesso negado');
    }

    if (in_array($charge['status'], ['paid', 'cancelled'], true)) {
        throw new Exception('Cobranças pagas ou canceladas não podem ser editadas');
    }

    $customerName = trim($input['customer_name'] ?? $charge['customer_name'] ?? '');
    $customerEmail = trim($input['customer_email'] ?? $charge['customer_email'] ?? '');
    $customerPhone = trim($input['customer_phone'] ?? $charge['customer_phone'] ?? '');
    $customerDocument = trim($input['customer_document'] ?? $charge['customer_document'] ?? '');
    $description = trim($input['description'] ?? $charge['description'] ?? '');
    $notes = trim($input['notes'] ?? $charge['notes'] ?? '');
    $dueDate = trim($input['due_date'] ?? $charge['due_date'] ?? '');

    if (empty($description)) {
        throw new Exception('A descrição da fatura é obrigatória');
    }
    if (empty($dueDate)) {
        throw new Exception('A data de vencimento é obrigatória');
    }

    // Itens e cálculo do total
    $items = $input['items'] ?? [];
    $totalAmount = 0;

    if (!empty($items) && is_array($items)) {
        foreach ($items as $item) {
            $qty = floatval($item['quantity'] ?? 1);
            $unitPrice = floatval($item['unit_price'] ?? 0);
            $totalAmount += ($qty * $unitPrice);
        }
    } else if (isset($input['total_amount']) && floatval($input['total_amount']) > 0) {
        $totalAmount = floatval($input['total_amount']);
        $items = [
            [
                'description' => $description,
                'quantity' => 1,
                'unit_price' => $totalAmount
            ]
        ];
    } else {
        $totalAmount = floatval($charge['total_amount']);
    }

    if ($totalAmount <= 0) {
        throw new Exception('O valor total da cobrança deve ser maior que zero');
    }

    // Se tiver cobrança gerada no Asaas e estiver pendente, atualizar no Asaas
    $updatedInvoiceUrl = $charge['asaas_invoice_url'] ?? null;
    if (!empty($charge['asaas_payment_id']) && $charge['status'] === 'pending') {
        try {
            require_once __DIR__ . '/checkout/AsaasAPI.php';
            require_once __DIR__ . '/load_asaas_config.php';

            if (defined('ASAAS_API_KEY') && !empty(ASAAS_API_KEY)) {
                $asaas = new AsaasAPI(ASAAS_API_KEY, ASAAS_SANDBOX);
                $asaasData = [
                    'value' => $totalAmount,
                    'dueDate' => $dueDate,
                    'description' => $description
                ];
                $asaasRes = $asaas->updatePayment($charge['asaas_payment_id'], $asaasData);
                if (!empty($asaasRes['invoiceUrl'])) {
                    $updatedInvoiceUrl = $asaasRes['invoiceUrl'];
                }
            }
        } catch (Exception $e) {
            error_log("Erro ao atualizar cobrança no Asaas: " . $e->getMessage());
            throw new Exception("Erro ao atualizar cobrança no Asaas: " . $e->getMessage());
        }
    }

    $pdo->beginTransaction();

    try {
        // Se houver client_id, atualizar também dados do cliente para manter consistência
        if (!empty($charge['client_id'])) {
            $stmtClient = $pdo->prepare("
                UPDATE clients 
                SET name = COALESCE(NULLIF(?, ''), name), 
                    email = COALESCE(NULLIF(?, ''), email), 
                    phone = COALESCE(NULLIF(?, ''), phone) 
                WHERE id = ?
            ");
            $stmtClient->execute([$customerName, $customerEmail, $customerPhone, $charge['client_id']]);
        }

        // Atualizar tabela one_time_charges
        $stmtUp = $pdo->prepare("
            UPDATE one_time_charges 
            SET customer_name = ?,
                customer_email = ?,
                customer_phone = ?,
                customer_document = ?,
                description = ?,
                notes = ?,
                due_date = ?,
                total_amount = ?,
                asaas_invoice_url = COALESCE(?, asaas_invoice_url)
            WHERE id = ?
        ");
        $stmtUp->execute([
            $customerName,
            $customerEmail,
            $customerPhone,
            $customerDocument,
            $description,
            $notes,
            $dueDate,
            $totalAmount,
            $updatedInvoiceUrl,
            $id
        ]);

        // Atualizar itens se fornecidos
        if (!empty($items) && is_array($items)) {
            $stmtDel = $pdo->prepare("DELETE FROM charge_items WHERE charge_id = ?");
            $stmtDel->execute([$id]);

            $stmtItem = $pdo->prepare("
                INSERT INTO charge_items (charge_id, description, quantity, unit_price, total_price, sort_order)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $sortOrder = 0;
            foreach ($items as $item) {
                $qty = floatval($item['quantity'] ?? 1);
                $unitPrice = floatval($item['unit_price'] ?? 0);
                $tot = $qty * $unitPrice;
                $stmtItem->execute([
                    $id,
                    trim($item['description'] ?? 'Serviço'),
                    $qty,
                    $unitPrice,
                    $tot,
                    $sortOrder++
                ]);
            }
        }

        $pdo->commit();

        echo json_encode([
            'success' => true,
            'message' => 'Cobrança atualizada com sucesso',
            'charge_id' => $id,
            'total_amount' => $totalAmount
        ]);

    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Cancelar cobrança
 */
function cancelCharge($pdo) {
    global $hideValues, $scopedToAllocated, $allocatedProjectIds;
    if ($hideValues) {
        throw new Exception('Seu perfil de acesso não permite cancelar cobranças.');
    }

    $id = $_GET['id'] ?? $_POST['id'] ?? 0;

    if (!$id) {
        throw new Exception('ID não informado');
    }

    $stmt = $pdo->prepare("SELECT asaas_payment_id, status, project_id FROM one_time_charges WHERE id = ?");
    $stmt->execute([$id]);
    $charge = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$charge) {
        throw new Exception('Cobrança não encontrada');
    }

    if ($scopedToAllocated && !in_array((int) ($charge['project_id'] ?? 0), $allocatedProjectIds, true)) {
        throw new Exception('Acesso negado');
    }

    // Se tiver ID do Asaas, tentar cancelar lá primeiro
    if (!empty($charge['asaas_payment_id']) && $charge['status'] !== 'paid') {
        try {
            require_once __DIR__ . '/checkout/AsaasAPI.php';
            require_once __DIR__ . '/load_asaas_config.php';
            
            $asaas = new AsaasAPI(ASAAS_API_KEY, ASAAS_SANDBOX);
            $asaas->cancelPayment($charge['asaas_payment_id']);
        } catch (Exception $e) {
            error_log("Erro ao cancelar no Asaas: " . $e->getMessage());
            // Se for erro de cobrança já paga ou inexistente, podemos querer avisar o usuário
            // mas aqui vamos permitir o cancelamento local
        }
    }
    
    $stmt = $pdo->prepare("
        UPDATE one_time_charges 
        SET status = 'cancelled' 
        WHERE id = ? AND status NOT IN ('paid', 'cancelled')
    ");
    
    $stmt->execute([$id]);
    
    if ($stmt->rowCount() === 0) {
        throw new Exception('Cobrança não pode ser cancelada (já paga ou já cancelada)');
    }
    
    echo json_encode([
        'success' => true,
        'message' => 'Cobrança cancelada com sucesso'
    ]);
}

/**
 * Deletar cobrança (remove do sistema e cancela no Asaas)
 */
function deleteCharge($pdo) {
    global $hideValues, $scopedToAllocated, $allocatedProjectIds;
    if ($hideValues) {
        throw new Exception('Seu perfil de acesso não permite excluir cobranças.');
    }

    $id = $_GET['id'] ?? $_POST['id'] ?? 0;

    if (!$id) {
        throw new Exception('ID não informado');
    }

    $stmt = $pdo->prepare("SELECT asaas_payment_id, status, project_id FROM one_time_charges WHERE id = ?");
    $stmt->execute([$id]);
    $charge = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$charge) {
        throw new Exception('Cobrança não encontrada');
    }

    if ($scopedToAllocated && !in_array((int) ($charge['project_id'] ?? 0), $allocatedProjectIds, true)) {
        throw new Exception('Acesso negado');
    }


    // Tentar cancelar no Asaas se houver ID
    if (!empty($charge['asaas_payment_id']) && $charge['status'] !== 'paid') {
        try {
            require_once __DIR__ . '/checkout/AsaasAPI.php';
            require_once __DIR__ . '/load_asaas_config.php';
            
            $asaas = new AsaasAPI(ASAAS_API_KEY, ASAAS_SANDBOX);
            $asaas->cancelPayment($charge['asaas_payment_id']);
        } catch (Exception $e) {
            error_log("Erro ao cancelar no Asaas durante deleção: " . $e->getMessage());
        }
    }
    
    $pdo->beginTransaction();
    try {
        // Deletar itens
        $stmt = $pdo->prepare("DELETE FROM charge_items WHERE charge_id = ?");
        $stmt->execute([$id]);
        
        // Deletar a cobrança
        $stmt = $pdo->prepare("DELETE FROM one_time_charges WHERE id = ?");
        $stmt->execute([$id]);
        
        $pdo->commit();
        
        echo json_encode([
            'success' => true,
            'message' => 'Cobrança removida com sucesso'
        ]);
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Estatísticas gerais
 */
function getStats($pdo) {
    global $hideValues;

    $stmt = $pdo->query("
        SELECT 
            COUNT(*) as total_count,
            SUM(total_amount) as total_amount,
            SUM(CASE WHEN status = 'pending' THEN total_amount ELSE 0 END) as pending_amount,
            SUM(CASE WHEN status = 'paid' THEN total_amount ELSE 0 END) as paid_amount,
            SUM(CASE WHEN status = 'overdue' THEN total_amount ELSE 0 END) as overdue_amount,
            COUNT(CASE WHEN status = 'pending' THEN 1 END) as pending_count,
            COUNT(CASE WHEN status = 'paid' THEN 1 END) as paid_count,
            COUNT(CASE WHEN status = 'overdue' THEN 1 END) as overdue_count
        FROM one_time_charges
    ");
    
    $stats = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($hideValues) {
        $stats['total_amount'] = null;
        $stats['pending_amount'] = null;
        $stats['paid_amount'] = null;
        $stats['overdue_amount'] = null;
    }

    echo json_encode([
        'success' => true,
        'stats' => $stats
    ]);
}

/**
 * Helper para renderizar o e-mail de fatura com dados reais
 */
function renderInvoiceEmail($pdo, $charge, $items, $paymentUrl, $customMessage = '', $customSubject = '') {
    // 1. Carregar configurações da empresa
    $settings = [];
    try {
        $stmtSet = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('company_name','company_email','company_phone','company_logo','company_website')");
        while ($row = $stmtSet->fetch(PDO::FETCH_ASSOC)) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
    } catch (Exception $e) {}

    $companyName = $settings['company_name'] ?? '3 Pixel Design';
    $companyEmail = $settings['company_email'] ?? 'contato@3pixeldesign.com.br';
    $companyPhone = $settings['company_phone'] ?? '';
    $companyLogo = $settings['company_logo'] ?? 'https://painel.3pixeldesign.com.br/assets/img/logo_login.png';
    if ($companyLogo && !str_starts_with($companyLogo, 'http')) {
        $companyLogo = 'https://painel.3pixeldesign.com.br/' . ltrim($companyLogo, '/');
    }

    $faturaId = $charge['id'];
    $valorFmt = 'R$ ' . number_format((float)($charge['total_amount'] ?? 0), 2, ',', '.');
    $vencFmt = !empty($charge['due_date']) ? date('d/m/Y', strtotime($charge['due_date'])) : '-';
    $clienteNome = $charge['customer_name'] ?? 'Cliente';
    $descricao = $charge['description'] ?? 'Serviço prestado';
    $projetoNome = $charge['project_name'] ?? '';

    // Linha de projeto
    $projetoLinhaHtml = '';
    // Linha/Bloco de Nota Fiscal (NFS-e) se disponível ou agendada
    $nfseLinhaHtml = '';
    $nfseBlocoHtml = '';
    $nfseData = ['tem_nota' => false, 'numero' => '', 'link' => '', 'status' => ''];
    try {
        $stmtNfe = $pdo->prepare("
            SELECT invoice_number, file_path, status 
            FROM project_invoices 
            WHERE (project_id = ? AND project_id > 0 AND (asaas_payment_id = ? OR notes LIKE ?))
               OR (asaas_payment_id = ? AND asaas_payment_id != '')
            ORDER BY id DESC LIMIT 1
        ");
        $payIdRef = $charge['asaas_payment_id'] ?? '';
        $stmtNfe->execute([
            (int)($charge['project_id'] ?? 0), 
            $payIdRef, 
            '%' . ($payIdRef ?: 'NOMATCH') . '%',
            $payIdRef
        ]);
        $nfseRow = $stmtNfe->fetch(PDO::FETCH_ASSOC);

        if ($nfseRow && !empty($nfseRow['file_path'])) {
            $nfseData = [
                'tem_nota' => true,
                'numero'   => $nfseRow['invoice_number'],
                'link'     => $nfseRow['file_path'],
                'status'   => $nfseRow['status'] ?? 'AUTHORIZED'
            ];
            $safeLink = htmlspecialchars($nfseRow['file_path'], ENT_QUOTES, 'UTF-8');
            $safeNum  = htmlspecialchars($nfseRow['invoice_number'], ENT_QUOTES, 'UTF-8');
            $nfseLinhaHtml = '<tr>
                <td style="padding: 14px 18px; font-size: 14px; color: #64748b; border-bottom: 1px solid #f1f5f9; vertical-align: middle;">Nota Fiscal (NFS-e):</td>
                <td style="padding: 14px 18px; font-size: 14px; color: #059669; font-weight: 600; border-bottom: 1px solid #f1f5f9;">
                    <a href="' . $safeLink . '" target="_blank" style="display: inline-flex; align-items: center; color: #059669; text-decoration: none; font-weight: 600; background: #ecfdf5; border: 1px solid #a7f3d0; padding: 4px 10px; border-radius: 6px; font-size: 13px;">
                        📄 Baixar NFS-e nº ' . $safeNum . '
                    </a>
                </td>
            </tr>';
            $nfseBlocoHtml = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin-bottom:6px;"><tr><td style="width:40px;vertical-align:top;padding-top:2px;"><div style="width:34px;height:34px;background:#ecfdf5;border-radius:50%;text-align:center;line-height:34px;font-size:15px;">&#129534;</div></td><td style="padding-left:12px;vertical-align:middle;"><p style="margin:0;font-size:11px;color:#94a3b8;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Nota Fiscal (NFS-e)</p><p style="margin:2px 0 0;font-size:15px;color:#059669;font-weight:700;">NFS-e nº ' . $safeNum . ' &mdash; <a href="' . $safeLink . '" target="_blank" style="color:#059669;text-decoration:underline;font-weight:700;">Baixar Nota Fiscal (PDF) &rarr;</a></p></td></tr></table>';
        } elseif ($nfseRow) {
            $safeNum = htmlspecialchars($nfseRow['invoice_number'] ?? '', ENT_QUOTES, 'UTF-8');
            $nfseData['status'] = $nfseRow['status'] ?? 'SCHEDULED';
            $nfseData['numero'] = $nfseRow['invoice_number'] ?? '';
            $nfseBlocoHtml = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin-bottom:6px;"><tr><td style="width:40px;vertical-align:top;padding-top:2px;"><div style="width:34px;height:34px;background:#ecfdf5;border-radius:50%;text-align:center;line-height:34px;font-size:15px;">&#129534;</div></td><td style="padding-left:12px;vertical-align:middle;"><p style="margin:0;font-size:11px;color:#94a3b8;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Nota Fiscal (NFS-e)</p><p style="margin:2px 0 0;font-size:14px;color:#059669;font-weight:700;">' . ($safeNum ? "NFS-e nº {$safeNum} &mdash; " : '') . 'Emitida e disponível na página da fatura</p></td></tr></table>';
        }
    } catch (Throwable $e) {}
    if (!empty($projetoNome)) {
        $projetoLinhaHtml = '<tr>
            <td style="padding: 14px 18px; font-size: 14px; color: #64748b; border-bottom: 1px solid #f1f5f9; vertical-align: top;">Projeto:</td>
            <td style="padding: 14px 18px; font-size: 14px; color: #0f172a; font-weight: 600; border-bottom: 1px solid #f1f5f9;">' . htmlspecialchars($projetoNome, ENT_QUOTES, 'UTF-8') . '</td>
        </tr>';
    }

    // Bloco de mensagem personalizada
    $mensagemBlocoHtml = '';
    if (!empty($customMessage)) {
        $mensagemBlocoHtml = '<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="background-color: #f5f3ff; border-left: 4px solid #7c3aed; border-radius: 0 10px 10px 0; margin-bottom: 24px;">
            <tr>
                <td style="padding: 16px 20px;">
                    <div style="font-size: 12px; font-weight: 700; color: #6d28d9; text-transform: uppercase; margin-bottom: 4px;">💬 Mensagem da equipe:</div>
                    <div style="font-size: 14px; color: #3730a3; line-height: 1.6;">' . nl2br(htmlspecialchars($customMessage, ENT_QUOTES, 'UTF-8')) . '</div>
                </td>
            </tr>
        </table>';
    }

    // Tabela detalhada de itens
    $itensBlocoHtml = '';
    if (!empty($items) && is_array($items) && count($items) > 0) {
        $rowsHtml = '';
        foreach ($items as $it) {
            $itDesc = htmlspecialchars($it['description'] ?? '', ENT_QUOTES, 'UTF-8');
            $itQty = floatval($it['quantity'] ?? 1);
            $itTotal = 'R$ ' . number_format(floatval($it['total_price'] ?? 0), 2, ',', '.');
            $rowsHtml .= '<tr>
                <td style="padding: 10px 16px; font-size: 13px; color: #334155; border-bottom: 1px solid #e2e8f0;">' . $itDesc . '</td>
                <td style="padding: 10px 16px; font-size: 13px; color: #64748b; text-align: center; border-bottom: 1px solid #e2e8f0;">' . $itQty . '</td>
                <td style="padding: 10px 16px; font-size: 13px; color: #0f172a; font-weight: 600; text-align: right; border-bottom: 1px solid #e2e8f0;">' . $itTotal . '</td>
            </tr>';
        }
        $itensBlocoHtml = '<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="background-color: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; margin-bottom: 28px; overflow: hidden;">
            <thead>
                <tr style="background-color: #f8fafc; border-bottom: 1px solid #e2e8f0;">
                    <th style="padding: 10px 16px; text-align: left; font-size: 12px; font-weight: 700; color: #475569; text-transform: uppercase;">Item</th>
                    <th style="padding: 10px 16px; text-align: center; font-size: 12px; font-weight: 700; color: #475569; text-transform: uppercase;">Qtd</th>
                    <th style="padding: 10px 16px; text-align: right; font-size: 12px; font-weight: 700; color: #475569; text-transform: uppercase;">Total</th>
                </tr>
            </thead>
            <tbody>' . $rowsHtml . '</tbody>
        </table>';
    }

    // 2. Buscar template no banco ou fallback em arquivo
    $templateRow = null;
    try {
        $stmtTpl = $pdo->prepare("SELECT id, template_key, subject, body_html FROM email_templates 
            WHERE template_key IN ('finance_invoice_send', 'finance_invoice_created') 
            ORDER BY FIELD(template_key, 'finance_invoice_send', 'finance_invoice_created') LIMIT 1");
        $stmtTpl->execute();
        $templateRow = $stmtTpl->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    $rawHtml = !empty($templateRow['body_html']) ? $templateRow['body_html'] : '';
    if (empty($rawHtml)) {
        $fallbackPath = __DIR__ . '/templates/email_fatura_template.html';
        if (file_exists($fallbackPath)) {
            $rawHtml = file_get_contents($fallbackPath);
        }
    }

    // Assunto
    $subject = $customSubject;
    if (empty($subject)) {
        $subject = !empty($templateRow['subject']) 
            ? $templateRow['subject'] 
            : "Sua Fatura #{$faturaId} está disponível - {$valorFmt} | {$companyName}";
    }

    // Contexto para substituição
    $context = [
        'cliente' => [
            'nome' => $clienteNome,
            'email' => $charge['customer_email'] ?? '',
            'documento' => $charge['customer_document'] ?? '',
            'telefone' => $charge['customer_phone'] ?? ''
        ],
        'fatura' => [
            'id' => $faturaId,
            'numero' => $faturaId,
            'valor' => $valorFmt,
            'vencimento' => $vencFmt,
            'descricao' => $descricao,
            'link' => $paymentUrl,
            'link_asaas' => $charge['asaas_invoice_url'] ?? '',
            'status' => $charge['status'] ?? 'pending',
            'mensagem_bloco_html' => $mensagemBlocoHtml,
            'projeto_linha_html' => $projetoLinhaHtml,
            'nfse_linha_html' => $nfseLinhaHtml,
            'nfse_bloco_html' => $nfseBlocoHtml,
            'nfse_numero' => $nfseData['numero'] ?? '',
            'nfse_link' => $nfseData['link'] ?? '',
            'nfse_status' => $nfseData['status'] ?? '',
            'itens_bloco_html' => $itensBlocoHtml,
            'mensagem_personalizada' => $customMessage
        ],
        'projeto' => [
            'nome' => $projetoNome,
            'status' => ''
        ],
        'company_name' => $companyName,
        'company_email' => $companyEmail,
        'company_phone' => $companyPhone,
        'logo_url' => $companyLogo,
        'data_atual' => date('d/m/Y'),
        'ano_atual' => date('Y'),
        'site_url' => 'https://painel.3pixeldesign.com.br'
    ];

    require_once __DIR__ . '/classes/EmailTemplateRenderer.php';
    $renderer = new EmailTemplateRenderer();
    $rendered = $renderer->render([
        'subject' => $subject,
        'body_html' => $rawHtml,
        'body_text' => ''
    ], $context);

    return [
        'template_id' => $templateRow['id'] ?? null,
        'subject' => $rendered['subject'],
        'html' => $rendered['html']
    ];
}

/**
 * Gerar prévia do e-mail de fatura
 */
function previewInvoiceEmail($pdo) {
    global $scopedToAllocated, $allocatedProjectIds;

    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    if (!$id) {
        throw new Exception('ID da cobrança não informado');
    }

    $stmt = $pdo->prepare("SELECT * FROM charges_view WHERE id = ?");
    $stmt->execute([$id]);
    $charge = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$charge) {
        throw new Exception('Cobrança não encontrada');
    }

    if ($scopedToAllocated && !in_array((int)($charge['project_id'] ?? 0), $allocatedProjectIds, true)) {
        throw new Exception('Acesso negado: projeto fora da sua alocação.');
    }

    $stmt = $pdo->prepare("SELECT * FROM charge_items WHERE charge_id = ? ORDER BY sort_order");
    $stmt->execute([$id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $customMessage = trim($_GET['custom_message'] ?? $_POST['custom_message'] ?? '');
    $customSubject = trim($_GET['subject'] ?? $_POST['subject'] ?? '');

    $paymentUrl = "https://painel.3pixeldesign.com.br/pagar.php?id={$charge['id']}";
    $rendered = renderInvoiceEmail($pdo, $charge, $items, $paymentUrl, $customMessage, $customSubject);

    echo json_encode([
        'success' => true,
        'charge_id' => $charge['id'],
        'to' => $charge['customer_email'],
        'subject' => $rendered['subject'],
        'html' => $rendered['html'],
        'payment_url' => $paymentUrl,
        'customer_name' => $charge['customer_name']
    ]);
}

/**
 * Enviar fatura por e-mail para o cliente
 */
function sendInvoiceEmail($pdo, $userId) {
    global $scopedToAllocated, $allocatedProjectIds;

    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput, true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $id = (int)($input['charge_id'] ?? $input['id'] ?? 0);
    if (!$id) {
        throw new Exception('ID da cobrança não informado');
    }

    $stmt = $pdo->prepare("SELECT * FROM charges_view WHERE id = ?");
    $stmt->execute([$id]);
    $charge = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$charge) {
        throw new Exception('Cobrança não encontrada');
    }

    if ($scopedToAllocated && !in_array((int)($charge['project_id'] ?? 0), $allocatedProjectIds, true)) {
        throw new Exception('Acesso negado: projeto fora da sua alocação.');
    }

    $stmt = $pdo->prepare("SELECT * FROM charge_items WHERE charge_id = ? ORDER BY sort_order");
    $stmt->execute([$id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $toEmail = trim($input['to_email'] ?? $input['to'] ?? $charge['customer_email'] ?? '');
    if (empty($toEmail) || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        throw new Exception('Destinatário inválido ou não informado. Verifique o e-mail do cliente.');
    }

    $ccEmail = trim($input['cc_email'] ?? $input['cc'] ?? '');
    $customSubject = trim($input['subject'] ?? '');
    $customMessage = trim($input['custom_message'] ?? $input['message'] ?? '');

    $paymentUrl = "https://painel.3pixeldesign.com.br/pagar.php?id={$charge['id']}";
    $rendered = renderInvoiceEmail($pdo, $charge, $items, $paymentUrl, $customMessage, $customSubject);

    require_once __DIR__ . '/classes/MailSender.php';
    $mailer = new MailSender();

    $message = [
        'to' => [$toEmail],
        'cc' => (!empty($ccEmail) && filter_var($ccEmail, FILTER_VALIDATE_EMAIL)) ? [$ccEmail] : [],
        'subject' => $rendered['subject'],
        'html' => $rendered['html'],
        'text' => strip_tags($rendered['html'])
    ];

    $result = $mailer->send($message);

    if (!empty($result['success'])) {
        // Registrar em email_logs
        try {
            $stmtLog = $pdo->prepare("INSERT INTO email_logs 
                (event_code, template_id, to_emails, cc_emails, subject, body_html, body_text, status, sent_at, created_at)
                VALUES ('INVOICE_SENT', ?, ?, ?, ?, ?, ?, 'sent', NOW(), NOW())");
            $stmtLog->execute([
                $rendered['template_id'] ?? null,
                $toEmail,
                $ccEmail ?: null,
                $rendered['subject'],
                $rendered['html'],
                strip_tags($rendered['html'])
            ]);
        } catch (Exception $e) {
            error_log("Erro ao salvar log de email de fatura: " . $e->getMessage());
        }

        echo json_encode([
            'success' => true,
            'message' => "Fatura enviada com sucesso para {$toEmail}!",
            'to' => $toEmail
        ]);
    } else {
        $errMsg = $result['error'] ?? 'Erro desconhecido ao disparar e-mail';
        try {
            $stmtLog = $pdo->prepare("INSERT INTO email_logs 
                (event_code, template_id, to_emails, cc_emails, subject, body_html, body_text, status, error_message, created_at)
                VALUES ('INVOICE_SENT', ?, ?, ?, ?, ?, ?, 'failed', ?, NOW())");
            $stmtLog->execute([
                $rendered['template_id'] ?? null,
                $toEmail,
                $ccEmail ?: null,
                $rendered['subject'],
                $rendered['html'],
                strip_tags($rendered['html']),
                $errMsg
            ]);
        } catch (Exception $e) {}

        throw new Exception('Falha ao enviar e-mail: ' . $errMsg);
    }
}
?>
