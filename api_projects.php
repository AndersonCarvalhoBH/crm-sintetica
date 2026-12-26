<?php
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/classes/WhmService.php';
require_once __DIR__ . '/classes/Logger.php';
require_once __DIR__ . '/helpers/automation_helper.php';

function notifyProjectStarted(PDO $pdo, $projectId) {
    if (!$projectId || !function_exists('triggerAutomation')) return;
    $stmt = $pdo->prepare("SELECT p.id, p.name, p.status, c.id as client_id, c.name as client_name, c.email as client_email FROM projects p JOIN clients c ON c.id = p.client_id WHERE p.id = ?");
    $stmt->execute([$projectId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || empty($row['client_email'])) return;

    triggerAutomation('project.started', [
        'project' => ['id' => $row['id'], 'name' => $row['name'], 'status' => $row['status']],
        'client' => ['id' => $row['client_id'], 'name' => $row['client_name'], 'email' => $row['client_email']],
        'email' => $row['client_email']
    ]);
}

session_start();

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Nao autorizado']);
    exit;
}

require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/helpers/permission_restrictions.php';

try {
    $pdo = Database::getInstance()->getConnection();
    $logger = new Logger($pdo);

    // Restrições de permissão (ver auditoria de permissões) — aplicadas nas actions
    // que listam/retornam projeto(s) para equipe interna, nunca para clientes ou impersonação de cliente.
    $isStaffImpersonation = !empty($_SESSION['_impersonating']) && (($_SESSION['_impersonated_type'] ?? '') === 'staff');
    $isInternalStaff = (($_SESSION['role'] ?? '') === 'admin') && (empty($_SESSION['_impersonating']) || $isStaffImpersonation);
    $scopedToAllocated = $isInternalStaff && (userMustScopeToAllocatedProjects() || ($action === 'list_all' && userMustScopeTarefasToAllocated()) || (($_GET['scope'] ?? '') === 'tickets' && userMustScopeChamadosToAllocated()));
    $allocatedProjectIds = $scopedToAllocated ? getUserRelatedProjectIds($pdo, $_SESSION['user_id']) : null;
    $hideProjectValues = $isInternalStaff && userMustHideClientValues();

    // Restrição para usuários do portal do cliente por perfil (Financeiro vs Produção)
    if (($_SESSION['role'] ?? '') === 'client') {
        $cRole = strtolower(trim($_SESSION['client_role'] ?? ''));
        if (empty($cRole) && !empty($_SESSION['user_id'])) {
            try {
                $stmtCR = $pdo->prepare("SELECT role FROM client_users WHERE id = ? LIMIT 1");
                $stmtCR->execute([$_SESSION['user_id']]);
                $cRole = strtolower(trim((string)$stmtCR->fetchColumn()));
            } catch (Exception $eCR) {}
        }
        $isProducaoContact = (strpos($cRole, 'prod') !== false || strpos($cRole, 'suport') !== false || strpos($cRole, 'ti') !== false || strpos($cRole, 'tecnic') !== false || strpos($cRole, 'operac') !== false || strpos($cRole, 'desenv') !== false);
        if ($isProducaoContact) {
            $hideProjectValues = true;
        }
        if (strpos($cRole, 'financ') !== false && in_array($action, ['list', 'get'])) {
            if ($action === 'list') {
                echo json_encode(['success' => true, 'projects' => []]);
                exit;
            }
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Perfil financeiro não tem acesso aos projetos técnicos.']);
            exit;
        }
    }

    // BillingManager
    require_once __DIR__ . '/classes/BillingManager.php';
    $config_all = require __DIR__ . '/config/config.php';
    $asaasApiKey = $config_all['asaas']['api_key'] ?? '';
    $asaasEnv = $config_all['asaas']['env'] ?? 'production';
    $billingManager = null;
    if (!empty($asaasApiKey)) {
        try {
            $billingManager = new BillingManager($pdo, $asaasApiKey, $asaasEnv);
        } catch (Throwable $e) {
            $logger->error('billing', 'Falha ao inicializar BillingManager: ' . $e->getMessage());
        }
    }
    
    $action = '';
    if (isset($_GET['action'])) $action = $_GET['action'];
    elseif (isset($_POST['action'])) $action = $_POST['action'];
    else {
        $inputJSON = json_decode(file_get_contents('php://input'), true);
        if (isset($inputJSON['action'])) {
            $action = $inputJSON['action'];
        }
    }
    $action = trim($action);

    function safeTableExists(PDO $pdo, $table) {
        try {
            $pdo->query("SELECT 1 FROM `$table` LIMIT 0");
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    function safeColumnExists(PDO $pdo, $table, $column) {
        try {
            $pdo->query("SELECT `$column` FROM `$table` LIMIT 0");
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    $planValueCol = 'price';
    if (safeColumnExists($pdo, 'plans', 'monthly_value')) $planValueCol = 'monthly_value';
    elseif (safeColumnExists($pdo, 'plans', 'monthly_price')) $planValueCol = 'monthly_price';

    $hasBilling = safeTableExists($pdo, 'project_billing');

    switch ($action) {
        case 'list_all':
            // Listar todos os projetos (usado pelo sistema de tarefas)
            $selectFields = [ "p.*", "c.name as client_name", "c.asaas_subscription_id", "pl.name as plan_name", "pl.`{$planValueCol}` as plan_price" ];
            $joins = "LEFT JOIN clients c ON c.id = p.client_id LEFT JOIN plans pl ON pl.id = p.plan_id";
            
            if ($hasBilling) {
                $selectFields[] = "pb.mode as billing_mode_db";
                $selectFields[] = "pb.plan_id as billing_plan_id";
                $selectFields[] = "pb.manual_amount";
                $selectFields[] = "pb.billing_cycle";
                $selectFields[] = "pb.next_billing_date";
                $selectFields[] = "pb.grace_period_days";
                $selectFields[] = "pb.is_active as billing_active";
                $selectFields[] = "otc.next_one_time_due";

                $joins = "
                    LEFT JOIN clients c ON c.id = p.client_id
                    LEFT JOIN (
                        SELECT project_id, MAX(id) as max_id 
                        FROM project_billing 
                        GROUP BY project_id
                    ) pbx ON pbx.project_id = p.id
                    LEFT JOIN project_billing pb ON pb.id = pbx.max_id
                    LEFT JOIN plans pl ON pl.id = COALESCE(pb.plan_id, p.plan_id)
                    LEFT JOIN (
                        SELECT project_id, MIN(due_date) as next_one_time_due
                        FROM one_time_charges
                        WHERE status IN ('pending', 'overdue', 'PENDING', 'OVERDUE')
                        GROUP BY project_id
                    ) otc ON otc.project_id = p.id
                ";
            }

            $sql = "SELECT " . implode(', ', $selectFields) . "
                    FROM projects p
                    {$joins}
                    WHERE p.deleted_at IS NULL";
            $sqlParamsAll = [];
            // Restrição "ver só alocados": usado tanto pela página projetos.php
            // quanto pelo seletor de projeto em tarefas.php.
            if ($scopedToAllocated) {
                if (empty($allocatedProjectIds)) {
                    echo json_encode(['success' => true, 'projects' => []]);
                    break;
                }
                $sql .= " AND p.id IN (" . implode(',', array_fill(0, count($allocatedProjectIds), '?')) . ")";
                $sqlParamsAll = $allocatedProjectIds;
            }
            $sql .= " ORDER BY p.name ASC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($sqlParamsAll);
            $rawProjects = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Mapear pagamentos de cada projeto (one_time_charges)
            $projIds = array_column($rawProjects, 'id');
            $paidMap = [];
            if (!empty($projIds)) {
                try {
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
                } catch (\Exception $e) {}
            }

            $projects = [];
            foreach ($rawProjects as $row) {
                $mode = $row['billing_mode_db'] ?? 'PLAN';
                if (!$hasBilling && !empty($row['plan_id'])) $mode = 'PLAN';
                elseif (!$hasBilling) $mode = 'NONE';
                if (empty($mode)) $mode = 'PLAN';

                $val = 0.0;
                if ($mode === 'PLAN') {
                    $val = (float)($row['plan_price'] ?? 0);
                } elseif ($mode === 'MANUAL') {
                    $val = (float)($row['manual_amount'] ?? 0);
                }

                $devVal = (float)($row['development_value'] ?? 0);
                $paidVal = (float)($paidMap[(int)$row['id']] ?? 0);
                if ($devVal <= 0.0 && $paidVal > 0.0) {
                    $devVal = $paidVal;
                }
                $remainingVal = max(0.0, $devVal - $paidVal);

                $row['billing_mode'] = $mode;
                $row['monthly_value'] = $val;
                $row['development_value'] = $devVal;
                $row['paid_amount'] = $paidVal;
                $row['remaining_amount'] = $remainingVal;

                if (($row['status'] ?? '') === 'suspended') {
                    $row['situacao_key'] = 'suspended';
                    $row['situacao_label'] = 'Suspenso';
                } elseif (($row['status'] ?? '') === 'inactive') {
                    $row['situacao_key'] = 'subscription_cancelled';
                    $row['situacao_label'] = 'Assinatura Cancelada';
                } elseif ($val > 0) {
                    $row['situacao_key'] = 'subscription_active';
                    $row['situacao_label'] = 'Assinatura Ativa';
                } else {
                    $row['situacao_key'] = 'avulso';
                    $row['situacao_label'] = 'Avulso';
                }

                array_walk_recursive($row, function(&$item) {
                     if (is_string($item) && !mb_check_encoding($item, 'UTF-8')) $item = mb_convert_encoding($item, 'UTF-8', 'ISO-8859-1');
                });

                if ($hideProjectValues) {
                    unset($row['monthly_value'], $row['plan_price'], $row['manual_amount'], $row['development_value']);
                }

                $projects[] = $row;
            }

            echo json_encode(['success' => true, 'projects' => $projects]);
            break;

        case 'list':
            $clientId = $_GET['client_id'] ?? null;
            if (!$clientId) throw new Exception('ID do cliente obrigatorio');

            if ($_SESSION['role'] !== 'admin' && empty($_SESSION['_impersonating'])) {
                $sessionClientId = (int)($_SESSION['client_id'] ?? 0);
                $allowedClientIds = [];
                if ($sessionClientId > 0) {
                    $allowedClientIds[] = $sessionClientId;
                    try {
                        $stmtM = $pdo->prepare("SELECT id FROM clients WHERE merged_into_client_id = ? UNION SELECT merged_into_client_id FROM clients WHERE id = ?");
                        $stmtM->execute([$sessionClientId, $sessionClientId]);
                        $mIds = $stmtM->fetchAll(PDO::FETCH_COLUMN);
                        if ($mIds) $allowedClientIds = array_unique(array_merge($allowedClientIds, array_map('intval', array_filter($mIds))));
                    } catch (Throwable $eM) {}
                }
                $isAllowed = in_array((int)$clientId, $allowedClientIds, true);
                if (!$isAllowed) {
                    try {
                        $stmtCu = $pdo->prepare("SELECT id FROM client_users WHERE id = ? AND client_id = ?");
                        $stmtCu->execute([$_SESSION['user_id'], $clientId]);
                        if ($stmtCu->fetch()) {
                            $isAllowed = true;
                        }
                    } catch (Exception $eCu) {}
                }
                if (!$isAllowed && empty($sessionClientId)) {
                    $stmt = $pdo->prepare("SELECT id FROM clients WHERE (id = ? AND user_id = ?) OR (merged_into_client_id = ? AND user_id = ?)");
                    $stmt->execute([$clientId, $_SESSION['user_id'], $clientId, $_SESSION['user_id']]);
                    if ($stmt->fetch()) {
                        $isAllowed = true;
                    }
                }
                if (!$isAllowed) throw new Exception('Acesso negado');
            }

            $selectFields = [ 
                "p.*", 
                "c.name as client_name", 
                "c.manager_id as client_manager_id",
                "mng.name as client_manager_name",
                "mng.email as client_manager_email",
                "mng.phone as client_manager_phone",
                "mng.whatsapp as client_manager_whatsapp",
                "mng.avatar_url as client_manager_avatar",
                "c.asaas_subscription_id", 
                "pl.name as plan_name", 
                "pl.`{$planValueCol}` as plan_price" 
            ];
            $joins = "LEFT JOIN clients c ON c.id = p.client_id LEFT JOIN users mng ON mng.id = c.manager_id LEFT JOIN plans pl ON pl.id = p.plan_id";
            
            if ($hasBilling) {
                $selectFields[] = "pb.mode as billing_mode_db";
                $selectFields[] = "pb.plan_id as billing_plan_id";
                $selectFields[] = "pb.manual_amount";
                $selectFields[] = "pb.billing_cycle";
                $selectFields[] = "pb.next_billing_date";
                $selectFields[] = "pb.grace_period_days";
                $selectFields[] = "pb.is_active as billing_active";
                $selectFields[] = "otc.next_one_time_due";

                $joins = "
                    LEFT JOIN clients c ON c.id = p.client_id
                    LEFT JOIN users mng ON mng.id = c.manager_id
                    LEFT JOIN (
                        SELECT project_id, MAX(id) as max_id 
                        FROM project_billing 
                        GROUP BY project_id
                    ) pbx ON pbx.project_id = p.id
                    LEFT JOIN project_billing pb ON pb.id = pbx.max_id
                    LEFT JOIN plans pl ON pl.id = COALESCE(pb.plan_id, p.plan_id)
                    LEFT JOIN (
                        SELECT project_id, MIN(due_date) as next_one_time_due
                        FROM one_time_charges
                        WHERE status IN ('pending', 'overdue', 'PENDING', 'OVERDUE')
                        GROUP BY project_id
                    ) otc ON otc.project_id = p.id
                ";
            }

            // Suporte a perfis mesclados (unificação de contas)
            $clientIds = [(int)$clientId];
            try {
                // Se esta conta é master, busca as filhas mescladas nela
                $stmtMerged = $pdo->prepare("SELECT id FROM clients WHERE merged_into_client_id = ?");
                $stmtMerged->execute([$clientId]);
                $childIds = $stmtMerged->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($childIds)) {
                    $clientIds = array_unique(array_merge($clientIds, array_map('intval', $childIds)));
                }
                // Se esta conta for filha, busca a master e suas irmãs
                $stmtIsChild = $pdo->prepare("SELECT merged_into_client_id FROM clients WHERE id = ?");
                $stmtIsChild->execute([$clientId]);
                $masterId = $stmtIsChild->fetchColumn();
                if (!empty($masterId)) {
                    $clientIds[] = (int)$masterId;
                    $stmtSiblings = $pdo->prepare("SELECT id FROM clients WHERE merged_into_client_id = ?");
                    $stmtSiblings->execute([$masterId]);
                    $sibIds = $stmtSiblings->fetchAll(PDO::FETCH_COLUMN);
                    if (!empty($sibIds)) {
                        $clientIds = array_unique(array_merge($clientIds, array_map('intval', $sibIds)));
                    }
                }
            } catch (\Exception $e) {}

            $inPlaceholders = implode(',', array_fill(0, count($clientIds), '?'));
            $sql = "SELECT " . implode(', ', $selectFields) . "
                    FROM projects p
                    {$joins}
                    WHERE p.client_id IN ({$inPlaceholders}) AND p.deleted_at IS NULL";
            $sqlParams = array_values($clientIds);
            // Restrição "ver só alocados": só os projetos em que o usuário está em project_members.
            if ($scopedToAllocated) {
                if (empty($allocatedProjectIds)) {
                    echo json_encode(['success' => true, 'projects' => [], 'total_value' => 0]);
                    break;
                }
                $sql .= " AND p.id IN (" . implode(',', array_fill(0, count($allocatedProjectIds), '?')) . ")";
                $sqlParams = array_merge($sqlParams, $allocatedProjectIds);
            }
            $sql .= " ORDER BY p.created_at DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($sqlParams);
            $rawProjects = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Mapear pagamentos e membros de cada projeto
            $projIds = array_column($rawProjects, 'id');
            $paidMap = [];
            $membersMap = [];
            if (!empty($projIds)) {
                try {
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

                    if (safeTableExists($pdo, 'project_members')) {
                        $stmtMembers = $pdo->prepare("
                            SELECT pm.project_id, pm.user_id, u.name, u.email, u.phone, u.whatsapp, u.avatar_url, u.role
                            FROM project_members pm
                            JOIN users u ON u.id = pm.user_id
                            WHERE pm.project_id IN ({$inProj})
                            ORDER BY pm.id ASC
                        ");
                        $stmtMembers->execute($projIds);
                        while ($mRow = $stmtMembers->fetch(PDO::FETCH_ASSOC)) {
                            $membersMap[(int)$mRow['project_id']][] = $mRow;
                        }
                    }
                } catch (\Exception $e) {}
            }

            $projects = [];
            $totalValue = 0;
            $totalDevelopmentValue = 0.0;

            foreach ($rawProjects as $row) {
                $mode = $row['billing_mode_db'] ?? 'PLAN';
                if (!$hasBilling && !empty($row['plan_id'])) $mode = 'PLAN';
                elseif (!$hasBilling) $mode = 'NONE';
                if (empty($mode)) $mode = 'PLAN';

                $val = 0.0;
                if ($mode === 'PLAN') {
                    $val = (float)($row['plan_price'] ?? 0);
                } elseif ($mode === 'MANUAL') {
                    $val = (float)($row['manual_amount'] ?? 0);
                }

                $devVal = (float)($row['development_value'] ?? 0);
                $paidVal = (float)($paidMap[(int)$row['id']] ?? 0);
                if ($devVal <= 0.0 && $paidVal > 0.0) {
                    $devVal = $paidVal;
                }
                $remainingVal = max(0.0, $devVal - $paidVal);

                $row['development_value'] = $devVal;
                $row['paid_amount'] = $paidVal;
                $row['remaining_amount'] = $remainingVal;

                if (($row['status'] ?? 'active') === 'active') {
                    $totalValue += $val;
                    $totalDevelopmentValue += $devVal;
                }

                $row['billing_mode'] = $mode;
                $row['monthly_value'] = $val;

                // Situação (Assinatura Ativa/Cancelada/Avulso/Suspenso) calculada aqui, ANTES
                // de mascarar os valores — assim quem tem 'clientes_ocultar_valores' continua
                // vendo a categoria (não é um valor monetário), só não o número em si.
                if (($row['status'] ?? '') === 'suspended') {
                    $row['situacao_key'] = 'suspended';
                    $row['situacao_label'] = 'Suspenso';
                } elseif (($row['status'] ?? '') === 'inactive') {
                    $row['situacao_key'] = 'subscription_cancelled';
                    $row['situacao_label'] = 'Assinatura Cancelada';
                } elseif ($val > 0) {
                    $row['situacao_key'] = 'subscription_active';
                    $row['situacao_label'] = 'Assinatura Ativa';
                } else {
                    $row['situacao_key'] = 'avulso';
                    $row['situacao_label'] = 'Avulso';
                }

                // Membros e Responsável Técnico
                $pMembers = $membersMap[(int)$row['id']] ?? [];
                $row['members'] = $pMembers;

                $primaryMember = null;
                if (!empty($pMembers)) {
                    foreach ($pMembers as $m) {
                        $roleLower = strtolower($m['role'] ?? '');
                        if (in_array($roleLower, ['responsible', 'responsavel', 'manager', 'admin', 'gerente'])) {
                            $primaryMember = $m;
                            break;
                        }
                    }
                    if (!$primaryMember) {
                        $primaryMember = $pMembers[0];
                    }
                }

                if ($primaryMember) {
                    $row['responsible'] = [
                        'name' => $primaryMember['name'],
                        'email' => $primaryMember['email'],
                        'phone' => $primaryMember['phone'] ?? '',
                        'whatsapp' => !empty($primaryMember['whatsapp']) ? $primaryMember['whatsapp'] : ($primaryMember['phone'] ?? ''),
                        'avatar_url' => $primaryMember['avatar_url'] ?? '',
                        'role' => 'Responsável Técnico'
                    ];
                } elseif (!empty($row['client_manager_name'])) {
                    $row['responsible'] = [
                        'name' => $row['client_manager_name'],
                        'email' => $row['client_manager_email'] ?? '',
                        'phone' => $row['client_manager_phone'] ?? '',
                        'whatsapp' => !empty($row['client_manager_whatsapp']) ? $row['client_manager_whatsapp'] : ($row['client_manager_phone'] ?? ''),
                        'avatar_url' => $row['client_manager_avatar'] ?? '',
                        'role' => 'Gerente de Conta'
                    ];
                } else {
                    $row['responsible'] = [
                        'name' => 'Anderson Carvalho',
                        'email' => 'andersondesigner@gmail.com',
                        'phone' => '31999999999',
                        'whatsapp' => '31999999999',
                        'avatar_url' => '',
                        'role' => 'Gerente de Conta'
                    ];
                }

                array_walk_recursive($row, function(&$item) {
                     if (is_string($item) && !mb_check_encoding($item, 'UTF-8')) $item = mb_convert_encoding($item, 'UTF-8', 'ISO-8859-1');
                });

                if ($hideProjectValues) {
                    unset($row['monthly_value'], $row['plan_price'], $row['manual_amount'], $row['development_value'], $row['paid_amount'], $row['remaining_amount']);
                }

                $projects[] = $row;
            }

            if ($billingManager && $clientId && !$scopedToAllocated) {
                try {
                    $calcTotal = $billingManager->calculateClientTotal($clientId);
                    if ($calcTotal > 0) {
                        $totalValue = $calcTotal;
                    }
                } catch (Exception $e) {
                    // fall back to manual calc finished above
                }
            }
            // Com escopo de alocacao, total_value fica sendo so a soma dos projetos
            // visiveis (calculado no foreach acima) - nao o total real do cliente.
            if ($hideProjectValues) {
                $totalValue = null;
                $totalDevelopmentValue = null;
            }

            echo json_encode([
                'success' => true,
                'projects' => $projects,
                'total_value' => $totalValue,
                'total_development_value' => $totalDevelopmentValue
            ]);
            break;

        case 'get':
            $id = $_GET['id'] ?? $_GET['project_id'] ?? null;
            if (!$id) throw new Exception('ID do projeto obrigatorio');

             $selectFields = [ 
                 "p.*", 
                 "c.name as client_name", 
                 "c.manager_id as client_manager_id",
                 "mng.name as client_manager_name",
                 "mng.email as client_manager_email",
                 "mng.phone as client_manager_phone",
                 "mng.whatsapp as client_manager_whatsapp",
                 "mng.avatar_url as client_manager_avatar",
                 "c.asaas_subscription_id", 
                 "pl.name as plan_name", 
                 "pl.`{$planValueCol}` as plan_price" 
             ];
             $joins = "LEFT JOIN clients c ON c.id = p.client_id LEFT JOIN users mng ON mng.id = c.manager_id LEFT JOIN plans pl ON pl.id = p.plan_id";
            
            if ($hasBilling) {
                $selectFields[] = "pb.mode as billing_mode_db";
                $selectFields[] = "pb.plan_id as billing_plan_id";
                $selectFields[] = "pb.manual_amount";
                $selectFields[] = "pb.billing_cycle";
                $selectFields[] = "pb.next_billing_date";
                $selectFields[] = "pb.grace_period_days";
                $selectFields[] = "pb.is_active as billing_active";
                $selectFields[] = "otc.next_one_time_due";

                $joins = "
                    LEFT JOIN clients c ON c.id = p.client_id
                    LEFT JOIN users mng ON mng.id = c.manager_id
                    LEFT JOIN (
                        SELECT project_id, MAX(id) as max_id 
                        FROM project_billing 
                        GROUP BY project_id
                    ) pbx ON pbx.project_id = p.id
                    LEFT JOIN project_billing pb ON pb.id = pbx.max_id
                    LEFT JOIN plans pl ON pl.id = COALESCE(pb.plan_id, p.plan_id)
                    LEFT JOIN (
                        SELECT project_id, MIN(due_date) as next_one_time_due
                        FROM one_time_charges
                        WHERE status IN ('pending', 'overdue', 'PENDING', 'OVERDUE')
                        GROUP BY project_id
                    ) otc ON otc.project_id = p.id
                ";
            }

            $sql = "SELECT " . implode(', ', $selectFields) . " 
                    FROM projects p 
                    {$joins}
                    WHERE p.id = ?";
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$id]);
            $project = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$project) throw new Exception('Projeto nao encontrado');

            // Restrição "ver só alocados": nega acesso a um projeto em que o usuário
            // não está em project_members, mesmo sabendo o ID (chamada direta da API).
            if ($scopedToAllocated && !in_array((int) $id, $allocatedProjectIds, true)) {
                throw new Exception('Acesso negado');
            }

             $mode = $project['billing_mode_db'] ?? 'PLAN';
             if (!$hasBilling && !empty($project['plan_id'])) $mode = 'PLAN';
             elseif (!$hasBilling) $mode = 'NONE';
             if (empty($mode)) $mode = 'PLAN';
             
             $project['billing_mode'] = $mode;
             if(isset($project['manual_amount'])) $project['manual_amount'] = (float)$project['manual_amount'];
             if(isset($project['plan_price'])) $project['plan_price'] = (float)$project['plan_price'];

             $members = [];
             if (safeTableExists($pdo, 'project_members')) {
                 $stmtM = $pdo->prepare("
                     SELECT pm.project_id, pm.user_id, u.name, u.email, u.phone, u.whatsapp, u.avatar_url, u.role
                     FROM project_members pm
                     JOIN users u ON u.id = pm.user_id
                     WHERE pm.project_id = ?
                     ORDER BY pm.id ASC
                 ");
                 $stmtM->execute([$id]);
                 $members = $stmtM->fetchAll(PDO::FETCH_ASSOC);
             }
             $project['members'] = $members;

             $primaryMember = null;
             if (!empty($members)) {
                 foreach ($members as $m) {
                     $roleLower = strtolower($m['role'] ?? '');
                     if (in_array($roleLower, ['responsible', 'responsavel', 'manager', 'admin', 'gerente'])) {
                         $primaryMember = $m;
                         break;
                     }
                 }
                 if (!$primaryMember) {
                     $primaryMember = $members[0];
                 }
             }

             if ($primaryMember) {
                 $project['responsible'] = [
                     'name' => $primaryMember['name'],
                     'email' => $primaryMember['email'],
                     'phone' => $primaryMember['phone'] ?? '',
                     'whatsapp' => !empty($primaryMember['whatsapp']) ? $primaryMember['whatsapp'] : ($primaryMember['phone'] ?? ''),
                     'avatar_url' => $primaryMember['avatar_url'] ?? '',
                     'role' => 'Responsável Técnico'
                 ];
             } elseif (!empty($project['client_manager_name'])) {
                 $project['responsible'] = [
                     'name' => $project['client_manager_name'],
                     'email' => $project['client_manager_email'] ?? '',
                     'phone' => $project['client_manager_phone'] ?? '',
                     'whatsapp' => !empty($project['client_manager_whatsapp']) ? $project['client_manager_whatsapp'] : ($project['client_manager_phone'] ?? ''),
                     'avatar_url' => $project['client_manager_avatar'] ?? '',
                     'role' => 'Gerente de Conta'
                 ];
             } else {
                 $project['responsible'] = [
                     'name' => 'Anderson Carvalho',
                     'email' => 'andersondesigner@gmail.com',
                     'phone' => '31999999999',
                     'whatsapp' => '31999999999',
                     'avatar_url' => '',
                     'role' => 'Gerente de Conta'
                 ];
             }

             $devVal = (float)($project['development_value'] ?? 0);
             $paidVal = 0.0;
             try {
                 $stmtPaid = $pdo->prepare("
                     SELECT SUM(COALESCE(paid_value, total_amount)) as total_paid
                     FROM one_time_charges
                     WHERE project_id = ? AND status = 'paid'
                 ");
                 $stmtPaid->execute([$id]);
                 $paidVal = (float)($stmtPaid->fetchColumn() ?: 0);
             } catch (\Exception $e) {}

             if ($devVal <= 0.0 && $paidVal > 0.0) {
                 $devVal = $paidVal;
             }
             $project['development_value'] = $devVal;
             $project['paid_amount'] = $paidVal;
             $project['remaining_amount'] = max(0.0, $devVal - $paidVal);

            if ($hideProjectValues) {
                unset($project['plan_price'], $project['manual_amount'], $project['development_value'], $project['paid_amount'], $project['remaining_amount']);
            }

            echo json_encode(['success' => true, 'project' => $project]);
            break;

        case 'update':
            $input = json_decode(file_get_contents('php://input'), true);
            $id = $input['id'] ?? $input['project_id'] ?? null;
            if (!$id) throw new Exception('ID do projeto obrigatorio');
            if ($_SESSION['role'] !== 'admin') throw new Exception('Apenas admin pode editar');

            $wasCompleted = false;
            if (array_key_exists('lifecycle_status', $input)) {
                $wasCompleted = $pdo->prepare("SELECT lifecycle_status FROM projects WHERE id = ?");
                $wasCompleted->execute([$id]);
                $wasCompleted = $wasCompleted->fetchColumn() === 'COMPLETED';
            }

            $fields = [
                'name', 'project_type', 'status', 'lifecycle_status', 'start_date', 'due_date',
                'domain', 'main_url', 'repository_url', 'drive_folder_url', 'maintenance_plan_type',
                'sla_priority', 'description', 'whm_account_ref', 'whm_server_id', 'whm_plan',
                'development_value', 'requires_nfe', 'nfe_trigger', 'nfe_service_description'
            ];

            $set = [];
            $params = [];
            foreach ($fields as $field) {
                if (array_key_exists($field, $input)) {
                    $set[] = "`$field` = ?";
                    $params[] = $input[$field];
                }
            }
            if (!empty($set)) {
                $params[] = $id;
                $stmt = $pdo->prepare("UPDATE projects SET " . implode(', ', $set) . " WHERE id = ?");
                $stmt->execute($params);
            }

            if (isset($input['members']) && is_array($input['members']) && safeTableExists($pdo, 'project_members')) {
                $pdo->prepare("DELETE FROM project_members WHERE project_id = ?")->execute([$id]);
                $stmtM = $pdo->prepare("INSERT INTO project_members (project_id, user_id) VALUES (?, ?)");
                foreach ($input['members'] as $uid) {
                    if ($uid) $stmtM->execute([$id, $uid]);
                }
            }

            // Dispara project.completed só na transição para COMPLETED, não em toda gravação subsequente
            if (!$wasCompleted && ($input['lifecycle_status'] ?? null) === 'COMPLETED' && function_exists('triggerAutomation')) {
                $stmtP = $pdo->prepare("SELECT p.id, p.name, p.status, c.id as client_id, c.name as client_name, c.email as client_email FROM projects p JOIN clients c ON c.id = p.client_id WHERE p.id = ?");
                $stmtP->execute([$id]);
                $projRow = $stmtP->fetch(PDO::FETCH_ASSOC);
                if ($projRow && !empty($projRow['client_email'])) {
                    triggerAutomation('project.completed', [
                        'project' => ['id' => $projRow['id'], 'name' => $projRow['name'], 'status' => $projRow['status']],
                        'client' => ['id' => $projRow['client_id'], 'name' => $projRow['client_name'], 'email' => $projRow['client_email']],
                        'email' => $projRow['client_email']
                    ]);
                }
            }

            $logger->info('project', "Projeto #$id atualizado", $input);
            echo json_encode(['success' => true]);
            break;

        case 'get_billing':
            $id = $_GET['id'] ?? $_GET['project_id'] ?? null;
            if (!$id) throw new Exception('ID obrigatorio');
            if (!$hasBilling) { echo json_encode(['success' => true, 'billing' => []]); exit; }

            $stmt = $pdo->prepare("SELECT * FROM project_billing WHERE project_id = ? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$id]);
            $billing = $stmt->fetch(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'billing' => $billing ?: []]);
            break;

        case 'update_billing':
             $input = json_decode(file_get_contents('php://input'), true);
             $id = $input['id'] ?? $input['project_id'] ?? null;
             if (!$id) throw new Exception('ID obrigatorio');
             if (!$hasBilling) throw new Exception('Sistema de cobranca indisponivel');

             $sql = "INSERT INTO project_billing 
                    (project_id, mode, plan_id, manual_amount, billing_cycle, next_billing_date, grace_period_days, is_active, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
                    ON DUPLICATE KEY UPDATE 
                        mode = VALUES(mode), 
                        plan_id = VALUES(plan_id), 
                        manual_amount = VALUES(manual_amount), 
                        billing_cycle = VALUES(billing_cycle), 
                        next_billing_date = VALUES(next_billing_date), 
                        grace_period_days = VALUES(grace_period_days), 
                        is_active = VALUES(is_active)";
             
             $stmt = $pdo->prepare($sql);
             $stmt->execute([
                 $id,
                 $input['mode'] ?? 'PLAN',
                 $input['plan_id'] ?? null,
                 $input['manual_amount'] ?? null,
                 $input['billing_cycle'] ?? 'MONTHLY',
                 $input['next_billing_date'] ?? null,
                 $input['grace_period_days'] ?? 0,
                 $input['is_active'] ?? 1
             ]);
             $logger->info('billing', "Configurações de faturamento do projeto #$id atualizadas", $input);
             echo json_encode(['success' => true]);
             break;

         case 'change_plan':
            if ($isInternalStaff && userMustHideProjectChangePlan()) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Seu perfil não tem permissão para alterar planos.']);
                exit;
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $id = $input['id'] ?? $input['project_id'] ?? null;
            $newPlanId = $input['new_plan_id'] ?? null;
            if (!$id || !$newPlanId) throw new Exception('Dados incompletos');

            // "Sem Plano" (avulso): zera a cobrança recorrente do projeto em vez de trocar de plano.
            if ($newPlanId === 'NONE') {
                if ($billingManager) {
                    $result = $billingManager->setProjectNoPlan($id, $_SESSION['user_id']);
                    echo json_encode($result);
                } else if ($hasBilling) {
                    $pdo->prepare("
                        INSERT INTO project_billing
                        (project_id, mode, plan_id, manual_amount, billing_cycle, next_billing_date, grace_period_days, is_active, created_at)
                        VALUES (?, 'NONE', NULL, NULL, 'MONTHLY', NULL, 0, 1, NOW())
                        ON DUPLICATE KEY UPDATE mode = 'NONE', plan_id = NULL, manual_amount = NULL
                    ")->execute([$id]);
                    $logger->info('billing', "Projeto #$id marcado como avulso/sem plano (sem sync asaas)");
                    echo json_encode(['success' => true]);
                } else {
                    throw new Exception('Sistema de cobranca indisponivel para marcar como avulso');
                }
                break;
            }

            if ($billingManager) {
                $result = $billingManager->changeProjectPlan($id, $newPlanId, $_SESSION['user_id']);
                echo json_encode($result);
            } else {
                $pdo->prepare("UPDATE projects SET plan_id = ? WHERE id = ?")->execute([$newPlanId, $id]);
                if ($hasBilling) {
                     $stmt = $pdo->prepare("SELECT * FROM project_billing WHERE project_id = ? ORDER BY id DESC LIMIT 1");
                     $stmt->execute([$id]);
                     $current = $stmt->fetch(PDO::FETCH_ASSOC);

                     $pdo->prepare("
                        INSERT INTO project_billing
                        (project_id, mode, plan_id, manual_amount, billing_cycle, next_billing_date, grace_period_days, is_active, created_at)
                        VALUES (?, 'PLAN', ?, NULL, ?, ?, ?, ?, NOW())
                        ON DUPLICATE KEY UPDATE
                            mode = 'PLAN',
                            plan_id = VALUES(plan_id),
                            manual_amount = NULL
                     ")->execute([
                         $id, $newPlanId,
                         $current['billing_cycle'] ?? 'MONTHLY',
                         $current['next_billing_date'] ?? null,
                         $current['grace_period_days'] ?? 0,
                         $current['is_active'] ?? 1
                     ]);
                }
                $logger->info('billing', "Plano do projeto #$id alterado para #$newPlanId (sem sync asaas)");
                echo json_encode(['success' => true]);
            }
            break;
            
        case 'whm_suspend':
        case 'whm_unsuspend':
            if ($_SESSION['role'] !== 'admin') throw new Exception('Apenas admin pode gerenciar WHM');
            $input = json_decode(file_get_contents('php://input'), true);
            $projectId = $input['project_id'] ?? null;
            if (!$projectId) throw new Exception('ID do projeto necessario');
            
            $stmt = $pdo->prepare("SELECT whm_account_ref, whm_server_id, status FROM projects WHERE id = ?");
            $stmt->execute([$projectId]);
            $proj = $stmt->fetch();
            
            if (!$proj || empty($proj['whm_account_ref'])) throw new Exception('Projeto nao possui conta WHM vinculada');
            
            // CORRECTION: Ensure config is loaded properly
            if (!function_exists('loadWhmConfig')) {
                require_once __DIR__ . '/config/whm.php';
            }
            $whmConfig = loadWhmConfig();
            
            $whm = new WhmService($whmConfig['base_url'], $whmConfig['api_user'], $whmConfig['api_token']);
            
            if ($action === 'whm_suspend') {
                $res = $whm->suspendAccount($proj['whm_account_ref'], 'Suspenso via CRM');
                if ($res['success']) {
                    $pdo->prepare("UPDATE projects SET status = 'suspended' WHERE id = ?")->execute([$projectId]);
                    $logger->warning('whm', "Projeto #$projectId suspenso no WHM via CRM");
                    echo json_encode(['success' => true, 'message' => 'Conta suspensa com sucesso']);
                } else {
                    throw new Exception('Erro ao suspender no WHM: ' . ($res['error'] ?? 'Erro desconhecido'));
                }
            } else {
                 $res = $whm->unsuspendAccount($proj['whm_account_ref']);
                 if ($res['success']) {
                    $pdo->prepare("UPDATE projects SET status = 'active' WHERE id = ?")->execute([$projectId]);
                    $logger->success('whm', "Projeto #$projectId reativado no WHM via CRM");
                    echo json_encode(['success' => true, 'message' => 'Conta reativada com sucesso']);
                } else {
                    throw new Exception('Erro ao reativar no WHM: ' . ($res['error'] ?? 'Erro desconhecido'));
                }
            }
            break;

        case 'get_plans':
            try {
                $stmt = $pdo->query("SELECT * FROM plans ORDER BY price ASC");
                $plans = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if (ob_get_length()) ob_clean();
                echo json_encode(['success' => true, 'plans' => $plans]);
                exit;
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                exit;
            }
            break;

        case 'create':
            if (empty(getUserRestrictions()['full_admin'])) {
                http_response_code(403);
                throw new Exception('Apenas administradores podem criar novos projetos.');
            }
            $input = json_decode(file_get_contents('php://input'), true);
            if (!isset($input['client_id'], $input['name'])) throw new Exception('Dados incompletos');
            
            if ($billingManager) {
                $result = $billingManager->addProject($input['client_id'], $input, $_SESSION['user_id']);
                $logger->info('project', "Projeto #" . ($result['project_id']??'?') . " criado via BillingManager", $input);
                if (!empty($result['success'])) {
                    $createdProjectId = (int)($result['project_id'] ?? 0);
                    notifyProjectStarted($pdo, $createdProjectId ?: null);
                    if ($createdProjectId > 0 && (!empty($input['onboarding_enabled']) || !empty($input['onboarding_template_id']))) {
                        try {
                            require_once __DIR__ . '/classes/AIOnboardingService.php';
                            $onbService = new AIOnboardingService($pdo);
                            $result['onboarding'] = $onbService->triggerProjectOnboarding($createdProjectId, [
                                'interview_goal'     => $input['project_type'] ?? 'WEBSITE',
                                'agent_instructions' => $input['onboarding_agent_instructions'] ?? '',
                                'template_id'        => !empty($input['onboarding_template_id']) ? (int)$input['onboarding_template_id'] : null,
                                'send_whatsapp'      => !empty($input['onboarding_send_whatsapp']),
                                'send_email'         => !empty($input['onboarding_send_email']),
                                'user_id'            => $_SESSION['user_id'] ?? null,
                            ]);
                        } catch (Throwable $onbErr) {
                            $logger->error('project_onboarding', 'Falha ao anexar briefing inicial: ' . $onbErr->getMessage());
                            $result['onboarding'] = ['success' => false, 'message' => $onbErr->getMessage()];
                        }
                    }
                }
                echo json_encode($result);
            } else {
                $pdo->beginTransaction();
                try {
                    $stmt = $pdo->prepare("INSERT INTO projects (client_id, name, project_type, description, domain, start_date, due_date, lifecycle_status, main_url, repository_url, drive_folder_url, maintenance_plan_type, sla_priority, whm_account_ref, whm_server_id, whm_plan, plan_id, development_value, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
                    $stmt->execute([
                        $input['client_id'],
                        $input['name'],
                        $input['project_type'] ?? 'WEBSITE',
                        $input['description'] ?? null,
                        $input['domain'] ?? null,
                        $input['start_date'] ?? null,
                        $input['due_date'] ?? null,
                        $input['lifecycle_status'] ?? 'IN_PROGRESS',
                        $input['main_url'] ?? null,
                        $input['repository_url'] ?? null,
                        $input['drive_folder_url'] ?? null,
                        $input['maintenance_plan_type'] ?? 'NONE',
                        $input['sla_priority'] ?? 'P3',
                        $input['whm_account_ref'] ?? null,
                        $input['whm_server_id'] ?? null,
                        $input['whm_plan'] ?? null,
                        ($input['billing_mode'] ?? 'PLAN') === 'PLAN' ? ($input['plan_id'] ?? null) : null,
                        isset($input['development_value']) && $input['development_value'] !== '' ? (float)$input['development_value'] : null
                    ]);
                    $projectId = $pdo->lastInsertId();

                    if ($hasBilling) {
                        $stmtB = $pdo->prepare("INSERT INTO project_billing (project_id, mode, plan_id, manual_amount, billing_cycle, next_billing_date, grace_period_days, is_active, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
                        $stmtB->execute([
                            $projectId,
                            $input['billing_mode'] ?? 'PLAN',
                            $input['plan_id'] ?? null,
                            $input['manual_amount'] ?? null,
                            $input['billing_cycle'] ?? 'MONTHLY',
                            $input['next_billing_date'] ?? null,
                            $input['grace_period_days'] ?? 0,
                            $input['billing_active'] ?? 1
                        ]);
                    }

                    if (isset($input['members']) && is_array($input['members']) && safeTableExists($pdo, 'project_members')) {
                        $stmtM = $pdo->prepare("INSERT INTO project_members (project_id, user_id) VALUES (?, ?)");
                        foreach ($input['members'] as $uid) {
                            if ($uid) $stmtM->execute([$projectId, $uid]);
                        }
                    }

                    $pdo->commit();
                    $logger->info('project', "Projeto #$projectId criado (sem sync asaas)", $input);
                    notifyProjectStarted($pdo, $projectId);
                    $respPayload = ['success' => true, 'id' => $projectId, 'project_id' => (int)$projectId];
                    if ((int)$projectId > 0 && (!empty($input['onboarding_enabled']) || !empty($input['onboarding_template_id']))) {
                        try {
                            require_once __DIR__ . '/classes/AIOnboardingService.php';
                            $onbService = new AIOnboardingService($pdo);
                            $respPayload['onboarding'] = $onbService->triggerProjectOnboarding((int)$projectId, [
                                'interview_goal'     => $input['project_type'] ?? 'WEBSITE',
                                'agent_instructions' => $input['onboarding_agent_instructions'] ?? '',
                                'template_id'        => !empty($input['onboarding_template_id']) ? (int)$input['onboarding_template_id'] : null,
                                'send_whatsapp'      => !empty($input['onboarding_send_whatsapp']),
                                'send_email'         => !empty($input['onboarding_send_email']),
                                'user_id'            => $_SESSION['user_id'] ?? null,
                            ]);
                        } catch (Throwable $onbErr) {
                            $logger->error('project_onboarding', 'Falha ao anexar briefing inicial: ' . $onbErr->getMessage());
                            $respPayload['onboarding'] = ['success' => false, 'message' => $onbErr->getMessage()];
                        }
                    }
                    echo json_encode($respPayload);
                } catch (Exception $e) {
                    $pdo->rollBack();
                    throw $e;
                }
            }
            break;

        case 'delete':
            $input = json_decode(file_get_contents('php://input'), true);
            $id = $input['id'] ?? null;
            if (!$id) throw new Exception('ID obrigatorio');
            if ($_SESSION['role'] !== 'admin') throw new Exception('Apenas admin pode excluir');

            // Verificar cobranÃ§as do projeto
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM one_time_charges WHERE project_id = ? AND status NOT IN ('cancelled', 'draft')");
            $stmt->execute([$id]);
            if ($stmt->fetchColumn() > 0) {
                throw new Exception('NÃ£o Ã© possÃ­vel excluir o projeto pois ele possui cobranÃ§as vinculadas.');
            }

            if ($billingManager) {
                $result = $billingManager->deactivateProject($id, $_SESSION['user_id']);
                // BillingManager desativa o projeto no financeiro, mas vamos marcar como deletado tambÃ©m
                $stmt = $pdo->prepare("UPDATE projects SET deleted_at = NOW(), status = 'inactive' WHERE id = ?");
                $stmt->execute([$id]);
                echo json_encode(['success' => true, 'new_total' => $result['new_total'] ?? 0]);
            } else {
                $stmt = $pdo->prepare("UPDATE projects SET deleted_at = NOW(), status = 'inactive' WHERE id = ?");
                $stmt->execute([$id]);
                $logger->warning('project', "Projeto #$id excluÃ­do (soft delete)");
                echo json_encode(['success' => true]);
            }
            break;

        case 'transfer':
            $input = json_decode(file_get_contents('php://input'), true);
            $id = (int)($input['id'] ?? $input['project_id'] ?? 0);
            $targetClientId = (int)($input['target_client_id'] ?? 0);
            $forceWithCharges = !empty($input['force_with_charges']);

            if ($id <= 0 || $targetClientId <= 0) throw new Exception('Dados incompletos');
            if ($_SESSION['role'] !== 'admin') throw new Exception('Apenas admin pode transferir');

            // Verificar cobranças vinculadas ao projeto
            $stmtCnt = $pdo->prepare("SELECT COUNT(*) FROM one_time_charges WHERE project_id = ? AND status NOT IN ('cancelled', 'draft')");
            $stmtCnt->execute([$id]);
            $chargesCount = (int)$stmtCnt->fetchColumn();

            if ($chargesCount > 0 && !$forceWithCharges) {
                echo json_encode([
                    'success'               => false,
                    'requires_confirmation' => true,
                    'charges_count'         => $chargesCount,
                    'message'               => "Este projeto possui {$chargesCount} cobrança(s) vinculada(s). Deseja transferir o projeto junto com essas cobranças para o novo cliente?"
                ]);
                break;
            }

            $pdo->beginTransaction();
            try {
                // Obter IDs originais para log e recalculo
                $stmt = $pdo->prepare("SELECT client_id, name FROM projects WHERE id = ?");
                $stmt->execute([$id]);
                $project = $stmt->fetch();
                if (!$project) throw new Exception('Projeto não encontrado');
                $oldClientId = (int)$project['client_id'];

                if ($oldClientId === $targetClientId) {
                    throw new Exception('O projeto já pertence a este cliente.');
                }

                // 1. Atualizar client_id do projeto
                $pdo->prepare("UPDATE projects SET client_id = ? WHERE id = ?")->execute([$targetClientId, $id]);

                // 2. Migrar cobranças, briefings, dossiê e entregas vinculados a este project_id
                $linkedTables = [
                    'one_time_charges',
                    'project_billing',
                    'briefings',
                    'ai_project_brains',
                    'ai_deliverables',
                    'ai_social_batches',
                    'ai_social_posts',
                    'ai_social_accounts',
                    'project_documents'
                ];
                foreach ($linkedTables as $tbl) {
                    if (safeTableExists($pdo, $tbl) && safeColumnExists($pdo, $tbl, 'project_id') && safeColumnExists($pdo, $tbl, 'client_id')) {
                        $pdo->prepare("UPDATE `{$tbl}` SET client_id = ? WHERE project_id = ?")->execute([$targetClientId, $id]);
                    }
                }

                // Recalcular financeiros se BillingManager estiver disponível
                if ($billingManager) {
                    $billingManager->calculateClientTotal($oldClientId);
                    $billingManager->calculateClientTotal($targetClientId);
                }

                $logger->info('project', "Projeto #$id ({$project['name']}) transferido do cliente #$oldClientId para #$targetClientId (cobranças migradas: {$chargesCount})");
                $pdo->commit();
                echo json_encode(['success' => true]);
            } catch (Exception $e) {
                $pdo->rollBack();
                throw $e;
            }
            break;

        case 'activate':
        case 'deactivate':
            $input = json_decode(file_get_contents('php://input'), true);
            $id = $input['id'] ?? null;
            if (!$id) throw new Exception('ID obrigatorio');
            
            if ($billingManager) {
                if ($action === 'activate') {
                    $result = $billingManager->reactivateProject($id, $_SESSION['user_id']);
                } else {
                    $result = $billingManager->deactivateProject($id, $_SESSION['user_id']);
                }
                echo json_encode(['success' => true, 'new_total' => $result['new_total'] ?? 0]);
            } else {
                $status = ($action === 'activate') ? 'active' : 'inactive';
                $stmt = $pdo->prepare("UPDATE projects SET status = ? WHERE id = ?");
                $stmt->execute([$status, $id]);
                $logger->info('project', "Status do projeto #$id alterado para $status (sem sync asaas)");
                echo json_encode(['success' => true]);
            }
            break;

        case 'add_project_payment':
            $input = json_decode(file_get_contents('php://input'), true);
            $id = $input['project_id'] ?? null;
            if (!$id) throw new Exception('ID do projeto obrigatorio');
            if ($billingManager) {
                $paymentId = $billingManager->addProjectPayment($id, $input['amount'], $input['description'] ?? null, $input['payment_date'] ?? null);
                echo json_encode(['success' => true, 'payment_id' => $paymentId]);
            } else { echo json_encode(['success' => false, 'message' => 'BillingManager indisponivel']); }
            break;

        case 'list_project_payments':
            $id = $_GET['project_id'] ?? null;
            if (!$id) throw new Exception('ID do projeto obrigatorio');
            if ($billingManager) {
                echo json_encode(['success' => true, 'payments' => $billingManager->getProjectPayments($id)]);
            } else { echo json_encode(['success' => true, 'payments' => []]); }
            break;

        case 'delete_project_payment':
            $input = json_decode(file_get_contents('php://input'), true);
            $id = $input['payment_id'] ?? null;
            if (!$id) throw new Exception('ID do pagamento obrigatorio');
            if ($billingManager) {
                $billingManager->deleteProjectPayment($id);
                echo json_encode(['success' => true]);
            }
            break;

        case 'create_asaas_manual_charge':
            try {
                $id = $_GET['id'] ?? null;
                if (!$id) throw new Exception("ID do projeto obrigatorio");

                $stmt = $pdo->prepare("SELECT p.*, c.name as client_name FROM projects p JOIN clients c ON p.client_id = c.id WHERE p.id = ?");
                $stmt->execute([$id]);
                $project = $stmt->fetch();
                if (!$project) throw new Exception("Projeto nao encontrado");

                $value = (float)$project['project_total_value'];
                if ($value <= 0) throw new Exception("Valor do projeto deve ser maior que zero para gerar cobranca");

                $billingManager = new BillingManager($pdo, $config['asaas']['api_key'], $config['asaas']['env']);
                $description = "Cobranca Avulsa - Projeto: " . $project['name'];
                $charge = $billingManager->createOneTimeCharge($id, $value, $description);

                echo json_encode(['success' => true, 'charge' => $charge]);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;

        case 'cancel_subscription':
            if ($_SESSION['role'] !== 'admin') throw new Exception('Apenas admin pode cancelar assinaturas');
            $input = json_decode(file_get_contents('php://input'), true);
            $projectId = $input['project_id'] ?? null;
            $deleteWhmAccount = !empty($input['delete_whm']) ? true : false;

            if (!$projectId) throw new Exception('ID do projeto obrigatorio');

            // 1. Buscar dados do projeto e do cliente
            $stmt = $pdo->prepare("
                SELECT p.*, 
                       c.id as client_id_val,
                       c.name as client_name,
                       c.asaas_id,
                       c.asaas_customer_id,
                       c.asaas_subscription_id as client_asaas_sub_id
                FROM projects p
                JOIN clients c ON c.id = p.client_id
                WHERE p.id = ?
            ");
            $stmt->execute([$projectId]);
            $proj = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$proj) throw new Exception('Projeto nao encontrado');

            $clientId = $proj['client_id_val'];
            $whmAccountRef = $proj['whm_account_ref'] ?? null;
            $cancelLog = [];

            // 2. Buscar assinatura Asaas do projeto (via project_billing ou diretamente da subscription)
            $asaasSubscriptionId = null;
            // Primeiro tenta buscar a assinatura da tabela subscriptions ligada ao cliente
            $stmtSub = $pdo->prepare("SELECT asaas_subscription_id FROM subscriptions WHERE client_id = ? AND status = 'active' ORDER BY created_at DESC LIMIT 1");
            $stmtSub->execute([$clientId]);
            $sub = $stmtSub->fetch(PDO::FETCH_ASSOC);
            if ($sub && !empty($sub['asaas_subscription_id'])) {
                $asaasSubscriptionId = $sub['asaas_subscription_id'];
            }
            // Fallback: tenta no campo do cliente
            if (!$asaasSubscriptionId && !empty($proj['client_asaas_sub_id'])) {
                $asaasSubscriptionId = $proj['client_asaas_sub_id'];
            }
            // Fallback: tenta no project_billing (coluna nao existe em todos os ambientes -
            // project_billing nunca grava asaas_subscription_id, entao isso e so defensivo).
            if (!$asaasSubscriptionId && $hasBilling && safeColumnExists($pdo, 'project_billing', 'asaas_subscription_id')) {
                $stmtPB = $pdo->prepare("SELECT asaas_subscription_id FROM project_billing WHERE project_id = ? ORDER BY id DESC LIMIT 1");
                $stmtPB->execute([$projectId]);
                $pb = $stmtPB->fetch(PDO::FETCH_ASSOC);
                if ($pb && !empty($pb['asaas_subscription_id'])) {
                    $asaasSubscriptionId = $pb['asaas_subscription_id'];
                }
            }

            // 3. Gerenciar conta WHM
            if (!empty($whmAccountRef)) {
                try {
                    if (!function_exists('loadWhmConfig')) {
                        require_once __DIR__ . '/config/whm.php';
                    }
                    $whmConfig = loadWhmConfig();
                    $whm = new WhmService($whmConfig['base_url'], $whmConfig['api_user'], $whmConfig['api_token']);

                    if ($deleteWhmAccount) {
                        // Tentar terminar (deletar) a conta WHM
                        $whmRes = $whm->terminateAccount($whmAccountRef);
                        if (!empty($whmRes['success'])) {
                            $cancelLog[] = "Conta WHM '{$whmAccountRef}' terminada (deletada).";
                            // Limpa referência no projeto e cliente
                            $pdo->prepare("UPDATE projects SET whm_account_ref = NULL WHERE id = ?")->execute([$projectId]);
                            $pdo->prepare("UPDATE clients SET whm_account_ref = NULL WHERE id = ?")->execute([$clientId]);
                        } else {
                            // Fallback: suspender se não conseguiu deletar
                            $whmSuspRes = $whm->suspendAccount($whmAccountRef, 'Cancelamento de assinatura via CRM');
                            if (!empty($whmSuspRes['success'])) {
                                $cancelLog[] = "AVISO: Não foi possível deletar conta WHM '{$whmAccountRef}', conta SUSPENSA como fallback.";
                            } else {
                                $cancelLog[] = "AVISO: Erro ao gerenciar conta WHM '{$whmAccountRef}': " . ($whmRes['error'] ?? 'Erro desconhecido');
                            }
                        }
                    } else {
                        // Apenas suspender a conta WHM
                        $whmRes = $whm->suspendAccount($whmAccountRef, 'Cancelamento de assinatura via CRM');
                        if (!empty($whmRes['success'])) {
                            $cancelLog[] = "Conta WHM '{$whmAccountRef}' suspensa.";
                        } else {
                            $cancelLog[] = "AVISO: Erro ao suspender conta WHM '{$whmAccountRef}': " . ($whmRes['error'] ?? 'Erro desconhecido');
                        }
                    }
                } catch (Throwable $whmErr) {
                    $cancelLog[] = "AVISO: Exceção ao gerenciar WHM: " . $whmErr->getMessage();
                    $logger->error('cancel', 'WHM error during cancel: ' . $whmErr->getMessage());
                }
            } else {
                $cancelLog[] = "Projeto sem conta WHM vinculada - pulando etapa.";
            }

            // 4. Atualizar status do projeto (Mover para antes do recálculo da assinatura)
            $pdo->prepare("UPDATE projects SET status = 'inactive', updated_at = NOW() WHERE id = ?")->execute([$projectId]);
            $cancelLog[] = "Projeto #{$projectId} marcado como inativo.";

            // 5. Verificar se o cliente tem outros projetos ativos
            $stmtOtherProj = $pdo->prepare("SELECT COUNT(*) FROM projects WHERE client_id = ? AND status = 'active' AND id != ? AND deleted_at IS NULL");
            $stmtOtherProj->execute([$clientId, $projectId]);
            $otherActiveCount = (int)$stmtOtherProj->fetchColumn();

            // 6. Sincronizar assinatura no Asaas
            if ($billingManager) {
                try {
                    $res = $billingManager->recalculateClientSubscription($clientId, "Cancelamento do projeto #$projectId", $projectId, $_SESSION['user_id']);
                    if ($res['success']) {
                        if ($res['new_total'] > 0) {
                            $cancelLog[] = "Assinatura Asaas atualizada com o novo valor dos projetos ativos restantes: R$ " . number_format($res['new_total'], 2, ',', '.');
                        } else {
                            $cancelLog[] = "Assinatura Asaas cancelada (sem outros projetos ativos restantes).";
                        }
                    }
                } catch (Throwable $e) {
                    $cancelLog[] = "AVISO: Erro ao recalcular/sincronizar assinatura no Asaas: " . $e->getMessage();
                }
            } else {
                // Fallback caso BillingManager não esteja disponível (comportamento original)
                if ($otherActiveCount === 0 && !empty($asaasSubscriptionId) && !empty($asaasApiKey)) {
                    $asaasEnvLocal = $config_all['asaas']['env'] ?? 'production';
                    $asaasBaseUrl = $asaasEnvLocal === 'production'
                        ? 'https://www.asaas.com/api/v3'
                        : 'https://sandbox.asaas.com/api/v3';

                    $ch = curl_init("{$asaasBaseUrl}/subscriptions/{$asaasSubscriptionId}");
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
                    curl_setopt($ch, CURLOPT_HTTPHEADER, [
                        'access_token: ' . $asaasApiKey,
                        'Content-Type: application/json'
                    ]);
                    $asaasResponse = curl_exec($ch);
                    $asaasHttpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);

                    if ($asaasHttpCode === 200 || $asaasHttpCode === 204) {
                        $cancelLog[] = "Assinatura {$asaasSubscriptionId} cancelada no Asaas.";
                        $pdo->prepare("UPDATE subscriptions SET status = 'cancelled', updated_at = NOW() WHERE client_id = ? AND asaas_subscription_id = ?")->execute([$clientId, $asaasSubscriptionId]);
                    } else {
                        $asaasRespDecoded = json_decode($asaasResponse, true);
                        $cancelLog[] = "AVISO: Erro ao cancelar no Asaas (HTTP {$asaasHttpCode}): " . ($asaasRespDecoded['errors'][0]['description'] ?? $asaasResponse);
                    }
                } else {
                    $cancelLog[] = "Outros projetos ativos ainda restam ou nenhuma assinatura Asaas para gerenciar via fallback.";
                }
            }

            // 7. Atualizar status do cliente
            if ($otherActiveCount === 0) {
                // Último projeto ativo: inativar o cliente
                $pdo->prepare("UPDATE clients SET status = 'inactive', service_status = 'CANCELLED', updated_at = NOW() WHERE id = ?")->execute([$clientId]);
                $cancelLog[] = "Cliente #{$clientId} marcado como inativo (sem outros projetos ativos).";
            } else {
                $cancelLog[] = "Cliente #{$clientId} mantido ativo (possui {$otherActiveCount} outros projetos ativos).";
            }

            // 8. Cancelar cobranças locais pendentes
            try {
                $pdo->prepare("UPDATE subscriptions SET status = 'cancelled', updated_at = NOW() WHERE client_id = ? AND project_id = ? AND status = 'active'")->execute([$clientId, $projectId]);
            } catch (Throwable $e) {
                try {
                    if ($otherActiveCount === 0) {
                        $pdo->prepare("UPDATE subscriptions SET status = 'cancelled', updated_at = NOW() WHERE client_id = ? AND status = 'active'")->execute([$clientId]);
                    }
                } catch (Throwable $e2) { /* ignore */ }
            }

            $logger->warning('cancel', "Assinatura do projeto #{$projectId} cancelada", ['steps' => $cancelLog]);

            echo json_encode([
                'success' => true,
                'message' => 'Assinatura cancelada com sucesso.',
                'log' => $cancelLog
            ]);
            break;

        case 'sync_subscription':
            if ($_SESSION['role'] !== 'admin') throw new Exception('Apenas admin pode sincronizar assinaturas');
            $input = json_decode(file_get_contents('php://input'), true);
            $clientId = $input['client_id'] ?? null;
            if (!$clientId) throw new Exception('ID do cliente obrigatorio');
            
            if ($billingManager) {
                $result = $billingManager->recalculateClientSubscription($clientId, 'Sincronizacao manual de assinatura', null, $_SESSION['user_id']);
                echo json_encode($result);
            } else {
                throw new Exception('BillingManager indisponivel');
            }
            break;

        case 'get_onboarding_kit':
            $projectId = (int)($_GET['project_id'] ?? 0);
            if (!$projectId) throw new Exception('ID do projeto obrigatorio');

            $stmt = $pdo->prepare("
                SELECT p.id, p.name as project_name, p.project_type, p.domain, p.main_url, p.drive_folder_url, p.repository_url,
                       c.id as client_id, c.name as client_name, c.email as client_email, c.phone as client_phone, c.mobile_phone as client_mobile,
                       c.drive_folder_url as client_drive_url
                FROM projects p
                JOIN clients c ON p.client_id = c.id
                WHERE p.id = ?
            ");
            $stmt->execute([$projectId]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$data) throw new Exception('Projeto nao encontrado');

            $projectType = strtoupper($data['project_type'] ?? 'WEBSITE');

            // Determinar o template ideal e o vocabulário adequado de acordo com o tipo de projeto
            $preferredSlugs = [];
            $termLabel = 'do seu site';
            $verbLabel = 'o desenvolvimento do seu site';

            if ($projectType === 'REVISTA') {
                $preferredSlugs = ['revista-editorial', 'editorial-revista', 'identidade-visual'];
                $termLabel = 'da sua revista';
                $verbLabel = 'a produção e diagramação da sua revista';
            } elseif ($projectType === 'GRAFICO') {
                $preferredSlugs = ['identidade-visual', 'coleta-acessos-ativos'];
                $termLabel = 'do seu projeto gráfico';
                $verbLabel = 'o desenvolvimento do seu projeto gráfico';
            } elseif ($projectType === 'WEBSITE') {
                $preferredSlugs = ['website-corporativo', 'landing-page', 'e-commerce'];
                $termLabel = 'do seu site';
                $verbLabel = 'o desenvolvimento do seu site';
            } else {
                $preferredSlugs = ['coleta-acessos-ativos', 'website-corporativo'];
                $termLabel = 'do seu projeto';
                $verbLabel = 'o desenvolvimento do seu projeto';
            }

            $stmtB = $pdo->prepare("SELECT id, unique_token, template_id FROM briefings WHERE project_id = ? ORDER BY id DESC LIMIT 1");
            $stmtB->execute([$projectId]);
            $briefingRow = $stmtB->fetch(PDO::FETCH_ASSOC);
            $uniqueToken = $briefingRow['unique_token'] ?? null;

            // Se o briefing existente for de template incompatível com o tipo de projeto atual (ex: projeto é REVISTA mas briefing é de website), sincroniza para o template correto
            if ($briefingRow && $projectType === 'REVISTA') {
                $stmtChkRev = $pdo->prepare("SELECT slug FROM briefing_templates WHERE id = ?");
                $stmtChkRev->execute([$briefingRow['template_id']]);
                $currSlug = $stmtChkRev->fetchColumn();
                if ($currSlug !== 'revista-editorial') {
                    $stmtTRev = $pdo->prepare("SELECT id, title, slug, structure_json FROM briefing_templates WHERE slug = 'revista-editorial' LIMIT 1");
                    $stmtTRev->execute();
                    $tplRev = $stmtTRev->fetch(PDO::FETCH_ASSOC);
                    if ($tplRev) {
                        $snapRev = [
                            'template_id' => (int)$tplRev['id'],
                            'template_name' => $tplRev['title'],
                            'template_slug' => $tplRev['slug'],
                            'fields' => json_decode($tplRev['structure_json'] ?? '[]', true)
                        ];
                        $pdo->prepare("UPDATE briefings SET template_id = ?, template_snapshot = ?, updated_at = NOW() WHERE id = ?")
                            ->execute([$tplRev['id'], json_encode($snapRev, JSON_UNESCAPED_UNICODE), $briefingRow['id']]);
                    }
                }
            }

            if (!$uniqueToken) {
                $template = null;
                foreach ($preferredSlugs as $pslug) {
                    $stmtT = $pdo->prepare("SELECT id, title, slug, structure_json FROM briefing_templates WHERE slug = ? AND is_active = 1 LIMIT 1");
                    $stmtT->execute([$pslug]);
                    $template = $stmtT->fetch(PDO::FETCH_ASSOC);
                    if ($template) break;
                }
                if (!$template) {
                    $stmtT = $pdo->query("SELECT id, title, slug, structure_json FROM briefing_templates WHERE is_active = 1 ORDER BY id ASC LIMIT 1");
                    $template = $stmtT->fetch(PDO::FETCH_ASSOC);
                }

                if ($template) {
                    $uniqueToken = bin2hex(random_bytes(16));
                    $snapshot = [
                        'template_id' => (int)$template['id'],
                        'template_name' => $template['title'],
                        'template_slug' => $template['slug'],
                        'fields' => json_decode($template['structure_json'] ?? '[]', true)
                    ];
                    $stmtIB = $pdo->prepare("
                        INSERT INTO briefings (project_id, template_id, created_by_user_id, template_snapshot, status, unique_token, created_at)
                        VALUES (?, ?, ?, ?, 'sent', ?, NOW())
                    ");
                    $stmtIB->execute([$projectId, $template['id'], $_SESSION['user_id'] ?? null, json_encode($snapshot, JSON_UNESCAPED_UNICODE), $uniqueToken]);
                }
            }

            $briefingUrl = $uniqueToken ? "https://painel.3pixeldesign.com.br/briefing_publico.php?token={$uniqueToken}" : "";
            $driveUrl = !empty($data['drive_folder_url']) ? $data['drive_folder_url'] : ($data['client_drive_url'] ?? '');
            $clientLoginUrl = "https://painel.3pixeldesign.com.br/login_cliente.php";

            $firstName = explode(' ', trim($data['client_name'] ?? 'Cliente'))[0];
            $phone = preg_replace('/[^0-9]/', '', $data['client_mobile'] ?: $data['client_phone'] ?: '');
            if (!empty($phone) && strlen($phone) <= 11 && !str_starts_with($phone, '55')) {
                $phone = '55' . $phone;
            }

            $message = "👋 Olá, {$firstName}! Seja muito bem-vindo(a) à 3 Pixel Design!\n\n"
                     . "Estamos muito empolgados para iniciar {$verbLabel} *{$data['project_name']}*. Preparamos o seu *Kit de Boas-Vindas & Onboarding* para começarmos com máxima agilidade e alinhamento:\n\n";

            if ($briefingUrl) {
                $message .= "📋 *1. Briefing Inicial do Projeto:*\n"
                         . "Por favor, preencha as preferências e referências {$termLabel}:\n"
                         . "👉 {$briefingUrl}\n\n";
            }

            if ($driveUrl) {
                $message .= "📂 *2. Sua Pasta Oficial no Google Drive:*\n"
                         . "Envie por aqui o logotipo em vetor/alta resolução, fotos e manuais:\n"
                         . "👉 {$driveUrl}\n\n";
            }

            $message .= "🔐 *3. Sua Área do Cliente:*\n"
                     . "Acompanhe tarefas, etapas e faturas em tempo real:\n"
                     . "👉 {$clientLoginUrl}\n"
                     . "Login: {$data['client_email']}\n\n"
                     . "Qualquer dúvida, nossa equipe está 100% à sua disposição! 🚀\n"
                     . "*Anderson Carvalho | 3 Pixel Design*";

            echo json_encode([
                'success' => true,
                'client_name' => $data['client_name'],
                'client_phone' => $phone,
                'project_name' => $data['project_name'],
                'briefing_url' => $briefingUrl,
                'drive_url' => $driveUrl,
                'client_login_url' => $clientLoginUrl,
                'message' => $message
            ]);
            break;

        case 'get_profitability':
            if ($isInternalStaff && (userMustHideProjectRoi() || $hideProjectValues)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Acesso restrito aos indicadores financeiros de ROI.']);
                exit;
            }
            $projectId = (int)($_GET['project_id'] ?? 0);
            if (!$projectId) throw new Exception('ID do projeto obrigatorio');
            if ($scopedToAllocated && !in_array($projectId, $allocatedProjectIds ?? [], true)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Acesso negado a este projeto.']);
                exit;
            }

            $stmt = $pdo->prepare("SELECT development_value, name FROM projects WHERE id = ?");
            $stmt->execute([$projectId]);
            $project = $stmt->fetch(PDO::FETCH_ASSOC);

            $stmtT = $pdo->prepare("
                SELECT 
                    COALESCE(SUM(time_tracked), 0) as total_seconds,
                    COUNT(*) as total_tasks,
                    COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) as completed_tasks
                FROM project_tasks
                WHERE project_id = ?
            ");
            $stmtT->execute([$projectId]);
            $tasksStats = $stmtT->fetch(PDO::FETCH_ASSOC);

            $totalSeconds = (int)$tasksStats['total_seconds'];
            $totalHours = round($totalSeconds / 3600, 2);
            $devValue = (float)($project['development_value'] ?? 0);

            $ratePerHour = 0;
            if ($totalHours > 0 && $devValue > 0) {
                $ratePerHour = round($devValue / $totalHours, 2);
            }

            $tier = 'neutral';
            $label = 'Sem horas registradas';
            if ($totalHours > 0) {
                if ($ratePerHour >= 90) {
                    $tier = 'green';
                    $label = 'Excelente Margem';
                } elseif ($ratePerHour >= 50) {
                    $tier = 'yellow';
                    $label = 'Margem Moderada';
                } else {
                    $tier = 'red';
                    $label = 'Atenção: Margem Baixa';
                }
            }

            echo json_encode([
                'success' => true,
                'project_name' => $project['name'] ?? '',
                'development_value' => $devValue,
                'total_seconds' => $totalSeconds,
                'total_hours' => $totalHours,
                'total_tasks' => (int)$tasksStats['total_tasks'],
                'completed_tasks' => (int)$tasksStats['completed_tasks'],
                'rate_per_hour' => $ratePerHour,
                'tier' => $tier,
                'tier_label' => $label
            ]);
            break;

        case 'get_project_hours_summary':
            $projectId = (int)($_GET['project_id'] ?? 0);
            if (!$projectId) throw new Exception('ID do projeto obrigatório');

            // Checagem de segurança para cliente
            if (($_SESSION['role'] ?? '') === 'client') {
                $chk = $pdo->prepare("SELECT client_id FROM projects WHERE id = ?");
                $chk->execute([$projectId]);
                $cId = (int)$chk->fetchColumn();
                if ($cId !== (int)($_SESSION['client_id'] ?? 0)) {
                    throw new Exception('Acesso não autorizado a este projeto');
                }
            }

            // Dados do projeto
            $stmtProj = $pdo->prepare("SELECT p.id, p.name, p.status, p.development_value, p.client_id, c.name as client_name FROM projects p LEFT JOIN clients c ON c.id = p.client_id WHERE p.id = ?");
            $stmtProj->execute([$projectId]);
            $proj = $stmtProj->fetch(PDO::FETCH_ASSOC);
            if (!$proj) throw new Exception('Projeto não encontrado');

            // Estatísticas gerais das tarefas
            $stmtTasks = $pdo->prepare("
                SELECT 
                    COUNT(*) as total_tasks,
                    COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) as completed_tasks,
                    COALESCE(SUM(time_tracked), 0) as total_seconds,
                    COALESCE(SUM(estimated_hours * 3600), 0) as estimated_seconds,
                    COALESCE(SUM(CASE WHEN (is_billable = 1 OR hourly_rate > 0) AND hourly_rate > 0 THEN (time_tracked / 3600) * hourly_rate ELSE 0 END), 0) as billable_value
                FROM project_tasks
                WHERE project_id = ?
            ");
            $stmtTasks->execute([$projectId]);
            $tStats = $stmtTasks->fetch(PDO::FETCH_ASSOC);

            $totalSec = (int)$tStats['total_seconds'];
            $estSec = (int)$tStats['estimated_seconds'];
            $billableVal = (float)$tStats['billable_value'];

            // Validação de Super Admin: Colaboradores e clientes NÃO podem ver valores financeiros
            $canSeeFinancial = false;
            if (($_SESSION['role'] ?? '') === 'admin') {
                $access = getUserAccess($pdo, (int)$_SESSION['user_id']);
                $isSuperAdmin = empty($access['user_type_id']) || (($access['slug'] ?? '') === 'admin');
                $canSeeFinancial = $isSuperAdmin && !userMustHideClientValues();
            }

            $displayValue = ($canSeeFinancial && $billableVal > 0) ? $billableVal : 0;
            $hasValue = ($canSeeFinancial && $billableVal > 0);

            $totalHours = floor($totalSec / 3600);
            $totalMins = floor(($totalSec % 3600) / 60);
            $totalFormatted = sprintf('%02dh%02d', $totalHours, $totalMins);

            $estHours = floor($estSec / 3600);
            $estMins = floor(($estSec % 3600) / 60);
            $estFormatted = sprintf('%02dh%02d', $estHours, $estMins);

            $progressPercent = $estSec > 0 ? min(100, round(($totalSec / $estSec) * 100)) : 0;

            // Distribuição por colaborador
            $stmtCollabs = $pdo->prepare("
                SELECT 
                    u.id as user_id, 
                    u.name as user_name, 
                    u.avatar_url,
                    COALESCE(SUM(ttl.duration_seconds), 0) as seconds
                FROM task_time_logs ttl
                JOIN project_tasks pt ON pt.id = ttl.task_id
                JOIN users u ON u.id = ttl.user_id
                WHERE pt.project_id = ?
                GROUP BY u.id, u.name, u.avatar_url
                ORDER BY seconds DESC
            ");
            $stmtCollabs->execute([$projectId]);
            $collabs = $stmtCollabs->fetchAll(PDO::FETCH_ASSOC);

            if (empty($collabs)) {
                $stmtCollabsFallback = $pdo->prepare("
                    SELECT 
                        u.id as user_id, 
                        u.name as user_name, 
                        u.avatar_url,
                        COALESCE(SUM(pt.time_tracked), 0) as seconds
                    FROM project_tasks pt
                    JOIN users u ON u.id = pt.assigned_to
                    WHERE pt.project_id = ? AND pt.time_tracked > 0
                    GROUP BY u.id, u.name, u.avatar_url
                    ORDER BY seconds DESC
                ");
                $stmtCollabsFallback->execute([$projectId]);
                $collabs = $stmtCollabsFallback->fetchAll(PDO::FETCH_ASSOC);
            }

            foreach ($collabs as &$c) {
                $cSec = (int)$c['seconds'];
                $cHours = floor($cSec / 3600);
                $cMins = floor(($cSec % 3600) / 60);
                $c['formatted_time'] = sprintf('%02dh%02d', $cHours, $cMins);
                $c['percentage'] = $totalSec > 0 ? round(($cSec / $totalSec) * 100) : 0;
            }
            unset($c);

            echo json_encode([
                'success' => true,
                'project_id' => $projectId,
                'project_name' => $proj['name'],
                'client_name' => $proj['client_name'],
                'total_seconds' => $totalSec,
                'total_formatted' => $totalFormatted,
                'total_decimal_hours' => round($totalSec / 3600, 2),
                'estimated_seconds' => $estSec,
                'estimated_formatted' => $estFormatted,
                'progress_percent' => $progressPercent,
                'total_tasks' => (int)$tStats['total_tasks'],
                'completed_tasks' => (int)$tStats['completed_tasks'],
                'billable_value' => $displayValue,
                'has_value' => $displayValue > 0,
                'can_see_financial' => $canSeeFinancial,
                'display_value_formatted' => 'R$ ' . number_format($displayValue, 2, ',', '.'),
                'collaborators' => $collabs
            ]);
            break;

        case 'get_project_timesheet':
            $projectId = (int)($_GET['project_id'] ?? 0);
            if (!$projectId) throw new Exception('ID do projeto obrigatório');

            // Checagem de segurança para cliente
            if (($_SESSION['role'] ?? '') === 'client') {
                $chk = $pdo->prepare("SELECT client_id FROM projects WHERE id = ?");
                $chk->execute([$projectId]);
                $cId = (int)$chk->fetchColumn();
                if ($cId !== (int)($_SESSION['client_id'] ?? 0)) {
                    throw new Exception('Acesso não autorizado a este projeto');
                }
            }

            $startDate = !empty($_GET['start_date']) ? $_GET['start_date'] : null;
            $endDate = !empty($_GET['end_date']) ? $_GET['end_date'] : null;
            $filterUserId = !empty($_GET['user_id']) ? (int)$_GET['user_id'] : null;
            $filterTaskId = !empty($_GET['task_id']) ? (int)$_GET['task_id'] : null;

            $where = ["pt.project_id = ?"];
            $params = [$projectId];

            if ($startDate) {
                $where[] = "DATE(ttl.start_time) >= ?";
                $params[] = $startDate;
            }
            if ($endDate) {
                $where[] = "DATE(ttl.start_time) <= ?";
                $params[] = $endDate;
            }
            if ($filterUserId) {
                $where[] = "ttl.user_id = ?";
                $params[] = $filterUserId;
            }
            if ($filterTaskId) {
                $where[] = "ttl.task_id = ?";
                $params[] = $filterTaskId;
            }

            $whereSql = "WHERE " . implode(" AND ", $where);

            $stmtLogs = $pdo->prepare("
                SELECT 
                    ttl.id,
                    ttl.task_id,
                    ttl.user_id,
                    ttl.start_time,
                    ttl.end_time,
                    ttl.duration_seconds,
                    ttl.notes,
                    ttl.entry_type,
                    COALESCE(NULLIF(ttl.hourly_rate, 0), pt.hourly_rate, 0) as hourly_rate,
                    pt.hourly_rate as task_hourly_rate,
                    ttl.created_at,
                    pt.title as task_title,
                    pt.task_type,
                    pt.status as task_status,
                    pt.is_billable,
                    u.name as user_name,
                    u.avatar_url as user_avatar,
                    ut.name as user_role
                FROM task_time_logs ttl
                JOIN project_tasks pt ON pt.id = ttl.task_id
                LEFT JOIN users u ON u.id = ttl.user_id
                LEFT JOIN user_types ut ON ut.id = u.user_type_id
                {$whereSql}
                ORDER BY ttl.start_time DESC, ttl.id DESC
            ");
            $stmtLogs->execute($params);
            $logs = $stmtLogs->fetchAll(PDO::FETCH_ASSOC);

            $filteredSeconds = 0;
            $filteredValue = 0.00;

            // Validação de Super Admin: Colaboradores e clientes NÃO podem ver valores financeiros
            $canSeeFinancial = false;
            if (($_SESSION['role'] ?? '') === 'admin') {
                $access = getUserAccess($pdo, (int)$_SESSION['user_id']);
                $isSuperAdmin = empty($access['user_type_id']) || (($access['slug'] ?? '') === 'admin');
                $canSeeFinancial = $isSuperAdmin && !userMustHideClientValues();
            }

            foreach ($logs as &$log) {
                $dur = (int)$log['duration_seconds'];
                $filteredSeconds += $dur;
                $hrs = floor($dur / 3600);
                $mins = floor(($dur % 3600) / 60);
                $log['duration_formatted'] = sprintf('%02dh%02d', $hrs, $mins);
                
                if ($canSeeFinancial) {
                    $rate = (float)($log['hourly_rate'] ?? 0);
                    $val = ($dur / 3600) * $rate;
                    $filteredValue += $val;
                    $log['value_calculated'] = round($val, 2);
                } else {
                    $log['hourly_rate'] = 0;
                    $log['value_calculated'] = 0;
                }
            }
            unset($log);

            $fHours = floor($filteredSeconds / 3600);
            $fMins = floor(($filteredSeconds % 3600) / 60);
            $filteredFormatted = sprintf('%02dh%02d', $fHours, $fMins);

            echo json_encode([
                'success' => true,
                'logs' => $logs,
                'total_logs' => count($logs),
                'filtered_seconds' => $filteredSeconds,
                'filtered_formatted' => $filteredFormatted,
                'filtered_decimal_hours' => round($filteredSeconds / 3600, 2),
                'filtered_value' => $canSeeFinancial ? round($filteredValue, 2) : 0,
                'has_value' => ($canSeeFinancial && $filteredValue > 0),
                'can_see_financial' => $canSeeFinancial
            ]);
            break;

        case 'batch_set_project_hourly_rate':
            // Apenas Super Admin pode alterar valores financeiros em lote
            $access = getUserAccess($pdo, (int)$_SESSION['user_id']);
            $isSuperAdmin = empty($access['user_type_id']) || (($access['slug'] ?? '') === 'admin');
            if (!$isSuperAdmin || userMustHideClientValues()) {
                throw new Exception('Permissão negada. Apenas Super Admin pode alterar valores financeiros.');
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $projectId = (int)($input['project_id'] ?? 0);
            $rate = (float)($input['hourly_rate'] ?? 0);
            $applyOnlyEmpty = !empty($input['only_empty']);

            if (!$projectId) throw new Exception('ID do projeto obrigatório');
            if ($rate < 0) throw new Exception('Taxa horária inválida');

            $whereTask = "project_id = ?";
            if ($applyOnlyEmpty) {
                $whereTask .= " AND (hourly_rate = 0 OR hourly_rate IS NULL)";
            }

            // Atualiza as tarefas do projeto
            $stmtUpd = $pdo->prepare("UPDATE project_tasks SET hourly_rate = ?, is_billable = 1, updated_at = NOW() WHERE {$whereTask}");
            $stmtUpd->execute([$rate, $projectId]);
            $updatedTasks = $stmtUpd->rowCount();

            // Atualiza os registros de tempo existentes
            $whereLogs = "pt.project_id = ?";
            if ($applyOnlyEmpty) {
                $whereLogs .= " AND (ttl.hourly_rate = 0 OR ttl.hourly_rate IS NULL)";
            }

            $stmtUpdLogs = $pdo->prepare("
                UPDATE task_time_logs ttl
                JOIN project_tasks pt ON pt.id = ttl.task_id
                SET ttl.hourly_rate = ?
                WHERE {$whereLogs}
            ");
            $stmtUpdLogs->execute([$rate, $projectId]);
            $updatedLogs = $stmtUpdLogs->rowCount();

            echo json_encode([
                'success' => true,
                'message' => "Taxa de R$ " . number_format($rate, 2, ',', '.') . "/h aplicada com sucesso em {$updatedTasks} tarefa(s)!",
                'tasks_updated' => $updatedTasks,
                'logs_updated' => $updatedLogs
            ]);
            break;

        default:
             if (empty($action)) throw new Exception('Acao nao informada');
             throw new Exception('Acao desconhecida: ' . $action);
    }

} catch (Exception $e) {
    if (isset($logger)) $logger->error('system', 'Erro API Projects: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>
