<?php

/**
 * Webhook do Asaas
 * Recebe e processa notificações automáticas do Asaas
 */

// Configurações
header('Content-Type: application/json; charset=utf-8');

// Ler API Key e Token de Autenticação do Webhook do .env
$envFile = __DIR__ . '/.env';
$apiKey = '';
$webhookToken = '';
$envType = 'production';
if (file_exists($envFile)) {
    $envContent = file_get_contents($envFile);
    if (preg_match('/ASAAS_API_KEY=(.*)/', $envContent, $matches)) {
        $apiKey = trim($matches[1]);
    }
    if (preg_match('/ASAAS_WEBHOOK_TOKEN=(.*)/', $envContent, $matches)) {
        $webhookToken = trim($matches[1]);
    }
    if (preg_match('/ASAAS_ENV=(.*)/', $envContent, $matches)) {
        $envType = trim($matches[1]);
    }
}

// Carregar BillingManager e MailSender
require_once __DIR__ . '/classes/BillingManager.php';
require_once __DIR__ . '/classes/MailSender.php';
require_once __DIR__ . '/helpers/notification_helper.php';
require_once __DIR__ . '/helpers/automation_helper.php';
require_once __DIR__ . '/classes/Logger.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/helpers/permission_restrictions.php';
require_once __DIR__ . '/helpers/client_alias_helper.php';

// Validar token de autenticação do webhook (configurado em Configurações > Integrações > Asaas).
// O Asaas envia esse token no header "asaas-access-token" quando configurado no painel dele.
// Se nenhum token estiver configurado ainda, aceita a requisição (compatibilidade), mas registra o aviso.
if (!empty($webhookToken)) {
    $receivedToken = $_SERVER['HTTP_ASAAS_ACCESS_TOKEN'] ?? '';
    if (!hash_equals($webhookToken, $receivedToken)) {
        http_response_code(401);
        logWebhook('ERRO: Token de autenticação do webhook inválido ou ausente', null);
        exit(json_encode(['error' => 'Invalid webhook token']));
    }
} else {
    logWebhook('AVISO: Nenhum ASAAS_WEBHOOK_TOKEN configurado — webhook aceitando requisições sem autenticação', null);
}

// Ler dados do webhook
$payload = file_get_contents('php://input');
$data = json_decode($payload, true);

if (!$data) {
    http_response_code(400);
    logWebhook('ERRO: Payload inválido', $payload);
    exit(json_encode(['error' => 'Invalid payload']));
}

// Log do webhook recebido
logWebhook('Webhook recebido', $data);

// Conectar ao banco
require_once __DIR__ . '/config/database.php';

try {
    $pdo = Database::getInstance()->getConnection();
    $logger = new Logger($pdo);
} catch (Exception $e) {
    http_response_code(500);
    logWebhook('ERRO: Conexão com banco falhou', $e->getMessage());
    exit(json_encode(['error' => 'Database connection failed']));
}

// Processar evento
$event = $data['event'] ?? '';
$response = ['success' => false, 'message' => 'Evento não processado'];

try {
    switch ($event) {
        // PAGAMENTOS
        case 'PAYMENT_CONFIRMED':
        case 'PAYMENT_RECEIVED':
            $response = processarPagamentoConfirmado($pdo, $data);
            break;
            
        case 'PAYMENT_OVERDUE':
            $response = processarPagamentoVencido($pdo, $data);
            break;
            
        case 'PAYMENT_REFUNDED':
            $response = processarPagamentoEstornado($pdo, $data);
            break;
            
        case 'PAYMENT_UPDATED':
            $response = processarPagamentoAtualizado($pdo, $data);
            break;

        case 'PAYMENT_CREATED':
            $response = processarPagamentoCriado($pdo, $data);
            break;
            
        // ASSINATURAS
        case 'SUBSCRIPTION_CREATED':
            $response = processarAssinaturaCriada($pdo, $data);
            break;
            
        case 'SUBSCRIPTION_UPDATED':
            $response = processarAssinaturaAtualizada($pdo, $data);
            break;
            
        case 'SUBSCRIPTION_DELETED':
            $response = processarAssinaturaCancelada($pdo, $data);
            break;
            
        // NOTAS FISCAIS
        case 'INVOICE_CREATED':
        case 'INVOICE_UPDATED':
        case 'INVOICE_AUTHORIZED':
        case 'INVOICE_CANCELED':
        case 'INVOICE_ERROR':
            $response = processarNotaFiscalAsaas($pdo, $data);
            break;
            
        // SAÍDAS (TRANSFERÊNCIAS E PAGAMENTOS)
        case 'TRANSFER_DONE':
        case 'TRANSFER_CONFIRMED':
            $response = processarSaidaAsaas($pdo, $data, 'TRANSFER');
            break;
            
        case 'BILL_PAID':
            $response = processarSaidaAsaas($pdo, $data, 'BILL');
            break;
            
        default:
            $response = ['success' => true, 'message' => 'Evento registrado mas não processado: ' . $event];
            break;
    }
    
    logWebhook('Evento processado: ' . $event, $response);
    
} catch (Exception $e) {
    http_response_code(500);
    $response = ['success' => false, 'message' => 'Erro ao processar: ' . $e->getMessage()];
    logWebhook('ERRO ao processar evento', $e->getMessage());
}

// Retornar resposta
http_response_code(200);
echo json_encode($response);

// ============================================================================
// FUNÇÕES DE PROCESSAMENTO
// ============================================================================

