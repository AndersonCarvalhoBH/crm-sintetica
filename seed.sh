#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT_DIR"
mkdir -p logs
LOG_FILE="logs/seed_$(date +%Y%m%d).log"

exec > >(tee -a "$LOG_FILE") 2>&1

echo "========================================"
echo "[SEED] Iniciando em $(date '+%Y-%m-%d %H:%M:%S')"

if [[ ! -f ".env.deploy" ]]; then
  echo "[SEED] ERRO: .env.deploy não encontrado." >&2
  exit 1
fi

set -a; source .env.deploy; set +a

PHP_BIN="$(command -v php || true)"
if [[ -z "$PHP_BIN" && -x "/Applications/MAMP/bin/php/php8.3.30/bin/php" ]]; then
  PHP_BIN="/Applications/MAMP/bin/php/php8.3.30/bin/php"
fi

"$PHP_BIN" scripts/db_seed.php
echo "[SEED] Concluído em $(date '+%Y-%m-%d %H:%M:%S')"
