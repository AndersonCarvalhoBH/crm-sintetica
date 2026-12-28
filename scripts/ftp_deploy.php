<?php
/**
 * scripts/ftp_deploy.php — Deploy incremental via FTP (sem expor senhas)
 * Uso: php scripts/ftp_deploy.php [--full]
 */
declare(strict_types=1);

$ftpHost = getenv('DEPLOY_FTP_HOST') ?: '';
$ftpPort = (int)(getenv('DEPLOY_FTP_PORT') ?: 21);
$ftpUser = getenv('DEPLOY_FTP_USER') ?: '';
$ftpPass = getenv('DEPLOY_FTP_PASS') ?: '';
$ftpRoot = rtrim(getenv('DEPLOY_FTP_ROOT') ?: '/', '/');
if ($ftpRoot === '') $ftpRoot = '';

$dbHost = getenv('DEPLOY_DB_HOST') ?: '';
$dbPort = getenv('DEPLOY_DB_PORT') ?: '3306';
$dbName = getenv('DEPLOY_DB_NAME') ?: '';
$dbUser = getenv('DEPLOY_DB_USER') ?: '';
$dbPass = getenv('DEPLOY_DB_PASS') ?: '';
$appUrl = getenv('DEPLOY_APP_URL') ?: 'https://painel.sinteticasolutions.com.br';
$appEnv = getenv('DEPLOY_APP_ENV') ?: 'production';

if (!$ftpHost || !$ftpUser || !$ftpPass) {
    fwrite(STDERR, "[DEPLOY] Erro: variáveis DEPLOY_FTP_* não configuradas.\n");
    exit(1);
}

$fullMode = in_array('--full', $argv, true);
$rootDir = dirname(__DIR__);
$manifestFile = $rootDir . '/.deploy_manifest.json';
$manifest = (!$fullMode && file_exists($manifestFile))
    ? (json_decode((string)file_get_contents($manifestFile), true) ?: [])
    : [];

// Lista arquivos versionados no Git (ou apenas os alterados se DEPLOY_CHANGED_FILES estiver definido)
$changedEnv = trim((string)(getenv('DEPLOY_CHANGED_FILES') ?: ''));
if (!$fullMode && $changedEnv !== '') {
    $cmdOut = array_values(array_filter(array_map('trim', explode("\n", $changedEnv))));
} else {
    $cmdOut = [];
    exec('cd ' . escapeshellarg($rootDir) . ' && git ls-files', $cmdOut, $rc);
    if ($rc !== 0 || empty($cmdOut)) {
        fwrite(STDERR, "[DEPLOY] Erro ao listar arquivos via git ls-files.\n");
        exit(1);
    }
}

// Exclui scripts de deploy local e arquivos internos do GitHub do upload
$excludePrefixes = ['.git/', '.github/', 'scripts/', '.env.deploy'];
$filesToCheck = array_values(array_filter($cmdOut, function ($f) use ($excludePrefixes, $rootDir) {
    foreach ($excludePrefixes as $p) {
        if (str_starts_with($f, $p)) return false;
    }
    return is_file($rootDir . '/' . $f);
}));

$toUpload = [];
$newManifest = $manifest;
foreach ($filesToCheck as $rel) {
    $hash = sha1_file($rootDir . '/' . $rel);
    if ($fullMode || $changedEnv !== '' || ($manifest[$rel] ?? '') !== $hash) {
        $toUpload[$rel] = $hash;
    }
}

echo "[DEPLOY] Conectando ao FTP {$ftpHost}:{$ftpPort}...\n";
$conn = @ftp_connect($ftpHost, $ftpPort, 20);
if (!$conn) {
    fwrite(STDERR, "[DEPLOY] Falha ao conectar ao servidor FTP.\n");
    exit(1);
}
if (!@ftp_login($conn, $ftpUser, $ftpPass)) {
    ftp_close($conn);
    fwrite(STDERR, "[DEPLOY] Falha de autenticação FTP.\n");
    exit(1);
}
ftp_pasv($conn, true);

$createdDirs = [];
$ensureRemoteDir = function (string $remoteDir) use ($conn, &$createdDirs): void {
    if ($remoteDir === '' || $remoteDir === '/' || isset($createdDirs[$remoteDir])) return;
    $parts = explode('/', trim($remoteDir, '/'));
    $path = '';
    foreach ($parts as $part) {
        $path .= '/' . $part;
        if (isset($createdDirs[$path])) continue;
        @ftp_mkdir($conn, $path);
        $createdDirs[$path] = true;
    }
};

$total = count($toUpload);
echo "[DEPLOY] Arquivos para enviar: {$total} (de " . count($filesToCheck) . " rastreados)\n";

$sent = 0;
$failed = 0;
foreach ($toUpload as $rel => $hash) {
    $localPath = $rootDir . '/' . $rel;
    $remotePath = ($ftpRoot === '' ? '' : $ftpRoot) . '/' . ltrim($rel, '/');
    $remoteDir = dirname($remotePath);
    $ensureRemoteDir($remoteDir);

    if (@ftp_put($conn, $remotePath, $localPath, FTP_BINARY)) {
        $newManifest[$rel] = $hash;
        $sent++;
        if ($sent % 25 === 0 || $sent === $total) {
            echo "[DEPLOY] Progresso: {$sent}/{$total}\n";
        }
    } else {
        $failed++;
        fwrite(STDERR, "[DEPLOY] Falha ao enviar: {$rel}\n");
    }
}

// Gera e envia .env de produção em arquivo temporário seguro
if ($dbHost && $dbName && $dbUser) {
    $secret = $manifest['__app_secret'] ?? bin2hex(random_bytes(32));
    $newManifest['__app_secret'] = $secret;
    $envContent = "# Gerado automaticamente pelo autodeploy em " . date('Y-m-d H:i:s') . "\n"
        . "APP_ENV={$appEnv}\n"
        . "APP_DEBUG=false\n"
        . "APP_URL={$appUrl}\n"
        . "APP_SECRET={$secret}\n"
        . "SESSION_LIFETIME=43200\n\n"
        . "DB_HOST={$dbHost}\n"
        . "DB_PORT={$dbPort}\n"
        . "DB_NAME={$dbName}\n"
        . "DB_USER={$dbUser}\n"
        . "DB_PASS={$dbPass}\n"
        . "DB_CHARSET=utf8mb4\n";

    $tmpEnv = tempnam(sys_get_temp_dir(), 'envprod_');
    file_put_contents($tmpEnv, $envContent);
    $remoteEnv = ($ftpRoot === '' ? '' : $ftpRoot) . '/.env';
    if (@ftp_put($conn, $remoteEnv, $tmpEnv, FTP_BINARY)) {
        echo "[DEPLOY] .env de produção sincronizado no servidor.\n";
    } else {
        fwrite(STDERR, "[DEPLOY] Aviso: não foi possível enviar .env remoto.\n");
    }
    @unlink($tmpEnv);
}

ftp_close($conn);
file_put_contents($manifestFile, json_encode($newManifest, JSON_PRETTY_PRINT));

if ($failed > 0) {
    fwrite(STDERR, "[DEPLOY] Concluído com {$failed} falha(s).\n");
    exit(1);
}

echo "[DEPLOY] Upload FTP concluído com sucesso ({$sent} arquivos enviados).\n";
exit(0);
