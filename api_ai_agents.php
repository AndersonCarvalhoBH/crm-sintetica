<?php

/**

 * api_ai_agents.php - API REST para o Módulo de Agentes de IA da 3 Pixel Design

 */



header('Content-Type: application/json; charset=utf-8');

session_start();



// Verificação de autenticação admin

if (!isset($_SESSION['user_id']) || empty($_SESSION['role']) || $_SESSION['role'] !== 'admin') {

    http_response_code(403);

    echo json_encode(['success' => false, 'error' => 'Acesso negado. Apenas administradores.']);

    exit;

}



require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/helpers/permission_restrictions.php';
require_once __DIR__ . '/classes/AgentEngine.php';
require_once __DIR__ . '/classes/WhatsAppService.php';

$pdo = Database::getInstance()->getConnection();
$engine = AgentEngine::getInstance($pdo);

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$userId = (int)($_SESSION['user_id'] ?? 1);

// Validação de privilégios de Super Admin para ações administrativas/chaves
$currentAccess = getUserAccess($pdo, $userId);
$isSuperAdmin = (($_SESSION['role'] ?? '') === 'admin') && (empty($currentAccess['user_type_id']) || (($currentAccess['slug'] ?? '') === 'admin'));

$superAdminOnlyActions = [
    'update_agent', 'save_keys', 'get_keys', 'save_whatsapp',
    'get_whatsapp', 'test_whatsapp', 'test_llm', 'approve_action', 'reject_action'
];

if (in_array($action, $superAdminOnlyActions, true) && !$isSuperAdmin) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Acesso negado. Apenas o Super Administrador pode gerenciar configurações ou chaves de IA.']);
    exit;
}



