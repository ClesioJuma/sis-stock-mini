#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
COMPOSE_FILE="${SCRIPT_DIR}/docker-compose.deploy.yml"
MANIFEST_FILE="${SCRIPT_DIR}/instalacoes.yml"
HISTORY_FILE="${SCRIPT_DIR}/historico.log"
FAILED_FILE="${SCRIPT_DIR}/falhou"
BACKUP_DIR="${SCRIPT_DIR}/backups"

if [ -f "${ROOT_DIR}/.env" ]; then
    set -a
    # shellcheck disable=SC1091
    source "${ROOT_DIR}/.env"
    set +a
fi

DB_DATABASE="${DB_DATABASE:-sis_stock_mini}"
DB_USERNAME="${DB_USERNAME:-sis_stock}"
DB_PASSWORD="${DB_PASSWORD:-sis_stock_pass}"
MYSQL_ROOT_PASSWORD="${MYSQL_ROOT_PASSWORD:-sis_root_pass}"
PROJECT_NAME="${COMPOSE_PROJECT_NAME:-sis-stock-mini-deploy}"

usage() {
    cat <<'EOF'
Uso:
  deploy/agent.sh sync [--unit <nome>] [--file <instalacoes.yml>]
  deploy/agent.sh offline <arquivo.tar.gz> [--unit <nome>] [--file <instalacoes.yml>]
  deploy/agent.sh status [--unit <nome>] [--file <instalacoes.yml>]
EOF
}

log_msg() {
    printf '[agent %s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$1" >&2
}

report_github_deployment() {
    local unit="$1"
    local target="$2"
    local status="$3"
    local mode="${4:-sync}"
    local backup="${5:-none}"

    if [[ -z "${GITHUB_DEPLOY_TOKEN:-}" ]]; then
        return 0
    fi

    local repo="${GITHUB_REPO:-}"
    if [[ -z "$repo" ]]; then
        local remote_url
        remote_url="$(git -C "${ROOT_DIR}" remote get-url origin 2>/dev/null || true)"
        if [[ -n "$remote_url" ]]; then
            repo="$(printf '%s' "$remote_url" | sed -E 's#^(https?://[^/]+/|git@[^:]+:)##; s#\.git$##')"
        fi
    fi

    if [[ -z "$repo" ]]; then
        return 0
    fi

    local marker_file="${SCRIPT_DIR}/.last_reported_${unit}"
    local current_val="${target}|${status}"
    local last_val=""
    if [[ -f "$marker_file" ]]; then
        last_val="$(cat "$marker_file" 2>/dev/null || true)"
    fi
    if [[ "$current_val" == "$last_val" ]]; then
        return 0
    fi

    local gh_state="failure"
    case "$status" in
        OK)
            gh_state="success"
            ;;
        BLOCKED_*)
            gh_state="error"
            ;;
        *)
            gh_state="failure"
            ;;
    esac

    local ref
    ref="$(git -C "${ROOT_DIR}" rev-parse HEAD 2>/dev/null || printf 'main')"
    local desc
    desc="$(printf 'unit=%s target=%s status=%s' "$unit" "$target" "$status" | cut -c1-140)"

    local dep_resp
    dep_resp="$(curl -sS --max-time 10 -X POST \
        -H "Authorization: Bearer ${GITHUB_DEPLOY_TOKEN}" \
        -H "Accept: application/vnd.github+json" \
        -H "Content-Type: application/json" \
        -d "{\"ref\":\"${ref}\",\"environment\":\"${unit}\",\"auto_merge\":false,\"required_contexts\":[],\"description\":\"${desc}\"}" \
        "https://api.github.com/repos/${repo}/deployments" 2>/dev/null || true)"

    local dep_id
    dep_id="$(printf '%s' "$dep_resp" | grep -oE '"id":[[:space:]]*[0-9]+' | head -n1 | grep -oE '[0-9]+' || true)"
    if [[ -z "$dep_id" ]]; then
        return 0
    fi

    curl -sS --max-time 10 -X POST \
        -H "Authorization: Bearer ${GITHUB_DEPLOY_TOKEN}" \
        -H "Accept: application/vnd.github+json" \
        -H "Content-Type: application/json" \
        -d "{\"state\":\"${gh_state}\",\"description\":\"${desc}\",\"environment\":\"${unit}\",\"log_url\":\"https://github.com/${repo}\"}" \
        "https://api.github.com/repos/${repo}/deployments/${dep_id}/statuses" >/dev/null 2>&1 || true

    local ts_human
    ts_human="$(date '+%Y-%m-%d %H:%M:%S %Z')"
    local author
    author="$(git -C "${ROOT_DIR}" log -1 --format='%an' -- deploy/instalacoes.yml 2>/dev/null || git -C "${ROOT_DIR}" log -1 --format='%an' 2>/dev/null || printf 'unknown')"
    local backup_name
    backup_name="$(basename "$backup" 2>/dev/null || printf '%s' "$backup")"

    curl -sS --max-time 10 -X POST \
        -H "Authorization: Bearer ${GITHUB_DEPLOY_TOKEN}" \
        -H "Accept: application/vnd.github+json" \
        -H "Content-Type: application/json" \
        -d "{\"event_type\":\"deploy-report\",\"client_payload\":{\"unit\":\"${unit}\",\"target\":\"${target}\",\"status\":\"${status}\",\"timestamp\":\"${ts_human}\",\"author\":\"${author}\",\"mode\":\"${mode}\",\"backup\":\"${backup_name}\"}}" \
        "https://api.github.com/repos/${repo}/dispatches" >/dev/null 2>&1 || true

    printf '%s' "$current_val" > "$marker_file" 2>/dev/null || true
}

