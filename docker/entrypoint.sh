#!/usr/bin/env bash
set -euo pipefail

mkdir -p /var/www/html/application/cache /var/www/html/application/logs
chown -R www-data:www-data /var/www/html/application/cache /var/www/html/application/logs || true
chmod -R 0775 /var/www/html/application/cache /var/www/html/application/logs || true

wait_seconds="${DB_WAIT_SECONDS:-20}"
db_ready=0

echo "[entrypoint] sis-stock-mini APP_VERSION=${APP_VERSION:-dev} iniciando..."

for ((i = 1; i <= wait_seconds; i++)); do
    if php -r '
        $sock = getenv("DB_SOCKET");
        $host = ($sock !== false && $sock !== "") ? null : (getenv("DB_HOST") ?: "db");
        $port = ($sock !== false && $sock !== "") ? null : (int) (getenv("DB_PORT") ?: 3306);
        $user = getenv("DB_USERNAME") ?: "sis_stock";
        $pass = getenv("DB_PASSWORD") !== false ? getenv("DB_PASSWORD") : "";
        $db   = getenv("DB_DATABASE") ?: "sis_stock_mini";
        $m = @mysqli_init();
        if (!$m) { exit(1); }
        $ok = @$m->real_connect($host, $user, $pass, $db, $port, $sock ?: null);
        exit($ok ? 0 : 1);
    '; then
        db_ready=1
        echo "[entrypoint] MySQL disponível após ${i}s."
        break
    fi
    sleep 1
done

if [ "${db_ready}" -eq 0 ]; then
    echo "[entrypoint] AVISO: MySQL indisponível após ${wait_seconds}s (/health reportará db_error)."
elif [ "${AUTO_MIGRATE:-false}" = "true" ]; then
    echo "[entrypoint] AUTO_MIGRATE=true: executando migration sync..."
    php /var/www/html/index.php migration sync || echo "[entrypoint] AVISO: migration sync terminou com código != 0 (ver /migration/status)."
fi

exec "$@"
