<?php

class EmailTemplateRenderer {

    private $appUrl = '';
    private $logoUrl = '';
    private $brandColor = '#6366f1';
    private $companyName = '3 Pixel Design';

    public function __construct() {
        $config = require __DIR__ . '/../config/config.php';
        $this->appUrl = rtrim($config['app']['url'] ?? 'https://painel.3pixeldesign.com.br', '/');
        $this->logoUrl = $this->appUrl . '/assets/img/logo_login.png';
    }

    public function render(array $template, array $context = []) {
        $subject     = $template['subject'] ?? '';
        $bodyContent = $template['body_html'] ?? '';
        $text        = $template['body_text'] ?? '';

        // Inject global computed vars
        $context = $this->injectGlobalVars($context);

        $renderedSubject = $this->renderString($subject, $context);
        $renderedBody    = $this->renderString($bodyContent, $context);

        $fullHtml = $this->buildFullEmail($renderedBody, $context);

        return [
            'subject' => $renderedSubject,
            'html'    => $fullHtml,
            'text'    => $this->renderString($text ?: strip_tags($bodyContent), $context),
        ];
    }

    private function injectGlobalVars(array $context): array {
        // Try to load company settings from DB
        try {
            if (!class_exists('Database')) {
                $dbFile = __DIR__ . '/../config/database.php';
                if (file_exists($dbFile)) {
                    require_once $dbFile;
                }
            }
            if (class_exists('Database')) {
                $pdo = Database::getInstance()->getConnection();
                $stmt = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('company_name','company_email','company_phone','company_website','company_logo','company_address','smtp_config')");
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $context[$row['setting_key']] = $row['setting_value'];
                }
            }
        } catch (Throwable $e) { /* silently skip */ }

        // Resolve logo URL
        $logoRaw = $context['company_logo'] ?? '';
        if ($logoRaw && !str_starts_with($logoRaw, 'http')) {
            $logoRaw = $this->appUrl . '/' . ltrim($logoRaw, '/');
        }
        $context['logo_url']      = $logoRaw ?: $this->logoUrl;
        $context['company_name']  = $context['company_name'] ?? $this->companyName;
        $context['company_email'] = $context['company_email'] ?? 'contato@3pixeldesign.com.br';
        $context['site_url']      = $this->appUrl;
        $context['data_atual']    = date('d/m/Y');
        $context['ano_atual']     = date('Y');
        $context['brand_color']   = $this->brandColor;

