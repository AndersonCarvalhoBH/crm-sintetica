<?php
/**
 * scripts/db_seed.php — Seed idempotente da marca SINTETICA Solutions e comunicação
 */
declare(strict_types=1);

$host = getenv('DEPLOY_DB_HOST') ?: '';
$port = getenv('DEPLOY_DB_PORT') ?: '3306';
$db   = getenv('DEPLOY_DB_NAME') ?: '';
$user = getenv('DEPLOY_DB_USER') ?: '';
$pass = getenv('DEPLOY_DB_PASS') ?: '';

if (!$host || !$db || !$user) {
    fwrite(STDERR, "[SEED] Erro: variáveis DEPLOY_DB_* não configuradas.\n");
    exit(1);
}

try {
    $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 20,
    ]);

    // 1. Configurações da marca SINTETICA em app_settings (idempotente)
    $settings = [
        'company_name'         => 'SINTETICA Solutions',
        'company_logo'         => 'assets/brand/sintetica-branco.svg',
        'company_email'        => 'contato@sinteticasolutions.com.br',
        'company_phone'        => '(31) 99990-6205',
        'company_website'      => 'https://www.sinteticasolutions.com.br',
        'company_city'         => 'Belo Horizonte',
        'company_state'        => 'MG',
        'company_footer_text'  => '© ' . date('Y') . ' SINTETICA Solutions. Todos os direitos reservados.',
        'sidebar_hidden_items' => json_encode(['agencia_360_auditor', 'agencia_360_social', 'hospedagem', 'planos']),
    ];

    $stSet = $pdo->prepare("INSERT INTO app_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
    foreach ($settings as $k => $v) {
        $stSet->execute([$k, $v]);
    }

    // 2. Layout Global de E-mail SINTETICA
    $headerHtml = '<div style="background:#000000;padding:32px 16px;font-family:\'Archivo\',Arial,Helvetica,sans-serif;color:#f4f4f5;"><div style="max-width:600px;margin:0 auto;background:#111114;border:1px solid #27272a;border-radius:16px;overflow:hidden;"><div style="background:linear-gradient(135deg,#0a0a0c 0%,#1b1027 60%,#3a2354 100%);padding:28px 32px;border-bottom:2px solid #a855f7;text-align:center;"><img src="https://www.sinteticasolutions.com.br/SINTETICA-BRANCO.svg" alt="SINTETICA Solutions" style="max-height:38px;width:auto;display:inline-block;"><p style="margin:8px 0 0;font-size:11px;letter-spacing:2px;text-transform:uppercase;color:#c084fc;font-weight:600;">Automation Studio</p></div><div style="padding:32px;color:#e4e4e7;font-size:15px;line-height:1.6;">';
    $footerHtml = '</div><div style="background:#0a0a0c;padding:22px 32px;border-top:1px solid #27272a;text-align:center;font-size:12px;color:#71717a;"><p style="margin:0 0 6px;color:#a1a1aa;font-weight:600;">SINTETICA Solutions &bull; Automation Studio</p><p style="margin:0 0 8px;">Belo Horizonte, MG &bull; contato@sinteticasolutions.com.br</p><p style="margin:0;"><a href="https://www.sinteticasolutions.com.br" style="color:#a855f7;text-decoration:none;">www.sinteticasolutions.com.br</a></p></div></div></div>';

    $stLay = $pdo->prepare("INSERT INTO email_layouts (layout_key, html_content) VALUES (?, ?) ON DUPLICATE KEY UPDATE html_content = VALUES(html_content)");
    $stLay->execute(['header', $headerHtml]);
    $stLay->execute(['footer', $footerHtml]);

    // 3. Eventos base
    $events = [
        ['lead.new_admin',        'Novo Lead Captado (Admin)',        'geral',      'Disparado para o time comercial quando um novo lead entra no funil.'],
        ['client.welcome',        'Boas-vindas ao Portal do Cliente', 'auth',       'Enviado ao cliente quando sua conta é ativada ou criada.'],
        ['client.password_reset', 'Redefinição de Senha',             'auth',       'Link seguro para o cliente criar ou redefinir sua senha.'],
        ['client.login_new',      'Alerta de Novo Acesso',            'auth',       'Notifica o cliente sobre login em um novo dispositivo.'],
        ['invoice.created',       'Nova Cobrança Gerada',             'financeiro', 'Enviada ao cliente assim que uma fatura é emitida.'],
        ['invoice.upcoming',      'Lembrete de Fatura a Vencer',      'financeiro', 'Aviso antecipado antes do vencimento da cobrança.'],
        ['invoice.due_today',     'Fatura Vence Hoje',                'financeiro', 'Lembrete no dia exato do vencimento da fatura.'],
        ['invoice.overdue',       'Fatura em Atraso',                 'financeiro', 'Notificação de cobrança vencida aguardando regularização.'],
        ['invoice.paid',          'Confirmação de Pagamento',         'financeiro', 'Recibo automático enviado após compensação do pagamento.'],
        ['subscription.created',  'Assinatura Ativada',               'financeiro', 'Confirmação de criação de assinatura recorrente.'],
        ['ticket.created',        'Chamado Aberto',                   'tickets',    'Confirmação de abertura de chamado de suporte.'],
        ['ticket.replied_by_staff','Chamado Respondido pela Equipe', 'tickets',    'Avisa o cliente quando a equipe responde ao chamado.'],
        ['ticket.closed',         'Chamado Concluído',                'tickets',    'Notifica o encerramento do chamado de atendimento.'],
        ['project.started',       'Projeto Iniciado',                 'projeto',    'Boas-vindas ao início de execução de um novo projeto.'],
        ['project.completed',     'Projeto Concluído',                'projeto',    'Comunicado oficial de entrega e conclusão do projeto.'],
    ];

    $stEv = $pdo->prepare("INSERT INTO email_events (code, name, category, description, is_active) VALUES (?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE name = VALUES(name), category = VALUES(category), description = VALUES(description)");
    foreach ($events as $ev) {
        $stEv->execute($ev);
    }

    // 4. Templates SINTETICA (INSERE apenas se não existir, preservando edições manuais em produção)
    $btn = 'display:inline-block;background:linear-gradient(135deg,#7c3aed,#a855f7);color:#ffffff;text-decoration:none;font-weight:700;font-size:14px;padding:12px 24px;border-radius:10px;';
    $box = 'background:#17171c;border:1px solid #27272a;border-radius:12px;padding:18px;margin:18px 0;';

    $templates = [
        ['lead_new_admin', 'Novo Lead (Admin)', 'email', 'geral', 'Novo Lead no CRM SINTETICA: {{lead_name}}', "<h2 style=\"margin:0 0 12px;color:#fff;\">Novo Lead Captado</h2><div style=\"$box\"><p style=\"margin:0 0 6px;\"><strong>Nome:</strong> {{lead_name}}</p><p style=\"margin:0 0 6px;\"><strong>E-mail:</strong> {{lead_email}}</p><p style=\"margin:0;\"><strong>Telefone:</strong> {{lead_phone}}</p></div>", ''],
        ['client_welcome', 'Boas-vindas ao Portal SINTETICA', 'email', 'auth', 'Bem-vindo(a) à SINTETICA Solutions, {{cliente.nome}}!', "<h2 style=\"margin:0 0 12px;color:#fff;\">Sua operação conectada começa aqui</h2><p>Olá, <strong>{{cliente.nome}}</strong>! Seu acesso ao Portal do Cliente SINTETICA está liberado.</p><p style=\"margin:24px 0;\"><a href=\"{{set_password_link}}\" style=\"$btn\">Definir Senha e Acessar Portal &rarr;</a></p>", ''],
        ['client_password_reset', 'Redefinição de Senha', 'email', 'auth', 'Redefinir senha — SINTETICA Solutions', "<h2 style=\"margin:0 0 12px;color:#fff;\">Solicitação de Nova Senha</h2><p>Olá, <strong>{{cliente.nome}}</strong>. Clique abaixo para criar uma nova senha:</p><p style=\"margin:24px 0;\"><a href=\"{{reset_link}}\" style=\"$btn\">Criar Nova Senha</a></p>", ''],
        ['client_login_new', 'Alerta de Novo Acesso', 'email', 'auth', 'Novo acesso detectado em sua conta SINTETICA', "<h2 style=\"margin:0 0 12px;color:#fff;\">Novo dispositivo conectado</h2><div style=\"$box\"><p style=\"margin:0;\">Detectamos um acesso em <strong style=\"color:#c084fc;\">{{data_login}}</strong>.</p></div>", ''],
        ['invoice_created', 'Nova Cobrança Gerada', 'email', 'financeiro', 'Nova fatura disponível (#{{fatura.numero}}) — SINTETICA', "<h2 style=\"margin:0 0 12px;color:#fff;\">Fatura Disponível</h2><div style=\"$box\"><p style=\"margin:0 0 6px;\"><strong>Descrição:</strong> {{fatura.descricao}}</p><p style=\"margin:0 0 6px;\"><strong>Valor:</strong> <span style=\"color:#c084fc;font-weight:700;\">{{fatura.valor}}</span></p><p style=\"margin:0;\"><strong>Vencimento:</strong> {{fatura.vencimento}}</p></div><p style=\"margin:24px 0;\"><a href=\"{{fatura.link}}\" style=\"$btn\">Pagar Fatura &rarr;</a></p>", ''],
        ['invoice_upcoming', 'Lembrete de Fatura a Vencer', 'email', 'financeiro', 'Lembrete: Fatura #{{fatura.numero}} vence em {{fatura.vencimento}}', "<h2 style=\"margin:0 0 12px;color:#fff;\">Lembrete de Vencimento</h2><div style=\"$box\"><p style=\"margin:0 0 6px;\"><strong>Fatura:</strong> #{{fatura.numero}}</p><p style=\"margin:0 0 6px;\"><strong>Valor:</strong> {{fatura.valor}}</p><p style=\"margin:0;\"><strong>Vencimento:</strong> {{fatura.vencimento}}</p></div><p style=\"margin:24px 0;\"><a href=\"{{fatura.link}}\" style=\"$btn\">Acessar Pagamento</a></p>", ''],
        ['invoice_due_today', 'Fatura Vence Hoje', 'email', 'financeiro', 'Sua fatura #{{fatura.numero}} vence hoje — SINTETICA', "<h2 style=\"margin:0 0 12px;color:#fff;\">Vencimento Hoje</h2><div style=\"$box\"><p style=\"margin:0 0 6px;\"><strong>Descrição:</strong> {{fatura.descricao}}</p><p style=\"margin:0;\"><strong>Valor:</strong> {{fatura.valor}}</p></div><p style=\"margin:24px 0;\"><a href=\"{{fatura.link}}\" style=\"$btn\">Pagar Agora</a></p>", ''],
        ['invoice_overdue', 'Fatura em Atraso', 'email', 'financeiro', 'Aviso de pendência: Fatura #{{fatura.numero}}', "<h2 style=\"margin:0 0 12px;color:#f87171;\">Fatura em Aberto</h2><div style=\"$box\"><p style=\"margin:0 0 6px;\"><strong>Fatura:</strong> #{{fatura.numero}}</p><p style=\"margin:0 0 6px;\"><strong>Valor:</strong> {{fatura.valor}}</p><p style=\"margin:0;\"><strong>Vencimento:</strong> {{fatura.vencimento}}</p></div><p style=\"margin:24px 0;\"><a href=\"{{fatura.link}}\" style=\"$btn\">Regularizar Pagamento</a></p>", ''],
        ['invoice_paid', 'Confirmação de Pagamento', 'email', 'financeiro', 'Pagamento confirmado! Fatura #{{fatura.numero}} — SINTETICA', "<h2 style=\"margin:0 0 12px;color:#34d399;\">Pagamento Confirmado</h2><div style=\"$box\"><p style=\"margin:0 0 6px;\"><strong>Fatura:</strong> #{{fatura.numero}}</p><p style=\"margin:0;\"><strong>Valor pago:</strong> {{fatura.valor}}</p></div>", ''],
        ['ticket_created', 'Chamado Aberto', 'email', 'tickets', 'Chamado #{{ticket.id}} aberto: {{ticket.assunto}}', "<h2 style=\"margin:0 0 12px;color:#fff;\">Chamado Registrado</h2><div style=\"$box\"><p style=\"margin:0 0 6px;\"><strong>Protocolo:</strong> #{{ticket.id}}</p><p style=\"margin:0;\"><strong>Assunto:</strong> {{ticket.assunto}}</p></div>", ''],
        ['ticket_replied_staff', 'Chamado Respondido pela Equipe', 'email', 'tickets', 'Nova resposta no Chamado #{{ticket.id}}', "<h2 style=\"margin:0 0 12px;color:#fff;\">Atualização no Chamado #{{ticket.id}}</h2><div style=\"$box\"><p style=\"margin:0;\">{{ticket.resposta}}</p></div>", ''],
        ['project_started', 'Projeto Iniciado', 'email', 'projeto', 'Projeto "{{projeto.nome}}" iniciado — SINTETICA', "<h2 style=\"margin:0 0 12px;color:#fff;\">Projeto em Execução</h2><p>Seu projeto <strong style=\"color:#c084fc;\">{{projeto.nome}}</strong> foi iniciado.</p>", ''],
        ['project_completed', 'Projeto Concluído', 'email', 'projeto', 'Projeto "{{projeto.nome}}" concluído! — SINTETICA', "<h2 style=\"margin:0 0 12px;color:#34d399;\">Projeto Concluído</h2><p>O projeto <strong style=\"color:#c084fc;\">{{projeto.nome}}</strong> foi finalizado com sucesso.</p>", ''],
        ['whatsapp_invoice_created', 'Nova Cobrança (WhatsApp)', 'whatsapp', 'financeiro', 'Nova Cobrança WhatsApp', '', "Olá, *{{cliente.nome}}*! 👋\n\nSua nova fatura da *SINTETICA Solutions* já está disponível:\n💰 *Valor:* {{fatura.valor}}\n📅 *Vencimento:* {{fatura.vencimento}}\n\nLink:\n{{fatura.link}}"],
        ['whatsapp_invoice_paid', 'Pagamento Confirmado (WhatsApp)', 'whatsapp', 'financeiro', 'Pagamento Confirmado WhatsApp', '', "✅ *Pagamento confirmado!*\n\nOlá, *{{cliente.nome}}*. Recebemos o pagamento da fatura *#{{fatura.numero}}* (*{{fatura.valor}}*). Obrigado! 🚀"],
    ];

    $tplIds = [];
    $stFindTpl = $pdo->prepare("SELECT id FROM email_templates WHERE template_key = ? LIMIT 1");
    $stInsTpl  = $pdo->prepare("INSERT INTO email_templates (template_key, name, channel, category, subject, body_html, body_text, whatsapp_text, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'published', NOW(), NOW())");
    foreach ($templates as [$key, $name, $ch, $cat, $subj, $html, $wpp]) {
        $stFindTpl->execute([$key]);
        $id = $stFindTpl->fetchColumn();
        if (!$id) {
            $txt = $ch === 'whatsapp' ? $wpp : trim(strip_tags($html));
            $stInsTpl->execute([$key, $name, $ch, $cat, $subj, $html, $txt, $wpp]);
            $id = $pdo->lastInsertId();
        }
        $tplIds[$key] = (int)$id;
    }

    // 5. Automações (idempotente)
    $autos = [
        ['lead.new_admin', 'lead_new_admin', '{"to":["admin"]}'],
        ['client.welcome', 'client_welcome', '{"to":["client"]}'],
        ['client.password_reset', 'client_password_reset', '{"to":["client"]}'],
        ['client.login_new', 'client_login_new', '{"to":["client"]}'],
        ['invoice.created', 'invoice_created', '{"to":["client"]}'],
        ['invoice.created', 'whatsapp_invoice_created', '{"to":["client"]}'],
        ['invoice.upcoming', 'invoice_upcoming', '{"to":["client"]}'],
        ['invoice.due_today', 'invoice_due_today', '{"to":["client"]}'],
        ['invoice.overdue', 'invoice_overdue', '{"to":["client"]}'],
        ['invoice.paid', 'invoice_paid', '{"to":["client"]}'],
        ['invoice.paid', 'whatsapp_invoice_paid', '{"to":["client"]}'],
        ['ticket.created', 'ticket_created', '{"to":["client"]}'],
        ['ticket.replied_by_staff', 'ticket_replied_staff', '{"to":["client"]}'],
        ['project.started', 'project_started', '{"to":["client"]}'],
        ['project.completed', 'project_completed', '{"to":["client"]}'],
    ];

    $stFindAuto = $pdo->prepare("SELECT id FROM email_automations WHERE event_code = ? AND template_id = ? LIMIT 1");
    $stInsAuto  = $pdo->prepare("INSERT INTO email_automations (event_code, template_id, is_active, recipients_json, delay_minutes, max_attempts, created_at, updated_at) VALUES (?, ?, 1, ?, 0, 3, NOW(), NOW())");
    $insertedAutos = 0;
    foreach ($autos as [$evCode, $tplKey, $rec]) {
        $tid = $tplIds[$tplKey] ?? 0;
        if (!$tid) continue;
        $stFindAuto->execute([$evCode, $tid]);
        if (!$stFindAuto->fetchColumn()) {
            $stInsAuto->execute([$evCode, $tid, $rec]);
            $insertedAutos++;
        }
    }

    echo "[SEED] Concluído: settings/layouts/events atualizados | templates=" . count($tplIds) . " | novas automações={$insertedAutos}\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "[SEED] Erro: " . $e->getMessage() . "\n");
    exit(1);
}
