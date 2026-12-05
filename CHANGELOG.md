# Változások – KP Helpdesk 1.1

Copyright © 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna · GPL-2.0-only.

## Újdonságok a korábbi 1.0-hoz képest

- Központi `/etc/kp-helpdesk/config.php`: SMTP, HTTPS (tanúsítvány és kulcs), emlékeztető, backup és a fájl végén teljes megjelenés.
- HTTPS kötelező, saját IP SAN-t tartalmazó önaláírt tanúsítvány; HTTP 80→HTTPS 443. Saját tanúsítvány `apply-config.sh` segítségével.
- Minden jelszómezőn szem ikon. Új jelszónál kétszeri megerősítés, saját jelszócserekor régi jelszó megadása. Kezdeti/admin-visszaállított jelszónál kötelező első bejelentkezéskori csere.
- E-mail-cím és eseményértesítés kapcsoló minden profilban; adminprofilban külön napi megoldatlan-jegy emlékeztető kapcsoló.
- Külső SMTP: host, port, STARTTLS/közvetlen TLS, hitelesítés, CA-fájl, feladócím; SQLite e-mail sor, hibatűrés és újrapróbálkozás. Nincs külön maildaemon.
- Naponta egyszeri összefoglaló nem lezárt jegyekről. Alapértelmezés: 00:00 Europe/Budapest, kizárólag erre feliratkozott adminnak és csak nyitott jegy esetén.
- Automatikus SQLite backup, hét napos megőrzés, helyi rendszerütemezővel.
- Külön, admin által látható műszaki jegyzetek: webes űrlap és tokenes `POST /api.php?action=note`.
- Új Hermes-prompt: konfigurációs paraméterek egyszer az elején; scheduler tárolt promptja IP- és tokenmentes, külön adminnapló és rövid ügyfélválasz.
- Korábbi jegyfoglalás, tulajdonosi lezárás, API-kulcs csere/törlés továbbra is rendelkezésre áll.
- GNU GPL v2 (GPL-2.0-only), a teljes licenc a `LICENSE` fájlban.

## Kiadási megjegyzés

A ZIP tiszta Debian 13 telepítésre készült. Automatikus **1.0→1.1 migráció nincs**; régi gépre csak megfelelő mentés és külön migráció után telepíthető. A Python SQLite-tesztek, a PHP szintaktikai ellenőrzés, a Bash ellenőrzés, a konfigurációgeneráló és az Nginx-konfiguráció tesztje lefutott. A teljes böngészős és SMTP-integrációs teszt a célszerveren elvégzendő.
