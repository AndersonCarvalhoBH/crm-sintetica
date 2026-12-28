#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT_DIR"
mkdir -p logs
LOG_FILE="logs/git-push_$(date +%Y%m%d).log"

exec > >(tee -a "$LOG_FILE") 2>&1

echo "========================================"
echo "[GIT] Iniciando COMMIT + PUSH em $(date '+%Y-%m-%d %H:%M:%S')"

BRANCH="main"
if [[ -f ".env.deploy" ]]; then
  set -a; source .env.deploy; set +a
  BRANCH="${DEPLOY_GIT_BRANCH:-main}"
fi

COMMIT_MSG="${1:-chore: autodeploy $(date '+%Y-%m-%d %H:%M:%S')}"

git add -A
if ! git diff --cached --quiet; then
  git commit -m "$COMMIT_MSG"
  echo "[GIT] Commit criado: $COMMIT_MSG"
else
  echo "[GIT] Nenhuma alteração nova para commitar."
fi

git push origin "$BRANCH"
echo "[GIT] Push concluído na branch '$BRANCH'."
