#!/usr/bin/env bash
set -Eeuo pipefail
# Copyright (C) 2026 Rózsár Gábor / Kernel Pánik
# SPDX-License-Identifier: GPL-2.0-only
if (( EUID != 0 )); then echo 'Rootként futtasd.' >&2; exit 1; fi
echo 'KP Helpdesk 1.1 eltávolítása. Az adatbázist, a konfigurációt és a tanúsítványokat NEM törlöm.'
systemctl disable --now kp-helpdesk-housekeeping.timer 2>/dev/null || true
rm -f /etc/systemd/system/kp-helpdesk-housekeeping.service /etc/systemd/system/kp-helpdesk-housekeeping.timer
rm -f /etc/nginx/sites-enabled/kp-helpdesk /etc/nginx/sites-available/kp-helpdesk
systemctl daemon-reload
nginx -t && systemctl reload nginx || true
rm -rf /opt/kp-helpdesk
printf 'Megőrizve: /var/lib/kp-helpdesk, /etc/kp-helpdesk, /etc/ssl/kp-helpdesk, /root/kp-helpdesk-secrets.txt\n'