function processarPagamentoConfirmado($pdo, $data) {
    global $apiKey, $envType;
    
    // Garantir que envType tenha valor padrão se não definido
    $envType = $envType ?? 'production';
    
    $payment = $data['payment'] ?? [];
    $paymentId = $payment['id'] ?? null;
    $customerId = $payment['customer'] ?? null;
    $subscriptionId = $payment['subscription'] ?? null;
    $value = $payment['value'] ?? 0;
    $status = 'RECEIVED';
    
    if (!$paymentId) {
        logWebhook('ERRO: ID do pagamento não encontrado', $data);
        return ['success' => false, 'message' => 'ID do pagamento não encontrado'];
    }

    // Buscar cliente pelo asaas_customer_id (suporte a aliases e mesclados)
    $client = null;
    if ($customerId) {
        $client = findMasterClientByAsaasCustomerId($pdo, $customerId);
        if (!$client) {
            logWebhook('AVISO: Cliente não encontrado para customer_id', $customerId);
        }
    }
    $wasDelinquent = $client && in_array($client['status'] ?? '', ['overdue', 'suspended'], true);

    // Notificações e registro do pagamento vêm ANTES de qualquer chamada de risco (WHM/Asaas/automação/e-mail).
    // Um erro fatal nessas integrações não pode mais impedir o admin/cliente de serem avisados.
    if ($client && $client['user_id']) {
        sendNotification(
            $client['user_id'],
            'Pagamento Confirmado',
            "Recebemos seu pagamento de R$ " . number_format($value, 2, ',', '.') . ". Muito obrigado!",
            'success'
        );
    }

    // Atualizar a tabela payments real, não apenas os logs
    try {
        $stmtPayment = $pdo->prepare("UPDATE payments SET status = ?, updated_at = NOW() WHERE asaas_id = ?");
        $stmtPayment->execute([$status, $paymentId]);
    } catch (Throwable $e) {}

    // Registrar log de pagamento
    registrarLogPagamento($pdo, $paymentId, $customerId, $value, $status, 'Pagamento confirmado via webhook');

    // Notificar Admins (exceto quem tem 'clientes_ocultar_valores' marcado —
    // essa notificação expõe valor pago)
    try {
        $admins = getFinancialNotificationRecipients($pdo);
        foreach ($admins as $adminId) {
            sendNotification(
                $adminId,
                'Pagamento Recebido',
                "Pagamento de R$ " . number_format($value, 2, ',', '.') . " recebido de " . ($client['name'] ?? 'Cliente Desconhecido') . ".",
                'success'
            );
        }
    } catch (Throwable $e) {
        logWebhook('ERRO ao notificar admins', $e->getMessage());
    }

    // Reativação de projetos, sincronização de datas, automação e e-mail — riscos isolados aqui,
    // não afetam mais as notificações/registro de pagamento acima.
    if ($client) {
        try {
            $billingManager = new BillingManager($pdo, $apiKey, $envType);

            // Configurar WHM Service para reativação no servidor
            try {
                require_once __DIR__ . '/config/whm.php';
                $whmCfg = loadWhmConfig();

                if (!empty($whmCfg['base_url']) && !empty($whmCfg['api_user']) && !empty($whmCfg['api_token'])) {
                    require_once __DIR__ . '/classes/WhmService.php';
                    $whmService = new WhmService(
                        $whmCfg['base_url'],
                        $whmCfg['api_user'],
                        $whmCfg['api_token']
                    );
                    $billingManager->setWhmService($whmService);
                }
            } catch (Throwable $e) { /* Ignore config error */ }

            $billingManager->reactivateClientProjects($client['id']);
            $billingManager->syncSubscriptionDates($client['id']);

            // Só dispara "hospedagem reativada" se o cliente realmente estava suspenso/inadimplente antes
            // deste pagamento — senão todo pagamento em dia dispararia esse e-mail à toa.
            if ($wasDelinquent && function_exists('triggerAutomation')) {
                triggerAutomation('hosting.unsuspended', [
                    'client' => $client,
                    'email' => $client['email']
                ]);
            }

            // Emissão Automática de Nota Fiscal (NFS-e) por Projeto ANTES do disparo do e-mail para já anexar o link da NFS-e
            $nfseNumero = '';
            $nfseLink   = '';
            $nfseStatus = '';
            $targetProjectId = null;

            try {
                // 1. Tenta identificar se o pagamento veio de uma cobrança avulsa
                $stmtOtc = $pdo->prepare("SELECT project_id FROM one_time_charges WHERE asaas_payment_id = ? LIMIT 1");
                $stmtOtc->execute([$paymentId]);
                $targetProjectId = $stmtOtc->fetchColumn();

                // 2. Se não veio de OTC, busca se o cliente tem um projeto ativo com requires_nfe = 1
                if (!$targetProjectId && $client) {
                    $stmtP = $pdo->prepare("SELECT id FROM projects WHERE client_id = ? AND requires_nfe = 1 AND status = 'active' LIMIT 1");
                    $stmtP->execute([$client['id']]);
                    $targetProjectId = $stmtP->fetchColumn();
                }

                if ($targetProjectId) {
                    $stmtPInfo = $pdo->prepare("SELECT requires_nfe, nfe_trigger, nfe_service_description FROM projects WHERE id = ?");
                    $stmtPInfo->execute([$targetProjectId]);
                    $pInfo = $stmtPInfo->fetch(PDO::FETCH_ASSOC);

                    if ($pInfo && (int)$pInfo['requires_nfe'] === 1 && ($pInfo['nfe_trigger'] ?? 'on_payment') === 'on_payment') {
                        $nfeRes = $billingManager->emitAsaasInvoiceForProject(
                            $paymentId,
                            $targetProjectId,
                            $value,
                            $pInfo['nfe_service_description'] ?: null
                        );
                        if (!empty($nfeRes['success'])) {
                            $nfseNumero = $nfeRes['invoice_number'] ?? '';
                            $nfseLink   = $nfeRes['pdf_url'] ?? '';
                            $nfseStatus = $nfeRes['status'] ?? 'SCHEDULED';
                        }
                        logWebhook('NFS-e Automática no Pagamento', ['payment_id' => $paymentId, 'project_id' => $targetProjectId, 'result' => $nfeRes]);
                    }
                }
            } catch (Throwable $e) {
                logWebhook('ERRO ao processar NFS-e automática no pagamento', $e->getMessage());
            }

            // Tentar Automação (Gatilho)
            $context = [
                'client' => $client,
                'payment' => ['id' => $paymentId, 'value' => $value],
                'invoice' => [
                    'id'               => $payment['invoiceNumber'] ?? $paymentId,
                    'project_id'       => $targetProjectId,
                    'asaas_payment_id' => $paymentId,
                    'amount'           => number_format($value, 2, ',', '.'),
                    'due_date'         => !empty($payment['dueDate']) ? date('d/m/Y', strtotime($payment['dueDate'])) : '',
                    'description'      => $payment['description'] ?? 'Serviços contratados',
                    'url'              => $payment['invoiceUrl'] ?? '',
                    'nfse_numero'      => $nfseNumero,
                    'nfse_link'        => $nfseLink,
                    'nfse_status'      => $nfseStatus,
                ],
                'value' => number_format($value, 2, ',', '.'),
                'email' => $client['email']
            ];

            // Tenta disparar automação configurada
            $automationTriggered = function_exists('triggerAutomation') ? triggerAutomation('invoice.paid', $context) : false;

            // Se não houve automação, enviar email padrão (Hardcoded)
            if (!$automationTriggered && !empty($client['email'])) {
                try {
                    require_once __DIR__ . '/classes/MailSender.php';
                    $mailer = new MailSender();
                    $mailer->send([
                        'to' => [$client['email']],
                        'subject' => 'Pagamento Confirmado - 3 Pixel Design',
                        'html' => "<h3>Pagamento Confirmado</h3><p>Olá {$client['name']},</p><p>Recebemos o pagamento de R$ " . number_format($value, 2, ',', '.') . " referente à sua assinatura/fatura.</p><p>Muito obrigado!</p>",
                        'text' => "Olá {$client['name']}, recebemos o pagamento de R$ " . number_format($value, 2, ',', '.') . "."
                    ]);
                } catch (Throwable $e) { error_log("Erro ao enviar email pagamento: " . $e->getMessage()); }
            }

            logWebhook('Cliente reativado', ['client_id' => $client['id'], 'customer_id' => $customerId]);

        } catch (Throwable $e) {
            logWebhook('ERRO ao reativar cliente', $e->getMessage());
            // Não falhar o webhook por erro na reativação — notificações já foram enviadas acima
        }
    }

    return ['success' => true, 'message' => 'Pagamento confirmado e projetos reativados'];
}

