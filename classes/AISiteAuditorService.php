<?php
/**
 * AISiteAuditorService (V2) - Consultor & Auditor Visual de Sites Existentes (Estilo GTmetrix Executivo)
 *
 * - Captura o PRINT REAL DA PRIMEIRA DOBRA (1366x800) e salva em uploads/agency360/audits/
 * - Envia a imagem da 1ª dobra para a Visão Multimodal do Gemini avaliar Layout, Design e Autoridade
 * - Avalia 7 Pilares Estratégicos: Layout & Design, Performance, SEO Google, SEO com IA,
 *   Conversão & WhatsApp, Anúncios & Remarketing e Prova Social & Redes
 * - Gera link público curto e elegante (/raio-x/nome-da-empresa) e narrativa 100% sem jargão técnico:
 *   1º Apresenta as Dores Reais no bolso do cliente -> 2º Mostra como a 3 Pixel resolve cada uma.
 */

require_once __DIR__ . '/Agency360Schema.php';
require_once __DIR__ . '/AgentEngine.php';
require_once __DIR__ . '/WhatsAppService.php';
require_once __DIR__ . '/MailSender.php';

class AISiteAuditorService {
    private $pdo;
    private $engine;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?: Database::getInstance()->getConnection();
        Agency360Schema::ensure($this->pdo);
        $this->engine = AgentEngine::getInstance($this->pdo);
    }

    /**
     * Executa a auditoria completa (Captura de Print da 1ª Dobra + Sinais + Visão IA + Narrativa Comercial)
     */
    public function runAudit(array $input, ?int $userId = null): array {
        $rawUrl = trim((string)($input['url'] ?? ''));
        if ($rawUrl === '') {
            throw new Exception('Informe o endereço do site que deseja analisar.');
        }

        $normalizedUrl = $this->normalizeAndValidateUrl($rawUrl);
        $parsedUrl = parse_url($normalizedUrl);
        $domain = strtolower(preg_replace('/^www\./i', '', $parsedUrl['host'] ?? $rawUrl));

        $leadId = !empty($input['lead_id']) ? (int)$input['lead_id'] : null;
        $clientId = !empty($input['client_id']) ? (int)$input['client_id'] : null;
        $targetName = trim((string)($input['target_name'] ?? ''));
        $targetEmail = trim((string)($input['target_email'] ?? ''));
        $targetPhone = trim((string)($input['target_phone'] ?? ''));

        if ($clientId) {
            $stmtC = $this->pdo->prepare("SELECT name, email, phone, mobile_phone FROM clients WHERE id = ? LIMIT 1");
            $stmtC->execute([$clientId]);
            if ($cRow = $stmtC->fetch(PDO::FETCH_ASSOC)) {
                if ($targetName === '') $targetName = $cRow['name'] ?? '';
                if ($targetEmail === '') $targetEmail = $cRow['email'] ?? '';
                if ($targetPhone === '') $targetPhone = $cRow['mobile_phone'] ?: ($cRow['phone'] ?? '');
            }
        } elseif ($leadId) {
            $stmtL = $this->pdo->prepare("SELECT * FROM leads WHERE id = ? LIMIT 1");
            $stmtL->execute([$leadId]);
            if ($lRow = $stmtL->fetch(PDO::FETCH_ASSOC)) {
                if ($targetName === '') $targetName = ($lRow['company_name'] ?? '') ?: ($lRow['name'] ?? '');
                if ($targetEmail === '') $targetEmail = $lRow['email'] ?? '';
                if ($targetPhone === '') $targetPhone = ($lRow['mobile_phone'] ?? '') ?: ($lRow['phone'] ?? '');
            }
        }

        if ($targetName === '') {
            $domainBase = explode('.', $domain)[0] ?? $domain;
            $targetName = ucwords(str_replace(['-', '_'], ' ', $domainBase));
        }

        // 1. Gerar Token e Slug amigável (/raio-x/clinica-sorriso-8f2a)
        $publicToken = bin2hex(random_bytes(20));
        $publicSlug = $this->generateFriendlySlug($targetName ?: $domain, $domain);
        $publicUrl = $this->buildPublicReportUrl($publicSlug, $publicToken);

        // 2. Varredura Técnica Real na URL
        $tech = $this->scanWebsiteTechnical($normalizedUrl);

        // 3. Capturar Print Real da Primeira Dobra (estilo GTmetrix) e salvar em uploads/agency360/audits/
        $screenshotData = $this->captureFirstFoldScreenshot($tech['final_url'] ?: $normalizedUrl, $publicSlug);
        $screenshotPath = $screenshotData['public_path'];

        // 4. Calcular notas base dos 7 pilares (0 a 100)
        $scores = $this->calculateSevenPillarsScores($tech);

        // 5. Consultoria Visual + Comercial via Gemini Vision (analisa a foto real da 1ª dobra + sinais)
        $aiDiagnosis = $this->generateExecutiveConsultation(
            $targetName,
            $domain,
            $tech,
            $scores,
            $publicUrl,
            $screenshotData['inline_image']
        );

        // Se a IA visual atribuiu uma nota refinada de Layout olhando o print da 1ª dobra, mesclar com peso alto!
        if (!empty($aiDiagnosis['visual_layout_score']) && is_numeric($aiDiagnosis['visual_layout_score'])) {
            $aiLayout = max(18, min(98, (int)$aiDiagnosis['visual_layout_score']));
            $scores['layout'] = (int)round(($aiLayout * 0.7) + ($scores['layout'] * 0.3));
            $scores['overall'] = $this->computeWeightedOverall($scores);
        }

        $whatsappPitch = str_replace('{PUBLIC_LINK}', $publicUrl, $aiDiagnosis['whatsapp_pitch'] ?? '');
        if (strpos($whatsappPitch, $publicUrl) === false) {
            $whatsappPitch .= "\n\nVeja a análise visual que preparei para vocês:\n" . $publicUrl;
        }

        $emailSubject = $aiDiagnosis['email_subject'] ?: "Análise Estratégica do site da {$targetName} — 3 Pixel Design";
        $emailHtml = $this->buildBrandedAuditEmailHtml($targetName, $domain, $scores, $aiDiagnosis, $publicUrl, $screenshotPath);
        $requesterIp = !empty($input['requester_ip']) ? substr(trim((string)$input['requester_ip']), 0, 45) : null;

        // 6. Salvar na tabela ai_site_audits
        $stmtIns = $this->pdo->prepare("
            INSERT INTO ai_site_audits (
                public_token, public_slug, url, domain, lead_id, client_id,
                target_name, target_email, target_phone, screenshot_path,
                overall_score, layout_score, performance_score, seo_score, ai_geo_score,
                ads_tracking_score, conversion_score, security_score, social_reputation_score,
                technical_json, ai_diagnosis_json,
                whatsapp_pitch, email_subject, email_html,
                created_by, requester_ip
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?,
                ?, ?, ?,
                ?, ?
            )
        ");

        $stmtIns->execute([
            $publicToken,
            $publicSlug,
            $tech['final_url'] ?: $normalizedUrl,
            $domain,
            $leadId,
            $clientId,
            $targetName,
            $targetEmail ?: null,
            $targetPhone ?: null,
            $screenshotPath,
            $scores['overall'],
            $scores['layout'],
            $scores['performance'],
            $scores['seo'],
            $scores['ai_geo'],
            $scores['ads_tracking'],
            $scores['conversion'],
            $scores['security'],
            $scores['social_reputation'],
            json_encode($tech, JSON_UNESCAPED_UNICODE),
            json_encode($aiDiagnosis, JSON_UNESCAPED_UNICODE),
            $whatsappPitch,
            $emailSubject,
            $emailHtml,
            $userId,
            $requesterIp
        ]);

        $auditId = (int)$this->pdo->lastInsertId();

        // 7. Salvar cópia de auditoria em uploads/agency360/audits/{YYYY-MM}/
        try {
            $auditDir = Agency360Schema::getAuditStoragePath();
            @file_put_contents($auditDir . "/audit_{$auditId}_{$publicSlug}.json", json_encode([
                'audit_id' => $auditId,
                'slug' => $publicSlug,
                'domain' => $domain,
                'target_name' => $targetName,
                'screenshot_path' => $screenshotPath,
                'scores' => $scores,
                'diagnosis' => $aiDiagnosis,
                'public_url' => $publicUrl,
                'generated_at' => date('c')
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (Throwable $e) {}

        return $this->getAuditById($auditId);
    }

    /**
     * Gera um slug limpo, curto e amigável: ex. "clinica-sorriso-a4f9"
     */
    private function generateFriendlySlug(string $name, string $domain): string {
        $base = trim($name) !== '' ? $name : explode('.', $domain)[0];
        $map = [
            'á'=>'a','à'=>'a','ã'=>'a','â'=>'a','ä'=>'a','Á'=>'a','À'=>'a','Ã'=>'a','Â'=>'a',
            'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','É'=>'e','È'=>'e','Ê'=>'e',
            'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','Í'=>'i','Ì'=>'i','Î'=>'i',
            'ó'=>'o','ò'=>'o','õ'=>'o','ô'=>'o','ö'=>'o','Ó'=>'o','Ò'=>'o','Õ'=>'o','Ô'=>'o',
            'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','Ú'=>'u','Ù'=>'u','Û'=>'u',
            'ç'=>'c','Ç'=>'c','ñ'=>'n','Ñ'=>'n'
        ];
        $slug = strtolower(strtr($base, $map));
        $slug = preg_replace('/\.(com|br|net|org|med|adv|arq|eng|ind|loja)\b/', '', $slug);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        $slug = trim($slug, '-');
        if ($slug === '' || strlen($slug) < 2) {
            $slug = 'empresa';
        }
        $slug = substr($slug, 0, 42);
        $shortCode = substr(bin2hex(random_bytes(3)), 0, 4);

        return "{$slug}-{$shortCode}";
    }

    /**
     * Captura o Print Real da Primeira Dobra (1366x800 Desktop Hero) em cascata resiliente,
     * salva localmente em uploads/agency360/audits/{YYYY-MM}/ e prepara base64 para o Gemini Vision!
     */
    private function captureFirstFoldScreenshot(string $targetUrl, string $slug): array {
        $auditDir = Agency360Schema::getAuditStoragePath();
        $ym = date('Y-m');

        // Provedor 1: Microlink Headless Chromium (1366x800 - 1ª dobra nítida estilo GTmetrix)
        try {
            $apiUrl = 'https://api.microlink.io/?url=' . rawurlencode($targetUrl)
                    . '&screenshot=true&meta=false&viewport.width=1366&viewport.height=800&viewport.deviceScaleFactor=1';
            $ch = curl_init($apiUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => 14,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; 3PixelAuditor/2.0)'
            ]);
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($code === 200 && $res) {
                $json = json_decode($res, true);
                $shotUrl = $json['data']['screenshot']['url'] ?? '';
                if ($shotUrl !== '') {
                    $downloaded = $this->downloadAndVerifyImage($shotUrl);
                    if ($downloaded) {
                        $ext = $downloaded['ext'];
                        $filename = "shot_{$slug}.{$ext}";
                        @file_put_contents($auditDir . '/' . $filename, $downloaded['bytes']);
                        return [
                            'public_path'  => "uploads/agency360/audits/{$ym}/{$filename}",
                            'inline_image' => [
                                'mime_type' => $downloaded['mime'],
                                'data'      => base64_encode($downloaded['bytes'])
                            ]
                        ];
                    }
                }
            }
        } catch (Throwable $e) {}

        // Provedor 2: Google PageSpeed Desktop FullPageScreenshot (recorte / imagem oficial Lighthouse)
        try {
            $psiUrl = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?strategy=desktop&category=performance&url=' . rawurlencode($targetUrl);
            $ch2 = curl_init($psiUrl);
            curl_setopt_array($ch2, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_SSL_VERIFYPEER => false
            ]);
            $psiRes = curl_exec($ch2);
            $psiCode = (int)curl_getinfo($ch2, CURLINFO_HTTP_CODE);
            curl_close($ch2);

            if ($psiCode === 200 && $psiRes) {
                $psiJson = json_decode($psiRes, true);
                $dataUri = $psiJson['lighthouseResult']['fullPageScreenshot']['screenshot']['data']
                        ?? ($psiJson['lighthouseResult']['audits']['final-screenshot']['details']['data'] ?? '');
                if (preg_match('#^data:(image/[a-z]+);base64,(.+)$#i', $dataUri, $m)) {
                    $mime = strtolower($m[1]);
                    $bytes = base64_decode($m[2]);
                    if ($bytes && strlen($bytes) > 3000) {
                        $ext = (strpos($mime, 'png') !== false) ? 'png' : 'jpg';
                        $filename = "shot_{$slug}.{$ext}";
                        @file_put_contents($auditDir . '/' . $filename, $bytes);
                        return [
                            'public_path'  => "uploads/agency360/audits/{$ym}/{$filename}",
                            'inline_image' => [
                                'mime_type' => $mime,
                                'data'      => base64_encode($bytes)
                            ]
                        ];
                    }
                }
            }
        } catch (Throwable $e) {}

        // Provedor 3: Thum.io Direct First-Fold Capture (1280x800)
        try {
            $thumUrl = 'https://image.thum.io/get/width/1280/crop/800/noanimate/' . $targetUrl;
            $downloaded = $this->downloadAndVerifyImage($thumUrl);
            if ($downloaded) {
                $ext = $downloaded['ext'];
                $filename = "shot_{$slug}.{$ext}";
                @file_put_contents($auditDir . '/' . $filename, $downloaded['bytes']);
                return [
                    'public_path'  => "uploads/agency360/audits/{$ym}/{$filename}",
                    'inline_image' => [
                        'mime_type' => $downloaded['mime'],
                        'data'      => base64_encode($downloaded['bytes'])
                    ]
                ];
            }
        } catch (Throwable $e) {}

        // Fallback final dinâmico (WordPress mShots — renderiza direto no navegador sem quebrar)
        return [
            'public_path'  => 'https://s.wordpress.com/mshots/v1/' . rawurlencode($targetUrl) . '?w=1280&h=800',
            'inline_image' => null
        ];
    }

    private function downloadAndVerifyImage(string $imgUrl): ?array {
        $ch = curl_init($imgUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 4,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; 3PixelAuditor/2.0)'
        ]);
        $bytes = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code !== 200 || !$bytes || strlen($bytes) < 4096 || strlen($bytes) > 4 * 1024 * 1024) {
            return null;
        }

        // Validar magic bytes reais (PNG, JPEG ou WebP)
        if (substr($bytes, 0, 4) === "\x89PNG") {
            return ['bytes' => $bytes, 'mime' => 'image/png', 'ext' => 'png'];
        }
        if (substr($bytes, 0, 3) === "\xFF\xD8\xFF") {
            return ['bytes' => $bytes, 'mime' => 'image/jpeg', 'ext' => 'jpg'];
        }
        if (substr($bytes, 0, 4) === "RIFF" && substr($bytes, 8, 4) === "WEBP") {
            return ['bytes' => $bytes, 'mime' => 'image/webp', 'ext' => 'webp'];
        }

        return null;
    }

    /**
     * Normaliza URL e aplica proteção anti-SSRF
     */
    private function normalizeAndValidateUrl(string $rawUrl): string {
        if (!preg_match('#^https?://#i', $rawUrl)) {
            $rawUrl = 'https://' . ltrim($rawUrl, '/');
        }

        $parts = parse_url($rawUrl);
        if (!$parts || empty($parts['host'])) {
            throw new Exception('Endereço inválido. Exemplo: suaempresa.com.br');
        }

        $host = strtolower($parts['host']);
        if (in_array($host, ['localhost', '127.0.0.1', '0.0.0.0', '::1'], true) || strpos($host, '.') === false) {
            throw new Exception('Domínio inválido ou local não permitido.');
        }

        $resolvedIp = @gethostbyname($host);
        if ($resolvedIp && filter_var($resolvedIp, FILTER_VALIDATE_IP)) {
            $isPublic = filter_var(
                $resolvedIp,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if ($isPublic === false) {
                throw new Exception('O domínio informado aponta para uma rede interna inválida.');
            }
        }

        $scheme = strtolower($parts['scheme'] ?? 'https');
        if (!in_array($scheme, ['http', 'https'], true)) {
            $scheme = 'https';
        }

        $path = $parts['path'] ?? '/';
        $query = !empty($parts['query']) ? ('?' . $parts['query']) : '';

        return "{$scheme}://{$host}{$path}{$query}";
    }

    /**
     * Scanner Técnico Silencioso (serve de base factual para os 7 pilares, sem expor jargões ao cliente)
     */
    private function scanWebsiteTechnical(string $url): array {
        $parsed = parse_url($url);
        $host = $parsed['host'] ?? '';
        $origin = ($parsed['scheme'] ?? 'https') . '://' . $host;

        $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
            CURLOPT_HEADERFUNCTION => function ($curl, $headerLine) use (&$respHeaders) {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            }
        ]);

        $html = curl_exec($ch);
        $curlErr = curl_error($ch);
        $info = curl_getinfo($ch);
        curl_close($ch);

        if (($html === false || empty($info['http_code'])) && stripos($url, 'https://') === 0) {
            $httpFallbackUrl = 'http://' . substr($url, 8);
            $ch2 = curl_init($httpFallbackUrl);
            curl_setopt_array($ch2, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_TIMEOUT        => 12,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_ENCODING       => '',
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; 3PixelAuditor/2.0)'
            ]);
            $html = curl_exec($ch2);
            $curlErr = curl_error($ch2);
            $info = curl_getinfo($ch2);
            curl_close($ch2);
        }

        if ($html === false || (int)($info['http_code'] ?? 0) === 0) {
            throw new Exception("Não conseguimos abrir o site ({$host}). Confira se o endereço está digitado corretamente e no ar. (" . ($curlErr ?: 'Sem resposta') . ")");
        }

        $finalUrl = $info['url'] ?? $url;
        $isHttps = stripos($finalUrl, 'https://') === 0;
        $ttfbMs = (int)round(($info['starttransfer_time'] ?? 0) * 1000);
        $totalTimeMs = (int)round(($info['total_time'] ?? 0) * 1000);
        $htmlSizeKb = round(strlen((string)$html) / 1024, 1);

        $sslInfo = $this->checkSslCertificate($host);
        $hasRobotsTxt = $this->checkUrlExists($origin . '/robots.txt');
        $hasLlmsTxt = $this->checkUrlExists($origin . '/llms.txt');
        $domSignals = $this->parseHtmlSignals((string)$html);
        $psiMobileScore = $this->tryFetchPageSpeedScore($finalUrl);

        return array_merge([
            'requested_url'      => $url,
            'final_url'          => $finalUrl,
            'http_code'          => (int)($info['http_code'] ?? 200),
            'is_https'           => $isHttps,
            'ssl_valid'          => $sslInfo['valid'],
            'ssl_days_remaining' => $sslInfo['days_remaining'],
            'ttfb_ms'            => $ttfbMs,
            'total_time_ms'      => $totalTimeMs,
            'load_seconds'       => round(max(0.4, ($totalTimeMs / 1000) * 1.45), 1),
            'html_size_kb'       => $htmlSizeKb,
            'pagespeed_mobile'   => $psiMobileScore,
            'has_hsts'           => isset($respHeaders['strict-transport-security']),
            'has_robots_txt'     => $hasRobotsTxt,
            'has_llms_txt'       => $hasLlmsTxt,
        ], $domSignals);
    }

    private function checkSslCertificate(string $host): array {
        $result = ['valid' => false, 'days_remaining' => null];
        try {
            $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false]]);
            $client = @stream_socket_client("ssl://{$host}:443", $errno, $errstr, 4, STREAM_CLIENT_CONNECT, $ctx);
            if ($client) {
                $params = stream_context_get_params($client);
                fclose($client);
                if (!empty($params['options']['ssl']['peer_certificate'])) {
                    $cert = @openssl_x509_parse($params['options']['ssl']['peer_certificate']);
                    if ($cert && !empty($cert['validTo_time_t'])) {
                        $days = (int)floor(($cert['validTo_time_t'] - time()) / 86400);
                        $result['days_remaining'] = $days;
                        $result['valid'] = ($days > 0);
                    }
                }
            }
        } catch (Throwable $e) {}
        return $result;
    }

    private function checkUrlExists(string $checkUrl): bool {
        $ch = curl_init($checkUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 2,
            CURLOPT_TIMEOUT        => 4,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; 3PixelAuditor/2.0)'
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = strtolower((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
        curl_close($ch);

        if ($code !== 200 || empty($body)) return false;
        if (strpos($contentType, 'text/html') !== false && stripos($body, '<html') !== false) return false;
        return strlen(trim($body)) > 10;
    }

    private function parseHtmlSignals(string $html): array {
        $htmlLower = strtolower($html);

        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        $xpath = new DOMXPath($dom);

        $title = '';
        $titleNodes = $dom->getElementsByTagName('title');
        if ($titleNodes->length > 0) {
            $title = trim(preg_replace('/\s+/', ' ', $titleNodes->item(0)->textContent));
        }

        $metaDescription = '';
        $hasViewport = false;
        $hasOgTitle = false;
        $hasOgImage = false;
        foreach ($dom->getElementsByTagName('meta') as $meta) {
            $name = strtolower(trim($meta->getAttribute('name')));
            $prop = strtolower(trim($meta->getAttribute('property')));
            $content = trim($meta->getAttribute('content'));
            if ($name === 'description' && $metaDescription === '') $metaDescription = $content;
            if ($name === 'viewport' && $content !== '') $hasViewport = true;
            if ($prop === 'og:title' && $content !== '') $hasOgTitle = true;
            if ($prop === 'og:image' && $content !== '') $hasOgImage = true;
        }

        $hasCanonical = false;
        foreach ($dom->getElementsByTagName('link') as $link) {
            if (strtolower(trim($link->getAttribute('rel'))) === 'canonical' && trim($link->getAttribute('href')) !== '') {
                $hasCanonical = true;
                break;
            }
        }

        $h1Nodes = $dom->getElementsByTagName('h1');
        $h1Count = $h1Nodes->length;
        $firstH1 = $h1Count > 0 ? trim(preg_replace('/\s+/', ' ', $h1Nodes->item(0)->textContent)) : '';
        $h2Count = $dom->getElementsByTagName('h2')->length;

        $schemaTypes = [];
        $ldNodes = $xpath->query('//script[@type="application/ld+json"]');
        if ($ldNodes) {
            foreach ($ldNodes as $node) {
                $decoded = json_decode(trim($node->textContent), true);
                if (is_array($decoded)) {
                    if (!empty($decoded['@type'])) {
                        $schemaTypes = array_merge($schemaTypes, (array)$decoded['@type']);
                    } elseif (!empty($decoded['@graph']) && is_array($decoded['@graph'])) {
                        foreach ($decoded['@graph'] as $g) {
                            if (!empty($g['@type'])) $schemaTypes = array_merge($schemaTypes, (array)$g['@type']);
                        }
                    }
                }
            }
        }
        $schemaTypes = array_values(array_unique(array_filter($schemaTypes)));

        $imgNodes = $dom->getElementsByTagName('img');
        $totalImages = $imgNodes->length;
        $imagesWithoutAlt = 0;
        $modernImages = 0;
        foreach ($imgNodes as $img) {
            $alt = trim($img->getAttribute('alt'));
            $src = strtolower(trim($img->getAttribute('src') ?: $img->getAttribute('data-src')));
            if ($alt === '') $imagesWithoutAlt++;
            if (preg_match('/\.(webp|avif|svg)(\?|$)/i', $src)) $modernImages++;
        }

        // Pixels e Tags
        $hasMetaPixel = (strpos($htmlLower, 'connect.facebook.net') !== false || strpos($htmlLower, 'fbevents.js') !== false || strpos($htmlLower, 'fbq(') !== false);
        $hasGtm = (strpos($htmlLower, 'googletagmanager.com/gtm.js') !== false || (bool)preg_match('/GTM-[A-Z0-9]{4,}/', $html));
        $hasGa4 = ((bool)preg_match('/G-[A-Z0-9]{6,}/', $html) || strpos($htmlLower, 'gtag(') !== false || strpos($htmlLower, 'google-analytics.com') !== false);
        $hasGoogleAds = ((bool)preg_match('/AW-[0-9]{6,}/', $html) || strpos($htmlLower, 'googleadservices.com') !== false);

        // Conversão, Prova Social e Redes
        $hasWhatsappCta = (
            strpos($htmlLower, 'wa.me/') !== false ||
            strpos($htmlLower, 'api.whatsapp.com') !== false ||
            strpos($htmlLower, 'web.whatsapp.com') !== false ||
            strpos($htmlLower, 'whatsapp://') !== false ||
            strpos($htmlLower, 'joinchat') !== false ||
            strpos($htmlLower, 'qlwapp') !== false
        );

        $hasTestimonials = (bool)preg_match('/(depoimento|avaliaç|avaliac|o que dizem|clientes dizem|cases de sucesso|estrelas|google reviews)/iu', $html);
        $hasFaq = (bool)preg_match('/(perguntas frequentes|dúvidas frequentes|duvidas frequentes|\bfaq\b)/iu', $html);
        $hasVideo = (strpos($htmlLower, 'youtube.com/embed') !== false || strpos($htmlLower, 'vimeo.com') !== false || $dom->getElementsByTagName('video')->length > 0);

        $formsCount = $dom->getElementsByTagName('form')->length;
        $socialFound = [];
        $ctaCount = 0;

        foreach ($dom->getElementsByTagName('a') as $a) {
            $href = strtolower(trim($a->getAttribute('href')));
            $anchorText = mb_strtolower(trim($a->textContent));
            if (strpos($href, 'instagram.com/') !== false) $socialFound['Instagram'] = true;
            if (strpos($href, 'facebook.com/') !== false) $socialFound['Facebook'] = true;
            if (strpos($href, 'linkedin.com/') !== false) $socialFound['LinkedIn'] = true;
            if (strpos($href, 'youtube.com/') !== false) $socialFound['YouTube'] = true;
            if (strpos($href, 'tiktok.com/') !== false) $socialFound['TikTok'] = true;

            if (preg_match('/(orçamento|orcamento|fale conosco|falar com|agendar|whatsapp|solicitar|contratar|comprar|começar|especialista)/u', $anchorText)) {
                $ctaCount++;
            }
        }

        // Sinais estruturais de modernidade de layout
        $usesModernCss = (strpos($htmlLower, 'tailwind') !== false || strpos($htmlLower, 'grid') !== false || strpos($htmlLower, 'flex') !== false);
        $usesDeprecatedLayout = ($dom->getElementsByTagName('table')->length > 3 || strpos($htmlLower, '<marquee') !== false || strpos($htmlLower, '<font') !== false);

        $cms = 'Site Customizado';
        if (strpos($htmlLower, 'wp-content') !== false || strpos($htmlLower, 'wp-includes') !== false) {
            $cms = (strpos($htmlLower, 'elementor') !== false) ? 'WordPress + Elementor' : 'WordPress';
        } elseif (strpos($htmlLower, 'wix.com') !== false || strpos($htmlLower, 'wixstatic.com') !== false) {
            $cms = 'Wix';
        } elseif (strpos($htmlLower, 'cdn.shopify.com') !== false) {
            $cms = 'Shopify';
        } elseif (strpos($htmlLower, 'nuvemshop') !== false) {
            $cms = 'Nuvemshop';
        } elseif (strpos($htmlLower, 'webflow') !== false) {
            $cms = 'Webflow';
        }

        return [
            'cms_detected'          => $cms,
            'title'                 => mb_substr($title, 0, 180),
            'title_length'          => mb_strlen($title),
            'meta_description'      => mb_substr($metaDescription, 0, 300),
            'meta_desc_length'      => mb_strlen($metaDescription),
            'has_viewport'          => $hasViewport,
            'has_canonical'         => $hasCanonical,
            'has_og_tags'           => ($hasOgTitle && $hasOgImage),
            'h1_count'              => $h1Count,
            'first_h1'              => mb_substr($firstH1, 0, 160),
            'h2_count'              => $h2Count,
            'schema_types'          => $schemaTypes,
            'has_schema_jsonld'     => !empty($schemaTypes),
            'has_faq_section'       => $hasFaq,
            'has_testimonials'      => $hasTestimonials,
            'has_video'             => $hasVideo,
            'uses_modern_css'       => $usesModernCss,
            'uses_deprecated_html'  => $usesDeprecatedLayout,
            'total_images'          => $totalImages,
            'images_without_alt'    => $imagesWithoutAlt,
            'modern_images_count'   => $modernImages,
            'has_meta_pixel'        => $hasMetaPixel,
            'has_gtm'               => $hasGtm,
            'has_ga4'               => $hasGa4,
            'has_google_ads'        => $hasGoogleAds,
            'has_whatsapp_cta'      => $hasWhatsappCta,
            'forms_count'           => $formsCount,
            'cta_links_count'       => $ctaCount,
            'social_networks'       => array_keys($socialFound),
        ];
    }

    private function tryFetchPageSpeedScore(string $url): ?int {
        try {
            $apiKey = '';
            try {
                $stmt = $this->pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'pagespeed_api_key' LIMIT 1");
                $apiKey = trim((string)$stmt->fetchColumn());
            } catch (Throwable $e) {}

            $endpoint = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?strategy=mobile&category=performance&url=' . rawurlencode($url);
            if ($apiKey !== '') $endpoint .= '&key=' . rawurlencode($apiKey);

            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 6,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_SSL_VERIFYPEER => false
            ]);
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($code === 200 && $res) {
                $data = json_decode($res, true);
                $perf = $data['lighthouseResult']['categories']['performance']['score'] ?? null;
                if ($perf !== null) return (int)round(((float)$perf) * 100);
            }
        } catch (Throwable $e) {}
        return null;
    }

    /**
     * Calcula os 7 Pilares Estratégicos de Negócio (0 a 100)
     */
    private function calculateSevenPillarsScores(array $t): array {
        // 1. Layout, Design & Primeira Impressão (base estrutural; será refinado pela Visão do Gemini!)
        $layout = 42;
        if ($t['has_viewport']) $layout += 15;
        if ($t['uses_modern_css']) $layout += 12;
        if ($t['first_h1'] !== '' && mb_strlen($t['first_h1']) >= 12) $layout += 12;
        if ($t['modern_images_count'] > 0) $layout += 8;
        if ($t['has_og_tags']) $layout += 6;
        if ($t['uses_deprecated_html']) $layout -= 22;
        if (!$t['is_https']) $layout -= 15;
        $layout = max(18, min(95, $layout));

        // 2. Performance & Velocidade no Celular
        if ($t['pagespeed_mobile'] !== null) {
            $perf = (int)$t['pagespeed_mobile'];
        } else {
            $perf = 86;
            if ($t['ttfb_ms'] > 1800) $perf -= 26;
            elseif ($t['ttfb_ms'] > 900) $perf -= 14;
            elseif ($t['ttfb_ms'] > 500) $perf -= 6;
            if ($t['total_time_ms'] > 4000) $perf -= 20;
            elseif ($t['total_time_ms'] > 2200) $perf -= 10;
            if ($t['html_size_kb'] > 350) $perf -= 10;
            if ($t['total_images'] > 5 && $t['modern_images_count'] === 0) $perf -= 14;
        }
        $perf = max(14, min(100, $perf));

        // 3. SEO no Google (Busca Orgânica)
        $seo = 0;
        if ($t['title_length'] >= 20 && $t['title_length'] <= 68) $seo += 22;
        elseif ($t['title_length'] > 0) $seo += 10;
        if ($t['meta_desc_length'] >= 70 && $t['meta_desc_length'] <= 170) $seo += 20;
        elseif ($t['meta_desc_length'] > 0) $seo += 8;
        if ($t['h1_count'] === 1) $seo += 20;
        elseif ($t['h1_count'] > 1) $seo += 8;
        if ($t['has_canonical']) $seo += 10;
        if ($t['has_robots_txt']) $seo += 10;
        if ($t['has_og_tags']) $seo += 8;
        if ($t['total_images'] === 0 || ($t['images_without_alt'] / max(1, $t['total_images'])) <= 0.25) $seo += 10;
        $seo = max(12, min(100, $seo));

        // 4. SEO com IA (Visibilidade no ChatGPT, Gemini & Resumos de IA do Google)
        $geo = 10;
        if ($t['has_llms_txt']) $geo += 35;
        if ($t['has_schema_jsonld']) $geo += 28;
        if ($t['has_faq_section']) $geo += 14;
        if ($t['h2_count'] >= 3 && $t['meta_desc_length'] >= 60) $geo += 13;
        $geo = max(10, min(100, $geo));

        // 5. Poder de Conversão & WhatsApp
        $conv = 15;
        if ($t['has_whatsapp_cta']) $conv += 35;
        if ($t['cta_links_count'] >= 2) $conv += 20;
        elseif ($t['forms_count'] > 0) $conv += 12;
        if ($t['has_viewport']) $conv += 15;
        if ($t['has_testimonials'] || $t['has_video']) $conv += 15;
        $conv = max(15, min(100, $conv));

        // 6. Inteligência de Anúncios & Remarketing
        $ads = 0;
        if ($t['has_meta_pixel']) $ads += 35;
        if ($t['has_gtm']) $ads += 25;
        if ($t['has_ga4']) $ads += 20;
        if ($t['has_google_ads']) $ads += 20;
        $ads = max(8, min(100, $ads));

        // 7. Autoridade, Prova Social & Redes Sociais
        $social = 15;
        $netCount = count($t['social_networks'] ?? []);
        if ($netCount >= 2) $social += 35;
        elseif ($netCount === 1) $social += 20;
        if ($t['has_testimonials']) $social += 30;
        if ($t['has_video'] || $t['has_og_tags']) $social += 20;
        $social = max(15, min(100, $social));

        // Segurança (mantido como indicador complementar de confiança)
        $sec = ($t['is_https'] && $t['ssl_valid']) ? 92 : 25;

        $scores = [
            'layout'            => $layout,
            'performance'       => $perf,
            'seo'               => $seo,
            'ai_geo'            => $geo,
            'conversion'        => $conv,
            'ads_tracking'      => $ads,
            'social_reputation' => $social,
            'security'          => $sec,
            'overall'           => 0
        ];
        $scores['overall'] = $this->computeWeightedOverall($scores);

        return $scores;
    }

    private function computeWeightedOverall(array $s): int {
        $val = (int)round(
            ($s['layout'] * 0.20) +
            ($s['performance'] * 0.16) +
            ($s['seo'] * 0.16) +
            ($s['ai_geo'] * 0.14) +
            ($s['conversion'] * 0.16) +
            ($s['ads_tracking'] * 0.10) +
            ($s['social_reputation'] * 0.08)
        );
        return max(12, min(98, $val));
    }

    /**
     * Chama o Gemini (com a IMAGEM REAL DA PRIMEIRA DOBRA anexada!) para elaborar uma
     * Consultoria Executiva 100% livre de jargão técnico: 1º As Dores -> 2º Como a 3 Pixel Resolve.
     */
    private function generateExecutiveConsultation(
        string $targetName,
        string $domain,
        array $tech,
        array $scores,
        string $publicUrl,
        ?array $inlineImage
    ): array {
        $agent = $this->engine->getAgent('site_auditor');

        $systemPrompt = "Você é o Diretor de Estratégia Digital, UX/Design e Crescimento da agência 3 Pixel Design.\n"
            . "REGRA ABSOLUTA E INEGOCIÁVEL DE LINGUAGEM:\n"
            . "- Você está falando com o DONO DA EMPRESA (médico, advogado, empresário, lojista), NUNCA com um programador.\n"
            . "- É TERMINANTEMENTE PROIBIDO usar siglas ou jargões técnicos como: JSON-LD, Schema.org, llms.txt, TTFB, HSTS, Tag H1, Meta Description, Canonical, OpenGraph, GTM, GA4, Viewport, WebP, DOM ou HTML.\n"
            . "- Traduza tudo para IMPACTO DE NEGÓCIO simples, elegante e direto: primeira impressão visual, autoridade da marca, clientes desistindo pela demora no celular, aparecer nas buscas do Google, ser indicado pelo ChatGPT e pela IA do Google, facilidade de chamar no WhatsApp e aparecer novamente com anúncios para quem visitou o site.\n"
            . "- Se uma imagem da primeira dobra do site foi anexada, olhe atentamente para o design real (cores, clareza do título, fotos, botões, modernidade vs. aparência antiga/poluída) e descreva o que um cliente sente nos primeiros 3 segundos.";

        $factsForAi = json_encode([
            'empresa' => $targetName,
            'site' => $domain,
            'tempo_abertura_estimado_segundos' => $tech['load_seconds'],
            'cadeado_seguranca_ativo' => ($tech['is_https'] && $tech['ssl_valid']),
            'frase_principal_atual_na_capa' => $tech['first_h1'] ?: $tech['title'],
            'preparado_para_aparecer_no_google' => ($scores['seo'] >= 70),
            'preparado_para_ser_indicado_pelo_chatgpt_e_ias' => ($tech['has_llms_txt'] && $tech['has_schema_jsonld']),
            'tem_botao_direto_whatsapp' => $tech['has_whatsapp_cta'],
            'rastreia_visitantes_para_anuncios_instagram_facebook' => $tech['has_meta_pixel'],
            'rastreia_conversoes_anuncios_google' => ($tech['has_google_ads'] || $tech['has_gtm']),
            'exibe_depoimentos_ou_prova_social' => $tech['has_testimonials'],
            'redes_sociais_conectadas_no_site' => $tech['social_networks'],
            'notas_calculadas' => $scores
        ], JSON_UNESCAPED_UNICODE);

        $hasImageNote = $inlineImage
            ? "ANEXEI O PRINT REAL DA PRIMEIRA DOBRA DO SITE '{$domain}'. Analise visualmente o layout, estética, contraste, hierarquia visual, qualidade da imagem principal e se o botão de contato salta aos olhos."
            : "Avalie a estrutura de layout e primeira impressão com base na frase principal e sinais da página inicial.";

        $userPrompt = "
{$hasImageNote}

FATOS VERIFICADOS NO SITE '{$domain}' DA EMPRESA '{$targetName}':
{$factsForAi}

ESTRUTURE O RELATÓRIO CONSULTIVO EM 2 PARTES CLARAS (1º APRESENTAR AS DORES REAIS -> 2º MOSTRAR COMO A 3 PIXEL AJUDA A RESOLVER), COBRINDO:
- Layout & Primeira Impressão ( Primeira Dobra )
- Performance & Velocidade no Celular
- SEO no Google
- SEO com IA (ser recomendado pelo ChatGPT, Gemini e IA do Google)
- Conversão Comercial & WhatsApp
- Anúncios & Remarketing (reimpactar visitantes no Instagram/Google)
- Prova Social & Redes Sociais

RETORNE APENAS UM JSON VÁLIDO NESTE FORMATO EXATO (ZERO TERMOS TÉCNICOS!):
{
  \"visual_layout_score\": 62,
  \"headline\": \"Frase executiva forte, humana e respeitosa resumindo o que o site transmite hoje e o potencial de vendas que está escapando\",
  \"opening_story\": \"2 parágrafos curtos e envolventes, falando de empresário para empresário sobre o papel do site hoje.\",
  \"first_fold_critique\": {
    \"verdict_badge\": \"Ex: Visual Datado | Boa Base, Mas Pouco Persuasivo | Confuso no Primeiro Olhar | Moderno e Limpo\",
    \"what_works\": \"1 ponto positivo genuíno que já existe na primeira dobra\",
    \"what_hurts_trust\": \"O que na primeira dobra visual hoje enfraquece a autoridade ou confunde o visitante nos primeiros 3 segundos\"
  },
  \"pillar_summaries\": {
    \"layout\": \"1 frase simples explicando a nota de Layout e Primeira Impressão\",
    \"performance\": \"1 frase simples explicando a Velocidade no Celular\",
    \"seo\": \"1 frase simples explicando o Posicionamento no Google\",
    \"ai_geo\": \"1 frase simples explicando a Presença nas Inteligências Artificiais (ChatGPT/Google IA)\",
    \"conversion\": \"1 frase simples explicando a Facilidade de Fechar Negócio / WhatsApp\",
    \"ads_tracking\": \"1 frase simples explicando o Aproveitamento de Visitantes em Anúncios\",
    \"social_reputation\": \"1 frase simples explicando Autoridade, Depoimentos e Redes Sociais\"
  },
  \"pains\": [
    {
      \"pillar\": \"Layout & Primeira Impressão | Performance | SEO no Google | SEO com IA | Conversão | Anúncios | Prova Social\",
      \"title\": \"Título claro da dor em linguagem de negócios (sem siglas técnicas!)\",
      \"what_happens\": \"O que acontece na prática quando um potencial cliente entra no site hoje\",
      \"cost_of_inaction\": \"Por que isso está fazendo a {$targetName} perder orçamentos e vendas todos os meses\"
    }
  ],
  \"how_we_help\": [
    {
      \"service_pillar\": \"Novo Layout & Alta Conversão | SEO Google + SEO com IA | Performance Mobile | Gestão de Tráfego Pago | Social Media & Autoridade\",
      \"title\": \"Como a 3 Pixel resolve isso para você\",
      \"action_plan\": \"O que nossa equipe faz na prática (sem dar trabalho técnico para o cliente)\",
      \"business_result\": \"O ganho real esperado em imagem, posicionamento e clientes chamando no WhatsApp\"
    }
  ],
  \"whatsapp_pitch\": \"Mensagem curta, calorosa e natural de WhatsApp para enviar ao responsável da {$targetName}, comentando de forma amigável que você analisou a primeira dobra e a presença no Google/IAs do site {$domain} e preparou um Raio-X visual com sugestões práticas: {PUBLIC_LINK} (mantenha exatamente {PUBLIC_LINK} no texto).\",
  \"email_subject\": \"Análise visual e oportunidades de crescimento para {$targetName} ({$domain})\",
  \"email_intro\": \"Parágrafo cordial e executivo de abertura para o e-mail.\"
}
";

        $llmOptions = [
            'provider'    => $agent['provider'] ?? 'gemini',
            'model'       => $agent['model'] ?? 'gemini-flash-latest',
            'temperature' => 0.55,
            'max_tokens'  => 4096,
            'json_mode'   => true,
            'agent_slug'  => 'site_auditor'
        ];
        if ($inlineImage) {
            $llmOptions['inline_image'] = $inlineImage;
        }

        $llmRes = $this->engine->callLLM($systemPrompt, $userPrompt, $llmOptions);

        if ($llmRes['success'] && !empty($llmRes['content'])) {
            $parsed = json_decode($this->extractJson($llmRes['content']), true);
            if (is_array($parsed) && !empty($parsed['pains']) && !empty($parsed['how_we_help'])) {
                return $parsed;
            }
        }

        return $this->buildHumanFallbackConsultation($targetName, $domain, $tech, $scores);
    }

    /**
     * Fallback 100% humano, sem jargões técnicos, caso a API de IA oscile
     */
    private function buildHumanFallbackConsultation(string $targetName, string $domain, array $tech, array $scores): array {
        $pains = [];
        $solutions = [];

        $pains[] = [
            'pillar' => 'Layout & Primeira Impressão',
            'title' => 'A primeira dobra do site não comunica todo o valor real da sua empresa em 3 segundos',
            'what_happens' => 'Quando um novo visitante abre o site pela primeira vez, ele decide em poucos segundos se a empresa parece líder do setor ou apenas mais uma opção comum.',
            'cost_of_inaction' => 'Clientes dispostos a pagar mais acabam comparando você apenas por preço ou fechando com concorrentes que aparentam maior estrutura visual.'
        ];
        $solutions[] = [
            'service_pillar' => 'Design de Alta Conversão & Posicionamento',
            'title' => 'Reestruturação Visual da Primeira Dobra e Jornada de Compra',
            'action_plan' => 'Criamos um visual moderno, imponente e pensado para o celular, destacando sua promessa principal, provas de confiança e botões claros de atendimento.',
            'business_result' => 'Sua marca passa autoridade imediata e multiplica a quantidade de visitantes que entram em contato.'
        ];

        if (!$tech['has_llms_txt'] || !$tech['has_schema_jsonld']) {
            $pains[] = [
                'pillar' => 'SEO com IA',
                'title' => 'Sua empresa ainda está invisível quando clientes pedem indicações ao ChatGPT e à IA do Google',
                'what_happens' => 'Hoje os consumidores não pesquisam apenas links azuis: eles perguntam direto para as Inteligências Artificiais qual é a melhor empresa da cidade para contratar.',
                'cost_of_inaction' => 'Como o seu site ainda não organiza as informações para leitura das IAs, elas acabam recomendando seus concorrentes no seu lugar.'
            ];
            $solutions[] = [
                'service_pillar' => 'SEO Google + SEO com IA',
                'title' => 'Posicionamento Duplo: Topo do Google + Recomendação nas IAs',
                'action_plan' => 'Preparamos toda a estrutura estratégica do seu site para ser lida, compreendida e priorizada tanto pelo Google quanto pelo ChatGPT, Gemini e Perplexity.',
                'business_result' => 'Clientes qualificados encontrando sua empresa gratuitamente todos os dias sem depender só de anúncios.'
            ];
        }

        if ($scores['seo'] < 75) {
            $pains[] = [
                'pillar' => 'SEO no Google',
                'title' => 'Clientes procurando exatamente pelo seu serviço na sua região não estão te achando primeiro',
                'what_happens' => 'A forma como os títulos e páginas do site estão apresentados hoje dificulta que o Google entenda todas as soluções que você oferece.',
                'cost_of_inaction' => 'Você deixa escapar todos os dias pessoas que já estão com o cartão na mão pesquisando no Google para contratar agora.'
            ];
        }

        if ($scores['performance'] < 78) {
            $pains[] = [
                'pillar' => 'Performance',
                'title' => 'Demora no carregamento pelo celular faz visitantes fecharem a página no meio do caminho',
                'what_happens' => "O carregamento estimado atual gira em torno de {$tech['load_seconds']}s em conexões móveis, com imagens que poderiam abrir muito mais rápido.",
                'cost_of_inaction' => 'No celular ninguém espera: cada segundo extra faz uma fatia dos seus potenciais clientes voltar para o Google e clicar no próximo concorrente.'
            ];
            $solutions[] = [
                'service_pillar' => 'Performance Mobile Extrema',
                'title' => 'Aceleração Completa para Abertura Instantânea no Celular',
                'action_plan' => 'Otimizamos imagens, estrutura e hospedagem de alta velocidade para que seu site abra quase instantaneamente em qualquer smartphone.',
                'business_result' => 'Aproveitamento máximo de cada visita e redução imediata da perda de curiosos.'
            ];
        }

        if (!$tech['has_meta_pixel'] || !$tech['has_google_ads']) {
            $pains[] = [
                'pillar' => 'Anúncios & Remarketing',
                'title' => 'Quem visita o seu site hoje e não chama na hora vai embora para sempre',
                'what_happens' => 'Mais de 90% das pessoas pesquisam antes de decidir. Hoje o seu site não marca esses visitantes para mostrar sua empresa novamente no Instagram e no Google.',
                'cost_of_inaction' => 'Você perde vendas fáceis de pessoas que já demonstraram interesse real no seu negócio e só precisavam de um segundo lembrete.'
            ];
            $solutions[] = [
                'service_pillar' => 'Gestão Inteligente de Anúncios (Google & Instagram)',
                'title' => 'Máquina de Aquisição e Perseguição Inteligente de Clientes',
                'action_plan' => 'Configuramos toda a inteligência de anúncios para atrair quem busca no Google e reaparecer no Instagram para todos que visitaram seu site.',
                'business_result' => 'Previsibilidade comercial com novos pedidos de orçamento chegando toda semana.'
            ];
        }

        if (!$tech['has_whatsapp_cta'] || !$tech['has_testimonials']) {
            $pains[] = [
                'pillar' => 'Conversão & Prova Social',
                'title' => 'Faltam atalhos visíveis de WhatsApp e provas reais de clientes satisfeitos',
                'what_happens' => !$tech['has_whatsapp_cta']
                    ? 'O visitante precisa procurar onde falar com você em vez de ter um botão direto para o WhatsApp o tempo todo na tela.'
                    : 'O visitante vê seus serviços, mas sente falta de avaliações e histórias reais de clientes atendidos para tomar a decisão com segurança.',
                'cost_of_inaction' => 'Pequenas dúvidas na hora da decisão fazem o cliente deixar para depois — e acabar esquecendo de chamar.'
            ];
            $solutions[] = [
                'service_pillar' => 'Social Media & Autoridade Digital',
                'title' => 'Alinhamento entre Site, Prova Social e Instagram que Vende',
                'action_plan' => 'Integramos atendimento rápido em 1 clique no WhatsApp com vitrine de depoimentos e presença ativa nas redes sociais.',
                'business_result' => 'Mais confiança na marca e aumento direto na taxa de fechamento comercial.'
            ];
        }

        return [
            'visual_layout_score' => $scores['layout'],
            'headline' => "O site da {$targetName} tem potencial muito maior do que está entregando hoje em imagem, buscas e geração de clientes.",
            'opening_story' => "Preparamos uma análise visual e comercial do site {$domain} com o olhar de quem realmente paga as contas: o seu cliente final.\n\nMais do que detalhes técnicos, avaliamos se o seu site hoje transmite a grandiosidade real da {$targetName}, se aparece na frente dos concorrentes no Google e nas novas Inteligências Artificiais, e se transforma visitantes em conversas reais no seu WhatsApp.",
            'first_fold_critique' => [
                'verdict_badge' => ($scores['layout'] >= 75 ? 'Boa Base Visual, Com Espaço Para Converter Mais' : 'Oportunidade Clara de Modernização Visual'),
                'what_works' => 'Sua marca já possui um endereço próprio no ar para receber clientes.',
                'what_hurts_trust' => 'A primeira tela pode destacar com muito mais clareza o seu principal diferencial, provas de confiança e um convite irresistível para chamar no WhatsApp.'
            ],
            'pillar_summaries' => [
                'layout' => 'Avalia se o visual da primeira tela passa confiança imediata de empresa líder.',
                'performance' => 'Mede se o site abre rápido no celular sem fazer o cliente desistir.',
                'seo' => 'Mostra sua força atual para aparecer de graça nas buscas do Google.',
                'ai_geo' => 'Indica se o ChatGPT e a IA do Google conseguem recomendar sua empresa.',
                'conversion' => 'Avalia quão fácil é para um visitante virar conversa no seu WhatsApp.',
                'ads_tracking' => 'Verifica se você consegue reaparecer no Instagram/Google para quem visitou o site.',
                'social_reputation' => 'Analisa a presença de provas sociais, depoimentos e conexão com suas redes.'
            ],
            'pains' => array_slice($pains, 0, 5),
            'how_we_help' => array_slice($solutions, 0, 4),
            'whatsapp_pitch' => "Olá, pessoal da *{$targetName}*! Tudo bem? 👋\n\nAqui é da *3 Pixel Design*. Dei uma olhada estratégica no site *{$domain}* — analisando desde o visual da primeira tela até como vocês aparecem hoje no Google e nas buscas por Inteligência Artificial.\n\nEncontrei oportunidades bem claras para atrair mais clientes e montei este Raio-X visual exclusivo para vocês verem:\n{PUBLIC_LINK}\n\nDá uma olhadinha rápida e me conta se faz sentido conversarmos!",
            'email_subject' => "Preparamos um Raio-X Visual de crescimento para o site da {$targetName}",
            'email_intro' => "Nossa equipe analisou a experiência visual, a velocidade no celular e a presença no Google e nas Inteligências Artificiais do site {$domain}, mapeando onde estão as melhores oportunidades imediatas de vendas para a {$targetName}."
        ];
    }

    /**
     * Converte nota 0-100 em Conceito Letra estilo GTmetrix (A, B, C, D, E)
     */
    public static function scoreToGrade(int $score): array {
        if ($score >= 85) return ['letter' => 'A', 'label' => 'Excelente', 'hex' => '#10b981'];
        if ($score >= 70) return ['letter' => 'B', 'label' => 'Bom, mas pode escalar', 'hex' => '#3b82f6'];
        if ($score >= 55) return ['letter' => 'C', 'label' => 'Perdendo Oportunidades', 'hex' => '#f59e0b'];
        if ($score >= 40) return ['letter' => 'D', 'label' => 'Atenção Comercial', 'hex' => '#f97316'];
        return ['letter' => 'E', 'label' => 'Urgente: Perdendo Clientes', 'hex' => '#ef4444'];
    }

    /**
     * E-mail HTML Executivo (Zero jargão técnico + Print da Primeira Dobra + Dores + Solução)
     */
    public function buildBrandedAuditEmailHtml(
        string $targetName,
        string $domain,
        array $scores,
        array $diag,
        string $publicUrl,
        ?string $screenshotPath = null,
        ?string $customIntro = null
    ): string {
        $intro = nl2br(htmlspecialchars($customIntro ?: ($diag['email_intro'] ?? '')));
        $headline = htmlspecialchars($diag['headline'] ?? '');
        $grade = self::scoreToGrade((int)$scores['overall']);
        $absShotUrl = $this->resolvePublicAssetUrl($screenshotPath);

        $shotHtml = '';
        if ($absShotUrl !== '') {
            $shotHtml = "
                <div style='margin:0 0 24px; border:1px solid #e2e8f0; border-radius:12px; overflow:hidden; background:#0f172a;'>
                    <div style='background:#f1f5f9; padding:8px 12px; font-size:11px; color:#64748b; border-bottom:1px solid #e2e8f0;'>
                        ● ● ● &nbsp; {$domain} — Primeira Dobra Analisada
                    </div>
                    <img src='{$absShotUrl}' alt='Primeira dobra de {$domain}' style='display:block; width:100%; max-height:300px; object-fit:cover;'>
                </div>";
        }

        $painsHtml = '';
        foreach (array_slice($diag['pains'] ?? ($diag['critical_opportunities'] ?? []), 0, 3) as $p) {
            $title = htmlspecialchars($p['title'] ?? '');
            $cost = htmlspecialchars($p['cost_of_inaction'] ?? ($p['business_impact'] ?? ''));
            $painsHtml .= "
                <tr>
                    <td style='padding:14px 16px; background:#fff1f2; border-left:4px solid #e11d48; border-radius:8px;'>
                        <div style='font-weight:700; color:#881337; font-size:14px; margin-bottom:4px;'>• {$title}</div>
                        <div style='color:#4c0519; font-size:13px; line-height:1.5;'>{$cost}</div>
                    </td>
                </tr>
                <tr><td style='height:10px;'></td></tr>";
        }

        return "
<!DOCTYPE html>
<html lang='pt-BR'>
<head><meta charset='UTF-8'></head>
<body style='margin:0; padding:24px 12px; background:#f1f5f9; font-family:Arial, Helvetica, sans-serif;'>
    <table width='100%' cellpadding='0' cellspacing='0' style='max-width:620px; margin:0 auto; background:#ffffff; border-radius:18px; overflow:hidden; box-shadow:0 8px 30px rgba(15,23,42,0.08);'>
        <tr>
            <td style='background:linear-gradient(135deg,#0f172a,#1d4ed8); padding:28px 32px; color:#ffffff;'>
                <div style='font-size:11px; text-transform:uppercase; letter-spacing:1.5px; color:#bfdbfe; font-weight:700;'>Consultoria Estratégica • 3 Pixel Design</div>
                <h1 style='margin:8px 0 0; font-size:22px; line-height:1.35; color:#ffffff;'>Raio-X Visual & Crescimento: {$domain}</h1>
            </td>
        </tr>
        <tr>
            <td style='padding:28px 32px;'>
                <p style='margin:0 0 14px; color:#0f172a; font-size:16px;'>Olá, equipe da <strong>" . htmlspecialchars($targetName) . "</strong>!</p>
                <p style='margin:0 0 22px; color:#475569; font-size:14px; line-height:1.65;'>{$intro}</p>

                {$shotHtml}

                <table width='100%' cellpadding='0' cellspacing='0' style='background:#f8fafc; border:1px solid #e2e8f0; border-radius:14px; padding:18px; margin-bottom:24px;'>
                    <tr>
                        <td width='90' align='center' style='vertical-align:middle;'>
                            <div style='width:68px; height:68px; line-height:68px; border-radius:16px; background:{$grade['hex']}; color:#ffffff; font-size:34px; font-weight:800; text-align:center;'>{$grade['letter']}</div>
                        </td>
                        <td style='padding-left:14px; vertical-align:middle;'>
                            <div style='font-size:12px; font-weight:700; color:#64748b; text-transform:uppercase;'>Índice de Competitividade: {$scores['overall']}/100 ({$grade['label']})</div>
                            <div style='font-size:14px; font-weight:700; color:#0f172a; margin-top:4px; line-height:1.4;'>{$headline}</div>
                        </td>
                    </tr>
                </table>

                <div style='font-weight:700; color:#0f172a; font-size:15px; margin-bottom:12px;'>Principais pontos que estão travando resultados hoje:</div>
                <table width='100%' cellpadding='0' cellspacing='0'>
                    {$painsHtml}
                </table>

                <div style='text-align:center; margin:28px 0 10px;'>
                    <a href='{$publicUrl}' target='_blank' style='display:inline-block; background:#2563eb; color:#ffffff; text-decoration:none; font-weight:700; font-size:15px; padding:15px 30px; border-radius:12px;'>
                        Ver Análise Visual Completa + Como Resolver →
                    </a>
                </div>
                <p style='text-align:center; margin:0; font-size:12px; color:#94a3b8;'>Link direto e exclusivo: {$publicUrl}</p>
            </td>
        </tr>
        <tr>
            <td style='background:#f8fafc; padding:18px 32px; text-align:center; font-size:12px; color:#64748b; border-top:1px solid #e2e8f0;'>
                Preparado sob medida pela <strong>3 Pixel Design</strong>
            </td>
        </tr>
    </table>
</body>
</html>";
    }

    public function sendViaWhatsApp(int $auditId, string $phone, ?string $customMessage = null, ?int $userId = null): array {
        $audit = $this->getAuditById($auditId);
        if (!$audit) throw new Exception('Auditoria não encontrada.');

        $targetPhone = trim($phone ?: ($audit['target_phone'] ?? ''));
        if ($targetPhone === '') throw new Exception('Informe o número de WhatsApp com DDD.');

        $message = trim((string)($customMessage !== null && $customMessage !== '' ? $customMessage : $audit['whatsapp_pitch']));
        if ($message === '') throw new Exception('Mensagem de WhatsApp vazia.');

        $wa = WhatsAppService::getInstance($this->pdo);
        $sendRes = $wa->sendMessage($targetPhone, $message);

        $stmtUp = $this->pdo->prepare("UPDATE ai_site_audits SET target_phone = ?, whatsapp_pitch = ?, whatsapp_sent_at = NOW() WHERE id = ?");
        $stmtUp->execute([$targetPhone, $message, $auditId]);

        if (!empty($audit['lead_id']) && $userId) {
            $this->logLeadInteraction((int)$audit['lead_id'], $userId, 'whatsapp', "Enviado Raio-X Visual do site {$audit['domain']} ({$audit['public_url']}) via WhatsApp.");
        }

        return [
            'success' => true,
            'message' => "Diagnóstico enviado com sucesso por WhatsApp para {$targetPhone}!",
            'gateway' => $sendRes
        ];
    }

    public function sendViaEmail(int $auditId, string $email, ?string $subject = null, ?string $customIntro = null, ?int $userId = null): array {
        $audit = $this->getAuditById($auditId);
        if (!$audit) throw new Exception('Auditoria não encontrada.');

        $targetEmail = trim($email ?: ($audit['target_email'] ?? ''));
        if (!filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Informe um endereço de e-mail válido.');
        }

        $finalSubject = trim((string)($subject ?: $audit['email_subject']));
        $publicUrl = $audit['public_url'];

        $scores = [
            'overall'           => (int)$audit['overall_score'],
            'layout'            => (int)($audit['layout_score'] ?? 60),
            'performance'       => (int)$audit['performance_score'],
            'seo'               => (int)$audit['seo_score'],
            'ai_geo'            => (int)$audit['ai_geo_score'],
            'ads_tracking'      => (int)$audit['ads_tracking_score'],
            'conversion'        => (int)$audit['conversion_score'],
            'security'          => (int)$audit['security_score'],
            'social_reputation' => (int)($audit['social_reputation_score'] ?? 50),
        ];

        $htmlBody = ($customIntro !== null && trim($customIntro) !== '')
            ? $this->buildBrandedAuditEmailHtml($audit['target_name'] ?: $audit['domain'], $audit['domain'], $scores, $audit['diagnosis'] ?? [], $publicUrl, $audit['screenshot_path'] ?? null, $customIntro)
            : ($audit['email_html'] ?: $this->buildBrandedAuditEmailHtml($audit['target_name'] ?: $audit['domain'], $audit['domain'], $scores, $audit['diagnosis'] ?? [], $publicUrl, $audit['screenshot_path'] ?? null));

        $mailer = new MailSender();
        $res = $mailer->send([
            'to'      => [$targetEmail],
            'subject' => $finalSubject,
            'html'    => $htmlBody,
            'text'    => "Olá {$audit['target_name']}, preparamos uma análise visual e de crescimento para o site {$audit['domain']}. Veja em: {$publicUrl}"
        ]);

        if (empty($res['success'])) {
            throw new Exception('Falha ao enviar e-mail via SMTP: ' . ($res['error'] ?? 'Erro desconhecido'));
        }

        $stmtUp = $this->pdo->prepare("UPDATE ai_site_audits SET target_email = ?, email_subject = ?, email_html = ?, email_sent_at = NOW() WHERE id = ?");
        $stmtUp->execute([$targetEmail, $finalSubject, $htmlBody, $auditId]);

        if (!empty($audit['lead_id']) && $userId) {
            $this->logLeadInteraction((int)$audit['lead_id'], $userId, 'email', "Enviado Raio-X Visual do site {$audit['domain']} para {$targetEmail}.");
        }

        return [
            'success' => true,
            'message' => "Diagnóstico enviado com sucesso por e-mail para {$targetEmail}!"
        ];
    }

    public function getAuditById(int $id): ?array {
        $stmt = $this->pdo->prepare("SELECT * FROM ai_site_audits WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrateAuditRow($row) : null;
    }

    /**
     * Busca auditoria pública tanto pelo novo slug limpo (/raio-x/slug) quanto pelo token antigo
     */
    public function getAuditBySlugOrToken(string $slugOrToken, bool $incrementView = false): ?array {
        $stmt = $this->pdo->prepare("SELECT * FROM ai_site_audits WHERE public_slug = ? OR public_token = ? LIMIT 1");
        $stmt->execute([$slugOrToken, $slugOrToken]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;

        if ($incrementView) {
            try {
                $stmtV = $this->pdo->prepare("UPDATE ai_site_audits SET views_count = views_count + 1, last_viewed_at = NOW() WHERE id = ?");
                $stmtV->execute([$row['id']]);
                $row['views_count'] = (int)$row['views_count'] + 1;
            } catch (Throwable $e) {}
        }

        return $this->hydrateAuditRow($row);
    }

    public function getAuditByToken(string $token, bool $incrementView = false): ?array {
        return $this->getAuditBySlugOrToken($token, $incrementView);
    }

    public function listAudits(int $limit = 50): array {
        $stmt = $this->pdo->prepare("
            SELECT id, public_token, public_slug, url, domain, lead_id, client_id,
                   target_name, target_email, target_phone, screenshot_path,
                   overall_score, layout_score, performance_score, seo_score, ai_geo_score,
                   ads_tracking_score, conversion_score, security_score, social_reputation_score,
                   whatsapp_sent_at, email_sent_at, views_count, last_viewed_at, created_at
            FROM ai_site_audits
            ORDER BY id DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['public_url'] = $this->buildPublicReportUrl($r['public_slug'] ?? '', $r['public_token']);
            $r['screenshot_url'] = $this->resolvePublicAssetUrl($r['screenshot_path'] ?? '');
            $r['grade'] = self::scoreToGrade((int)$r['overall_score']);
        }
        return $rows;
    }

    private function hydrateAuditRow(array $row): array {
        $row['technical'] = json_decode($row['technical_json'] ?? '{}', true) ?: [];
        $row['diagnosis'] = json_decode($row['ai_diagnosis_json'] ?? '{}', true) ?: [];
        $row['public_url'] = $this->buildPublicReportUrl($row['public_slug'] ?? '', $row['public_token']);
        $row['screenshot_url'] = $this->resolvePublicAssetUrl($row['screenshot_path'] ?? '');
        $row['grade'] = self::scoreToGrade((int)$row['overall_score']);
        unset($row['technical_json'], $row['ai_diagnosis_json']);
        return $row;
    }

    public function getBaseAppUrl(): string {
        $config = @include __DIR__ . '/../config/config.php';
        $baseUrl = rtrim((string)($config['app']['url'] ?? ''), '/');

        if ($baseUrl === '' && !empty($_SERVER['HTTP_HOST'])) {
            $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
            // Se acessado via /raio-x/slug, evitar concatenar /raio-x no baseUrl
            $scriptDir = preg_replace('#/raio-x$#i', '', $scriptDir);
            $baseUrl = "{$proto}://{$_SERVER['HTTP_HOST']}{$scriptDir}";
        }
        if ($baseUrl === '') {
            $baseUrl = 'https://painel.3pixeldesign.com.br';
        }
        return rtrim($baseUrl, '/');
    }

    public function buildPublicReportUrl(?string $slug, string $fallbackToken): string {
        $baseUrl = $this->getBaseAppUrl();
        if (!empty($slug)) {
            return "{$baseUrl}/raio-x/" . rawurlencode($slug);
        }
        return "{$baseUrl}/diagnostico_publico?token=" . rawurlencode($fallbackToken);
    }

    public function getPublicLandingUrl(): string {
        return $this->getBaseAppUrl() . '/analisar-site';
    }

    /**
     * Funil Público da Landing Page Captadora (/analisar-site):
     * 1) Protege créditos com Rate-Limit por IP (3/24h para visitantes; ilimitado para Admin logado)
     * 2) Cria ou atualiza automaticamente o Lead no Kanban (leads.php)
     * 3) Usa Cache Inteligente de 24h por domínio (evita regerar IA se o mesmo site foi testado hoje)
     * 4) Entrega cópia ao Lead (E-mail + WhatsApp) e dispara Alerta Triplo ao Admin (Sino + WhatsApp)
     */
    public function runPublicLeadMagnetAudit(array $input, string $clientIp, bool $isAdminSession = false): array {
        require_once __DIR__ . '/../helpers/notification_helper.php';

        $rawUrl = trim((string)($input['url'] ?? ''));
        $name = trim((string)($input['name'] ?? ''));
        $company = trim((string)($input['company'] ?? ''));
        $email = strtolower(trim((string)($input['email'] ?? '')));
        $phoneRaw = trim((string)($input['phone'] ?? ''));
        $phoneDigits = preg_replace('/\D/', '', $phoneRaw);

        if ($rawUrl === '') {
            throw new Exception('Digite o endereço do site que você quer analisar.');
        }
        if (mb_strlen($name) < 2) {
            throw new Exception('Por favor, informe seu nome.');
        }
        if (strlen($phoneDigits) < 10 || strlen($phoneDigits) > 15) {
            throw new Exception('Informe um WhatsApp válido com DDD (ex: 31 99999-9999).');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Informe um endereço de e-mail válido para receber seu relatório.');
        }

        // 1. Rate Limit por IP (máx. 3 análises/24h para visitantes externos)
        if (!$isAdminSession && $clientIp !== '') {
            $stmtRl = $this->pdo->prepare("
                SELECT COUNT(*) FROM ai_site_audits
                WHERE requester_ip = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
            ");
            $stmtRl->execute([$clientIp]);
            if ((int)$stmtRl->fetchColumn() >= 3) {
                throw new Exception('Você já realizou o limite gratuito de análises hoje. Chame nossa equipe no WhatsApp para analisar outros domínios!');
            }
        }

        $normalizedUrl = $this->normalizeAndValidateUrl($rawUrl);
        $parsedUrl = parse_url($normalizedUrl);
        $domain = strtolower(preg_replace('/^www\./i', '', $parsedUrl['host'] ?? $rawUrl));
        $displayTarget = $company !== '' ? $company : $name;

        $defaultAdminId = $this->getDefaultAdminUserId();

        // 2. Criar ou localizar Lead na tabela leads
        $leadId = $this->upsertLeadFromAudit([
            'name'    => $name,
            'company' => $company ?: $name,
            'email'   => $email,
            'phone'   => $phoneRaw,
            'website' => $normalizedUrl,
            'source'  => 'LP Raio-X Gratuito',
            'status'  => 'new'
        ], $defaultAdminId);

        // 3. Cache Inteligente de 24h: se o mesmo domínio já foi analisado hoje, reaproveita sem gastar API!
        $stmtCache = $this->pdo->prepare("
            SELECT * FROM ai_site_audits
            WHERE domain = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
            ORDER BY id DESC LIMIT 1
        ");
        $stmtCache->execute([$domain]);
        $cachedRow = $stmtCache->fetch(PDO::FETCH_ASSOC);

        if ($cachedRow) {
            $publicToken = bin2hex(random_bytes(20));
            $publicSlug = $this->generateFriendlySlug($displayTarget, $domain);
            $publicUrl = $this->buildPublicReportUrl($publicSlug, $publicToken);
            $diag = json_decode($cachedRow['ai_diagnosis_json'] ?? '{}', true) ?: [];
            $scores = [
                'overall'           => (int)$cachedRow['overall_score'],
                'layout'            => (int)$cachedRow['layout_score'],
                'performance'       => (int)$cachedRow['performance_score'],
                'seo'               => (int)$cachedRow['seo_score'],
                'ai_geo'            => (int)$cachedRow['ai_geo_score'],
                'ads_tracking'      => (int)$cachedRow['ads_tracking_score'],
                'conversion'        => (int)$cachedRow['conversion_score'],
                'security'          => (int)$cachedRow['security_score'],
                'social_reputation' => (int)$cachedRow['social_reputation_score'],
            ];
            $waPitch = str_replace('{PUBLIC_LINK}', $publicUrl, $diag['whatsapp_pitch'] ?? "Olá {$name}! Aqui está o Raio-X do site {$domain}: {$publicUrl}");
            $emSubject = "Seu Raio-X Digital gratuito do site {$domain} — 3 Pixel Design";
            $emHtml = $this->buildBrandedAuditEmailHtml($displayTarget, $domain, $scores, $diag, $publicUrl, $cachedRow['screenshot_path'] ?? null);

            $stmtClone = $this->pdo->prepare("
                INSERT INTO ai_site_audits (
                    public_token, public_slug, url, domain, lead_id,
                    target_name, target_email, target_phone, screenshot_path,
                    overall_score, layout_score, performance_score, seo_score, ai_geo_score,
                    ads_tracking_score, conversion_score, security_score, social_reputation_score,
                    technical_json, ai_diagnosis_json, whatsapp_pitch, email_subject, email_html,
                    created_by, requester_ip
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtClone->execute([
                $publicToken, $publicSlug, $cachedRow['url'], $domain, $leadId,
                $displayTarget, $email, $phoneRaw, $cachedRow['screenshot_path'],
                $scores['overall'], $scores['layout'], $scores['performance'], $scores['seo'], $scores['ai_geo'],
                $scores['ads_tracking'], $scores['conversion'], $scores['security'], $scores['social_reputation'],
                $cachedRow['technical_json'], $cachedRow['ai_diagnosis_json'], $waPitch, $emSubject, $emHtml,
                $defaultAdminId, $clientIp ?: null
            ]);
            $audit = $this->getAuditById((int)$this->pdo->lastInsertId());
        } else {
            $audit = $this->runAudit([
                'url'          => $normalizedUrl,
                'lead_id'      => $leadId,
                'target_name'  => $displayTarget,
                'target_email' => $email,
                'target_phone' => $phoneRaw,
                'requester_ip' => $clientIp
            ], $defaultAdminId);
        }

        // 4. Registrar histórico na ficha do Lead
        $gradeLetter = $audit['grade']['letter'] ?? '-';
        $this->logLeadInteraction(
            $leadId,
            $defaultAdminId,
            'note',
            "🎯 Captado na LP Raio-X Gratuito! Site analisado: {$audit['domain']} — Conceito {$gradeLetter} ({$audit['overall_score']}%). Relatório gerado: {$audit['public_url']}"
        );

        // 5. Enviar cópia do relatório para o próprio Lead (E-mail + WhatsApp se ativo) sem travar em caso de erro
        try {
            $this->sendViaEmail((int)$audit['id'], $email, "Aqui está o Raio-X Digital do site {$audit['domain']} (Nota {$gradeLetter})", null, $defaultAdminId);
        } catch (Throwable $e) {}

        try {
            $waLeadMsg = "Olá, *{$name}*! 👋\n\nAcabamos de gerar o *Raio-X Visual e Estratégico* do site *{$audit['domain']}* (Conceito *{$gradeLetter} • {$audit['overall_score']}%*).\n\nDeixei salvo neste link exclusivo para você consultar sempre que quiser:\n{$audit['public_url']}\n\nSe quiser conversar sobre como aplicar essas melhorias, é só me responder por aqui!";
            $this->sendViaWhatsApp((int)$audit['id'], $phoneRaw, $waLeadMsg, $defaultAdminId);
        } catch (Throwable $e) {}

        // 6. Alertar todos os Admins no Sino do CRM + WhatsApp do Gestor
        $this->notifyAdminsAboutAuditEvent(
            "🎯 Novo Lead no Raio-X: {$displayTarget}",
            "Testou o site {$audit['domain']} (Nota {$gradeLetter} • {$audit['overall_score']}%) na LP. WhatsApp: {$phoneRaw}. Já está em Leads!",
            "🎯 *Novo Lead Captado na LP Raio-X!*\n\n"
            . "• *Nome/Empresa:* {$name}" . ($company ? " ({$company})" : "") . "\n"
            . "• *Site:* {$audit['domain']} — *Nota {$gradeLetter} ({$audit['overall_score']}%)*\n"
            . "• *WhatsApp:* {$phoneRaw}\n"
            . "• *E-mail:* {$email}\n"
            . "• *Relatório:* {$audit['public_url']}\n\n"
            . "_O card já foi criado automaticamente no seu Kanban de Leads!_"
        );

        return $audit;
    }

    /**
     * Disparado quando o cliente clica em "Falar com Especialista / Chamar no WhatsApp" dentro de /raio-x/{slug}:
     * Garante que exista no Kanban de Leads já na etapa 'qualified' (Qualificado) + alerta o Admin!
     */
    public function handleReportCtaConversion(string $slugOrToken): array {
        require_once __DIR__ . '/../helpers/notification_helper.php';

        $audit = $this->getAuditBySlugOrToken($slugOrToken, false);
        if (!$audit) {
            return ['success' => false];
        }

        $auditId = (int)$audit['id'];
        $alreadyClicked = !empty($audit['cta_clicked_at']);

        $stmtUp = $this->pdo->prepare("UPDATE ai_site_audits SET cta_clicked_at = NOW() WHERE id = ?");
        $stmtUp->execute([$auditId]);

        $defaultAdminId = $this->getDefaultAdminUserId();
        $leadId = !empty($audit['lead_id']) ? (int)$audit['lead_id'] : 0;

        if ($leadId > 0) {
            // Promove automaticamente de 'new' ou 'contacted' para 'qualified'
            try {
                $stmtQual = $this->pdo->prepare("
                    UPDATE leads
                    SET status = CASE WHEN status IN ('new', 'contacted', '') THEN 'qualified' ELSE status END,
                        updated_at = NOW()
                    WHERE id = ?
                ");
                $stmtQual->execute([$leadId]);
            } catch (Throwable $e) {}
        } else {
            // Se veio de URL avulsa ou de cliente atual (upsell), cria o card em Leads já como 'qualified'!
            $source = !empty($audit['client_id']) ? 'Upsell Raio-X Base' : 'Raio-X Digital IA';
            $leadId = $this->upsertLeadFromAudit([
                'name'                => $audit['target_name'] ?: $audit['domain'],
                'company'             => $audit['target_name'] ?: $audit['domain'],
                'email'               => $audit['target_email'] ?? '',
                'phone'               => $audit['target_phone'] ?? '',
                'website'             => $audit['url'] ?? ('https://' . $audit['domain']),
                'source'              => $source,
                'status'              => 'qualified',
                'converted_client_id' => !empty($audit['client_id']) ? (int)$audit['client_id'] : null
            ], $defaultAdminId);

            if ($leadId > 0) {
                $stmtLink = $this->pdo->prepare("UPDATE ai_site_audits SET lead_id = ? WHERE id = ?");
                $stmtLink->execute([$leadId, $auditId]);
            }
        }

        if ($leadId > 0 && !$alreadyClicked) {
            $this->logLeadInteraction(
                $leadId,
                $defaultAdminId,
                'whatsapp',
                "🔥 ACEITOU CONVERSAR! Clicou no botão 'Falar com Especialista' dentro do relatório Raio-X ({$audit['domain']}) e subiu para Qualificado."
            );

            $targetLabel = $audit['target_name'] ?: $audit['domain'];
            $this->notifyAdminsAboutAuditEvent(
                "🔥 Lead Quente no Raio-X: {$targetLabel}",
                "{$targetLabel} ({$audit['domain']}) acabou de clicar para falar com você no relatório e subiu para Qualificado em Leads!",
                "🔥 *OPORTUNIDADE QUENTE NO RAIO-X!*\n\n"
                . "*{$targetLabel}* (`{$audit['domain']}`) acabou de clicar em *Falar com Especialista* dentro do relatório!\n"
                . ($audit['target_phone'] ? "• *WhatsApp:* {$audit['target_phone']}\n" : "")
                . "• *Relatório visto:* {$audit['public_url']}\n\n"
                . "_O card já está na coluna *Qualificado* lá em Leads!_"
            );
        }

        return ['success' => true, 'lead_id' => $leadId];
    }

    private function upsertLeadFromAudit(array $data, int $adminId): int {
        $phoneDigits = preg_replace('/\D/', '', (string)($data['phone'] ?? ''));
        $last8 = strlen($phoneDigits) >= 8 ? substr($phoneDigits, -8) : '';
        $email = strtolower(trim((string)($data['email'] ?? '')));

        // Tentar achar lead aberto existente por telefone ou e-mail para não duplicar cards
        $existingId = 0;
        if ($last8 !== '') {
            $stmtF = $this->pdo->prepare("
                SELECT id FROM leads
                WHERE status NOT IN ('lost')
                  AND (REPLACE(REPLACE(REPLACE(REPLACE(mobile_phone, ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?
                    OR REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?)
                ORDER BY id DESC LIMIT 1
            ");
            $stmtF->execute(["%{$last8}", "%{$last8}"]);
            $existingId = (int)$stmtF->fetchColumn();
        }
        if (!$existingId && $email !== '') {
            $stmtE = $this->pdo->prepare("SELECT id FROM leads WHERE email = ? AND status NOT IN ('lost') ORDER BY id DESC LIMIT 1");
            $stmtE->execute([$email]);
            $existingId = (int)$stmtE->fetchColumn();
        }

        if ($existingId > 0) {
            try {
                $stmtUp = $this->pdo->prepare("
                    UPDATE leads
                    SET website = COALESCE(NULLIF(website, ''), ?),
                        email = COALESCE(NULLIF(email, ''), ?),
                        mobile_phone = COALESCE(NULLIF(mobile_phone, ''), ?),
                        status = CASE WHEN ? = 'qualified' AND status IN ('new', 'contacted', '') THEN 'qualified' ELSE status END,
                        updated_at = NOW()
                    WHERE id = ?
                ");
                $stmtUp->execute([
                    $data['website'] ?? null,
                    $email ?: null,
                    $data['phone'] ?: null,
                    $data['status'] ?? 'new',
                    $existingId
                ]);
            } catch (Throwable $e) {}
            return $existingId;
        }

        $stmtIns = $this->pdo->prepare("
            INSERT INTO leads (
                name, company_name, email, website, phone, mobile_phone,
                status, source, value, notes, assigned_to, converted_client_id,
                created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, NOW(), NOW())
        ");
        $stmtIns->execute([
            $data['name'] ?: 'Lead Raio-X',
            $data['company'] ?: null,
            $email ?: null,
            $data['website'] ?: null,
            $data['phone'] ?: null,
            $data['phone'] ?: null,
            $data['status'] ?? 'new',
            $data['source'] ?? 'LP Raio-X Gratuito',
            "Site analisado: " . ($data['website'] ?? ''),
            $adminId,
            $data['converted_client_id'] ?? null
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    private function getDefaultAdminUserId(): int {
        try {
            $stmt = $this->pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id ASC LIMIT 1");
            $id = (int)$stmt->fetchColumn();
            if ($id > 0) return $id;
        } catch (Throwable $e) {}
        return 1;
    }

    private function notifyAdminsAboutAuditEvent(string $bellTitle, string $bellMsg, string $waAdminText): void {
        try {
            $stmt = $this->pdo->query("SELECT id FROM users WHERE role IN ('admin', 'manager') AND status = 'active'");
            $admins = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
            foreach ($admins as $uid) {
                if (function_exists('sendNotification')) {
                    @sendNotification((int)$uid, $bellTitle, $bellMsg, 'success');
                }
            }
        } catch (Throwable $e) {}

        try {
            $wa = WhatsAppService::getInstance($this->pdo);
            $cfg = $wa->loadConfig();
            $adminPhone = trim((string)($cfg['admin_phone_alerts'] ?? ''));
            if ($adminPhone !== '' && !empty($cfg['is_active'])) {
                @$wa->sendMessage($adminPhone, $waAdminText);
            }
        } catch (Throwable $e) {}
    }

    public function resolvePublicAssetUrl(?string $path): string {
        $path = trim((string)$path);
        if ($path === '') return '';
        if (preg_match('#^https?://#i', $path)) return $path;
        return $this->getBaseAppUrl() . '/' . ltrim($path, '/');
    }

    private function logLeadInteraction(int $leadId, int $userId, string $type, string $description): void {
        try {
            $stmt = $this->pdo->prepare("INSERT INTO lead_interactions (lead_id, user_id, type, description, created_at) VALUES (?, ?, ?, ?, NOW())");
            $stmt->execute([$leadId, $userId, $type, $description]);
        } catch (Throwable $e) {}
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
}