append_history() {
    local unit="$1"
    local mode="$2"
    local target="$3"
    local status="$4"
    local backup="${5:-none}"
    printf '%s | unit=%s | mode=%s | target=%s | status=%s | backup=%s\n' \
        "$(date '+%Y-%m-%dT%H:%M:%S%z')" "$unit" "$mode" "$target" "$status" "$backup" >> "${HISTORY_FILE}"
    report_github_deployment "$unit" "$target" "$status" "$mode" "$backup" || true
}

read_unit_field() {
    local file="$1"
    local unit="$2"
    local key="$3"
    awk -v target_unit="$unit" -v target_key="$key" '
        /^[[:space:]]*#/ || /^[[:space:]]*$/ { next }
        /^unidades:/ { in_units = 1; next }
        in_units && /^  [A-Za-z0-9_.-]+:/ {
            u = $1
            sub(/:$/, "", u)
            in_target = (u == target_unit)
            next
        }
        in_target && /^    [A-Za-z0-9_.-]+:/ {
            k = $1
            sub(/:$/, "", k)
            if (k == target_key) {
                val = $0
                sub(/^[^:]+:[[:space:]]*/, "", val)
                gsub(/^["'\'']|["'\'']$/, "", val)
                print val
                exit
            }
        }
    ' "$file"
}

compose_cmd() {
    docker compose -p "${PROJECT_NAME}" -f "${COMPOSE_FILE}" "$@"
}

current_app_image() {
    local cid
    cid="$(compose_cmd ps -q app 2>/dev/null || true)"
    if [ -n "$cid" ]; then
        docker inspect --format '{{.Config.Image}}' "$cid" 2>/dev/null || true
    fi
}

backup_database() {
    local unit="$1"
    local ts
    ts="$(date '+%Y%m%d_%H%M%S')"
    mkdir -p "${BACKUP_DIR}"
    local out_file="${BACKUP_DIR}/backup_${unit}_${ts}.sql.gz"

    if compose_cmd exec -T db mysqldump \
        --no-tablespaces --single-transaction \
        -u"${DB_USERNAME}" -p"${DB_PASSWORD}" "${DB_DATABASE}" 2>/dev/null | gzip -c > "${out_file}"; then
        log_msg "Backup pré-migração gravado em ${out_file}."
        # Retém os últimos 5 backups da unidade
        ls -1t "${BACKUP_DIR}/backup_${unit}_"*.sql.gz 2>/dev/null | tail -n +6 | xargs -r rm -f
        printf '%s' "${out_file}"
    else
        rm -f "${out_file}"
        log_msg "AVISO: Não foi possível gerar backup (BD ainda vazia ou indisponível)."
        printf 'none'
    fi
}

fetch_http_code() {
    local url="$1"
    local out_file="${2:-/dev/null}"
    local code
    code="$(curl -s -o "$out_file" -w '%{http_code}' "$url" || true)"
    [ -n "$code" ] || code="000"
    printf '%s' "$code"
}

wait_for_http() {
    local url="$1"
    local attempts="${2:-15}"
    local code="000"
    for ((i = 1; i <= attempts; i++)); do
        code="$(fetch_http_code "$url" /dev/null)"
        if [ "$code" != "000" ]; then
            printf '%s' "$code"
            return 0
        fi
        sleep 2
    done
    printf '%s' "$code"
    return 1
}

wait_for_health_ok() {
    local port="$1"
    local body_file
    body_file="$(mktemp)"
    local code="000"

    for ((i = 1; i <= 15; i++)); do
        code="$(fetch_http_code "http://127.0.0.1:${port}/health" "$body_file")"
        if [ "$code" = "200" ] && grep -q '"status":"ok"' "$body_file"; then
            rm -f "$body_file"
            return 0
        fi
        if [ "$code" = "500" ]; then
            log_msg "Healthcheck devolveu HTTP 500: $(cat "$body_file")"
            rm -f "$body_file"
            return 1
        fi
        sleep 2
    done

    log_msg "Healthcheck expirou (último HTTP ${code}): $(cat "$body_file" 2>/dev/null || true)"
    rm -f "$body_file"
    return 1
}

