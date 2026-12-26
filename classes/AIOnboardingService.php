<?php
/**
 * AIOnboardingService (V3 Conversational Project-Centric)
 *
 * Conduz Entrevistas de Briefing 100% Fluidas por Projeto (project_id):
 * - Em vez de formulários engessados, o Agente IA conversa com o cliente (1 pergunta por vez),
 *   aceitando texto, áudio gravado na hora e upload de logo/arquivos de referência.
 * - Adapta a próxima pergunta de acordo com o que o cliente acabou de responder, aprofundando
 *   pontos vagos e pulando o que já foi dito.
 * - Ao concluir, gera o Resumo Executivo e alimenta o Dossiê Estratégico do Projeto (ai_project_brains).
 */

require_once __DIR__ . '/Agency360Schema.php';
require_once __DIR__ . '/AgentEngine.php';
require_once __DIR__ . '/WhatsAppService.php';
require_once __DIR__ . '/MailSender.php';

class AIOnboardingService {
    private $pdo;
    private $engine;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?: Database::getInstance()->getConnection();
        Agency360Schema::ensure($this->pdo);
        $this->engine = AgentEngine::getInstance($this->pdo);
    }

    /**
     * Catálogo Profundo de Objetivos de Entrevista (Nível Produção de Agência — 10 a 12 Pilares Concretos)
     */
    public static function getBriefingGoalsCatalog(): array {
        return [
            'WEBSITE' => [
                'key'         => 'WEBSITE',
                'title'       => 'Site Institucional / Sistema Web (Multi-páginas)',
                'short'       => 'Coleta profunda de todos os serviços, história, provas sociais, FAQ, logo e contatos para construir o site completo.',
                'pillars'     => [
                    '1. História, Posicionamento e Números da Empresa (há quanto tempo existe, cidade/abrangência, quantos clientes/projetos já atendeu e quem está por trás)',
                    '2. Lista Detalhada de TODOS os Serviços ou Produtos (nome exato de cada serviço um por um + explicação do que entrega, para criarmos cada card e seção de serviços sem texto genérico)',
                    '3. Carro-Chefe e Promessa Principal da 1ª Dobra (qual serviço dá mais retorno comercial e qual resultado concreto o cliente conquista ao contratar)',
                    '4. Público-Alvo Ideal e Dores Reais (perfil exato de quem compra, qual problema urgente enfrenta hoje e o que o faz procurar vocês)',
                    '5. Diferenciais Competitivos e Quebra de Objeções (por que escolher a empresa em vez da concorrência + maiores medos/objeções antes de fechar)',
                    '6. Metodologia / Passo a Passo de Atendimento (as 3 a 5 etapas práticas desde o primeiro contato até a entrega/resultado)',
                    '7. Provas Sociais, Cases de Sucesso e Depoimentos (clientes conhecidos atendidos, resultados reais gerados, certificações ou depoimentos disponíveis)',
                    '8. Perguntas Frequentes Reais — FAQ (as 4 ou 5 dúvidas que os clientes sempre perguntam no WhatsApp antes de fechar)',
                    '9. Identidade Visual, Upload da Logo e Estilo de Design (solicitar anexo da Logo no clipe 📎, cores da marca, fotos reais disponíveis e se prefere visual Clean Claro, Dark Sofisticado ou Vibrante Moderno + sites de inspiração)',
                    '10. Dados Oficiais de Contato, Rodapé e Redes Sociais (WhatsApp comercial exato com DDD, telefone, e-mail de atendimento, endereço físico ou online, horário de funcionamento e @instagram / redes)'
                ]
            ],
            'LANDING_PAGE' => [
                'key'         => 'LANDING_PAGE',
                'title'       => 'Landing Page de Alta Conversão',
                'short'       => 'Coleta profunda da oferta única, promessa, argumentos, provas, garantias, FAQ, visual e WhatsApp.',
                'pillars'     => [
                    '1. Oferta Específica da Página e Promessa Central (qual produto/serviço exato será vendido, transformação prometida e faixa de valor/condição)',
                    '2. Público Comprador, Dor Urgente e Desejo (quem vai cair nessa página vindo dos anúncios e qual dor imediata quer resolver)',
                    '3. Entregáveis / O que está Incluso na Oferta (detalhamento item a item do que o cliente recebe ao contratar/comprar)',
                    '4. Como Funciona em Etapas Simples (passo a passo de contratação ou entrega em 3 ou 4 etapas)',
                    '5. Autoridade de Quem Entrega e Números Reais (quem é o especialista/empresa, anos de experiência, clientes atendidos e credenciais)',
                    '6. Provas Sociais, Cases, Antes/Depois ou Garantias (resultados reais, depoimentos ou garantias que eliminam o risco)',
                    '7. Objeções Campeãs e Perguntas Frequentes — FAQ (as 4 ou 5 dúvidas que travam a compra hoje)',
                    '8. Ação de Conversão, Origem do Tráfego e Urgência (se o botão leva pro WhatsApp direto, formulário ou checkout, bônus/escassez e de onde virão os cliques)',
                    '9. Identidade Visual, Upload da Logo e Estilo da Página (anexar Logo no clipe 📎, cores, fotos reais do especialista/produto e estilo Dark ou Claro)',
                    '10. Dados Reais de Contato e Rodapé Legal (WhatsApp com DDD para o botão de conversão, @instagram, CNPJ/razão social e cidade)'
                ]
            ],
            'ECOMMERCE' => [
                'key'         => 'ECOMMERCE',
                'title'       => 'Loja Virtual / E-commerce',
                'short'       => 'Catálogo, categorias, logística, meios de pagamento, políticas comerciais, visual e atendimento.',
                'pillars'     => [
                    '1. História da Marca e Posicionamento no Mercado (o que torna os produtos únicos, fabricação própria ou revenda e diferenciais)',
                    '2. Árvore de Categorias e Produtos Carros-Chefe (todas as categorias da loja, produtos campeões de venda, variações de tamanho/cor e ticket médio)',
                    '3. Público Comprador e Modalidade (varejo B2C, atacado B2B com pedido mínimo ou ambos, e regiões atendidas)',
                    '4. Meios de Pagamento, Parcelamento e Descontos (Pix com % de desconto, parcelamento sem juros, gateway preferido)',
                    '5. Frete, Logística e ERP/Estoque (Correios, Melhor Envio, transportadora, motoboy local, regra de frete grátis e sistema ERP)',
                    '6. Políticas de Confiança, Trocas e Garantias (como funciona primeira troca, garantia, segurança e suporte)',
                    '7. Fotos dos Produtos, Banners e Upload da Logo (situação das fotos profissionais, anexo da Logo no clipe 📎, cores e lojas de referência)',
                    '8. Dados de Atendimento, WhatsApp da Loja e Redes Sociais (WhatsApp SAC/vendas com DDD, e-mail, endereço/CNPJ e @instagram)'
                ]
            ],
            'SOCIAL_MEDIA' => [
                'key'         => 'SOCIAL_MEDIA',
                'title'       => 'Social Media & Conteúdo Recorrente',
                'short'       => 'Estratégia profunda de redes, editorias, produtos foco, Reels, tom de voz e identidade.',
                'pillars'     => [
                    '1. Perfis Atuais (@), Momento da Marca e Objetivo Nº 1 (gerar Directs/WhatsApp, posicionamento de alto padrão, crescimento de base ou lançamentos)',
                    '2. Produtos / Serviços Prioritários e Margem (lista detalhada do que devemos vender mais nos posts e sazonalidades)',
                    '3. Persona Seguidora, Dores e Dúvidas Campeãs no Direct/WhatsApp (assuntos que mais geram salvamentos e pedidos de orçamento)',
                    '4. Diferenciais, Bastidores e Autoridade (história, números, cases e o que diferencia a empresa no feed)',
                    '5. Formato de Reels e Vídeos (quem grava vídeos falados com roteiro, disponibilidade de vídeos de bastidores ou preferência por motion/locução IA)',
                    '6. Tom de Voz, Palavras-Chave e Restrições do Setor (CFM, OAB, temas/promessas proibidas e postura de comunicação)',
                    '7. Identidade Visual, Upload da Logo e Banco de Fotos (anexar Logo/manual no clipe 📎, paleta de cores e fotos reais disponíveis)',
                    '8. Perfis de Inspiração e Canais de Conversão (2 ou 3 @perfis admirados + link/WhatsApp da bio)'
                ]
            ],
            'ADS_TRAFEGO' => [
                'key'         => 'ADS_TRAFEGO',
                'title'       => 'Gestão de Tráfego Pago (Google & Meta Ads)',
                'short'       => 'Ofertas, ticket, margem, verba, geolocalização, qualificação de leads e estrutura comercial.',
                'pillars'     => [
                    '1. Ofertas Foco dos Anúncios e Ticket Médio (quais serviços/produtos exatos anunciar primeiro, preço médio e meta de vendas/leads por mês)',
                    '2. Canais e Verba Mensal de Mídia (Google Ads Pesquisa, Meta Ads Instagram/Facebook ou ambos + valor mensal disponível para investir nos anúncios)',
                    '3. Região Geográfica Exata e Horários de Atendimento (cidades, bairros, raio em km e dias/horários em que o comercial responde rápido)',
                    '4. Comprador Ideal vs. Público Negativo (quem tem perfil de compra real vs. curiosos/perfis que NÃO queremos atrair)',
                    '5. Argumentos Matadores, Provas Sociais e Oferta de Entrada (avaliação gratuita, orçamento sem compromisso, diferencial forte contra concorrentes)',
                    '6. Processo Comercial de Fechamento (quem atende os leads no WhatsApp/CRM, tempo médio de resposta e taxa de fechamento atual)',
                    '7. Destino dos Cliques e Contas/Pixels Existentes (site/LP atual, WhatsApp comercial com DDD, acesso ao Google Ads / BM Meta e histórico de campanhas)',
                    '8. Criativos Disponíveis e Identidade (se já possui vídeos/fotos validados para anúncios + anexo da Logo no clipe 📎)'
                ]
            ],
            'GRAFICO' => [
                'key'         => 'GRAFICO',
                'title'       => 'Identidade Visual & Branding Completo',
                'short'       => 'Essência da marca, arquétipo, posicionamento, preferências estéticas e aplicações.',
                'pillars'     => [
                    '1. História da Empresa, Propósito e Produtos/Serviços (como surgiu, o que vende e onde quer chegar nos próximos anos)',
                    '2. Nome Exato da Marca, Slogan e Significado (grafia exata que deve constar no logotipo e se há submarca/descritor)',
                    '3. Público-Alvo e Percepção de Valor (popular acessível, técnico corporativo, acolhedor humano ou luxo/alto padrão)',
                    '4. Personalidade da Marca (se a marca fosse uma pessoa: moderna/clássica, ousada/discreta, jovem/madura)',
                    '5. Preferências de Cores, Tipografia e Símbolos (cores desejadas, cores que NÃO gosta e se imagina símbolo/ícone ou marca tipográfica)',
                    '6. Referências Visuais (marcas do Brasil ou exterior que admira visualmente — pode anexar prints no clipe 📎)',
                    '7. Pontos de Aplicação Prioritários (fachada, uniforme, embalagens, redes sociais, papelaria, assinatura, frota)'
                ]
            ],
            'REVISTA' => [
                'key'         => 'REVISTA',
                'title'       => 'Revista / Catálogo / Projeto Editorial',
                'short'       => 'Estrutura editorial, seções, volume de páginas, materiais gráficos e acabamento.',
                'pillars'     => [
                    '1. Objetivo da Publicação e Público Leitor (revista institucional, catálogo de vendas, lookbook ou relatório)',
                    '2. Estrutura de Seções / Pauta Completa e Número Estimado de Páginas',
                    '3. Situação dos Textos, Tabelas de Produtos e Fotografias em Alta Resolução',
                    '4. Direção de Arte Editorial, Cores e Upload da Logo (anexar Logo e referências no clipe 📎)',
                    '5. Formato Final (fechamento para gráfica com medidas/papel ou versão digital interativa) e Prazo',
                    '6. Dados de Expediente, Contatos Comerciais e Redes Sociais para Contracapa'
                ]
            ],
            'OUTRO' => [
                'key'         => 'OUTRO',
                'title'       => 'Briefing Consultivo Completo',
                'short'       => 'Entrevista aprofundada adaptada à descrição e às instruções específicas deste projeto.',
                'pillars'     => [
                    '1. Contexto Completo da Empresa, Serviços/Produtos e Momento Atual',
                    '2. Objetivo Central deste Projeto e Resultado Prático Esperado',
                    '3. Público-Alvo, Dores e Diferenciais Competitivos a Destacar',
                    '4. Detalhamento Completo dos Entregáveis, Conteúdos e Funcionalidades Necessárias',
                    '5. Identidade Visual, Upload da Logo (📎), Cores e Referências Admiradas',
                    '6. Dados Oficiais de Contato, Canais Digitais e Prazo Desejado'
                ]
            ]
        ];
    }

    public function getProjectVaultDir(int $clientId, int $projectId, string $sub = ''): string {
        $subPath = 'projects/' . max(1, $projectId) . ($sub !== '' ? '/' . trim($sub, '/') : '');
        return Agency360Schema::getClientVaultPath($clientId, $subPath);
    }

    /**
     * Cria uma nova Entrevista Conversacional de Briefing vinculada ao Projeto
     */
    public function triggerProjectOnboarding(int $projectId, array $options = []): array {
        $stmtP = $this->pdo->prepare("
            SELECT p.*, c.name as client_name, c.email as client_email, c.phone as client_phone, c.mobile_phone as client_mobile
            FROM projects p
            JOIN clients c ON c.id = p.client_id
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmtP->execute([$projectId]);
        $project = $stmtP->fetch(PDO::FETCH_ASSOC);
        if (!$project) {
            throw new Exception('Projeto não encontrado.');
        }

        $clientId = (int)$project['client_id'];
        $this->getProjectVaultDir($clientId, $projectId, 'briefing');

        $catalog = self::getBriefingGoalsCatalog();
        $goalKey = strtoupper(trim((string)($options['interview_goal'] ?? ($project['project_type'] ?? 'WEBSITE'))));
        if (!isset($catalog[$goalKey])) {
            $goalKey = 'WEBSITE';
        }
        $goalInfo = $catalog[$goalKey];
        $customTitle = trim((string)($options['title'] ?? ''));
        $interviewTitle = $customTitle !== '' ? $customTitle : ('Briefing Inteligente — ' . $goalInfo['title']);
        $agentInstructions = trim((string)($options['agent_instructions'] ?? ''));

        // Resolver template_id compatível (caso exista no banco) apenas por retrocompatibilidade
        $compatTemplateId = !empty($options['template_id'])
            ? (int)$options['template_id']
            : $this->resolveRecommendedTemplateId($goalKey);
        if ($compatTemplateId <= 0) {
            $compatTemplateId = null;
        }

        $snapshot = [
            'mode'               => 'conversational_ai',
            'template_name'      => $interviewTitle,
            'interview_goal'     => $goalKey,
            'goal_label'         => $goalInfo['title'],
            'pillars'            => $goalInfo['pillars'],
            'agent_instructions' => $agentInstructions,
            'fields'             => []
        ];

        $firstName = explode(' ', trim($project['client_name'] ?? 'Cliente'))[0];
        $openingMsg = $this->buildOpeningAgentMessage($firstName, $project['name'] ?? 'seu projeto', $goalKey, $agentInstructions);
        $initialConversation = [
            [
                'id'         => 'msg_' . uniqid(),
                'role'       => 'assistant',
                'text'       => $openingMsg,
                'created_at' => date('c')
            ]
        ];

        $token = bin2hex(random_bytes(32));
        $userId = !empty($options['user_id']) ? (int)$options['user_id'] : 1;
        $status = (!empty($options['status']) && in_array($options['status'], ['draft', 'sent'], true))
            ? $options['status']
            : 'sent';

        $stmtIns = $this->pdo->prepare("
            INSERT INTO briefings (
                project_id, template_id, created_by_user_id, template_snapshot,
                interview_goal, agent_instructions, conversation_json, progress_percent,
                status, unique_token, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, 10, ?, ?, NOW())
        ");
        $stmtIns->execute([
            $projectId,
            $compatTemplateId,
            $userId,
            json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            $goalKey,
            $agentInstructions !== '' ? $agentInstructions : null,
            json_encode($initialConversation, JSON_UNESCAPED_UNICODE),
            $status,
            $token
        ]);
        $briefingId = (int)$this->pdo->lastInsertId();

        // Atualizar status do dossiê se ainda estiver vazio
        try {
            $this->pdo->prepare("
                INSERT INTO ai_project_brains (project_id, client_id, status)
                VALUES (?, ?, 'awaiting_client')
                ON DUPLICATE KEY UPDATE status = IF(status = 'draft', 'awaiting_client', status)
            ")->execute([$projectId, $clientId]);
        } catch (Throwable $e) {}

        $sendRes = [
            'briefing_url'  => $this->getBaseAppUrl() . '/briefing_publico.php?token=' . urlencode($token),
            'whatsapp_sent' => false,
            'email_sent'    => false,
            'warnings'      => []
        ];
        if (!empty($options['send_whatsapp']) || !empty($options['send_email'])) {
            $sendRes = $this->sendExistingBriefingLink($briefingId, [
                'send_whatsapp' => !empty($options['send_whatsapp']),
                'send_email'    => !empty($options['send_email']),
                'phone'         => $options['phone'] ?? null,
                'email'         => $options['email'] ?? null
            ]);
        }

        return array_merge([
            'success'     => true,
            'project_id'  => $projectId,
            'briefing_id' => $briefingId
        ], $sendRes);
    }

    /**
     * Garante que um briefing (mesmo antigo/rascunho) tenha a mensagem de abertura da conversa fluida
     */
    public function ensureConversationInitialized(array &$briefing): array {
        $conv = !empty($briefing['conversation_json']) ? (json_decode($briefing['conversation_json'], true) ?: []) : [];
        if (!empty($conv)) {
            return $conv;
        }

        $snap = !empty($briefing['template_snapshot']) ? (json_decode($briefing['template_snapshot'], true) ?: []) : [];
        $goalKey = strtoupper((string)($briefing['interview_goal'] ?? ($snap['interview_goal'] ?? ($briefing['project_type'] ?? 'WEBSITE'))));
        $agentInstructions = (string)($briefing['agent_instructions'] ?? ($snap['agent_instructions'] ?? ''));
        $firstName = explode(' ', trim($briefing['client_name'] ?? 'Cliente'))[0];

        $opening = $this->buildOpeningAgentMessage($firstName, $briefing['project_name'] ?? 'seu projeto', $goalKey, $agentInstructions);
        $conv = [
            [
                'id'         => 'msg_' . uniqid(),
                'role'       => 'assistant',
                'text'       => $opening,
                'created_at' => date('c')
            ]
        ];

        $this->pdo->prepare("UPDATE briefings SET conversation_json = ?, interview_goal = COALESCE(interview_goal, ?), progress_percent = GREATEST(COALESCE(progress_percent, 0), 10) WHERE id = ?")
            ->execute([json_encode($conv, JSON_UNESCAPED_UNICODE), $goalKey, (int)$briefing['id']]);

        $briefing['conversation_json'] = json_encode($conv, JSON_UNESCAPED_UNICODE);
        $briefing['interview_goal'] = $goalKey;
        if (empty($briefing['progress_percent'])) {
            $briefing['progress_percent'] = 10;
        }
        return $conv;
    }

    /**
     * Processa um turno da conversa fluida do cliente (texto, áudio gravado e/ou anexos como logo/referências)
     */
    public function handleConversationalTurn(string $token, array $payload): array {
        $stmt = $this->pdo->prepare("
            SELECT b.*, p.client_id, p.name as project_name, p.project_type, p.domain, p.description as project_description,
                   c.name as client_name, c.email as client_email
            FROM briefings b
            JOIN projects p ON p.id = b.project_id
            JOIN clients c ON c.id = p.client_id
            WHERE b.unique_token = ?
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $briefing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$briefing) {
            throw new Exception('Briefing não encontrado ou link inválido.');
        }
        if (in_array($briefing['status'], ['completed', 'approved'], true)) {
            throw new Exception('Este briefing já foi concluído e enviado.');
        }

        $clientId = (int)$briefing['client_id'];
        $projectId = (int)$briefing['project_id'];
        $briefingDir = $this->getProjectVaultDir($clientId, $projectId, 'briefing');
        $brandDir = $this->getProjectVaultDir($clientId, $projectId, 'brand');

        $conversation = $this->ensureConversationInitialized($briefing);
        $summaryState = !empty($briefing['summary_json']) ? (json_decode($briefing['summary_json'], true) ?: []) : [];
        $collectedTopics = is_array($summaryState['topics'] ?? null) ? $summaryState['topics'] : [];
        $allAttachments = !empty($briefing['attachments_json']) ? (json_decode($briefing['attachments_json'], true) ?: []) : [];

        $userText = trim((string)($payload['message'] ?? ''));
        $alreadyInsistedOnce = !empty($summaryState['early_exit_insisted']);
        $inlineMedia = null;
        $inlineImage = null;
        $savedAudioRel = '';
        $turnAttachments = [];

        // 1. Se veio áudio gravado ou enviado neste turno
        if (!empty($payload['audio_file']['tmp_name']) && is_file($payload['audio_file']['tmp_name'])) {
            $tmpAudio = $payload['audio_file']['tmp_name'];
            $fSize = filesize($tmpAudio);
            if ($fSize < 400) {
                throw new Exception('O áudio ficou muito curtinho. Segure ou clique para gravar alguns segundos.');
            }
            if ($fSize > 16 * 1024 * 1024) {
                throw new Exception('O áudio excede o limite de 16MB.');
            }
            $origMime = strtolower(trim(explode(';', (string)($payload['audio_file']['type'] ?? ($payload['audio_mime'] ?? 'audio/webm')))[0]));
            $extMap = [
                'audio/webm' => 'webm', 'video/webm' => 'webm',
                'audio/mp4'  => 'm4a',  'video/mp4'  => 'm4a', 'audio/x-m4a' => 'm4a',
                'audio/mpeg' => 'mp3',  'audio/mp3'  => 'mp3',
                'audio/ogg'  => 'ogg',  'audio/wav'  => 'wav'
            ];
            $ext = $extMap[$origMime] ?? 'webm';
            if ($origMime === 'video/webm') $origMime = 'audio/webm';
            if ($origMime === 'video/mp4' || $origMime === 'audio/x-m4a') $origMime = 'audio/mp4';
            if (strpos($origMime, 'audio/') !== 0) $origMime = 'audio/webm';

            $audioName = 'voz_' . (int)$briefing['id'] . '_' . date('Ymd_His') . '_' . substr(uniqid(), -4) . '.' . $ext;
            $audioBytes = file_get_contents($tmpAudio);
            @file_put_contents($briefingDir . '/' . $audioName, $audioBytes);
            $savedAudioRel = "uploads/agency360/clients/{$clientId}/projects/{$projectId}/briefing/{$audioName}";

            $inlineMedia = [
                'mime_type' => $origMime,
                'data'      => base64_encode($audioBytes)
            ];
        }

        // 2. Se vieram arquivos anexados (logo, fotos, PDF, referências)
        if (!empty($payload['files']) && is_array($payload['files']['name'] ?? null)) {
            $countFiles = count($payload['files']['name']);
            $allowedExt = [
                'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
                'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf',
                'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            ];
            for ($i = 0; $i < $countFiles; $i++) {
                if (($payload['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
                $tmpF = $payload['files']['tmp_name'][$i];
                $origName = basename((string)$payload['files']['name'][$i]);
                $fSize = (int)($payload['files']['size'][$i] ?? 0);
                if ($fSize <= 0 || $fSize > 12 * 1024 * 1024) continue;

                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                if (!isset($allowedExt[$ext])) continue;

                $safeBase = preg_replace('/[^a-zA-Z0-9_-]/', '_', pathinfo($origName, PATHINFO_FILENAME));
                $safeBase = substr($safeBase ?: 'arquivo', 0, 50);
                $storedName = date('Ymd_His') . '_' . substr(uniqid(), -4) . '_' . $safeBase . '.' . $ext;
                $destPath = $briefingDir . '/' . $storedName;

                if (@move_uploaded_file($tmpF, $destPath)) {
                    $relF = "uploads/agency360/clients/{$clientId}/projects/{$projectId}/briefing/{$storedName}";
                    $isImg = in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'svg'], true);
                    $attItem = [
                        'name'       => $origName,
                        'path'       => $relF,
                        'url'        => $this->resolvePublicUrl($relF),
                        'is_image'   => $isImg,
                        'ext'        => $ext,
                        'created_at' => date('c')
                    ];
                    $turnAttachments[] = $attItem;
                    $allAttachments[] = $attItem;

                    // Se for imagem raster, envia para o Gemini enxergar (e se o projeto ainda não tiver logo e o nome sugerir logo, já vincula!)
                    if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true) && !$inlineImage && !$inlineMedia && $fSize <= 4 * 1024 * 1024) {
                        $inlineImage = [
                            'mime_type' => $allowedExt[$ext],
                            'data'      => base64_encode(file_get_contents($destPath))
                        ];
                    }
                    if ($isImg && stripos($origName . ' ' . $userText, 'logo') !== false) {
                        $logoCopyName = 'logo_briefing_' . time() . '.' . $ext;
                        if (@copy($destPath, $brandDir . '/' . $logoCopyName)) {
                            $logoRel = "uploads/agency360/clients/{$clientId}/projects/{$projectId}/brand/{$logoCopyName}";
                            try {
                                $this->pdo->prepare("
                                    INSERT INTO ai_project_brains (project_id, client_id, logo_path)
                                    VALUES (?, ?, ?)
                                    ON DUPLICATE KEY UPDATE logo_path = COALESCE(NULLIF(logo_path, ''), VALUES(logo_path))
                                ")->execute([$projectId, $clientId, $logoRel]);
                            } catch (Throwable $eLogo) {}
                        }
                    }
                }
            }
        }

        if ($userText === '' && !$inlineMedia && empty($turnAttachments)) {
            throw new Exception('Digite uma mensagem, grave um áudio ou anexe um arquivo para continuar.');
        }

        // Montar contexto do objetivo e histórico para o Agente Entrevistador
        $snap = !empty($briefing['template_snapshot']) ? (json_decode($briefing['template_snapshot'], true) ?: []) : [];
        $catalog = self::getBriefingGoalsCatalog();
        $goalKey = strtoupper((string)($briefing['interview_goal'] ?? ($snap['interview_goal'] ?? ($briefing['project_type'] ?? 'WEBSITE'))));
        $goalInfo = $catalog[$goalKey] ?? $catalog['WEBSITE'];
        $pillarsList = implode("\n", array_map(fn($i, $p) => ($i + 1) . ". " . $p, array_keys($goalInfo['pillars']), $goalInfo['pillars']));
        $agentInstructions = trim((string)($briefing['agent_instructions'] ?? ($snap['agent_instructions'] ?? '')));

        $historyFormatted = [];
        $userTurnsCount = 0;
        foreach ($conversation as $msg) {
            $r = ($msg['role'] ?? '') === 'assistant' ? 'CONSULTOR 3 PIXEL' : 'CLIENTE';
            if (($msg['role'] ?? '') === 'user') $userTurnsCount++;
            $contentTxt = $msg['text'] ?? '';
            if (!empty($msg['transcript']) && $msg['transcript'] !== $contentTxt) {
                $contentTxt .= ($contentTxt ? "\n" : '') . "[Áudio transcrito]: " . $msg['transcript'];
            }
            if (!empty($msg['attachments'])) {
                $attNames = implode(', ', array_map(fn($a) => $a['name'] ?? 'arquivo', $msg['attachments']));
                $contentTxt .= ($contentTxt ? "\n" : '') . "[Arquivos enviados pelo cliente: {$attNames}]";
            }
            $historyFormatted[] = "{$r}: {$contentTxt}";
        }
        $historyText = implode("\n\n", $historyFormatted);
        $currentTopicsJson = !empty($collectedTopics) ? json_encode($collectedTopics, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '{}';

        $newTurnDesc = [];
        if ($userText !== '') $newTurnDesc[] = "Mensagem digitada pelo cliente: \"{$userText}\"";
        if ($inlineMedia) $newTurnDesc[] = "O cliente enviou um ÁUDIO de voz neste turno (ouça o áudio em anexo e transcreva fielmente no campo audio_transcript do JSON!).";
        if (!empty($turnAttachments)) {
            $names = implode(', ', array_map(fn($a) => $a['name'], $turnAttachments));
            $newTurnDesc[] = "O cliente anexou este(s) arquivo(s): {$names}." . ($inlineImage ? " (A imagem está anexada para você observar cores/estilo se útil)." : "");
        }
        $turnContextStr = implode("\n", $newTurnDesc);

        $insistenceStatusNote = $alreadyInsistedOnce
            ? "Você JÁ insistiu uma vez anteriormente sobre pontos faltantes. Portanto, se mesmo assim o cliente disser agora que não tem mais nada a acrescentar ou pedir novamente para finalizar, respeite e encerre (ready_to_finish = true)."
            : "Você AINDA NÃO fez a insistência extra de fechamento. Se o cliente tentar encerrar cedo ('só isso', 'pode fechar', 'não sei') OU der respostas curtas deixando pilares essenciais em aberto, NÃO encerre ainda (mantenha ready_to_finish = false e defina insisted_once = true)! Explique de forma simpática que só falta um detalhe rápido para o projeto não ficar incompleto (sugerindo até gravar um áudio rápido de 20s) e pergunte o ponto principal que falta.";

        $agentRow = $this->engine->getAgent('briefing_interviewer');
        $systemPrompt = ($agentRow['system_prompt'] ?? 'Você é o Consultor Sênior de Briefing e Estratégia da 3 Pixel Design.')
            . "\n\nREGRAS DE OURO DA ENTREVISTA PROFUNDA DE PRODUÇÃO (MUITO IMPORTANTE):\n"
            . "1. Faça APENAS UMA pergunta clara por vez, de forma natural, calorosa e humana (como um estrategista sênior conversando no WhatsApp). NUNCA mande uma lista numerada de várias perguntas de uma vez!\n"
            . "2. PROIBIDO ACEITAR BRIEFING RASO OU GENÉRICO! As respostas desta entrevista serão usadas diretamente para construir o SITE / PROJETO REAL do cliente. Portanto:\n"
            . "   - Se o cliente disser apenas 'fazemos sites e tráfego' ou 'vendemos serviços jurídicos', NÃO dê o tópico como concluído: peça para ele listar CADA serviço/produto principal e explicar rapidinho como funciona.\n"
            . "   - Cobra detalhes concretos ao longo da conversa (~10 a 14 interações fluidas): história/tempo de mercado/números reais, cada serviço detalhado, passo a passo do atendimento, cases/depoimentos, dúvidas frequentes (FAQ), upload da Logo no botão de clipe (📎) + estilo visual (claro, dark, sofisticado) e dados reais de WhatsApp, endereço e @instagram pro rodapé!\n"
            . "   - Se o cliente mandar um áudio rico que já respondeu 2 ou 3 pilares com profundidade real, valide o que entendeu, NÃO repita o que já ficou completo e avance para o próximo pilar faltante.\n"
            . "3. REGRA ANTI-BRIEFING INCOMPLETO (INSISTIR MAIS UMA VEZ):\n"
            . "   - Nunca aceite encerrar enquanto ainda houver pilares essenciais na lista `missing_pillars`! {$insistenceStatusNote}\n"
            . "4. Nunca use jargões técnicos difíceis com o cliente.\n"
            . "5. Só defina ready_to_finish = true quando `missing_pillars` estiver vazio `[]` com conteúdo rico suficiente para produzir o projeto completo (ou se já tiver insistido uma vez e o cliente confirmar que realmente não possui mais informações).";

        $extraInstBlock = $agentInstructions !== ''
            ? "\nINSTRUÇÕES ESPECÍFICAS DO GESTOR DA AGÊNCIA PARA ESTE PROJETO (SIGA COM ATENÇÃO):\n{$agentInstructions}\n"
            : "";

        $userPrompt = "
DADOS DO PROJETO:
- Cliente: {$briefing['client_name']}
- Projeto: {$briefing['project_name']}
- Tipo / Objetivo da Entrevista: {$goalInfo['title']}
" . (!empty($briefing['domain']) ? "- Domínio informado: {$briefing['domain']}\n" : "") . "
" . (!empty($briefing['project_description']) ? "- Contexto inicial do projeto: {$briefing['project_description']}\n" : "") . "
{$extraInstBlock}
PILARES QUE VOCÊ PRECISA DESCOBRIR AO LONGO DA CONVERSA (NÃO SÃO PERGUNTAS FIXAS, SÃO SEU GUIA MENTAL):
{$pillarsList}

INFORMAÇÕES JÁ EXTRAÍDAS ATÉ AGORA:
{$currentTopicsJson}

HISTÓRICO DA CONVERSA ATÉ AQUI (Turnos já respondidos pelo cliente: {$userTurnsCount}):
{$historyText}

NOVA INTERAÇÃO DO CLIENTE AGORA:
{$turnContextStr}

RETORNE APENAS UM JSON VÁLIDO NESTE FORMATO EXATO:
{
  \"audio_transcript\": \"Se o cliente enviou áudio neste turno, escreva aqui a transcrição completa em português do que ele disse; caso contrário deixe string vazia\",
  \"updated_topics\": {
    \"Nome Claro do Tópico em Português (ex: Sobre a Empresa e Oferta Principal)\": \"Resumo claro e completo do que o cliente já informou sobre este ponto (mantenha e enriqueça os tópicos anteriores com as novas informações!)\"
  },
  \"missing_pillars\": [\"Liste aqui quaisquer pilares essenciais que AINDA faltam ser respondidos pelo cliente; array vazio [] se todos já foram cobertos\"],
  \"insisted_once\": false,
  \"executive_summary\": \"Parágrafo executivo claro resumindo a visão geral do projeto até o momento para o cliente revisar\",
  \"progress_percent\": 45,
  \"ready_to_finish\": false,
  \"assistant_reply\": \"Sua resposta conversacional curta + SUA PRÓXIMA PERGUNTA ÚNICA E FLUIDA (ou mensagem final convidando a aprovar o resumo caso ready_to_finish seja true)\"
}
";

        $llmOptions = [
            'provider'    => $agentRow['provider'] ?? 'gemini',
            'model'       => $agentRow['model'] ?? 'gemini-flash-latest',
            'temperature' => 0.5,
            'max_tokens'  => 8192,
            'json_mode'   => true,
            'agent_slug'  => 'briefing_interviewer'
        ];
        if ($inlineMedia) {
            $llmOptions['inline_media'] = $inlineMedia;
        } elseif ($inlineImage) {
            $llmOptions['inline_image'] = $inlineImage;
        }

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, $llmOptions);
        if (!$llmRes['success'] || empty($llmRes['content'])) {
            throw new Exception('Nosso consultor IA demorou para responder. Tente enviar novamente em instantes.');
        }

        $parsed = json_decode($this->extractJson($llmRes['content']), true);
        if (!is_array($parsed) || empty($parsed['assistant_reply'])) {
            throw new Exception('Não consegui processar sua resposta agora. Pode tentar enviar novamente?');
        }

        $turnTranscript = trim((string)($parsed['audio_transcript'] ?? ''));
        $updatedTopics = is_array($parsed['updated_topics'] ?? null) && !empty($parsed['updated_topics'])
            ? $parsed['updated_topics']
            : $collectedTopics;
        $missingPillars = is_array($parsed['missing_pillars'] ?? null) ? array_values(array_filter($parsed['missing_pillars'])) : [];
        $execSummary = trim((string)($parsed['executive_summary'] ?? ($summaryState['executive_summary'] ?? '')));
        $readyToFinish = !empty($parsed['ready_to_finish']);
        $earlyExitInsisted = $alreadyInsistedOnce || !empty($parsed['insisted_once']);
        $assistantReply = trim((string)$parsed['assistant_reply']);

        // Trava determinística anti-briefing incompleto: se ainda há pilares faltando e ainda não insistimos uma vez, bloqueia encerramento precoce!
        if ($readyToFinish && !empty($missingPillars) && !$alreadyInsistedOnce) {
            $readyToFinish = false;
            $earlyExitInsisted = true;
            $firstMissing = preg_replace('/^\d+\.\s*/', '', $missingPillars[0]);
            $assistantReply = "Estamos na reta final! Para o seu projeto ficar rico em conteúdo real e sem nenhuma ponta solta na criação, só me conta mais este ponto importante (pode gravar um áudio rápido se preferir): **{$firstMissing}**?";
        }

        $totalPillars = max(1, count($goalInfo['pillars']));
        $coveredCount = max(1, $totalPillars - count($missingPillars));
        $calculatedProgress = (int)round(($coveredCount / $totalPillars) * 95);
        $progress = $readyToFinish ? 100 : max((int)($briefing['progress_percent'] ?? 10), min(94, $calculatedProgress));

        // Registrar mensagem do cliente no histórico
        if ($userText !== '' || $savedAudioRel !== '' || !empty($turnAttachments)) {
            $userMsgEntry = [
                'id'          => 'msg_' . uniqid(),
                'role'        => 'user',
                'text'        => $userText,
                'audio_path'  => $savedAudioRel ?: null,
                'audio_url'   => $savedAudioRel ? $this->resolvePublicUrl($savedAudioRel) : null,
                'transcript'  => $turnTranscript ?: null,
                'attachments' => $turnAttachments,
                'created_at'  => date('c')
            ];
            $conversation[] = $userMsgEntry;
        }

        // Registrar resposta do Consultor IA no histórico
        $assistantMsgEntry = [
            'id'              => 'msg_' . uniqid(),
            'role'            => 'assistant',
            'text'            => $assistantReply,
            'ready_to_finish' => $readyToFinish,
            'created_at'      => date('c')
        ];
        $conversation[] = $assistantMsgEntry;

        $newSummaryState = [
            'executive_summary'   => $execSummary,
            'topics'              => $updatedTopics,
            'missing_pillars'     => $missingPillars,
            'early_exit_insisted' => $earlyExitInsisted,
            'ready_to_finish'     => $readyToFinish,
            'updated_at'          => date('c')
        ];

        // Acumular transcrições de áudio e último áudio para retrocompatibilidade na listagem
        $combinedTranscript = trim((string)($briefing['audio_transcript'] ?? ''));
        if ($turnTranscript !== '') {
            $combinedTranscript = $combinedTranscript !== ''
                ? ($combinedTranscript . "\n\n---\n" . $turnTranscript)
                : $turnTranscript;
        }
        $latestAudioPath = $savedAudioRel !== '' ? $savedAudioRel : ($briefing['audio_path'] ?? null);

        $stmtUp = $this->pdo->prepare("
            UPDATE briefings
            SET conversation_json = ?,
                summary_json = ?,
                answers_json = ?,
                attachments_json = ?,
                progress_percent = ?,
                audio_path = ?,
                audio_transcript = ?,
                status = CASE WHEN status = 'draft' THEN 'sent' ELSE status END
            WHERE id = ?
        ");
        $stmtUp->execute([
            json_encode($conversation, JSON_UNESCAPED_UNICODE),
            json_encode($newSummaryState, JSON_UNESCAPED_UNICODE),
            json_encode($updatedTopics, JSON_UNESCAPED_UNICODE),
            json_encode($allAttachments, JSON_UNESCAPED_UNICODE),
            $progress,
            $latestAudioPath,
            $combinedTranscript !== '' ? $combinedTranscript : null,
            (int)$briefing['id']
        ]);

        return [
            'success'           => true,
            'user_message'      => $userMsgEntry ?? null,
            'assistant_message' => $assistantMsgEntry,
            'progress_percent'  => $progress,
            'ready_to_finish'   => $readyToFinish,
            'summary'           => $newSummaryState,
            'attachments'       => $allAttachments
        ];
    }

    /**
     * Finaliza a Entrevista Fluida quando o cliente confirma o Resumo, salva tudo e gera o Dossiê Estratégico do Projeto!
     */
    public function finalizeConversationalBriefing(string $token, string $extraFinalNote = ''): array {
        $stmt = $this->pdo->prepare("
            SELECT b.*, p.client_id, p.name as project_name, c.name as client_name
            FROM briefings b
            JOIN projects p ON p.id = b.project_id
            JOIN clients c ON c.id = p.client_id
            WHERE b.unique_token = ?
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $briefing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$briefing) {
            throw new Exception('Briefing não encontrado.');
        }

        $summaryState = !empty($briefing['summary_json']) ? (json_decode($briefing['summary_json'], true) ?: []) : [];
        $topics = is_array($summaryState['topics'] ?? null) ? $summaryState['topics'] : [];
        if (trim($extraFinalNote) !== '') {
            $topics['Observações finais do cliente'] = trim($extraFinalNote);
            $summaryState['topics'] = $topics;
        }

        // Caso o cliente tenha enviado respostas e finalize direto, garantir answers_json populado
        if (empty($topics) && !empty($briefing['conversation_json'])) {
            $conv = json_decode($briefing['conversation_json'], true) ?: [];
            $rawUserMsgs = [];
            foreach ($conv as $m) {
                if (($m['role'] ?? '') === 'user') {
                    $rawUserMsgs[] = trim(($m['text'] ?? '') . ' ' . ($m['transcript'] ?? ''));
                }
            }
            if (!empty($rawUserMsgs)) {
                $topics['Relato do Cliente na Entrevista'] = implode("\n\n", array_filter($rawUserMsgs));
                $summaryState['topics'] = $topics;
            }
        }

        $answersJson = json_encode($topics, JSON_UNESCAPED_UNICODE);
        $summaryJson = json_encode($summaryState, JSON_UNESCAPED_UNICODE);

        $this->pdo->prepare("
            UPDATE briefings
            SET answers_json = ?, summary_json = ?, progress_percent = 100, status = 'completed', completed_at = NOW()
            WHERE id = ?
        ")->execute([$answersJson, $summaryJson, (int)$briefing['id']]);

        // Sincronizar briefing_answers para compatibilidade com módulos legados/PDF
        try {
            $this->pdo->prepare("DELETE FROM briefing_answers WHERE briefing_id = ?")->execute([(int)$briefing['id']]);
            $stInsA = $this->pdo->prepare("INSERT INTO briefing_answers (briefing_id, field_key, value) VALUES (?, ?, ?)");
            foreach ($topics as $k => $v) {
                $valStr = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v;
                if (trim($valStr) !== '') {
                    $stInsA->execute([(int)$briefing['id'], substr((string)$k, 0, 180), $valStr]);
                }
            }
        } catch (Throwable $eSync) {}

        // Sintetizar automaticamente o Dossiê Estratégico deste Projeto (ai_project_brains)
        $brainGenerated = false;
        try {
            $this->synthesizeProjectBrain((int)$briefing['project_id'], (int)$briefing['id']);
            $brainGenerated = true;
        } catch (Throwable $eBrain) {
            error_log('ProjectBrain synthesis warning: ' . $eBrain->getMessage());
        }

        return [
            'success'         => true,
            'brain_generated' => $brainGenerated,
            'briefing'        => $briefing
        ];
    }

    /**
     * Retorna o Dossiê Estratégico IA completo de um PROJETO + cálculo de prontidão
     */
    public function getProjectBrainPackage(int $projectId): array {
        $stmtP = $this->pdo->prepare("
            SELECT p.id, p.client_id, p.name, p.project_type, p.domain, p.main_url, p.description,
                   c.name as client_name, c.email as client_email, c.phone as client_phone, c.mobile_phone as client_mobile
            FROM projects p
            JOIN clients c ON c.id = p.client_id
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmtP->execute([$projectId]);
        $project = $stmtP->fetch(PDO::FETCH_ASSOC);
        if (!$project) {
            throw new Exception('Projeto não encontrado.');
        }

        $clientId = (int)$project['client_id'];
        $this->getProjectVaultDir($clientId, $projectId, 'brand');

        $stmtB = $this->pdo->prepare("SELECT * FROM ai_project_brains WHERE project_id = ? LIMIT 1");
        $stmtB->execute([$projectId]);
        $brain = $stmtB->fetch(PDO::FETCH_ASSOC) ?: null;

        $readinessScore = 0;
        if ($brain) {
            $brain['personas'] = json_decode($brain['personas_json'] ?? '[]', true) ?: [];
            $brain['strategic_hooks'] = json_decode($brain['strategic_hooks_json'] ?? '{}', true) ?: [];
            $brain['value_proposition'] = $brain['value_proposition'] ?: ($brain['unique_value_prop'] ?? '');
            if (empty($brain['color_palette_json'])) {
                $pal = array_values(array_filter([
                    $brain['primary_color'] ?? '',
                    $brain['secondary_color'] ?? '',
                    $brain['accent_color'] ?? ''
                ]));
                $brain['color_palette_json'] = $pal;
            } else {
                $brain['color_palette_json'] = json_decode($brain['color_palette_json'], true) ?: [];
            }
            $brain['competitors_json'] = !empty($brain['competitors_json']) ? (json_decode($brain['competitors_json'], true) ?: []) : [];
            $brain['dos_and_donts_json'] = !empty($brain['dos_and_donts_json']) ? (json_decode($brain['dos_and_donts_json'], true) ?: ['dos' => [], 'donts' => []]) : ['dos' => [], 'donts' => []];
            $brain['logo_url'] = !empty($brain['logo_path']) ? $this->resolvePublicUrl($brain['logo_path']) : '';

            $checks = [
                !empty($brain['niche']),
                !empty($brain['target_audience']),
                !empty($brain['value_proposition']),
                !empty($brain['tone_of_voice']),
                !empty($brain['scope_summary']),
                !empty($brain['personas'])
            ];
            $filled = count(array_filter($checks));
            $readinessScore = (int)round(($filled / count($checks)) * 100);
        }

        $stmtBr = $this->pdo->prepare("
            SELECT b.id, b.project_id, b.template_id, b.interview_goal, b.agent_instructions, b.progress_percent,
                   b.status, b.unique_token, b.audio_path, b.audio_transcript, b.created_at, b.completed_at,
                   t.title as template_title
            FROM briefings b
            LEFT JOIN briefing_templates t ON t.id = b.template_id
            WHERE b.project_id = ?
            ORDER BY b.id DESC
        ");
        $stmtBr->execute([$projectId]);
        $briefings = $stmtBr->fetchAll(PDO::FETCH_ASSOC);
        foreach ($briefings as &$br) {
            $br['public_url'] = !empty($br['unique_token'])
                ? ($this->getBaseAppUrl() . '/briefing_publico.php?token=' . urlencode($br['unique_token']))
                : '';
            $br['audio_url'] = !empty($br['audio_path']) ? $this->resolvePublicUrl($br['audio_path']) : '';
        }

        return [
            'project'         => $project,
            'brain'           => $brain,
            'readiness_score' => $readinessScore,
            'briefings'       => $briefings,
            'goals_catalog'   => self::getBriefingGoalsCatalog(),
            'vault_rel_dir'   => "uploads/agency360/clients/{$clientId}/projects/{$projectId}/"
        ];
    }

    /**
     * Dispara o link de um Briefing existente do Projeto por WhatsApp e/ou E-mail
     */
    public function sendExistingBriefingLink(int $briefingId, array $options = []): array {
        $stmt = $this->pdo->prepare("
            SELECT b.*, p.name as project_name, p.client_id,
                   c.name as client_name, c.email as client_email, c.phone as client_phone, c.mobile_phone as client_mobile,
                   t.title as template_title
            FROM briefings b
            JOIN projects p ON p.id = b.project_id
            JOIN clients c ON c.id = p.client_id
            LEFT JOIN briefing_templates t ON t.id = b.template_id
            WHERE b.id = ?
            LIMIT 1
        ");
        $stmt->execute([$briefingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new Exception('Briefing não encontrado.');
        }

        $token = $row['unique_token'] ?? '';
        if ($token === '') {
            $token = bin2hex(random_bytes(32));
        }
        $this->pdo->prepare("UPDATE briefings SET unique_token = ?, status = CASE WHEN status = 'draft' THEN 'sent' ELSE status END WHERE id = ?")
            ->execute([$token, $briefingId]);

        $snap = !empty($row['template_snapshot']) ? (json_decode($row['template_snapshot'], true) ?: []) : [];
        $link = $this->getBaseAppUrl() . '/briefing_publico.php?token=' . urlencode($token);
        $firstName = explode(' ', trim($row['client_name'] ?? 'Cliente'))[0];
        $projName = $row['project_name'] ?? 'seu projeto';
        $tplTitle = $snap['template_name'] ?? ($row['template_title'] ?? 'Briefing Inteligente');

        $whatsappSent = false;
        $emailSent = false;
        $errors = [];

        if (!empty($options['send_whatsapp'])) {
            $phone = trim((string)($options['phone'] ?? ($row['client_mobile'] ?: ($row['client_phone'] ?? ''))));
            if ($phone === '') {
                $errors[] = 'Cliente sem telefone cadastrado para WhatsApp.';
            } else {
                try {
                    $wa = WhatsAppService::getInstance($this->pdo);
                    $msg = !empty($options['custom_message'])
                        ? $options['custom_message']
                        : "Olá, *{$firstName}*! Tudo bem? 🚀\n\n"
                        . "Para iniciarmos com tudo o projeto *{$projName}* aqui na *3 Pixel Design*, nosso Consultor IA preparou um *bate-papo rápido de Briefing* exclusivo para você.\n\n"
                        . "💬 *É igual conversar no WhatsApp:* uma pergunta por vez, e você pode responder digitando, *gravando áudio* ou anexando sua logo e referências!\n\n"
                        . "Acesse aqui para começar:\n{$link}";
                    $wa->sendMessage($phone, $msg);
                    $whatsappSent = true;
                } catch (Throwable $eWa) {
                    $errors[] = 'WhatsApp: ' . $eWa->getMessage();
                }
            }
        }

        if (!empty($options['send_email'])) {
            $email = trim((string)($options['email'] ?? ($row['client_email'] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'E-mail inválido ou não cadastrado.';
            } else {
                try {
                    $mailer = new MailSender();
                    $html = $this->buildBriefingInviteEmailHtml($row['client_name'], $projName, $tplTitle, $link);
                    $resMail = $mailer->send([
                        'to'      => [$email],
                        'subject' => "Bate-papo de Briefing: {$projName} — 3 Pixel Design",
                        'html'    => $html,
                        'text'    => "Olá {$firstName}! Participe do bate-papo rápido de briefing do projeto '{$projName}' (por texto ou áudio) no link: {$link}"
                    ]);
                    if (!empty($resMail['success'])) {
                        $emailSent = true;
                    } else {
                        $errors[] = 'E-mail: ' . ($resMail['error'] ?? 'Falha SMTP');
                    }
                } catch (Throwable $eEm) {
                    $errors[] = 'E-mail: ' . $eEm->getMessage();
                }
            }
        }

        return [
            'briefing_url'  => $link,
            'whatsapp_sent' => $whatsappSent,
            'email_sent'    => $emailSent,
            'warnings'      => $errors
        ];
    }

    /**
     * Sintetiza e salva o Dossiê Estratégico IA específico do PROJETO (ai_project_brains)
     */
    public function synthesizeProjectBrain(int $projectId, ?int $briefingId = null): array {
        $stmtP = $this->pdo->prepare("
            SELECT p.*, c.name as client_name
            FROM projects p
            JOIN clients c ON c.id = p.client_id
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmtP->execute([$projectId]);
        $project = $stmtP->fetch(PDO::FETCH_ASSOC);
        if (!$project) {
            throw new Exception('Projeto não encontrado.');
        }

        $clientId = (int)$project['client_id'];

        $contextBlocks = [];
        $contextBlocks[] = "DADOS DO PROJETO:\n"
            . "- Nome do Projeto: {$project['name']}\n"
            . "- Tipo de Projeto: " . ($project['project_type'] ?? 'WEBSITE') . "\n"
            . "- Cliente: {$project['client_name']}\n"
            . (!empty($project['domain']) ? "- Domínio: {$project['domain']}\n" : "")
            . (!empty($project['description']) ? "- Descrição inicial: {$project['description']}\n" : "");

        $stBr = $this->pdo->prepare("
            SELECT * FROM briefings
            WHERE project_id = ?
            ORDER BY (id = ?) DESC, completed_at DESC, id DESC
        ");
        $stBr->execute([$projectId, (int)$briefingId]);
        $briefings = $stBr->fetchAll(PDO::FETCH_ASSOC);

        foreach ($briefings as $br) {
            $snap = json_decode($br['template_snapshot'] ?? '{}', true) ?: [];
            $titleBr = $snap['template_name'] ?? 'Briefing';
            if (!empty($br['agent_instructions'])) {
                $contextBlocks[] = "INSTRUÇÕES DO GESTOR NESTE PROJETO:\n" . $br['agent_instructions'];
            }
            $ans = json_decode($br['answers_json'] ?? '{}', true) ?: [];
            if (!empty($ans)) {
                $lines = ["SÍNTESE DO BRIEFING ({$titleBr}):"];
                foreach ($ans as $k => $v) {
                    $valStr = is_array($v) ? implode(', ', $v) : (string)$v;
                    if (trim($valStr) !== '') $lines[] = "- {$k}: {$valStr}";
                }
                $contextBlocks[] = implode("\n", $lines);
            }
            if (!empty($br['conversation_json'])) {
                $conv = json_decode($br['conversation_json'], true) ?: [];
                $convLines = [];
                foreach ($conv as $m) {
                    $who = ($m['role'] ?? '') === 'assistant' ? 'Consultor' : 'Cliente';
                    $t = trim(($m['text'] ?? '') . (!empty($m['transcript']) ? ' [Áudio: ' . $m['transcript'] . ']' : ''));
                    if ($t !== '') $convLines[] = "{$who}: {$t}";
                }
                if (!empty($convLines)) {
                    $contextBlocks[] = "TRANSCRIÇÃO COMPLETA DA CONVERSA COM O CLIENTE:\n" . implode("\n", $convLines);
                }
            } elseif (!empty($br['audio_transcript'])) {
                $contextBlocks[] = "TRANSCRIÇÃO DE ÁUDIO DO CLIENTE:\n" . $br['audio_transcript'];
            }
        }

        // Se houver Raio-X (Módulo 1) para este cliente ou domínio, aproveita também como insumo!
        try {
            $stAu = $this->pdo->prepare("SELECT url, overall_score, ai_diagnosis_json FROM ai_site_audits WHERE client_id = ? ORDER BY id DESC LIMIT 1");
            $stAu->execute([$clientId]);
            $audit = $stAu->fetch(PDO::FETCH_ASSOC);
            if ($audit && !empty($audit['ai_diagnosis_json'])) {
                $diag = json_decode($audit['ai_diagnosis_json'], true) ?: [];
                if (!empty($diag['executive_summary'])) {
                    $contextBlocks[] = "DIAGNÓSTICO PRÉVIO DO SITE ATUAL ({$audit['url']} - Nota {$audit['overall_score']}/100):\n" . $diag['executive_summary'];
                }
            }
        } catch (Throwable $eAu) {}

        $stCur = $this->pdo->prepare("SELECT * FROM ai_project_brains WHERE project_id = ? LIMIT 1");
        $stCur->execute([$projectId]);
        $currentBrain = $stCur->fetch(PDO::FETCH_ASSOC) ?: [];

        $agent = $this->engine->getAgent('brand_strategist');
        $systemPrompt = $agent['system_prompt'] ?? 'Você é o Estrategista Sênior de Projetos 360 da 3 Pixel Design.';
        $fullContext = implode("\n\n---\n\n", $contextBlocks);

        $userPrompt = "
Analise toda a entrevista de briefing e informações abaixo EXCLUSIVAS do projeto '{$project['name']}' (Tipo: {$project['project_type']}) do cliente '{$project['client_name']}' e gere o DOSSIÊ ESTRATÉGICO COMPLETO DESTE PROJETO.

CONTEXTO COLETADO:
{$fullContext}

RETORNE APENAS UM JSON VÁLIDO NESTE FORMATO EXATO:
{
  \"niche\": \"Nicho/segmento específico deste projeto\",
  \"target_audience\": \"Perfil detalhado do público comprador ideal, dores, desejos e comportamento\",
  \"pains_and_desires\": \"Dores urgentes e desejos de compra do cliente final\",
  \"value_proposition\": \"Proposta única de valor, promessa central e diferenciais competitivos\",
  \"tone_of_voice\": \"Tom de voz ideal para os textos, peças e atendimento\",
  \"brand_positioning\": \"Posicionamento de mercado e diretriz criativa/visual para o time de criação\",
  \"primary_color\": \"#2563EB\",
  \"secondary_color\": \"#0F172A\",
  \"accent_color\": \"#10B981\",
  \"color_palette\": [\"#2563EB\", \"#0F172A\", \"#10B981\"],
  \"typography\": \"Sugestão de par tipográfico Google Fonts (Título + Corpo)\",
  \"scope_summary\": \"Resumo executivo claro do escopo, seções/entregáveis prioritários, metas e CTAs recomendados\",
  \"competitors\": [\"Concorrente ou referência citada 1\", \"Referência 2\"],
  \"dos_and_donts\": {
    \"dos\": [\"Diretriz obrigatória 1\", \"Diretriz obrigatória 2\"],
    \"donts\": [\"O que evitar 1\", \"O que evitar 2\"]
  },
  \"personas\": [
    {
      \"name\": \"Nome da Persona 1\",
      \"profile\": \"Quem é e momento de compra\",
      \"pain\": \"Dor principal que busca resolver\",
      \"desire\": \"Resultado que deseja alcançar\",
      \"objection\": \"Principal objeção e como quebrar\"
    },
    {
      \"name\": \"Nome da Persona 2\",
      \"profile\": \"Quem é e momento de compra\",
      \"pain\": \"Dor principal que busca resolver\",
      \"desire\": \"Resultado que deseja alcançar\",
      \"objection\": \"Principal objeção e como quebrar\"
    }
  ],
  \"strategic_hooks\": {
    \"main_headline\": \"Headline magnética sugerida para este projeto\",
    \"cta_text\": \"Texto ideal de botão / chamada para ação\"
  }
}
";

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, [
            'provider'    => $agent['provider'] ?? 'gemini',
            'model'       => $agent['model'] ?? 'gemini-flash-latest',
            'temperature' => 0.5,
            'max_tokens'  => 8192,
            'json_mode'   => true,
            'agent_slug'  => 'brand_strategist'
        ]);

        if (!$llmRes['success'] || empty($llmRes['content'])) {
            throw new Exception('Falha ao gerar Dossiê do Projeto: ' . ($llmRes['error'] ?? 'Sem resposta da IA'));
        }

        $parsed = json_decode($this->extractJson($llmRes['content']), true);
        if (!is_array($parsed) || empty($parsed['niche'])) {
            throw new Exception('A IA retornou dados incompletos para o Dossiê do Projeto.');
        }

        $pHex = $this->sanitizeHex($parsed['primary_color'] ?? '', $currentBrain['primary_color'] ?? '#2563EB');
        $sHex = $this->sanitizeHex($parsed['secondary_color'] ?? '', $currentBrain['secondary_color'] ?? '#0F172A');
        $aHex = $this->sanitizeHex($parsed['accent_color'] ?? '', $currentBrain['accent_color'] ?? '#10B981');
        $palette = is_array($parsed['color_palette'] ?? null) && !empty($parsed['color_palette'])
            ? $parsed['color_palette']
            : [$pHex, $sHex, $aHex];
        $valProp = trim((string)($parsed['value_proposition'] ?? ($parsed['unique_value_prop'] ?? '')));

        $stmtSave = $this->pdo->prepare("
            INSERT INTO ai_project_brains (
                project_id, client_id, status, niche, target_audience, personas_json,
                pains_and_desires, unique_value_prop, value_proposition, tone_of_voice, brand_positioning,
                primary_color, secondary_color, accent_color, color_palette_json, typography,
                scope_summary, competitors_json, dos_and_donts_json, strategic_hooks_json
            ) VALUES (?, ?, 'ai_generated', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                status = 'ai_generated',
                niche = VALUES(niche),
                target_audience = VALUES(target_audience),
                personas_json = VALUES(personas_json),
                pains_and_desires = VALUES(pains_and_desires),
                unique_value_prop = VALUES(unique_value_prop),
                value_proposition = VALUES(value_proposition),
                tone_of_voice = VALUES(tone_of_voice),
                brand_positioning = VALUES(brand_positioning),
                primary_color = VALUES(primary_color),
                secondary_color = VALUES(secondary_color),
                accent_color = VALUES(accent_color),
                color_palette_json = VALUES(color_palette_json),
                typography = VALUES(typography),
                scope_summary = VALUES(scope_summary),
                competitors_json = VALUES(competitors_json),
                dos_and_donts_json = VALUES(dos_and_donts_json),
                strategic_hooks_json = VALUES(strategic_hooks_json)
        ");

        $stmtSave->execute([
            $projectId,
            $clientId,
            $parsed['niche'] ?? '',
            $parsed['target_audience'] ?? '',
            json_encode($parsed['personas'] ?? [], JSON_UNESCAPED_UNICODE),
            $parsed['pains_and_desires'] ?? '',
            $valProp,
            $valProp,
            $parsed['tone_of_voice'] ?? '',
            $parsed['brand_positioning'] ?? '',
            $pHex, $sHex, $aHex,
            json_encode($palette, JSON_UNESCAPED_UNICODE),
            $parsed['typography'] ?? 'Plus Jakarta Sans + Inter',
            $parsed['scope_summary'] ?? '',
            json_encode($parsed['competitors'] ?? [], JSON_UNESCAPED_UNICODE),
            json_encode($parsed['dos_and_donts'] ?? ['dos' => [], 'donts' => []], JSON_UNESCAPED_UNICODE),
            json_encode($parsed['strategic_hooks'] ?? [], JSON_UNESCAPED_UNICODE)
        ]);

        try {
            $projDir = $this->getProjectVaultDir($clientId, $projectId, 'brand');
            @file_put_contents($projDir . '/dossie_projeto.json', json_encode($parsed, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (Throwable $e) {}

        if ($briefingId) {
            try {
                if (file_exists(__DIR__ . '/AIProjectService.php')) {
                    require_once __DIR__ . '/AIProjectService.php';
                    $arch = new AIProjectService($this->pdo);
                    @$arch->processBriefing($briefingId);
                }
            } catch (Throwable $e) {}
        }

        return $this->getProjectBrainPackage($projectId);
    }

    /**
     * Salva edições manuais e validação do Dossiê feitas na Aba Briefing do Projeto
     */
    public function saveProjectBrainManual(int $projectId, array $data): array {
        $stP = $this->pdo->prepare("SELECT client_id FROM projects WHERE id = ? LIMIT 1");
        $stP->execute([$projectId]);
        $clientId = (int)$stP->fetchColumn();
        if ($clientId <= 0) throw new Exception('Projeto inválido.');

        $palette = is_array($data['color_palette'] ?? null) ? array_values(array_filter($data['color_palette'])) : [];
        $pHex = $this->sanitizeHex($palette[0] ?? ($data['primary_color'] ?? ''), '#2563EB');
        $sHex = $this->sanitizeHex($palette[1] ?? ($data['secondary_color'] ?? ''), '#0F172A');
        $aHex = $this->sanitizeHex($palette[2] ?? ($data['accent_color'] ?? ''), '#10B981');
        if (empty($palette)) $palette = [$pHex, $sHex, $aHex];

        $valProp = trim((string)($data['value_proposition'] ?? ($data['unique_value_prop'] ?? '')));
        $status = in_array(($data['status'] ?? 'approved'), ['draft', 'awaiting_client', 'ai_generated', 'approved'], true)
            ? $data['status']
            : 'approved';

        $stmt = $this->pdo->prepare("
            INSERT INTO ai_project_brains (
                project_id, client_id, status, niche, target_audience,
                unique_value_prop, value_proposition, tone_of_voice, brand_positioning,
                primary_color, secondary_color, accent_color, color_palette_json,
                scope_summary, competitors_json, dos_and_donts_json, personas_json
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                status = VALUES(status),
                niche = VALUES(niche),
                target_audience = VALUES(target_audience),
                unique_value_prop = VALUES(unique_value_prop),
                value_proposition = VALUES(value_proposition),
                tone_of_voice = VALUES(tone_of_voice),
                brand_positioning = VALUES(brand_positioning),
                primary_color = VALUES(primary_color),
                secondary_color = VALUES(secondary_color),
                accent_color = VALUES(accent_color),
                color_palette_json = VALUES(color_palette_json),
                scope_summary = VALUES(scope_summary),
                competitors_json = VALUES(competitors_json),
                dos_and_donts_json = VALUES(dos_and_donts_json),
                personas_json = VALUES(personas_json)
        ");

        $stmt->execute([
            $projectId,
            $clientId,
            $status,
            trim((string)($data['niche'] ?? '')),
            trim((string)($data['target_audience'] ?? '')),
            $valProp,
            $valProp,
            trim((string)($data['tone_of_voice'] ?? '')),
            trim((string)($data['brand_positioning'] ?? '')),
            $pHex,
            $sHex,
            $aHex,
            json_encode($palette, JSON_UNESCAPED_UNICODE),
            trim((string)($data['scope_summary'] ?? '')),
            json_encode($data['competitors'] ?? [], JSON_UNESCAPED_UNICODE),
            json_encode($data['dos_and_donts'] ?? ['dos' => [], 'donts' => []], JSON_UNESCAPED_UNICODE),
            json_encode($data['personas'] ?? [], JSON_UNESCAPED_UNICODE)
        ]);

        return $this->getProjectBrainPackage($projectId);
    }

    /**
     * Upload da Logo específica do Projeto
     */
    public function uploadProjectLogo(int $projectId, array $file): array {
        $stP = $this->pdo->prepare("SELECT client_id FROM projects WHERE id = ? LIMIT 1");
        $stP->execute([$projectId]);
        $clientId = (int)$stP->fetchColumn();
        if ($clientId <= 0) throw new Exception('Projeto inválido.');

        if (empty($file['tmp_name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new Exception('Selecione um arquivo de imagem válido.');
        }
        if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
            throw new Exception('A logo deve ter no máximo 5MB.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        $allowed = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/svg+xml' => 'svg'];
        if (!isset($allowed[$mime])) {
            throw new Exception('Envie PNG, JPG, WebP ou SVG.');
        }

        $dir = $this->getProjectVaultDir($clientId, $projectId, 'brand');
        $filename = 'logo_projeto_' . time() . '.' . $allowed[$mime];
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $filename)) {
            throw new Exception('Falha ao salvar logo no cofre do projeto.');
        }

        $relPath = "uploads/agency360/clients/{$clientId}/projects/{$projectId}/brand/{$filename}";
        $this->pdo->prepare("
            INSERT INTO ai_project_brains (project_id, client_id, logo_path)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE logo_path = VALUES(logo_path)
        ")->execute([$projectId, $clientId, $relPath]);

        return ['success' => true, 'logo_path' => $relPath, 'logo_url' => $this->resolvePublicUrl($relPath)];
    }

    public function resolveRecommendedTemplateId(string $projectType): int {
        $slugMap = [
            'WEBSITE'      => 'website-corporativo',
            'LANDING_PAGE' => 'landing-page',
            'ECOMMERCE'    => 'e-commerce',
            'SOCIAL_MEDIA' => 'social-media-conteudo',
            'ADS_TRAFEGO'  => 'trafego-pago-ads',
            'GRAFICO'      => 'identidade-visual'
        ];
        $targetSlug = $slugMap[strtoupper($projectType)] ?? 'website-corporativo';

        try {
            $st = $this->pdo->prepare("SELECT id FROM briefing_templates WHERE slug = ? AND is_active = 1 LIMIT 1");
            $st->execute([$targetSlug]);
            $id = (int)$st->fetchColumn();
            if ($id > 0) return $id;

            $stAny = $this->pdo->query("SELECT id FROM briefing_templates WHERE is_active = 1 ORDER BY id ASC LIMIT 1");
            return (int)($stAny ? $stAny->fetchColumn() : 0);
        } catch (Throwable $e) {
            return 0;
        }
    }

    private function buildOpeningAgentMessage(string $firstName, string $projectName, string $goalKey, string $agentInstructions = ''): string {
        $openers = [
            'WEBSITE'      => "Para começarmos da melhor forma: me conta com suas palavras **o que sua empresa faz hoje, quais são seus principais serviços/produtos e onde vocês atuam**?",
            'LANDING_PAGE' => "Para criarmos uma página campeã de conversão: **qual é exatamente o produto ou serviço que vamos vender/divulgar nesta Landing Page e qual a principal promessa dele**?",
            'ECOMMERCE'    => "Para estruturarmos sua loja virtual sob medida: **quais produtos vocês vão vender no e-commerce, qual a faixa de preço média e se vendem para varejo, atacado ou ambos**?",
            'SOCIAL_MEDIA' => "Para alinharmos a estratégia das suas redes sociais: **qual é o @ do seu perfil hoje, quais serviços/produtos você mais quer vender através dos conteúdos e qual seu maior objetivo com as redes**?",
            'ADS_TRAFEGO'  => "Para montarmos campanhas certeiras de tráfego pago: **qual é o serviço ou produto nº 1 que queremos vender nos anúncios agora e qual o ticket médio aproximado dele**?",
            'GRAFICO'      => "Para criarmos uma identidade visual marcante: **me conta um pouco sobre sua empresa, o que vocês fazem e qual sensação/posicionamento você quer transmitir para quem vê sua marca**?",
            'REVISTA'      => "Para alinharmos seu projeto editorial: **qual é o objetivo principal desta publicação, para quem ela será entregue e quantas páginas ou seções você imagina**?",
            'OUTRO'        => "Para começarmos: **me conta com suas palavras sobre sua empresa e o que você espera alcançar com este projeto**?"
        ];
        $question = $openers[$goalKey] ?? $openers['OUTRO'];

        return "Olá, **{$firstName}**! Seja muito bem-vindo(a)! 👋\n\n"
             . "Sou o consultor estratégico da **3 Pixel Design** responsável pelo briefing do projeto **{$projectName}**. Vamos bater um papo rápido e fluido — sem formulários chatos! Você pode responder digitando, **gravando áudio no microfone** abaixo ou anexando sua logo e referências.\n\n"
             . $question;
    }

    private function buildBriefingInviteEmailHtml(string $clientName, string $projectName, string $tplTitle, string $link): string {
        $safeClient = htmlspecialchars($clientName);
        $safeProj = htmlspecialchars($projectName);
        $safeTpl = htmlspecialchars($tplTitle);
        return "
<!DOCTYPE html>
<html lang='pt-BR'>
<head><meta charset='UTF-8'></head>
<body style='margin:0; padding:24px 12px; background:#f1f5f9; font-family:Arial, Helvetica, sans-serif;'>
    <table width='100%' cellpadding='0' cellspacing='0' style='max-width:600px; margin:0 auto; background:#ffffff; border-radius:18px; overflow:hidden; box-shadow:0 8px 30px rgba(15,23,42,0.08);'>
        <tr>
            <td style='background:linear-gradient(135deg,#0f172a,#2563eb); padding:28px 32px; color:#ffffff;'>
                <div style='font-size:11px; text-transform:uppercase; letter-spacing:1.5px; color:#bfdbfe; font-weight:700;'>3 Pixel Design • Entrevista Inteligente de Projeto</div>
                <h1 style='margin:8px 0 0; font-size:22px; color:#ffffff;'>{$safeProj}</h1>
            </td>
        </tr>
        <tr>
            <td style='padding:28px 32px; color:#334155; font-size:15px; line-height:1.65;'>
                <p style='margin:0 0 14px;'>Olá, <strong>{$safeClient}</strong>!</p>
                <p style='margin:0 0 20px;'>Preparamos um bate-papo interativo (<strong>{$safeTpl}</strong>) para entendermos cada detalhe do seu projeto <strong>{$safeProj}</strong> de forma leve e personalizada.</p>
                <div style='background:#eff6ff; border:1px solid #bfdbfe; border-radius:12px; padding:14px 16px; margin-bottom:24px; font-size:13px; color:#1e3a8a;'>
                    💬 <strong>Igual conversar no WhatsApp:</strong> nosso consultor faz uma pergunta por vez de acordo com as suas respostas — e você pode responder digitando, <strong>gravando áudio</strong> ou enviando sua logo e referências!
                </div>
                <div style='text-align:center; margin:26px 0 12px;'>
                    <a href='{$link}' target='_blank' style='display:inline-block; background:#2563eb; color:#ffffff; text-decoration:none; font-weight:700; font-size:15px; padding:14px 30px; border-radius:12px;'>
                        Iniciar Bate-Papo do Briefing →
                    </a>
                </div>
                <p style='text-align:center; margin:0; font-size:12px; color:#94a3b8;'>{$link}</p>
            </td>
        </tr>
    </table>
</body>
</html>";
    }

    private function sanitizeHex(string $hex, string $fallback): string {
        $hex = trim($hex);
        return preg_match('/^#[0-9a-fA-F]{6}$/', $hex) ? strtoupper($hex) : $fallback;
    }

    public function getBaseAppUrl(): string {
        $config = @include __DIR__ . '/../config/config.php';
        $baseUrl = rtrim((string)($config['app']['url'] ?? ''), '/');
        if ($baseUrl === '' && !empty($_SERVER['HTTP_HOST'])) {
            $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
            $baseUrl = "{$proto}://{$_SERVER['HTTP_HOST']}{$scriptDir}";
        }
        return rtrim($baseUrl ?: 'https://painel.3pixeldesign.com.br', '/');
    }

    public function resolvePublicUrl(string $relPath): string {
        if ($relPath === '') return '';
        if (preg_match('#^https?://#i', $relPath)) return $relPath;
        return $this->getBaseAppUrl() . '/' . ltrim($relPath, '/');
    }

    private function extractJson(string $text): string {
        $text = trim($text);
        if (preg_match('/```json\s*(.*?)\s*```/is', $text, $matches)) return $matches[1];
        if (preg_match('/\{.*\}/s', $text, $matches)) return $matches[0];
        return $text;
    }
}
