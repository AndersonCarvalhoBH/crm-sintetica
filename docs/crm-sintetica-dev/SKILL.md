---
name: crm-sintetica-dev
description: Guia operacional completo para configurar o ambiente local, desenvolver, criar migrations e publicar alterações no CRM da SINTETICA Solutions (painel.sinteticasolutions.com.br) com deploy automático via GitHub Actions.
---

# CRM SINTETICA Solutions — Skill de Desenvolvimento & Deploy

Este repositório está conectado diretamente à hospedagem e ao banco de produção via **GitHub Actions** (`.github/workflows/deploy.yml`).
Você **não precisa de credenciais FTP nem acesso ao banco de produção** para publicar alterações: basta dar `git push` na branch `main`.

---

## 1. Setup Inicial (Primeira Vez na Máquina)

### 1.1 Clonar o repositório
```bash
git clone https://github.com/AndersonCarvalhoBH/crm-sintetica.git
cd crm-sintetica
```

### 1.2 Instalar dependências (opcional, para recursos Composer locais)
```bash
composer install
```

### 1.3 Configurar o `.env` local
Crie o arquivo `.env` na raiz (ele é ignorado pelo `.gitignore`):
```env
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8888/crm-sintetica
APP_SECRET=troque_por_uma_chave_aleatoria_local
SESSION_LIFETIME=43200

DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=crm_sintetica_local
DB_USER=root
DB_PASS=root
DB_CHARSET=utf8mb4
```
*(Ajuste `APP_URL`, `DB_PORT` — ex.: `8889` no MAMP — e `DB_PASS` conforme seu servidor local).*

### 1.4 Subir o banco de dados local
Crie o banco vazio `crm_sintetica_local` no MySQL local e aplique as tabelas + migrations na ordem:
```bash
# Se quiser usar os scripts locais (preenchendo .env.deploy apenas com dados locais):
# 1. Importe database/base_tables.sql
# 2. Aplique todos os arquivos em migrations/*.sql em ordem alfabética
```
Ou rode via PHP CLI (substituindo host/porta/user/pass pelos do seu MySQL local):
```bash
DEPLOY_DB_HOST=127.0.0.1 DEPLOY_DB_PORT=3306 DEPLOY_DB_NAME=crm_sintetica_local DEPLOY_DB_USER=root DEPLOY_DB_PASS=root php scripts/db_migrate.php
DEPLOY_DB_HOST=127.0.0.1 DEPLOY_DB_PORT=3306 DEPLOY_DB_NAME=crm_sintetica_local DEPLOY_DB_USER=root DEPLOY_DB_PASS=root php scripts/db_seed.php
```

---

## 2. Fluxo Diário (Atualizar, Desenvolver e Publicar)

### Passo 1 — Sempre sincronize antes de começar
```bash
git pull origin main
```

### Passo 2 — Desenvolva e valide localmente
- Rode `php -l arquivo_editado.php` antes de commitar para garantir zero erros de sintaxe.
- **Se precisar criar/alterar tabelas ou colunas no banco:**
  - **NUNCA** altere apenas manualmente no banco local — crie um arquivo `.sql` na pasta `migrations/` com a data no nome:
    ```
    migrations/YYYYMMDD_descricao_curta.sql
    ```
  - Use sempre `CREATE TABLE IF NOT EXISTS ...` e queries idempotentes.
  - O sistema controla o que já foi executado pela tabela `schema_migrations` em produção.

### Passo 3 — Subir para o GitHub (Publicação Automática)
```bash
git add .
git commit -m "feat: descrição clara do que foi feito"
git push origin main
```

---

## 3. O que acontece automaticamente após o `git push`

O workflow `.github/workflows/deploy.yml` entra em ação na nuvem em ~35 segundos:
1. **Backup pré-migração (Rollback):** gera dump completo do banco de produção e salva como artifact no GitHub (retenção de 7 dias).
2. **Migrations:** executa qualquer arquivo novo em `migrations/*.sql` no MySQL de produção. *Se alguma migration falhar, o deploy é abortado automaticamente.*
3. **Seed idempotente:** garante configurações base da marca.
4. **Deploy FTP incremental:** envia automaticamente apenas os arquivos modificados no commit para `painel.sinteticasolutions.com.br`.
5. **Validação pós-deploy:** testa `GET /login.php` e `GET /` exigindo `HTTP 200`.

Acompanhe o status em tempo real na aba **Actions** do repositório:
`https://github.com/AndersonCarvalhoBH/crm-sintetica/actions`

*(Ou via terminal, se tiver `gh` instalado: `gh run watch`)*

---

## 4. Regras Importantes do Projeto

- **Nunca commite segredos:** `.env`, `.env.deploy`, `backups/`, `uploads/`, `logs/` e `vendor/` estão no `.gitignore`.
- **Identidade Visual SINTETICA:**
  - Tema global escuro controlado por `body.sintetica-dark` em `css/custom.css` (`#000000`, `#0a0a0c`, `#111114`, `#17171c`, acentos `#a855f7` / `#7c3aed` e fonte `Archivo`).
  - Ao alterar `css/custom.css`, incremente o query param `?v=...` em `partials/admin_layout_start.php` e `partials/admin_sidebar.php` para evitar cache no navegador.
- **Módulos Opcionais (`isModuleEnabled`):**
  - Módulos como `hospedagem`, `planos`, `agencia_360_auditor` e `agencia_360_social` são controlados dinamicamente por `isModuleEnabled('chave')` em `config/permissions.php` (lendo `app_settings.sidebar_hidden_items`). Sempre respeite essa verificação ao adicionar novos blocos nessas áreas.
- **APIs JSON que incluem `config/permissions.php`:**
  - Como `config/permissions.php` define `Content-Type: text/html` se ainda não houver header enviado, qualquer endpoint `api_*.php` deve reafirmar `header('Content-Type: application/json; charset=utf-8');` **após** os `require_once`.
