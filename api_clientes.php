<?php

// API para gerenciar clientes
header('Content-Type: application/json; charset=utf-8');

session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Não autorizado']);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/helpers/permission_restrictions.php';
// Carrega configurações (.env) e dados do Asaas
$config = require __DIR__ . '/config/config.php';

try {
    $pdo = Database::getInstance()->getConnection();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erro de conexão com o banco: ' . $e->getMessage()]);
    exit;
}

/**
 * Helpers de configuração dinâmica
 */
function columnExists(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `$table`");
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return in_array($column, $columns);
    } catch (Throwable $e) {
        return false;
    }
}

// Variáveis globais usadas ao longo do arquivo
$asaasApiKey  = $config['asaas']['api_key'] ?? '';
$asaasEnv     = strtolower($config['asaas']['env'] ?? 'production');
$asaasBaseUrl = $config['asaas']['base_url'] ?? ($asaasEnv === 'production'
    ? 'https://www.asaas.com/api/v3'
    : 'https://sandbox.asaas.com/api/v3');

require_once __DIR__ . '/helpers/client_alias_helper.php';
ensureClientAliasSchema($pdo);

// Flags de colunas opcionais (evita notices e facilita compatibilidade de schema)
$hasAsaasCustomerColumn  = columnExists($pdo, 'clients', 'asaas_customer_id');
$hasClientUserIdColumn   = columnExists($pdo, 'clients', 'user_id');
$hasPrimaryUserIdColumn  = columnExists($pdo, 'clients', 'primary_user_id');
$hasUsersMustChangeColumn = columnExists($pdo, 'users', 'must_change_password');
$hasUsersStatusColumn     = columnExists($pdo, 'users', 'status');

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'list':
        listarClientes();
        break;
    case 'create':
        criarCliente();
        break;
    case 'delete':
        excluirCliente();
        break;
    case 'create_user':
        criarUsuarioCliente();
        break;
    case 'merge':
        mesclarClientes();
        break;
    case 'list_aliases':
        listarAliasesCliente();
        break;
    case 'add_alias':
        adicionarAliasCliente();
        break;
    case 'remove_alias':
        removerAliasCliente();
        break;
    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Ação inválida']);
        break;
}

function listarClientes() {
    global $pdo;
    
    try {
        $excludeMerged = isset($_GET['exclude_merged']) && $_GET['exclude_merged'] === '1';
        $scopedToAllocated = userMustScopeToAllocatedProjects()
            || (($_GET['scope'] ?? '') === 'tickets' && userMustScopeChamadosToAllocated());

        $conditions = [];
        $params = [];

        if ($excludeMerged) {
            $conditions[] = "status != 'merged' AND (merged_into_client_id IS NULL OR merged_into_client_id = 0)";
        }

        if ($scopedToAllocated) {
            $allocatedClientIds = getAllocatedClientIds($pdo, $_SESSION['user_id']);
            if (empty($allocatedClientIds)) {
                echo json_encode(['success' => true, 'clients' => []]);
                return;
            }
            $conditions[] = "id IN (" . implode(',', array_fill(0, count($allocatedClientIds), '?')) . ")";
            $params = array_merge($params, $allocatedClientIds);
        }

        $sql = "SELECT id, name, email, cpf_cnpj, phone, mobile_phone, city, state, status, asaas_customer_id, asaas_id, merged_into_client_id FROM clients";
        if (!empty($conditions)) {
            $sql .= " WHERE " . implode(' AND ', $conditions);
        }
        $sql .= " ORDER BY name ASC";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $stmt->execute();
        $clients = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo json_encode([
            'success' => true,
            'clients' => $clients
        ]);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao listar clientes: ' . $e->getMessage()]);
    }
}

