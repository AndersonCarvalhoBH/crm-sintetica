<?php
// API para modulo de emails v3.1 - Refatorado
ini_set('display_errors', 0);
error_reporting(E_ALL);
header('Content-Type: application/json; charset=utf-8');

session_start();
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Nao autorizado']);
    exit;
}

require_once __DIR__ . '/config/database.php';

$pdo = null;
try {
    $pdo = Database::getInstance()->getConnection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erro de conexao com o banco: ' . $e->getMessage()]);
    exit;
}

// Auto-heal de schema para o módulo de comunicação (evita erros de colunas/tabelas ausentes)
(function (PDO $pdo) {
    try {
        $colsTpl = $pdo->query("SHOW COLUMNS FROM email_templates")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('channel', $colsTpl, true)) {
            $pdo->exec("ALTER TABLE email_templates ADD COLUMN channel VARCHAR(20) NOT NULL DEFAULT 'email' AFTER name");
        }
        if (!in_array('whatsapp_text', $colsTpl, true)) {
            $pdo->exec("ALTER TABLE email_templates ADD COLUMN whatsapp_text MEDIUMTEXT NULL AFTER body_text");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS email_layouts (
            layout_key VARCHAR(50) PRIMARY KEY,
            html_content MEDIUMTEXT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $colsLog = $pdo->query("SHOW COLUMNS FROM email_logs")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('opened_at', $colsLog, true)) {
            $pdo->exec("ALTER TABLE email_logs ADD COLUMN opened_at DATETIME NULL AFTER sent_at");
        }
    } catch (Throwable $e) {
        // Silencioso para não interromper requisições se sem permissão DDL
    }
})($pdo);

$action = $_GET['action'] ?? '';

if ($action === 'version') {
    echo json_encode(['version' => '3.1.0', 'date' => date('Y-m-d H:i:s')]);
    exit;
}

// ============================================================
// FUNCOES AUXILIARES (definidas antes do router)
// ============================================================

function jsonInput() {
    $input = file_get_contents('php://input');
    return json_decode($input, true) ?? [];
}

/**
 * Monta o contexto de variaveis para substituicao de shortcodes {{variavel}}
 * Pode receber dados extras via $extra para sobrescrever/complementar.
 */
function buildContext(array $extra = []) {
    global $pdo;
    $ctx = [];

    // Dados da empresa (app_settings)
    try {
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('company_name','company_logo','company_email','company_phone')");
        $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $ctx['company_name'] = $settings['company_name'] ?? '3 Pixel Design';
        $ctx['logo_url']     = $settings['company_logo'] ?? 'https://painel.3pixeldesign.com.br/assets/img/logo_login.png';
        $ctx['company_email']= $settings['company_email'] ?? 'contato@3pixeldesign.com.br';
        $ctx['company_phone']= $settings['company_phone'] ?? '';
    } catch (Exception $e) {
        $ctx['company_name'] = '3 Pixel Design';
        $ctx['logo_url']     = 'https://painel.3pixeldesign.com.br/assets/img/logo_login.png';
    }

    // Data e hora atual
    $ctx['data_atual']  = date('d/m/Y');
    $ctx['hora_atual']  = date('H:i');
    $ctx['ano_atual']   = date('Y');

    // URL base
    $ctx['site_url']    = 'https://painel.3pixeldesign.com.br';

    // Mesclar extras passados (cliente, fatura, projeto, etc.)
    return array_merge($ctx, $extra);
}

/**
 * Substitui shortcodes {{variavel}} e {{grupo.campo}} no HTML.
 * Suporta tanto chaves planas ('nome' => 'Joao') quanto aninhadas ('cliente' => ['nome' => 'Joao']).
 */
function renderShortcodes(string $html, array $context): string {
    // 1. Triple braces {{{var}}} (raw HTML blocks)
    $html = preg_replace_callback('/\{\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}\}/', function ($m) use ($context) {
        $path  = explode('.', trim($m[1]));
        $value = $context;
        foreach ($path as $key) {
            if (is_array($value) && array_key_exists($key, $value)) {
                $value = $value[$key];
            } else {
                return '';
            }
        }
        return is_scalar($value) ? (string)$value : '';
    }, $html);

    // 2. Double braces {{var}}
    return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/', function ($m) use ($context) {
        $path  = explode('.', trim($m[1]));
        $value = $context;
        foreach ($path as $key) {
            if (is_array($value) && array_key_exists($key, $value)) {
                $value = $value[$key];
            } else {
                return $m[0]; // Deixa intacto se nao encontrar
            }
        }
        return is_scalar($value) ? (string)$value : $m[0];
    }, $html);
}

// --- Template Functions ---

