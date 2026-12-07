# DEPLOY — aplicar a proposta de deploy unificado (servidor via SSH)

Guia para colocar o **sis-stock-mini** num servidor remoto acedido por **SSH**, aplicando os 7 pontos da proposta de deploy unificado SIS-H / SISLAB. O que está aqui foi escrito a partir dos ficheiros reais do projecto (`deploy/agent.sh`, `deploy/docker-compose.deploy.yml`, `deploy/instalacoes.yml`, `.github/workflows/ci-publish.yml`, `application/controllers/{Migration,Health}.php`).

> **Estado de validação:** o fluxo `agent.sh sync` + `/health` + backup foi validado em Docker local (Vex, APROVADO). **O fluxo por SSH num servidor real ainda não foi executado**; tudo o que dependa do servidor está marcado como *a confirmar* e a checklist final (secção 13) serve para o validar.

---

## 1. Visão geral

```mermaid
flowchart LR
    DEV["Portátil: git tag vX.Y.Z"] --> CI["GitHub Actions: lint, PHPUnit, build"]
    CI --> GHCR["GHCR: ghcr.io/clesiojuma/sis-stock-mini:vX.Y.Z"]
    CI --> REL["Release: .tar.gz + .sha256 (offline)"]
    DEV -- "ssh deploy@servidor" --> SRV["Servidor: deploy/agent.sh sync"]
    GHCR -- "docker pull" --> SRV
    REL -- "scp (sem internet)" --> SRV
    SRV --> BK["1 backup mysqldump.gz"]
    BK --> MIG["2 /migration/sync"]
    MIG --> HC["3 /health"]
    HC -- "200 ok" --> OK["historico.log: OK"]
    HC -- "500 / timeout" --> RB["4 rollback imagem + deploy/falhou"]
```

Princípio: **o servidor nunca compila nada**. A imagem é construída no CI; o servidor só faz *pull* (ou `docker load` offline), sobe o container, migra a BD e verifica a saúde. O SSH é apenas o canal de comando — o agente corre **no servidor**.

---

## 2. Os 7 pontos da proposta → como ficam aplicados

| # | Ponto da proposta | Implementação | Como verificar no servidor |
|---|---|---|---|
| 1 | Docker | `Dockerfile` (`php:7.0-apache`), imagem publicada no GHCR pelo CI | `docker image ls ghcr.io/clesiojuma/sis-stock-mini` |
| 2 | Versão escolhida por deploy + histórico | `deploy/instalacoes.yml` (`versao` ou `digest`) e `deploy/historico.log` | `./deploy/agent.sh status` |
| 3 | Revisar e escolher um modelo (Pull ou Push) | **Pull**: o agente no servidor puxa a imagem; o Push (runner GitHub) fica de fora | `docker pull` visível no output do `sync` |
| 4 | Backup antes de migrar | `mysqldump \| gzip` em `deploy/backups/`, retenção dos últimos 5 por unidade | `ls -lt deploy/backups/` |
| 5 | Catch-up e limiar de manutenção | `/migration/sync` devolve **409** acima de `MIGRATION_BATCH_LIMIT` (3); `/migration/safe_catchup/N` liga `MAINTENANCE_MODE` (503) e aplica em lotes | `curl -i .../migration/status` |
| 6 | Verificação de saúde | `/health` valida PHP, manutenção, MySQL e versão do schema | `curl -fsS http://127.0.0.1:8095/health` |
| 7 | Rollback automático | `/health` com 500/timeout → repõe a imagem anterior e regista a falhada em `deploy/falhou` | `cat deploy/falhou` e `tail deploy/historico.log` |

---

## 3. Pré-requisitos

**Na tua máquina (origem):** `git`, `ssh`, `scp`/`rsync`, acesso ao repositório `clesiojuma/sis-stock-mini` e o CI a verde.

