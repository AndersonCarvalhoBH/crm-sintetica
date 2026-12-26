<?php

class GitHubService {
    private ?PDO $pdo = null;
    private ?string $token = null;
    private ?string $defaultOwner = null;
    private string $baseUrl = 'https://api.github.com';

    public function __construct(?PDO $pdo = null, ?string $token = null, ?string $defaultOwner = null) {
        $this->pdo = $pdo;
        $this->token = $token;
        $this->defaultOwner = $defaultOwner;

        if (empty($this->token)) {
            $this->loadConfigFromDbOrEnv();
        }
    }

    private function loadConfigFromDbOrEnv(): void {
        if ($this->pdo) {
            try {
                $stmt = $this->pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'github_config'");
                $stmt->execute();
                if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $config = json_decode($row['setting_value'] ?? '{}', true);
                    if (!empty($config['token'])) {
                        $this->token = trim($config['token']);
                    }
                    if (!empty($config['default_owner'])) {
                        $this->defaultOwner = trim($config['default_owner']);
                    }
                }
            } catch (Throwable $e) {
                // Ignore DB read failure
            }
        }

        if (empty($this->token)) {
            $envToken = getenv('GITHUB_TOKEN') ?: ($_ENV['GITHUB_TOKEN'] ?? null);
            if ($envToken) {
                $this->token = trim($envToken);
            }
        }
    }

    public function isConfigured(): bool {
        return !empty($this->token);
    }

    public function getDefaultOwner(): ?string {
        return $this->defaultOwner;
    }

    public function parseRepoUrl(?string $url): ?array {
        if (empty($url)) return null;
        $url = trim($url);

        // Regex for github.com URLs:
        // https://github.com/owner/repo or https://github.com/owner/repo.git or git@github.com:owner/repo.git
        if (preg_match('#github\.com[:/]([a-zA-Z0-9_\.-]+)/([a-zA-Z0-9_\.-]+?)(?:\.git|/)?$#i', $url, $m)) {
            return [
                'owner' => $m[1],
                'repo' => rtrim($m[2], '.git')
            ];
        }

        // owner/repo direct format
        if (preg_match('#^([a-zA-Z0-9_\.-]+)/([a-zA-Z0-9_\.-]+)$#i', $url, $m)) {
            return [
                'owner' => $m[1],
                'repo' => rtrim($m[2], '.git')
            ];
        }

        return null;
    }

    public function request(string $endpoint, string $method = 'GET', ?array $data = null): array {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'status' => 401,
                'message' => 'Token do GitHub não configurado no painel.'
            ];
        }

        $url = $this->baseUrl . '/' . ltrim($endpoint, '/');
        $ch = curl_init();

        $headers = [
            'Accept: application/vnd.github+json',
            'Authorization: Bearer ' . $this->token,
            'User-Agent: 3Pixel-CRM-Panel',
            'X-GitHub-Api-Version: 2022-11-28'
        ];

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            $headers[] = 'Content-Type: application/json';
            if ($data !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            }
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            if ($data !== null) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            }
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            return [
                'success' => false,
                'status' => $httpCode ?: 500,
                'message' => 'Erro de conexão cURL: ' . $curlError
            ];
        }

        $decoded = json_decode($response, true);

        if ($httpCode >= 200 && $httpCode < 300) {
            return [
                'success' => true,
                'status' => $httpCode,
                'data' => $decoded
            ];
        }

        $errMsg = $decoded['message'] ?? 'Erro retornado pela API do GitHub (' . $httpCode . ')';
        return [
            'success' => false,
            'status' => $httpCode,
            'message' => $errMsg,
            'data' => $decoded
        ];
    }

    public function testConnection(): array {
        $res = $this->request('user');
        if (!$res['success']) {
            return $res;
        }

        $user = $res['data'];
        return [
            'success' => true,
            'user' => [
                'login' => $user['login'] ?? '',
                'name' => $user['name'] ?? $user['login'] ?? '',
                'avatar_url' => $user['avatar_url'] ?? '',
                'html_url' => $user['html_url'] ?? '',
                'public_repos' => $user['public_repos'] ?? 0,
                'total_private_repos' => $user['total_private_repos'] ?? 0,
                'type' => $user['type'] ?? 'User'
            ]
        ];
    }

    public function getRepoDetails(string $owner, string $repo): array {
        $res = $this->request("repos/{$owner}/{$repo}");
        if (!$res['success']) {
            return $res;
        }

        $data = $res['data'];
        return [
            'success' => true,
            'repo' => [
                'id' => $data['id'] ?? null,
                'name' => $data['name'] ?? '',
                'full_name' => $data['full_name'] ?? '',
                'html_url' => $data['html_url'] ?? '',
                'private' => !empty($data['private']),
                'description' => $data['description'] ?? '',
                'default_branch' => $data['default_branch'] ?? 'main',
                'language' => $data['language'] ?? 'N/A',
                'open_issues_count' => $data['open_issues_count'] ?? 0,
                'stargazers_count' => $data['stargazers_count'] ?? 0,
                'forks_count' => $data['forks_count'] ?? 0,
                'created_at' => $data['created_at'] ?? '',
                'updated_at' => $data['updated_at'] ?? '',
                'pushed_at' => $data['pushed_at'] ?? ''
            ]
        ];
    }

    public function getLatestCommits(string $owner, string $repo, int $limit = 5): array {
        $res = $this->request("repos/{$owner}/{$repo}/commits?per_page={$limit}");
        if (!$res['success']) {
            return $res;
        }

        $list = [];
        if (is_array($res['data'])) {
            foreach ($res['data'] as $item) {
                $commitData = $item['commit'] ?? [];
                $authorData = $item['author'] ?? [];
                $committerData = $commitData['author'] ?? [];

                $rawDate = $committerData['date'] ?? '';
                $message = trim($commitData['message'] ?? '');
                $firstLine = strtok($message, "\n");

                $list[] = [
                    'sha' => $item['sha'] ?? '',
                    'short_sha' => substr($item['sha'] ?? '', 0, 7),
                    'message' => $firstLine,
                    'full_message' => $message,
                    'author_name' => $committerData['name'] ?? 'Desconhecido',
                    'author_login' => $authorData['login'] ?? ($committerData['name'] ?? ''),
                    'author_avatar' => $authorData['avatar_url'] ?? '',
                    'date' => $rawDate,
                    'relative_time' => $this->formatRelativeTime($rawDate),
                    'html_url' => $item['html_url'] ?? ''
                ];
            }
        }

        return [
            'success' => true,
            'commits' => $list
        ];
    }

    public function createRepository(string $name, string $description = '', bool $isPrivate = true, ?string $org = null): array {
        $sanitizedName = preg_replace('/[^a-zA-Z0-9_\.-]/', '-', trim($name));
        $sanitizedName = trim(preg_replace('/-+/', '-', $sanitizedName), '-');

        if (empty($sanitizedName)) {
            return [
                'success' => false,
                'message' => 'Nome de repositório inválido.'
            ];
        }

        $targetOrg = !empty($org) ? trim($org) : $this->defaultOwner;

        $payload = [
            'name' => $sanitizedName,
            'description' => $description,
            'private' => $isPrivate,
            'auto_init' => true
        ];

        $endpoint = (!empty($targetOrg) && $targetOrg !== 'user') 
            ? "orgs/{$targetOrg}/repos" 
            : "user/repos";

        $res = $this->request($endpoint, 'POST', $payload);

        // Fallback to user/repos if org creation failed
        if (!$res['success'] && !empty($targetOrg) && $targetOrg !== 'user') {
            $fallbackRes = $this->request('user/repos', 'POST', $payload);
            if ($fallbackRes['success']) {
                $res = $fallbackRes;
            }
        }

        if (!$res['success']) {
            return $res;
        }

        $data = $res['data'];
        return [
            'success' => true,
            'message' => 'Repositório criado com sucesso!',
            'repo' => [
                'name' => $data['name'] ?? $sanitizedName,
                'full_name' => $data['full_name'] ?? '',
                'html_url' => $data['html_url'] ?? '',
                'clone_url' => $data['clone_url'] ?? '',
                'ssh_url' => $data['ssh_url'] ?? '',
                'private' => !empty($data['private']),
                'default_branch' => $data['default_branch'] ?? 'main'
            ]
        ];
    }

    private function formatRelativeTime(?string $dateStr): string {
        if (empty($dateStr)) return '';
        $time = strtotime($dateStr);
        if (!$time) return $dateStr;

        $diff = time() - $time;
        if ($diff < 60) return 'agora há pouco';
        if ($diff < 3600) return 'há ' . floor($diff / 60) . ' min';
        if ($diff < 86400) return 'há ' . floor($diff / 3600) . ' h';
        if ($diff < 2592000) return 'há ' . floor($diff / 86400) . ' dias';
        return date('d/m/Y', $time);
    }
}