try {

    switch ($action) {

        // 1. Listar Agentes

        case 'list_agents':

            $agents = $engine->listAgents();

            echo json_encode(['success' => true, 'agents' => $agents]);

            break;



        // 2. Atualizar Agente

        case 'update_agent':

            $slug = $_POST['slug'] ?? '';

            if (empty($slug)) throw new Exception("Slug do agente não informado.");



            $data = [

                'name' => $_POST['name'] ?? null,

                'description' => $_POST['description'] ?? null,

                'tone_of_voice' => $_POST['tone_of_voice'] ?? null,

                'system_prompt' => $_POST['system_prompt'] ?? null,

                'provider' => $_POST['provider'] ?? 'gemini',

                'model' => $_POST['model'] ?? 'gemini-flash-latest',

                'temperature' => (float)($_POST['temperature'] ?? 0.7),

                'is_active' => isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1,

                'auto_dispatch' => isset($_POST['auto_dispatch']) ? (int)$_POST['auto_dispatch'] : 0

            ];



            $res = $engine->updateAgent($slug, array_filter($data, fn($v) => !is_null($v)));

            echo json_encode(['success' => $res, 'message' => 'Agente atualizado com sucesso!']);

            break;



        // 3. Listar Ações do Copiloto (Feed)

        case 'list_actions':

            $status = $_GET['status'] ?? 'pending';

            $limit = (int)($_GET['limit'] ?? 50);

            $actions = $engine->getActions($status, $limit);

            echo json_encode(['success' => true, 'actions' => $actions]);

            break;



        // 4. Aprovar Ação com 1-Click

        case 'approve_action':

            $actionId = (int)($_POST['action_id'] ?? 0);

            if ($actionId <= 0) throw new Exception("ID da ação inválido.");



            $res = $engine->approveAction($actionId, $userId);

            echo json_encode(['success' => true, 'message' => $res['message'] ?? 'Ação aprovada e executada!']);

            break;



        // 5. Rejeitar / Descartar Ação

        case 'reject_action':

            $actionId = (int)($_POST['action_id'] ?? 0);

            if ($actionId <= 0) throw new Exception("ID da ação inválido.");



            $engine->rejectAction($actionId, $userId);

            echo json_encode(['success' => true, 'message' => 'Ação rejeitada com sucesso.']);

            break;



        // 6. Salvar Chaves de API de IA (Gemini / OpenAI)

        case 'save_keys':

            $geminiKey = trim($_POST['gemini_api_key'] ?? '');

            $openaiKey = trim($_POST['openai_api_key'] ?? '');



            // Garantir que a tabela system_config exista

            try {

                $pdo->exec("

                    CREATE TABLE IF NOT EXISTS `system_config` (

                        `id` INT AUTO_INCREMENT PRIMARY KEY,

                        `config_key` VARCHAR(100) UNIQUE NOT NULL,

                        `config_value` TEXT NULL,

                        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP

                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci

                ");

            } catch (Throwable $e) {}



            // Salvar em app_settings e system_config para redundância absoluta

            if (!empty($geminiKey)) {

                try {

                    $stmt = $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value) VALUES ('gemini_api_key', ?) ON DUPLICATE KEY UPDATE setting_value = ?");

                    $stmt->execute([$geminiKey, $geminiKey]);

                } catch (Throwable $e) {}

                try {

                    $stmt = $pdo->prepare("INSERT INTO system_config (config_key, config_value) VALUES ('gemini_api_key', ?) ON DUPLICATE KEY UPDATE config_value = ?");

                    $stmt->execute([$geminiKey, $geminiKey]);

                } catch (Throwable $e) {}

            }

            if (!empty($openaiKey)) {

                try {

                    $stmt = $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value) VALUES ('openai_api_key', ?) ON DUPLICATE KEY UPDATE setting_value = ?");

                    $stmt->execute([$openaiKey, $openaiKey]);

                } catch (Throwable $e) {}

                try {

                    $stmt = $pdo->prepare("INSERT INTO system_config (config_key, config_value) VALUES ('openai_api_key', ?) ON DUPLICATE KEY UPDATE config_value = ?");

                    $stmt->execute([$openaiKey, $openaiKey]);

                } catch (Throwable $e) {}

            }



            echo json_encode(['success' => true, 'message' => 'Chaves de IA salvas com sucesso!']);

            break;



        // 7. Obter Chaves de API mascaradas

        case 'get_keys':

            $keys = [];

            try {

                $stmt = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('gemini_api_key', 'openai_api_key')");

                $keys = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

            } catch (Throwable $e) {}



            if (empty($keys['gemini_api_key']) || empty($keys['openai_api_key'])) {

                try {

                    $stmt2 = $pdo->query("SELECT config_key, config_value FROM system_config WHERE config_key IN ('gemini_api_key', 'openai_api_key')");

                    $rows2 = $stmt2->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

                    if (empty($keys['gemini_api_key']) && !empty($rows2['gemini_api_key'])) {

                        $keys['gemini_api_key'] = $rows2['gemini_api_key'];

                    }

                    if (empty($keys['openai_api_key']) && !empty($rows2['openai_api_key'])) {

                        $keys['openai_api_key'] = $rows2['openai_api_key'];

                    }

                } catch (Throwable $e) {}

            }



            echo json_encode([

                'success' => true,

                'has_gemini' => !empty($keys['gemini_api_key']),

                'has_openai' => !empty($keys['openai_api_key']),

                'gemini_preview' => !empty($keys['gemini_api_key']) ? substr($keys['gemini_api_key'], 0, 6) . '...' . substr($keys['gemini_api_key'], -4) : '',

                'openai_preview' => !empty($keys['openai_api_key']) ? substr($keys['openai_api_key'], 0, 6) . '...' . substr($keys['openai_api_key'], -4) : ''

            ]);

            break;



        // 8. Salvar Configuração do WhatsApp

        case 'save_whatsapp':

            $wa = WhatsAppService::getInstance($pdo);

            $saved = $wa->saveConfig([

                'gateway_provider' => $_POST['gateway_provider'] ?? 'evolution',

                'api_url' => $_POST['api_url'] ?? '',

                'api_token' => $_POST['api_token'] ?? '',

                'instance_name' => $_POST['instance_name'] ?? '',

                'is_active' => isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1,

                'admin_phone_alerts' => $_POST['admin_phone_alerts'] ?? ''

            ]);

            echo json_encode(['success' => $saved, 'message' => 'Configurações de WhatsApp salvas com sucesso!']);

            break;



        // 9. Obter Configuração do WhatsApp

        case 'get_whatsapp':

            $wa = WhatsAppService::getInstance($pdo);

            $cfg = $wa->loadConfig();

            echo json_encode(['success' => true, 'config' => $cfg]);

            break;



        // 10. Testar Envio WhatsApp

        case 'test_whatsapp':

            $wa = WhatsAppService::getInstance($pdo);

            $target = $_POST['test_phone'] ?? null;

            $res = $wa->testConnection($target);

            echo json_encode(['success' => true, 'message' => 'Mensagem de teste enviada com sucesso!', 'details' => $res]);

            break;



        // 11. Testar Provedor de IA

        case 'test_llm':

            $provider = $_POST['provider'] ?? 'gemini';

            $model = $_POST['model'] ?? ($provider === 'gemini' ? 'gemini-flash-latest' : 'gpt-4o-mini');

            $testRes = $engine->callLLM(

                "Você é um assistente de teste de conexão da 3 Pixel Design.",

                "Responda apenas em uma linha: 'Conexão estabelecida com sucesso! Motor operacional.'",

                ['provider' => $provider, 'model' => $model]

            );



            if ($testRes['success']) {

                echo json_encode(['success' => true, 'response' => $testRes['content'], 'time_ms' => $testRes['execution_time_ms']]);

            } else {

                echo json_encode(['success' => false, 'error' => $testRes['error']]);

            }

            break;



        // 12. Triggers Específicos sob Demanda

        case 'trigger_lead_sdr':

            require_once __DIR__ . '/classes/AISdrService.php';

            $leadId = (int)($_POST['lead_id'] ?? 0);

            $sdr = new AISdrService($pdo);

            $result = $sdr->analyzeLead($leadId);

            echo json_encode(['success' => true, 'data' => $result]);

            break;



        case 'trigger_briefing_architect':

            require_once __DIR__ . '/classes/AIProjectService.php';

            $briefingId = (int)($_POST['briefing_id'] ?? 0);

            $arch = new AIProjectService($pdo);

            $result = $arch->processBriefing($briefingId);

            echo json_encode(['success' => true, 'data' => $result]);

            break;



        case 'trigger_finance_charge':

            require_once __DIR__ . '/classes/AIFinanceService.php';

            $clientId = (int)($_POST['client_id'] ?? 0);

            $stage = $_POST['stage'] ?? 'd_minus_3';

            $fin = new AIFinanceService($pdo);

            $result = $fin->generateChargeMessage($clientId, $stage, $_POST['charge_info'] ?? []);

            echo json_encode(['success' => true, 'data' => $result]);

            break;



        case 'trigger_ticket_triage':

            require_once __DIR__ . '/classes/AISupportService.php';

            $ticketId = (int)($_POST['ticket_id'] ?? 0);

            $triage = new AISupportService($pdo);

            $result = $triage->triageTicket($ticketId);

            echo json_encode(['success' => true, 'data' => $result]);

            break;



                // 13. Listar Conversas do WhatsApp (Concierge)

        case 'list_chats':

            $stmt = $pdo->query("

                SELECT c.*, 

                       (SELECT message FROM ai_whatsapp_messages WHERE chat_id = c.id ORDER BY id DESC LIMIT 1) as last_message,

                       (SELECT created_at FROM ai_whatsapp_messages WHERE chat_id = c.id ORDER BY id DESC LIMIT 1) as last_message_time

                FROM ai_whatsapp_chats c

                ORDER BY c.last_message_at DESC

                LIMIT 30

            ");

            $chats = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['success' => true, 'chats' => $chats]);

            break;



        // 14. Reativar IA em conversa que estava em modo humano

        case 'resume_ai_chat':

            $chatId = (int)($_POST['chat_id'] ?? 0);

            require_once __DIR__ . '/classes/WhatsAppConciergeService.php';

            $concierge = WhatsAppConciergeService::getInstance($pdo);

            $res = $concierge->resumeAi($chatId);

            echo json_encode(['success' => $res, 'message' => 'Atendimento com IA reativado com sucesso para este contato!']);

            break;



                // 15. Executar Comando no Copiloto Executivo (Linguagem Natural)

        case 'run_copilot_command':

            $command = trim($_POST['command'] ?? '');
            $history = json_decode($_POST['history'] ?? '[]', true) ?: [];

            if (empty($command)) throw new Exception("Digite um comando para o Copiloto.");

            require_once __DIR__ . '/classes/AICopilotService.php';

            $copilot = AICopilotService::getInstance($pdo);

            $result = $copilot->processCommand($command, 'panel', $userId, $history);

            echo json_encode(['success' => true, 'result' => $result]);

            break;



        default:

            throw new Exception("Ação desconhecida: '{$action}'");

    }



} catch (Throwable $e) {

    http_response_code(400);

    echo json_encode(['success' => false, 'error' => $e->getMessage()]);

}



