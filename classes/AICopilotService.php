<?php
/**
 * AICopilotService - Copiloto Executivo de Comandos da 3 Pixel Design
 * Processa instruções em linguagem natural (via Painel e WhatsApp) e executa ações reais:
 * - Criar contratos preenchidos com link público
 * - Rastrear sites ao vivo, diagnosticar falhas e gerar propostas completas
 * - Criar tarefas no Kanban com prazos e horas
 * - Consultar faturas pendentes e status de projetos
 */

require_once __DIR__ . '/AgentEngine.php';
require_once __DIR__ . '/WhatsAppService.php';

class AICopilotService {
    private static $instance = null;
    private $pdo;
    private $engine;
    private $wa;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?: Database::getInstance()->getConnection();
        $this->engine = AgentEngine::getInstance($this->pdo);
        $this->wa = WhatsAppService::getInstance($this->pdo);
    }

    public static function getInstance(?PDO $pdo = null): self {
        if (self::$instance === null) {
            self::$instance = new self($pdo);
        }
        return self::$instance;
    }

    /**
     * Carrega permissões e restrições de acesso do usuário solicitante
     */
    public function getUserClearance(int $userId): array {
        try {
            $stmt = $this->pdo->prepare("
                SELECT u.id, u.name, u.email, u.role, u.user_type_id,
                       t.name as type_name, t.slug as type_slug, t.permissions_json
                FROM users u
                LEFT JOIN user_types t ON t.id = u.user_type_id
                WHERE u.id = ?
                LIMIT 1
            ");
            $stmt->execute([$userId]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$u) {
                return [
                    'user_id' => $userId,
                    'name' => 'Usuário',
                    'role' => 'staff',
                    'type_name' => 'Equipe',
                    'is_super_admin' => false,
                    'can_finance' => false,
                    'can_contracts' => false,
                    'can_briefings' => false,
                    'related_projects' => []
                ];
            }

            $isSuperAdmin = ($u['role'] === 'admin') && (empty($u['user_type_id']) || ($u['type_slug'] ?? '') === 'admin');
            
            $permissions = [];
            if (!empty($u['permissions_json'])) {
                $decoded = json_decode($u['permissions_json'], true);
                if (is_array($decoded)) {
                    $permissions = $decoded;
                }
            }

            $canFinance = $isSuperAdmin || (in_array('financeiro', $permissions, true) && !in_array('clientes_ocultar_valores', $permissions, true));
            $canContracts = $isSuperAdmin || in_array('propostas', $permissions, true) || in_array('leads', $permissions, true);
            $canBriefings = $isSuperAdmin || !in_array('clientes_ocultar_briefing_documentos', $permissions, true);

            // Buscar projetos relacionados
            require_once dirname(__DIR__) . '/helpers/permission_restrictions.php';
            $relatedProjects = $isSuperAdmin ? [] : getUserRelatedProjectIds($this->pdo, $userId);

            return [
                'user_id' => (int)$u['id'],
                'name' => $u['name'],
                'role' => $u['role'],
                'type_name' => $u['type_name'] ?? ($isSuperAdmin ? 'Administrador' : 'Equipe'),
                'is_super_admin' => $isSuperAdmin,
                'can_finance' => $canFinance,
                'can_contracts' => $canContracts,
                'can_briefings' => $canBriefings,
                'related_projects' => $relatedProjects
            ];
        } catch (Throwable $e) {
            return [
                'user_id' => $userId,
                'name' => 'Usuário',
                'role' => 'staff',
                'type_name' => 'Equipe',
                'is_super_admin' => false,
                'can_finance' => false,
                'can_contracts' => false,
                'can_briefings' => false,
                'related_projects' => []
            ];
        }
    }

    /**
     * Processa um comando em linguagem natural do usuário
     */
    public function processCommand(string $commandText, string $channel = 'panel', int $userId = 1, array $history = []): array {
        $cleanCmd = trim($commandText);
        if (empty($cleanCmd)) {
            return [
                'success' => false,
                'response_html' => 'Por favor, digite uma instrução ou comando.',
                'whatsapp_text' => 'Por favor, envie um comando.'
            ];
        }

        // 1. Obter credenciais e restrições do usuário solicitante
        $clearance = $this->getUserClearance($userId);

        // 2. Chamar classificação com histórico, regras determinísticas e escopo de acesso
        $intent = $this->classifyIntent($cleanCmd, $history, $clearance);

        // 3. Executar a ferramenta correspondente com validações estritas de segurança
        $toolResult = [];
        try {
            switch ($intent['tool']) {
                case 'access_denied_finance':
                case 'query_finance':
                    if (!$clearance['can_finance']) {
                        $toolResult = [
                            'success' => false,
                            'title' => 'Acesso Restrito ao Financeiro',
                            'html' => "
                                <div class='p-4 bg-amber-50 border border-amber-200 rounded-2xl text-xs text-amber-900 space-y-2'>
                                    <div class='font-bold flex items-center gap-1.5 text-sm text-amber-800'>
                                        <i class='fas fa-lock text-amber-600'></i> Acesso Restrito
                                    </div>
                                    <p class='text-amber-800 leading-relaxed'>
                                        Olá, <strong>" . htmlspecialchars($clearance['name']) . "</strong>. Você não possui permissão para consultar dados financeiros, saldos, faturamento ou inadimplência da 3 Pixel Design.
                                    </p>
                                    <div class='text-[11px] text-amber-700 bg-white/70 p-2 rounded-lg border border-amber-100'>
                                        Esta área é confidencial e restrita aos administradores. Caso necessite dessa informação, solicite autorização direta ao gestor.
                                    </div>
                                </div>
                            ",
                            'whatsapp' => "🔒 *Acesso Restrito:* Olá {$clearance['name']}, você não possui permissão para consultar dados financeiros ou faturamento da agência."
                        ];
                        break;
                    }
                    $toolResult = $this->executeQueryFinance($intent['params'] ?? []);
                    break;

                case 'manage_profitability':
                    if (!$clearance['can_finance']) {
                        $toolResult = [
                            'success' => false,
                            'title' => 'Acesso Restrito',
                            'html' => "<div class='p-3.5 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-900'>
                                <div class='font-bold flex items-center gap-1.5 text-sm text-amber-800 mb-1'><i class='fas fa-lock text-amber-600'></i> Acesso Restrito</div>
                                <p>A consulta de lucratividade, valores de contratos e rentabilidade por hora é restrita à administração.</p>
                            </div>",
                            'whatsapp' => "🔒 *Acesso Restrito:* A consulta de lucratividade e valores é restrita à administração."
                        ];
                        break;
                    }
                    $toolResult = $this->executeManageProfitability($intent['params'] ?? []);
                    break;

                case 'access_denied_contract':
                case 'create_contract':
                    if (!$clearance['can_contracts'] || !$clearance['can_finance']) {
                        $toolResult = [
                            'success' => false,
                            'title' => 'Acesso Restrito',
                            'html' => "<div class='p-3.5 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-900'>
                                <div class='font-bold flex items-center gap-1.5 text-sm text-amber-800 mb-1'><i class='fas fa-lock text-amber-600'></i> Acesso Restrito</div>
                                <p>Você não possui permissão para emitir contratos comerciais ou definir valores financeiros.</p>
                            </div>",
                            'whatsapp' => "🔒 *Acesso Restrito:* Você não possui permissão para emitir contratos comerciais."
                        ];
                        break;
                    }
                    $toolResult = $this->executeCreateContract($intent['params'] ?? [], $userId);
                    break;

                case 'analyze_site_and_proposal':
                    if (!$clearance['can_contracts']) {
                        $toolResult = [
                            'success' => false,
                            'title' => 'Acesso Restrito',
                            'html' => "<div class='p-3.5 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-900'>
                                <div class='font-bold flex items-center gap-1.5 text-sm text-amber-800 mb-1'><i class='fas fa-lock text-amber-600'></i> Acesso Restrito</div>
                                <p>Você não possui permissão para criar propostas comerciais com valores.</p>
                            </div>",
                            'whatsapp' => "🔒 *Acesso Restrito:* Você não possui permissão para propostas comerciais."
                        ];
                        break;
                    }
                    $toolResult = $this->executeAnalyzeSiteAndProposal($intent['params'] ?? [], $userId);
                    break;

                case 'create_task':
                    $toolResult = $this->executeCreateTask($intent['params'] ?? [], $userId, $clearance);
                    break;

                case 'query_projects':
                    $toolResult = $this->executeQueryProjects($intent['params'] ?? [], $clearance);
                    break;

                case 'manage_briefing_templates':
                    if (!$clearance['can_briefings']) {
                        $toolResult = [
                            'success' => false,
                            'title' => 'Acesso Restrito',
                            'html' => "<div class='p-3.5 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-900'>
                                <div class='font-bold flex items-center gap-1.5 text-sm text-amber-800 mb-1'><i class='fas fa-lock text-amber-600'></i> Acesso Restrito</div>
                                <p>Você não possui permissão para gerenciar templates de briefing.</p>
                            </div>",
                            'whatsapp' => "🔒 *Acesso Restrito:* Você não possui permissão para templates de briefing."
                        ];
                        break;
                    }
                    $toolResult = $this->executeManageBriefingTemplates($intent['params'] ?? []);
                    break;

                case 'general_manager_activation':
                    $toolResult = $this->executeGeneralManagerActivation($clearance);
                    break;

                case 'manage_github':
                    $toolResult = $this->executeManageGithub($intent['params'] ?? [], $clearance);
                    break;

                case 'manage_drive':
                    $toolResult = $this->executeManageDrive($intent['params'] ?? [], $clearance);
                    break;

                case 'manage_onboarding':
                    $toolResult = $this->executeManageOnboarding($intent['params'] ?? [], $clearance);
                    break;

                default:
                    $replyText = $intent['params']['reply'] ?? 'Como posso ajudar com suas tarefas ou projetos hoje?';
                    // Segurança Adicional: Se o colaborador tentar burlar para ver finanças, impedir vazamento de valores
                    if (!$clearance['can_finance'] && preg_match('/(fatur|lucr|inadimpl|recebid|a receber|saldo|r\$\s*[\d\.\,]+)/i', $replyText)) {
                        $replyText = "Olá " . htmlspecialchars($clearance['name']) . ", não tenho autorização para compartilhar informações sobre valores, finanças ou faturamento da agência. Posso ajudar com suas tarefas e projetos!";
                    }
                    $toolResult = [
                        'success' => true,
                        'title' => 'Resposta do Copiloto',
                        'html' => nl2br(htmlspecialchars($replyText)),
                        'whatsapp' => $replyText
                    ];
                    break;
            }
        } catch (Throwable $e) {
            $toolResult = [
                'success' => false,
                'title' => 'Erro ao executar comando',
                'html' => "<div class='text-red-600 font-semibold'><i class='fas fa-circle-exclamation mr-1'></i> " . htmlspecialchars($e->getMessage()) . "</div>",
                'whatsapp' => "❌ Erro ao executar: " . $e->getMessage()
            ];
        }

        return $toolResult;
    }

    /**
     * Usa a IA para mapear o comando em uma ferramenta e extrair parâmetros estruturados
     */
    /**
     * Retorna métricas em tempo real da agência para alimentar a consciência contextual do Gerente IA
     */
    public function getAgencyLiveMetrics(): array {
        try {
            $totalClients = (int)$this->pdo->query("SELECT COUNT(*) FROM clients")->fetchColumn();
            $activeClients = (int)$this->pdo->query("SELECT COUNT(*) FROM clients WHERE status = 'active'")->fetchColumn();
            $overdueClients = (int)$this->pdo->query("SELECT COUNT(*) FROM clients WHERE status IN ('overdue', 'suspended')")->fetchColumn();
            
            $totalOverdue = (float)$this->pdo->query("SELECT SUM(value) FROM payments WHERE status = 'OVERDUE' OR (status = 'PENDING' AND due_date < CURDATE())")->fetchColumn();
            $totalPending = (float)$this->pdo->query("SELECT SUM(value) FROM payments WHERE status = 'PENDING' AND due_date >= CURDATE()")->fetchColumn();
            
            $activeProjects = (int)$this->pdo->query("SELECT COUNT(*) FROM projects WHERE status = 'active'")->fetchColumn();
            $templatesCount = (int)$this->pdo->query("SELECT COUNT(*) FROM briefing_templates WHERE is_active = 1")->fetchColumn();

            return [
                'total_clients' => $totalClients,
                'active_clients' => $activeClients,
                'overdue_clients' => $overdueClients,
                'overdue_amount' => $totalOverdue,
                'pending_amount' => $totalPending,
                'active_projects' => $activeProjects,
                'templates_count' => $templatesCount
            ];
        } catch (Throwable $e) {
            return [];
        }
    }

    private function classifyIntent(string $commandText, array $history = [], array $clearance = []): array {
        $lower = mb_strtolower(trim($commandText));
        $canFinance = $clearance['can_finance'] ?? false;
        $canContracts = $clearance['can_contracts'] ?? false;
        $isSuperAdmin = $clearance['is_super_admin'] ?? false;

        // REGRA DE SEGURANÇA DETERMINÍSTICA 1: Bloqueio financeiro imediato
        if (!$canFinance && preg_match('/(fatur|quanto fatur|quanto faturei|quanto ganhei|quanto receb|recebido|a receber|saldo|inadimpl|extrato|caixa|financeiro|pagamento|fatura|cobran[cç]a|devedor|quem deve|lucratividade|rentabilidade|quanto cobr)/i', $lower)) {
            return [
                'tool' => 'access_denied_finance',
                'params' => []
            ];
        }

        // REGRA DE SEGURANÇA DETERMINÍSTICA 2: Bloqueio de emissão de contratos comerciais
        if ((!$canContracts || !$canFinance) && preg_match('/(gerar contrato|criar contrato|emitir contrato|fazer contrato|novo contrato)/i', $lower)) {
            return [
                'tool' => 'access_denied_contract',
                'params' => []
            ];
        }

        // A) Ordem de posicionamento de Gerente Geral / Braço Direito
        if (preg_match('/(bra[cç]o direito|meu gerente|entende de tudo|gerente da ag[eê]ncia|assuma a ger[eê]ncia|resolva tudo)/i', $lower)) {
            return [
                'tool' => 'general_manager_activation',
                'params' => []
            ];
        }

        // Checar se o comando é uma escolha numérica ou confirmação curta ('1', '2', '3', 'sim', 'ok', etc.)
        $isShortChoice = preg_match('/^(1|2|3|4|5|opcao 1|opcao 2|opcao 3|primeiro|segundo|terceiro|sim|pode|quero|faca)$/i', $lower);
        $lastAssistantMsg = "";
        if (!empty($history)) {
            foreach (array_reverse($history) as $h) {
                if (($h['role'] ?? '') === 'assistant') {
                    $lastAssistantMsg = mb_strtolower($h['content'] ?? '');
                    break;
                }
            }
        }

        // Se for escolha numérica/curta e o contexto anterior era sobre templates ou briefing
        if ($isShortChoice && (strpos($lastAssistantMsg, 'template') !== false || strpos($lastAssistantMsg, 'briefing') !== false || strpos($lastAssistantMsg, 'onboarding') !== false)) {
            $num = preg_replace('/[^0-9]/', '', $lower);
            $chosenOption = $num ?: 1;
            return [
                'tool' => 'manage_briefing_templates',
                'params' => ['option' => (int)$chosenOption]
            ];
        }

        // Regra determinística para templates e briefings
        if (preg_match('/(template|briefing|formulario|perguntas para cliente|onboarding cliente)/i', $lower)) {
            return [
                'tool' => 'manage_briefing_templates',
                'params' => ['query' => $commandText]
            ];
        }

        // Regras determinísticas imediatas (Zero Latência e 100% de precisão)
        // A) Pergunta sobre faturas pendentes / a receber / a vencer
        if (preg_match('/(pendente|a vencer|a receber|pr[oó]xim[oa]s? (fatura|pagamento|vencimento|cobran[cç]a))/i', $lower)) {
            return [
                'tool' => 'query_finance',
                'params' => ['filter' => 'pending']
            ];
        }

        // B) Pergunta sobre clientes em atraso / inadimplência / quem não pagou / devedores
        if (preg_match('/(atras|inadimpl|vencid|n[aã]o pag|devedor|quem deve)/i', $lower)) {
            return [
                'tool' => 'query_finance',
                'params' => ['filter' => 'overdue']
            ];
        }

        // C) Resumo geral de faturamento / caixa / saldo
        if (preg_match('/(resumo financeiro|faturamento|fluxo de caixa|situa[cç][aã]o do caixa|quanto receb|saldo atual)/i', $lower)) {
            return [
                'tool' => 'query_finance',
                'params' => ['filter' => 'summary']
            ];
        }

        // D) Pergunta sobre projetos ativos
        if (preg_match('/(projetos ativos|status dos projetos|quais projetos)/i', $lower)) {
            return [
                'tool' => 'query_projects',
                'params' => ['status' => 'active']
            ];
        }

        // E) Pergunta sobre GitHub / Repositorio / Commits / Branches
        if (preg_match('/(github|reposit[oó]rio|commits?|branch|pull request|git push|c[oó]digo da ferzan|reposit[oó]rio da)/i', $lower)) {
            if (preg_match('/(cri(e|ar|ando)|novo|ger(e|ar))/i', $lower)) {
                return [
                    'tool' => 'manage_github',
                    'params' => ['action' => 'create_repo', 'query' => $commandText]
                ];
            }
            return [
                'tool' => 'manage_github',
                'params' => ['action' => 'query_repo', 'query' => $commandText]
            ];
        }

        // F) Pergunta sobre Google Drive / Pasta do cliente / Arquivos do drive
        if (preg_match('/(google drive|pasta do drive|drive do cliente|link do drive|pasta da ferzan|drive da|arquivos do drive|pasta do cliente)/i', $lower)) {
            return [
                'tool' => 'manage_drive',
                'params' => ['query' => $commandText]
            ];
        }

        // G) Onboarding de Novo Cliente / Kit de Boas-Vindas
        if (preg_match('/(onboarding|kit de boas[- ]vindas|mensagem de boas[- ]vindas|dar as boas[- ]vindas)/i', $lower)) {
            return [
                'tool' => 'manage_onboarding',
                'params' => ['query' => $commandText]
            ];
        }

        // H) Lucratividade Real / ROI / Horas Trabalhadas
        if (preg_match('/(lucratividade|lucro real|retorno por hora|horas gastas|horas trabalhadas|roi do projeto|quanto lucramos|quanto cobramos por hora)/i', $lower)) {
            return [
                'tool' => 'manage_profitability',
                'params' => ['query' => $commandText]
            ];
        }

        // Se não for uma das regras diretas, delegar para a IA com suporte a histórico
        $m = $this->getAgencyLiveMetrics();

        $userName = $clearance['name'] ?? 'Colaborador';
        $userRole = $clearance['type_name'] ?? 'Equipe';

        if ($isSuperAdmin) {
            $overdueFmt = number_format($m['overdue_amount'] ?? 0, 2, ',', '.');
            $pendingFmt = number_format($m['pending_amount'] ?? 0, 2, ',', '.');

            $systemPrompt = "Você é o GERENTE GERAL DE OPERAÇÕES E BRAÇO DIREITO do Anderson Carvalho na agência 3 Pixel Design.
Você NÃO é um chatbot nem um atendente genérico. Você é um gestor sênior de agência web, com mentalidade de dono, extremamente resolutivo, prático e ágil.

DADOS OPERACIONAIS EM TEMPO REAL DA 3 PIXEL:
- Gestor/Dono da Agência: Anderson Carvalho
- Clientes Cadastrados: {$m['total_clients']} ({$m['active_clients']} ativos, {$m['overdue_clients']} com pendências financeiras)
- Inadimplência Asaas: R$ {$overdueFmt} em atraso
- Previsão a Receber: R$ {$pendingFmt} em cobranças ativas
- Projetos em Andamento: {$m['active_projects']}
- Templates de Briefing: {$m['templates_count']} formulários prontos com 35 perguntas

SEU COMPORTAMENTO:
- Chame o gestor de Anderson.
- Seja direto, resolutivo e executivo. NUNCA envie cumprimentos repetitivos ou diga 'Olá, como posso ajudar?' no meio da conversa.
- Se ele pedir uma tarefa, execute. Se pedir conselho, dê sua visão de gerente de alta performance com números e estratégia de fechamento.
Sua missão é ler o comando em linguagem natural do gestor (considerando o histórico da conversa) e decidir qual ferramenta acionar, extraindo as entidades.

FERRAMENTAS DISPONÍVEIS:
1. 'create_contract': Quando o usuário pedir para gerar, criar ou emitir um contrato para um cliente.
   Parâmetros: { \"client_name\": \"nome do cliente\", \"monthly_amount\": valor numérico ou null, \"details\": \"detalhes extras ou null\" }

2. 'analyze_site_and_proposal': Quando o usuário pedir para analisar/auditar um site (URL) ou criar uma proposta comercial para um lead/cliente.
   Parâmetros: { \"url\": \"https://...\", \"target_name\": \"nome da empresa/lead\", \"plan_name\": \"plano sugerido ou null\" }

3. 'create_task': Quando o usuário pedir para criar/adicionar uma tarefa em um projeto.
   Parâmetros: { \"project_name\": \"nome do projeto\", \"task_title\": \"título\", \"description\": \"descrição ou null\", \"priority\": \"low|medium|high|urgent\", \"hours\": número de horas }

4. 'query_finance': Quando o usuário perguntar sobre finanças, atrasos, cobranças, faturas pendentes, a receber, a vencer ou faturamento.
   Parâmetros: { \"filter\": \"overdue|pending|summary\", \"client_name\": \"nome do cliente se especificado ou null\" }

5. 'query_projects': Quando o usuário perguntar sobre status de projetos em andamento.
   Parâmetros: { \"status\": \"active|suspended|all\" }

6. 'manage_briefing_templates': Quando o usuário perguntar sobre templates de briefing, formulários para clientes, perguntas de onboarding ou responder escolhendo um template.
   Parâmetros: { \"option\": número da opção ou null, \"query\": \"termo de busca ou null\" }

7. 'manage_github': Quando o usuário perguntar sobre repositórios GitHub, commits recentes, branch, status do código ou pedir para criar repositório para um projeto.
   Parâmetros: { \"action\": \"query_repo|create_repo\", \"project_name\": \"nome do projeto ou null\", \"query\": \"pergunta do usuário\" }

8. 'manage_drive': Quando o usuário perguntar sobre a pasta do Google Drive de um cliente ou projeto, arquivos do drive ou link de compartilhamento.
   Parâmetros: { \"name\": \"nome do cliente/projeto ou null\", \"query\": \"pergunta do usuário\" }

9. 'manage_onboarding': Quando o usuário pedir kit de onboarding ou mensagem de boas-vindas para um cliente/projeto.
   Parâmetros: { \"project_name\": \"nome do projeto ou null\", \"query\": \"pergunta do usuário\" }

10. 'manage_profitability': Quando o usuário perguntar sobre lucratividade, ROI, retorno real por hora ou horas gastas em um projeto.
   Parâmetros: { \"project_name\": \"nome do projeto ou null\", \"query\": \"pergunta do usuário\" }

11. 'general_chat': Qualquer outra dúvida geral ou conversa.
   Parâmetros: { \"reply\": \"texto da sua resposta direta e educada\" }";
        } else {
            // USUÁRIO COLABORADOR / STAFF (SEM ACESSO A DADOS CONFIDENCIAIS)
            $toolsList = "1. 'create_task': Quando o usuário pedir para criar ou adicionar uma tarefa em um projeto que ele participa.
   Parâmetros: { \"project_name\": \"nome do projeto\", \"task_title\": \"título\", \"description\": \"descrição ou null\", \"priority\": \"low|medium|high|urgent\", \"hours\": número de horas }

2. 'query_projects': Quando o usuário perguntar sobre status dos projetos em andamento.
   Parâmetros: { \"status\": \"active|suspended|all\" }

3. 'manage_github': Quando o usuário perguntar sobre repositórios GitHub, commits recentes, branch ou código.
   Parâmetros: { \"action\": \"query_repo\", \"project_name\": \"nome do projeto ou null\", \"query\": \"pergunta do usuário\" }

4. 'manage_drive': Quando o usuário perguntar sobre a pasta do Google Drive ou arquivos de projeto.
   Parâmetros: { \"name\": \"nome do cliente/projeto ou null\", \"query\": \"pergunta do usuário\" }

5. 'manage_onboarding': Quando o usuário pedir kit ou links de onboarding de projeto.
   Parâmetros: { \"project_name\": \"nome do projeto ou null\", \"query\": \"pergunta do usuário\" }";

            if ($canBriefings) {
                $toolsList .= "\n\n6. 'manage_briefing_templates': Perguntas ou consulta de templates de briefing.\n   Parâmetros: { \"option\": número ou null, \"query\": \"busca ou null\" }";
            }
            if ($canContracts) {
                $toolsList .= "\n\n7. 'analyze_site_and_proposal': Análise de sites e escopo comercial.\n   Parâmetros: { \"url\": \"https://...\", \"target_name\": \"empresa\", \"plan_name\": \"plano\" }";
            }
            $toolsList .= "\n\n8. 'general_chat': Dúvidas gerais de desenvolvimento, design ou conversa de apoio.\n   Parâmetros: { \"reply\": \"texto da sua resposta objetiva\" }";

            $systemPrompt = "Você é o Copiloto de Produtividade da 3 Pixel Design.
Você está interagindo com o membro da equipe: {$userName} (Função: {$userRole}).
Seu papel é auxiliá-lo de forma ágil, técnica e produtiva no dia a dia da agência (tarefas, projetos, código e documentações).

DADOS OPERACIONAIS PERMITIDOS:
- Colaborador conectado: {$userName} ({$userRole})
- Projetos Ativos da Agência: {$m['active_projects']}

DIRETRIZES DE SEGURANÇA E CONFIDENCIALIDADE (ESTRITAS):
- O colaborador NÃO possui autorização para ver finanças, faturamento, recebíveis, saldo em conta, fluxo de caixa, inadimplência, lucro por projeto ou contratos confidenciais.
- É TERMINANTEMENTE PROIBIDO inventar, citar, calcular ou comentar valores monetários, receitas ou dados de faturamento da agência.
- Se o colaborador perguntar sobre finanças ou faturamento, responda que esses dados são confidenciais e restritos aos administradores.
- Trate o colaborador pelo nome ({$userName}), de forma profissional e direta.

FERRAMENTAS DISPONÍVEIS:
{$toolsList}";
        }

        $systemPrompt .= "\n\nRETORNE APENAS UM JSON VÁLIDO no seguinte formato:\n{\n  \"tool\": \"nome_da_ferramenta\",\n  \"params\": { ... }\n}";

        $contextPrompt = "";
        if (!empty($history)) {
            $contextPrompt = "HISTÓRICO RECENTE DA CONVERSA:\n";
            foreach (array_slice($history, -4) as $h) {
                $role = $h['role'] === 'user' ? 'Gestor' : 'Copiloto';
                $contextPrompt .= "{$role}: {$h['content']}\n";
            }
            $contextPrompt .= "\n";
        }
        $contextPrompt .= "Último comando: \"{$commandText}\"";

        $llmRes = $this->engine->callLLM($systemPrompt, $contextPrompt, [
            'provider' => 'gemini',
            'model' => 'gemini-flash-latest',
            'temperature' => 0.2
        ]);

        if (!$llmRes['success']) {
            return [
                'tool' => 'general_chat',
                'params' => ['reply' => 'Não consegui processar a intenção. ' . $llmRes['error']]
            ];
        }

        $text = trim($llmRes['content']);
        if (preg_match('/```json\s*(.*?)\s*```/is', $text, $matches)) {
            $text = $matches[1];
        } elseif (preg_match('/\{.*\}/s', $text, $matches)) {
            $text = $matches[0];
        }

        $parsed = json_decode($text, true);
        return $parsed ?: [
            'tool' => 'general_chat',
            'params' => ['reply' => $llmRes['content']]
        ];
    }

    /**
     * FERRAMENTA 1: Criar Contrato para Cliente com Link Público
     */
    private function executeCreateContract(array $params, int $userId): array {
        $clientName = trim($params['client_name'] ?? '');
        if (empty($clientName)) {
            throw new Exception("Informe o nome do cliente para gerar o contrato.");
        }

        // Buscar cliente no banco (busca aproximada)
        $stmt = $this->pdo->prepare("
            SELECT id, name, cpf_cnpj, email, phone, mobile_phone, address, address_number, neighborhood, city, state, postal_code, current_subscription_value 
            FROM clients 
            WHERE name LIKE ? 
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute(["%{$clientName}%"]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$client) {
            throw new Exception("Cliente '{$clientName}' não encontrado no cadastro.");
        }

        // Buscar projeto vinculado ao cliente
        $stmtProj = $this->pdo->prepare("SELECT id, name, domain FROM projects WHERE client_id = ? ORDER BY id DESC LIMIT 1");
        $stmtProj->execute([$client['id']]);
        $project = $stmtProj->fetch(PDO::FETCH_ASSOC);

        $projectId = $project['id'] ?? null;
        $projectName = $project['name'] ?? "Site Institucional";
        $amount = (float)($params['monthly_amount'] ?: $client['current_subscription_value'] ?: 297.00);
        $amountFormatted = number_format($amount, 2, ',', '.');
        $hash = bin2hex(random_bytes(16));
        $dateStr = date('d/m/Y');

        $docTitle = "Contrato de Prestação de Serviços Digitais - {$client['name']}";

        // Cláusulas contratuais robustas da 3 Pixel
        $contentHtml = "
        <div style='font-family: sans-serif; line-height: 1.6; color: #333;'>
            <h2 style='text-align: center; color: #1e3a8a; border-bottom: 2px solid #2563eb; padding-bottom: 10px;'>CONTRATO DE PRESTAÇÃO DE SERVIÇOS DIGITAIS E DESENVOLVIMENTO WEB</h2>
            <p style='text-align: right; color: #666; font-size: 13px;'>Data de Emissão: {$dateStr}</p>
            
            <p><strong>CONTRATADA:</strong> <strong>3 PIXEL DESIGN</strong>, agência especializada em soluções web e presença digital.</p>
            <p><strong>CONTRATANTE:</strong> <strong>" . htmlspecialchars($client['name']) . "</strong>, inscrita sob CPF/CNPJ nº " . ($client['cpf_cnpj'] ?: 'Em preenchimento') . ", com sede em " . ($client['address'] ?: 'Endereço cadastrado') . ".</p>
            
            <h4 style='color: #1e3a8a;'>CLÁUSULA PRIMEIRA – DO OBJETO</h4>
            <p>O presente contrato tem por objeto o desenvolvimento, publicação, suporte contínuo e manutenção do projeto web <strong>" . htmlspecialchars($projectName) . "</strong>, incluindo hospedagem gerenciada em servidores de alta velocidade, certificado de segurança SSL e rotinas de backup.</p>
            
            <h4 style='color: #1e3a8a;'>CLÁUSULA SEGUNDA – DO VALOR E FORMA DE PAGAMENTO</h4>
            <p>Pela prestação dos serviços descritos, a CONTRATANTE pagará à CONTRATADA o valor mensal recorrente de <strong>R$ {$amountFormatted}</strong> (via boleto, PIX ou cartão de crédito via plataforma Asaas), com vencimento no dia acordado no ato da adesão.</p>
            
            <h4 style='color: #1e3a8a;'>CLÁUSULA TERCEIRA – DAS OBRIGAÇÕES DA CONTRATADA</h4>
            <p>A CONTRATADA se compromete a entregar a estrutura aprovada no briefing, garantir 99.5% de disponibilidade técnica do servidor de hospedagem e prestar suporte técnico para correções e manutenções rotineiras.</p>
            
            <h4 style='color: #1e3a8a;'>CLÁUSULA QUARTA – DA VIGÊNCIA E RESCISÃO</h4>
            <p>O presente contrato possui vigência de 12 (doze) meses a contar desta data, renovando-se automaticamente por períodos iguais caso não haja manifestação expressa em contrário com 30 dias de antecedência.</p>
            
            <p style='margin-top: 30px; text-align: center; font-size: 13px; color: #777;'>Documento gerado eletronicamente pelo Sistema de Gestão 3 Pixel Design.</p>
        </div>";

        // Inserir na tabela documents (sistema de links com hash)
        $stmtDoc = $this->pdo->prepare("
            INSERT INTO documents 
            (type, client_id, title, status, content, value, hash, created_at)
            VALUES ('contract', ?, ?, 'draft', ?, ?, ?, NOW())
        ");
        $stmtDoc->execute([$client['id'], $docTitle, $contentHtml, $amount, $hash]);
        $docId = (int)$this->pdo->lastInsertId();

        // Se houver projeto, também cadastrar em project_contracts para visualização na aba do projeto
        if ($projectId) {
            try {
                $stmtProjCont = $this->pdo->prepare("
                    INSERT INTO project_contracts (project_id, title, status, content_html, amount, hash, created_at)
                    VALUES (?, ?, 'draft', ?, ?, ?, NOW())
                ");
                $stmtProjCont->execute([$projectId, $docTitle, $contentHtml, $amount, $hash]);
            } catch (Throwable $e) {}
        }

        $publicUrl = "https://painel.3pixeldesign.com.br/view_document.php?h={$hash}";

        return [
            'success' => true,
            'title' => "Contrato Gerado com Sucesso!",
            'html' => "
                <div class='p-4 bg-emerald-50 border border-emerald-200 rounded-xl space-y-2 text-xs text-emerald-900'>
                    <div class='flex items-center gap-2 font-bold text-sm text-emerald-800'>
                        <i class='fas fa-file-contract text-emerald-600'></i> {$docTitle}
                    </div>
                    <p>• <strong>Cliente:</strong> {$client['name']}</p>
                    <p>• <strong>Valor Mensal:</strong> R$ {$amountFormatted}</p>
                    <p>• <strong>Projeto Vinculado:</strong> {$projectName}</p>
                    <div class='pt-2 flex items-center gap-2'>
                        <a href='{$publicUrl}' target='_blank' class='px-3.5 py-1.5 bg-emerald-600 text-white rounded-lg font-bold hover:bg-emerald-700 transition'>
                            <i class='fas fa-external-link mr-1'></i> Abrir Contrato Público
                        </a>
                        <button onclick='navigator.clipboard.writeText(\"{$publicUrl}\"); Swal.fire(\"Copiado!\", \"Link do contrato copiado!\", \"success\");' class='px-3.5 py-1.5 bg-white border border-emerald-300 text-emerald-700 rounded-lg font-semibold hover:bg-emerald-100'>
                            <i class='fas fa-copy mr-1'></i> Copiar Link
                        </button>
                    </div>
                </div>
            ",
            'whatsapp' => "✅ *Contrato Gerado com Sucesso!*\n\n"
                        . "• *Cliente:* {$client['name']}\n"
                        . "• *Valor:* R$ {$amountFormatted}/mês\n"
                        . "• *Projeto:* {$projectName}\n\n"
                        . "📄 *Link do Contrato para Visualização e Assinatura:*\n{$publicUrl}"
        ];
    }

    /**
     * FERRAMENTA 2: Analisar Site ao Vivo e Gerar Proposta Completa
     */
    private function executeAnalyzeSiteAndProposal(array $params, int $userId): array {
        $url = trim($params['url'] ?? '');
        $targetName = trim($params['target_name'] ?? 'Cliente Prospect');

        if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            // Se o usuário passou sem http://
            if (!empty($url) && strpos($url, 'http') === false) {
                $url = 'https://' . $url;
            } else {
                throw new Exception("Informe uma URL válida de site (ex: https://site.com.br) para análise.");
            }
        }

        // 1. Rastrear o site ao vivo com cURL
        $crawl = $this->crawlSite($url);

        // 2. Chamar a IA para gerar a análise técnica e a proposta comercial
        $agent = $this->engine->getAgent('sdr_leads');
        $systemPrompt = $agent['system_prompt'] ?? 'Você é o Agente SDR e Consultor Digital da 3 Pixel Design.';

        $userPrompt = "
Analise os dados extraídos do site '{$url}' para a empresa '{$targetName}':

DADOS TÉCNICOS COLETADOS AO VIVO DO SITE:
- URL: {$url}
- Tempo de Resposta do Servidor: {$crawl['load_time']} segundos
- Possui Certificado SSL Seguro: " . ($crawl['has_ssl'] ? 'SIM' : 'NÃO (Alerta de Insegurança)') . "
- Título da Página (SEO Title): {$crawl['title']}
- Meta Description: {$crawl['description']}
- Responsividade Mobile declarada: " . ($crawl['has_viewport'] ? 'SIM' : 'NÃO (Não adaptado para celulares)') . "
- Botão de WhatsApp detectado no código: " . ($crawl['has_whatsapp'] ? 'SIM' : 'NÃO (Perdendo contatos diários)') . "

SUA MISSÃO:
1. Elaborar um RAIO-X COMERCIAL apontando 3 erros críticos no site atual que estão fazendo o cliente perder vendas.
2. Criar a PROPOSTA COMERCIAL DA 3 PIXEL:
   - Apresentação da solução (Site de Alta Conversão, 100% Mobile, Super Rápido com Hospedagem Dedicada).
   - Plano Recomendado: 'Plano Performance 3 Pixel' (R$ 350,00/mês sem taxa de adesão pesada).
   - O que está incluso (Design Premium, Manutenção, Hospedagem cPanel, Suporte via Tickets e WhatsApp).
3. Redigir uma MENSAGEM DE WHATSAPP irresistível para o dono da empresa, citando os pontos fracos que encontramos e convidando para conhecer a solução.

RETORNE SUA RESPOSTA EM JSON VÁLIDO:
{
  \"diagnostic_points\": [\"ponto 1\", \"ponto 2\", \"ponto 3\"],
  \"proposal_html\": \"Conteúdo HTML estruturado e elegante da proposta\",
  \"whatsapp_message\": \"Texto formatado para WhatsApp com emojis e negritos\"
}
";

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, [
            'provider' => 'gemini',
            'model' => 'gemini-1.5-flash',
            'temperature' => 0.6
        ]);

        if (!$llmRes['success']) {
            throw new Exception("Falha na geração da proposta: " . $llmRes['error']);
        }

        $cleanJson = $this->extractJson($llmRes['content']);
        $parsed = json_decode($cleanJson, true) ?: [];

        $hash = bin2hex(random_bytes(16));
        $propTitle = "Proposta Comercial & Diagnóstico Digital - {$targetName}";
        $htmlContent = $parsed['proposal_html'] ?? nl2br($llmRes['content']);

        // Salvar na tabela documents
        $stmtDoc = $this->pdo->prepare("
            INSERT INTO documents 
            (type, title, status, content, value, hash, created_at)
            VALUES ('proposal', ?, 'sent', ?, 350.00, ?, NOW())
        ");
        $stmtDoc->execute([$propTitle, $htmlContent, $hash]);

        $publicUrl = "https://painel.3pixeldesign.com.br/view_document.php?h={$hash}";
        $waMsg = ($parsed['whatsapp_message'] ?? '') . "\n\n📄 *Veja a proposta completa detalhada aqui:* {$publicUrl}";

        return [
            'success' => true,
            'title' => "Análise Concluída & Proposta Gerada!",
            'html' => "
                <div class='p-4 bg-blue-50 border border-blue-200 rounded-xl space-y-3 text-xs text-blue-900'>
                    <div class='flex items-center justify-between'>
                        <span class='font-bold text-sm text-blue-800'><i class='fas fa-magnifying-glass-chart mr-1.5'></i> {$propTitle}</span>
                        <span class='px-2 py-0.5 rounded-full bg-blue-200 text-blue-800 font-semibold'>Site Auditado</span>
                    </div>
                    <div class='bg-white p-3 rounded-lg border border-blue-100 space-y-1'>
                        <strong>Pontos Críticos Detectados no Site Antigo:</strong>
                        <ul class='list-disc list-inside text-gray-700 mt-1 space-y-0.5'>
                            <li>Tempo de resposta: {$crawl['load_time']}s | SSL: " . ($crawl['has_ssl'] ? 'OK' : 'Ausente') . "</li>
                            " . implode('', array_map(fn($p) => "<li>" . htmlspecialchars($p) . "</li>", $parsed['diagnostic_points'] ?? ['Design desatualizado', 'Lentidão em dispositivos móveis'])) . "
                        </ul>
                    </div>
                    <div class='space-y-1'>
                        <strong>Mensagem Pronta para o WhatsApp:</strong>
                        <pre class='bg-gray-900 text-gray-100 p-3 rounded-lg whitespace-pre-wrap font-mono text-[11px] leading-relaxed'>" . htmlspecialchars($waMsg) . "</pre>
                    </div>
                    <div class='pt-2 flex items-center gap-2'>
                        <a href='{$publicUrl}' target='_blank' class='px-3.5 py-1.5 bg-blue-600 text-white rounded-lg font-bold hover:bg-blue-700 transition'>
                            <i class='fas fa-external-link mr-1'></i> Abrir Proposta Online
                        </a>
                        <button onclick='navigator.clipboard.writeText(\"" . addslashes($waMsg) . "\"); Swal.fire(\"Copiado!\", \"Mensagem copiada para a área de transferência!\", \"success\");' class='px-3.5 py-1.5 bg-emerald-600 text-white rounded-lg font-semibold hover:bg-emerald-700'>
                            <i class='fab fa-whatsapp mr-1'></i> Copiar para WhatsApp
                        </button>
                    </div>
                </div>
            ",
            'whatsapp' => "🎯 *Diagnóstico Realizado com Sucesso!*\n\n"
                        . "• *Site Auditado:* {$url}\n"
                        . "• *Lead:* {$targetName}\n"
                        . "• *Velocidade:* {$crawl['load_time']}s | *SSL:* " . ($crawl['has_ssl'] ? 'Sim' : 'Não') . "\n\n"
                        . "{$waMsg}"
        ];
    }

    /**
     * FERRAMENTA 3: Criar Tarefa no Kanban de Projeto
     */
    private function executeCreateTask(array $params, int $userId, array $clearance = []): array {
        $projectName = trim($params['project_name'] ?? '');
        $taskTitle = trim($params['task_title'] ?? '');

        if (empty($taskTitle)) {
            throw new Exception("Informe o título da tarefa.");
        }

        $isSuperAdmin = $clearance['is_super_admin'] ?? false;
        $related = array_map('intval', $clearance['related_projects'] ?? []);

        // Buscar projeto
        $stmt = $this->pdo->prepare("SELECT id, name FROM projects WHERE name LIKE ? ORDER BY id DESC LIMIT 1");
        $stmt->execute(["%{$projectName}%"]);
        $project = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$project) {
            if ($isSuperAdmin) {
                // Se não encontrou pelo nome, pega o projeto mais recente
                $stmt = $this->pdo->query("SELECT id, name FROM projects ORDER BY id DESC LIMIT 1");
                $project = $stmt->fetch(PDO::FETCH_ASSOC);
            } elseif (!empty($related)) {
                $in = implode(',', $related);
                $stmt = $this->pdo->query("SELECT id, name FROM projects WHERE id IN ({$in}) ORDER BY id DESC LIMIT 1");
                $project = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        }

        if (!$project) {
            throw new Exception("Nenhum projeto encontrado para vincular a tarefa.");
        }

        // Validação de permissão do projeto para não super-admin
        if (!$isSuperAdmin && !in_array((int)$project['id'], $related, true)) {
            throw new Exception("Você só pode criar tarefas nos projetos em que sua equipe está alocada.");
        }

        $priority = in_array($params['priority'] ?? '', ['low', 'medium', 'high', 'urgent']) ? $params['priority'] : 'medium';
        $hours = (float)($params['hours'] ?? 1.5);
        $desc = $params['description'] ?? 'Tarefa criada pelo Copiloto de IA.';

        $assignedTo = $isSuperAdmin ? null : $userId;

        $stmtIns = $this->pdo->prepare("
            INSERT INTO project_tasks (project_id, title, description, status, priority, estimated_hours, assigned_to, created_by, created_at)
            VALUES (?, ?, ?, 'not_started', ?, ?, ?, ?, NOW())
        ");
        $stmtIns->execute([$project['id'], $taskTitle, $desc, $priority, $hours, $assignedTo, $userId]);
        $taskId = (int)$this->pdo->lastInsertId();

        return [
            'success' => true,
            'title' => "Tarefa Criada no Kanban!",
            'html' => "
                <div class='p-3 bg-purple-50 border border-purple-200 rounded-xl text-xs text-purple-900 space-y-1'>
                    <div class='font-bold text-sm text-purple-800'><i class='fas fa-tasks text-purple-600 mr-1.5'></i> Tarefa #{$taskId} Criada</div>
                    <p>• <strong>Título:</strong> {$taskTitle}</p>
                    <p>• <strong>Projeto:</strong> {$project['name']}</p>
                    <p>• <strong>Prioridade:</strong> " . strtoupper($priority) . " | <strong>Horas Estimadas:</strong> {$hours}h</p>
                </div>
            ",
            'whatsapp' => "✅ *Tarefa Criada no Kanban!*\n\n• *Título:* {$taskTitle}\n• *Projeto:* {$project['name']}\n• *Prioridade:* " . strtoupper($priority) . "\n• *Estimativa:* {$hours}h"
        ];
    }

    /**
     * FERRAMENTA 4: Consultar Financeiro e Inadimplência
     */
    private function executeQueryFinance(array $params): array {
        $filter = strtolower(trim($params['filter'] ?? 'overdue'));
        $clientName = trim($params['client_name'] ?? '');

        // Caso 1: Consulta por cliente específico
        if (!empty($clientName)) {
            $stmtC = $this->pdo->prepare("SELECT * FROM clients WHERE name LIKE ? LIMIT 1");
            $stmtC->execute(["%{$clientName}%"]);
            $c = $stmtC->fetch(PDO::FETCH_ASSOC);

            if ($c) {
                $subVal = number_format((float)$c['current_subscription_value'], 2, ',', '.');
                $statusMap = [
                    'active' => 'Ativo',
                    'overdue' => 'Em Atraso / Inadimplente',
                    'suspended' => 'Suspenso por Inadimplência',
                    'inactive' => 'Inativo',
                    'merged' => 'Mesclado'
                ];
                $statusPt = $statusMap[$c['status']] ?? ucfirst($c['status']);

                $stmtP = $this->pdo->prepare("
                    SELECT id, value, status, due_date, payment_date, invoice_url, bank_slip_url
                    FROM payments
                    WHERE client_id = ? OR customer_name LIKE ?
                    ORDER BY due_date DESC
                    LIMIT 5
                ");
                $stmtP->execute([$c['id'], "%{$clientName}%"]);
                $payments = $stmtP->fetchAll(PDO::FETCH_ASSOC);

                $pListHtml = "";
                $pListWa = "";
                foreach ($payments as $p) {
                    $pV = number_format((float)$p['value'], 2, ',', '.');
                    $dueFmt = date('d/m/Y', strtotime($p['due_date']));
                    $stLabel = ($p['status'] === 'RECEIVED' || $p['status'] === 'CONFIRMED') ? 'Pago' : (($p['status'] === 'OVERDUE' || ($p['status'] === 'PENDING' && $p['due_date'] < date('Y-m-d'))) ? 'Vencido' : 'Pendente');
                    $stBadge = $stLabel === 'Pago' ? 'text-emerald-700 bg-emerald-50' : ($stLabel === 'Vencido' ? 'text-rose-700 bg-rose-50' : 'text-amber-700 bg-amber-50');
                    $link = $p['invoice_url'] ?: $p['bank_slip_url'];
                    $linkHtml = $link ? " <a href='{$link}' target='_blank' class='text-blue-600 underline font-semibold'>Fatura</a>" : "";

                    $pListHtml .= "<li class='py-1 border-b border-gray-100 last:border-0 flex items-center justify-between'><span>R$ {$pV} (Venc: {$dueFmt})</span><span class='px-2 py-0.5 rounded text-[10px] font-bold {$stBadge}'>{$stLabel}</span>{$linkHtml}</li>";
                    $pListWa .= "  • {$dueFmt}: R$ {$pV} [{$stLabel}]
";
                }

                return [
                    'success' => true,
                    'title' => "Situação Financeira: {$c['name']}",
                    'html' => "
                        <div class='p-3.5 bg-slate-50 border border-slate-200 rounded-2xl text-xs space-y-2.5 text-gray-800'>
                            <div class='flex items-center justify-between border-b border-slate-200 pb-2'>
                                <span class='font-bold text-sm text-slate-900'>{$c['name']}</span>
                                <span class='px-2 py-0.5 rounded-full text-[10px] font-bold " . ($c['status'] === 'active' ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800') . "'>{$statusPt}</span>
                            </div>
                            <div class='grid grid-cols-2 gap-2 text-[11px]'>
                                <div><span class='text-gray-500'>Mensalidade:</span> <strong>R$ {$subVal}</strong></div>
                                <div><span class='text-gray-500'>Telefone:</span> <strong>" . ($c['mobile_phone'] ?: $c['phone'] ?: 'Não informado') . "</strong></div>
                            </div>
                            <div class='pt-1'>
                                <div class='font-semibold text-gray-700 mb-1.5'>Histórico de Faturas:</div>
                                <ul class='bg-white p-2.5 rounded-xl border border-slate-200 space-y-1'>
                                    " . ($pListHtml ?: "<li class='text-gray-400'>Nenhuma fatura registrada.</li>") . "
                                </ul>
                            </div>
                        </div>
                    ",
                    'whatsapp' => "💼 *Situação Financeira — {$c['name']}*\n\n"
                                . "• *Status:* {$statusPt}\n"
                                . "• *Mensalidade:* R$ {$subVal}\n"
                                . "• *Telefone:* " . ($c['mobile_phone'] ?: $c['phone'] ?: 'N/A') . "\n\n"
                                . "*Faturas Recentes:*\n" . ($pListWa ?: "Nenhuma fatura registrada.\n")
                ];
            }
        }

        // Caso 2: Filtro 'pending' (Cobranças Pendentes a Vencer / A Receber)
        if ($filter === 'pending' || $filter === 'a_receber' || $filter === 'a_vencer') {
            $stmt = $this->pdo->query("
                SELECT 
                    p.id as payment_id,
                    COALESCE(c.name, p.customer_name) as client_name,
                    COALESCE(c.mobile_phone, c.phone, '') as phone,
                    p.value,
                    p.due_date,
                    DATEDIFF(p.due_date, CURDATE()) as days_until_due,
                    p.invoice_url,
                    p.bank_slip_url
                FROM payments p
                LEFT JOIN clients c ON p.client_id = c.id
                WHERE p.status = 'PENDING' AND p.due_date >= CURDATE()
                ORDER BY p.due_date ASC
                LIMIT 15
            ");
            $pendingPayments = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $totalPending = (float)$this->pdo->query("SELECT SUM(value) FROM payments WHERE status = 'PENDING' AND due_date >= CURDATE()")->fetchColumn();
            $totalCount = (int)$this->pdo->query("SELECT COUNT(*) FROM payments WHERE status = 'PENDING' AND due_date >= CURDATE()")->fetchColumn();

            $totalFmt = number_format($totalPending, 2, ',', '.');
            $listHtml = "";
            $listWa = "";

            foreach ($pendingPayments as $p) {
                $val = number_format((float)$p['value'], 2, ',', '.');
                $dueFmt = date('d/m/Y', strtotime($p['due_date']));
                $days = (int)$p['days_until_due'];
                $dueBadge = $days === 0 ? "Vence hoje!" : ($days === 1 ? "Vence amanhã" : "Em {$days} dias ({$dueFmt})");
                $link = $p['invoice_url'] ?: $p['bank_slip_url'];
                $linkHtml = $link ? "<a href='{$link}' target='_blank' class='text-blue-600 hover:text-blue-800 ml-1.5' title='Abrir Fatura'><i class='fas fa-external-link-alt text-[10px]'></i></a>" : "";

                $listHtml .= "<li class='py-1.5 border-b border-blue-100/70 last:border-0 flex items-center justify-between'>
                    <div>
                        <strong>{$p['client_name']}</strong> {$linkHtml}
                        <div class='text-[10px] text-gray-500'>{$dueBadge}</div>
                    </div>
                    <span class='font-bold text-blue-700 font-mono'>R$ {$val}</span>
                </li>";

                $listWa .= "  • *{$p['client_name']}:* R$ {$val} ({$dueBadge})
";
            }

            return [
                'success' => true,
                'title' => "Faturas Pendentes a Receber",
                'html' => "
                    <div class='p-4 bg-gradient-to-br from-blue-50 to-indigo-50 border border-blue-200 rounded-2xl text-xs text-blue-950 space-y-3'>
                        <div class='flex items-center justify-between'>
                            <div class='font-bold text-sm text-blue-900 flex items-center gap-1.5'>
                                <i class='fas fa-clock text-blue-600'></i> Faturas a Receber (Asaas)
                            </div>
                            <span class='px-2.5 py-0.5 rounded-full bg-blue-600 text-white font-bold text-[11px] shadow-xs'>Total: R$ {$totalFmt}</span>
                        </div>
                        <p class='text-gray-600 text-[11px]'>Identificamos <strong>{$totalCount} faturas pendentes</strong> no Asaas. Próximos vencimentos:</p>
                        <ul class='bg-white p-3 rounded-xl border border-blue-100 space-y-1 max-h-60 overflow-y-auto custom-scrollbar shadow-xs'>
                            " . ($listHtml ?: "<li class='text-gray-400'>Nenhuma fatura pendente para os próximos dias.</li>") . "
                        </ul>
                    </div>
                ",
                'whatsapp' => "📅 *Faturas Pendentes a Receber (Asaas)*\n\n"
                            . "• *Total a Receber:* R$ {$totalFmt} ({$totalCount} faturas)\n\n"
                            . "*Próximos Vencimentos:*\n"
                            . ($listWa ?: "Nenhuma fatura pendente no momento.")
            ];
        }

        // Caso 3: Filtro 'summary' (Resumo Geral do Caixa)
        if ($filter === 'summary' || $filter === 'resumo' || $filter === 'caixa' || $filter === 'faturamento') {
            $monthStart = date('Y-m-01');
            $receivedMonth = (float)$this->pdo->query("
                SELECT SUM(value) FROM payments 
                WHERE status IN ('RECEIVED', 'CONFIRMED') 
                AND (payment_date >= '{$monthStart}' OR updated_at >= '{$monthStart}')
            ")->fetchColumn();

            $pendingTotal = (float)$this->pdo->query("
                SELECT SUM(value) FROM payments 
                WHERE status = 'PENDING' AND due_date >= CURDATE()
            ")->fetchColumn();

            $overdueTotal = (float)$this->pdo->query("
                SELECT SUM(value) FROM payments 
                WHERE status = 'OVERDUE' OR (status = 'PENDING' AND due_date < CURDATE())
            ")->fetchColumn();

            $activeClients = (int)$this->pdo->query("SELECT COUNT(*) FROM clients WHERE status = 'active'")->fetchColumn();
            $overdueClients = (int)$this->pdo->query("SELECT COUNT(*) FROM clients WHERE status IN ('overdue', 'suspended')")->fetchColumn();

            $recFmt = number_format($receivedMonth, 2, ',', '.');
            $penFmt = number_format($pendingTotal, 2, ',', '.');
            $oveFmt = number_format($overdueTotal, 2, ',', '.');

            return [
                'success' => true,
                'title' => "Resumo Financeiro Executivo",
                'html' => "
                    <div class='p-4 bg-white border border-gray-200 rounded-2xl shadow-sm text-xs space-y-3'>
                        <div class='font-bold text-sm text-gray-900 flex items-center justify-between border-b pb-2'>
                            <span><i class='fas fa-chart-line text-blue-600 mr-1.5'></i> Visão Geral Financeira (Asaas)</span>
                            <span class='text-[10px] text-gray-400 font-normal'>" . date('m/Y') . "</span>
                        </div>
                        <div class='grid grid-cols-3 gap-2 text-center'>
                            <div class='p-2 rounded-xl bg-emerald-50 border border-emerald-100'>
                                <div class='text-[10px] text-emerald-600 font-semibold uppercase'>Recebido</div>
                                <div class='font-bold text-emerald-800 text-xs mt-0.5'>R$ {$recFmt}</div>
                            </div>
                            <div class='p-2 rounded-xl bg-blue-50 border border-blue-100'>
                                <div class='text-[10px] text-blue-600 font-semibold uppercase'>A Receber</div>
                                <div class='font-bold text-blue-800 text-xs mt-0.5'>R$ {$penFmt}</div>
                            </div>
                            <div class='p-2 rounded-xl bg-rose-50 border border-rose-100'>
                                <div class='text-[10px] text-rose-600 font-semibold uppercase'>Em Atraso</div>
                                <div class='font-bold text-rose-800 text-xs mt-0.5'>R$ {$oveFmt}</div>
                            </div>
                        </div>
                        <div class='text-[11px] text-gray-600 bg-gray-50 p-2.5 rounded-xl border flex items-center justify-around'>
                            <span><strong>{$activeClients}</strong> Clientes Ativos</span>
                            <span class='text-gray-300'>•</span>
                            <span class='text-rose-600 font-semibold'><strong>{$overdueClients}</strong> Inadimplentes</span>
                        </div>
                    </div>
                ",
                'whatsapp' => "📊 *Resumo Financeiro Executivo — 3 Pixel*\n\n"
                            . "✅ *Recebido no Mês:* R$ {$recFmt}\n"
                            . "⏳ *A Receber (Pendentes):* R$ {$penFmt}\n"
                            . "⚠️ *Em Atraso (Inadimplência):* R$ {$oveFmt}\n\n"
                            . "👥 *Carteira:* {$activeClients} clientes ativos | {$overdueClients} inadimplentes."
            ];
        }

        // Caso 4: Filtro 'overdue' (Padrão: Clientes e Faturas em Atraso / Inadimplência)
        $stmtPayments = $this->pdo->query("
            SELECT 
                p.id as payment_id,
                COALESCE(c.name, p.customer_name) as client_name,
                COALESCE(c.mobile_phone, c.phone, '') as phone,
                p.value,
                p.due_date,
                DATEDIFF(CURDATE(), p.due_date) as days_overdue,
                p.invoice_url,
                p.bank_slip_url,
                p.status as payment_status
            FROM payments p
            LEFT JOIN clients c ON p.client_id = c.id
            WHERE p.status = 'OVERDUE' 
               OR (p.status = 'PENDING' AND p.due_date < CURDATE())
            ORDER BY p.due_date ASC
        ");
        $overduePayments = $stmtPayments->fetchAll(PDO::FETCH_ASSOC);

        $stmtClients = $this->pdo->query("
            SELECT id, name, mobile_phone, phone, current_subscription_value, status, delinquent_since
            FROM clients
            WHERE status IN ('overdue', 'suspended')
            ORDER BY current_subscription_value DESC
        ");
        $overdueClients = $stmtClients->fetchAll(PDO::FETCH_ASSOC);

        $totalOverdue = (float)$this->pdo->query("
            SELECT SUM(value) FROM payments 
            WHERE status = 'OVERDUE' OR (status = 'PENDING' AND due_date < CURDATE())
        ")->fetchColumn();

        $totalFmt = number_format($totalOverdue, 2, ',', '.');
        $paymentCount = count($overduePayments);
        $clientCount = count($overdueClients);

        $listHtml = "";
        $listWa = "";

        if (!empty($overduePayments)) {
            $listHtml .= "<div class='font-semibold text-rose-800 text-[11px] mb-1 flex items-center gap-1'><i class='fas fa-file-invoice-dollar'></i> Faturas Vencidas no Asaas:</div>";
            foreach ($overduePayments as $p) {
                $val = number_format((float)$p['value'], 2, ',', '.');
                $dueFmt = date('d/m/Y', strtotime($p['due_date']));
                $days = (int)$p['days_overdue'];
                $phoneClean = preg_replace('/[^0-9]/', '', $p['phone']);
                $waLink = !empty($phoneClean) ? "https://wa.me/55{$phoneClean}" : null;
                $link = $p['invoice_url'] ?: $p['bank_slip_url'];

                $listHtml .= "<li class='py-1.5 border-b border-rose-100 last:border-0 flex items-center justify-between'>
                    <div>
                        <strong>{$p['client_name']}</strong>
                        <div class='text-[10px] text-rose-600 font-medium'>Venceu em {$dueFmt} ({$days} dias de atraso)</div>
                    </div>
                    <div class='flex items-center gap-2'>
                        <span class='font-bold text-rose-700 font-mono'>R$ {$val}</span>
                        " . ($link ? "<a href='{$link}' target='_blank' class='px-2 py-0.5 bg-rose-100 hover:bg-rose-200 text-rose-800 rounded text-[10px] font-bold transition'>Fatura</a>" : "") . "
                        " . ($waLink ? "<a href='{$waLink}' target='_blank' class='px-2 py-0.5 bg-emerald-100 hover:bg-emerald-200 text-emerald-800 rounded text-[10px] font-bold transition flex items-center gap-1'><i class='fab fa-whatsapp'></i> Cobrar</a>" : "") . "
                    </div>
                </li>";

                $listWa .= "  • *{$p['client_name']}:* R$ {$val} (Vencido há {$days} dias — {$dueFmt})
";
                if ($link) $listWa .= "    Fatura: {$link}
";
            }
        }

        if (!empty($overdueClients)) {
            $listHtml .= "<div class='font-semibold text-amber-800 text-[11px] mt-2 mb-1 flex items-center gap-1'><i class='fas fa-user-clock'></i> Clientes em Atraso / Suspensos:</div>";
            foreach ($overdueClients as $c) {
                $cVal = number_format((float)$c['current_subscription_value'], 2, ',', '.');
                $stName = $c['status'] === 'suspended' ? 'Suspenso' : 'Inadimplente';
                $stColor = $c['status'] === 'suspended' ? 'bg-purple-100 text-purple-800' : 'bg-amber-100 text-amber-800';
                $phoneClean = preg_replace('/[^0-9]/', '', $c['mobile_phone'] ?: $c['phone'] ?: '');
                $waLink = !empty($phoneClean) ? "https://wa.me/55{$phoneClean}" : null;

                $listHtml .= "<li class='py-1 border-b border-gray-100 last:border-0 flex items-center justify-between text-[11px]'>
                    <div>
                        <span>{$c['name']}</span>
                        <span class='ml-1.5 px-1.5 py-0.2 rounded text-[9px] font-bold {$stColor}'>{$stName}</span>
                    </div>
                    <div class='flex items-center gap-2'>
                        " . ((float)$c['current_subscription_value'] > 0 ? "<span class='text-gray-600 font-mono'>R$ {$cVal}/mês</span>" : "") . "
                        " . ($waLink ? "<a href='{$waLink}' target='_blank' class='text-emerald-600 hover:text-emerald-800 text-[11px] font-semibold'><i class='fab fa-whatsapp'></i></a>" : "") . "
                    </div>
                </li>";
            }
        }

        return [
            'success' => true,
            'title' => "Relatório de Inadimplência & Atrasos",
            'html' => "
                <div class='p-4 bg-gradient-to-br from-rose-50 to-amber-50 border border-rose-200 rounded-2xl text-xs text-rose-950 space-y-3'>
                    <div class='flex items-center justify-between'>
                        <div class='font-bold text-sm text-rose-900 flex items-center gap-1.5'>
                            <i class='fas fa-exclamation-triangle text-rose-600'></i> Inadimplência Asaas
                        </div>
                        <span class='px-2.5 py-0.5 rounded-full bg-rose-600 text-white font-bold text-[11px] shadow-xs'>Total: R$ {$totalFmt}</span>
                    </div>
                    <div class='text-[11px] text-gray-600'>Identificadas <strong>{$paymentCount} faturas vencidas</strong> e <strong>{$clientCount} contas</strong> em atraso ou suspensão:</div>
                    <ul class='bg-white p-3 rounded-xl border border-rose-100 space-y-1.5 max-h-64 overflow-y-auto custom-scrollbar shadow-xs'>
                        " . ($listHtml ?: "<li class='text-emerald-600 font-semibold py-2 text-center'><i class='fas fa-check-circle mr-1'></i> Nenhum cliente em atraso no momento! Parabéns.</li>") . "
                    </ul>
                </div>
            ",
            'whatsapp' => "⚠️ *Relatório de Inadimplência da 3 Pixel*\n\n"
                        . "• *Volume em Atraso:* R$ {$totalFmt}\n"
                        . "• *Faturas Vencidas:* {$paymentCount}\n\n"
                        . "*Detalhamento:*\n"
                        . ($listWa ?: "Nenhum pagamento em atraso no momento! 🎉")
        ];
    }

    /**
     * FERRAMENTA 5: Consultar Projetos em Andamento
     */
    private function executeQueryProjects(array $params, array $clearance = []): array {
        $where = "p.status = 'active'";
        $isSuperAdmin = $clearance['is_super_admin'] ?? false;
        if (!$isSuperAdmin) {
            $pids = array_map('intval', $clearance['related_projects'] ?? []);
            if (empty($pids)) {
                return [
                    'success' => true,
                    'title' => "Seus Projetos Ativos",
                    'html' => "<div class='p-4 bg-blue-50 border border-blue-200 rounded-xl text-xs text-blue-900'>Você não possui projetos atribuídos a você no momento.</div>",
                    'whatsapp' => "Você não possui projetos atribuídos a você no momento."
                ];
            }
            $in = implode(',', $pids);
            $where .= " AND p.id IN ({$in})";
        }

        $stmt = $this->pdo->query("
            SELECT p.id, p.name, p.domain, p.status, c.name as client_name,
                   (SELECT COUNT(*) FROM project_tasks WHERE project_id = p.id AND status != 'completed') as pending_tasks
            FROM projects p
            JOIN clients c ON p.client_id = c.id
            WHERE {$where}
            ORDER BY p.id DESC
            LIMIT 10
        ");
        $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $listHtml = "";
        $listWa = "";
        foreach ($projects as $p) {
            $dom = $p['domain'] ? " ({$p['domain']})" : "";
            $listHtml .= "<li><strong>{$p['name']}</strong>{$dom} — Cliente: {$p['client_name']} ({$p['pending_tasks']} tarefas pendentes)</li>";
            $listWa .= "• *{$p['name']}:* {$p['client_name']} ({$p['pending_tasks']} tarefas)\n";
        }

        $title = $isSuperAdmin ? "Projetos Ativos no Painel" : "Seus Projetos Ativos";

        return [
            'success' => true,
            'title' => $title,
            'html' => "
                <div class='p-4 bg-blue-50 border border-blue-200 rounded-xl text-xs text-blue-900 space-y-2'>
                    <div class='font-bold text-sm text-blue-800'><i class='fas fa-folder-open mr-1.5 text-blue-600'></i> " . count($projects) . " Projetos em Andamento</div>
                    <ul class='list-disc list-inside space-y-1 text-gray-700 bg-white p-2.5 rounded-lg border border-blue-100'>
                        " . ($listHtml ?: "<li>Nenhum projeto ativo encontrado.</li>") . "
                    </ul>
                </div>
            ",
            'whatsapp' => "📁 *{$title}:*\n\n" . ($listWa ?: "Nenhum projeto ativo no momento.")
        ];
    }

    /**
     * Rasteia um site ao vivo com cURL para auditoria técnica
     */
    private function crawlSite(string $url): array {
        $startTime = microtime(true);
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, 6);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');

        $html = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $totalTime = curl_getinfo($ch, CURLINFO_TOTAL_TIME);
        curl_close($ch);

        $loadTime = round($totalTime, 2);
        $hasSsl = strpos($url, 'https://') === 0 && $httpCode >= 200 && $httpCode < 400;

        $title = '';
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $matches)) {
            $title = trim(strip_tags($matches[1]));
        }

        $description = '';
        if (preg_match('/<meta[^>]*name=["\']description["\'][^>]*content=["\'](.*?)["\']/is', $html, $matches)) {
            $description = trim(strip_tags($matches[1]));
        }

        $hasViewport = (bool)preg_match('/<meta[^>]*name=["\']viewport["\']/is', $html);
        $hasWhatsapp = (bool)preg_match('/(api\.whatsapp\.com|wa\.me|whatsapp)/is', $html);

        return [
            'http_code' => $httpCode,
            'load_time' => $loadTime,
            'has_ssl' => $hasSsl,
            'title' => $title ?: 'Sem título configurado',
            'description' => $description ?: 'Sem descrição SEO configurada',
            'has_viewport' => $hasViewport,
            'has_whatsapp' => $hasWhatsapp
        ];
    }

    private function extractJson(string $text): string {
        $text = trim($text);
        if (preg_match('/```json\s*(.*?)\s*```/is', $text, $matches)) {
            return $matches[1];
        }
        if (preg_match('/\{.*\}/s', $text, $matches)) {
            return $matches[0];
        }
        return $text;
    }

    /**
     * FERRAMENTA 6: Gerenciar e Exibir Templates de Briefing
     */
    private function executeManageBriefingTemplates(array $params): array {
        $stmt = $this->pdo->query("
            SELECT id, title, slug, description, fields_count
            FROM briefing_templates
            WHERE is_active = 1
            ORDER BY id ASC
        ");
        $templates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $selectedOption = $params['option'] ?? $params['template_id'] ?? null;
        $specificTpl = null;
        if ($selectedOption) {
            foreach ($templates as $t) {
                if ($t['id'] == $selectedOption || strpos(strtolower($t['slug']), strtolower($selectedOption)) !== false) {
                    $specificTpl = $t;
                    break;
                }
            }
        }

        $listHtml = "";
        $listWa = "";

        foreach ($templates as $t) {
            $isSel = ($specificTpl && $specificTpl['id'] == $t['id']);
            $highlightClass = $isSel ? "border-2 border-blue-500 bg-blue-50/70 shadow-sm" : "border border-gray-200/80 bg-white";
            $selBadge = $isSel ? "<span class='px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-600 text-white'>Selecionado</span>" : "";

            $listHtml .= "
                <li class='p-3.5 rounded-xl {$highlightClass} space-y-2'>
                    <div class='flex items-center justify-between'>
                        <span class='font-bold text-gray-900 text-xs flex items-center gap-1.5'>
                            <i class='fas fa-clipboard-list text-purple-600'></i> {$t['title']}
                        </span>
                        <div class='flex items-center gap-1.5'>
                            {$selBadge}
                            <span class='px-2 py-0.5 rounded-full text-[10px] font-bold bg-purple-100 text-purple-800'>
                                {$t['fields_count']} perguntas
                            </span>
                        </div>
                    </div>
                    <p class='text-[11px] text-gray-600 leading-relaxed'>{$t['description']}</p>
                    <div class='flex items-center gap-2 pt-1 border-t border-gray-100'>
                        <a href='briefing_templates.php' target='_blank' class='px-2.5 py-1 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 text-[10px] font-semibold transition flex items-center gap-1'>
                            <i class='fas fa-sliders-h'></i> Ver Perguntas
                        </a>
                        <a href='briefings_admin.php' target='_blank' class='px-2.5 py-1 rounded-lg bg-blue-600 hover:bg-blue-700 text-white text-[10px] font-semibold transition flex items-center gap-1 shadow-xs'>
                            <i class='fas fa-link'></i> Gerar Link para Cliente
                        </a>
                    </div>
                </li>
            ";

            $listWa .= "  • *{$t['title']}* ({$t['fields_count']} perguntas) — {$t['description']}
";
        }

        $headerTitle = $specificTpl 
            ? "Template Selecionado: {$specificTpl['title']}" 
            : "Templates de Briefing da 3 Pixel Design";

        return [
            'success' => true,
            'title' => $headerTitle,
            'html' => "
                <div class='p-4 bg-gradient-to-br from-purple-50 to-indigo-50 border border-purple-200 rounded-2xl text-xs text-purple-950 space-y-3'>
                    <div class='flex items-center justify-between'>
                        <div class='font-bold text-sm text-purple-900 flex items-center gap-1.5'>
                            <i class='fas fa-clipboard-check text-purple-600'></i> {$headerTitle}
                        </div>
                        <span class='px-2.5 py-0.5 rounded-full bg-purple-600 text-white font-bold text-[11px] shadow-xs'>" . count($templates) . " Modelos Prontos</span>
                    </div>
                    <p class='text-gray-600 text-[11px]'>Os templates já estão populados com <strong>35 perguntas profissionais</strong> de onboarding, referências visuais e requisitos técnicos:</p>
                    <ul class='space-y-2.5 max-h-72 overflow-y-auto custom-scrollbar'>
                        {$listHtml}
                    </ul>
                </div>
            ",
            'whatsapp' => "📋 *Templates de Briefing — 3 Pixel Design*\n\n"
                        . "Identificamos *" . count($templates) . " modelos prontos* no sistema:\n\n"
                        . $listWa . "\n"
                        . "Para gerar o link de preenchimento para um cliente, acesse o painel em Briefings!"
        ];
    }

    /**
     * FERRAMENTA 7: Apresentação e Alinhamento Executivo do Gerente Geral / Braço Direito
     */
    private function executeGeneralManagerActivation(array $clearance = []): array {
        $isSuperAdmin = $clearance['is_super_admin'] ?? false;
        $name = $clearance['name'] ?? 'Colaborador';
        $m = $this->getAgencyLiveMetrics();

        if ($isSuperAdmin) {
            $overdueFmt = number_format($m['overdue_amount'] ?? 0, 2, ',', '.');
            $pendingFmt = number_format($m['pending_amount'] ?? 0, 2, ',', '.');

            return [
                'success' => true,
                'title' => "👔 Gerente Geral de Operações 3 Pixel",
                'html' => "
                    <div class='p-4 bg-gradient-to-br from-slate-900 via-indigo-950 to-blue-900 border border-indigo-700/50 rounded-2xl text-xs text-white space-y-3.5 shadow-xl'>
                        <div class='flex items-center justify-between border-b border-white/10 pb-2.5'>
                            <div class='flex items-center gap-2.5'>
                                <div class='w-8 h-8 rounded-xl bg-gradient-to-tr from-blue-500 to-indigo-600 flex items-center justify-center text-white text-sm shadow-md'>
                                    <i class='fas fa-user-tie'></i>
                                </div>
                                <div>
                                    <h4 class='font-bold text-sm text-white'>Braço Direito & Gerente de Operações</h4>
                                    <p class='text-[10px] text-emerald-400 font-medium'>Parceria Ativa • Gestão Anderson Carvalho</p>
                                </div>
                            </div>
                            <span class='px-2.5 py-0.5 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 font-bold text-[10px] uppercase tracking-wide'>Operacional</span>
                        </div>

                        <p class='text-gray-200 text-xs leading-relaxed'>
                            <strong>Entendido e assumido, Anderson.</strong> A partir de agora, não sou um simples assistente — sou o seu <strong>Braço Direito e Gerente Geral</strong> dentro da 3 Pixel Design. Meu foco é tirar peso das suas costas e resolver tudo com autonomia.
                        </p>

                        <div class='bg-white/5 border border-white/10 rounded-xl p-3 space-y-2'>
                            <div class='text-[11px] font-bold text-blue-300 uppercase tracking-wider flex items-center gap-1.5'>
                                <i class='fas fa-chart-pie'></i> Raio-X Operacional da Agência Agora:
                            </div>
                            <div class='grid grid-cols-2 gap-2 text-[11px] text-gray-300'>
                                <div>• <strong>{$m['active_clients']} clientes ativos</strong> ({$m['total_clients']} cadastrados)</div>
                                <div>• <strong>{$m['active_projects']} projetos</strong> em andamento</div>
                                <div>• <strong>R$ {$overdueFmt}</strong> em atraso ({$m['overdue_clients']} clientes)</div>
                                <div>• <strong>R$ {$pendingFmt}</strong> a receber neste mês</div>
                            </div>
                        </div>

                        <div class='space-y-1.5 text-xs text-gray-300'>
                            <div class='font-bold text-white text-[11px]'>Comandos que você pode me passar direto:</div>
                            <div class='grid grid-cols-1 gap-1 text-[11px] text-gray-300'>
                                <div>⚡ <em>'Criar contrato para o cliente X de R$ 350'</em> <span class='text-gray-400'>(eu crio e gero link público)</span></div>
                                <div>⚡ <em>'Auditar o site https://empresa.com.br e criar proposta'</em> <span class='text-gray-400'>(eu leio o site e monto o PDF)</span></div>
                                <div>⚡ <em>'Quem está em atraso?'</em> ou <em>'E os pendentes?'</em> <span class='text-gray-400'>(eu cruzo Asaas e faturas)</span></div>
                                <div>⚡ <em>'Mande o briefing de Website para o novo cliente'</em> <span class='text-gray-400'>(eu envio link com 35 perguntas)</span></div>
                                <div>⚡ <em>'Cadastre a tarefa de ajuste de layout no projeto Y'</em> <span class='text-gray-400'>(eu populo o Kanban)</span></div>
                            </div>
                        </div>

                        <div class='pt-1 text-[11px] text-emerald-400 font-semibold flex items-center gap-1.5'>
                            <i class='fas fa-check-circle'></i> Pode me dar a primeira ordem. Qual a prioridade agora?
                        </div>
                    </div>
                ",
                'whatsapp' => "👔 *Braço Direito & Gerente Geral — 3 Pixel Design*\n\nEntendido e assumido, Anderson! A partir de agora, assumo a gestão de operações ao seu lado.\n\n📊 *Raio-X de Hoje:*\n• Clientes Ativos: {$m['active_clients']} (de {$m['total_clients']})\n• Projetos em Andamento: {$m['active_projects']}\n• Em Atraso: R$ {$overdueFmt} ({$m['overdue_clients']} contas)\n• A Receber: R$ {$pendingFmt}\n\nPode me passar qualquer ordem direta: contratos, propostas, tarefas, briefings ou cobranças. Qual a primeira demanda?"
            ];
        }

        // Resposta operacional para colaboradores (sem dados financeiros)
        return [
            'success' => true,
            'title' => "🤖 Copiloto de Produtividade 3 Pixel",
            'html' => "
                <div class='p-4 bg-gradient-to-br from-slate-900 via-indigo-950 to-blue-900 border border-indigo-700/50 rounded-2xl text-xs text-white space-y-3 shadow-xl'>
                    <div class='flex items-center justify-between border-b border-white/10 pb-2.5'>
                        <div class='flex items-center gap-2.5'>
                            <div class='w-8 h-8 rounded-xl bg-gradient-to-tr from-blue-500 to-indigo-600 flex items-center justify-center text-white text-sm shadow-md'>
                                <i class='fas fa-robot'></i>
                            </div>
                            <div>
                                <h4 class='font-bold text-sm text-white'>Copiloto de Produtividade</h4>
                                <p class='text-[10px] text-emerald-400 font-medium'>Online • 3 Pixel Design</p>
                            </div>
                        </div>
                        <span class='px-2.5 py-0.5 rounded-full bg-blue-500/20 text-blue-300 border border-blue-500/30 font-bold text-[10px] uppercase tracking-wide'>Equipe</span>
                    </div>

                    <p class='text-gray-200 text-xs leading-relaxed'>
                        Olá, <strong>" . htmlspecialchars($name) . "</strong>! Estou pronto para acelerar suas demandas diárias no sistema.
                    </p>

                    <div class='space-y-1.5 text-xs text-gray-300'>
                        <div class='font-bold text-white text-[11px]'>Ações rápidas disponíveis para você:</div>
                        <div class='grid grid-cols-1 gap-1 text-[11px] text-gray-300'>
                            <div>⚡ <em>'Quais projetos ativos?'</em> <span class='text-gray-400'>(consultar seus projetos)</span></div>
                            <div>⚡ <em>'Criar tarefa [título] no projeto [nome]'</em> <span class='text-gray-400'>(cria direto no seu Kanban)</span></div>
                            <div>⚡ <em>'Ver repositório do projeto [nome]'</em> <span class='text-gray-400'>(consulta no GitHub)</span></div>
                        </div>
                    </div>
                </div>
            ",
            'whatsapp' => "🤖 *Copiloto 3 Pixel:* Olá {$name}! Estou pronto para te ajudar com suas tarefas e projetos."
        ];
    }


    private function executeManageGithub(array $params, array $clearance = []): array {
        $isSuperAdmin = $clearance['is_super_admin'] ?? false;
        $related = array_map('intval', $clearance['related_projects'] ?? []);

        if (!$isSuperAdmin && ($params['action'] ?? '') === 'create_repo') {
            return [
                'success' => false,
                'title' => 'Acesso Restrito',
                'html' => "<div class='p-3 bg-amber-50 border border-amber-200 rounded-lg text-amber-900 text-xs'>A criação de novos repositórios GitHub é restrita à administração.</div>",
                'whatsapp' => "🔒 A criação de novos repositórios GitHub é restrita à administração."
            ];
        }

        require_once __DIR__ . '/GitHubService.php';
        $gh = new GitHubService($this->pdo);

        if (!$gh->isConfigured()) {
            return [
                'success' => false,
                'title' => 'GitHub Não Configurado',
                'html' => "
                    <div class='p-3 bg-amber-50 border border-amber-200 rounded-lg text-amber-900 text-xs'>
                        <div class='font-bold flex items-center gap-1.5 mb-1'>
                            <i class='fab fa-github text-base'></i> Integração GitHub precisa de ativação
                        </div>
                        <p class='mb-2'>Para eu consultar commits ou criar repositórios automaticamente, configure o seu <b>Personal Access Token (PAT)</b> em Configurações.</p>
                        <a href='config_integracoes.php' class='inline-block px-3 py-1.5 bg-gray-900 text-white rounded font-medium text-xs hover:bg-black'>
                            Abrir Configurações > Integrações
                        </a>
                    </div>
                ",
                'whatsapp' => "⚠️ Integração do GitHub ainda não está configurada no painel. Acesse Configurações > Integrações para adicionar seu Token."
            ];
        }

        $query = $params['query'] ?? '';
        $action = $params['action'] ?? 'query_repo';
        $projectName = $params['project_name'] ?? '';

        $project = null;
        if (!empty($projectName)) {
            $stmt = $this->pdo->prepare("SELECT id, name, repository_url, status FROM projects WHERE name LIKE ? LIMIT 1");
            $stmt->execute(['%' . $projectName . '%']);
            $project = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$project && !empty($query)) {
            $stmt = $this->pdo->query("SELECT id, name, repository_url, status FROM projects WHERE repository_url IS NOT NULL AND repository_url != ''");
            $allLinked = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($allLinked as $p) {
                if (stripos($query, $p['name']) !== false) {
                    $project = $p;
                    break;
                }
            }
        }

        // Se for colaborador, validar que o projeto pertence à sua equipe
        if ($project && !$isSuperAdmin && !in_array((int)$project['id'], $related, true)) {
            return [
                'success' => false,
                'title' => 'Acesso Restrito',
                'html' => "<div class='p-3 bg-amber-50 border border-amber-200 rounded-lg text-amber-900 text-xs'>Você não possui permissão para acessar os dados deste projeto.</div>",
                'whatsapp' => "🔒 Você não possui permissão para acessar os dados deste projeto."
            ];
        }

        if (!$project) {
            $stmt = $this->pdo->query("SELECT id, name, repository_url, status FROM projects WHERE repository_url IS NOT NULL AND repository_url != '' ORDER BY updated_at DESC LIMIT 5");
            $recentRepos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($recentRepos)) {
                return [
                    'success' => true,
                    'title' => 'Repositórios GitHub',
                    'html' => "<div class='text-xs text-gray-600'>Nenhum projeto possui repositório GitHub vinculado no momento. Você pode vincular ou criar diretamente na tela de cada projeto em <b>Clientes > Projetos</b>.</div>",
                    'whatsapp' => "Nenhum projeto com repositório vinculado no momento."
                ];
            }

            $html = "<div class='space-y-2 text-xs'>
                <div class='font-bold text-gray-800 flex items-center gap-1.5'>
                    <i class='fab fa-github text-gray-900'></i> Projetos com Repositório Git:
                </div>";
            foreach ($recentRepos as $rp) {
                $html .= "<div class='p-2 bg-gray-50 border border-gray-200 rounded flex items-center justify-between'>
                    <div>
                        <div class='font-bold text-gray-900'>{$rp['name']}</div>
                        <a href='{$rp['repository_url']}' target='_blank' class='text-[11px] text-blue-600 hover:underline truncate max-w-[200px] block'>{$rp['repository_url']}</a>
                    </div>
                    <a href='project_admin.php?id={$rp['id']}' class='px-2.5 py-1 bg-gray-900 text-white text-[11px] rounded hover:bg-black'>Ver Projeto</a>
                </div>";
            }
            $html .= "<div class='text-[11px] text-gray-500'>Para ver os commits detalhados de um projeto, diga por exemplo: <em>'commits do projeto Ferzan'</em>.</div></div>";

            return [
                'success' => true,
                'title' => 'Repositórios GitHub na Agência',
                'html' => $html,
                'whatsapp' => "Projetos com GitHub vinculado: " . implode(', ', array_column($recentRepos, 'name'))
            ];
        }

        $repoUrl = $project['repository_url'] ?? '';
        if (empty($repoUrl)) {
            if ($action === 'create_repo' || preg_match('/(cri(e|ar)|ger(e|ar))/i', $query)) {
                $createRes = $gh->createRepository($project['name'], 'Repositório do projeto ' . $project['name'] . ' - 3 Pixel Design', true);
                if ($createRes['success']) {
                    $newUrl = $createRes['repo']['html_url'];
                    $up = $this->pdo->prepare("UPDATE projects SET repository_url = ?, updated_at = NOW() WHERE id = ?");
                    $up->execute([$newUrl, $project['id']]);

                    return [
                        'success' => true,
                        'title' => 'Repositório Criado no GitHub',
                        'html' => "
                            <div class='p-3 bg-emerald-50 border border-emerald-200 rounded-lg text-emerald-950 text-xs space-y-2'>
                                <div class='font-bold flex items-center gap-1.5 text-emerald-800'>
                                    <i class='fab fa-github text-base'></i> Repositório Criado com Sucesso!
                                </div>
                                <div>Projeto: <b>{$project['name']}</b></div>
                                <div>URL: <a href='{$newUrl}' target='_blank' class='text-blue-600 font-bold underline'>{$newUrl}</a></div>
                                <div class='pt-1'>
                                    <a href='project_admin.php?id={$project['id']}' class='px-3 py-1.5 bg-gray-900 text-white rounded text-xs font-semibold hover:bg-black inline-block'>
                                        Ver Projeto
                                    </a>
                                </div>
                            </div>
                        ",
                        'whatsapp' => "✅ Repositório criado para {$project['name']}: {$newUrl}"
                    ];
                } else {
                    return [
                        'success' => false,
                        'title' => 'Erro ao Criar Repositório',
                        'html' => "<div class='text-xs text-red-600'>Falha: " . htmlspecialchars($createRes['message']) . "</div>",
                        'whatsapp' => "Erro ao criar repositório: " . $createRes['message']
                    ];
                }
            }

            return [
                'success' => true,
                'title' => 'Repositório do Projeto ' . $project['name'],
                'html' => "
                    <div class='p-3 bg-gray-50 border border-gray-200 rounded-lg text-xs space-y-2'>
                        <div>O projeto <b>{$project['name']}</b> ainda não possui repositório vinculado.</div>
                        <a href='project_admin.php?id={$project['id']}' class='px-3 py-1.5 bg-blue-600 text-white rounded font-medium hover:bg-blue-700 inline-block'>
                            Abrir Projeto para Criar/Vincular
                        </a>
                    </div>
                ",
                'whatsapp' => "O projeto {$project['name']} ainda não possui repositório vinculado."
            ];
        }

        $parsed = $gh->parseRepoUrl($repoUrl);
        if (!$parsed) {
            return [
                'success' => false,
                'title' => 'URL GitHub Inválida',
                'html' => "<div class='text-xs text-red-600'>A URL do repositório de {$project['name']} não parece ser um link GitHub válido.</div>",
                'whatsapp' => "URL do repositório de {$project['name']} inválida."
            ];
        }

        $details = $gh->getRepoDetails($parsed['owner'], $parsed['repo']);
        $commitsRes = $gh->getLatestCommits($parsed['owner'], $parsed['repo'], 3);
        $commits = $commitsRes['commits'] ?? [];
        $lastCommit = $commits[0] ?? null;

        $repoData = $details['repo'] ?? [];
        $visibility = !empty($repoData['private']) ? '🔒 Privado' : '🌐 Público';
        $branch = $repoData['default_branch'] ?? 'main';

        $html = "
            <div class='bg-gray-900 text-white rounded-lg p-3 text-xs space-y-2.5'>
                <div class='flex items-center justify-between border-b border-gray-800 pb-2'>
                    <div class='flex items-center gap-2'>
                        <i class='fab fa-github text-base text-white'></i>
                        <span class='font-bold text-white'>{$project['name']}</span>
                    </div>
                    <span class='text-[10px] bg-gray-800 px-2 py-0.5 rounded text-gray-300 font-semibold'>{$visibility}</span>
                </div>

                <div class='text-[11px] text-gray-300'>
                    Branch: <b class='text-white'>{$branch}</b> | Repositório: <a href='{$repoUrl}' target='_blank' class='text-blue-400 underline'>{$parsed['owner']}/{$parsed['repo']}</a>
                </div>";

        if ($lastCommit) {
            $html .= "
                <div class='bg-gray-800/80 rounded p-2 border border-gray-700/60'>
                    <div class='text-[10px] uppercase tracking-wider text-gray-400 font-bold mb-1 flex items-center justify-between'>
                        <span>Último Commit</span>
                        <span class='text-emerald-400 font-normal'>{$lastCommit['relative_time']}</span>
                    </div>
                    <div class='text-white font-medium text-xs mb-1'>{$lastCommit['message']}</div>
                    <div class='flex items-center justify-between text-[11px] text-gray-400'>
                        <span>Autor: <b class='text-gray-200'>{$lastCommit['author_name']}</b></span>
                        <a href='{$lastCommit['html_url']}' target='_blank' class='text-blue-400 font-mono text-[10px]'>#{$lastCommit['short_sha']}</a>
                    </div>
                </div>";
        } else {
            $html .= "<div class='text-gray-400 italic text-[11px]'>Nenhum commit encontrado neste repositório.</div>";
        }

        $html .= "
                <div class='flex gap-2 pt-1'>
                    <a href='{$repoUrl}' target='_blank' class='flex-1 text-center py-1 bg-white text-gray-900 rounded font-semibold text-[11px] hover:bg-gray-100'>
                        Abrir GitHub <i class='fas fa-external-link-alt text-[9px] ml-1'></i>
                    </a>
                    <a href='project_admin.php?id={$project['id']}' class='px-3 py-1 bg-gray-800 text-white rounded font-medium text-[11px] hover:bg-gray-700'>
                        Ver Projeto
                    </a>
                </div>
            </div>
        ";

        $waText = "🐙 *GitHub — {$project['name']}* ({$visibility})
"
                . "Branch: {$branch}
";
        if ($lastCommit) {
            $waText .= "Último commit ({$lastCommit['relative_time']}): {$lastCommit['message']} (por {$lastCommit['author_name']})
";
        }
        $waText .= "Acesse: {$repoUrl}";

        return [
            'success' => true,
            'title' => "GitHub: {$project['name']}",
            'html' => $html,
            'whatsapp' => $waText
        ];
    }


    private function executeManageDrive(array $params, array $clearance = []): array {
        $isSuperAdmin = $clearance['is_super_admin'] ?? false;
        $related = array_map('intval', $clearance['related_projects'] ?? []);

        $query = $params['query'] ?? '';
        $clientOrProjectName = $params['name'] ?? '';

        $targetProject = null;
        $targetClient = null;

        if (!empty($clientOrProjectName)) {
            $stmt = $this->pdo->prepare("SELECT id, name, drive_folder_url, repository_url, status FROM projects WHERE name LIKE ? LIMIT 1");
            $stmt->execute(['%' . $clientOrProjectName . '%']);
            $targetProject = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$targetProject && $isSuperAdmin) {
                $stmtC = $this->pdo->prepare("SELECT id, name, drive_folder_url FROM clients WHERE name LIKE ? LIMIT 1");
                $stmtC->execute(['%' . $clientOrProjectName . '%']);
                $targetClient = $stmtC->fetch(PDO::FETCH_ASSOC);
            }
        }

        if (!$targetProject && !$targetClient && !empty($query)) {
            $stmt = $this->pdo->query("SELECT id, name, drive_folder_url, status FROM projects WHERE drive_folder_url IS NOT NULL AND drive_folder_url != ''");
            $allLinked = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($allLinked as $p) {
                if (stripos($query, $p['name']) !== false) {
                    $targetProject = $p;
                    break;
                }
            }

            if (!$targetProject && $isSuperAdmin) {
                $stmtC = $this->pdo->query("SELECT id, name, drive_folder_url FROM clients WHERE drive_folder_url IS NOT NULL AND drive_folder_url != ''");
                $allClients = $stmtC->fetchAll(PDO::FETCH_ASSOC);
                foreach ($allClients as $c) {
                    if (stripos($query, $c['name']) !== false) {
                        $targetClient = $c;
                        break;
                    }
                }
            }
        }

        // Validação de permissão do projeto para não super-admin
        if ($targetProject && !$isSuperAdmin && !in_array((int)$targetProject['id'], $related, true)) {
            return [
                'success' => false,
                'title' => 'Acesso Restrito',
                'html' => "<div class='p-3 bg-amber-50 border border-amber-200 rounded-lg text-amber-900 text-xs'>Você não possui permissão para acessar os arquivos deste projeto.</div>",
                'whatsapp' => "🔒 Você não possui permissão para acessar os arquivos deste projeto."
            ];
        }

        if ($targetProject) {
            $url = $targetProject['drive_folder_url'] ?? '';
            if (!empty($url)) {
                $html = "
                    <div class='bg-gradient-to-r from-amber-50 to-orange-50 border border-amber-200 rounded-lg p-3 text-xs space-y-2'>
                        <div class='flex items-center justify-between'>
                            <div class='flex items-center gap-2'>
                                <i class='fab fa-google-drive text-amber-600 text-lg'></i>
                                <span class='font-bold text-gray-900'>{$targetProject['name']}</span>
                            </div>
                            <span class='px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-100 text-emerald-800'>
                                <i class='fas fa-check mr-1'></i> Vinculada
                            </span>
                        </div>
                        <p class='text-gray-600 text-[11px]'>Pasta oficial de arquivos, identidades e mídias pesadas no Google Drive.</p>
                        <div class='flex gap-2 pt-1'>
                            <a href='{$url}' target='_blank' class='flex-1 text-center py-1.5 px-3 bg-amber-600 hover:bg-amber-700 text-white rounded font-bold text-xs shadow-xs'>
                                <i class='fab fa-google-drive mr-1'></i> Acessar Pasta no Drive
                            </a>
                            <a href='project_admin.php?id={$targetProject['id']}' class='px-3 py-1.5 bg-gray-900 hover:bg-black text-white rounded font-medium text-xs'>
                                Ver Projeto
                            </a>
                        </div>
                    </div>
                ";
                return [
                    'success' => true,
                    'title' => "Google Drive: {$targetProject['name']}",
                    'html' => $html,
                    'whatsapp' => "📂 Pasta Google Drive de {$targetProject['name']}: {$url}"
                ];
            } else {
                return [
                    'success' => true,
                    'title' => "Google Drive: {$targetProject['name']}",
                    'html' => "
                        <div class='p-3 bg-gray-50 border border-gray-200 rounded-lg text-xs space-y-2'>
                            <div>O projeto <b>{$targetProject['name']}</b> ainda não possui link do Google Drive cadastrado.</div>
                            <a href='project_admin.php?id={$targetProject['id']}' class='px-3 py-1.5 bg-amber-600 text-white rounded font-medium hover:bg-amber-700 inline-block'>
                                <i class='fab fa-google-drive mr-1'></i> Vincular Pasta no Projeto
                            </a>
                        </div>
                    ",
                    'whatsapp' => "O projeto {$targetProject['name']} ainda não possui pasta do Google Drive vinculada."
                ];
            }
        }

        if ($targetClient) {
            $url = $targetClient['drive_folder_url'] ?? '';
            if (!empty($url)) {
                $html = "
                    <div class='bg-gradient-to-r from-amber-50 to-orange-50 border border-amber-200 rounded-lg p-3 text-xs space-y-2'>
                        <div class='flex items-center justify-between'>
                            <div class='flex items-center gap-2'>
                                <i class='fab fa-google-drive text-amber-600 text-lg'></i>
                                <span class='font-bold text-gray-900'>{$targetClient['name']} (Cliente)</span>
                            </div>
                            <span class='px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-100 text-emerald-800'>
                                <i class='fas fa-check mr-1'></i> Vinculada
                            </span>
                        </div>
                        <div class='flex gap-2 pt-1'>
                            <a href='{$url}' target='_blank' class='flex-1 text-center py-1.5 px-3 bg-amber-600 hover:bg-amber-700 text-white rounded font-bold text-xs shadow-xs'>
                                <i class='fab fa-google-drive mr-1'></i> Acessar Pasta do Cliente
                            </a>
                            <a href='ficha_cliente.php?id={$targetClient['id']}' class='px-3 py-1.5 bg-gray-900 hover:bg-black text-white rounded font-medium text-xs'>
                                Ficha do Cliente
                            </a>
                        </div>
                    </div>
                ";
                return [
                    'success' => true,
                    'title' => "Google Drive: {$targetClient['name']}",
                    'html' => $html,
                    'whatsapp' => "📂 Pasta Google Drive do cliente {$targetClient['name']}: {$url}"
                ];
            }
        }

        $stmt = $this->pdo->query("SELECT id, name, drive_folder_url FROM projects WHERE drive_folder_url IS NOT NULL AND drive_folder_url != '' ORDER BY updated_at DESC LIMIT 5");
        $linkedProjects = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($linkedProjects)) {
            return [
                'success' => true,
                'title' => 'Google Drive na Agência',
                'html' => "<div class='text-xs text-gray-600'>Ainda não há projetos com pasta do Google Drive vinculada. Você pode colar o link da pasta na tela de cada projeto ou na ficha do cliente.</div>",
                'whatsapp' => "Nenhum projeto com pasta do Google Drive vinculada no momento."
            ];
        }

        $html = "<div class='space-y-2 text-xs'>
            <div class='font-bold text-gray-800 flex items-center gap-1.5'>
                <i class='fab fa-google-drive text-amber-600'></i> Pastas do Google Drive Vinculadas:
            </div>";
        foreach ($linkedProjects as $lp) {
            $html .= "<div class='p-2 bg-gray-50 border border-gray-200 rounded flex items-center justify-between'>
                <div>
                    <div class='font-bold text-gray-900'>{$lp['name']}</div>
                    <a href='{$lp['drive_folder_url']}' target='_blank' class='text-[11px] text-blue-600 hover:underline truncate max-w-[200px] block'>{$lp['drive_folder_url']}</a>
                </div>
                <a href='{$lp['drive_folder_url']}' target='_blank' class='px-2.5 py-1 bg-amber-600 text-white text-[11px] font-bold rounded hover:bg-amber-700 flex items-center gap-1'>
                    <i class='fab fa-google-drive'></i> Abrir
                </a>
            </div>";
        }
        $html .= "<div class='text-[11px] text-gray-500'>Para buscar a pasta de um cliente específico, diga: <em>'pasta do drive da Ferzan'</em>.</div></div>";

        return [
            'success' => true,
            'title' => 'Google Drive: Pastas da Agência',
            'html' => $html,
            'whatsapp' => "Projetos com Google Drive: " . implode(', ', array_column($linkedProjects, 'name'))
        ];
    }


    private function executeManageOnboarding(array $params, array $clearance = []): array {
        $isSuperAdmin = $clearance['is_super_admin'] ?? false;
        $related = array_map('intval', $clearance['related_projects'] ?? []);

        $query = $params['query'] ?? '';
        $projectName = $params['project_name'] ?? '';

        $project = null;
        if (!empty($projectName)) {
            $stmt = $this->pdo->prepare("SELECT p.id, p.name, p.drive_folder_url, c.name as client_name, c.email as client_email, c.phone, c.mobile_phone FROM projects p JOIN clients c ON p.client_id = c.id WHERE p.name LIKE ? LIMIT 1");
            $stmt->execute(['%' . $projectName . '%']);
            $project = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$project && !empty($query)) {
            $stmt = $this->pdo->query("SELECT p.id, p.name, p.drive_folder_url, c.name as client_name, c.email as client_email, c.phone, c.mobile_phone FROM projects p JOIN clients c ON p.client_id = c.id WHERE p.status = 'active' ORDER BY p.id DESC");
            $all = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($all as $p) {
                if (stripos($query, $p['name']) !== false || stripos($query, $p['client_name']) !== false) {
                    $project = $p;
                    break;
                }
            }
            if (!$project && !empty($all)) {
                $project = $all[0]; // mais recente
            }
        }

        if ($project && !$isSuperAdmin && !in_array((int)$project['id'], $related, true)) {
            return [
                'success' => false,
                'title' => 'Acesso Restrito',
                'html' => "<div class='p-3 bg-amber-50 border border-amber-200 rounded-lg text-amber-900 text-xs'>Você não possui permissão para acessar os dados deste projeto.</div>",
                'whatsapp' => "🔒 Você não possui permissão para acessar os dados deste projeto."
            ];
        }

        if (!$project) {
            return [
                'success' => false,
                'title' => 'Projeto Não Encontrado',
                'html' => "<div class='text-xs text-gray-600'>Não identifiquei qual projeto você quer disparar o onboarding. Diga, por exemplo: <em>'onboarding do projeto Ferzan'</em>.</div>",
                'whatsapp' => "Por favor, especifique o nome do projeto para gerar o onboarding."
            ];
        }

        // Briefing token
        $stmtB = $this->pdo->prepare("SELECT unique_token FROM briefings WHERE project_id = ? ORDER BY id DESC LIMIT 1");
        $stmtB->execute([$project['id']]);
        $token = $stmtB->fetchColumn();

        $briefingUrl = $token ? "https://painel.3pixeldesign.com.br/briefing_publico.php?token={$token}" : "";
        $driveUrl = $project['drive_folder_url'] ?? '';
        $phone = preg_replace('/[^0-9]/', '', $project['mobile_phone'] ?: $project['phone'] ?: '');
        if (!empty($phone) && strlen($phone) <= 11 && !str_starts_with($phone, '55')) {
            $phone = '55' . $phone;
        }

        $waLink = $phone ? "https://api.whatsapp.com/send?phone={$phone}&text=" . urlencode("Olá, {$project['client_name']}! Segue o seu Kit de Onboarding da 3 Pixel Design: {$briefingUrl}") : "#";

        $html = "
            <div class='bg-gradient-to-r from-blue-900 to-indigo-900 text-white rounded-xl p-4 text-xs space-y-3 shadow-md'>
                <div class='flex items-center justify-between border-b border-indigo-700/60 pb-2'>
                    <div class='flex items-center gap-2'>
                        <i class='fas fa-rocket text-base text-cyan-400'></i>
                        <span class='font-bold text-sm text-white'>Kit de Onboarding: {$project['name']}</span>
                    </div>
                    <span class='text-[10px] bg-indigo-800 px-2 py-0.5 rounded text-indigo-200 font-semibold'>Cliente: {$project['client_name']}</span>
                </div>

                <div class='space-y-1.5 text-[11px] text-indigo-100'>
                    <div>📋 <b>Briefing Interativo:</b> " . ($briefingUrl ? "<a href='{$briefingUrl}' target='_blank' class='text-cyan-300 underline font-medium'>Abrir Briefing</a>" : "<span class='text-amber-300'>Será criado no disparo</span>") . "</div>
                    <div>📂 <b>Google Drive:</b> " . ($driveUrl ? "<a href='{$driveUrl}' target='_blank' class='text-cyan-300 underline font-medium'>Abrir Pasta</a>" : "<span class='text-gray-300 italic'>Não vinculada</span>") . "</div>
                    <div>🔐 <b>Área do Cliente:</b> <span class='text-gray-200'>painel.3pixeldesign.com.br/login_cliente.php</span></div>
                </div>

                <div class='flex gap-2 pt-1'>
                    <a href='project_admin.php?id={$project['id']}' class='flex-1 text-center py-2 bg-cyan-500 hover:bg-cyan-400 text-gray-950 font-bold rounded text-xs transition'>
                        <i class='fas fa-paper-plane mr-1'></i> Abrir Disparador no Projeto
                    </a>
                </div>
            </div>
        ";

        return [
            'success' => true,
            'title' => "Onboarding: {$project['name']}",
            'html' => $html,
            'whatsapp' => "🚀 Kit de Onboarding pronto para {$project['name']} ({$project['client_name']}). Briefing: {$briefingUrl}"
        ];
    }

    private function executeManageProfitability(array $params): array {
        $query = $params['query'] ?? '';
        $projectName = $params['project_name'] ?? '';

        $project = null;
        if (!empty($projectName)) {
            $stmt = $this->pdo->prepare("SELECT id, name, development_value FROM projects WHERE name LIKE ? LIMIT 1");
            $stmt->execute(['%' . $projectName . '%']);
            $project = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$project && !empty($query)) {
            $stmt = $this->pdo->query("SELECT id, name, development_value FROM projects WHERE status = 'active' ORDER BY id DESC");
            $all = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($all as $p) {
                if (stripos($query, $p['name']) !== false) {
                    $project = $p;
                    break;
                }
            }
            if (!$project && !empty($all)) {
                $project = $all[0];
            }
        }

        if (!$project) {
            return [
                'success' => false,
                'title' => 'Projeto Não Encontrado',
                'html' => "<div class='text-xs text-gray-600'>Não encontrei o projeto para analisar a lucratividade. Especifique o nome, como <em>'lucro do projeto Ferzan'</em>.</div>",
                'whatsapp' => "Por favor, indique qual projeto deseja analisar a lucratividade."
            ];
        }

        $stmtT = $this->pdo->prepare("
            SELECT COALESCE(SUM(time_tracked), 0) as total_seconds, COUNT(*) as total_tasks, COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) as completed_tasks
            FROM project_tasks WHERE project_id = ?
        ");
        $stmtT->execute([$project['id']]);
        $stats = $stmtT->fetch(PDO::FETCH_ASSOC);

        $totalSeconds = (int)$stats['total_seconds'];
        $totalHours = round($totalSeconds / 3600, 2);
        $devValue = (float)($project['development_value'] ?? 0);

        $ratePerHour = 0;
        if ($totalHours > 0 && $devValue > 0) {
            $ratePerHour = round($devValue / $totalHours, 2);
        }

        $devValFmt = number_format($devValue, 2, ',', '.');
        $rateFmt = number_format($ratePerHour, 2, ',', '.');

        $tierBadge = "<span class='px-2 py-0.5 rounded text-[10px] font-bold bg-gray-100 text-gray-700'>Sem Horas</span>";
        $advice = "Inicie o timer nas tarefas do Kanban para apurar o custo hora exato.";

        if ($totalHours > 0) {
            if ($ratePerHour >= 90) {
                $tierBadge = "<span class='px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-100 text-emerald-800'><i class='fas fa-arrow-up mr-1'></i> Alta Margem</span>";
                $advice = "Excelente rentabilidade! A agência está faturando acima da média por hora neste projeto.";
            } elseif ($ratePerHour >= 50) {
                $tierBadge = "<span class='px-2 py-0.5 rounded text-[10px] font-bold bg-yellow-100 text-yellow-800'><i class='fas fa-minus mr-1'></i> Margem Moderada</span>";
                $advice = "Margem saudável, mas fique atento a revisões e alterações de escopo.";
            } else {
                $tierBadge = "<span class='px-2 py-0.5 rounded text-[10px] font-bold bg-red-100 text-red-800'><i class='fas fa-arrow-down mr-1'></i> Margem Baixa</span>";
                $advice = "Alerta: As horas gastas estão estourando o valor orçado. Hora de encerrar entregáveis!";
            }
        }

        $html = "
            <div class='bg-white rounded-xl border border-gray-200 p-4 text-xs space-y-3 shadow-xs'>
                <div class='flex items-center justify-between border-b border-gray-100 pb-2'>
                    <div class='flex items-center gap-2'>
                        <div class='w-7 h-7 bg-emerald-600 text-white rounded-lg flex items-center justify-center text-xs'>
                            <i class='fas fa-chart-line'></i>
                        </div>
                        <span class='font-bold text-gray-900 text-sm'>{$project['name']} — Retorno Real</span>
                    </div>
                    {$tierBadge}
                </div>

                <div class='grid grid-cols-2 gap-2 text-xs'>
                    <div class='p-2 bg-gray-50 rounded border border-gray-100'>
                        <div class='text-[10px] uppercase font-bold text-gray-400'>Valor do Projeto</div>
                        <div class='font-bold text-gray-900 text-sm'>R$ {$devValFmt}</div>
                    </div>
                    <div class='p-2 bg-gray-50 rounded border border-gray-100'>
                        <div class='text-[10px] uppercase font-bold text-gray-400'>Horas Gastas</div>
                        <div class='font-bold text-gray-900 text-sm'>{$totalHours}h ({$stats['completed_tasks']}/{$stats['total_tasks']} tarefas)</div>
                    </div>
                </div>

                <div class='p-2.5 bg-emerald-50 border border-emerald-200 rounded-lg'>
                    <div class='text-[10px] uppercase font-bold text-emerald-800'>Retorno por Hora da 3 Pixel:</div>
                    <div class='text-xl font-black text-emerald-950 mt-0.5'>R$ {$rateFmt} <span class='text-xs font-normal text-emerald-700'>/ hora trabalhada</span></div>
                    <p class='text-[11px] text-emerald-800 mt-1 font-medium'>{$advice}</p>
                </div>

                <div class='pt-1 flex gap-2'>
                    <a href='project_admin.php?id={$project['id']}' class='flex-1 text-center py-1.5 bg-gray-900 hover:bg-black text-white font-medium rounded text-xs'>
                        Ver Projeto & Kanban
                    </a>
                </div>
            </div>
        ";

        return [
            'success' => true,
            'title' => "Lucratividade: {$project['name']}",
            'html' => $html,
            'whatsapp' => "📊 *Lucratividade — {$project['name']}*
"
                        . "• Valor: R$ {$devValFmt}
"
                        . "• Horas: {$totalHours}h
"
                        . "• Retorno Real: R$ {$rateFmt}/hora
"
                        . "Status: {$advice}"
        ];
    }

}