// Função para validar CPF
function validarCPF($cpf) {
    $cpf = preg_replace('/[^0-9]/', '', $cpf);
    
    if (strlen($cpf) != 11) return false;
    if (preg_match('/(\d)\1{10}/', $cpf)) return false; // CPFs com todos dígitos iguais
    
    // Validar primeiro dígito
    $soma = 0;
    for ($i = 0; $i < 9; $i++) {
        $soma += $cpf[$i] * (10 - $i);
    }
    $resto = $soma % 11;
    $digito1 = ($resto < 2) ? 0 : 11 - $resto;
    
    if ($cpf[9] != $digito1) return false;
    
    // Validar segundo dígito
    $soma = 0;
    for ($i = 0; $i < 10; $i++) {
        $soma += $cpf[$i] * (11 - $i);
    }
    $resto = $soma % 11;
    $digito2 = ($resto < 2) ? 0 : 11 - $resto;
    
    if ($cpf[10] != $digito2) return false;
    
    return true;
}

// Função para validar CNPJ
function validarCNPJ($cnpj) {
    $cnpj = preg_replace('/[^0-9]/', '', $cnpj);
    
    if (strlen($cnpj) != 14) return false;
    if (preg_match('/(\d)\1{13}/', $cnpj)) return false;
    
    // Validar primeiro dígito
    $soma = 0;
    $peso = 5;
    for ($i = 0; $i < 12; $i++) {
        $soma += $cnpj[$i] * $peso;
        $peso = ($peso == 2) ? 9 : $peso - 1;
    }
    $resto = $soma % 11;
    $digito1 = ($resto < 2) ? 0 : 11 - $resto;
    
    if ($cnpj[12] != $digito1) return false;
    
    // Validar segundo dígito
    $soma = 0;
    $peso = 6;
    for ($i = 0; $i < 13; $i++) {
        $soma += $cnpj[$i] * $peso;
        $peso = ($peso == 2) ? 9 : $peso - 1;
    }
    $resto = $soma % 11;
    $digito2 = ($resto < 2) ? 0 : 11 - $resto;
    
    if ($cnpj[13] != $digito2) return false;
    
    return true;
}