        // Aliases para templates em português
        if (isset($context['client'])) {
            $context['cliente'] = [
                'nome' => $context['client']['name'] ?? $context['client']['client_name'] ?? '',
                'email' => $context['client']['email'] ?? ''
            ];
        }
        if (isset($context['ticket'])) {
            $context['ticket']['assunto'] = $context['ticket']['subject'] ?? '';
            $context['ticket']['mensagem'] = $context['ticket']['message'] ?? '';
            $context['ticket']['resposta'] = $context['reply']['message'] ?? '';
        }
        if (isset($context['project'])) {
            $context['projeto'] = [
                'nome' => $context['project']['name'] ?? '',
                'status' => $context['project']['status'] ?? ''
            ];
        }
        if (isset($context['invoice']) || isset($context['fatura'])) {
            $inv = $context['invoice'] ?? [];
            $fat = $context['fatura'] ?? [];
            $amtRaw = trim((string)($inv['amount'] ?? $fat['valor'] ?? ''));
            if ($amtRaw !== '' && stripos($amtRaw, 'R$') === false) {
                $amtRaw = 'R$ ' . $amtRaw;
            }

            $nfseNumero = $inv['nfse_numero'] ?? $fat['nfse_numero'] ?? '';
            $nfseLink   = $inv['nfse_link'] ?? $fat['nfse_link'] ?? '';
            $nfseStatus = $inv['nfse_status'] ?? $fat['nfse_status'] ?? '';
            $asaasPayId = $inv['asaas_payment_id'] ?? $context['payment']['id'] ?? '';
            $projId     = (int)($inv['project_id'] ?? $context['project']['id'] ?? 0);
            $clientId   = (int)($context['client']['id'] ?? 0);

            // Auto-resolve NFS-e from DB if not already provided
            if ($nfseLink === '' && $nfseStatus === '' && isset($pdo) && $pdo instanceof PDO) {
                try {
                    if ($asaasPayId !== '') {
                        $stmtNfe = $pdo->prepare("SELECT invoice_number, file_path, status FROM project_invoices WHERE asaas_payment_id = ? OR notes LIKE ? ORDER BY id DESC LIMIT 1");
                        $stmtNfe->execute([$asaasPayId, '%' . $asaasPayId . '%']);
                        $nfeRow = $stmtNfe->fetch(PDO::FETCH_ASSOC);
                        if ($nfeRow) {
                            $nfseNumero = $nfeRow['invoice_number'] ?? '';
                            $nfseLink   = $nfeRow['file_path'] ?? '';
                            $nfseStatus = $nfeRow['status'] ?? 'SCHEDULED';
                        }
                    }
                    if ($nfseLink === '' && $nfseStatus === '') {
                        if ($projId > 0) {
                            $stmtP = $pdo->prepare("SELECT requires_nfe, nfe_trigger FROM projects WHERE id = ? LIMIT 1");
                            $stmtP->execute([$projId]);
                            $pRow = $stmtP->fetch(PDO::FETCH_ASSOC);
                            if ($pRow && (int)$pRow['requires_nfe'] === 1) {
                                $nfseStatus = ($pRow['nfe_trigger'] ?? 'on_payment') === 'on_creation' ? 'SCHEDULED' : 'ON_PAYMENT';
                            }
                        } elseif ($clientId > 0) {
                            $stmtP = $pdo->prepare("SELECT requires_nfe, nfe_trigger FROM projects WHERE client_id = ? AND requires_nfe = 1 AND status = 'active' ORDER BY id DESC LIMIT 1");
                            $stmtP->execute([$clientId]);
                            $pRow = $stmtP->fetch(PDO::FETCH_ASSOC);
                            if ($pRow) {
                                $nfseStatus = ($pRow['nfe_trigger'] ?? 'on_payment') === 'on_creation' ? 'SCHEDULED' : 'ON_PAYMENT';
                            }
                        }
                    }
                } catch (Throwable $e) {}
            }

            $nfseBlocoHtml = $fat['nfse_bloco_html'] ?? '';
            $nfseLinhaHtml = $fat['nfse_linha_html'] ?? '';
            $nfseTextoWpp  = $fat['nfse_texto_whatsapp'] ?? '';

            if ($nfseTextoWpp === '') {
                if ($nfseLink !== '') {
                    $numWpp = $nfseNumero !== '' ? " nº {$nfseNumero}" : '';
                    $nfseTextoWpp = "🧾 *Nota Fiscal (NFS-e{$numWpp}):* {$nfseLink}\n";
                } elseif (in_array(strtoupper($nfseStatus), ['SCHEDULED', 'SYNCHRONIZED', 'AUTHORIZED', 'EMITTING'], true)) {
                    $numWpp = $nfseNumero !== '' ? " nº {$nfseNumero}" : '';
                    $nfseTextoWpp = "🧾 *Nota Fiscal (NFS-e{$numWpp}):* Emitida e disponível no link da fatura\n";
                } elseif (strtoupper($nfseStatus) === 'ON_PAYMENT') {
                    $nfseTextoWpp = "🧾 *Nota Fiscal (NFS-e):* Emitida automaticamente após confirmação do pagamento\n";
                }
            }

            if ($nfseBlocoHtml === '') {
                if ($nfseLink !== '') {
                    $numLabel = $nfseNumero !== '' ? 'NFS-e nº ' . htmlspecialchars($nfseNumero, ENT_QUOTES, 'UTF-8') . ' &mdash; ' : '';
                    $safeLink = htmlspecialchars($nfseLink, ENT_QUOTES, 'UTF-8');
                    $nfseBlocoHtml = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin-bottom:6px;"><tr><td style="width:40px;vertical-align:top;padding-top:2px;"><div style="width:34px;height:34px;background:#ecfdf5;border-radius:50%;text-align:center;line-height:34px;font-size:15px;">&#129534;</div></td><td style="padding-left:12px;vertical-align:middle;"><p style="margin:0;font-size:11px;color:#94a3b8;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Nota Fiscal (NFS-e)</p><p style="margin:2px 0 0;font-size:15px;color:#059669;font-weight:700;">' . $numLabel . '<a href="' . $safeLink . '" target="_blank" style="color:#059669;text-decoration:underline;font-weight:700;">Baixar Nota Fiscal (PDF) &rarr;</a></p></td></tr></table>';
                } elseif (in_array(strtoupper($nfseStatus), ['SCHEDULED', 'SYNCHRONIZED', 'AUTHORIZED', 'EMITTING'], true)) {
                    $numLabel = $nfseNumero !== '' ? 'NFS-e nº ' . htmlspecialchars($nfseNumero, ENT_QUOTES, 'UTF-8') . ' &mdash; ' : '';
                    $nfseBlocoHtml = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin-bottom:6px;"><tr><td style="width:40px;vertical-align:top;padding-top:2px;"><div style="width:34px;height:34px;background:#ecfdf5;border-radius:50%;text-align:center;line-height:34px;font-size:15px;">&#129534;</div></td><td style="padding-left:12px;vertical-align:middle;"><p style="margin:0;font-size:11px;color:#94a3b8;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Nota Fiscal (NFS-e)</p><p style="margin:2px 0 0;font-size:14px;color:#059669;font-weight:700;">' . $numLabel . 'Emitida e disponível na página da fatura / Painel do Cliente</p></td></tr></table>';
                } elseif (strtoupper($nfseStatus) === 'ON_PAYMENT') {
                    $nfseBlocoHtml = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin-bottom:6px;"><tr><td style="width:40px;vertical-align:top;padding-top:2px;"><div style="width:34px;height:34px;background:#eff6ff;border-radius:50%;text-align:center;line-height:34px;font-size:15px;">&#129534;</div></td><td style="padding-left:12px;vertical-align:middle;"><p style="margin:0;font-size:11px;color:#94a3b8;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Nota Fiscal (NFS-e)</p><p style="margin:2px 0 0;font-size:14px;color:#0f172a;font-weight:600;">Emitida automaticamente após a confirmação do pagamento</p></td></tr></table>';
                }
            }

            if ($nfseLinhaHtml === '' && $nfseLink !== '') {
                $safeLink = htmlspecialchars($nfseLink, ENT_QUOTES, 'UTF-8');
                $safeNum  = htmlspecialchars($nfseNumero ?: 'Disponível', ENT_QUOTES, 'UTF-8');
                $nfseLinhaHtml = '<tr><td style="padding:14px 18px;font-size:14px;color:#64748b;border-bottom:1px solid #f1f5f9;vertical-align:middle;">Nota Fiscal (NFS-e):</td><td style="padding:14px 18px;font-size:14px;color:#059669;font-weight:600;border-bottom:1px solid #f1f5f9;"><a href="' . $safeLink . '" target="_blank" style="display:inline-flex;align-items:center;color:#059669;text-decoration:none;font-weight:600;background:#ecfdf5;border:1px solid #a7f3d0;padding:4px 10px;border-radius:6px;font-size:13px;">📄 Baixar NFS-e nº ' . $safeNum . '</a></td></tr>';
            }

            $context['fatura'] = array_merge([
                'id'                  => $inv['id'] ?? $fat['id'] ?? '',
                'numero'              => $inv['id'] ?? $fat['numero'] ?? '',
                'valor'               => $amtRaw,
                'vencimento'          => $inv['due_date'] ?? $fat['vencimento'] ?? '',
                'descricao'           => $inv['description'] ?? $fat['descricao'] ?? 'Serviços contratados',
                'link'                => $inv['url'] ?? $fat['link'] ?? ($this->appUrl . '/faturas_cliente.php'),
                'link_asaas'          => $inv['asaas_url'] ?? $fat['link_asaas'] ?? '',
                'status'              => $inv['status'] ?? $fat['status'] ?? '',
                'dias_restantes'      => $inv['days_until_due'] ?? $fat['dias_restantes'] ?? '',
                'nfse_numero'         => $nfseNumero,
                'nfse_link'           => $nfseLink,
                'nfse_bloco_html'     => $nfseBlocoHtml,
                'nfse_linha_html'     => $nfseLinhaHtml,
                'nfse_texto_whatsapp' => $nfseTextoWpp,
                'projeto_linha_html'  => $fat['projeto_linha_html'] ?? '',
                'itens_bloco_html'    => $fat['itens_bloco_html'] ?? '',
                'mensagem_bloco_html' => $fat['mensagem_bloco_html'] ?? '',
            ], $fat);
            $context['fatura']['nfse_bloco_html']     = $nfseBlocoHtml;
            $context['fatura']['nfse_linha_html']     = $nfseLinhaHtml;
            $context['fatura']['nfse_texto_whatsapp'] = $nfseTextoWpp;
        }
        if (isset($context['user'])) {
            $context['responsavel'] = [
                'nome' => $context['user']['name'] ?? '',
                'email' => $context['user']['email'] ?? ''
            ];
        }
        if (isset($context['hosting'])) {
            $context['hospedagem'] = [
                'dominio' => $context['hosting']['domain'] ?? '',
                'plano' => $context['hosting']['plan'] ?? '',
                'usuario' => $context['hosting']['username'] ?? ''
            ];
        }
        if (isset($context['subscription'])) {
            $context['assinatura'] = [
                'valor' => $context['subscription']['value'] ?? '',
                'id' => $context['subscription']['id'] ?? ''
            ];
        }

