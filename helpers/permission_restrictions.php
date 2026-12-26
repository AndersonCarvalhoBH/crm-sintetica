<?php
/**
 * Permissões de RESTRIÇÃO — complementam config/permissions.php (que fica em
 * config/, protegido pelo bloqueio de deploy de tools/deploy_files.php, então
 * qualquer coisa nova de permissão que precise de deploy frequente vive aqui).
 *
 * Polaridade invertida em relação a userHasPermission(): aqui, checkbox
 * MARCADO = mais restrito. Isso é proposital — como nenhum Tipo de Usuário
 * existente tem essas chaves em permissions_json hoje, o comportamento padrão
 * (chave ausente) continua sendo o de sempre (ninguém perde acesso que já
 * tinha ao ligar esta feature). Só fica mais restrito quem o admin marcar
 * explicitamente na tela de Usuários > Tipos de Usuário.
 *
 * Requer que config/database.php e config/permissions.php (getUserAccess())
 * já tenham sido incluídos antes.
 */

function getUserRestrictions() {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    // Clientes e sessões de impersonação de cliente nunca sofrem restrições de equipe interna.
    // Sessões de staff (seja login direto ou impersonação de membro da equipe) DEVEM sofrer as restrições do perfil.
    $isClientSession = !isset($_SESSION['user_id']) 
        || ($_SESSION['role'] ?? '') !== 'admin' 
        || (($_SESSION['_impersonated_type'] ?? '') === 'client');
    if ($isClientSession) {
        return ['full_admin' => true, 'permissions' => []];
    }
    static $cache = null;
    if ($cache === null) {
        try {
            $pdo = Database::getInstance()->getConnection();
            $access = getUserAccess($pdo, $_SESSION['user_id']);
            $cache = [
                'full_admin' => empty($access['user_type_id']) || ($access['slug'] ?? '') === 'admin',
                'permissions' => $access['permissions'] ?? []
            ];
        } catch (Throwable $e) {
            // Falha ao consultar: nao restringe (mesmo comportamento de antes desta feature existir).
            $cache = ['full_admin' => true, 'permissions' => []];
        }
    }
    return $cache;
}

/**
 * true = este usuário NÃO deve ver valores financeiros de clientes (assinatura,
 * valor de projeto, faturas, etc.) em nenhuma tela ou resposta de API.
 * Administrador total (sem Tipo de Usuário restrito) nunca é afetado.
 */
function userMustHideClientValues() {
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    return in_array('clientes_ocultar_valores', $access['permissions'], true);
}

/**
 * true = este usuário só deve ver os clientes/projetos em que está alocado
 * (tabela project_members), não a base inteira. Administrador total nunca é afetado.
 */
function userMustScopeToAllocatedProjects() {
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    return in_array('clientes_apenas_alocados', $access['permissions'], true);
}

/**
 * true = este usuário não deve ver "Briefing Templates" nem "Documentos"
 * dentro do menu Clientes. Administrador total nunca é afetado.
 */
function userMustHideBriefingDocumentos() {
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    return in_array('clientes_ocultar_briefing_documentos', $access['permissions'], true);
}

/**
 * true = este usuário NÃO deve ver a seção "Histórico de Pagamentos", cobranças
 * Asaas/PIX nem controles de Assinatura Asaas na Ficha do Cliente.
 */
function userMustHidePaymentHistory() {
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    return in_array('clientes_ocultar_historico_pagamentos', $access['permissions'], true);
}

/**
 * true = este usuário NÃO deve ver o card "Lucro Real & Retorno (ROI)" dentro do projeto.
 */
function userMustHideProjectRoi() {
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    return in_array('projetos_ocultar_roi', $access['permissions'], true);
}

/**
 * true = este usuário NÃO deve ver nem acionar "Mudar de Plano" dentro do projeto.
 */
function userMustHideProjectChangePlan() {
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    return in_array('projetos_ocultar_mudar_plano', $access['permissions'], true);
}

/**
 * true = este usuário NÃO deve ver a aba/seção "Contratos" no projeto e na ficha do cliente.
 */
function userMustHideProjectContracts() {
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    return in_array('projetos_ocultar_contratos', $access['permissions'], true);
}

/**
 * true = este usuário NÃO deve ver a aba/seção "Propostas" no projeto e na ficha do cliente.
 */
function userMustHideProjectProposals() {
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    return in_array('projetos_ocultar_propostas', $access['permissions'], true);
}

/**
 * true = este usuário NÃO deve ver a aba "Notas Fiscais" / emissão de NFS-e dentro do projeto.
 */
function userMustHideProjectInvoices() {
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    return in_array('projetos_ocultar_notas_fiscais', $access['permissions'], true);
}

/**
 * Verifica de forma unificada se uma aba específica de dentro do projeto deve ficar oculta
 * para o perfil do usuário logado. Super Admin nunca é afetado.
 */
function userMustHideProjectTab($tabKey) {
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    $map = [
        'overview'   => 'projetos_ocultar_aba_visao_geral',
        'training'   => 'projetos_ocultar_aba_treinamento',
        'tasks'      => 'projetos_ocultar_aba_tarefas',
        'tickets'    => 'projetos_ocultar_aba_chamados',
        'comments'   => 'projetos_ocultar_aba_comentarios',
        'files'      => 'projetos_ocultar_aba_arquivos',
        'notes'      => 'projetos_ocultar_aba_notas',
        'briefing'   => 'projetos_ocultar_aba_briefing',
        'contracts'  => 'projetos_ocultar_contratos',
        'proposals'  => 'projetos_ocultar_propostas',
        'invoices'   => 'projetos_ocultar_notas_fiscais',
        'checklists' => 'projetos_ocultar_aba_checklists',
    ];
    $permKey = $map[$tabKey] ?? null;
    if (!$permKey) {
        return false;
    }
    return in_array($permKey, $access['permissions'], true);
}