function criarCliente() {
    global $pdo, $asaasApiKey, $asaasBaseUrl, $hasAsaasCustomerColumn, $hasClientUserIdColumn, $hasPrimaryUserIdColumn, $hasUsersMustChangeColumn, $hasUsersStatusColumn;
    
    $data = json_decode(file_get_contents('php://input'), true);
    
    if (!$data) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Dados não fornecidos']);
        return;
    }
    
    // Normalizar campos opcionais (sem obrigatoriedade)
    $data['name']        = trim((string)($data['name'] ?? ''));
    $data['cpfCnpj']     = trim((string)($data['cpfCnpj'] ?? ''));
    $data['email']       = trim((string)($data['email'] ?? ''));
    $data['mobilePhone'] = trim((string)($data['mobilePhone'] ?? ''));

    if ($data['name'] === '') {
        $data['name'] = 'Cliente ' . date('d/m/Y H:i');
    }

    // Validar CPF/CNPJ apenas se informado
    $personType = $data['personType'] ?? 'FISICA';
    if ($data['cpfCnpj'] !== '') {
        if ($personType === 'FISICA') {
            if (!validarCPF($data['cpfCnpj'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'CPF inválido']);
                return;
            }
        } else {
            if (!validarCNPJ($data['cpfCnpj'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'CNPJ inválido']);
                return;
            }
        }
    }

    try {
        // Verificar se CPF/CNPJ já existe (apenas se informado)
        if ($data['cpfCnpj'] !== '') {
            $stmt = $pdo->prepare("SELECT id FROM clients WHERE cpf_cnpj = ?");
            $stmt->execute([$data['cpfCnpj']]);
            if ($stmt->fetch()) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'CPF/CNPJ já cadastrado']);
                return;
            }
        }

        // Verificar se email já existe (apenas se informado)
        if ($data['email'] !== '') {
            $stmt = $pdo->prepare("SELECT id FROM clients WHERE email = ?");
            $stmt->execute([$data['email']]);
            if ($stmt->fetch()) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'E-mail já cadastrado']);
                return;
            }
            $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $stmt->execute([$data['email']]);
            if ($stmt->fetch()) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'E-mail ja cadastrado como usuario']);
                return;
            }
        }

        
        $asaasId = null;
        
        // Criar cliente no Asaas apenas se API Key e CPF/CNPJ estiverem informados
        if (!empty($asaasApiKey) && $data['cpfCnpj'] !== '') {
            // Preparar dados básicos
            $asaasData = [
                'name' => $data['name'],
                'cpfCnpj' => $data['cpfCnpj'],
                'personType' => $data['personType'] ?? 'FISICA'
            ];
            
            // Email é obrigatório no Asaas
            if (!empty($data['email'])) {
                $asaasData['email'] = $data['email'];
            }
            
            // Telefone celular (formato: apenas números)
            if (!empty($data['mobilePhone'])) {
                $asaasData['mobilePhone'] = preg_replace('/[^0-9]/', '', $data['mobilePhone']);
            }
            
            // Adicionar campos opcionais se fornecidos
            if (!empty($data['phone'])) {
                $asaasData['phone'] = preg_replace('/[^0-9]/', '', $data['phone']);
            }
            if (!empty($data['postalCode'])) {
                $asaasData['postalCode'] = preg_replace('/[^0-9]/', '', $data['postalCode']);
            }
            if (!empty($data['address'])) {
                $asaasData['address'] = $data['address'];
            }
            if (!empty($data['addressNumber'])) {
                $asaasData['addressNumber'] = $data['addressNumber'];
            }
            if (!empty($data['complement'])) {
                $asaasData['complement'] = $data['complement'];
            }
            if (!empty($data['province'])) {
                $asaasData['province'] = $data['province'];
            }
            if (!empty($data['city'])) {
                $asaasData['city'] = $data['city'];
            }
            if (!empty($data['state'])) {
                $asaasData['state'] = $data['state'];
            }
            
            // Log dos dados enviados
            error_log("Dados enviados para Asaas: " . json_encode($asaasData));
            
            $ch = curl_init($asaasBaseUrl . '/customers');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($asaasData));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                'access_token: ' . $asaasApiKey
            ]);
            
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            
            // Log para debug
            error_log("Asaas API Response - HTTP Code: $httpCode");
            error_log("Asaas API Response - Body: $response");
            if ($curlError) {
                error_log("Asaas API cURL Error: $curlError");
            }
            
            // Asaas retorna 200 ou 201 para sucesso
            if ($httpCode === 200 || $httpCode === 201) {
                $asaasResponse = json_decode($response, true);
                $asaasId = $asaasResponse['id'] ?? null;
                error_log("Cliente criado no Asaas com ID: $asaasId");
            } else {
                // Log estendido para diagnóstico
                error_log("[ASAAS][CLIENT_CREATE] HTTP $httpCode | Body: $response | Payload: " . json_encode($asaasData));
                
                $msg = 'Falha ao criar cliente no Asaas.';
                $respObj = json_decode($response, true);
                if (isset($respObj['errors'][0]['description'])) {
                    $msg .= ' ' . $respObj['errors'][0]['description'];
                }
                
                http_response_code($httpCode ?: 400);
                echo json_encode(['success' => false, 'message' => $msg, 'asaas_http_code' => $httpCode, 'asaas_body' => $respObj ?: $response]);
                return;
            }
        }
        
        $pdo->beginTransaction();
        $userId = null;
        if ($data['email'] !== '') {
            // Criar usuario de login (tabela users) apenas se houver e-mail
            $defaultPassword = preg_replace('/[^0-9]/', '', $data['cpfCnpj']) ?: bin2hex(random_bytes(6));
            $hashedPassword = password_hash($defaultPassword, PASSWORD_DEFAULT);

            $userColumns = ['name', 'email', 'password', 'role'];
            $userParams = [$data['name'], $data['email'], $hashedPassword, 'client'];

            if ($hasUsersStatusColumn) {
                $userColumns[] = 'status';
                $userParams[] = 'active';
            }

            if ($hasUsersMustChangeColumn) {
                $userColumns[] = 'must_change_password';
                $userParams[] = 1;
            }

            $userPlaceholders = implode(', ', array_fill(0, count($userColumns), '?'));
            $stmt = $pdo->prepare("INSERT INTO users (" . implode(', ', $userColumns) . ") VALUES ($userPlaceholders)");
            $stmt->execute($userParams);
            $userId = $pdo->lastInsertId();
        }

        // Inserir cliente no banco de dados
        $asaasCustomerId = $asaasId;
        $columns = ['asaas_id'];
        $params = [$asaasId];
        if ($hasClientUserIdColumn) {
            $columns[] = 'user_id';
            $params[] = $userId;
        }
        if ($hasAsaasCustomerColumn) {
            $columns[] = 'asaas_customer_id';
            $params[] = $asaasCustomerId;
        }
        $columns = array_merge($columns, [
            'name',
            'email',
            'cpf_cnpj',
            'phone',
            'mobile_phone',
            'postal_code',
            'address',
            'city',
            'state',
            'status',
            'origin',
            'billing_notify_email',
            'billing_notify_whatsapp',
            'created_at',
            'updated_at'
        ]);
        
        $fullAddress = $data['address'] ?? '';
        if (!empty($data['addressNumber'])) {
            $fullAddress .= ', ' . $data['addressNumber'];
        }
        if (!empty($data['complement'])) {
            $fullAddress .= ' - ' . $data['complement'];
        }
        if (!empty($data['province'])) {
            $fullAddress .= ', ' . $data['province'];
        }
        
        $now = date('Y-m-d H:i:s');
        $params = array_merge($params, [
            $data['name'],
            $data['email'] !== '' ? $data['email'] : null,
            $data['cpfCnpj'] !== '' ? $data['cpfCnpj'] : null,
            !empty($data['phone']) ? $data['phone'] : null,
            $data['mobilePhone'] !== '' ? $data['mobilePhone'] : null,
            $data['postalCode'] ?? null,
            $fullAddress ?: null,
            $data['city'] ?? null,
            $data['state'] ?? null,
            'active',
            (!empty($asaasId) ? 'asaas' : 'manual'),
            isset($data['billing_notify_email']) ? (int)$data['billing_notify_email'] : 1,
            isset($data['billing_notify_whatsapp']) ? (int)$data['billing_notify_whatsapp'] : 1,
            $now,
            $now
        ]);

        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $stmt = $pdo->prepare("INSERT INTO clients (" . implode(', ', $columns) . ") VALUES ($placeholders)");
        $stmt->execute($params);
        
        $clientId = $pdo->lastInsertId();
        
        // Criar usuário principal automaticamente
        // IMPORTANTE: Sub-usuários NÃO são sincronizados com Asaas
        // Apenas o cliente principal é sincronizado (acima)
        // Sub-usuários são apenas para acesso ao sistema
        $primaryUserId = null;
        if ($data['email'] !== '') {
        try {
            // Senha padrão: CPF/CNPJ sem formatação (ou aleatória se não informado)
            $defaultPassword = preg_replace('/[^0-9]/', '', $data['cpfCnpj']) ?: bin2hex(random_bytes(6));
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
                $data['name'],
                $data['email'],
                $data['phone'] ?? null,
                $data['mobilePhone'],
                $hashedPassword
            ]);
            
            $primaryUserId = $pdo->lastInsertId();
            
            // Atualizar cliente com o ID do usuário principal
            if ($hasPrimaryUserIdColumn) {
                $stmt = $pdo->prepare("UPDATE clients SET primary_user_id = ? WHERE id = ?");
                $stmt->execute([$primaryUserId, $clientId]);
            }
            
            error_log("Usuário principal criado - ID: $primaryUserId, Email: {$data['email']}, Senha padrão: $defaultPassword");
            
        } catch (Exception $e) {
            error_log("Erro ao criar usuário principal: " . $e->getMessage());
            // Não falha a criação do cliente se houver erro ao criar usuário
        }
        }
        
        $pdo->commit();
        $responseData = [
            'success' => true,
            'message' => 'Cliente criado com sucesso',
            'client_id' => $clientId,
            'user_id' => $userId ?? null,
            'asaas_id' => $asaasId,
            'primary_user_id' => $primaryUserId,
            'default_password' => preg_replace('/[^0-9]/', '', $data['cpfCnpj'])
        ];
        
        // Log de sucesso
        error_log("Cliente criado com sucesso - ID: $clientId, Asaas ID: " . ($asaasId ?? 'não sincronizado'));
        
        echo json_encode($responseData);
        
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao criar cliente: ' . $e->getMessage()]);
    }
}

