#!/usr/bin/env bash
# Genera el ZIP instalable en dist/.
set -euo pipefail
cd "$(dirname "$0")"
v="$(sed -n 's/^ \* Version: //p' boton-pago-webpay/boton-pago-webpay.php)"
mkdir -p dist && rm -f "dist/boton-pago-webpay-wordpress-$v.zip"
zip -qr "dist/boton-pago-webpay-wordpress-$v.zip" boton-pago-webpay
echo "dist/boton-pago-webpay-wordpress-$v.zip"
