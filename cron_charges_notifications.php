<?php
/**
 * Cron Job - Régua Completa de Notificações de Faturas e Cobranças (100% Nativa do CRM)
 * Executar diariamente (recomendado: 08:30 da manhã)
 *
 * Etapas da Régua de Cobrança:
 * 1. Antes do Vencimento (5 e 3 dias antes) -> Evento: invoice.upcoming
 * 2. Véspera do Vencimento (1 dia antes)    -> Evento: invoice.due_tomorrow
 * 3. No Dia do Vencimento (Vence Hoje)      -> Evento: invoice.due_today
 * 4. Fatura Vencida (Atraso >= 1 dia)       -> Evento: invoice.overdue (e atualiza status para overdue)
 *
 * Cobre tanto Cobranças Avulsas/Projetos (one_time_charges / charges_view)
 * quanto Faturas de Assinaturas Recorrentes (payments + clients).
 */

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers/automation_helper.php';
require_once __DIR__ . '/classes/EmailQueueService.php';

echo "=== RÉGUA DE COBRANÇA E NOTIFICAÇÕES DE FATURAS ===\n";
echo "Data/Hora: " . date('Y-m-d H:i:s') . "\n\n";

try {
    $pdo = Database::getInstance()->getConnection();

    /**
     * Verifica se já enviamos ou enfileiramos o mesmo evento para o mesmo e-mail/fatura hoje,
     * evitando disparos duplicados caso o cron rode mais de uma vez no mesmo dia.
     */
    function alreadyNotifiedToday(PDO $pdo, string $eventCode, string $email, $invoiceId): bool {
        try {
            if ($invoiceId && is_numeric($invoiceId)) {
                $stmt = $pdo->prepare("
                    SELECT COUNT(*) FROM email_queue
                    WHERE event_code = ? AND invoice_id = ? AND DATE(created_at) = CURDATE()
                      AND status != 'canceled'
                ");
                $stmt->execute([$eventCode, (int)$invoiceId]);
                if ((int)$stmt->fetchColumn() > 0) {
                    return true;
                }
            }
            $stmt2 = $pdo->prepare("
                SELECT COUNT(*) FROM email_logs
                WHERE event_code = ? AND FIND_IN_SET(?, REPLACE(to_emails, ' ', '')) > 0
                  AND DATE(created_at) = CURDATE()
            ");
            $stmt2->execute([$eventCode, trim($email)]);
            return ((int)$stmt2->fetchColumn() > 0);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Monta o contexto padronizado para os templates de fatura ({{cliente.*}}, {{fatura.*}}, {{projeto.*}})
     */
    function buildInvoiceAutomationContext(array $item, int $daysUntilDue): array {
        $amountFmt = number_format((float)($item['total_amount'] ?? 0), 2, ',', '.');
        $dueFmt    = !empty($item['due_date']) ? date('d/m/Y', strtotime($item['due_date'])) : date('d/m/Y');
        $payLink   = !empty($item['payment_url'])
            ? $item['payment_url']
            : ('https://painel.3pixeldesign.com.br/pagar.php?id=' . ($item['id'] ?? ''));

        return [
            'client_id' => $item['client_id'] ?? null,
            'project_id'=> $item['project_id'] ?? null,
            'client' => [
                'id'    => $item['client_id'] ?? null,
                'name'  => $item['customer_name'] ?? 'Cliente',
                'email' => $item['customer_email'] ?? '',
            ],
            'project' => [
                'id'     => $item['project_id'] ?? null,
                'name'   => $item['project_name'] ?? '',
                'status' => 'active',
            ],
            'invoice' => [
                'id'               => $item['id'],
                'project_id'       => $item['project_id'] ?? null,
                'asaas_payment_id' => $item['asaas_payment_id'] ?? $item['asaas_id'] ?? '',
                'amount'           => $amountFmt,
                'due_date'         => $dueFmt,
                'description'      => $item['description'] ?? 'Serviços Digitais / Mensalidade',
                'url'              => $payLink,
                'asaas_url'        => $item['asaas_invoice_url'] ?? $payLink,
                'status'           => $item['status'] ?? 'pending',
                'days_until_due'   => $daysUntilDue,
            ],
            'email' => $item['customer_email'] ?? '',
        ];
    }

    /**
     * Busca faturas unificadas (Cobranças Avulsas + Assinaturas/Payments) para um determinado filtro de dias
     * $daysDiff = DATEDIFF(due_date, CURDATE()):
     *   +5 ou +3 = antes do vencimento
     *   +1       = vence amanhã
     *    0       = vence hoje
     *   < 0      = vencida
     */
    function fetchInvoicesByDaysDiff(PDO $pdo, ?int $exactDaysDiff = null, bool $overdueOnly = false): array {
        $results = [];

        // 1. Cobranças Avulsas / Projetos (charges_view)
        try {
            if ($overdueOnly) {
                $sqlOtc = "
                    SELECT cv.id, cv.client_id, cv.project_id, cv.customer_name, cv.customer_email, cv.project_name,
                           cv.description, cv.total_amount, cv.due_date, cv.status, cv.asaas_payment_id, cv.asaas_invoice_url,
                           DATEDIFF(cv.due_date, CURDATE()) AS days_diff,
                           COALESCE(c.billing_notify_email, 1) AS billing_notify_email,
                           COALESCE(c.billing_notify_whatsapp, 1) AS billing_notify_whatsapp
                    FROM charges_view cv
                    LEFT JOIN clients c ON c.id = cv.client_id
                    WHERE cv.status = 'pending' AND DATE(cv.due_date) < CURDATE()
                ";
                $stmt = $pdo->query($sqlOtc);
            } else {
                $sqlOtc = "
                    SELECT cv.id, cv.client_id, cv.project_id, cv.customer_name, cv.customer_email, cv.project_name,
                           cv.description, cv.total_amount, cv.due_date, cv.status, cv.asaas_payment_id, cv.asaas_invoice_url,
                           DATEDIFF(cv.due_date, CURDATE()) AS days_diff,
                           COALESCE(c.billing_notify_email, 1) AS billing_notify_email,
                           COALESCE(c.billing_notify_whatsapp, 1) AS billing_notify_whatsapp
                    FROM charges_view cv
                    LEFT JOIN clients c ON c.id = cv.client_id
                    WHERE cv.status = 'pending' AND DATEDIFF(cv.due_date, CURDATE()) = ?
                ";
                $stmt = $pdo->prepare($sqlOtc);
                $stmt->execute([$exactDaysDiff]);
            }

            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $row['source_type'] = 'otc';
                $row['payment_url'] = 'https://painel.3pixeldesign.com.br/pagar.php?id=' . $row['id'];
                $results[] = $row;
            }
        } catch (Throwable $e) {
            echo "   [Aviso] Erro ao consultar charges_view: " . $e->getMessage() . "\n";
        }

        // 2. Faturas de Assinaturas / Asaas (tabela payments) que não estejam duplicadas em one_time_charges
        try {
            if ($overdueOnly) {
                $sqlPay = "
                    SELECT p.id, p.asaas_id, p.client_id,
                           COALESCE(c.name, p.customer_name) AS customer_name,
                           c.email AS customer_email,
                           p.description, p.value AS total_amount, p.due_date, p.status,
                           p.invoice_url AS asaas_invoice_url,
                           DATEDIFF(p.due_date, CURDATE()) AS days_diff,
                           COALESCE(c.billing_notify_email, 1) AS billing_notify_email,
                           COALESCE(c.billing_notify_whatsapp, 1) AS billing_notify_whatsapp
                    FROM payments p
                    LEFT JOIN clients c ON c.id = p.client_id
                    WHERE p.status = 'PENDING'
                      AND DATE(p.due_date) < CURDATE()
                      AND DATE(p.due_date) >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
                      AND NOT EXISTS (
                          SELECT 1 FROM one_time_charges otc WHERE otc.asaas_payment_id = p.asaas_id
                      )
                ";
                $stmtP = $pdo->query($sqlPay);
            } else {
                $sqlPay = "
                    SELECT p.id, p.asaas_id, p.client_id,
                           COALESCE(c.name, p.customer_name) AS customer_name,
                           c.email AS customer_email,
                           p.description, p.value AS total_amount, p.due_date, p.status,
                           p.invoice_url AS asaas_invoice_url,
                           DATEDIFF(p.due_date, CURDATE()) AS days_diff,
                           COALESCE(c.billing_notify_email, 1) AS billing_notify_email,
                           COALESCE(c.billing_notify_whatsapp, 1) AS billing_notify_whatsapp
                    FROM payments p
                    LEFT JOIN clients c ON c.id = p.client_id
                    WHERE p.status = 'PENDING'
                      AND DATEDIFF(p.due_date, CURDATE()) = ?
                      AND NOT EXISTS (
                          SELECT 1 FROM one_time_charges otc WHERE otc.asaas_payment_id = p.asaas_id
                      )
                ";
                $stmtP = $pdo->prepare($sqlPay);
                $stmtP->execute([$exactDaysDiff]);
            }

            while ($row = $stmtP->fetch(PDO::FETCH_ASSOC)) {
                if (empty($row['customer_email'])) {
                    continue;
                }
                $row['source_type']  = 'payment';
                $row['project_id']   = null;
                $row['project_name'] = '';
                $row['payment_url']  = !empty($row['asaas_invoice_url'])
                    ? $row['asaas_invoice_url']
                    : 'https://painel.3pixeldesign.com.br/faturas_cliente.php';
                $results[] = $row;
            }
        } catch (Throwable $e) {
            echo "   [Aviso] Erro ao consultar payments: " . $e->getMessage() . "\n";
        }

        return $results;
    }

    // =========================================================================
    // 1. ANTES DO VENCIMENTO (5 dias e 3 dias antes) -> invoice.upcoming
    // =========================================================================
    foreach ([5, 3] as $daysBefore) {
        echo "1. Verificando faturas que vencem em {$daysBefore} dias (invoice.upcoming)...\n";
        $upcomingList = fetchInvoicesByDaysDiff($pdo, $daysBefore, false);
        echo "   Encontradas: " . count($upcomingList) . "\n";

        foreach ($upcomingList as $charge) {
            $email = trim($charge['customer_email'] ?? '');
            if (empty($email)) continue;

            if ((int)($charge['billing_notify_email'] ?? 1) === 0) {
                echo "   🔇 [E-mail Silenciado] Cliente '{$charge['customer_name']}' configurado para NÃO receber e-mails de cobrança (Fatura #{$charge['id']})\n";
                continue;
            }

            if (alreadyNotifiedToday($pdo, 'invoice.upcoming', $email, $charge['id'])) {
                echo "   ⏭️ Já notificado hoje: {$email} (Fatura #{$charge['id']})\n";
                continue;
            }

            $ctx = buildInvoiceAutomationContext($charge, $daysBefore);
            $sent = triggerAutomation('invoice.upcoming', $ctx);
            echo $sent
                ? "   ✅ [invoice.upcoming] Enviado para {$email} (vence em {$daysBefore} dias)\n"
                : "   ℹ️ [invoice.upcoming] Automação desativada ou sem destinatário para {$email}\n";
        }
        echo "\n";
    }

    // =========================================================================
    // 2. VÉSPERA DO VENCIMENTO (1 dia antes) -> invoice.due_tomorrow
    // =========================================================================
    echo "2. Verificando faturas que vencem AMANHÃ - 1 dia antes (invoice.due_tomorrow)...\n";
    $tomorrowList = fetchInvoicesByDaysDiff($pdo, 1, false);
    echo "   Encontradas: " . count($tomorrowList) . "\n";

    foreach ($tomorrowList as $charge) {
        $email = trim($charge['customer_email'] ?? '');
        if (empty($email)) continue;

        if ((int)($charge['billing_notify_email'] ?? 1) === 0) {
            echo "   🔇 [E-mail Silenciado] Cliente '{$charge['customer_name']}' configurado para NÃO receber e-mails de cobrança (Fatura #{$charge['id']})\n";
            continue;
        }

        if (alreadyNotifiedToday($pdo, 'invoice.due_tomorrow', $email, $charge['id'])) {
            echo "   ⏭️ Já notificado hoje: {$email} (Fatura #{$charge['id']})\n";
            continue;
        }

        $ctx = buildInvoiceAutomationContext($charge, 1);
        $sent = triggerAutomation('invoice.due_tomorrow', $ctx);
        echo $sent
            ? "   ✅ [invoice.due_tomorrow] Enviado para {$email} (vence amanhã)\n"
            : "   ℹ️ [invoice.due_tomorrow] Automação desativada ou sem destinatário para {$email}\n";
    }
    echo "\n";

    // =========================================================================
    // 3. NO DIA DO VENCIMENTO (Vence Hoje - 0 dias) -> invoice.due_today
    // =========================================================================
    echo "3. Verificando faturas que vencem HOJE (invoice.due_today)...\n";
    $dueTodayList = fetchInvoicesByDaysDiff($pdo, 0, false);
    echo "   Encontradas: " . count($dueTodayList) . "\n";

    foreach ($dueTodayList as $charge) {
        $email = trim($charge['customer_email'] ?? '');
        if (empty($email)) continue;

        if ((int)($charge['billing_notify_email'] ?? 1) === 0) {
            echo "   🔇 [E-mail Silenciado] Cliente '{$charge['customer_name']}' configurado para NÃO receber e-mails de cobrança (Fatura #{$charge['id']})\n";
            continue;
        }

        if (alreadyNotifiedToday($pdo, 'invoice.due_today', $email, $charge['id'])) {
            echo "   ⏭️ Já notificado hoje: {$email} (Fatura #{$charge['id']})\n";
            continue;
        }

        $ctx = buildInvoiceAutomationContext($charge, 0);
        $sent = triggerAutomation('invoice.due_today', $ctx);
        echo $sent
            ? "   ✅ [invoice.due_today] Enviado para {$email} (vence HOJE)\n"
            : "   ℹ️ [invoice.due_today] Automação desativada ou sem destinatário para {$email}\n";
    }
    echo "\n";

    // =========================================================================
    // 4. FATURAS VENCIDAS (due_date < CURDATE()) -> invoice.overdue
    // =========================================================================
    echo "4. Verificando faturas VENCIDAS (invoice.overdue)...\n";
    $overdueList = fetchInvoicesByDaysDiff($pdo, null, true);
    echo "   Encontradas: " . count($overdueList) . "\n";

    foreach ($overdueList as $charge) {
        // Atualizar status para overdue no banco
        if (($charge['source_type'] ?? '') === 'otc') {
            $pdo->prepare("UPDATE one_time_charges SET status = 'overdue' WHERE id = ?")->execute([$charge['id']]);
        } elseif (($charge['source_type'] ?? '') === 'payment') {
            $pdo->prepare("UPDATE payments SET status = 'OVERDUE', updated_at = NOW() WHERE id = ?")->execute([$charge['id']]);
        }

        $email = trim($charge['customer_email'] ?? '');
        if (empty($email)) continue;

        if ((int)($charge['billing_notify_email'] ?? 1) === 0) {
            echo "   🔇 [E-mail Silenciado] Cliente '{$charge['customer_name']}' configurado para NÃO receber e-mails de cobrança (Fatura #{$charge['id']})\n";
            continue;
        }

        if (alreadyNotifiedToday($pdo, 'invoice.overdue', $email, $charge['id'])) {
            echo "   ⏭️ Já notificado hoje: {$email} (Fatura #{$charge['id']})\n";
            continue;
        }

        $daysDiff = (int)($charge['days_diff'] ?? -1);
        $ctx = buildInvoiceAutomationContext($charge, $daysDiff);
        $ctx['invoice']['status'] = 'overdue';

        $sent = triggerAutomation('invoice.overdue', $ctx);
        echo $sent
            ? "   ✅ [invoice.overdue] Enviado para {$email} (vencida em " . date('d/m/Y', strtotime($charge['due_date'])) . ")\n"
            : "   ℹ️ [invoice.overdue] Automação desativada ou sem destinatário para {$email}\n";
    }

    // Processar fila pendente
    echo "\n5. Processando fila de e-mails (EmailQueueService)...\n";
    $queueService = new EmailQueueService($pdo);
    $processed = $queueService->processQueue(50);
    echo "   Processados da fila: {$processed}\n";

    echo "\n=== PROCESSAMENTO CONCLUÍDO ===\n";

} catch (Exception $e) {
    echo "ERRO: " . $e->getMessage() . "\n";
    exit(1);
}
?>