function excluirCliente() {
    global $pdo;
    
    $id = $_GET['id'] ?? null;
    
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ID do cliente não informado']);
        return;
    }
    
    try {
        // Verificar se o cliente existe
        $stmt = $pdo->prepare("SELECT * FROM clients WHERE id = ?");
        $stmt->execute([$id]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$client) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Cliente não encontrado']);
            return;
        }

        // Verificar se tem projeto com cobrança PAGA
        $stmtCheck = $pdo->prepare("
            SELECT COUNT(*) 
            FROM one_time_charges 
            WHERE client_id = ? AND status = 'paid'
        ");
        $stmtCheck->execute([$id]);
        if ($stmtCheck->fetchColumn() > 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Este cliente possui projetos com cobranças pagas e não pode ser excluído.']);
            return;
        }
        
        // Excluir assinaturas relacionadas
        $stmt = $pdo->prepare("DELETE FROM subscriptions WHERE client_id = ?");
        $stmt->execute([$id]);
        
        // Excluir usuário relacionado
        // Tenta obter o ID do usuário da coluna user_id
        $userIdToDelete = $client['user_id'] ?? null;
        
        // Se user_id estiver vazio, tenta encontrar pelo email (fallback de segurança)
        if (empty($userIdToDelete) && !empty($client['email'])) {
            // Verifica na tabela users se existe um 'client' com este email
            $stmtUser = $pdo->prepare("SELECT id FROM users WHERE email = ? AND role = 'client'");
            $stmtUser->execute([$client['email']]);
            $userFound = $stmtUser->fetch(PDO::FETCH_ASSOC);
            if ($userFound) {
                $userIdToDelete = $userFound['id'];
            }
        }

        if (!empty($userIdToDelete)) {
            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$userIdToDelete]);
        }
        
        // Excluir cliente
        $stmt = $pdo->prepare("DELETE FROM clients WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true, 'message' => 'Cliente excluído com sucesso']);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao excluir cliente: ' . $e->getMessage()]);
    }
}

