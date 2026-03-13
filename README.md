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

## Funcionalidades implementadas na API
- Login com token.
- Dashboard com métricas de operação.
- CRUD inicial de usuários (admin).
- Cadastro/listagem de caixas com contagem de itens.
- Cadastro/listagem de itens com busca e filtros.
- Código sequencial por loja (`tenant_id`) sem repetição.
- Ação de informar cliente via WhatsApp, com bloqueio lógico por `informed_at`.
- Registro de retirada com data/hora e usuário responsável.
- Relatório de itens por caixa.

## Banco de dados
Arquivo: `backend/database.sql`

Principais tabelas:
- `tenants`
- `users`
- `boxes`
- `items`
- `audit_logs`

## Endpoints principais
Base: `/api`

- `POST /login`
- `GET /dashboard`
- `GET /users`
- `POST /users`
- `GET /boxes`
- `POST /boxes`
- `GET /items`
- `POST /items`
- `POST /items/{id}/inform`
- `POST /items/{id}/pickup`
- `GET /reports/items-by-box`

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

O worker utiliza `whatsapp-web.js` para envio automatizado. Pode ser conectado a endpoints de fila pendente (`notifications/pending`) e confirmação (`notifications/{id}/done`) conforme evolução da API.

## CI no GitHub
Foi adicionado workflow em `.github/workflows/ci.yml` com:
- lint de sintaxe PHP
- validação do schema SQL aplicando em MySQL 8

## Publicar no GitHub
Depois de criar seu repositório remoto:

```bash
git remote add origin <url-do-repositorio>
git push -u origin work
```

> Troque `work` pelo nome da branch que você estiver usando.

## Próximos passos sugeridos
1. Completar módulo de configurações (mensagem padrão e janela de retirada por loja).
2. Completar relatórios com exportação PDF/Excel.
3. Implementar trilha completa de auditoria em todas as mutações.
4. Integrar QR Code/etiquetas e leitura por câmera.
5. Adicionar testes automatizados da API e CI de frontend.
