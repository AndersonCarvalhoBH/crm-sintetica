<?php

// Redirecionar para dashboard completo
header('Location: dashboard_cliente_enhanced.php');
exit;

// Arquivo legado. Redirecionamento mantido.
// Credenciais removidas por segurança.
try {
    // $pdo = Database::getInstance()->getConnection(); // Se precisar recuperar no futuro

    
    // Buscar dados do cliente
    $stmt = $pdo->prepare("SELECT * FROM clients WHERE user_id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $client = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$client) {
        session_destroy();
        header('Location: login_cliente.php');
        exit;
    }
    
    // Buscar assinatura atual
    $stmt = $pdo->prepare("
        SELECT s.*, p.name as plan_name, p.description as plan_description, p.price, p.features
        FROM subscriptions s 
        LEFT JOIN plans p ON s.plan_id = p.id 
        WHERE s.client_id = ? 
        ORDER BY s.created_at DESC 
        LIMIT 1
    ");
    $stmt->execute([$client['id']]);
    $subscription = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Buscar pagamentos do Asaas
    $payments = [];
    $asaasCustomerId = $client['asaas_id'] ?? $client['asaas_customer_id'] ?? null;
    if (!empty($asaasCustomerId) && !empty($apiKey)) {
        $allPayments = [];
        $offset = 0;
        $limit = 100;
        do {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, "https://www.asaas.com/api/v3/payments?customer={$asaasCustomerId}&limit={$limit}&offset={$offset}&sort=dueDate&order=desc");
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
                $allPayments = array_merge($allPayments, $batch);
                $hasMore = $paymentsData['hasMore'] ?? false;
                $offset += $limit;
            } else {
                $hasMore = false;
            }
        } while ($hasMore);
        
        $payments = $allPayments;
    }

    // Buscar pagamentos manuais/PIX locais do cliente
    try {
        $clientId = $client['id'] ?? 0;
        $sqlManual = "SELECT * FROM manual_payments WHERE client_id = ?";
        $paramsManual = [$clientId];
        if (!empty($asaasCustomerId)) {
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
                'description' => $mr['description'] ?: 'Pagamento PIX Direto',
                'value' => (float)($mr['paid_value'] > 0 ? $mr['paid_value'] : $mr['original_value']),
                'dueDate' => $mr['due_date'] ?: ($mr['paid_at'] ? substr($mr['paid_at'], 0, 10) : date('Y-m-d')),
                'paidAt' => $mr['paid_at'],
                'status' => $mr['status'] ?: 'RECEIVED',
                'invoiceUrl' => $mr['receipt_url'] ?? null,
                'bankSlipUrl' => null
            ];
        }

        usort($payments, function($a, $b) {
            $dA = strtotime($a['dueDate'] ?? $a['paidAt'] ?? '1970-01-01');
            $dB = strtotime($b['dueDate'] ?? $b['paidAt'] ?? '1970-01-01');
            return $dB - $dA;
        });

    } catch (Exception $e) {}
    
} catch (Exception $e) {
    $error = $e->getMessage();
}

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Minha Conta - 3 Pixel Design</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; }
    </style>