**No servidor:**
- Linux com **Docker Engine** e **Compose v2** (`docker compose version` tem de funcionar; o `agent.sh` usa `docker compose`, não `docker-compose`).
- `curl`, `gzip`, `awk`, `bash` ≥ 4.
- Utilizador de deploy no grupo `docker` (equivale a root — ver secção 11).
- Saída para `ghcr.io` (modo Pull) **ou** acesso `scp` (modo Offline).
- Espaço em disco para imagens + `deploy/backups/` + volume `db_data`.

> *A confirmar para os servidores reais do SIS-H:* o SIS-H corre em Ubuntu 18.04. Antes de adoptar, confirmar que Docker Engine + plugin Compose v2 estão disponíveis nessa versão; se só existir o binário antigo `docker-compose`, é preciso adaptar `compose_cmd()` em `deploy/agent.sh`.

---

## 4. Acesso SSH

### 4.1 Chave dedicada ao deploy (na tua máquina)

```bash
ssh-keygen -t ed25519 -C "deploy-sis-stock-mini" -f ~/.ssh/id_ed25519_sisstock
ssh-copy-id -i ~/.ssh/id_ed25519_sisstock.pub deploy@SERVIDOR
```

### 4.2 `~/.ssh/config`

```sshconfig
Host sisstock
    HostName SERVIDOR_OU_IP
    User deploy
    Port 22
    IdentityFile ~/.ssh/id_ed25519_sisstock
    IdentitiesOnly yes
    ServerAliveInterval 30
    ServerAliveCountMax 6
```

Teste: `ssh sisstock 'whoami && docker version --format "{{.Server.Version}}" && docker compose version'`

### 4.3 Utilizador e endurecimento (no servidor, como root/sudo)

```bash
sudo adduser --disabled-password --gecos "" deploy
sudo usermod -aG docker deploy
# /etc/ssh/sshd_config (rever antes de aplicar; manter uma sessão aberta ao testar):
#   PasswordAuthentication no
#   PermitRootLogin no
sudo systemctl reload ssh
```

### 4.4 Regra para comandos longos por SSH

Se a ligação cair a meio de um `sync`, o processo recebe `SIGHUP` e pode deixar o deploy a meio (sem rollback). Para deploys, **usa `tmux` ou `nohup`**:

```bash
ssh sisstock
tmux new -s deploy          # reatacha com: tmux attach -t deploy
cd /opt/sis-stock-mini && ./deploy/agent.sh sync --unit servidor-ssh
```

ou, sem sessão interactiva:

```bash
ssh sisstock 'cd /opt/sis-stock-mini && setsid nohup flock -n /tmp/sis-stock-mini.lock \
  ./deploy/agent.sh sync --unit servidor-ssh > /tmp/sis-stock-mini-deploy.log 2>&1 &'
ssh sisstock 'tail -f /tmp/sis-stock-mini-deploy.log'
```

`flock -n` evita dois `sync` em simultâneo (o `agent.sh` não tem lock próprio).

---

## 5. Preparar o servidor (uma vez)

### 5.1 Directório e ficheiros

O `agent.sh` espera `deploy/` dentro de uma raiz com `.env` ao lado. Layout:

```
/opt/sis-stock-mini/
├── .env                          # segredos, NÃO versionado
└── deploy/
    ├── agent.sh
    ├── docker-compose.deploy.yml
    ├── instalacoes.yml
    ├── backups/                  # criado pelo agente
    ├── historico.log             # criado pelo agente
    └── falhou                    # criado só em caso de falha
```

```bash
ssh sisstock 'sudo mkdir -p /opt/sis-stock-mini/deploy && sudo chown -R deploy:deploy /opt/sis-stock-mini'
```

Para levar os ficheiros de deploy há duas opções; **recomendada para o teste: A**.

**A) `rsync` a partir do teu repositório (o servidor não precisa de credenciais GitHub):**

```bash
cd /home/clesio/test/sis-stock-mini
rsync -av --exclude 'backups/*' --exclude 'historico.log' --exclude 'falhou' \
  deploy/ sisstock:/opt/sis-stock-mini/deploy/
ssh sisstock 'chmod +x /opt/sis-stock-mini/deploy/agent.sh'
```

