#!/usr/bin/env bash
# Instala un WordPress temporal, activa el plugin y corre las pruebas.
# Necesita: php (mysqli, curl, mbstring), cliente mysql, git, curl, python3 con requests,
# una base de datos MySQL/MariaDB VACÍA y exclusiva para pruebas.
# Con COBERTURA=1 (necesita la extensión pcov) mide las líneas ejecutadas y falla bajo COBERTURA_MIN.
set -euo pipefail
export DB_HOST="${DB_HOST:-127.0.0.1}" DB_USER="${DB_USER:-wp}" DB_PASS="${DB_PASS:-wp}" DB_NAME="${DB_NAME:-bpw_pruebas}"
WP_VERSION="${WP_VERSION:-7.2}"
raiz="$(cd "$(dirname "$0")/.." && pwd)"
export BPW_TMP="$(mktemp -d)"
trap '[ -n "${servidor:-}" ] && kill "$servidor" 2>/dev/null; rm -rf "$BPW_TMP"' EXIT

if [ -n "$(mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" -Ne 'show tables' "$DB_NAME")" ]; then
  echo "La base $DB_NAME no está vacía. Usa una exclusiva para pruebas." >&2
  exit 1
fi

git clone -q --depth 1 -c advice.detachedHead=false -b "$WP_VERSION" https://github.com/WordPress/WordPress.git "$BPW_TMP/site"
curl -fsSL -o "$BPW_TMP/wp.phar" https://github.com/wp-cli/wp-cli/releases/download/v2.12.0/wp-cli-2.12.0.phar
export BPW_ADMIN="$(openssl rand -hex 12)"
export BPW_PHP=""
if [ "${COBERTURA:-0}" = 1 ]; then
  php -m | grep -qx pcov || { echo "Falta la extensión pcov." >&2; exit 1; }
  mkdir "$BPW_TMP/cobertura"
  export BPW_COBERTURA="$BPW_TMP/cobertura"
  BPW_PHP="-d pcov.enabled=1 -d pcov.directory=$BPW_TMP/site/wp-content/plugins -d auto_prepend_file=$raiz/tests/cobertura.php"
fi
wp() { php $BPW_PHP "$BPW_TMP/wp.phar" --allow-root --path="$BPW_TMP/site" "$@"; }

mkdir -p "$BPW_TMP/site/wp-content/mu-plugins"
cp "$raiz/tests/simulador.php" "$BPW_TMP/site/wp-content/mu-plugins/"
cp -r "$raiz/boton-pago-webpay" "$BPW_TMP/site/wp-content/plugins/"
echo ok > "$BPW_TMP/modo"; echo ok > "$BPW_TMP/cmf"

wp config create --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --quiet --extra-php <<< "define('DISABLE_WP_CRON', true); define('WP_HOME', 'http://localhost:8080'); define('WP_SITEURL', 'http://localhost:8080');"
wp core install --url=http://localhost:8080 --title=Pruebas --admin_user=admin --admin_password="$BPW_ADMIN" --admin_email=a@example.com --skip-email --quiet
wp rewrite structure '/%postname%/' --quiet
wp plugin activate boton-pago-webpay --quiet
wp option update bpw_productos 'inscripcion | Inscripción general | 10000' --quiet
wp option update bpw_aviso admin@example.com --quiet

PHP_CLI_SERVER_WORKERS=8 php $BPW_PHP -S localhost:8080 -t "$BPW_TMP/site" "$raiz/tests/router.php" > "$BPW_TMP/srv.log" 2>&1 &
servidor=$!
sleep 2

resultado=0
for prueba in cobro fallas admin; do
  echo "== $prueba"
  python3 "$raiz/tests/prueba_$prueba.py" || resultado=1
done
if [ "${COBERTURA:-0}" = 1 ]; then
  python3 "$raiz/tests/cobertura.py" "$BPW_COBERTURA" "$raiz/boton-pago-webpay/boton-pago-webpay.php" "${COBERTURA_MIN:-90}" || resultado=1
fi
exit "$resultado"