</head>
<body class="bg-gray-50">
    <!-- Header -->
    <header class="bg-white border-b border-gray-200 sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex items-center justify-between h-16">
                <div class="flex items-center">
                    <div class="w-10 h-10 bg-blue-600 rounded-lg flex items-center justify-center">
                        <span class="text-white font-bold text-xl">3P</span>
                    </div>
                    <span class="ml-3 text-xl font-bold text-gray-900">Minha Conta</span>
                </div>
                <div class="flex items-center space-x-4">
                    <span class="text-sm text-gray-600">
                        <i class="fas fa-user mr-2"></i><?= htmlspecialchars($_SESSION['user_name']) ?>
                    </span>
                    <a href="logout.php" class="text-sm text-red-600 hover:text-red-700">
                        <i class="fas fa-sign-out-alt mr-2"></i>Sair
                    </a>
                </div>
            </div>
        </div>
    </header>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
        <!-- Cards de Resumo -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
            <!-- Status da Conta -->
            <div class="bg-white rounded-xl border border-gray-200 p-6">
                <div class="flex items-start justify-between mb-4">
                    <div>
                        <p class="text-sm text-gray-600 mb-1">STATUS DA CONTA</p>
                        <p class="text-2xl font-bold text-gray-900">
                            <?php
                            $statusColors = [
                                'active' => 'text-green-600',
                                'overdue' => 'text-red-600',
                                'suspended' => 'text-gray-600'
                            ];
                            $statusLabels = [
                                'active' => 'Ativa',
                                'overdue' => 'Inadimplente',
                                'suspended' => 'Suspensa'
                            ];
                            $statusColor = $statusColors[$client['status']] ?? 'text-gray-600';
                            $statusLabel = $statusLabels[$client['status']] ?? $client['status'];
                            ?>
                            <span class="<?= $statusColor ?>"><?= $statusLabel ?></span>
                        </p>
                    </div>
                    <div class="w-10 h-10 bg-blue-100 rounded-lg flex items-center justify-center">
                        <i class="fas fa-check-circle text-blue-600"></i>
                    </div>
                </div>
            </div>

            <!-- Plano Atual -->
            <div class="bg-white rounded-xl border border-gray-200 p-6">
                <div class="flex items-start justify-between mb-4">
                    <div>
                        <p class="text-sm text-gray-600 mb-1">PLANO ATUAL</p>
                        <p class="text-2xl font-bold text-gray-900">
                            <?= $subscription ? htmlspecialchars($subscription['plan_name']) : 'Nenhum' ?>
                        </p>
                    </div>
                    <div class="w-10 h-10 bg-purple-100 rounded-lg flex items-center justify-center">
                        <i class="fas fa-box text-purple-600"></i>
                    </div>
                </div>
                <?php if ($subscription): ?>
                    <p class="text-sm text-gray-600">
                        R$ <?= number_format($subscription['amount'], 2, ',', '.') ?> / <?= $subscription['billing_cycle'] === 'monthly' ? 'mês' : 'ano' ?>
                    </p>
                <?php endif; ?>
            </div>

            <!-- Próximo Vencimento -->
            <div class="bg-white rounded-xl border border-gray-200 p-6">
                <div class="flex items-start justify-between mb-4">
                    <div>
                        <p class="text-sm text-gray-600 mb-1">PRÓXIMO VENCIMENTO</p>
                        <p class="text-2xl font-bold text-gray-900">
                            <?php
                            if ($subscription && $subscription['next_billing_date']) {
                                echo date('d/m/Y', strtotime($subscription['next_billing_date']));
                            } else {
                                echo '-';
                            }
                            ?>
                        </p>
                    </div>
                    <div class="w-10 h-10 bg-yellow-100 rounded-lg flex items-center justify-center">
                        <i class="fas fa-calendar text-yellow-600"></i>
                    </div>
                </div>
            </div>
        </div>

        <!-- Meus Dados -->
        <div class="bg-white rounded-xl border border-gray-200 p-6 mb-8">
            <h2 class="text-lg font-semibold text-gray-900 mb-4">
                <i class="fas fa-user mr-2"></i>Meus Dados
            </h2>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <p class="text-sm text-gray-600">Nome</p>
                    <p class="text-base font-medium text-gray-900"><?= htmlspecialchars($client['name']) ?></p>
                </div>
                <div>
                    <p class="text-sm text-gray-600">Email</p>
                    <p class="text-base font-medium text-gray-900"><?= htmlspecialchars($client['email']) ?></p>
                </div>
                <div>
                    <p class="text-sm text-gray-600">CPF/CNPJ</p>
                    <p class="text-base font-medium text-gray-900"><?= htmlspecialchars($client['cpf_cnpj'] ?? '-') ?></p>
                </div>
                <div>
                    <p class="text-sm text-gray-600">Telefone</p>
                    <p class="text-base font-medium text-gray-900"><?= htmlspecialchars($client['mobile_phone'] ?? $client['phone'] ?? '-') ?></p>
                </div>
            </div>
        </div>

        <!-- Histórico de Pagamentos -->
        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-6">
                <h2 class="text-lg font-semibold text-gray-900">
                    <i class="fas fa-file-invoice-dollar mr-2 text-blue-600"></i>Histórico de Pagamentos
                </h2>
                <span class="text-xs text-gray-500 bg-gray-50 border border-gray-200 px-3 py-1 rounded-full shrink-0 self-start sm:self-auto">
                    Total: <?= count($payments) ?> cobranças no Asaas
                </span>
            </div>
            
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-gray-200">
                            <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Descrição</th>
                            <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Valor</th>
                            <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Vencimento</th>
                            <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Status</th>
                            <th class="text-left py-3 px-4 text-xs font-medium text-gray-500 uppercase">Ações</th>
                        </tr>
                    </thead>
                    <tbody id="clientPaymentsTbody" class="divide-y divide-gray-200">
                        <tr>
                            <td colspan="5" class="py-6 text-center text-gray-500">Carregando pagamentos...</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Controles de Paginação -->
            <div id="clientPaymentsPagination" class="flex flex-col sm:flex-row items-center justify-between gap-3 mt-4 pt-4 border-t border-gray-100">
                <div class="text-xs text-gray-500 font-medium" id="clientPaymentsInfo">
                    Exibindo pagamentos...
                </div>
                <div class="flex items-center gap-1" id="clientPaymentsNav">
                </div>
            </div>
        </div>
    </div>

    <script>
        const clientPaymentsData = <?= json_encode(array_values($payments), JSON_UNESCAPED_UNICODE) ?>;
        let clientCurrentPage = 1;
        const clientPmtPerPage = 5;

        function renderClientPaymentsTable(page = 1) {
            clientCurrentPage = page;
            const tbody = document.getElementById('clientPaymentsTbody');
            const info = document.getElementById('clientPaymentsInfo');
            const nav = document.getElementById('clientPaymentsNav');
            if (!tbody) return;

            if (!clientPaymentsData || clientPaymentsData.length === 0) {
                tbody.innerHTML = `<tr><td colspan="5" class="py-8 text-center text-gray-400"><i class="fas fa-inbox text-3xl mb-2"></i><p>Nenhum pagamento registrado</p></td></tr>`;
                if (info) info.innerText = '0 pagamentos';
                if (nav) nav.innerHTML = '';
                return;
            }

            const total = clientPaymentsData.length;
            const totalPages = Math.ceil(total / clientPmtPerPage);
            if (clientCurrentPage < 1) clientCurrentPage = 1;
            if (clientCurrentPage > totalPages) clientCurrentPage = totalPages;

            const start = (clientCurrentPage - 1) * clientPmtPerPage;
            const end = Math.min(start + clientPmtPerPage, total);
            const pageItems = clientPaymentsData.slice(start, end);

            let html = '';
            pageItems.forEach(payment => {
                const statusColors = {
                    'RECEIVED': 'bg-green-100 text-green-700',
                    'CONFIRMED': 'bg-green-100 text-green-700',
                    'PENDING': 'bg-yellow-100 text-yellow-700',
                    'OVERDUE': 'bg-red-100 text-red-700'
                };
                const statusLabels = {
                    'RECEIVED': 'Pago',
                    'CONFIRMED': 'Confirmado',
                    'PENDING': 'Pendente',
                    'OVERDUE': 'Vencido'
                };
                const color = statusColors[payment.status] || 'bg-gray-100 text-gray-700';
                const label = statusLabels[payment.status] || payment.status;

                const valFmt = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(payment.value || 0);
                let dueFmt = payment.dueDate || '-';
                if (dueFmt.includes('-')) {
                    const parts = dueFmt.split('T')[0].split('-');
                    if (parts.length === 3) dueFmt = `${parts[2]}/${parts[1]}/${parts[0]}`;
                }

                let actions = '';
                if (payment.invoiceUrl) {
                    actions += `<a href="${payment.invoiceUrl}" target="_blank" class="text-blue-600 hover:text-blue-700 mr-3 inline-flex items-center gap-1 text-xs font-semibold" title="Ver fatura"><i class="fas fa-file-invoice"></i> <span>Fatura</span></a>`;
                }
                if (payment.bankSlipUrl) {
                    actions += `<a href="${payment.bankSlipUrl}" target="_blank" class="text-green-600 hover:text-green-700 inline-flex items-center gap-1 text-xs font-semibold" title="Ver boleto"><i class="fas fa-barcode"></i> <span>Boleto</span></a>`;
                }

                html += `
                    <tr class="hover:bg-gray-50 transition-colors">
                        <td class="py-3.5 px-4 text-sm font-medium text-gray-900">
                            ${payment.description || 'Pagamento'}
                        </td>
                        <td class="py-3.5 px-4 text-sm font-semibold text-gray-900">${valFmt}</td>
                        <td class="py-3.5 px-4 text-xs text-gray-600">${dueFmt}</td>
                        <td class="py-3.5 px-4">
                            <span class="px-2.5 py-1 ${color} rounded-full text-xs font-semibold">
                                ${label}
                            </span>
                        </td>
                        <td class="py-3.5 px-4">
                            ${actions || '-'}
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
                navHtml += `<button onclick="renderClientPaymentsTable(${clientCurrentPage - 1})" ${clientCurrentPage === 1 ? 'disabled class="px-2.5 py-1 text-xs rounded-lg border border-gray-200 text-gray-300 cursor-not-allowed"' : 'class="px-2.5 py-1 text-xs rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 transition"'}>Anterior</button>`;

                for (let p = 1; p <= totalPages; p++) {
                    if (p === 1 || p === totalPages || (p >= clientCurrentPage - 1 && p <= clientCurrentPage + 1)) {
                        if (p === clientCurrentPage) {
                            navHtml += `<button class="px-3 py-1 text-xs rounded-lg bg-blue-600 text-white font-semibold shadow-sm">${p}</button>`;
                        } else {
                            navHtml += `<button onclick="renderClientPaymentsTable(${p})" class="px-3 py-1 text-xs rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 transition">${p}</button>`;
                        }
                    } else if (p === clientCurrentPage - 2 || p === clientCurrentPage + 2) {
                        navHtml += `<span class="px-1 text-xs text-gray-400">...</span>`;
                    }
                }

                navHtml += `<button onclick="renderClientPaymentsTable(${clientCurrentPage + 1})" ${clientCurrentPage === totalPages ? 'disabled class="px-2.5 py-1 text-xs rounded-lg border border-gray-200 text-gray-300 cursor-not-allowed"' : 'class="px-2.5 py-1 text-xs rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 transition"'}>Próximo</button>`;

                nav.innerHTML = navHtml;
            }
        }

        document.addEventListener('DOMContentLoaded', () => {
            renderClientPaymentsTable(1);
        });
    </script>
</body>
</html>