rollback_to_previous() {
    local unit="$1"
    local mode="$2"
    local failed_ref="$3"
    local prev_ref="$4"
    local port="$5"
    local backup_file="$6"

    printf '%s\n' "$failed_ref" >> "${FAILED_FILE}"
    log_msg "FALHA DETECTADA! Versão ${failed_ref} registada em ${FAILED_FILE} para bloquear loop."

    if [ -z "$prev_ref" ] || [ "$prev_ref" = "$failed_ref" ]; then
        append_history "$unit" "$mode" "$failed_ref" "FAILED_NO_PREVIOUS" "$backup_file"
        log_msg "Sem imagem anterior para reversão automática. Backup preservado em: ${backup_file}"
        return 1
    fi

    local prev_version=""
    prev_version="$(docker image inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "${prev_ref}" 2>/dev/null | awk -F= '$1=="APP_VERSION"{print $2; exit}' || true)"
    if [ -z "$prev_version" ]; then
        if [[ "$prev_ref" == *"@sha256:"* ]]; then
            prev_version="rollback"
        else
            prev_version="${prev_ref##*:}"
        fi
    fi

    log_msg "A reverter automaticamente container para ${prev_ref} (BD exige restauro manual se necessário: ${backup_file})..."
    APP_IMAGE_REF="${prev_ref}" APP_VERSION="${prev_version}" APP_PORT="${port}" AUTO_MIGRATE="false" \
        compose_cmd up -d --no-build app

    if wait_for_health_ok "$port"; then
        append_history "$unit" "$mode" "$failed_ref" "ROLLBACK_TO_${prev_ref}" "$backup_file"
        log_msg "Reversão automática concluída; serviço saudável com ${prev_ref}."
    else
        append_history "$unit" "$mode" "$failed_ref" "ROLLBACK_UNHEALTHY" "$backup_file"
        log_msg "ERRO CRÍTICO: Serviço continuou instável após reversão para ${prev_ref}."
    fi
    return 1
}