function processarPagamentoVencido($pdo, $data) {
    global $apiKey, $envType;
    $envType = $envType ?? 'production';
    
    $payment = $data['payment'] ?? [];
    $paymentId = $payment['id'] ?? null;
    $customerId = $payment['customer'] ?? null;
    $subscriptionId = $payment['subscription'] ?? null;
    $value = $payment['value'] ?? 0;
    
    if (!$paymentId) {
        logWebhook('ERRO: ID do pagamento não encontrado', $data);
        return ['success' => false, 'message' => 'ID do pagamento não encontrado'];
    }
    
    // Buscar cliente pelo asaas_customer_id (suporte a aliases e mesclados)
    $client = null;
    if ($customerId) {
        $client = findMasterClientByAsaasCustomerId($pdo, $customerId);
        
        if ($client) {
            try {
                // Marca o cliente como Inadimplente assim que a fatura vence (não espera os 5 dias
                // de tolerância do cron_suspension.php, que só chega a suspender o serviço).
                // Não sobrescreve quem já está 'suspended' ou foi desativado manualmente ('inactive').
                $stmtOverdue = $pdo->prepare("UPDATE clients SET status = 'overdue' WHERE id = ? AND status = 'active'");
                $stmtOverdue->execute([$client['id']]);

                // Usar BillingManager para suspender projetos
                $billingManager = new BillingManager($pdo, $apiKey, $envType);

                // Enviar Notificação (Alerta)
                if ($client['user_id']) {
                    sendNotification(
                        $client['user_id'],
                        'Pagamento Vencido',
                        "Sua fatura venceu. Apos 5 dias, os servicos podem ser suspensos.",
                        'warning'
                    );
                }
                
                // Tentar Automação (Gatinho)
                $context = [
                    'client' => $client,
                    'payment' => ['id' => $paymentId, 'value' => $value],
                    'invoice' => [
                        'amount' => number_format($value, 2, ',', '.'),
                        'due_date' => !empty($payment['dueDate']) ? date('d/m/Y', strtotime($payment['dueDate'])) : '',
                        'description' => $payment['description'] ?? '',
                        'url' => $payment['invoiceUrl'] ?? ''
                    ],
                    'value' => number_format($value, 2, ',', '.'),
                    'email' => $client['email']
                ];
                $automationTriggered = function_exists('triggerAutomation') ? triggerAutomation('invoice.overdue', $context) : false;

                // Enviar Email (Novo)
                if (!$automationTriggered && !empty($client['email'])) {
                    try {
                        require_once __DIR__ . '/classes/MailSender.php';
                        $mailer = new MailSender();
                        $mailer->send([
                            'to' => [$client['email']],
                            'subject' => 'Aviso de Fatura Vencida',
                            'html' => "<h3>Fatura Vencida</h3><p>Olá {$client['name']},</p><p>Consta em nosso sistema uma fatura vencida. Evite a suspensão dos serviços regularizando o pagamento o quanto antes.</p>",
                            'text' => "Olá {$client['name']}, consta uma fatura vencida em nosso sistema."
                        ]);
                    } catch (Exception $e) { error_log("Erro ao enviar email vencimento: " . $e->getMessage()); }
                }

                logWebhook('Pagamento Vencido (Suspensão agendada)', ['client_id' => $client['id'], 'customer_id' => $customerId]);
            } catch (Exception $e) {
                logWebhook('ERRO ao processar vencimento', $e->getMessage());
            }
        }
    }
    // Atualizar a tabela payments
    try {
        $stmtPayment = $pdo->prepare("UPDATE payments SET status = 'OVERDUE', updated_at = NOW() WHERE asaas_id = ?");
        $stmtPayment->execute([$paymentId]);
    } catch(Exception $e) {}
    
    registrarLogPagamento($pdo, $paymentId, $customerId, 0, 'OVERDUE', 'Pagamento vencido via webhook');
    
    return ['success' => true, 'message' => 'Pagamento vencido registrado (suspensao pendente cron)'];
}

