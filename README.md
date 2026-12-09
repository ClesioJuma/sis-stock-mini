# SIS Stock Mini

Mini-aplicação de controlo de lotes de medicamentos construída com a mesma stack do **SIS-H** (**PHP 7.0 + CodeIgniter 3 + MySQL 8 + Bootstrap 3/jQuery locais**), desenhada para testar de ponta a ponta os **7 pilares da proposta de deploy unificado (SIS-H / SISLAB)**.

<!-- DEPLOY_STATUS_START -->
## Estado dos Deploys em Produção

| Unidade | Versão em Uso | Estado | Data / Hora | Autor | Modo | Backup Pré-Migração |
|---|---|---|---|---|---|---|
| `unidade-teste` | `sis-stock-mini:v1.0.2` | `OK` | `2026-12-09 10:10:02 CAT` | `clesio` | `sync` | `backup_unidade-teste_20261209_100956.sql.gz` |

Histórico completo em [docs/DEPLOY_STATUS.md](docs/DEPLOY_STATUS.md).
<!-- DEPLOY_STATUS_END -->

## Os 7 pilares implementados

1. **Docker (zero build no servidor):** `Dockerfile` (`php:7.0-apache` com `archive.debian.org`), imagem construída no CI ou localmente com `APP_VERSION`.
2. **Versão escolhida por deploy + histórico:** `deploy/instalacoes.yml` (versão/digest explícito por unidade) e `deploy/historico.log`.
3. **Modelo Pull GitOps + Offline:** `deploy/agent.sh` com subcomandos `sync`, `offline <arquivo.tar.gz>` e `status`.
4. **Backup pré-migração automático:** `mysqldump | gzip` guardado em `deploy/backups/` antes de correr migrações (com retenção dos últimos 5 dumps).
5. **Catch-up e manutenção com limiar:** `MIGRATION_BATCH_LIMIT` (omissão `3`) em `/migration/sync` devolve **HTTP 409** acima do limiar sem disparar reversão cega; `/migration/safe_catchup` activa `MAINTENANCE_MODE` (**HTTP 503** nas rotas da aplicação) e aplica em lotes retomáveis.
6. **Verificação de saúde real:** `GET /health` valida PHP, `MAINTENANCE_MODE` (`503`), simulação de falha (`FORCE_UNHEALTHY` / `SIMULATE_HEALTH_FAIL=1` -> `500`), ligação ao MySQL (`SELECT 1`) e versões de schema (`200`).
7. **Reversão automática:** se `/health` falhar (`500` ou timeout), `deploy/agent.sh` repõe automaticamente a imagem anterior, bloqueia a versão defeituosa em `deploy/falhou` e preserva o backup para restauro manual da BD quando necessário.

## Estrutura do projecto

- `application/controllers/{Stock,Health,Migration}.php`
- `application/models/M_stock_item.php`
- `application/libraries/Migration_guard.php`
- `application/hooks/Maintenance_hook.php`
- `application/migrations/001_create_stock_items.php` (tabela `stock_items` + dados sintéticos)
- `application/migrations/samples/002..005` (migrações prontas para testes de upgrade e limiar)
- `assets/vendor/` (Bootstrap 3 e jQuery locais para funcionar offline)
- `Dockerfile`, `docker/entrypoint.sh`, `docker/vhost.conf`, `docker-compose.yml`
- `deploy/{instalacoes.yml,docker-compose.deploy.yml,agent.sh}`
- `.github/workflows/ci-publish.yml`
- `tests/StockAppTest.php`, `phpunit.xml`

---

## Guia passo a passo de validação

### 1. Subir para uma conta GitHub e activar CI/GHCR

```bash
cd /home/clesio/test/sis-stock-mini
cp .env.example .env
git add .
git commit -m "feat: initial sis-stock-mini unified deploy sandbox"
git remote add origin https://github.com/<SEU_UTILIZADOR>/sis-stock-mini.git
git push -u origin main
```

Para publicar a imagem `v1.0.0` no GHCR e gerar o `.tar.gz` na Release:

```bash
git tag v1.0.0
git push origin v1.0.0
```