function criarUsuarioCliente() {
    global $pdo;
    
    $data = json_decode(file_get_contents('php://input'), true);
    
    if (!$data || !isset($data['client_id'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Dados incompletos']);
        return;
    }
    
    $clientId = $data['client_id'];
    
    try {
        // Buscar dados do cliente
        $stmt = $pdo->prepare("SELECT * FROM clients WHERE id = ?");
        $stmt->execute([$clientId]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$client) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Cliente não encontrado']);
            return;
        }
        
        // Verificar se já tem usuário
        if (!empty($client['user_id'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Cliente já possui usuário criado']);
            return;
        }
        
        // Verificar se tem CPF/CNPJ
        if (empty($client['cpf_cnpj'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Cliente não possui CPF/CNPJ cadastrado']);
            return;
        }
        
        // Verificar se o email já está em uso
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$client['email']]);
        if ($stmt->fetch()) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Email já está em uso por outro usuário']);
            return;
        }
        
        // Usar CPF/CNPJ como senha padrão (apenas números)
        $defaultPassword = preg_replace('/[^0-9]/', '', $client['cpf_cnpj']);
        $hashedPassword = password_hash($defaultPassword, PASSWORD_DEFAULT);
        
        $stmt = $pdo->prepare("
            INSERT INTO users (name, email, password, role, must_change_password, created_at, updated_at)
            VALUES (?, ?, ?, 'client', 1, NOW(), NOW())
        ");
        $stmt->execute([$client['name'], $client['email'], $hashedPassword]);
        
        $userId = $pdo->lastInsertId();
        
        // Atualizar cliente com o user_id
        $stmt = $pdo->prepare("UPDATE clients SET user_id = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$userId, $clientId]);
        
        echo json_encode([
            'success' => true,
            'message' => 'Usuário criado com sucesso',
            'email' => $client['email'],
            'default_password' => $defaultPassword,
            'user_id' => $userId
        ]);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao criar usuário: ' . $e->getMessage()]);
    }
}

/**
 * Mesclar um ou mais clientes secundários em um cliente principal
 */
function mesclarClientes() {
    global $pdo;
    
    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $targetId = !empty($input['target_client_id']) ? (int)$input['target_client_id'] : 0;
    $sourceIds = $input['source_client_ids'] ?? [];
    if (!is_array($sourceIds) && !empty($sourceIds)) {
        $sourceIds = [(int)$sourceIds];
    }
    $sourceIds = array_values(array_filter(array_map('intval', $sourceIds), fn($id) => $id > 0 && $id !== $targetId));
    
    if (!$targetId || empty($sourceIds)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Cliente de destino e ao menos um cliente de origem são obrigatórios.']);
        return;
    }
    
    try {
        ensureClientAliasSchema($pdo);
        
        // Verificar se cliente de destino existe
        $stmt = $pdo->prepare("SELECT id, name, asaas_customer_id, asaas_id, cpf_cnpj FROM clients WHERE id = ?");
        $stmt->execute([$targetId]);
        $targetClient = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$targetClient) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Cliente de destino não encontrado.']);
            return;
        }
        
        // Garantir que o próprio asaas_customer_id do targetClient esteja na tabela de aliases
        $targetAsaasId = $targetClient['asaas_customer_id'] ?? $targetClient['asaas_id'] ?? null;
        if (!empty($targetAsaasId)) {
            $stmt = $pdo->prepare("
                INSERT IGNORE INTO client_asaas_aliases (client_id, asaas_customer_id, description) 
                VALUES (?, ?, ?)
            ");
            $targetDesc = $targetClient['name'] . (!empty($targetClient['cpf_cnpj']) ? ' (' . formatCpfCnpj($targetClient['cpf_cnpj']) . ')' : '');
            $stmt->execute([$targetId, $targetAsaasId, $targetDesc]);
        }
        
        $pdo->beginTransaction();
        
        $stats = [
            'projects' => 0,
            'one_time_charges' => 0,
            'manual_payments' => 0,
            'subscriptions' => 0,
            'support_tickets' => 0,
            'briefings' => 0,
            'documents' => 0,
            'aliases_created' => 0
        ];
        
        // Tabelas a migrar se existirem
        $tablesToUpdate = [
            'projects' => 'projects',
            'one_time_charges' => 'one_time_charges',
            'manual_payments' => 'manual_payments',
            'subscriptions' => 'subscriptions',
            'support_tickets' => 'support_tickets',
            'briefings' => 'briefings',
            'client_contacts' => 'client_contacts',
            'billing_logs' => 'billing_logs',
            'documents' => 'documents',
            'project_briefings' => 'project_briefings'
        ];
        
        foreach ($sourceIds as $sourceId) {
            $stmt = $pdo->prepare("SELECT * FROM clients WHERE id = ?");
            $stmt->execute([$sourceId]);
            $sourceClient = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$sourceClient) continue;
            
            // 1. Cadastrar IDs do Asaas do source como aliases do target
            $sourceAsaasIds = array_unique(array_filter([
                $sourceClient['asaas_customer_id'] ?? null,
                $sourceClient['asaas_id'] ?? null
            ]));
            
            $sourceDesc = $sourceClient['name'] . (!empty($sourceClient['cpf_cnpj']) ? ' (' . formatCpfCnpj($sourceClient['cpf_cnpj']) . ')' : '');
            
            foreach ($sourceAsaasIds as $sAsaasId) {
                $stmt = $pdo->prepare("
                    INSERT INTO client_asaas_aliases (client_id, asaas_customer_id, description)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE client_id = VALUES(client_id), description = VALUES(description)
                ");
                $stmt->execute([$targetId, $sAsaasId, $sourceDesc]);
                $stats['aliases_created']++;
            }
            
            // Reatribuir aliases que já apontavam para o sourceId
            $stmt = $pdo->prepare("UPDATE client_asaas_aliases SET client_id = ? WHERE client_id = ?");
            $stmt->execute([$targetId, $sourceId]);
            
            // 2. Transferir registros de todas as tabelas
            foreach ($tablesToUpdate as $tbl) {
                if (columnExists($pdo, $tbl, 'client_id')) {
                    $stmt = $pdo->prepare("UPDATE `$tbl` SET client_id = ? WHERE client_id = ?");
                    $stmt->execute([$targetId, $sourceId]);
                    if (isset($stats[$tbl])) {
                        $stats[$tbl] += $stmt->rowCount();
                    }
                }
            }
            
            // 3. Atualizar o cliente de origem
            $stmt = $pdo->prepare("
                UPDATE clients SET 
                    status = 'merged',
                    merged_into_client_id = ?,
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$targetId, $sourceId]);
        }
        
        $pdo->commit();
        
        // Log do sistema
        try {
            require_once __DIR__ . '/classes/Logger.php';
            $logger = new Logger($pdo);
            $logger->log('info', 'CLIENT_MERGE', "Perfis de cliente mesclados para ID {$targetId} ({$targetClient['name']})", [
                'target_id' => $targetId,
                'source_ids' => $sourceIds,
                'stats' => $stats
            ]);
        } catch (Throwable $e) {}
        
        echo json_encode([
            'success' => true,
            'message' => 'Clientes mesclados com sucesso!',
            'target_client' => $targetClient['name'],
            'stats' => $stats
        ]);
        
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao mesclar clientes: ' . $e->getMessage()]);
    }
}

/**
 * Listar aliases (IDs Asaas) de um cliente
 */
function listarAliasesCliente() {
    global $pdo;
    $clientId = (int)($_GET['client_id'] ?? 0);
    if (!$clientId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ID do cliente obrigatório']);
        return;
    }
    
    $aliases = getClientAsaasIds($pdo, $clientId);
    echo json_encode(['success' => true, 'aliases' => $aliases]);
}

/**
 * Adicionar alias manualmente
 */
function adicionarAliasCliente() {
    global $pdo;
    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $clientId = (int)($input['client_id'] ?? 0);
    $asaasId = trim($input['asaas_customer_id'] ?? '');
    $description = trim($input['description'] ?? '');
    
    if (!$clientId || empty($asaasId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Cliente e Asaas Customer ID são obrigatórios']);
        return;
    }
    
    ensureClientAliasSchema($pdo);
    
    try {
        $stmt = $pdo->prepare("
            INSERT INTO client_asaas_aliases (client_id, asaas_customer_id, description)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE client_id = VALUES(client_id), description = VALUES(description)
        ");
        $stmt->execute([$clientId, $asaasId, $description]);
        
        echo json_encode(['success' => true, 'message' => 'Conta Asaas vinculada com sucesso!']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao vincular conta: ' . $e->getMessage()]);
    }
}

/**
 * Remover alias
 */
function removerAliasCliente() {
    global $pdo;
    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $clientId = (int)($input['client_id'] ?? 0);
    $asaasId = trim($input['asaas_customer_id'] ?? '');
    
    if (!$clientId || empty($asaasId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Cliente e Asaas Customer ID são obrigatórios']);
        return;
    }
    
    try {
        $stmt = $pdo->prepare("DELETE FROM client_asaas_aliases WHERE client_id = ? AND asaas_customer_id = ?");
        $stmt->execute([$clientId, $asaasId]);
        
        echo json_encode(['success' => true, 'message' => 'Vínculo removido com sucesso']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Erro ao remover vínculo: ' . $e->getMessage()]);
    }
}
?>