function processarPagamentoEstornado($pdo, $data) {
    $payment = $data['payment'] ?? [];
    $paymentId = $payment['id'] ?? null;
    $customerId = $payment['customer'] ?? null;
    $value = $payment['value'] ?? 0;
    
    if (!$paymentId) {
        return ['success' => false, 'message' => 'ID do pagamento não encontrado'];
    }
    // Atualizar tabela payments
    try {
        $stmtPayment = $pdo->prepare("UPDATE payments SET status = 'REFUNDED', updated_at = NOW() WHERE asaas_id = ?");
        $stmtPayment->execute([$paymentId]);
    } catch(Exception $e) {}
    
    registrarLogPagamento($pdo, $paymentId, $customerId, $value, 'REFUNDED', 'Pagamento estornado via webhook');
    
    return ['success' => true, 'message' => 'Estorno processado'];
}

function processarPagamentoAtualizado($pdo, $data) {
    $payment = $data['payment'] ?? [];
    $paymentId = $payment['id'] ?? null;
    $customerId = $payment['customer'] ?? null;
    $status = $payment['status'] ?? '';
    
    if (!$paymentId) {
        return ['success' => false, 'message' => 'ID do pagamento não encontrado'];
    }
    // Atualizar tabela payments
    try {
        $stmtPayment = $pdo->prepare("UPDATE payments SET status = ?, updated_at = NOW() WHERE asaas_id = ?");
        $stmtPayment->execute([$status, $paymentId]);
    } catch(Exception $e) {}
    
    registrarLogPagamento($pdo, $paymentId, $customerId, 0, $status, 'Pagamento atualizado via webhook');
    
    return ['success' => true, 'message' => 'Pagamento atualizado'];
}