> O workflow `.github/workflows/ci-publish.yml` corre o lint PHP 7.0, `bash -n`, `docker compose config`, PHPUnit, publica a imagem em `ghcr.io/<seu_utilizador>/sis-stock-mini:v1.0.0` e anexa `sis-stock-mini-v1.0.0.tar.gz` na Release.

---

### 2. Ambiente local rápido (Docker Compose dev)

```bash
cd /home/clesio/test/sis-stock-mini
cp -n .env.example .env
docker compose up -d --build
curl -s http://127.0.0.1:8095/health
```

Aceder no navegador: `http://127.0.0.1:8095/` (ou porta definida em `APP_PORT`).

Para parar e limpar os containers locais de dev:

```bash
docker compose down -v
```

---

### 3. Testar o fluxo Pull Unificado (`v1.0.0` -> `v1.1.0`)

1. Construir a imagem base local `v1.0.0`:
   ```bash
   docker build --build-arg APP_VERSION=v1.0.0 -t sis-stock-mini:v1.0.0 .
   ```
2. Executar o primeiro deploy com o agente:
   ```bash
   ./deploy/agent.sh sync
   ./deploy/agent.sh status
   ```
   Confirmar `GET /health` -> `200 OK` e `deploy/historico.log` com estado `OK`.
3. Activar a migração `002` e construir `v1.1.0`:
   ```bash
   cp application/migrations/samples/002_add_expiry_date.php application/migrations/
   docker build --build-arg APP_VERSION=v1.1.0 -t sis-stock-mini:v1.1.0 .
   ```
4. Actualizar `versao: v1.1.0` em `deploy/instalacoes.yml` e correr `./deploy/agent.sh sync`.
   - O agente gera o backup em `deploy/backups/` antes da migração, aplica `002`, valida `/health` e passa a exibir o campo **Validade** na UI.

---

### 4. Testar limiar (`409`), manutenção (`503`) e `safe_catchup`

1. Copiar 4 migrações de uma só vez (`002..005`, acima de `MIGRATION_BATCH_LIMIT=3`):
   ```bash
   cp application/migrations/samples/00*.php application/migrations/
   docker build --build-arg APP_VERSION=v1.2.0 -t sis-stock-mini:v1.2.0 .
   ```
2. Definir `versao: v1.2.0` em `deploy/instalacoes.yml` e correr `./deploy/agent.sh sync`.
   - `/migration/sync` devolve **HTTP 409** (`blocked_threshold`), o agente **não faz reversão cega** e regista `BLOCKED_THRESHOLD_409` em `deploy/historico.log`.
3. Executar o catch-up em lotes supervisionados (2 por chamada):
   ```bash
   curl -i http://127.0.0.1:8095/migration/safe_catchup/2
   # Enquanto parcial: GET / devolve 503 (manutenção) e GET /health devolve 503 {"status":"maintenance"}
   curl -i http://127.0.0.1:8095/migration/safe_catchup/2
   # Ao concluir todas: MAINTENANCE_MODE é removido e GET /health volta a 200 OK
   ```

---

### 5. Testar falha de saúde e reversão automática (`v1.3.0-falha`)

1. Simular uma imagem defeituosa ou activar `FORCE_UNHEALTHY`:
   ```bash
   docker build --build-arg APP_VERSION=v1.3.0-falha -t sis-stock-mini:v1.3.0-falha .
   ```
   Ou testar `SIMULATE_HEALTH_FAIL=1` no container:
   ```bash
   # Exemplo: criar flag FORCE_UNHEALTHY no volume de cache antes do healthcheck,
   # ou alterar Health::index para testar uma imagem quebrada:
   ```
   Quando `/health` devolve `500`, `./deploy/agent.sh sync`:
   - Regista a versão falhada em `deploy/falhou` (bloqueia loop na execução seguinte).
   - Reverte automaticamente o container para a imagem saudável anterior.
   - Grava `ROLLBACK_TO_...` em `deploy/historico.log` e indica o caminho do backup em `deploy/backups/`.

---

### 6. Testar deploy Offline (`.tar.gz`)

```bash
docker save sis-stock-mini:v1.1.0 | gzip -c > sis-stock-mini-v1.1.0.tar.gz
./deploy/agent.sh offline sis-stock-mini-v1.1.0.tar.gz
./deploy/agent.sh status
```
