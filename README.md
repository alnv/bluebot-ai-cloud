# bluebot AI Cloud – OpenAI-kompatibler Prepaid-Proxy für OVHcloud AI Endpoints

API-only-Service (Symfony 7.4, PHP 8.3), der die OVHcloud AI Endpoints weiterverkauft:

| Öffentliches Modell | Upstream (OVH) | Wallet | Verkauf netto / 1 Mio. Tokens (Einkauf × Faktor: Chat 2, Embedding 3) |
|---|---|---|---|
| `gpt-oss-120b` | `gpt-oss-120b` | `prosearch` | Input 0,16 € · Output 0,80 € |
| `Qwen3-Embedding-8B` | `Qwen3-Embedding-8B` | `prosearch` | Input 0,30 € |

Kunden registrieren sich per API und laden über **Paddle** ein gemeinsames Prepaid-Guthaben auf (10/25/50 €). Text und Embeddings nutzen dieselbe Wallet; Scopes und Verbrauchsauswertung bleiben getrennt.

Architektur, Datenmodell und Abläufe: **[ARCHITEKTUR.md](ARCHITEKTUR.md)**. API-Spezifikation (OpenAPI 3): `GET /docs.json` bzw. `GET /docs.yaml`.

---

## Inhalt

1. [Voraussetzungen](#1-voraussetzungen)
2. [Lokales Setup (MAMP)](#2-lokales-setup-mamp)
3. [Konfiguration](#3-konfiguration)
4. [Paddle einrichten (Sandbox)](#4-paddle-einrichten-sandbox)
5. [Worker & periodische Jobs](#5-worker--periodische-jobs)
6. [Beispiele (curl, OpenAI Python SDK)](#6-beispiele)
7. [Abrechnungslogik](#7-abrechnungslogik)
8. [Benachrichtigungen & Kunden-Webhooks](#8-benachrichtigungen--kunden-webhooks)
9. [Tests & Qualität](#9-tests--qualität)
10. [Betrieb / Produktion](#10-betrieb--produktion)
11. [Datenschutz](#11-datenschutz)
12. [Rechtliche Hinweise (vor Go-live prüfen)](#12-rechtliche-hinweise-vor-go-live-prüfen)

---

## 1. Voraussetzungen

- PHP ≥ 8.3 mit `bcmath`, `sodium`, `pdo_mysql`, `curl`, `mbstring`, `intl`
- MySQL 8 (5.7 funktioniert ebenfalls), Composer 2
- Optional: Redis (Rate-Limiter/Locks bei mehreren Servern)
- Paddle-Billing-Account (Sandbox), OVHcloud-AI-Endpoints-Token

## 2. Lokales Setup (MAMP)

```bash
cd ~/Sites/bluebot-ai-cloud
composer install

# .env.local anlegen (wird nicht committet) – Vorlage: .env.example
#   DATABASE_URL="mysql://root:root@127.0.0.1:8889/bluebot_ai_cloud?serverVersion=5.7.44&charset=utf8mb4"
#   OVH_AI_ENDPOINTS_ACCESS_TOKEN=…, PADDLE_*=…, ADMIN_API_TOKEN=…, APP_ENCRYPTION_KEY=…

php bin/console doctrine:database:create --if-not-exists
php bin/console doctrine:migrations:migrate -n

# Testdatenbank (Suffix _test)
php bin/console doctrine:database:create --env=test --if-not-exists
php bin/console doctrine:migrations:migrate -n --env=test

# Dev-Server (Port 8000 ist lokal durch den ProSearch-Proxy belegt)
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8010 -t public public/index.php

# Worker (Mails, Paddle-Events, Kunden-Webhooks, Scheduler) in einem zweiten Terminal
php bin/console messenger:consume async scheduler_main -vv
```

Alternativ als MAMP-PRO-Host mit Document Root `public/` – die mitgelieferte `public/.htaccess` reicht den `Authorization`-Header durch und deaktiviert Kompression/Buffering für SSE.

> Ohne OVH-Token wird anonym angefragt (OVH erlaubt dann nur **1 Request pro Modell und Jahr**) – nur als Smoke-Test brauchbar.

## 3. Konfiguration

Fachliche Konfiguration: **`config/packages/app.yaml`** (Preise als Strings, nie Floats):

- `app.models`: öffentlicher Name → `upstream`, `inference_type` (`text` oder `embedding`), `cost_input_per_1m`, `cost_output_per_1m` (OVH-Einkauf netto), optional `markup_factor`, `default_max_tokens`, `max_max_tokens`, `global_rpm`
- `app.pricing.markup_factor`: globaler Aufschlag (2 = +100 %)
- `app.credits`: `expiry_months` (12), `expiry_reminder_days` ([30, 7]), `reservation_ttl_seconds`, `chars_per_token_estimate`
- `app.paddle.packages`: 3 Pakete für die Wallet `prosearch` (Nennwert und Price-ID aus Env)
- `app.registration`, `app.notifications`, `app.rate_limits`, `app.retention`, `app.legal` (AGB-/Datenschutz-Version)

> **Einkaufspreise vor dem Go-live gegen den aktuellen OVH-Katalog prüfen** (Stand im Code: 11/2026).

Umgebungsvariablen: siehe **`.env.example`** (alle Variablen dokumentiert). Secrets in Produktion per `php bin/console secrets:set` oder echte Env-Variablen.

## 4. Paddle einrichten (Sandbox)

1. **Ein ProSearch-Produkt mit drei Preisen** anlegen (Einmalzahlung, EUR, *netto*/tax exclusive): `prosearch_10`, `prosearch_25`, `prosearch_50`. Die zugehörigen `pri_…`-IDs in `PADDLE_PROSEARCH_10`, `PADDLE_PROSEARCH_25`, `PADDLE_PROSEARCH_50` eintragen.
2. **API-Key** (Server, Berechtigungen: customers, businesses, transactions, invoices) → `PADDLE_API_KEY`.
3. **Client-side Token** → `PADDLE_CLIENT_TOKEN` (für Paddle.js auf `/checkout`).
4. **Default Payment Link** (Checkout settings) auf `https://<domain>/checkout` setzen. Paddle verlangt **https** und im Live-Betrieb eine **freigegebene Domain**. Die Seite `/checkout` ist die einzige HTML-Seite des Services; Paddle.js öffnet den Checkout automatisch anhand von `?_ptxn=txn_…`.
5. **Notification Destination** (Webhook) auf `https://<domain>/webhooks/paddle` mit den Events
   `transaction.completed`, `transaction.canceled`, `transaction.payment_failed`, `adjustment.created`, `adjustment.updated`.
   Den `endpoint_secret_key` → `PADDLE_WEBHOOK_SECRET`.
6. Lokal: Webhooks brauchen eine öffentliche https-URL, z. B. `cloudflared tunnel --url http://localhost:8010` oder `ngrok http 8010`, und `APP_PUBLIC_URL`/`PADDLE_CHECKOUT_URL` auf die Tunnel-URL setzen. Alternativ den **Webhook-Simulator** von Paddle nutzen.

**Testablauf:** Kunde registrieren → `POST /api/v1/topups {"package_id":"prosearch_10"}` → `checkout_url` im Browser öffnen → mit einer Paddle-Testkarte bezahlen (siehe Paddle-Doku „Test cards“) → Webhook `transaction.completed` → `GET /api/v1/wallets/prosearch` zeigt 10,00 €.

Umgesetzte Sicherheitsprüfungen beim Webhook: HMAC-SHA256-Signatur (`ts:rawBody`, mehrere `h1` bei Secret-Rotation, Zeittoleranz 300 s), Idempotenz über `event_id` (PK) **und** Topup-Status/Ledger-Referenz, Abgleich von Price-ID, Menge 1, Währung EUR, Netto-Betrag (`details.totals.subtotal`), Paddle-Customer und `custom_data.topup_id` gegen die serverseitig angelegte Aufladung. Refunds werden erst bei Status `approved` gebucht.

## 5. Worker & periodische Jobs

`php bin/console messenger:consume async scheduler_main` (z. B. per systemd/Supervisor) verarbeitet:

| Job | Zeitplan (UTC) | Manuell |
|---|---|---|
| Verwaiste Reservierungen freigeben | jede Minute | `php bin/console app:jobs:run release-orphans` |
| Unbestätigte Konten, alte Idempotency-/Usage-Daten löschen | täglich 03:30 | `app:jobs:run purge` |
| Ledger-Archiv: Verbrauchsbuchungen älter als 6 volle Monate als Datei sichern, zu Monatssummen (`ledger_summary`) verdichten und aus der DB löschen | monatlich am 2., 04:00 UTC | `app:jobs:run archive-ledger` |
| Archivdateien löschen, deren Monat älter als 24 Monate ist (Summen bleiben) | monatlich am 2., 04:30 UTC | `app:jobs:run purge-ledger-archive` |

Ohne Scheduler-Worker alternativ per Cron: `* * * * * php bin/console app:jobs:run release-orphans` usw. Fehlgeschlagene Nachrichten: `messenger:failed:show` / `messenger:failed:retry`.

## 6. Beispiele

### Registrierung

```bash
B=http://localhost:8010
curl -X POST $B/api/v1/register -H 'Content-Type: application/json' -d '{
  "email": "max@example.com", "customer_type": "business", "name": "Max Mustermann",
  "company_name": "Muster GmbH", "vat_id": "DE123456789",
  "billing_address": {"line1": "Hauptstr. 1", "postal_code": "10115", "city": "Berlin", "country_code": "DE"},
  "accept_terms": true, "accept_privacy": true }'
# → 202, Bestätigungscode per E-Mail

curl -X POST $B/api/v1/register/verify -H 'Content-Type: application/json' -d '{"token": "<code aus der Mail>"}'
# → 201, enthält api_key.key (sk_live_…) – wird nur dieses eine Mal angezeigt
```

### Aufladen, Guthaben, Verbrauch

```bash
K=sk_live_...
curl $B/api/v1/topup-packages -H "Authorization: Bearer $K"
curl -X POST $B/api/v1/topups -H "Authorization: Bearer $K" -H 'Idempotency-Key: 7f1c…' \
     -H 'Content-Type: application/json' -d '{"package_id": "prosearch_25"}' # → checkout_url
curl $B/api/v1/wallets -H "Authorization: Bearer $K"
curl "$B/api/v1/wallets/prosearch/ledger?limit=20" -H "Authorization: Bearer $K"
curl "$B/api/v1/usage?group_by=day&from=2026-11-01" -H "Authorization: Bearer $K"
curl $B/api/v1/topups/<id>/invoice -H "Authorization: Bearer $K"            # Paddle-PDF-Link (1 h gültig)
```

### Inferenz (curl)

```bash
curl $B/v1/chat/completions -H "Authorization: Bearer $K" -H 'Content-Type: application/json' -d '{
  "model": "gpt-oss-120b", "max_tokens": 512,
  "messages": [{"role": "user", "content": "Erkläre Reverse Charge in zwei Sätzen."}] }' -i
# Header: X-Request-Id, X-Credits-Remaining, X-RateLimit-Limit/-Remaining/-Reset

curl -N $B/v1/chat/completions -H "Authorization: Bearer $K" -H 'Content-Type: application/json' \
     -d '{"model": "gpt-oss-120b", "stream": true, "messages": [{"role": "user", "content": "Hallo"}]}'

curl $B/v1/embeddings -H "Authorization: Bearer $K" -H 'Content-Type: application/json' \
     -d '{"model": "Qwen3-Embedding-8B", "input": ["Erster Text", "Zweiter Text"]}'
```

### OpenAI Python SDK

```python
from openai import OpenAI

client = OpenAI(base_url="http://localhost:8010/v1", api_key="sk_live_...")

resp = client.chat.completions.create(
    model="gpt-oss-120b",
    max_tokens=512,
    messages=[{"role": "user", "content": "Nenne drei Vorteile von Embeddings."}],
)
print(resp.choices[0].message.content, resp.usage)

for chunk in client.chat.completions.create(
    model="gpt-oss-120b", stream=True, stream_options={"include_usage": True},
    messages=[{"role": "user", "content": "Zähle bis fünf."}],
):
    if chunk.choices and chunk.choices[0].delta.content:
        print(chunk.choices[0].delta.content, end="", flush=True)

emb = client.embeddings.create(model="Qwen3-Embedding-8B", input=["Hallo Welt", "Hello world"])
print(len(emb.data), len(emb.data[0].embedding))
```

### Admin-API

```bash
A=$ADMIN_API_TOKEN
curl -X POST $B/admin/v1/customers -H "Authorization: Bearer $A" -H 'Content-Type: application/json' \
     -d '{"email": "kunde@firma.de", "customer_type": "business", "name": "Erika", "company_name": "Firma AG"}'
curl -X POST $B/admin/v1/customers/<id>/adjustments -H "Authorization: Bearer $A" -H 'Idempotency-Key: adj-1' \
     -H 'Content-Type: application/json' -d '{"wallet": "prosearch", "amount": "5.00", "reason": "Kulanz Ticket #123"}'
curl -X POST $B/admin/v1/customers/<id>/suspend -H "Authorization: Bearer $A" -d '{"reason": "Missbrauch"}'
curl "$B/admin/v1/reports/margin?group_by=model&from=2026-11-01" -H "Authorization: Bearer $A"
```

## 7. Abrechnungslogik

- **Einheit:** Mikro-Credits (Integer, 1 € = 1.000.000 µC). Preise pro 1 Mio. Tokens ⇒ Preis pro Token in µC = Euro-Preis. Kosten pro Request = `round_half_up(prompt × Preis_in + completion × Preis_out)` (BCMath).
- **Reservierung:** Vor dem Upstream-Call werden die Maximalkosten reserviert (Input ≈ Zeichen/3, konservativ, + `max_tokens`; ohne Angabe wird `default_max_tokens` = 4096 erzwungen). Reicht das verfügbare Guthaben nicht → `402 insufficient_quota`. Atomar per `UPDATE … WHERE balance - reserved >= :x` – ohne Lock während des Upstream-Calls.
- **Settlement:** Abgerechnet wird das `usage`-Objekt der Upstream-Antwort. Verbrauch FIFO nach Kaufdatum über mehrere Guthaben-Posten (`lot_consumption`), Ledger-Eintrag + Usage-Record (inkl. Preis-Snapshot Einkauf/Verkauf) in derselben Transaktion; der Rest der Reservierung wird frei.
- **Streaming:** Upstream wird immer mit `stream_options.include_usage=true` angefragt; der Usage-Chunk wird nur weitergereicht, wenn der Kunde ihn selbst angefordert hat. **Fehlt die Usage oder bricht der Client ab**, werden die Output-Tokens aus dem gestreamten Text geschätzt (`ceil(Zeichen / 3)`, inkl. Reasoning-Text) und der Prompt mit der Reservierungsschätzung angesetzt; der Usage-Record wird mit `usage_estimated=true` markiert.
- **Keine Abrechnung** bei Upstream-429 (wird mit `Retry-After` durchgereicht), 4xx/5xx, Timeouts, Verbindungsfehlern und Stream-Abbrüchen durch den Upstream.
- **Unterdeckung:** Übersteigen die Ist-Kosten das Guthaben (zu niedrige Schätzung), wird der Fehlbetrag als negativer Saldo gebucht; weitere Requests sind dann gesperrt. Die nächste Aufladung gleicht ihn zuerst aus. Gleiches gilt für Chargebacks.
- **Ledger-Archiv:** Verbrauchsbuchungen (`usage`) bleiben 6 volle Monate einzeln in der DB (`app.archive.detail_months`). Danach sichert der Job `archive-ledger` sie samt `lot_consumption` und Usage-Record als `ledger-YYYY-MM.jsonl.gz` (mit SHA-256) in `LEDGER_ARCHIVE_DIR`, schreibt Monatssummen pro Wallet und Modell in `ledger_summary` und löscht die Einzelzeilen erst nach geprüftem Export. Aufladungen, Erstattungen, Rückbuchungen und Korrekturen bleiben einzeln. Die Lösch-Trigger erlauben das nur diesem Job. Buchungs-API, Dashboard und Margen-Report zeigen archivierte Monate als Summen (`usage_summary`). Archivdateien werden nach 24 Monaten gelöscht (`app.archive.file_retention_months`). **`LEDGER_ARCHIVE_DIR` muss ein dauerhaftes Verzeichnis sein**, das beim Deployment nicht geleert wird.
- **Kein Verfall:** Jede Aufladung ist ein eigener Posten und bleibt gültig, bis sie verbraucht ist. (Früher: 12 Monate; damals ausgebuchte Posten bleiben als `expiry` im Ledger sichtbar.)
- **Rate-Limits:** pro API-Key (Default 60/min) und global pro Modell (380/min, OVH-Limit 400/min pro Projekt und Modell wird von allen Kunden geteilt).

## 8. Benachrichtigungen & Kunden-Webhooks

- **80 %-Schwelle** (pro Kunde konfigurierbar): wenn Restguthaben ≤ 20 % des Saldos direkt nach der letzten Aufladung – genau einmal, Reset bei der nächsten Aufladung. Optional bei Saldo 0.
- Kanäle: E-Mail und optional Kunden-Webhook (`PUT /api/v1/notification-settings`, Secret wird einmalig angezeigt). Events: `wallet.threshold_reached`, `wallet.depleted`, `notification.test`.
- Signatur: `X-Bluebot-Signature: t=<unix>,v1=<hex>` mit `v1 = HMAC-SHA256(secret, "<t>.<raw body>")`. Retries mit Backoff (30 s … 16 min, 6 Versuche), private Netze werden blockiert (SSRF-Schutz).

```php
[$t, $v1] = sscanf($_SERVER['HTTP_X_BLUEBOT_SIGNATURE'], 't=%d,v1=%s');
$ok = abs(time() - $t) < 300 && hash_equals(hash_hmac('sha256', $t.'.'.file_get_contents('php://input'), $secret), $v1);
```

## 9. Tests & Qualität

```bash
composer test        # PHPUnit: unit, integration, functional, concurrency (MySQL-Testdatenbank nötig)
composer phpstan     # PHPStan Level 8
composer cs          # PHP-CS-Fixer (Dry-Run)
composer qa          # alles
```

Abgedeckt u. a.: Kostenberechnung inkl. Aufschlag und Rundung, Reservierung/Settlement/Release, FIFO über mehrere Posten, Unterdeckung, kein Verfall, 80 %-Logik inkl. Reset, Paddle-Signatur, Registrierung (Verify, abgelaufener Token, Einmal-Token, keine E-Mail-Enumeration, Rate-Limit, Wegwerf-Domains), Inferenz mit `MockHttpClient` (Erfolg, Streaming mit/ohne Usage anhand eines echten OVH-Streams, Upstream-429/5xx/Verbindungsfehler ohne Abrechnung, 402), Paddle (Checkout-Erzeugung, doppelter Webhook → eine Gutschrift, manipulierte Preise/Beträge, Refund/Chargeback, Rechnung, Idempotency-Key), Admin-API, Kontolöschung sowie ein **Concurrency-Test** mit 8 parallelen Prozessen gegen MySQL (überprüft per Mutationstest).

## 10. Betrieb / Produktion

- `APP_ENV=prod`, `composer install --no-dev -o`, `php bin/console cache:clear`, Migrationen ausführen.
- **Umstieg auf die ProSearch-Wallet:** Die drei `PADDLE_PROSEARCH_*`-Preise konfigurieren. API-Schreibzugriffe (inkl. Webhooks), Worker und Cronjobs stoppen, laufende Aufrufe beenden lassen und die Datenbank sichern. Die Wallet-Migration einmal mit einem MySQL-Benutzer ausführen, der Trigger und gespeicherte Prozeduren erstellen, ausführen und löschen darf. Erst danach API und Worker mit dem neuen Code starten. Die Migration ist nicht automatisch rückgängig zu machen. Die alten URLs `/wallets/text` und `/wallets/embedding` liefern dasselbe Guthaben; Auswertungen dürfen sie nicht addieren.
- Worker per Supervisor/systemd mit `--time-limit=3600 --memory-limit=256M` neu starten lassen.
- Redis (empfohlen bei hoher Last, Pflicht bei mehreren App-Servern): `REDIS_URL=redis://…` setzen (braucht `ext-redis` oder `predis/predis`), dann laufen die Rate-Limiter ohne DB-Schreibzugriffe pro Anfrage. Dazu `LOCK_DSN` auf denselben Wert. Ohne `REDIS_URL` liegen sie in `cache_items`, der tägliche `purge`-Job räumt abgelaufene Einträge auf. Nach dem Umstellen `cache_items` leeren.
- Streaming: Webserver-Buffering/Kompression für `text/event-stream` deaktivieren (Apache: siehe `public/.htaccess`; Nginx: `X-Accel-Buffering: no` wird gesetzt). PHP-Worker-Anzahl auf parallele Streams auslegen.
- Hinter Proxy/Load-Balancer `TRUSTED_PROXIES` setzen (Client-IP für Registrierungs-Limits).
- Logs: JSON (Monolog) mit `request_id`; Bearer-Tokens, `sk_live_…` und Paddle-Secrets werden maskiert. Prompt-/Antwortinhalte werden nie geloggt.
- Health: `GET /health` (DB, Cache), `GET /health?upstream=1` (zusätzlich OVH).
- CORS ist deaktiviert (keine Browser-Clients vorgesehen).

## 11. Datenschutz

- Prompt- und Antwortinhalte werden **nicht gespeichert**, nur Metadaten (Tokens, Kosten, Latenz, Status).
- Anfragen werden an **OVHcloud AI Endpoints (EU)** weitergegeben – in Datenschutzerklärung und AVV aufnehmen.
- Kontolöschung (`DELETE /api/v1/account`): personenbezogene Daten werden sofort entfernt, Ledger/Aufladungen/Usage bleiben pseudonymisiert (nur Kunden-ID) für die gesetzlichen Aufbewahrungsfristen. Aufbewahrung nicht abrechnungsrelevanter Usage-Records: `app.retention.usage_records_days`.

## 12. Rechtliche Hinweise (vor Go-live prüfen)

- Guthaben **verfällt nicht** – AGB, Preisseite und Website-Texte entsprechend anpassen (früher: 12 Monate).
- **Widerrufsrecht** für Privatkunden bei digitalen Leistungen sowie **Preisangaben** (Bruttopreise für B2C) mit Paddle als Merchant of Record abstimmen.
- Umgang mit Restguthaben bei Kontolöschung (derzeit: verfällt, Hinweis in der API-Antwort) in den AGB regeln.
