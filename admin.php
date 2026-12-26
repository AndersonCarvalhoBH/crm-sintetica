<?php
// Dashboard Admin - Painel Principal (Refatorado)
header('Content-Type: text/html; charset=UTF-8');

session_start();

// Verificação de segurança reforçada - apenas admin pode acessar
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    // Se for cliente, redirecionar para login do cliente
    if (isset($_SESSION['role']) && $_SESSION['role'] === 'client') {
        header('Location: login_cliente.php');
        exit;
    }
    // Para outros casos, redirecionar para login admin
    header('Location: login.php');
    exit;
}

// Carregar configurações essenciais
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/permissions.php';

// Conexão com o banco de dados
try {
    $pdo = Database::getInstance()->getConnection();
} catch (Exception $e) {
    die("Erro crítico: Não foi possível conectar ao banco de dados.");
}

// Definição de variáveis para o dashboard
$pageTitle = "Dashboard Admin - SINTETICA CRM";
$activeMenu = 'dashboard';
$userName = $_SESSION['user_name'] ?? 'Admin';

include __DIR__ . '/partials/admin_layout_start.php';
?>

<!-- Notificações (Dashboard Only) -->
<?php 
$notifFile = __DIR__ . '/notifications_system.php';
if (file_exists($notifFile)) include $notifFile; 
?>

<!-- Conteúdo do Dashboard -->
<?php include __DIR__ . '/load_section_dashboard.php'; ?>

<!-- Script Global de Ajuda (Formatadores) -->
<script>
    function formatMoney(value) {
        return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(value);
    }
    
    function formatShortDate(dateStr) {
        if (!dateStr) return '';
        const d = new Date(dateStr);
        return d.getDate().toString().padStart(2, '0') + '/' + (d.getMonth() + 1).toString().padStart(2, '0');
    }

    function formatTimestamp(ts) {
        return ts; 
    }

    function escapeHtml(text) {
        if (!text) return text;
        return text
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }
</script>

<?php include __DIR__ . '/partials/admin_layout_end.php'; ?>