**B) `git clone` no servidor** (a mudança de versão passa a ser um *commit* + `git pull --ff-only`): exige uma *deploy key* só de leitura no GitHub (Settings → Deploy keys) e `git clone git@github.com:clesiojuma/sis-stock-mini.git /opt/sis-stock-mini`. O `.gitignore` já exclui `.env`, `backups`, `historico.log` e `falhou`.

### 5.2 `.env` de produção

```bash
ssh sisstock 'umask 077; cat > /opt/sis-stock-mini/.env' <<'EOF'
CI_ENV=production
APP_PORT=8095
DB_DATABASE=sis_stock_mini
DB_USERNAME=sis_stock
DB_PASSWORD=<GERAR_SENHA_FORTE>
MYSQL_ROOT_PASSWORD=<GERAR_OUTRA_SENHA_FORTE>
MIGRATION_BATCH_LIMIT=3
SIMULATE_HEALTH_FAIL=0
EOF
```

Regras:
- **Não copies o `.env.example`**: tem `CI_ENV=development` e senhas de exemplo (`sis_stock_pass`, `sis_root_pass`).
- Gerar senhas: `openssl rand -base64 24`. Se tiverem caracteres especiais, usar aspas, porque o `agent.sh` carrega o ficheiro com `source`.
- `AUTO_MIGRATE` **não** vai no `.env`: o agente força `AUTO_MIGRATE=false` e migra ele próprio via `/migration/sync`, depois do backup.
- As senhas da BD só são lidas na **primeira criação** do volume `db_data`. Alterar o `.env` depois não muda a senha dentro do MySQL.
- `chmod 600 /opt/sis-stock-mini/.env`.

### 5.3 Login no GHCR (só se o pacote for privado)

Imagem de um repositório privado fica privada. Duas saídas: tornar o pacote público (GitHub → Packages → *Package settings*), ou autenticar o servidor com um token de **apenas leitura** (`read:packages`):

```bash
ssh -t sisstock 'read -rs -p "Token GHCR: " T; echo; echo "$T" | docker login ghcr.io -u clesiojuma --password-stdin; unset T'
```

Não colar o token em comandos nem em histórico do shell.

---

## 6. Publicar uma versão (no CI)

```bash
cd /home/clesio/test/sis-stock-mini
git push -u origin main          # se ainda não foi
git tag v1.0.0
git push origin v1.0.0
```

O workflow `ci-publish.yml` corre lint PHP 7.0, `bash -n`, `docker compose config`, PHPUnit, depois constrói e publica `ghcr.io/clesiojuma/sis-stock-mini:v1.0.0` e anexa à Release `sis-stock-mini-v1.0.0.tar.gz` + `.sha256`. Só avança para o servidor se o CI estiver verde.

**Obter o digest imutável (recomendado em produção):** está nas notas da Release, ou:

```bash
docker buildx imagetools inspect ghcr.io/clesiojuma/sis-stock-mini:v1.0.0 | sed -n 's/^Digest: *//p'
```

---

## 7. Primeiro deploy

### 7.1 Manifesto da unidade (`deploy/instalacoes.yml`)

```yaml
unidades:
  servidor-ssh:
    imagem: ghcr.io/clesiojuma/sis-stock-mini   # tem de ser o nome completo do GHCR, não "sis-stock-mini"
    versao: v1.0.0
    digest: ""                                  # ou "sha256:..." para fixar; quando preenchido, prevalece sobre versao
    porta: 8095
```

Quando `digest` está preenchido o agente usa `imagem@digest`; senão `imagem:versao`. Envia o ficheiro actualizado (rsync da opção A).

### 7.2 Executar

```bash
ssh -t sisstock 'cd /opt/sis-stock-mini && ./deploy/agent.sh sync --unit servidor-ssh'
```

