#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT_DIR"
mkdir -p logs
LOG_FILE="logs/run-all_$(date +%Y%m%d).log"

exec > >(tee -a "$LOG_FILE") 2>&1

echo "============================================================"
echo "[RUN-ALL] PIPELINE: COMMIT -> PUSH -> MIGRAR -> DEPLOYAR -> VALIDAR"
echo "[RUN-ALL] Início: $(date '+%Y-%m-%d %H:%M:%S')"
echo "============================================================"

COMMIT_MSG="${1:-chore: autodeploy $(date '+%Y-%m-%d %H:%M:%S')}"

./git-push.sh "$COMMIT_MSG"
./migrate.sh
./seed.sh
./deploy.sh

echo "============================================================"
echo "[RUN-ALL] PIPELINE CONCLUÍDO COM SUCESSO em $(date '+%Y-%m-%d %H:%M:%S')"
echo "============================================================"
