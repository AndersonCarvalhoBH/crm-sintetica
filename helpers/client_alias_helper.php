<?php
/**
 * Helper para Gerenciamento de Múltiplos IDs do Asaas (Aliases) e Fusão de Perfis de Clientes
 * CRM 3 Pixel
 */

if (!function_exists('ensureClientAliasSchema')) {
    function ensureClientAliasSchema(PDO $pdo): void {
        static $checked = false;
        if ($checked) return;
        
        try {
            // 1. Tabela de Aliases
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS client_asaas_aliases (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    client_id INT NOT NULL,
                    asaas_customer_id VARCHAR(100) NOT NULL,
                    description VARCHAR(255) NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_asaas_cust (asaas_customer_id),
                    INDEX idx_client_id (client_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");

            // 2. Coluna merged_into_client_id em clients
            $stmt = $pdo->query("SHOW COLUMNS FROM clients LIKE 'merged_into_client_id'");
            if (!$stmt->fetch()) {
                $pdo->exec("ALTER TABLE clients ADD COLUMN merged_into_client_id INT NULL DEFAULT NULL AFTER status");
            }
            
            $checked = true;
        } catch (Throwable $e) {
            error_log("Erro ao inicializar schema de aliases: " . $e->getMessage());
        }
    }
}

if (!function_exists('getClientAsaasIds')) {
    /**
     * Retorna todos os IDs do Asaas vinculados ao cliente (ID principal + aliases)
     * Retorna array associativo: [ 'cus_123' => 'Conta Principal (CNPJ)', 'cus_456' => 'Leonardo (CPF)' ]
     */
    function getClientAsaasIds(PDO $pdo, int $clientId): array {
        ensureClientAliasSchema($pdo);
        
        $ids = [];
        
        // 1. ID principal da tabela clients
        $stmt = $pdo->prepare("SELECT id, name, cpf_cnpj, asaas_customer_id, asaas_id FROM clients WHERE id = ?");
        $stmt->execute([$clientId]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($client) {
            $mainAsaasId = $client['asaas_customer_id'] ?? $client['asaas_id'] ?? null;
            if (!empty($mainAsaasId)) {
                $desc = $client['name'];
                if (!empty($client['cpf_cnpj'])) {
                    $desc .= " (" . formatCpfCnpj($client['cpf_cnpj']) . ")";
                }
                $ids[$mainAsaasId] = $desc;
            }
        }
        
        // 2. Aliases cadastrados
        $stmt = $pdo->prepare("SELECT asaas_customer_id, description FROM client_asaas_aliases WHERE client_id = ?");
        $stmt->execute([$clientId]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($row['asaas_customer_id'])) {
                $ids[$row['asaas_customer_id']] = !empty($row['description']) ? $row['description'] : 'Conta Vinculada';
            }
        }
        
        // 3. Clientes que foram mesclados neste
        $stmt = $pdo->prepare("SELECT asaas_customer_id, asaas_id, name, cpf_cnpj FROM clients WHERE merged_into_client_id = ?");
        $stmt->execute([$clientId]);
        while ($merged = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $mergedId = $merged['asaas_customer_id'] ?? $merged['asaas_id'] ?? null;
            if (!empty($mergedId) && !isset($ids[$mergedId])) {
                $desc = $merged['name'];
                if (!empty($merged['cpf_cnpj'])) {
                    $desc .= " (" . formatCpfCnpj($merged['cpf_cnpj']) . ")";
                }
                $ids[$mergedId] = $desc;
            }
        }
        
        return $ids;
    }
}

if (!function_exists('findMasterClientByAsaasCustomerId')) {
    /**
     * Resolve um asaas_customer_id para o cliente principal (Master)
     */
    function findMasterClientByAsaasCustomerId(PDO $pdo, string $asaasCustomerId): ?array {
        ensureClientAliasSchema($pdo);
        
        // 1. Tentar busca direta em clients
        $stmt = $pdo->prepare("SELECT * FROM clients WHERE asaas_customer_id = ? OR asaas_id = ? LIMIT 1");
        $stmt->execute([$asaasCustomerId, $asaasCustomerId]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // Se encontrou e ele foi mesclado em outro, retornar o master
        if ($client && !empty($client['merged_into_client_id'])) {
            $stmtMaster = $pdo->prepare("SELECT * FROM clients WHERE id = ? LIMIT 1");
            $stmtMaster->execute([$client['merged_into_client_id']]);
            $master = $stmtMaster->fetch(PDO::FETCH_ASSOC);
            if ($master) return $master;
        }
        
        if ($client) {
            return $client;
        }
        
        // 2. Tentar busca via aliases
        $stmt = $pdo->prepare("
            SELECT c.* 
            FROM client_asaas_aliases a 
            JOIN clients c ON c.id = a.client_id 
            WHERE a.asaas_customer_id = ? 
            LIMIT 1
        ");
        $stmt->execute([$asaasCustomerId]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($client && !empty($client['merged_into_client_id'])) {
            $stmtMaster = $pdo->prepare("SELECT * FROM clients WHERE id = ? LIMIT 1");
            $stmtMaster->execute([$client['merged_into_client_id']]);
            $master = $stmtMaster->fetch(PDO::FETCH_ASSOC);
            if ($master) return $master;
        }
        
        return $client ?: null;
    }
}

if (!function_exists('formatCpfCnpj')) {
    function formatCpfCnpj(?string $val): string {
        if (!$val) return '';
        $digits = preg_replace('/\D/', '', $val);
        if (strlen($digits) === 11) {
            return preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $digits);
        } elseif (strlen($digits) === 14) {
            return preg_replace('/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/', '$1.$2.$3/$4-$5', $digits);
        }
        return $val;
    }
}