O que o agente faz, por ordem:
1. Lê a unidade no manifesto e verifica se a versão está em `deploy/falhou` (se sim, **bloqueia**).
2. Sobe o MySQL e espera `mysqladmin ping`.
3. **Backup** `mysqldump | gzip` (na primeira vez a BD está vazia → aviso e `backup=none`, é esperado).
4. `docker pull` se a imagem não existir localmente.
5. Sobe o `app` com `AUTO_MIGRATE=false`.
6. Chama `/migration/sync`: `200` segue; `409` para (sem rollback cego); outro código → rollback.
7. Espera `/health` 200 com `"status":"ok"`; falha → **rollback**.
8. Regista uma linha em `deploy/historico.log`.

### 7.3 Verificar

```bash
ssh sisstock 'cd /opt/sis-stock-mini && ./deploy/agent.sh status --unit servidor-ssh'
ssh sisstock 'curl -fsS http://127.0.0.1:8095/health'
# esperado: {"status":"ok","app":"sis-stock-mini","version":"v1.0.0","db_version":1,"disk_version":1}
```

Para ver a aplicação no teu navegador sem abrir portas, usa um túnel SSH:

```bash
ssh -N -L 8095:127.0.0.1:8095 sisstock     # depois abrir http://127.0.0.1:8095/
```

---

## 8. Actualizar para uma nova versão

1. Nova versão no código (migrações novas em `application/migrations/`, sem editar as antigas: **forward-only**).
2. `git tag v1.1.0 && git push origin v1.1.0` e esperar CI + publicação.
3. Alterar `versao: v1.1.0` (ou `digest`) em `deploy/instalacoes.yml`, fazer *commit* e enviar ao servidor (`rsync` ou `git pull --ff-only`).
4. `ssh -t sisstock 'cd /opt/sis-stock-mini && ./deploy/agent.sh sync --unit servidor-ssh'`.
5. Confirmar `/health` (`db_version` = `disk_version`) e a última linha de `historico.log` com `status=OK`.

> Usa sempre tags imutáveis `vX.Y.Z` ou `digest`. O agente **não volta a fazer pull** se a tag já existir localmente, por isso tags móveis como `main` não actualizam.

---

## 9. Migrações acima do limiar (HTTP 409) e manutenção (503)

Se houver mais migrações pendentes que `MIGRATION_BATCH_LIMIT` (3), o `sync` termina com `BLOCKED_THRESHOLD_409` e **não reverte**. A aplicação continua a responder com o schema antigo. Aplicar em lotes supervisionados (a partir do próprio servidor, via SSH):

```bash
ssh sisstock
curl -s  http://127.0.0.1:8095/migration/status                 # ver pendentes
curl -si http://127.0.0.1:8095/migration/safe_catchup/2         # lote 1: parcial -> app e /health respondem 503
curl -si http://127.0.0.1:8095/migration/safe_catchup/2         # lote 2: concluído -> MAINTENANCE_MODE removido
curl -s  http://127.0.0.1:8095/health                           # 200 ok
```

- Se ficar uma flag residual: `curl -s http://127.0.0.1:8095/migration/clear_maintenance`.
- Faz o `safe_catchup` **depois** de um backup recente (o `sync` com 409 já o gerou; confirma com `ls -lt deploy/backups/`).
- Em janela de manutenção combinada: durante os lotes o utilizador vê 503.

---

## 10. Rollback

### 10.1 Automático (imagem)

Se `/health` devolver 500 ou expirar, o agente: regista a referência falhada em `deploy/falhou`, sobe a imagem anterior, espera `/health` e escreve `ROLLBACK_TO_<imagem>` em `historico.log`. Sem imagem anterior → `FAILED_NO_PREVIOUS`.

Uma versão em `deploy/falhou` fica **bloqueada** em `sync` seguintes (`BLOCKED_FAILED_LOCK`). A saída normal é **publicar nova versão corrigida** (`v1.1.1`); para desbloquear a mesma referência (só depois de corrigir a causa): remover a linha correspondente de `deploy/falhou`.

### 10.2 Atenção: o rollback automático NÃO restaura a base de dados

Só a imagem volta atrás. Se a migração já tinha sido aplicada, a imagem antiga corre sobre o schema novo. Duas regras:
- Escrever migrações **compatíveis com a versão anterior** (acrescentar colunas/tabelas, nunca remover ou renomear na mesma versão).
- Se a BD ficou inconsistente, restaurar manualmente o backup:

