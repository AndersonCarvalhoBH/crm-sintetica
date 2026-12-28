#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT_DIR"
mkdir -p logs
LOG_FILE="logs/deploy_$(date +%Y%m%d).log"

exec > >(tee -a "$LOG_FILE") 2>&1

echo "========================================"
echo "[DEPLOY] Iniciando em $(date '+%Y-%m-%d %H:%M:%S')"

if [[ ! -f ".env.deploy" ]]; then
  echo "[DEPLOY] ERRO: .env.deploy não encontrado." >&2
  exit 1
fi

set -a; source .env.deploy; set +a

PHP_BIN="$(command -v php || true)"
if [[ -z "$PHP_BIN" && -x "/Applications/MAMP/bin/php/php8.3.30/bin/php" ]]; then
  PHP_BIN="/Applications/MAMP/bin/php/php8.3.30/bin/php"
fi

"$PHP_BIN" scripts/ftp_deploy.php "$@"

APP_URL="${DEPLOY_APP_URL:-https://painel.sinteticasolutions.com.br}"
APP_URL="${APP_URL%/}"

echo "[VALIDATE] Validando endpoints em ${APP_URL}..."
for EP in "/login.php" "/"; do
  STATUS=$(curl -sS -L -o /dev/null -w "%{http_code}" --max-time 20 "${APP_URL}${EP}" || echo "000")
  echo "[VALIDATE] GET ${APP_URL}${EP} -> HTTP ${STATUS}"
  if [[ "$STATUS" != "200" ]]; then
    echo "[VALIDATE] FALHA: esperado HTTP 200 em ${APP_URL}${EP}, recebido ${STATUS}" >&2
    exit 1
  fi
done

echo "[DEPLOY] Deploy e validação concluídos com sucesso em $(date '+%Y-%m-%d %H:%M:%S')"
