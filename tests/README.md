# KP Helpdesk 1.1 – tesztek

## Offline (nem módosítja a telepítést)

```bash
python3 -m unittest discover -s tests -p 'test*schema.py' -v
find src public bin -name '*.php' -exec php8.4 -l {} \;
bash -n install.sh uninstall.sh bin/apply-config.sh
```

## HTTP integráció (módosítja az élő adatbázist!)

Az integrációs teszt két új felhasználót és egy hibajegyet hoz létre. A tesztjegy megmarad. Az új felhasználók első bejelentkezés után kötelesek megváltoztatni a kezdeti jelszavukat. Az agent belső jegyzetét admin nézetben ellenőrzi és a tulajdonostól elrejti.

```bash
python3 tests/integration_http.py https://127.0.0.1 /etc/ssl/kp-helpdesk/server.crt
```

Bekéri az adminjelszót és API-kulcsot. A CA-fájl opcionális, de az önaláírt tesztcert esetén szükséges. TLS-ellenőrzés megkerülése nincs.

## API-token-csere (DESTRUKTÍV!)

```bash
python3 tests/test_token_rotation_http.py https://127.0.0.1 /etc/ssl/kp-helpdesk/server.crt
```

Ez lecseréli az éles API-tokent; a végén megjelenő új tokent a Hermes gépén is be kell állítani.

## SMTP és időzített funkciók

A valós SMTP-tesztet a saját adminprofilod „Tesztlevél” gombja indítja. A rendszerpercenkénti helyi feldolgozást itt ellenőrizheted:

```bash
systemctl status kp-helpdesk-housekeeping.timer
systemctl start kp-helpdesk-housekeeping.service
journalctl -u kp-helpdesk-housekeeping.service -n 40 --no-pager
```

A napi, éjféli összefoglaló és a 02:00-kor futó backup teljes futási próbáját a célgépen ellenőrizd. Az e-mail adminprofilban jelölt, rendszerszintű SMTP-beállításhoz kötött funkció.