```bash
ssh -t sisstock
cd /opt/sis-stock-mini && set -a && . ./.env && set +a
C="docker compose -p sis-stock-mini-deploy -f deploy/docker-compose.deploy.yml"
ls -lt deploy/backups/ | head                     # escolher o ficheiro
$C stop app
gunzip -c deploy/backups/backup_servidor-ssh_AAAAMMDD_HHMMSS.sql.gz | \
  $C exec -T -e MYSQL_PWD="$DB_PASSWORD" db mysql -u"$DB_USERNAME" "$DB_DATABASE"
# repor a versão anterior em instalacoes.yml e voltar a correr: ./deploy/agent.sh sync --unit servidor-ssh
```

Se o dump foi feito com a BD já migrada para um schema incompatível, recriar antes a base (`DROP/CREATE DATABASE`) — fazer isto só com decisão consciente, pois apaga dados posteriores ao backup.

---

## 11. Modo offline (servidor sem internet)

Na tua máquina, descarregar da Release (ou gerar com `docker save`) e **verificar o checksum antes de enviar**:

```bash
gh release download v1.1.0 -R clesiojuma/sis-stock-mini -p 'sis-stock-mini-v1.1.0.tar.gz*'
sha256sum -c sis-stock-mini-v1.1.0.tar.gz.sha256
scp sis-stock-mini-v1.1.0.tar.gz sisstock:/opt/sis-stock-mini/
ssh -t sisstock 'cd /opt/sis-stock-mini && ./deploy/agent.sh offline sis-stock-mini-v1.1.0.tar.gz --unit servidor-ssh'
```

O agente faz `docker load`, usa a referência carregada como alvo e executa o mesmo ciclo backup → migração → health → rollback. Apagar o `.tar.gz` do servidor depois (o `.gitignore` já o ignora no repositório).

---

## 12. Segurança do servidor (importante antes de expor)

1. **O `docker-compose.deploy.yml` publica `"${APP_PORT}:80"` em todas as interfaces** (`0.0.0.0`). E as portas publicadas pelo Docker **contornam o UFW**. Alteração recomendada (para o *bolt*, pedido separado): `"127.0.0.1:${APP_PORT:-8095}:80"`; o agente já testa em `127.0.0.1`, portanto continua a funcionar. A BD **não** publica porta no compose de deploy — manter assim.
2. **`/migration/*` não tem autenticação** (`status`, `sync`, `safe_catchup`, `clear_maintenance`). Não podem ficar acessíveis à internet. Com *reverse proxy* à frente, expor só a aplicação e o health:

```nginx
location /migration/ { allow 127.0.0.1; deny all; }
location /health     { proxy_pass http://127.0.0.1:8095; }   # restringir se não for público
location /           { proxy_pass http://127.0.0.1:8095; }
```

3. **Grupo `docker` = root efectivo.** O utilizador `deploy` só deve aceder por chave, sem password; guardar a chave privada protegida (passphrase / agente SSH).
4. Segredos só em `/opt/sis-stock-mini/.env` (modo 600). Nunca no repositório, nem em `instalacoes.yml`.
5. Backups em `deploy/backups/` contêm dados reais: manter permissões restritas (`chmod 700 deploy/backups`) e copiar uma cópia para fora do servidor.
6. Token GHCR no servidor: só `read:packages`, rotação periódica.
7. Dados clínicos reais (SIS-H): usar HTTPS (TLS no proxy) e seguir a política de privacidade da unidade; este sandbox usa apenas dados sintéticos.

---

## 13. Checklist de validação (executar em ordem num servidor de teste)

