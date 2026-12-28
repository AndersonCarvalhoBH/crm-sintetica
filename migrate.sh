#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT_DIR"
mkdir -p logs backups
LOG_FILE="logs/migrate_$(date +%Y%m%d).log"

exec > >(tee -a "$LOG_FILE") 2>&1

echo "========================================"
echo "[MIGRATE] Iniciando em $(date '+%Y-%m-%d %H:%M:%S')"

if [[ ! -f ".env.deploy" ]]; then
  echo "[MIGRATE] ERRO: .env.deploy não encontrado." >&2
  exit 1
fi

set -a; source .env.deploy; set +a

PHP_BIN="$(command -v php || true)"
if [[ -z "$PHP_BIN" && -x "/Applications/MAMP/bin/php/php8.3.30/bin/php" ]]; then
  PHP_BIN="/Applications/MAMP/bin/php/php8.3.30/bin/php"
fi
if [[ -z "$PHP_BIN" ]]; then
  echo "[MIGRATE] ERRO: PHP CLI não encontrado." >&2
  exit 1
fi

echo "[MIGRATE] Etapa 1/2: Backup pré-migração (rollback point)..."
"$PHP_BIN" scripts/db_backup.php

echo "[MIGRATE] Etapa 2/2: Aplicando migrações pendentes..."
"$PHP_BIN" scripts/db_migrate.php

echo "[MIGRATE] Concluído com sucesso em $(date '+%Y-%m-%d %H:%M:%S')"