/**
 * true = este usuário só deve ver chamados dos projetos em que está alocado
 * (tabela project_members), não a base inteira. Administrador total nunca é afetado.
 */
function userMustScopeChamadosToAllocated() {
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    return in_array('chamados_apenas_alocados', $access['permissions'], true);
}

/**
 * true = este usuário só deve ver tarefas dos projetos em que está alocado
 * (tabela project_members) ou tarefas que estejam atribuídas diretamente a ele.
 * Administrador total (Super Admin) nunca é afetado.
 */
function userMustScopeTarefasToAllocated() {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $isClientSession = !isset($_SESSION['user_id']) 
        || ($_SESSION['role'] ?? '') !== 'admin' 
        || (($_SESSION['_impersonated_type'] ?? '') === 'client');
    if ($isClientSession) {
        return false;
    }
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    // Todo perfil interno que não seja Super Admin só vê tarefas dos projetos relacionados
    return true;
}

/**
 * IDs dos projetos em que o usuário está alocado:
 * - Membro do projeto (project_members)
 * - Responsável atribuído a tarefas do projeto (project_tasks.assigned_to)
 * - Colaborador atribuído em tarefas do projeto (task_assignees)
 */
function getAllocatedProjectIds(PDO $pdo, $userId) {
    try {
        $userId = (int)$userId;
        $stmt = $pdo->prepare("
            SELECT DISTINCT project_id FROM project_members WHERE user_id = ?
            UNION
            SELECT DISTINCT project_id FROM project_tasks WHERE assigned_to = ? AND project_id IS NOT NULL
            UNION
            SELECT DISTINCT pt.project_id FROM task_assignees ta
            INNER JOIN project_tasks pt ON pt.id = ta.task_id
            WHERE ta.user_id = ? AND pt.project_id IS NOT NULL
        ");
        $stmt->execute([$userId, $userId, $userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_filter(array_map('intval', $rows)));
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Alias para manter compatibilidade com códigos que chamam getUserRelatedProjectIds
 */
function getUserRelatedProjectIds(PDO $pdo, $userId) {
    return getAllocatedProjectIds($pdo, $userId);
}

/**
 * Checagem genérica de restrição "ocultar item de submenu" — pros submenus
 * que não precisam de uma função própria nomeada, só de uma chave de
 * restrição dentro do módulo pai (ver checkboxes com ⚠ em usuarios.php).
 * Administrador total nunca é afetado.
 */
function userMustHideSubmenuItem($restrictionKey) {
    $access = getUserRestrictions();
    if ($access['full_admin']) {
        return false;
    }
    return in_array($restrictionKey, $access['permissions'], true);
}

/**
 * IDs dos clientes que têm ao menos um projeto em que o usuário logado está
 * alocado. Usar só quando userMustScopeToAllocatedProjects() for true.
 */
function getAllocatedClientIds(PDO $pdo, $userId) {
    try {
        $projIds = getAllocatedProjectIds($pdo, $userId);
        if (empty($projIds)) {
            return [];
        }
        $in = implode(',', array_fill(0, count($projIds), '?'));
        $stmt = $pdo->prepare("
            SELECT DISTINCT client_id
            FROM projects
            WHERE id IN ({$in}) AND client_id IS NOT NULL
        ");
        $stmt->execute($projIds);
        return array_values(array_filter(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * IDs dos usuários internos (role='admin', ativos) que devem receber
 * notificações financeiras (pagamento recebido, nova assinatura, etc.) — ou
 * seja, TODOS exceto quem tem 'clientes_ocultar_valores' marcado no Tipo de
 * Usuário. Diferente de getUserRestrictions()/userMustHideClientValues(),
 * não depende de sessão (usada em webhook_asaas.php, que roda sem usuário
 * logado — o Asaas chama direto), por isso recebe $pdo e olha o
 * permissions_json de cada usuário individualmente.
 */
function getFinancialNotificationRecipients(PDO $pdo) {
    try {
        $stmt = $pdo->query("
            SELECT u.id, u.user_type_id, t.slug, t.permissions_json
            FROM users u
            LEFT JOIN user_types t ON t.id = u.user_type_id
            WHERE u.role = 'admin' AND u.status = 'active'
        ");
        $ids = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $isFullAdmin = empty($row['user_type_id']) || ($row['slug'] ?? '') === 'admin';
            if ($isFullAdmin) {
                $ids[] = (int) $row['id'];
                continue;
            }
            $perms = !empty($row['permissions_json']) ? json_decode($row['permissions_json'], true) : [];
            if (!is_array($perms) || !in_array('clientes_ocultar_valores', $perms, true)) {
                $ids[] = (int) $row['id'];
            }
        }
        return $ids;
    } catch (Throwable $e) {
        // Falha ao checar restrição: mantém o comportamento de antes desta
        // feature existir (notifica todo mundo com role=admin) em vez de
        // silenciosamente não notificar ninguém.
        try {
            $stmt = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active'");
            return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e2) {
            return [];
        }
    }
}