function processarPagamentoCriado($pdo, $data) {
    $payment = $data['payment'] ?? [];
    $paymentId = $payment['id'] ?? null;
    $subscriptionId = $payment['subscription'] ?? null;
    $customerId = $payment['customer'] ?? null;
    $value = (float)($payment['value'] ?? 0);
    $netValue = (float)($payment['netValue'] ?? $value);
    $dueDate = $payment['dueDate'] ?? null;
    $description = $payment['description'] ?? 'Mensalidade / Serviço';
    $billingType = $payment['billingType'] ?? 'BOLETO';
    $status = $payment['status'] ?? 'PENDING';
    $invoiceUrl = $payment['invoiceUrl'] ?? null;
    $bankSlipUrl = $payment['bankSlipUrl'] ?? null;

    $client = null;
    if ($customerId) {
        $client = findMasterClientByAsaasCustomerId($pdo, $customerId);
    }

    // 1. Garantir que toda cobrança gerada no Asaas fique salva localmente em `payments`
    // para que a Régua de Cobrança nativa do CRM (antes do vencimento, no dia e vencida) funcione 100% independente do Asaas
    if ($paymentId) {
        try {
            $stmtUpsert = $pdo->prepare("
                INSERT INTO payments (
                    asaas_id, client_id, customer_asaas_id, customer_name,
                    value, net_value, description, billing_type, status,
                    due_date, invoice_url, bank_slip_url, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
                ON DUPLICATE KEY UPDATE
                    client_id = COALESCE(VALUES(client_id), client_id),
                    value = VALUES(value),
                    net_value = VALUES(net_value),
                    description = COALESCE(VALUES(description), description),
                    status = VALUES(status),
                    due_date = COALESCE(VALUES(due_date), due_date),
                    invoice_url = COALESCE(VALUES(invoice_url), invoice_url),
                    bank_slip_url = COALESCE(VALUES(bank_slip_url), bank_slip_url),
                    updated_at = NOW()
            ");
            $stmtUpsert->execute([
                $paymentId,
                $client['id'] ?? null,
                $customerId,
                $client['name'] ?? ($payment['customerName'] ?? null),
                $value,
                $netValue,
                $description,
                $billingType,
                $status,
                $dueDate,
                $invoiceUrl,
                $bankSlipUrl
            ]);
        } catch (Throwable $e) {
            logWebhook('AVISO: Falha ao sincronizar PAYMENT_CREATED na tabela payments', $e->getMessage());
        }
    }

    // PAYMENT_CREATED de uma cobrança avulsa já dispara invoice.created direto em api_charges.php
    if (!$subscriptionId) {
        return ['success' => true, 'message' => 'Pagamento avulso sincronizado localmente'];
    }

    try {
        $stmt = $pdo->prepare("SELECT client_id, created_at FROM subscriptions WHERE asaas_subscription_id = ?");
        $stmt->execute([$subscriptionId]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$client && $subscription && !empty($subscription['client_id'])) {
            $stmtC = $pdo->prepare("SELECT id, user_id, name, email FROM clients WHERE id = ?");
            $stmtC->execute([$subscription['client_id']]);
            $client = $stmtC->fetch(PDO::FETCH_ASSOC);
        }

        if ($client && function_exists('triggerAutomation')) {
            global $apiKey, $envType;
            $nfseNumero = '';
            $nfseLink   = '';
            $nfseStatus = '';
            $targetProjectId = null;

            // Verificar se existe projeto configurado para emitir NFS-e ao gerar cobrança (on_creation)
            try {
                $stmtP = $pdo->prepare("SELECT id, requires_nfe, nfe_trigger, nfe_service_description FROM projects WHERE client_id = ? AND requires_nfe = 1 AND status = 'active' ORDER BY id DESC LIMIT 1");
                $stmtP->execute([$client['id']]);
                $pInfo = $stmtP->fetch(PDO::FETCH_ASSOC);
                if ($pInfo) {
                    $targetProjectId = (int)$pInfo['id'];
                    if (in_array($pInfo['nfe_trigger'] ?? 'on_payment', ['on_creation', 'on_invoice_created'], true)) {
                        $billingManager = new BillingManager($pdo, $apiKey, $envType ?? 'production');
                        $nfeRes = $billingManager->emitAsaasInvoiceForProject(
                            $paymentId,
                            $targetProjectId,
                            $value,
                            $pInfo['nfe_service_description'] ?: $description
                        );
                        if (!empty($nfeRes['success'])) {
                            $nfseNumero = $nfeRes['invoice_number'] ?? '';
                            $nfseLink   = $nfeRes['pdf_url'] ?? '';
                            $nfseStatus = $nfeRes['status'] ?? 'SCHEDULED';
                        }
                        logWebhook('NFS-e Automática ao Gerar Fatura (Assinatura)', ['payment_id' => $paymentId, 'project_id' => $targetProjectId, 'result' => $nfeRes]);
                    } else {
                        $nfseStatus = 'ON_PAYMENT';
                    }
                }
            } catch (Throwable $eNfe) {
                logWebhook('AVISO: Falha ao emitir NFS-e on_creation em PAYMENT_CREATED', $eNfe->getMessage());
            }

            $dueFmt = $dueDate ? date('d/m/Y', strtotime($dueDate)) : date('d/m/Y');
            $payUrl = $invoiceUrl ?: ('https://painel.3pixeldesign.com.br/faturas_cliente.php');
            $invoiceNumber = $payment['invoiceNumber'] ?? $paymentId;

            $context = [
                'client' => $client,
                'subscription' => ['id' => $subscriptionId, 'value' => number_format($value, 2, ',', '.')],
                'invoice' => [
                    'id'               => $invoiceNumber,
                    'project_id'       => $targetProjectId,
                    'asaas_payment_id' => $paymentId,
                    'amount'           => number_format($value, 2, ',', '.'),
                    'due_date'         => $dueFmt,
                    'description'      => $description,
                    'url'              => $payUrl,
                    'asaas_url'        => $invoiceUrl ?? '',
                    'nfse_numero'      => $nfseNumero,
                    'nfse_link'        => $nfseLink,
                    'nfse_status'      => $nfseStatus,
                ],
                'value' => number_format($value, 2, ',', '.'),
                'email' => $client['email']
            ];

            // Só dispara "subscription.renewed" se a assinatura tiver mais de 24h; de qualquer forma,
            // se o admin quiser enviar a fatura gerada pela automação invoice.created, verificamos se já não foi disparada.
            $subscriptionAgeHours = ($subscription && !empty($subscription['created_at']))
                ? (strtotime('now') - strtotime($subscription['created_at'])) / 3600
                : 999;

            if ($subscriptionAgeHours >= 24) {
                triggerAutomation('subscription.renewed', $context);
            }
        }
    } catch (Throwable $e) {
        logWebhook('ERRO ao processar renovação de assinatura', $e->getMessage());
    }

    return ['success' => true, 'message' => 'Fatura de assinatura registrada e processada'];
}

function processarAssinaturaCriada($pdo, $data) {
    $subscription = $data['subscription'] ?? [];
    $subscriptionId = $subscription['id'] ?? null;
    $customerId = $subscription['customer'] ?? null;
    $value = $subscription['value'] ?? 0;
    $cycle = $subscription['cycle'] ?? 'MONTHLY';
    $nextDueDate = $subscription['nextDueDate'] ?? null;
    
    if (!$subscriptionId || !$customerId) {
        return ['success' => false, 'message' => 'Dados incompletos da assinatura'];
    }
    
    // Buscar cliente no banco (suporte a aliases e mesclados)
    $client = findMasterClientByAsaasCustomerId($pdo, $customerId);
    
    if ($client) {
        // Verificar se já existe assinatura
        $stmt = $pdo->prepare("SELECT id FROM subscriptions WHERE asaas_subscription_id = ?");
        $stmt->execute([$subscriptionId]);
        $existingSubscription = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$existingSubscription) {
            // Criar nova assinatura
            $stmt = $pdo->prepare("
                INSERT INTO subscriptions (client_id, plan_id, asaas_subscription_id, amount, billing_cycle, status, next_billing_date, created_at, updated_at)
                VALUES (?, NULL, ?, ?, ?, 'active', ?, NOW(), NOW())
            ");
            $billingCycle = $cycle === 'MONTHLY' ? 'monthly' : 'yearly';
            $stmt->execute([$client['id'], $subscriptionId, $value, $billingCycle, $nextDueDate]);

            // Notificar
            if ($client['user_id']) {
                sendNotification(
                    $client['user_id'],
                    'Assinatura Criada',
                    "Sua assinatura foi configurada com sucesso. Valor: R$ " . number_format($value, 2, ',', '.'),
                    'success'
                );
            }

            // Tentar Automação (Gatinho)
            $context = [
                'client' => $client,
                'subscription' => ['id' => $subscriptionId, 'value' => $value],
                'value' => number_format($value, 2, ',', '.'),
                'email' => $client['email']
            ];
            $automationTriggered = function_exists('triggerAutomation') ? triggerAutomation('subscription.created', $context) : false;

            // Enviar Email (Novo)
            if (!$automationTriggered && !empty($client['email'])) {
                try {
                    require_once __DIR__ . '/classes/MailSender.php';
                    $mailer = new MailSender();
                    $mailer->send([
                        'to' => [$client['email']],
                        'subject' => 'Assinatura Confirmada',
                        'html' => "<h3>Assinatura Confirmada</h3><p>Olá {$client['name']},</p><p>Sua assinatura foi criada com sucesso! Valor: R$ " . number_format($value, 2, ',', '.') . ".</p>",
                        'text' => "Assinatura criada com sucesso. Valor: R$ " . number_format($value, 2, ',', '.')
                    ]);
                } catch (Exception $e) { error_log("Erro ao enviar email assinatura: " . $e->getMessage()); }
            }

            // Notificar Admins (exceto quem tem 'clientes_ocultar_valores' marcado)
            try {
                $admins = getFinancialNotificationRecipients($pdo);
                foreach ($admins as $adminId) {
                    sendNotification(
                        $adminId,
                        'Nova Assinatura',
                        "Nova assinatura criada para " . ($client['name'] ?? 'Cliente') . ". Valor: R$ " . number_format($value, 2, ',', '.'),
                        'info'
                    );
                }
            } catch (Exception $e) { /* ignore */ }
        }
    }
    
    return ['success' => true, 'message' => 'Assinatura criada processada'];
}

function processarAssinaturaAtualizada($pdo, $data) {
    $subscription = $data['subscription'] ?? [];
    $subscriptionId = $subscription['id'] ?? null;
    $value = $subscription['value'] ?? 0;
    $status = $subscription['status'] ?? 'ACTIVE';
    $nextDueDate = $subscription['nextDueDate'] ?? null;
    
    if (!$subscriptionId) {
        return ['success' => false, 'message' => 'ID da assinatura não encontrado'];
    }
    
    // Atualizar assinatura
    $stmt = $pdo->prepare("
        UPDATE subscriptions 
        SET amount = ?, status = ?, next_billing_date = ?, updated_at = NOW() 
        WHERE asaas_subscription_id = ?
    ");
    $statusMap = ['ACTIVE' => 'active', 'INACTIVE' => 'inactive', 'EXPIRED' => 'expired'];
    $statusDb = $statusMap[$status] ?? 'active';
    $stmt->execute([$value, $statusDb, $nextDueDate, $subscriptionId]);
    
    return ['success' => true, 'message' => 'Assinatura atualizada'];
}

function processarAssinaturaCancelada($pdo, $data) {
    $subscription = $data['subscription'] ?? [];
    $subscriptionId = $subscription['id'] ?? null;

    if (!$subscriptionId) {
        return ['success' => false, 'message' => 'ID da assinatura não encontrado'];
    }

    // Cancelar assinatura
    $stmt = $pdo->prepare("UPDATE subscriptions SET status = 'cancelled', updated_at = NOW() WHERE asaas_subscription_id = ?");
    $stmt->execute([$subscriptionId]);

    // Buscar cliente dono da assinatura para disparar automação
    try {
        $stmt = $pdo->prepare("
            SELECT c.id, c.user_id, c.name, c.email
            FROM subscriptions s
            JOIN clients c ON c.id = s.client_id
            WHERE s.asaas_subscription_id = ?
        ");
        $stmt->execute([$subscriptionId]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($client && function_exists('triggerAutomation')) {
            triggerAutomation('subscription.canceled', [
                'client' => $client,
                'subscription' => ['id' => $subscriptionId],
                'email' => $client['email']
            ]);
        }
    } catch (Throwable $e) {
        logWebhook('ERRO ao disparar automação de assinatura cancelada', $e->getMessage());
    }

    return ['success' => true, 'message' => 'Assinatura cancelada'];
}

function registrarLogPagamento($pdo, $paymentId, $customerId, $value, $status, $description) {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO webhook_logs (event_type, payment_id, customer_id, amount, status, description, created_at)
            VALUES ('payment', ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$paymentId, $customerId, $value, $status, $description]);
    } catch (Exception $e) {
        // Se a tabela não existir, apenas logar no arquivo
        logWebhook('Aviso: Não foi possível registrar no banco', $e->getMessage());
    }
}

function logWebhook($message, $data) {
    global $logger;

    $logDir = __DIR__ . '/logs';
    if (!is_dir($logDir)) {
        mkdir($logDir, 0755, true);
    }
    
    $logFile = $logDir . '/webhooks.log';
    $timestamp = date('Y-m-d H:i:s');
    $dataStr = is_array($data) || is_object($data) ? json_encode($data, JSON_PRETTY_PRINT) : $data;
    
    $logEntry = "[$timestamp] $message\n";
    if ($dataStr) {
        $logEntry .= "Dados: $dataStr\n";
    }
    $logEntry .= str_repeat('-', 80) . "\n";
    
    file_put_contents($logFile, $logEntry, FILE_APPEND);

    // Also log to DB if available
    if (isset($logger) && $logger instanceof Logger) {
        $meta = is_array($data) ? $data : ['data' => $data];
        $type = stripos($message, 'erro') !== false ? 'error' : 'info';
        $logger->log($type, 'WEBHOOK', $message, $meta);
    }
}

function processarNotaFiscalAsaas($pdo, $data) {
    if (!isset($data['invoice'])) {
        return ['success' => false, 'message' => 'Nenhuma nota fiscal no payload'];
    }

    $invoice = $data['invoice'];
    $asaasInvoiceId = $invoice['id'] ?? null;
    $status = $invoice['status'] ?? null;
    $customerId = $invoice['customer'] ?? null;
    $paymentId = $invoice['payment'] ?? null;
    $externalRef = $invoice['externalReference'] ?? null;
    $pdfUrl = $invoice['pdfUrl'] ?? null;
    $xmlUrl = $invoice['xmlUrl'] ?? null;
    $number = $invoice['number'] ?? null;
    $value = $invoice['value'] ?? 0;
    
    if (!$asaasInvoiceId) {
        return ['success' => false, 'message' => 'ID da nota não encontrado'];
    }

    // Buscar cliente no banco (suporte a aliases e mesclados)
    $client = $customerId ? findMasterClientByAsaasCustomerId($pdo, $customerId) : null;

    // 1. Identificar com máxima precisão a qual PROJETO esta nota pertence
    $projectId = null;

    // Prioridade A: externalReference (PROJ_123)
    if (!empty($externalRef) && str_starts_with($externalRef, 'PROJ_')) {
        $candidateId = (int)substr($externalRef, 5);
        if ($candidateId > 0) {
            $stmtP = $pdo->prepare("SELECT id FROM projects WHERE id = ?");
            $stmtP->execute([$candidateId]);
            if ($stmtP->fetch()) {
                $projectId = $candidateId;
            }
        }
    }

    // Prioridade B: se já temos registro em project_invoices para essa nota ou payment
    if (!$projectId) {
        $stmtInv = $pdo->prepare("SELECT project_id FROM project_invoices WHERE asaas_invoice_id = ? OR (asaas_payment_id = ? AND asaas_payment_id IS NOT NULL) LIMIT 1");
        $stmtInv->execute([$asaasInvoiceId, $paymentId ?: 'NONE']);
        $pId = $stmtInv->fetchColumn();
        if ($pId) $projectId = (int)$pId;
    }

    // Prioridade C: buscar via cobrança avulsa (one_time_charges)
    if (!$projectId && !empty($paymentId)) {
        $stmtOtc = $pdo->prepare("SELECT project_id FROM one_time_charges WHERE asaas_payment_id = ? LIMIT 1");
        $stmtOtc->execute([$paymentId]);
        $pId = $stmtOtc->fetchColumn();
        if ($pId) $projectId = (int)$pId;
    }

    // Prioridade D: buscar projeto do cliente configurado para emitir nota
    if (!$projectId && $client) {
        $stmtP = $pdo->prepare("SELECT id FROM projects WHERE client_id = ? AND requires_nfe = 1 AND status = 'active' LIMIT 1");
        $stmtP->execute([$client['id']]);
        $pId = $stmtP->fetchColumn();
        if ($pId) $projectId = (int)$pId;
    }

    // Fallback: primeiro projeto ativo do cliente
    if (!$projectId && $client) {
        $stmtP = $pdo->prepare("SELECT id FROM projects WHERE client_id = ? AND status = 'active' LIMIT 1");
        $stmtP->execute([$client['id']]);
        $pId = $stmtP->fetchColumn();
        if ($pId) $projectId = (int)$pId;
    }

    if ($projectId) {
        $stmt = $pdo->prepare("SELECT id FROM project_invoices WHERE asaas_invoice_id = ?");
        $stmt->execute([$asaasInvoiceId]);
        $existingInvoice = $stmt->fetch();

        $invoiceNumber = $number ?: ('ASAAS-' . substr($asaasInvoiceId, -6));
        $fileName = "NFS-e Asaas {$invoiceNumber}.pdf";
        $notes = "Nota Fiscal emitida via Asaas (Status: {$status})" . ($paymentId ? " - Pagamento: {$paymentId}" : "");

        if ($existingInvoice) {
            $stmt = $pdo->prepare("
                UPDATE project_invoices 
                SET status = ?, amount = ?, file_path = ?, xml_url = ?, invoice_number = ?, asaas_payment_id = COALESCE(?, asaas_payment_id), file_name = ?, notes = ?, updated_at = NOW() 
                WHERE asaas_invoice_id = ?
            ");
            $stmt->execute([$status, $value, $pdfUrl ?: '', $xmlUrl ?: '', $invoiceNumber, $paymentId, $fileName, $notes, $asaasInvoiceId]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO project_invoices 
                (project_id, uploaded_by, invoice_number, file_path, xml_url, file_name, file_size, notes, issue_date, upload_date, asaas_invoice_id, asaas_payment_id, status, amount)
                VALUES (?, NULL, ?, ?, ?, ?, 0, ?, CURDATE(), NOW(), ?, ?, ?, ?)
            ");
            $stmt->execute([
                $projectId,
                $invoiceNumber,
                $pdfUrl ?: '',
                $xmlUrl ?: '',
                $fileName,
                $notes,
                $asaasInvoiceId,
                $paymentId,
                $status,
                $value
            ]);
        }

        // Se a nota foi autorizada pela prefeitura, notificar o cliente
        if (strtoupper($status) === 'AUTHORIZED' && $client) {
            if (!empty($client['user_id'])) {
                sendNotification(
                    $client['user_id'],
                    'Nota Fiscal Disponível',
                    "Sua Nota Fiscal (NFS-e) nº {$invoiceNumber} foi autorizada e está pronta para visualização.",
                    'success'
                );
            }

            // Enviar e-mail com a nota fiscal anexada/link
            if (!empty($client['email']) && !empty($pdfUrl)) {
                try {
                    require_once __DIR__ . '/classes/MailSender.php';
                    $mailer = new MailSender();
                    $mailer->send([
                        'to' => [$client['email']],
                        'subject' => "Sua Nota Fiscal de Serviço (NFS-e) nº {$invoiceNumber} - 3 Pixel Design",
                        'html' => "<h3>Nota Fiscal Disponível</h3><p>Olá, {$client['name']}!</p><p>A Nota Fiscal de Prestação de Serviços (NFS-e) nº <strong>{$invoiceNumber}</strong> no valor de <strong>R$ " . number_format($value, 2, ',', '.') . "</strong> foi autorizada pela prefeitura e já está disponível para download.</p><p><a href='{$pdfUrl}' style='display:inline-block;padding:12px 24px;background:#059669;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:bold;'>📄 Baixar Nota Fiscal (PDF)</a></p><p>Qualquer dúvida, estamos à disposição!</p>",
                        'text' => "Olá {$client['name']}, sua NFS-e nº {$invoiceNumber} no valor de R$ " . number_format($value, 2, ',', '.') . " está disponível: {$pdfUrl}"
                    ]);
                } catch (Throwable $e) {
                    error_log("Erro ao enviar email de NFS-e autorizada: " . $e->getMessage());
                }
            }
        }

        logWebhook('Nota fiscal vinculada com sucesso ao projeto #' . $projectId, ['invoice_id' => $asaasInvoiceId, 'number' => $invoiceNumber, 'status' => $status]);
    } else {
        logWebhook('AVISO: Nenhum projeto encontrado para vincular a Nota Fiscal Asaas', ['customer_id' => $customerId, 'invoice_id' => $asaasInvoiceId]);
    }

    return ['success' => true, 'message' => 'Nota fiscal processada'];
}

function processarSaidaAsaas($pdo, $data, $type) {
    $asaasId = '';
    $value = 0;
    $description = '';
    $date = date('Y-m-d');
    
    if ($type === 'TRANSFER') {
        $transfer = $data['transfer'] ?? [];
        $asaasId = $transfer['id'] ?? '';
        $value = abs($transfer['value'] ?? 0);
        $description = "Transferência Asaas: " . ($transfer['description'] ?? $asaasId);
        $date = isset($transfer['transferDate']) ? substr($transfer['transferDate'], 0, 10) : date('Y-m-d');
    } else if ($type === 'BILL') {
        $bill = $data['bill'] ?? $data['billPayment'] ?? [];
        $asaasId = $bill['id'] ?? '';
        $value = abs($bill['value'] ?? 0);
        $beneficiary = !empty($bill['beneficiaryName']) ? $bill['beneficiaryName'] : (!empty($bill['companyName']) ? $bill['companyName'] : '');
        $desc = !empty($bill['description']) ? $bill['description'] : $beneficiary;
        $description = 'Pagamento de conta' . ($desc ? ' - ' . $desc : '');
        $date = isset($bill['paymentDate']) ? substr($bill['paymentDate'], 0, 10) : (isset($bill['scheduleDate']) ? substr($bill['scheduleDate'], 0, 10) : date('Y-m-d'));
    }
    
    if (empty($asaasId) || $value <= 0) {
        return ['success' => false, 'message' => 'Dados de saída inválidos'];
    }
    
    try {
        // Verificar se já existe
        $stmt = $pdo->prepare("SELECT id FROM expenses WHERE asaas_id = ?");
        $stmt->execute([$asaasId]);
        if ($stmt->fetch()) {
            return ['success' => true, 'message' => 'Saída já registrada anteriormente'];
        }
        
        // Inserir como despesa
        $stmt = $pdo->prepare("INSERT INTO expenses (asaas_id, description, amount, date, category, source) VALUES (?, ?, ?, ?, 'Asaas', 'ASAAS')");
        // Nota: se a coluna 'source' não existir, vamos ignorar ou adaptar.
        // Verifiquei que a tabela tem: id, asaas_id, description, amount, date, category, recurring, created_at.
        // Vou usar apenas as colunas que garanto que existem.
        
        $stmt = $pdo->prepare("INSERT INTO expenses (asaas_id, description, amount, date, category) VALUES (?, ?, ?, ?, 'Asaas')");
        $stmt->execute([$asaasId, $description, $value, $date]);
        
        logWebhook("Saída Asaas registrada: $asaasId", ['value' => $value, 'type' => $type]);
        
        return ['success' => true, 'message' => 'Saída registrada com sucesso'];
    } catch (Exception $e) {
        logWebhook("ERRO ao registrar saída Asaas", $e->getMessage());
        return ['success' => false, 'message' => 'Erro ao registrar saída: ' . $e->getMessage()];
    }
}
?>