function buildWhatsAppBubblePreviewHtml(string $rawWppText, string $title = 'WhatsApp Preview'): string {
    $escaped = htmlspecialchars($rawWppText, ENT_QUOTES, 'UTF-8');
    // Preservar triple braces {{{...}}} e double braces {{...}} intactos
    $formatted = preg_replace('/\*([^*\n]+)\*/', '<strong>$1</strong>', $escaped);
    $formatted = preg_replace('/_([^_\n]+)_/', '<em>$1</em>', $formatted);
    $formatted = nl2br($formatted);

    return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"><title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title></head>'
        . '<body style="margin:0;padding:24px 12px;background:#eef2f7;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;">'
        . '<div style="max-width:460px;margin:0 auto;background:#efeae2;border-radius:24px;overflow:hidden;box-shadow:0 16px 40px rgba(15,23,42,0.18);border:6px solid #0f172a;">'
        // Top WhatsApp Header
        . '<div style="background:linear-gradient(135deg,#075e54 0%,#128c7e 100%);padding:16px 18px;display:flex;align-items:center;gap:12px;color:#ffffff;">'
        . '<div style="width:42px;height:42px;border-radius:50%;background:#ffffff;display:flex;align-items:center;justify-content:center;overflow:hidden;flex-shrink:0;padding:4px;box-sizing:border-box;">'
        . '<img src="{{logo_url}}" alt="{{company_name}}" style="max-width:100%;max-height:100%;object-fit:contain;">'
        . '</div>'
        . '<div style="flex:1;min-width:0;">'
        . '<div style="font-size:15px;font-weight:700;display:flex;align-items:center;gap:5px;">{{company_name}} <span style="display:inline-flex;align-items:center;justify-content:center;width:15px;height:15px;background:#25d366;color:#fff;border-radius:50%;font-size:9px;font-weight:900;">&#10003;</span></div>'
        . '<div style="font-size:11px;color:#d1fae5;opacity:0.95;">Conta comercial oficial &bull; online</div>'
        . '</div>'
        . '<div style="font-size:11px;background:rgba(255,255,255,0.16);padding:4px 10px;border-radius:999px;font-weight:700;letter-spacing:0.5px;">WHATSAPP</div>'
        . '</div>'
        // Chat Area
        . '<div style="padding:20px 16px 26px;background-color:#efeae2;background-image:radial-gradient(rgba(0,0,0,0.04) 1px, transparent 0);background-size:18px 18px;">'
        . '<div style="text-align:center;margin-bottom:16px;">'
        . '<span style="display:inline-block;background:#fef3c7;color:#92400e;font-size:11px;padding:6px 12px;border-radius:8px;box-shadow:0 1px 2px rgba(0,0,0,0.06);max-width:90%;line-height:1.4;">&#128274; Mensagem automática oficial enviada via WhatsApp da {{company_name}}</span>'
        . '</div>'
        // Message Bubble
        . '<div style="background:#ffffff;border-radius:0 16px 16px 16px;padding:14px 16px 10px;box-shadow:0 2px 6px rgba(15,23,42,0.08);position:relative;color:#111827;font-size:14.2px;line-height:1.55;word-break:break-word;">'
        . '<div>' . $formatted . '</div>'
        . '<div style="text-align:right;margin-top:6px;font-size:11px;color:#64748b;display:flex;align-items:center;justify-content:flex-end;gap:4px;">'
        . '<span>' . date('H:i') . '</span>'
        . '<span style="color:#0284c7;font-weight:900;letter-spacing:-2px;font-size:12px;">&#10003;&#10003;</span>'
        . '</div>'
        . '</div>'
        . '</div>'
        // Bottom Input Mock
        . '<div style="background:#f0f2f5;padding:10px 14px;display:flex;align-items:center;gap:10px;border-top:1px solid #e2e8f0;">'
        . '<div style="flex:1;background:#ffffff;border-radius:999px;padding:8px 14px;font-size:12px;color:#94a3b8;">Mensagem...</div>'
        . '<div style="width:34px;height:34px;border-radius:50%;background:#00a884;color:#ffffff;display:flex;align-items:center;justify-content:center;font-size:14px;">&#10148;</div>'
        . '</div>'
        . '</div></body></html>';
}

function listTemplates() {
    global $pdo;
    try {
        $stmt = $pdo->query("SELECT id, template_key, name, subject, body_html, body_text, whatsapp_text, COALESCE(channel, 'email') AS channel, category, status, updated_at FROM email_templates ORDER BY FIELD(COALESCE(channel, 'email'), 'email', 'whatsapp'), category, name");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['content'] = $row['body_html'] ?? '';
            $row['channel'] = $row['channel'] ?: 'email';
        }
        unset($row);
        echo json_encode(['success' => true, 'templates' => $rows]);
    } catch (Exception $e) {
        error_log('listTemplates error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Erro ao listar templates: ' . $e->getMessage()]);
    }
}