- [ ] `ssh sisstock 'docker compose version'` funciona sem `sudo`.
- [ ] `.env` de produção criado (modo 600) e sem senhas de exemplo.
- [ ] CI verde e imagem `v1.0.0` visível em GHCR (login feito se for privada).
- [ ] `instalacoes.yml` com `imagem: ghcr.io/clesiojuma/sis-stock-mini`.
- [ ] `sync` inicial → `/health` 200, `db_version: 1`, `historico.log` com `status=OK`.
- [ ] Segundo `sync` (mesma versão) → termina bem; **backup novo criado** (ver limitação 1 abaixo).
- [ ] Upgrade `v1.1.0` → backup `.sql.gz` novo antes da migração, `db_version: 2`.
- [ ] Limiar: 4 migrações pendentes → `BLOCKED_THRESHOLD_409`, depois `safe_catchup/2` ×2 → `/health` 200.
- [ ] Falha forçada (`v1.3.0-falha`, `/health` 500) → rollback para a anterior, linha `ROLLBACK_TO_…`, entrada em `deploy/falhou`.
- [ ] Restauro manual de um backup numa BD de teste.
- [ ] Offline: `scp` + `sha256sum -c` + `agent.sh offline`.
- [ ] Porta `8095` inacessível a partir de fora; `/migration/` bloqueado no proxy.

---

## 14. Limitações conhecidas do agente actual (e próximos passos)

| # | Limitação | Impacto | Sugestão |
|---|---|---|---|
| 1 | `sync` faz **backup em todas as execuções**, mesmo com a versão já aplicada | Num *timer* a cada 5 min, a retenção de 5 apaga em ~25 min todos os backups úteis | **Não activar `systemd timer` ainda.** Primeiro fazer o `sync` sair sem acções (sem backup) quando a referência alvo já está em execução e saudável |
| 2 | Sem lock próprio | Dois `sync` simultâneos colidem | Usar `flock -n` (secção 4.4) ou adicionar lock ao script |
| 3 | Não volta a fazer pull se a tag existe localmente | Tags móveis não actualizam | Só `vX.Y.Z` imutáveis ou `digest` |
| 4 | Rollback não restaura BD | Schema novo com imagem antiga | Migrações compatíveis (expandir → contrair) + restauro manual (10.2) |
| 5 | Um projecto Compose fixo (`sis-stock-mini-deploy`) por directório | Duas unidades no mesmo servidor colidem | Uma unidade por servidor/directório, ou definir `COMPOSE_PROJECT_NAME` distinto |
| 6 | Sem notificação de falha | Falha só visível no log | Ler `historico.log` / `status`; avaliar alerta (e-mail/mensagem) mais tarde |
| 7 | `/migration/*` sem autenticação; porta em `0.0.0.0` | Exposição indevida | Secção 12 |

**Do sandbox para SIS-H/SISLAB:** o `agent.sh`, o formato do manifesto, o contrato `/health` + `/migration/*` e o fluxo backup → migrar → health → rollback são a parte transferível. O SIS-H real teria de acrescentar: imagem Docker do SIS-H (hoje não existe, o deploy é por `git clone` + `rsync` + `composer`), ligação à BD existente em vez de MySQL em container, e decisão sobre manter ou desactivar o *runner* actual durante a transição. *Estes pontos dependem de decisão do utilizador/equipa e não foram analisados em código além do que consta na comparação SIS-H vs SISLAB anterior.*

---

## 15. Comandos de referência (a partir da tua máquina)

```bash
ssh sisstock 'cd /opt/sis-stock-mini && ./deploy/agent.sh status --unit servidor-ssh'
ssh sisstock 'curl -fsS http://127.0.0.1:8095/health'
ssh sisstock 'tail -n 20 /opt/sis-stock-mini/deploy/historico.log'
ssh sisstock 'cat /opt/sis-stock-mini/deploy/falhou 2>/dev/null || echo "(nenhum)"'
ssh sisstock 'ls -lt /opt/sis-stock-mini/deploy/backups | head'
ssh sisstock 'cd /opt/sis-stock-mini && docker compose -p sis-stock-mini-deploy -f deploy/docker-compose.deploy.yml logs --tail=100 app'
# parar tudo (apaga volumes = apaga a BD!)
# docker compose -p sis-stock-mini-deploy -f deploy/docker-compose.deploy.yml down -v
```
