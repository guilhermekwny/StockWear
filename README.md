# StockWear SaaS

Sistema web SaaS para lojas de roupas e brechós com controle de estoque por caixas, cadastro de itens por cliente, rastreabilidade, retirada e aviso via WhatsApp.

## Stack
- **Frontend:** Angular 17 (SPA responsiva)
- **Backend:** PHP 8.1+ + API REST
- **Banco de dados:** MySQL 8
- **Mensageria WhatsApp:** `whatsapp-web.js` (worker opcional)

## Arquitetura SaaS (multi-tenant)
- Cada loja é um `tenant`.
- Todas as entidades relevantes possuem `tenant_id`.
- A autenticação gera token com `tenant_id` e `role`.
- Todas as consultas da API são filtradas por `tenant_id` para isolamento de dados.

## Módulos implementados
- Login com token.
- Dashboard com métricas de operação.
- CRUD de usuários (listar, criar, atualizar, excluir).
- Configurações por loja (`/api/settings`):
  - mensagem padrão do WhatsApp
  - janela/horário de retirada
  - dados principais da loja
- Cadastro/listagem de caixas com contagem de itens.
- Cadastro/listagem de itens com busca/filtros por nome, telefone, código, caixa, status e data.
- Código sequencial por loja (`tenant_id`) sem repetição.
- Informar cliente por WhatsApp com bloqueio lógico e fila de notificações.
- Retirada com rastreabilidade (`picked_up_at` e usuário).
- Trilha de auditoria em mutações (`audit_logs`).
- Relatórios em JSON, Excel (`format=excel`) e PDF (`format=pdf`).
- QR/etiqueta:
  - token único por item
  - endpoint de etiqueta com QR
  - busca de item por QR token
  - leitura por câmera no frontend (BarcodeDetector)

## Banco de dados
Arquivo: `backend/database.sql`

Principais tabelas:
- `tenants`
- `users`
- `boxes`
- `items`
- `notifications`
- `audit_logs`

## Endpoints principais
Base: `/api`

- `POST /login`
- `GET /dashboard`
- `GET /settings`
- `PUT/PATCH /settings`
- `GET /users`
- `POST /users`
- `PATCH /users/{id}`
- `DELETE /users/{id}`
- `GET /boxes`
- `POST /boxes`
- `GET /items`
- `POST /items`
- `GET /items/{qr_token}/by-qr`
- `GET /items/{id}/label`
- `POST /items/{id}/inform`
- `POST /items/{id}/pickup`
- `GET /audit-logs`
- `GET /notifications/pending?tenant_id={id}`
- `POST /notifications/{id}/done`
- `GET /reports/items-by-box`
- `GET /reports/items?format=json|excel|pdf`

## Subir com Docker (recomendado)
Pré-requisito: Docker + Docker Compose.

```bash
docker compose up -d --build
```

Serviços:
- API: `http://localhost:8000`
- MySQL: `localhost:3306` (database `stockwear`, user `root`, pass `root`)

O schema é aplicado automaticamente ao iniciar o container MySQL pela primeira vez.

## Worker de WhatsApp (opcional)
Pasta: `whatsapp-bot`

O worker utiliza `whatsapp-web.js` para envio automatizado. Configure `TENANT_ID` para consumir a fila da loja correta.

## CI no GitHub
Workflow em `.github/workflows/ci.yml`:
- lint de sintaxe PHP
- teste automatizado de autenticação (`backend/tests/run.php`)
- validação do schema SQL em MySQL 8

## Publicar no GitHub
Depois de criar seu repositório remoto:

```bash
git remote add origin <url-do-repositorio>
git push -u origin work
```

> Troque `work` pelo nome da branch que você estiver usando.