function getTemplate() {
    global $pdo;
    $id = (int)($_GET['id'] ?? 0);
    if (!$id) {
        echo json_encode(['success' => false, 'message' => 'ID invalido']);
        return;
    }
    try {
        $stmt = $pdo->prepare("SELECT * FROM email_templates WHERE id = ?");
        $stmt->execute([$id]);
        $tpl = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($tpl) {
            $tpl['content'] = $tpl['body_html'] ?? '';

            // Gera preview_html com shortcodes substituidos por valores de exemplo completos
            $sampleNfseBlock = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin-bottom:6px;"><tr><td style="width:40px;vertical-align:top;padding-top:2px;"><div style="width:34px;height:34px;background:#ecfdf5;border-radius:50%;text-align:center;line-height:34px;font-size:15px;">&#129534;</div></td><td style="padding-left:12px;vertical-align:middle;"><p style="margin:0;font-size:11px;color:#94a3b8;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Nota Fiscal (NFS-e)</p><p style="margin:2px 0 0;font-size:15px;color:#059669;font-weight:700;">NFS-e nº 2026001 &mdash; <a href="#" style="color:#059669;text-decoration:underline;font-weight:700;">Baixar Nota Fiscal (PDF) &rarr;</a></p></td></tr></table>';
            $sampleNfseRow = '<tr><td style="padding:14px 18px;font-size:14px;color:#64748b;border-bottom:1px solid #f1f5f9;vertical-align:middle;">Nota Fiscal (NFS-e):</td><td style="padding:14px 18px;font-size:14px;color:#059669;font-weight:600;border-bottom:1px solid #f1f5f9;"><a href="#" style="display:inline-flex;align-items:center;color:#059669;text-decoration:none;font-weight:600;background:#ecfdf5;border:1px solid #a7f3d0;padding:4px 10px;border-radius:6px;font-size:13px;">📄 Baixar NFS-e nº 2026001</a></td></tr>';

            $previewCtx = buildContext([
                'cliente'           => ['nome' => 'Cliente Exemplo', 'email' => 'cliente@exemplo.com', 'documento' => '12.345.678/0001-99', 'telefone' => '(11) 99999-9999'],
                'fatura'            => [
                    'id'                  => '1042',
                    'numero'              => '1042',
                    'valor'               => 'R$ 199,90',
                    'vencimento'          => date('d/m/Y', strtotime('+5 days')),
                    'descricao'           => 'Mensalidade Hospedagem & Manutenção Web',
                    'link'                => 'https://painel.3pixeldesign.com.br/pagar.php?id=1042',
                    'link_asaas'          => 'https://painel.3pixeldesign.com.br/pagar.php?id=1042',
                    'nfse_numero'         => '2026001',
                    'nfse_link'           => 'https://painel.3pixeldesign.com.br/nfse_2026001.pdf',
                    'nfse_bloco_html'     => $sampleNfseBlock,
                    'nfse_linha_html'     => $sampleNfseRow,
                    'nfse_texto_whatsapp' => "🧾 *Nota Fiscal (NFS-e nº 2026001):* https://painel.3pixeldesign.com.br/nfse_2026001.pdf\n",
                    'projeto_linha_html'  => '',
                    'itens_bloco_html'    => '',
                    'mensagem_bloco_html' => '',
                ],
                'assinatura'        => ['id' => 'sub_001', 'valor' => 'R$ 199,90'],
                'projeto'           => ['nome' => 'Site Institucional', 'status' => 'Em andamento'],
                'hospedagem'        => ['dominio' => 'clienteexemplo.com.br', 'plano' => 'Business Pro', 'usuario' => 'clienteex'],
                'ticket'            => [
                    'id'       => '001',
                    'assunto'  => 'Dúvida sobre atualização do site',
                    'status'   => 'Em atendimento',
                    'priority' => 'Normal',
                    'mensagem' => 'Olá equipe, gostaria de solicitar a atualização do banner principal da home.',
                    'resposta' => 'Olá! Já realizamos a atualização do banner principal em seu site. Qualquer dúvida estamos à disposição!',
                ],
                'responsavel'       => ['nome' => 'Equipe 3 Pixel', 'email' => 'suporte@3pixeldesign.com.br'],
                'data_login'        => date('d/m/Y \à\s H:i'),
                'reset_link'        => 'https://painel.3pixeldesign.com.br/reset_password_cliente.php?token=exemplo',
                'set_password_link' => 'https://painel.3pixeldesign.com.br/reset_password_cliente.php?token=exemplo',
                'lead_name'         => 'João Silva',
                'lead_email'        => 'joao@empresa.com.br',
                'lead_phone'        => '(11) 98888-7777',
            ]);

            $tpl['channel'] = $tpl['channel'] ?? 'email';
            $tpl['whatsapp_text'] = $tpl['whatsapp_text'] ?? ($tpl['channel'] === 'whatsapp' ? ($tpl['body_text'] ?? '') : '');

            if ($tpl['channel'] === 'whatsapp' && !empty($tpl['whatsapp_text'])) {
                $fullHtml = buildWhatsAppBubblePreviewHtml($tpl['whatsapp_text'], $tpl['name'] ?? 'WhatsApp');
            } else {
                // Aplica header + body + footer do layout configurado
                try {
                    $layoutStmt = $pdo->query("SELECT layout_key, html_content FROM email_layouts");
                    $layouts = ['header' => '', 'footer' => ''];
                    foreach ($layoutStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $layouts[$row['layout_key']] = $row['html_content'];
                    }
                    $fullHtml = $layouts['header'] . ($tpl['body_html'] ?? '') . $layouts['footer'];
                } catch (Exception $e) {
                    $fullHtml = $tpl['body_html'] ?? '';
                }
            }

            $tpl['preview_html'] = renderShortcodes($fullHtml, $previewCtx);
            $tpl['preview_whatsapp_text'] = !empty($tpl['whatsapp_text']) ? renderShortcodes($tpl['whatsapp_text'], $previewCtx) : '';

            echo json_encode(['success' => true, 'template' => $tpl]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Template nao encontrado']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function saveTemplate() {
    global $pdo;
    $data = jsonInput();
    $id = $data['id'] ?? null;
    $name = $data['name'] ?? 'Sem nome';
    $channel = strtolower($data['channel'] ?? 'email');
    if (!in_array($channel, ['email', 'whatsapp'], true)) {
        $channel = 'email';
    }
    $subject = $data['subject'] ?? '';
    $whatsappText = trim($data['whatsapp_text'] ?? '');
    $bodyHtml = $data['content'] ?? ($data['body_html'] ?? '');

    if ($channel === 'whatsapp') {
        if ($whatsappText === '' && $bodyHtml !== '') {
            $whatsappText = strip_tags($bodyHtml);
        }
        $bodyHtml = buildWhatsAppBubblePreviewHtml($whatsappText, $name);
        $bodyText = $whatsappText;
        if ($subject === '') {
            $subject = 'WhatsApp: ' . $name;
        }
    } else {
        $bodyText = $data['body_text'] ?? strip_tags($bodyHtml);
    }

    $validCategories = ['auth','financeiro','tickets','hosting','projeto','marketing','geral'];
    $category = $data['category'] ?? 'geral';
    if (!in_array($category, $validCategories)) $category = 'geral';

    $validStatuses = ['draft','published','archived'];
    $status = $data['status'] ?? 'published';
    if (!in_array($status, $validStatuses)) $status = 'published';

    try {
        if ($id) {
            $stmt = $pdo->prepare("UPDATE email_templates SET name=?, channel=?, subject=?, body_html=?, body_text=?, whatsapp_text=?, category=?, status=?, updated_at=NOW() WHERE id=?");
            $stmt->execute([$name, $channel, $subject, $bodyHtml, $bodyText, $whatsappText ?: null, $category, $status, $id]);
        } else {
            $key = ($channel === 'whatsapp' ? 'whatsapp_' : 'custom_') . time();
            $stmt = $pdo->prepare("INSERT INTO email_templates (template_key, name, channel, subject, body_html, body_text, whatsapp_text, category, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
            $stmt->execute([$key, $name, $channel, $subject, $bodyHtml, $bodyText, $whatsappText ?: null, $category, $status]);
            $id = $pdo->lastInsertId();
        }
        echo json_encode(['success' => true, 'id' => $id]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function deleteTemplate() {
    global $pdo;
    $data = jsonInput();
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        echo json_encode(['success' => false, 'message' => 'ID invalido']);
        return;
    }
    try {
        $pdo->prepare("DELETE FROM email_templates WHERE id = ?")->execute([$id]);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function toggleTemplate() {
    global $pdo;
    $data = jsonInput();
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        echo json_encode(['success' => false, 'message' => 'ID invalido']);
        return;
    }
    try {
        $stmt = $pdo->prepare("SELECT status FROM email_templates WHERE id = ?");
        $stmt->execute([$id]);
        $current = $stmt->fetchColumn();
        $newStatus = ($current === 'published') ? 'draft' : 'published';
        $pdo->prepare("UPDATE email_templates SET status = ?, updated_at = NOW() WHERE id = ?")->execute([$newStatus, $id]);
        echo json_encode(['success' => true, 'status' => $newStatus]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

// --- Automation Functions ---

function listAutomations() {
    global $pdo;
    try {
        // Verifica se email_events existe para fazer o JOIN de forma segura
        $sql = "SELECT a.*, t.name as template_name
                FROM email_automations a 
                LEFT JOIN email_templates t ON a.template_id = t.id 
                ORDER BY a.event_code";
        $stmt = $pdo->query($sql);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // Tenta enriquecer com nome do evento se a tabela existir
        try {
            $evtStmt = $pdo->query("SELECT code, name FROM email_events");
            $evtMap = [];
            foreach ($evtStmt->fetchAll(PDO::FETCH_ASSOC) as $ev) {
                $evtMap[$ev['code']] = $ev['name'];
            }
            foreach ($rows as &$row) {
                $row['event_name'] = $evtMap[$row['event_code']] ?? $row['event_code'];
            }
            unset($row);
        } catch (Exception $e) {
            // email_events pode nao existir
            foreach ($rows as &$row) {
                $row['event_name'] = $row['event_code'];
            }
            unset($row);
        }
        echo json_encode(['success' => true, 'automations' => $rows]);
    } catch (Exception $e) {
        error_log('listAutomations error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function listEvents() {
    global $pdo;
    try {
        $stmt = $pdo->query("SELECT code, name, category, description FROM email_events WHERE is_active = 1 ORDER BY category, name");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'events' => $rows]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function saveAutomation() {
    global $pdo;
    $data = jsonInput();
    $id             = $data['id'] ?? null;
    $event_code     = $data['event_code'] ?? '';
    $template_id    = (int)($data['template_id'] ?? 0);
    $delay          = (int)($data['delay_minutes'] ?? 0);
    $active         = (int)($data['is_active'] ?? 1);
    $recipients_json = isset($data['recipients_json']) ? $data['recipients_json'] : null;
    // Validate recipients_json is valid JSON if provided
    if ($recipients_json !== null && json_decode($recipients_json) === null) {
        $recipients_json = null;
    }

    if (!$event_code || !$template_id) {
        echo json_encode(['success' => false, 'message' => 'Evento e template sao obrigatorios']);
        return;
    }

    try {
        if ($id) {
            $stmt = $pdo->prepare("UPDATE email_automations 
                SET event_code=?, template_id=?, delay_minutes=?, is_active=?,
                    recipients_json=COALESCE(?, recipients_json), updated_at=NOW() 
                WHERE id=?");
            $stmt->execute([$event_code, $template_id, $delay, $active, $recipients_json, $id]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO email_automations 
                (event_code, template_id, delay_minutes, is_active, recipients_json, created_at, updated_at) 
                VALUES (?, ?, ?, ?, ?, NOW(), NOW())");
            $stmt->execute([$event_code, $template_id, $delay, $active, $recipients_json]);
            $id = $pdo->lastInsertId();
        }
        echo json_encode(['success' => true, 'id' => $id]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function toggleAutomation() {
    global $pdo;
    $data = jsonInput();
    $id = (int)($data['id'] ?? 0);
    $active = (int)($data['active'] ?? 0);
    
    try {
        $pdo->prepare("UPDATE email_automations SET is_active = ?, updated_at = NOW() WHERE id = ?")->execute([$active ? 1 : 0, $id]);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function deleteAutomation() {
    global $pdo;
    $data = jsonInput();
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        echo json_encode(['success' => false, 'message' => 'ID invalido']);
        return;
    }
    try {
        $pdo->prepare("DELETE FROM email_automations WHERE id = ?")->execute([$id]);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

// --- Queue Functions ---

function listQueue() {
    global $pdo;
    try {
        $status = $_GET['status'] ?? '';
        $sql = "SELECT * FROM email_queue";
        if ($status === 'pending') {
            $sql .= " WHERE status IN ('pending', 'sending')";
        }
        $sql .= " ORDER BY created_at DESC LIMIT 100";
        $stmt = $pdo->query($sql);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'queue' => $rows]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function retryQueue() {
    global $pdo;
    $data = jsonInput();
    $id = (int)($data['id'] ?? 0);
    try {
        $pdo->prepare("UPDATE email_queue SET status='pending', attempts=0, scheduled_at=NOW(), updated_at=NOW() WHERE id=?")->execute([$id]);

        try {
            require_once __DIR__ . '/classes/EmailQueueService.php';
            (new EmailQueueService($pdo))->processQueue(1);
        } catch (Exception $e) {
            error_log('retryQueue immediate process error: ' . $e->getMessage());
        }

        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function cancelQueue() {
    global $pdo;
    $data = jsonInput();
    $id = (int)($data['id'] ?? 0);
    try {
        $pdo->prepare("UPDATE email_queue SET status='canceled', updated_at=NOW() WHERE id=?")->execute([$id]);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

// --- Layout & Logs ---

function getLayout() {
    global $pdo;
    try {
        $stmt = $pdo->query("SELECT layout_key, html_content FROM email_layouts");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $layouts = ['header' => '', 'footer' => ''];
        foreach ($rows as $row) {
            $layouts[$row['layout_key']] = $row['html_content'];
        }
        echo json_encode(['success' => true, 'layouts' => $layouts]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function saveLayout() {
    global $pdo;
    $data = jsonInput();
    $header = $data['header'] ?? null;
    $footer = $data['footer'] ?? null;
    
    try {
        if ($header !== null) {
            $pdo->prepare("INSERT INTO email_layouts (layout_key, html_content) VALUES ('header', ?) ON DUPLICATE KEY UPDATE html_content = VALUES(html_content)")->execute([$header]);
        }
        if ($footer !== null) {
            $pdo->prepare("INSERT INTO email_layouts (layout_key, html_content) VALUES ('footer', ?) ON DUPLICATE KEY UPDATE html_content = VALUES(html_content)")->execute([$footer]);
        }
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function getStats() {
    global $pdo;
    $stats = [
        'emails_today' => 0,
        'emails_total' => 0,
        'notifications_total' => 0,
        'queue_pending' => 0,
        'queue_failed' => 0
    ];
    
    try {
        $today = date('Y-m-d');
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM email_logs WHERE status = 'sent' AND DATE(sent_at) = ?");
        $stmt->execute([$today]);
        $stats['emails_today'] = (int)$stmt->fetchColumn();
        $stats['emails_total'] = (int)$pdo->query("SELECT COUNT(*) FROM email_logs WHERE status = 'sent'")->fetchColumn();
    } catch (Exception $e) {
        error_log('getStats emails error: ' . $e->getMessage());
    }
    
    try {
        $stats['notifications_total'] = (int)$pdo->query("SELECT COUNT(*) FROM notifications")->fetchColumn();
    } catch (Exception $e) {}
    
    try {
        $stats['queue_pending'] = (int)$pdo->query("SELECT COUNT(*) FROM email_queue WHERE status IN ('pending', 'sending')")->fetchColumn();
        $stats['queue_failed'] = (int)$pdo->query("SELECT COUNT(*) FROM email_queue WHERE status = 'failed'")->fetchColumn();
    } catch (Exception $e) {}
    
    echo json_encode(['success' => true, 'stats' => $stats]);
}

function listLogs() {
    global $pdo;
    try {
        $stmt = $pdo->query("SELECT id, event_code, to_emails, subject, status, sent_at, opened_at, error_message, created_at FROM email_logs ORDER BY created_at DESC LIMIT 200");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'logs' => $rows]);
    } catch (Exception $e) {
        error_log('listLogs error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'logs' => [], 'message' => $e->getMessage()]);
    }
}

function getLogContent() {
    global $pdo;
    $id = $_GET['id'] ?? 0;
    try {
        $stmt = $pdo->prepare("SELECT subject, body_html, sent_at, opened_at FROM email_logs WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($row) {
            echo json_encode(['success' => true, 'log' => $row]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Log não encontrado']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

// --- SMTP Config ---

function getSmtpConfig() {
    global $pdo;
    try {
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key LIKE 'smtp.%'");
        $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        
        $config = [];
        foreach($settings as $k => $v) {
            $config[str_replace('smtp.', '', $k)] = $v;
        }
        
        if(!empty($config['pass'])) {
            $config['pass_set'] = true;
            $config['pass'] = '********';
        } else {
            $config['pass_set'] = false;
            $config['pass'] = '';
        }

        echo json_encode(['success' => true, 'config' => $config]);
    } catch (Exception $e) {
        echo json_encode(['success' => true, 'config' => []]);
    }
}

function saveSmtpConfig() {
    global $pdo;
    $data = jsonInput();
    
    error_log('saveSmtpConfig input: ' . json_encode($data));
    
    if (empty($data)) {
        echo json_encode(['success' => false, 'message' => 'Nenhum dado recebido. Verifique Content-Type: application/json']);
        return;
    }
    
    if (($data['type'] ?? '') === 'resend') {
        $data['host'] = 'smtp.resend.com';
        $data['user'] = 'resend';
        $data['port'] = '465';
        $data['secure'] = 'ssl';
    }

    $fields = ['host', 'port', 'user', 'pass', 'secure', 'from_email', 'from_name', 'reply_to'];
    $saved = [];
    
    try {
        $stmt = $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('smtp', ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()");

        foreach ($fields as $field) {
            $key = 'smtp.' . $field;
            $val = $data[$field] ?? '';
            
            if ($field === 'pass' && ($val === '********' || $val === '')) continue;
            
            $stmt->execute([$key, $val]);
            $saved[] = $field;
        }
        
        error_log('SMTP saved fields: ' . implode(', ', $saved));
        echo json_encode(['success' => true, 'saved' => $saved]);
    } catch (Exception $e) {
        error_log('saveSmtpConfig error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

function testSmtp() {
    global $pdo;
    $data = jsonInput();
    $testEmail = $data['email'] ?? '';
    
    if (!$testEmail || !filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'E-mail de teste invalido']);
        return;
    }
    
    try {
        require_once __DIR__ . '/classes/MailSender.php';
        $mailer = new MailSender();
        $result = $mailer->send([
            'to' => [$testEmail],
            'subject' => 'Teste SMTP - 3 Pixel Design',
            'html' => '<h2>Teste de E-mail</h2><p>Se voce recebeu este e-mail, a configuracao SMTP esta funcionando corretamente!</p><p>Data: ' . date('d/m/Y H:i:s') . '</p>',
            'text' => 'Teste de E-mail - Configuracao SMTP OK - ' . date('d/m/Y H:i:s')
        ]);
        echo json_encode($result);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}

function sendEmailSingle() {
    global $pdo;
    $data = jsonInput();
    
    $toStr  = $data['to'] ?? '';
    $toList = array_filter(array_map('trim', explode(',', $toStr)), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL));

    $ccStr  = $data['cc'] ?? '';
    $ccList = array_filter(array_map('trim', explode(',', $ccStr)), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL));
    
    $bccStr  = $data['bcc'] ?? '';
    $bccList = array_filter(array_map('trim', explode(',', $bccStr)), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL));
    
    if (empty($toList)) {
        echo json_encode(['success' => false, 'message' => 'Nenhum destinatario valido informado (Para)']);
        return;
    }

    $subject  = $data['subject'] ?? '(Sem Assunto)';
    $bodyHtml = $data['html'] ?? '';

    // -------------------------------------------------------
    // Substituir shortcodes {{variavel}} no assunto e no corpo
    // -------------------------------------------------------
    $recipientEmail = reset($toList);

    // Tentar carregar dados do cliente pelo e-mail
    $clienteCtx = ['nome' => '', 'email' => $recipientEmail];
    try {
        $stmtCli = $pdo->prepare("SELECT name, email, cpf_cnpj FROM clients WHERE email = ? LIMIT 1");
        $stmtCli->execute([$recipientEmail]);
        $cli = $stmtCli->fetch(PDO::FETCH_ASSOC);
        if ($cli) {
            $clienteCtx = ['nome' => $cli['name'], 'email' => $cli['email'], 'documento' => $cli['cpf_cnpj']];
        }
    } catch (Exception $e) {}

    $context  = buildContext(['cliente' => $clienteCtx]);
    $subject  = renderShortcodes($subject,  $context);
    $bodyHtml = renderShortcodes($bodyHtml, $context);

    // Aplicar header e footer do layout configurado (se existir)
    try {
        $layoutStmt = $pdo->query("SELECT layout_key, html_content FROM email_layouts");
        $layouts = ['header' => '', 'footer' => ''];
        foreach ($layoutStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $layouts[$row['layout_key']] = $row['html_content'];
        }
        // Aplicar shortcodes tambem no header/footer
        $header = renderShortcodes($layouts['header'], $context);
        $footer = renderShortcodes($layouts['footer'], $context);
        // So wraps se houver layout configurado
        if (!empty($header) || !empty($footer)) {
            $bodyHtml = $header . $bodyHtml . $footer;
        }
    } catch (Exception $e) {}

    $message = [
        'to'      => array_values($toList),
        'cc'      => array_values($ccList),
        'bcc'     => array_values($bccList),
        'subject' => $subject,
        'html'    => $bodyHtml,
        'text'    => strip_tags($bodyHtml)
    ];
    
    // Prepare log entry
    $logId = 0;
    try {
        $stmt = $pdo->prepare("INSERT INTO email_logs (event_code, to_emails, subject, body_html, body_text, status, created_at) VALUES (?, ?, ?, ?, ?, 'sending', NOW())");
        $stmt->execute(['SINGLE_SEND', implode(',', $message['to']), $message['subject'], $message['html'], $message['text']]);
        $logId = $pdo->lastInsertId();
    } catch (Exception $e) { error_log('Log insert error: ' . $e->getMessage()); }

    // Injetar Tracking Pixel
    if ($logId && !empty($message['html'])) {
        $pixelUrl = "https://painel.3pixeldesign.com.br/track_email.php?id=$logId";
        $pixelTag = '<img src="' . $pixelUrl . '" width="1" height="1" style="display:none;" alt="" />';
        $message['html'] = stripos($message['html'], '</body>') !== false
            ? str_ireplace('</body>', $pixelTag . '</body>', $message['html'])
            : $message['html'] . $pixelTag;
    }
    
    $result = ['success' => false];
    try {
        require_once __DIR__ . '/classes/MailSender.php';
        $mailer = new MailSender();
        $result = $mailer->send($message);
    } catch (Exception $e) {
        $result = ['success' => false, 'error' => $e->getMessage()];
    }
    
    // Atualizar log
    if ($logId) {
        try {
            $status = ($result['success'] ?? false) ? 'sent' : 'failed';
            $error  = $result['error'] ?? null;
            $pdo->prepare("UPDATE email_logs SET status = ?, error_message = ?, sent_at = NOW() WHERE id = ?")->execute([$status, $error, $logId]);
        } catch(Exception $e) {}
    }
    
    echo json_encode($result);
}

function sendEmailBulk() {
    global $pdo;
    $data = jsonInput();
    
    $subject = $data['subject'] ?? '(Sem Assunto)';
    $html = $data['html'] ?? '';
    if (empty($html)) {
        echo json_encode(['success' => false, 'message' => 'Conteudo do email vazio']);
        return;
    }
    
    $filter = $data['filter'] ?? 'manual'; // 'all_clients', 'manual'
    $recipients = $data['recipients'] ?? []; // Array of emails if manual
    
    $emails = [];
    
    if ($filter === 'all_clients') {
        $stmt = $pdo->query("SELECT email FROM clients WHERE email IS NOT NULL AND email != '' AND status = 'active'");
        $emails = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } else {
        // Manual list of emails
        if (is_array($recipients)) {
            foreach ($recipients as $email) {
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $emails[] = trim($email);
                }
            }
        } elseif (is_string($recipients)) {
            $list = explode(',', $recipients);
            foreach ($list as $email) {
                if (filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
                    $emails[] = trim($email);
                }
            }
        }
    }
    
    $emails = array_unique($emails);
    
    if (empty($emails)) {
         echo json_encode(['success' => false, 'message' => 'Nenhum destinatario valido encontrado.']);
         return;
    }
    
    require_once __DIR__ . '/classes/EmailQueueService.php';
    $queue = new EmailQueueService($pdo);
    $count = 0;
    
    foreach ($emails as $email) {
        try {
            $queue->enqueue([
                'event_code' => 'BULK_SEND',
                'to' => [$email],
                'subject' => $subject,
                'html' => $html,
                'text' => strip_tags($html)
            ]);
            $count++;
        } catch (Exception $e) { /* ignore individual errors */ }
    }
    
    echo json_encode(['success' => true, 'count' => $count, 'message' => "{$count} e-mails adicionados a fila de envio."]);
}

function listUsersForSelect() {
    global $pdo;
    try {
        $stmt = $pdo->query("SELECT id, name, email FROM users WHERE email IS NOT NULL AND email != '' ORDER BY name ASC");
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'users' => $users]);
    } catch (Exception $e) {
        try {
            $stmt = $pdo->query("SELECT id, name, email FROM clients WHERE email IS NOT NULL AND email != '' ORDER BY name ASC");
            $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'users' => $users]);
        } catch (Exception $e2) {
            echo json_encode(['success' => true, 'users' => []]);
        }
    }
}

// ============================================================
// AUTOMATION DASHBOARD - Visao consolidada por gatilho
// ============================================================

function listAutomationDashboard() {
    global $pdo;
    try {
        // 1. Todos os eventos do sistema
        $eventsStmt = $pdo->query(
            "SELECT code, name, category, description FROM email_events WHERE is_active = 1 ORDER BY category, name"
        );
        $events = $eventsStmt->fetchAll(PDO::FETCH_ASSOC);

        // 2. Todas as automacoes com template info + recipients_json
        $autoStmt = $pdo->query(
            "SELECT a.id, a.event_code, a.template_id, a.delay_minutes, a.is_active,
                    a.recipients_json, a.max_attempts, a.created_at, a.updated_at,
                    t.name AS template_name, t.subject AS template_subject, t.category AS template_category,
                    COALESCE(t.channel, 'email') AS template_channel
             FROM email_automations a
             LEFT JOIN email_templates t ON t.id = a.template_id
             ORDER BY a.event_code, a.id"
        );
        $automations = $autoStmt->fetchAll(PDO::FETCH_ASSOC);

        // 3. Estatisticas de envio por automation_id nos logs
        $statsMap = [];
        try {
            $statsStmt = $pdo->query(
                "SELECT automation_id,
                        COUNT(*) AS total_sent,
                        MAX(sent_at) AS last_sent
                 FROM email_logs
                 WHERE automation_id IS NOT NULL
                 GROUP BY automation_id"
            );
            foreach ($statsStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
                $statsMap[(int)$s['automation_id']] = [
                    'total_sent' => (int)$s['total_sent'],
                    'last_sent'  => $s['last_sent'],
                ];
            }
        } catch (Exception $e) { /* logs nao existem ainda */ }

        // 4. Estatisticas pela fila (enviados via queue)
        $queueStatsMap = [];
        try {
            $qStmt = $pdo->query(
                "SELECT automation_id,
                        COUNT(*) AS total_queued,
                        SUM(CASE WHEN status='sent' THEN 1 ELSE 0 END) AS total_sent,
                        MAX(CASE WHEN status='sent' THEN updated_at ELSE NULL END) AS last_sent
                 FROM email_queue
                 WHERE automation_id IS NOT NULL
                 GROUP BY automation_id"
            );
            foreach ($qStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
                $aid = (int)$s['automation_id'];
                if (!isset($queueStatsMap[$aid])) {
                    $queueStatsMap[$aid] = ['total_sent' => 0, 'last_sent' => null];
                }
                $queueStatsMap[$aid]['total_queued'] = (int)$s['total_queued'];
                $queueStatsMap[$aid]['total_sent']   = (int)$s['total_sent'];
                if ($s['last_sent']) {
                    $queueStatsMap[$aid]['last_sent'] = $s['last_sent'];
                }
            }
        } catch (Exception $e) { /* queue nao existe ainda */ }

        // 5. Montar automacoes enriquecidas
        $autoByEvent = [];
        foreach ($automations as $auto) {
            $aid  = (int)$auto['id'];
            $code = $auto['event_code'];

            // Merge stats: prefer logs, fallback queue
            $stats = $statsMap[$aid] ?? $queueStatsMap[$aid] ?? ['total_sent' => 0, 'last_sent' => null];

            // Decode recipients
            $recipients_raw = json_decode($auto['recipients_json'] ?? '{}', true) ?? [];
            $to_list  = $recipients_raw['to']  ?? [];
            $cc_list  = $recipients_raw['cc']  ?? [];
            $bcc_list = $recipients_raw['bcc'] ?? [];

            $recipientLabels = [];
            $recipMap = ['client' => 'Cliente', 'admin' => 'Admin', 'responsavel' => 'Responsavel'];
            foreach ($to_list as $r) { $recipientLabels[] = $recipMap[$r] ?? $r; }
            foreach ($cc_list  as $r) { $recipientLabels[] = 'CC: ' . ($recipMap[$r] ?? $r); }
            foreach ($bcc_list as $r) { $recipientLabels[] = 'BCC: ' . ($recipMap[$r] ?? $r); }
            if (!empty($recipients_raw['custom_to'])) {
                foreach ((array)$recipients_raw['custom_to'] as $e) {
                    $recipientLabels[] = $e;
                }
            }

            $autoByEvent[$code][] = [
                'id'               => $aid,
                'event_code'       => $code,
                'template_id'      => (int)$auto['template_id'],
                'template_name'    => $auto['template_name'] ?? '(sem template)',
                'template_subject' => $auto['template_subject'] ?? '',
                'template_category'=> $auto['template_category'] ?? '',
                'template_channel' => $auto['template_channel'] ?? 'email',
                'delay_minutes'    => (int)$auto['delay_minutes'],
                'is_active'        => (int)$auto['is_active'],
                'recipients'       => $recipientLabels,
                'recipients_json'  => $auto['recipients_json'],
                'max_attempts'     => (int)($auto['max_attempts'] ?? 3),
                'total_sent'       => $stats['total_sent'],
                'last_sent'        => $stats['last_sent'],
                'updated_at'       => $auto['updated_at'],
            ];
        }

        // 6. Agrupar por categoria
        $grouped = [];
        $catLabels = [
            'auth'       => ['label' => 'Autenticacao', 'icon' => 'fa-shield-alt',  'color' => 'indigo'],
            'financial'  => ['label' => 'Financeiro',   'icon' => 'fa-dollar-sign', 'color' => 'emerald'],
            'financeiro' => ['label' => 'Financeiro',   'icon' => 'fa-dollar-sign', 'color' => 'emerald'],
            'tickets'    => ['label' => 'Suporte',      'icon' => 'fa-ticket-alt',  'color' => 'blue'],
            'projects'   => ['label' => 'Projetos',     'icon' => 'fa-folder',      'color' => 'violet'],
            'projeto'    => ['label' => 'Projetos',     'icon' => 'fa-folder',      'color' => 'violet'],
            'tarefas'    => ['label' => 'Tarefas',      'icon' => 'fa-tasks',       'color' => 'cyan'],
            'tasks'      => ['label' => 'Tarefas',      'icon' => 'fa-tasks',       'color' => 'cyan'],
            'hosting'    => ['label' => 'Hospedagem',   'icon' => 'fa-server',      'color' => 'orange'],
            'marketing'  => ['label' => 'Marketing',    'icon' => 'fa-bullhorn',    'color' => 'rose'],
            'system'     => ['label' => 'Sistema',      'icon' => 'fa-cog',         'color' => 'gray'],
        ];

        foreach ($events as $evt) {
            $cat  = strtolower($evt['category'] ?? 'system');
            $code = $evt['code'];
            $grouped[$cat]['meta'] = $catLabels[$cat] ?? ['label' => ucfirst($cat), 'icon' => 'fa-bolt', 'color' => 'gray'];
            $grouped[$cat]['events'][] = [
                'code'        => $code,
                'name'        => $evt['name'],
                'description' => $evt['description'] ?? '',
                'automations' => $autoByEvent[$code] ?? [],
            ];
        }

        // 7. Templates disponiveis para dropdown
        $tplStmt = $pdo->query(
            "SELECT id, name, category, subject, COALESCE(channel, 'email') AS channel FROM email_templates WHERE status = 'published' ORDER BY FIELD(COALESCE(channel, 'email'), 'email', 'whatsapp'), category, name"
        );
        $templates = $tplStmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success'   => true,
            'grouped'   => array_values($grouped),
            'templates' => $templates,
        ]);
    } catch (Exception $e) {
        error_log('listAutomationDashboard error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

// ============================================================
// ROUTER - Executa a acao solicitada
// ============================================================

try {
    switch ($action) {
        case 'list_templates':    listTemplates(); break;
        case 'get_template':      getTemplate(); break;
        case 'save_template':     saveTemplate(); break;
        case 'publish_template':
        case 'toggle_template':   toggleTemplate(); break;
        case 'delete_template':   deleteTemplate(); break;
        case 'list_automations':       listAutomations(); break;
        case 'automation_dashboard':   listAutomationDashboard(); break;
        case 'save_automation':        saveAutomation(); break;
        case 'toggle_automation':      toggleAutomation(); break;
        case 'delete_automation':      deleteAutomation(); break;
        case 'list_events':            listEvents(); break;
        case 'list_queue':        listQueue(); break;
        case 'retry_queue':       retryQueue(); break;
        case 'cancel_queue':      cancelQueue(); break;
        case 'get_layout':        getLayout(); break;
        case 'save_layout':       saveLayout(); break;
        case 'list_logs':         listLogs(); break;
        case 'get_log_content':   getLogContent(); break;
        case 'stats':             getStats(); break;
        case 'get_smtp':          getSmtpConfig(); break;
        case 'save_smtp':         saveSmtpConfig(); break;
        case 'test_smtp':         testSmtp(); break;
        case 'send_email_single': sendEmailSingle(); break;
        case 'send_bulk':         sendEmailBulk(); break;
        case 'list_users':        listUsersForSelect(); break;
        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Acao invalida: ' . $action]);
            break;
    }
} catch (Exception $e) {
    error_log('api_comms FATAL: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erro interno: ' . $e->getMessage()]);
}
