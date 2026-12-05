# KP Helpdesk 1.1

**Copyright © 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna**  
**Licenc: GNU General Public License version 2 (GPL-2.0-only)**, lásd `LICENSE`.

Magyar nyelvű, SQLite-alapú, többfelhasználós hibajegykezelő Debian 13-ra, opcionális Hermes Agent integrációval. A Hermes **másik gépen** fut; a helpdesk önmagában is működik. Méretezési cél: 15–30 felhasználó, napi 1–5 hibajegy.

Ez a kiadás szabad szoftver; a forráskód módosítható és terjeszthető a GPL v2 feltételei szerint. A harmadik féltől származó Debian-csomagok a saját licenceik szerint működnek.

## Telepítés tiszta Debian 13-ra

Rootként, működő internetkapcsolattal és Debian-csomagtárolókkal:

```bash
unzip kp-helpdesk-1.1.zip
cd kp-helpdesk-1.1
bash install.sh
```

A telepítő automatikusan telepíti az Nginxet, PHP 8.4-et, PHP-FPM-et, SQLite-ot, OpenSSL-t és a szükséges PHP-modulokat. Létrehozza az adatbázist, a véletlen adminjelszót és a véletlen Hermes API-tokent. A kezdeti hozzáférés a `https://SZERVER_IP/` címen, **443-as HTTPS-porton** történik. A 80-as HTTP-port 308-as átirányítással HTTPS-re vezet. Egy üres Debianon a szokásos Nginx-alapértelmezett oldalt lecseréli.

**Fontos:** az önaláírt tanúsítványt a böngésző nem fogja megbízhatónak tekinteni. A tanúsítvány SAN mezője a telepítéskor elsőként megtalált IPv4-címet és a `127.0.0.1` címet tartalmazza. A Hermesnél tanúsítványellenőrzés szükséges; `curl -k` nem ajánlott. A telepítő a SHA256-ujjlenyomatot is kiírja.

A kezdeti adatok (rootnak olvasható):

```bash
cat /root/kp-helpdesk-secrets.txt
```

**Ez a telepítő új gépre készült, a korábbi 1.0 telepítést nem írja felül.** Régi 1.0 adatbázis esetén ne másold rá a fájlokat, mert adatbázis-migrációra is szükség van. Készíts mentést, és most tiszta 1.1 telepítést használj. Az automatikus 1.0→1.1 adatmigráció nem része ennek a kiadásnak.

## Funkciók

- Két szerepkör: **felhasználó** csak a saját jegyeit olvassa és zárja; **admin** minden jegyet és a belső naplót látja.
- Admin felhasználó létrehozása, tiltása, kezdeti jelszó beállítása/visszaállítása. Új vagy visszaállított jelszónál az első belépés után kötelező saját jelszócsere.
- Jelszó mezők „Mutat / Elrejt” gombbal; új jelszó kétszeri megadása; saját jelszócsere régi jelszóval.
- Hibajegyek: `új`, `folyamatban`, `válaszra vár`, `lezárt`. A jegy nyitója maga is lezárhatja. Lezárt jegyre érkező új üzenet ismét feldolgozandó.
- A Hermes API 15 perces atomi foglalást, megújítást, revíziószám-ellenőrzést és foglalásfelengedést használ.
- Külön **belső rendszergazdai napló** jegyenként: a webes felület csak adminnak mutatja, a nyilvános ügyfélüzenetfolyam nem tartalmazza.
- API-kulcs generálás/csere/törlés adminból; a token **csak egyszer látható**, az adatbázisban csak SHA-256 hash tárolódik.
- Saját profilban e-mail-cím és eseményértesítés pipa; adminnál további pipa a napi megoldatlan-jegy összefoglalóra.
- Külső SMTP-szerverrel való levélküldés SQLite-sorral, ismétléssel; e-mailben csak jegyszám, cím, állapot és belépés utáni link van.
- Napi összefoglaló csak akkor, ha a konfigurált időpontban van megoldatlan jegy. Alapértelmezés: **00:00 Europe/Budapest**, 5 perces feldolgozási ablak. Napi egyszer/admin; lejárt, lezárt jegyek nincsenek benne.
- Napi SQLite `backup` 02:00 körül; alapértelmezett megőrzés 7 nap. Ha a gép nem működik az ötperces ablak alatt, az aznapi ütemezés kimarad.

## Központi konfiguráció

**`/etc/kp-helpdesk/config.php`**: root:www-data, 0640. Ebben van a nyilvános URL, SMTP, HTTPS-tanúsítvány, napi emlékeztető ideje és mentés. A fájl **végén kizárólag a megjelenés** beállításai: fejlécfelirat, színek, betűméretek, lekerekítések stb.

Szerkesztés után:

```bash
nano /etc/kp-helpdesk/config.php
/opt/kp-helpdesk/bin/apply-config.sh
```

