# StandardBox (BOX)

Sistema comercial multi-tenant de gestão de **estoque, caixa/PDV, vendas, clientes (CRM), painel de plataforma SaaS e atendente virtual integrado ao WhatsApp**.

## Arquitetura

- **Frontend modular (PWA):** `index.html` + `assets/css/box.css`, `assets/js/box-api.js`, `assets/js/box-app.js`; painel interno da plataforma em `painel.html` + `assets/css/painel.css`, `assets/js/painel.js`.
- **Backend PHP 8.3 (PDO):** APIs REST em `api/` com isolamento por `empresa_id`, proteção CSRF (`X-CSRF-Token`) + validação de `Origin`, rate limit persistido em banco (`rate_limits`), invalidação imediata de sessões (`sessao_versao`) e verificação de empresa ativa a cada requisição.
- **Banco de Dados:** PostgreSQL (Supabase em produção) e SQLite (desenvolvimento e testes automatizados), com migrações idempotentes em `database/init.php`.
- **WhatsApp Multi-Tenant:** serviço interno em `includes/assistente_service.php` (busca fonética/tolerante a erros, sem limite de 100 produtos), canais por empresa (`whatsapp_canais`), memória de conversa e controle bot/humano (`whatsapp_conversas`) e reservas temporárias de estoque (`reservas_estoque`).

## Variáveis de Ambiente Principais

| Variável | Descrição |
| :--- | :--- |
| `BOX_DB_DRIVER` | `pgsql` (produção) ou `sqlite` (local) |
| `BOX_DB_HOST`, `BOX_DB_PORT`, `BOX_DB_NAME`, `BOX_DB_USER`, `BOX_DB_PASS` | Conexão PostgreSQL (Supabase) |
| `SUPABASE_URL`, `SUPABASE_STORAGE_BUCKET`, `SUPABASE_SERVICE_ROLE_KEY` | Armazenamento persistente de imagens de produtos |
| `BOX_PUBLIC_URL` | URL pública do serviço (ex.: `https://standard-box-test.onrender.com`) |
| `BOX_SEED_EMPRESA`, `BOX_SEED_LOGIN`, `BOX_SEED_NOME`, `BOX_SEED_PASSWORD` | Seed opcional da empresa inicial e gestor |
| `BOX_PLATFORM_LOGIN`, `BOX_PLATFORM_PASSWORD`, `BOX_PLATFORM_NAME` | Operador 1 do painel da plataforma (senha 10+ chars, maiúscula, minúscula e número) |
| `BOX_PLATFORM_LOGIN_2`, `BOX_PLATFORM_PASSWORD_2`, `BOX_PLATFORM_NAME_2` | Operador 2 do painel da plataforma (opcional; também suporta `BOX_PLATFORM_OPERATORS` JSON) |
| `BOX_ASSISTENTE_API_KEY`, `BOX_ASSISTENTE_EMPRESA_ID` | Chave da API de consulta externa do assistente |
| `WHATSAPP_VERIFY_TOKEN`, `WHATSAPP_APP_SECRET`, `WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID` | Fallback global para testes do webhook WhatsApp (em produção, configure por empresa no BOX) |

## Testes Automatizados e Verificação Local

```bash
# Lint PHP e JS
find api config database includes tests -name '*.php' -print0 | xargs -0 -n1 php -l
node --check assets/js/box-api.js assets/js/box-app.js assets/js/painel.js sw.js

# Suíte de testes de integração (segurança, PDV, caixa, estorno, SaaS, WhatsApp)
php tests/run_tests.php
```
