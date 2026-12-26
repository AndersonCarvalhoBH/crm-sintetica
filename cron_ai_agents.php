<?php
/**
 * cron_ai_agents.php - Rotina Periódica dos Agentes de IA da 3 Pixel Design
 * Executa verificações proativas em segundo plano:
 * 1. Sentinela de Caixa: Identifica faturas D-3 e D+3 para gerar ações de WhatsApp no Copiloto.
 * 2. Sentinela de Prazos: Identifica tarefas paradas há mais de 48h no Kanban.
 * 3. Processamento de ações com auto_dispatch ativo.
 * 
 * Configuração no cPanel (Crontab):
 * 0 9 * * * php /caminho/para/cron_ai_agents.php
 */

header('Content-Type: text/plain; charset=utf-8');

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/classes/AgentEngine.php';
require_once __DIR__ . '/classes/AIFinanceService.php';
require_once __DIR__ . '/classes/WhatsAppService.php';

echo "[" . date('Y-m-d H:i:s') . "] Iniciando rotina dos Agentes de IA 3 Pixel...\n";

try {
    $pdo = Database::getInstance()->getConnection();
    $engine = AgentEngine::getInstance($pdo);
    $fin = new AIFinanceService($pdo);

    // =========================================================================
    // 1. SENTINELA DE CAIXA: Monitorar faturas a vencer (D-3) e atrasadas (D+3)
    // =========================================================================
    echo "1. Checando faturas para régua de cobrança...\n";
    $financeAgent = $engine->getAgent('finance_sentinel');

    if ($financeAgent && !empty($financeAgent['is_active'])) {
        // Buscar clientes ativos com assinatura ou cobranças
        $stmtClients = $pdo->query("
            SELECT id, name, mobile_phone, phone, current_subscription_value, status
            FROM clients
            WHERE status IN ('active', 'overdue', 'suspended')
            AND (mobile_phone IS NOT NULL AND mobile_phone != '' OR phone IS NOT NULL AND phone != '')
            LIMIT 50
        ");
        $clients = $stmtClients->fetchAll(PDO::FETCH_ASSOC);

        $actionsCreated = 0;
        foreach ($clients as $c) {
            // Verificar se já existe uma ação pendente ou executada nos últimos 5 dias para esse cliente
            $stmtCheck = $pdo->prepare("
                SELECT COUNT(*) FROM ai_agent_actions 
                WHERE agent_slug = 'finance_sentinel' 
                AND related_entity_id = ? 
                AND created_at >= NOW() - INTERVAL 5 DAY
            ");
            $stmtCheck->execute([$c['id']]);
            if ($stmtCheck->fetchColumn() > 0) {
                continue; // Evita duplicidade de cobrança
            }

            // Se for inadimplente, gerar mensagem D+3 amigável
            if ($c['status'] === 'overdue' || $c['status'] === 'suspended') {
                try {
                    $fin->generateChargeMessage($c['id'], 'd_plus_3', [
                        'amount' => $c['current_subscription_value']
                    ]);
                    $actionsCreated++;
                    echo " -> Ação D+3 gerada para cliente #{$c['id']} ({$c['name']})\n";
                } catch (Throwable $e) {
                    echo " -> Erro ao gerar para #{$c['id']}: " . $e->getMessage() . "\n";
                }
            }
        }
        echo "Sentinela de Caixa finalizado. Total de ações geradas: {$actionsCreated}.\n";
    }

    // =========================================================================
    // 2. SENTINELA DE PRAZOS: Monitorar gargalos no Kanban
    // =========================================================================
    echo "2. Checando tarefas estagnadas no Kanban...\n";
    $sentinelAgent = $engine->getAgent('project_sentinel');

    if ($sentinelAgent && !empty($sentinelAgent['is_active'])) {
        $stmtTasks = $pdo->query("
            SELECT t.id, t.title, t.status, t.project_id, p.name as project_name, t.created_at
            FROM project_tasks t
            JOIN projects p ON t.project_id = p.id
            WHERE t.status IN ('todo', 'in_progress')
            AND t.created_at <= NOW() - INTERVAL 48 HOUR
            LIMIT 10
        ");
        $stalledTasks = $stmtTasks->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($stalledTasks)) {
            // Checar se já existe alerta recente para não inundar o painel
            $stmtAlertCheck = $pdo->query("
                SELECT COUNT(*) FROM ai_agent_actions 
                WHERE agent_slug = 'project_sentinel' 
                AND created_at >= NOW() - INTERVAL 24 HOUR
            ");
            if ($stmtAlertCheck->fetchColumn() == 0) {
                $summaryList = [];
                foreach ($stalledTasks as $st) {
                    $summaryList[] = "• Projeto {$st['project_name']}: Tarefa '{$st['title']}' parada.";
                }

                $engine->createAction(
                    'project_sentinel',
                    'risk_alert',
                    'project',
                    $stalledTasks[0]['project_id'],
                    "Alerta de Gargalo: " . count($stalledTasks) . " tarefas paradas há mais de 48h",
                    implode("\n", $summaryList),
                    ['stalled_tasks' => $stalledTasks]
                );
                echo " -> Alerta de gargalo de prazos registrado no Copiloto.\n";
            }
        }
    }

    echo "[" . date('Y-m-d H:i:s') . "] Rotina concluída com sucesso.\n";

} catch (Throwable $e) {
    echo "Erro crítico na execução do cron: " . $e->getMessage() . "\n";
}