Az `apply-config.sh` validálja a konfiguráció megjelenéshez és HTTPS-hez tartozó részét, generálja a `/opt/kp-helpdesk/public/assets/theme.css` fájlt és az Nginx-vhostot, `nginx -t` után újratölti az Nginxet. Hiba esetén visszaállítja a korábbi generált állományokat. Az SMTP, napi emlékeztető és mentés beállításait az ütemezett PHP-feladat minden futásakor közvetlenül a konfigurációból olvassa, külön reload nélkül.

Saját tanúsítványhoz a `https.certificate` és `https.private_key` kulcsokat kell megadni. A certnek és kulcsnak egyeznie kell, a privát kulcs root számára olvasható legyen, és a cert SAN mezője fedje az alkalmazás DNS-nevét/IP-jét. IP- vagy domainváltásnál az `app.url` értéket is állítsd át.

## SMTP beállítása

Nincs helyi Postfix telepítés. A `config.php` `smtp` szekciójában add meg egy **már létező SMTP-szerver** host/IP címét, portját, `none` / `starttls` / `tls` titkosítását, feladócímét és opcionális felhasználónevét. Hitelesített SMTP esetén `none` nem használható, mert a jelszó nem mehet titkosítatlan csatornán. A TLS-szervertanúsítvány ellenőrzése kötelező, saját CA esetén töltsd ki a `ca_file` értéket.

Ha kell SMTP-jelszó:

```bash
install -m 0640 -o root -g www-data /dev/null /etc/kp-helpdesk/smtp-password
nano /etc/kp-helpdesk/smtp-password
```

A jelszó nem kerülhet sem a `config.php`-ba, sem a nyilvános ZIP-be. Kapcsold be `smtp.enabled=true` értékkel. Adminprofilban add meg a saját e-mail-címed, és használd a **tesztlevél** gombot. A küldés háttérben történik; az eredmény a `systemctl status kp-helpdesk-housekeeping.timer` és `journalctl -u kp-helpdesk-housekeeping.service` parancsokkal, valamint az admin „Tevékenység” oldalán ellenőrizhető.

A leveleket nem küldjük automatikusan, ha az SMTP `enabled=false`. A sorba kerülő leveleket a helyi `kp-helpdesk-housekeeping.timer` dolgozza fel, percenként. Nyolc sikertelen próbálkozás után a levél „failed” állapotú marad, kézi kivizsgálás szükséges. A hibajegy mentése ettől függetlenül sikeres.

**Események:** minden publikus jegyváltozás → értesítést kérő adminok; admin/agent válasza vagy admin állapotmódosítása → a jegy nyitója, ha kéri. Saját műveletről nem küldünk levelet. Naplóbejegyzésről nem küldünk levelet. A napi emlékeztető külön adminpipa alapján működik.

## Hermes integráció (külön gépen)

A `hermes/START-HERMES-HU.txt` egy **teljes, nulláról induló, egyszer bemásolható** beállító prompt. Az összes helyspecifikus értéket (HTTPS URL, API-token, SSH célgép, TLS tanúsítványujjlenyomat stb.) **csak a fájl elején** kell kitölteni. A schedulerbe kerülő prompt már a Hermes helyi `config.json` fájlját olvassa, nem tartalmaz beégetett IP-címet vagy tokent.

A Hermes nem része a telepítőnek, és a helpdesk gépre nem kerül. A nyilvános bejelentési válaszokat rövid, nem műszaki formában adja, a részletes, de titkokat nem tartalmazó admin-jegyzeteket külön `POST /api.php?action=note` API-n rögzíti.

Lásd: `API.md`, `hermes/START-HERMES-HU.txt`.

## Teszt és hibakeresés

```bash
python3 -m unittest discover -s tests -p 'test*schema.py' -v
# Az HTTP-tesztek tesztjegyeket és felhasználókat HOZNAK LÉTRE:
python3 tests/integration_http.py https://127.0.0.1 /etc/ssl/kp-helpdesk/server.crt
# FIGYELEM: az API-kulcsot lecseréli!
python3 tests/test_token_rotation_http.py https://127.0.0.1 /etc/ssl/kp-helpdesk/server.crt
```

A telepítő `php -l` szintaxisellenőrzésnek és `bash -n` ellenőrzésnek is alávethető. A rendszer friss Debianon történő teljes végponti HTTP/SMTP-tesztje a használat előtt ajánlott; a forráskód átadása önmagában nem biztonsági audit.

## Biztonsági és használati megjegyzések

A helpdesk nem követel ügyféltől jelszavakat; a Hermes sem szolgáltathat ki érzékeny rendszeradatot ügyfélnek. Az alkalmazás hitelesített hozzáférést és tokenes API-t használ, de a root SSH-jogú Hermes **nagyon nagy jogosultság**, csak megfelelően izolált célrendszeren használható. Internetes közzététel előtt önálló biztonsági felülvizsgálat, TLS és forgalomszűrés ajánlott.

A helyi automatikus backup **nem helyettesíti a külső mentést**; ha a helpdesk gép elveszik, a helyi backup is elveszik.

Eltávolítás: `bash uninstall.sh` (meghagyja a konfigurációt, adatbázist, certet, titkokat; ezeket külön, tudatosan kell törölni).
