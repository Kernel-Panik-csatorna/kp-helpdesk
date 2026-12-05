# KP Helpdesk 1.1 – Hermes REST API

Copyright © 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna · GPL-2.0-only.

Minden kérés **HTTPS**-t és `Authorization: Bearer <64_hex_token>` fejlécet igényel. A token adminból cserélhető vagy visszavonható. A SQLite-ban csak a hash-e található. Az API-t ne tegyük internetről korlátozás nélkül elérhetővé.

Az alap-URL a helyi telepítés szerinti `https://HELPDESK_IP`, port alapesetben 443.

| Módszer | Útvonal | Rendeltetés |
|---|---|---|
| GET | `/api.php?action=pending` | Feldolgozandó jegyek (`tickets` tömb) |
| GET | `/api.php?action=get&id=ID` | Jegy, üzenetek, és **belső** jegyzetek, kizárólag tokenes API-ban |
| POST | `/api.php?action=claim` | Atomi jegyfoglalás 15 percre |
| POST | `/api.php?action=renew` | Foglalás megújítása |
| POST | `/api.php?action=note` | Admin-only belső műszaki naplóbejegyzés |
| POST | `/api.php?action=reply` | Publikus ügyfélválasz és állapotmódosítás |
| POST | `/api.php?action=release` | Foglalás felengedése |

## Példák

```bash
# Ne jelenítsd meg vagy naplózd a tokent; curl.conf 0600 jogosultságú.
curl --config ~/.config/kp-helpdesk/curl.conf 'https://HELPDESK_IP/api.php?action=pending'
```

POST JSON-törzs példák:

```json
{"id": 12}
{"id": 12, "claim_token": "CLAIM_TOKEN"}
{"id": 12, "claim_token": "CLAIM_TOKEN", "expected_revision": 3, "note": "Jogosultsági hiba megállapítva; beállítás mentve, javítás és működési próba sikeres."}
{"id": 12, "claim_token": "CLAIM_TOKEN", "expected_revision": 3, "message": "A hibát elhárítottam. Kérlek, ellenőrizd a működést.", "status": "valaszra_var"}
```

A `claim` egy 64 hex karakteres `claim_token`-t, `lease_expires_at` Unix időt és `ticket.revision` értéket ad vissza. A `note` **nem növeli** a revision-t, a `reply` növeli. Foglalásmegújítás: 15 perc lejárta előtt. Lezárás esetén `status: "lezart"`. A felhasználói lezárás, adminmódosítás vagy felhasználói új üzenet megváltoztatja a ticket revision-t és/vagy érvényteleníti a claimet.

HTTP 401: hibás/hiányzó token. HTTP 404: nem létező jegy. HTTP 409: jegy foglalt, lejárt vagy időközben változott. 409 esetén ne próbáld vakon újra: olvasd újra a jegyet, szükség esetén release.

Az API-ban elérhető `internal_notes` tömböt a **normál felhasználó webes felülete sosem jeleníti meg**. Az agent csak az ellenőrzött műszaki összefoglalót mentheti oda; titkos kulcsot, jelszót, hash-t, személyes adatot ne írjon a jegyzetbe sem.

### Kérés HTTPS saját CA-val

```bash
curl --cacert /home/hermes/.config/kp-helpdesk/helpdesk-ca.pem \
  --config /home/hermes/.config/kp-helpdesk/curl.conf \
  'https://HELPDESK_IP/api.php?action=pending'
```

A `curl.conf` tartalmazhatja a `cacert` paramétert is; ekkor a példában nem kell kétszer megadni.
