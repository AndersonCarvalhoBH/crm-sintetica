<?php
if (!headers_sent()) { header('Content-Type: text/html; charset=utf-8'); }
ini_set('default_charset', 'UTF-8');
require_once __DIR__ . '/database.php';

function getUserAccess(PDO $pdo, $userId) {
    $stmt = $pdo->prepare("SELECT u.user_type_id, t.slug, t.permissions_json
        FROM users u
        LEFT JOIN user_types t ON t.id = u.user_type_id
        WHERE u.id = ?");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $permissions = [];
    if (!empty($row['permissions_json'])) {
        $permissions = json_decode($row['permissions_json'], true);
    }
    $row['permissions'] = is_array($permissions) ? $permissions : [];
    return $row;
}

function userHasPermission($permission) {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (!isset($_SESSION['user_id'])) {
        return false;
    }
    if (($_SESSION['role'] ?? '') !== 'admin') {
        return false;
    }
    static $cache = null;
    if ($cache === null) {
        try {
            $pdo = Database::getInstance()->getConnection();
            $access = getUserAccess($pdo, $_SESSION['user_id']);
            $cache = [
                'all' => empty($access['user_type_id']) || ($access['slug'] ?? '') === 'admin',
                'permissions' => $access['permissions'] ?? []
            ];
        } catch (Throwable $e) {
            $cache = ['all' => false, 'permissions' => []];
        }
    }
    if ($cache['all']) {
        return true;
    }
    return in_array($permission, $cache['permissions'], true);
}

/**
 * Verifica se um módulo está habilitado (não oculto em app_settings.sidebar_hidden_items).
 * Se o administrador reativar o módulo em Configurações > Geral, volta a retornar true.
 */
function isModuleEnabled($moduleKey) {
    static $hiddenModules = null;
    if ($hiddenModules === null) {
        $hiddenModules = [];
        try {
            $pdo = Database::getInstance()->getConnection();
            $raw = null;
            try {
                $st = $pdo->query("SELECT `value` FROM app_settings WHERE `key` = 'sidebar_hidden_items' LIMIT 1");
                $raw = $st ? $st->fetchColumn() : null;
            } catch (Throwable $eCol) {
                $st = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'sidebar_hidden_items' LIMIT 1");
                $raw = $st ? $st->fetchColumn() : null;
            }
            if ($raw) {
                $dec = json_decode((string)$raw, true);
                if (is_array($dec)) $hiddenModules = $dec;
            }
        } catch (Throwable $e) {}
    }
    return !in_array($moduleKey, $hiddenModules, true);
}

?>
