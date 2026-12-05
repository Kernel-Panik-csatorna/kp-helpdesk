#!/usr/bin/env bash
set -Eeuo pipefail
if (( EUID != 0 )); then echo 'Root jogosultság szükséges.' >&2; exit 1; fi
CFG=/etc/kp-helpdesk/config.php
SITE=/etc/nginx/sites-available/kp-helpdesk
THEME=/opt/kp-helpdesk/public/assets/theme.css
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
KP_NGINX_OUTPUT="$TMP/nginx" KP_THEME_OUTPUT="$TMP/theme.css" KP_CONFIG="$CFG" /usr/bin/php8.4 /opt/kp-helpdesk/bin/apply-config.php
cp -a "$SITE" "$TMP/old-nginx" 2>/dev/null || true
cp -a "$THEME" "$TMP/old-theme" 2>/dev/null || true
install -m 0644 "$TMP/nginx" "$SITE"
install -m 0644 "$TMP/theme.css" "$THEME"
if ! nginx -t; then
  echo 'HIBA: nginx -t sikertelen, az eredeti konfiguráció visszaállítása.' >&2
  if [[ -f "$TMP/old-nginx" ]]; then cp "$TMP/old-nginx" "$SITE"; else rm -f "$SITE"; fi
  if [[ -f "$TMP/old-theme" ]]; then cp "$TMP/old-theme" "$THEME"; else rm -f "$THEME"; fi
  exit 1
fi
systemctl reload nginx
printf 'Beállítások alkalmazva.\n'