        // Suporte e sanitização para contexto de tarefas
        if (isset($context['tarefa']) || isset($context['task'])) {
            $rawHtml = $context['tarefa']['descricao_html'] 
                    ?? $context['task']['descricao_html'] 
                    ?? $context['tarefa']['descricao'] 
                    ?? $context['task']['description'] 
                    ?? '';
            $rawText = $context['tarefa']['descricao'] 
                    ?? $context['task']['description'] 
                    ?? $context['tarefa']['descricao_html'] 
                    ?? '';

            $cleanHtml = self::formatTaskDescriptionHtml((string)$rawHtml);
            $cleanText = self::formatTaskDescriptionText((string)$rawText);

            if (isset($context['tarefa'])) {
                $context['tarefa']['descricao_html'] = $cleanHtml;
                $context['tarefa']['descricao']      = $cleanText;
            }
            if (isset($context['task'])) {
                $context['task']['descricao_html'] = $cleanHtml;
                $context['task']['description']    = $cleanText;
            }
        }

        return $context;
    }

    private function buildFullEmail(string $bodyHtml, array $context): string {
        $logoUrl     = htmlspecialchars($context['logo_url'] ?? $this->logoUrl);
        $companyName = htmlspecialchars($context['company_name'] ?? $this->companyName);
        $companyEmail= htmlspecialchars($context['company_email'] ?? '');
        $appUrl      = htmlspecialchars($context['site_url'] ?? $this->appUrl);
        $year        = date('Y');
        $brandColor  = $this->brandColor;

        // Check if body already contains full HTML
        if (stripos($bodyHtml, '<!DOCTYPE') !== false || stripos($bodyHtml, '<html') !== false) {
            return $bodyHtml;
        }

        // Try to use DB layout first
        $dbHeader = $this->getLayoutFromDb('header');
        $dbFooter = $this->getLayoutFromDb('footer');

        if ($dbHeader || $dbFooter) {
            $header = $dbHeader ? $this->renderString($dbHeader, $context) : '';
            $footer = $dbFooter ? $this->renderString($dbFooter, $context) : '';
            return $header . $bodyHtml . $footer;
        }

        // Build premium default layout
        return $this->getDefaultHeader($logoUrl, $companyName, $brandColor)
            . $bodyHtml
            . $this->getDefaultFooter($companyName, $companyEmail, $appUrl, $year, $brandColor);
    }

    private function getDefaultHeader(string $logoUrl, string $companyName, string $brandColor): string {
        return '<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>' . $companyName . '</title>
</head>
<body style="margin:0;padding:0;background:#eef2f7;font-family:-apple-system,\'Segoe UI\',Roboto,Arial,sans-serif;color:#0f172a;">
<div style="max-width:600px;margin:24px auto;background:#ffffff;border-radius:20px;overflow:hidden;box-shadow:0 12px 40px rgba(15,23,42,0.15);">
  <div style="background:linear-gradient(135deg,#0f172a 0%,#1e3a8a 55%,#1d4ed8 100%);padding:32px 32px 26px;text-align:center;">
    <div style="display:inline-block;background:#ffffff;border-radius:14px;padding:10px 18px;margin-bottom:14px;">
      <img src="' . $logoUrl . '" alt="' . $companyName . '" height="32" style="display:block;">
    </div>
    <div style="width:56px;height:3px;background:#2dd4bf;margin:10px auto 0;border-radius:2px;"></div>
  </div>
  <div style="padding:32px;font-size:15px;line-height:1.6;">';
    }

    private function getDefaultFooter(string $companyName, string $companyEmail, string $appUrl, string $year, string $brandColor): string {
        return '
  </div>
  <div style="background:#0f172a;padding:30px 32px;text-align:center;">
    <p style="margin:0 0 6px;color:#94a3b8;font-size:13px;">Dúvidas? Estamos à disposição para ajudar.</p>
    <p style="margin:0 0 16px;"><a href="mailto:' . $companyEmail . '" style="color:#5eead4;text-decoration:none;font-size:13px;font-weight:bold;">' . $companyEmail . '</a></p>
    <div style="border-top:1px solid #1e293b;padding-top:14px;margin-top:6px;">
      <p style="margin:0;color:#64748b;font-size:11px;">&copy; ' . $year . ' ' . $companyName . '. Todos os direitos reservados.</p>
    </div>
  </div>
</div>
</body>
</html>';
    }

    private function getLayoutFromDb(string $type): ?string {
        try {
            $pdo  = Database::getInstance()->getConnection();
            $stmt = $pdo->prepare("SELECT html_content FROM email_layouts WHERE layout_key = ?");
            $stmt->execute([$type]);
            $result = $stmt->fetchColumn();
            return $result ?: null;
        } catch (Exception $e) {
            return null;
        }
    }

    public function renderString(?string $value, array $context = []): string {
        if ($value === null || $value === '') {
            return '';
        }
        // Suporte a triple braces {{{var}}} para HTML bruto sem escape
        $value = preg_replace_callback('/\{\{\{\s*([a-zA-Z0-9_\.]+)\s*\}\}\}/', function ($matches) use ($context) {
            $path     = $matches[1] ?? '';
            $resolved = $this->resolvePath($context, $path);
            if (is_array($resolved) || is_object($resolved)) {
                return '';
            }
            return (string)$resolved;
        }, $value);

        // Suporte normal a {{var}} com escape exceto para chaves terminadas em _html ou _raw
        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_\.]+)\s*\}\}/', function ($matches) use ($context) {
            $path     = $matches[1] ?? '';
            $resolved = $this->resolvePath($context, $path);
            if (is_array($resolved) || is_object($resolved)) {
                return '';
            }
            if (str_ends_with($path, '_html') || str_ends_with($path, '_raw')) {
                return (string)$resolved;
            }
            return htmlspecialchars((string)$resolved, ENT_QUOTES, 'UTF-8');
        }, $value);
    }

    private function resolvePath(array $context, string $path) {
        if ($path === '') return '';
        $parts   = explode('.', $path);
        $current = $context;
        foreach ($parts as $part) {
            if (is_array($current) && array_key_exists($part, $current)) {
                $current = $current[$part];
                continue;
            }
            return '';
        }
        return $current;
    }

    /**
     * Sanitiza e formata a descrição da tarefa para renderização limpa no HTML do e-mail.
     * Elimina <font color="#cccccc">, inline styles de cor/fundo desbotados e tags nocivas,
     * preservando a estrutura legível em qualquer cliente de e-mail.
     */
    public static function formatTaskDescriptionHtml(?string $rawDesc): string {
        $desc = trim((string)$rawDesc);
        if ($desc === '') {
            return '<em style="color:#94a3b8;">Sem descrição adicional.</em>';
        }

        // 1. Se estiver escapado com entidades HTML (&lt;div&gt; etc.), decodifica antes
        if (preg_match('/&lt;(div|p|span|font|b|strong|br|ul|li|ol|table)[^&]*&gt;/i', $desc)) {
            $desc = html_entity_decode($desc, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        // 2. Se for texto puro sem nenhuma tag HTML
        if (strip_tags($desc) === $desc) {
            return nl2br(htmlspecialchars($desc, ENT_QUOTES, 'UTF-8'));
        }

        // 3. Remove tags executáveis ou estruturais perigosas
        $desc = preg_replace('/<(script|style|iframe|object|embed|applet|meta|link)[^>]*>.*?<\/\1>/is', '', $desc);
        $desc = preg_replace('/<(script|style|iframe|object|embed|applet|meta|link)[^>]*>/is', '', $desc);

        // 4. Remove handlers de eventos JS
        $desc = preg_replace('/\s+on[a-z]+\s*=\s*(["\'][^"\']*["\']|[^\s>]+)/i', '', $desc);

        // 5. Remove tags <font ...> e </font> completamente (elimina o <font color="#cccccc"> de editores escuros)
        $desc = preg_replace('/<\/?font[^>]*>/i', '', $desc);

        // 6. Limpa estilos de cor, fonte ou fundo que conflitem com o layout claro do e-mail
        $desc = preg_replace_callback('/style=(["\'])(.*?)\1/i', function ($m) {
            $style = $m[2];
            $style = preg_replace('/\bcolor\s*:\s*([^;]+);?/i', '', $style);
            $style = preg_replace('/\bbackground(-color)?\s*:\s*([^;]+);?/i', '', $style);
            $style = preg_replace('/\bfont-family\s*:\s*([^;]+);?/i', '', $style);
            $style = trim($style);
            return $style !== '' ? 'style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"' : '';
        }, $desc);

        // 7. Permite apenas tags seguras de formatação
        $allowedTags = '<p><div><br><span><strong><b><em><i><u><s><strike><ul><ol><li><a><blockquote><code><pre><table><tr><td><th><tbody><thead><tfoot><hr><h1><h2><h3><h4><h5><h6>';
        $desc = strip_tags($desc, $allowedTags);

        // 8. Melhora legibilidade de <div> e <p>
        $desc = preg_replace('/<div(?![^>]*style=)([^>]*)>/i', '<div style="margin: 0 0 6px 0; line-height: 1.6;" $1>', $desc);
        $desc = preg_replace('/<p(?![^>]*style=)([^>]*)>/i', '<p style="margin: 0 0 8px 0; line-height: 1.6;" $1>', $desc);

        // 9. Links sempre em nova aba com cor legível
        $desc = preg_replace('/<a\s+(?![^>]*target=)([^>]+)>/i', '<a target="_blank" style="color:#2563eb;text-decoration:underline;" $1>', $desc);

        $desc = trim($desc);
        return $desc !== '' ? $desc : '<em style="color:#94a3b8;">Sem descrição adicional.</em>';
    }

    /**
     * Converte a descrição da tarefa para texto puro limpo (sem tags HTML).
     */
    public static function formatTaskDescriptionText(?string $rawDesc): string {
        $desc = trim((string)$rawDesc);
        if ($desc === '') {
            return 'Sem descrição adicional.';
        }
        if (preg_match('/&lt;(div|p|span|font|b|strong|br|ul|li|ol|table)[^&]*&gt;/i', $desc)) {
            $desc = html_entity_decode($desc, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $desc = preg_replace('/<(p|div|tr|li|h[1-6])[^>]*>/i', "\n", $desc);
        $desc = preg_replace('/<br\s*\/?>/i', "\n", $desc);
        $text = strip_tags($desc);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return trim($text) ?: 'Sem descrição adicional.';
    }

    public static function buildPreviewContext(): array {
        return [
            'cliente'    => ['id' => 1, 'nome' => 'João Silva', 'email' => 'joao@exemplo.com'],
            'projeto'    => ['id' => 42, 'nome' => 'Site Institucional', 'status' => 'em_progresso', 'url' => 'https://painel.3pixeldesign.com.br/projeto/42'],
            'ticket'     => ['id' => 12, 'assunto' => 'Erro ao acessar o painel', 'status' => 'open', 'mensagem' => 'Estou com problema ao entrar no sistema.',
                             'url' => 'https://painel.3pixeldesign.com.br/suporte.php?id=12'],
            'responsavel'=> ['nome' => 'Equipe 3 Pixel', 'email' => 'suporte@3pixeldesign.com.br'],
            'fatura'     => ['id' => 99, 'valor' => 'R$ 299,90', 'vencimento' => date('d/m/Y', strtotime('+5 days')),
                             'link' => 'https://painel.3pixeldesign.com.br/fatura/99', 'descricao' => 'Manutenção Mensal - Março 2026'],
            'hospedagem' => ['dominio' => 'meusite.com.br', 'plano' => 'Pro', 'status' => 'ACTIVE',
                             'url' => 'https://painel.3pixeldesign.com.br/hospedagem'],
            'tarefa'     => [
                'id'             => 101,
                'titulo'         => 'Desenvolvimento da Landing Page',
                'prioridade'     => 'Alta',
                'prazo'          => date('d/m/Y', strtotime('+3 days')),
                'concluida_em'   => date('d/m/Y H:i'),
                'descricao'      => 'Criação e publicação do layout responsivo com formulário de contato integrado.',
                'descricao_html' => '<div style="margin: 0 0 6px 0; line-height: 1.6;">Criação e publicação do layout responsivo com formulário de contato integrado.</div>'
            ],
            'company_name'  => '3 Pixel Design',
            'company_email' => 'contato@3pixeldesign.com.br',
            'site_url'      => 'https://painel.3pixeldesign.com.br',
            'logo_url'      => 'https://painel.3pixeldesign.com.br/assets/img/logo_login.png',
            'data_atual'    => date('d/m/Y'),
            'ano_atual'     => date('Y'),
            'brand_color'   => '#6366f1',
        ];
    }
}
?>