run_deploy() {
    local mode="$1"
    local tarball="$2"
    local unit="$3"
    local manifest="$4"

    if [ ! -f "$manifest" ]; then
        echo "Manifesto não encontrado: ${manifest}" >&2
        exit 1
    fi

    local imagem versao digest port target_ref
    imagem="$(read_unit_field "$manifest" "$unit" "imagem")"
    versao="$(read_unit_field "$manifest" "$unit" "versao")"
    digest="$(read_unit_field "$manifest" "$unit" "digest")"
    port="$(read_unit_field "$manifest" "$unit" "porta")"
    port="${port:-8095}"

    if [ -z "$imagem" ] || [ -z "$versao" ]; then
        echo "Unidade '${unit}' inválida ou ausente em ${manifest}." >&2
        exit 1
    fi

    if [ -n "$digest" ]; then
        target_ref="${imagem}@${digest}"
    else
        target_ref="${imagem}:${versao}"
    fi

    if [ "$mode" = "offline" ]; then
        if [ -z "$tarball" ] || [ ! -f "$tarball" ]; then
            echo "Ficheiro .tar.gz offline inválido: ${tarball}" >&2
            exit 1
        fi
        log_msg "Modo offline: a carregar imagem de ${tarball}..."
        local load_out loaded_ref
        load_out="$(docker load -i "$tarball")"
        printf '%s\n' "$load_out"
        loaded_ref="$(printf '%s\n' "$load_out" | awk '/Loaded image:/ {print $3; exit}')"
        if [ -n "$loaded_ref" ]; then
            target_ref="$loaded_ref"
            versao="${loaded_ref##*:}"
        fi
    fi

    if [ -f "${FAILED_FILE}" ] && grep -Fxq "${target_ref}" "${FAILED_FILE}"; then
        log_msg "BLOQUEADO: ${target_ref} já falhou anteriormente (${FAILED_FILE}). Remova o bloqueio manualmente após corrigir ou publique nova versão."
        append_history "$unit" "$mode" "$target_ref" "BLOCKED_FAILED_LOCK" "none"
        exit 1
    fi

    local prev_ref
    prev_ref="$(current_app_image)"
    log_msg "Unidade=${unit} | Versão alvo=${target_ref} | Versão actual=${prev_ref:-nenhuma} | Porta=${port}"

    log_msg "A garantir serviço MySQL saudável..."
    compose_cmd up -d db
    for ((i = 1; i <= 30; i++)); do
        if compose_cmd exec -T db mysqladmin ping -h 127.0.0.1 -u"${DB_USERNAME}" -p"${DB_PASSWORD}" --silent >/dev/null 2>&1; then
            break
        fi
        sleep 2
    done

    local backup_file
    backup_file="$(backup_database "$unit")"

    if [ "$mode" = "sync" ]; then
        if ! docker image inspect "${target_ref}" >/dev/null 2>&1; then
            log_msg "A descarregar imagem ${target_ref}..."
            docker pull "${target_ref}"
        else
            log_msg "Imagem ${target_ref} já presente localmente."
        fi
    fi

    log_msg "A subir container ${target_ref} (AUTO_MIGRATE=false)..."
    APP_IMAGE_REF="${target_ref}" APP_VERSION="${versao}" APP_PORT="${port}" AUTO_MIGRATE="false" \
        compose_cmd up -d --no-build app

    local mig_code
    local mig_body
    mig_body="$(mktemp)"
    mig_code="000"
    for ((i = 1; i <= 15; i++)); do
        mig_code="$(fetch_http_code "http://127.0.0.1:${port}/migration/sync" "$mig_body")"
        if [ "$mig_code" != "000" ]; then
            break
        fi
        sleep 2
    done

    if [ "$mig_code" = "409" ]; then
        log_msg "MIGRAÇÃO BLOQUEADA POR LIMIAR (HTTP 409): $(cat "$mig_body")"
        log_msg "Sem reversão cega: execute 'curl http://127.0.0.1:${port}/migration/safe_catchup' em lotes supervisionados."
        append_history "$unit" "$mode" "$target_ref" "BLOCKED_THRESHOLD_409" "$backup_file"
        rm -f "$mig_body"
        exit 2
    fi

    if [ "$mig_code" != "200" ]; then
        log_msg "Falha em /migration/sync (HTTP ${mig_code}): $(cat "$mig_body" 2>/dev/null || true)"
        rm -f "$mig_body"
        rollback_to_previous "$unit" "$mode" "$target_ref" "$prev_ref" "$port" "$backup_file"
        exit 1
    fi
    rm -f "$mig_body"

    if ! wait_for_health_ok "$port"; then
        rollback_to_previous "$unit" "$mode" "$target_ref" "$prev_ref" "$port" "$backup_file"
        exit 1
    fi

    append_history "$unit" "$mode" "$target_ref" "OK" "$backup_file"
    log_msg "Deploy concluído com sucesso: ${target_ref} saudável em http://127.0.0.1:${port}"
}

show_status() {
    local unit="$1"
    local manifest="$2"
    local port
    port="$(read_unit_field "$manifest" "$unit" "porta")"
    port="${port:-8095}"

    echo "=== Manifesto (${manifest}) ==="
    echo "Unidade: ${unit}"
    echo "Imagem:  $(read_unit_field "$manifest" "$unit" "imagem")"
    echo "Versão:  $(read_unit_field "$manifest" "$unit" "versao")"
    echo "Digest:  $(read_unit_field "$manifest" "$unit" "digest")"
    echo "Porta:   ${port}"
    echo "=== Containers ==="
    compose_cmd ps || true
    echo "=== Health ==="
    curl -sS "http://127.0.0.1:${port}/health" 2>/dev/null || echo "(indisponível)"
    echo ""
    echo "=== Bloqueio (deploy/falhou) ==="
    cat "${FAILED_FILE}" 2>/dev/null || echo "(nenhum)"
    echo "=== Últimos deploys ==="
    tail -n 10 "${HISTORY_FILE}" 2>/dev/null || echo "(sem histórico)"
}

CMD="${1:-}"
if [ -z "$CMD" ]; then
    usage
    exit 1
fi
shift

TARBALL=""
if [ "$CMD" = "offline" ]; then
    TARBALL="${1:-}"
    if [ -z "$TARBALL" ]; then
        usage
        exit 1
    fi
    shift
fi

UNIT="unidade-teste"
while [ "$#" -gt 0 ]; do
    case "$1" in
        --unit)
            UNIT="${2:-}"
            shift 2
            ;;
        --file)
            MANIFEST_FILE="${2:-}"
            shift 2
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            echo "Argumento desconhecido: $1" >&2
            usage
            exit 1
            ;;
    esac
done

case "$CMD" in
    sync)
        run_deploy "sync" "" "$UNIT" "$MANIFEST_FILE"
        ;;
    offline)
        run_deploy "offline" "$TARBALL" "$UNIT" "$MANIFEST_FILE"
        ;;
    status)
        show_status "$UNIT" "$MANIFEST_FILE"
        ;;
    *)
        usage
        exit 1
        ;;
esac
