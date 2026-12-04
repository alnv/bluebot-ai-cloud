# Plan: DB-Optimierung für hohe Last

Stand: 04.12.2026 · Status: **Schritte 1–5 umgesetzt** (noch nicht committet/deployt), 6 offen

Ziel: 1 Mio.+ Inferenz-Aufrufe (pro Tag) mit weniger Schreiblast und weniger Speicher pro Aufruf.

## Ausgangslage (gemessen)

Gemessen lokal (MySQL 5.7.44, InnoDB) mit 100.000 realistischen Zeilen pro Tabelle:

| Tabelle | Bytes/Aufruf (Daten + Indizes) |
|---|---|
| `usage_record` | ~770 B |
| `ledger_entry` | ~760 B |
| `lot_consumption` | ~365 B (pro verbrauchtem Lot) |
| **Summe pro bezahltem Aufruf** | **~1,9 KB** |

Hochrechnung inkl. ~30 % Puffer: 1 Mio./Monat → ~2,5 GB/Monat · 1 Mio./Tag → ~75 GB/Monat, ~900 GB/Jahr.
`usage_record` mit Ledger-Bezug, `ledger_entry` und `lot_consumption` werden nie gelöscht → lineares, unbegrenztes Wachstum.

Schreibvorgänge pro bezahltem Aufruf heute: Rate-Limiter (2× `cache_items`), `reserve` (wallet + reservation), `settle` (reservation, wallet, credit_lot, ledger_entry, lot_consumption, usage_record), dazu `messenger_messages` für `CheckWalletThreshold` + Worker-Abholung.

Ziel nach Schritt 1–4: **~1,2 KB/Aufruf**, ~40 % weniger Schreibvorgänge.

---

## Schritt 1 – `CheckWalletThreshold` nur bei Bedarf senden ✅

> **Umgesetzt:** `WalletService::settle()` sperrt die Wallet mit den Benachrichtigungs-Spalten und schickt die Nachricht nur, wenn `ThresholdPolicy` eine Benachrichtigung für möglich hält. Die Kundeneinstellungen kommen über `ApiKeyUser` → `UsageData`. Fehlen sie (Aufrufe außerhalb der API), liest `settle()` sie ohne Sperre aus `customer`. Test: `WalletServiceTest::testThresholdCheckIsOnlyQueuedWhenANotificationCanBeDue`.

**Problem:** [WalletService.php:176](src/Service/Wallet/WalletService.php) dispatcht bei *jedem* bezahlten Aufruf eine Nachricht → 1 INSERT in `messenger_messages` + Worker-Abholung + `checkWallet()`-Query, obwohl fast nie eine Benachrichtigung fällig ist.

**Umsetzung:**
- In `settle()` den Wallet-Lock erweitern: `SELECT id, balance, reserved, balance_after_last_topup, threshold_notified_at, zero_notified_at FROM wallet … FOR UPDATE`.
- Kundeneinstellungen `notification_threshold_percent` und `notify_on_zero` liefert schon die Auth-Query ([ApiKeyAuthenticator](src/Security/ApiKeyAuthenticator.php) joint `customer`) → in `ApiKeyUser` aufnehmen und über `ProxyContext`/`UsageData` bis `settle()` durchreichen. **Nicht** `customer` per `FOR UPDATE` mitsperren.
- Nach der Transaktion nur dispatchen, wenn `ThresholdPolicy::shouldNotifyThreshold(...)` oder `shouldNotifyZero(...)` mit `balanceAfter` true ist. `NotificationService::checkWallet()` bleibt unverändert die maßgebliche Prüfung (inkl. `claim()`), der Vorfilter spart nur die unnötigen Nachrichten.
- Grenzfall: Kunde ändert Schwelle während Requests laufen → schlimmstenfalls einen Aufruf verspätet; der nächste Aufruf greift. Akzeptabel.

**Tests:** `ThresholdPolicyTest` reicht für die Logik; in `WalletServiceTest` prüfen, dass oberhalb der Schwelle keine Nachricht im In-Memory-Transport landet und beim Unterschreiten genau eine.

**Aufwand:** klein · **Effekt:** ~1 INSERT + 1 DELETE + 1 SELECT weniger pro Aufruf.

---

## Schritt 2 – Rate-Limiter und Locks auf Redis ✅ (Code), Betrieb offen

> **Umgesetzt:** Umschaltbar über `REDIS_URL` (`App\Infrastructure\Cache\RateLimiterCacheFactory`, Service `app.rate_limiter.cache`). Leer = wie bisher Datenbank. Der tägliche `purge`-Job räumt jetzt `cache_items` auf. **Offen im Betrieb:** Redis bereitstellen, `ext-redis` (oder `composer require predis/predis`) installieren, `REDIS_URL` und `LOCK_DSN` setzen, `cache_items` leeren.

**Problem:** [cache.yaml](config/packages/cache.yaml) nutzt `cache.adapter.doctrine_dbal` → jede Anfrage liest/schreibt 2 Zeilen in `cache_items`, immer dieselben Keys pro API-Key/Modell (Row-Lock-Hotspot). Abgelaufene Einträge bleiben liegen, bis `prune()` läuft. `LOCK_DSN=flock` funktioniert nur auf einem Node.

**Umsetzung:**
- Redis 7 bereitstellen, `REDIS_URL` in `.env.example` ergänzen, `ext-redis` oder `predis/predis` in `composer.json`.
- `cache.rate_limiter`: `adapter: cache.adapter.redis`, `provider: '%env(REDIS_URL)%'` (Kommentar steht schon in der Datei).
- `LOCK_DSN=%env(REDIS_URL)%` für Produktion.
- Test-Config bleibt Filesystem.
- Fallback ohne Redis: täglichen `cache.rate_limiter`-Prune in `MainSchedule` aufnehmen (`bin/console cache:pool:prune`).
- Nach Umstellung `cache_items` leeren.

**Aufwand:** klein (plus Betrieb von Redis) · **Effekt:** 2 DB-Schreibvorgänge weniger pro Aufruf, kein Hotspot.

---

## Schritt 3 – `usage_record` komprimieren ✅

> **Umgesetzt** in Migration `Version20261204100000` (zusammen mit Schritt 4). Ist `innodb_file_per_table` aus, bleibt die Tabelle unkomprimiert, und die Migration gibt eine Warnung aus.

**Messung:** `ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=8` → **770 B → 364 B (−53 %)**.

**Umsetzung:**
- Neue Migration: `ALTER TABLE usage_record ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=8`.
- Voraussetzung: `innodb_file_per_table=1` (lokal gesetzt, in Prod prüfen).
- Läuft als Table-Rebuild → bei großer Tabelle im Wartungsfenster oder mit `pt-online-schema-change`/`gh-ost`.
- Optional ebenfalls für `ledger_entry` testen. Achtung: Rebuild von `ledger_entry` berührt die Immutability-Trigger nicht (ALTER ist kein UPDATE), trotzdem vorher Backup.
- CPU-Last nach Umstellung beobachten.

**Aufwand:** klein · **Effekt:** ~400 B/Aufruf weniger.

---

## Schritt 4 – Redundante Indizes entfernen ✅

> **Umgesetzt** in Migration `Version20261204100000`. Doctrine braucht keinen Listener: `doctrine:schema:update --dump-sql` bleibt danach ohne Index-Änderungen, weil DBAL den impliziten FK-Index auf beiden Seiten des Vergleichs gleich ergänzt.

**Problem:** Doctrine legt für jede `ManyToOne` einen Einzelindex auf die FK-Spalte an, obwohl ein zusammengesetzter Index mit derselben führenden Spalte existiert:

| Tabelle | redundant | abgedeckt durch |
|---|---|---|
| `ledger_entry` | `IDX_64272A69712520F3 (wallet_id)` | `idx_ledger_wallet_created (wallet_id, created_at, id)` |
| `credit_lot` | `IDX_A4FA0D1F712520F3 (wallet_id)` | `idx_lot_wallet_expiry (wallet_id, …)` |
| `reservation` | `IDX_42C84955712520F3 (wallet_id)` | `idx_reservation_wallet (wallet_id, status)` |
| `topup` | `IDX_FF89C2989395C3F3 (customer_id)` | `idx_topup_customer_created (customer_id, created_at)` |
| `wallet` | `IDX_7C68921F9395C3F3 (customer_id)` | `uniq_wallet_customer_type (customer_id, type)` |

**Messung:** `ledger_entry` 760 B → 628 B (−17 %).

**Umsetzung:**
- Zuerst prüfen, ob Doctrine ORM 3 / DBAL 4 den Einzelindex weglässt, wenn ein Index mit führender FK-Spalte deklariert ist (`doctrine:migrations:diff` nach dem Entfernen). Falls Doctrine ihn wieder erzeugt: per `schema_filter` bzw. Event-Listener auf `postGenerateSchemaTable` entfernen, damit `diff` stabil leer bleibt.
- Migration mit `DROP INDEX`; MySQL akzeptiert den zusammengesetzten Index für die FKs.
- `bin/console doctrine:schema:validate` muss grün bleiben.

**Aufwand:** mittel (wegen Doctrine-Mapping) · **Effekt:** ~130 B/Aufruf weniger, schnellere Inserts.

---

## Später / bei Bedarf

### Schritt 5 – Ledger monatlich zusammenfassen und archivieren ✅

> **Umgesetzt:** `App\Service\Ledger\LedgerArchiver` (Jobs `archive-ledger`, `purge-ledger-archive`, Scheduler am 2. des Monats 04:00/04:30 UTC), Migration `Version20261204110000` (Tabellen `ledger_summary`, `ledger_archive`, geschützte Lösch-Trigger), Lesehilfe `ArchivedUsage` für Dashboard, Buchungs-API (`usage_summary`), `GET /api/v1/usage?group_by=model` und Margen-Report (month/model). Tests: `LedgerArchiverTest`.
> Abweichungen vom Entwurf:
> - **Zusätzlicher Index** `idx_usage_ledger_entry` auf `usage_record.ledger_entry_id`: `usage_record` hat keinen FK zum Ledger, ohne Index müsste der Job die Tabelle pro Batch durchsuchen.
> - **ID einer Summenzeile** = ID der neuesten archivierten Buchung darin. So bleibt die Cursor-Sortierung der Buchungs-API ohne Zeitstempel-Tricks erhalten.
> - **Einzelauswertungen** (`/api/v1/usage` ohne `group_by`, `group_by=day|api_key`, Margen-Report pro Tag) zeigen nur den Detailzeitraum. Die Summen gibt es nur pro Monat und Modell.
> - **Die Rückfrage an den Steuerberater** zur Löschung nach 24 Monaten ist weiter offen. Bis dahin `app.archive.file_retention_months` hochsetzen oder den Job `purge-ledger-archive` nicht laufen lassen.

**Ziel:** Die aktive DB hält Verbrauchsbuchungen nur noch für die letzten N Monate im Detail. Ältere Monate stehen als Summen in der DB, die Einzelzeilen als komprimierte Archivdatei, die nach 24 Monaten automatisch gelöscht wird. Die DB hört damit auf, unbegrenzt zu wachsen.

**Rechtlicher Rahmen (vorher mit Steuerberater klären):**
- Einzelbuchungen sind Buchhaltungsdaten (§ 147 AO, GoBD, je nach Art 8–10 Jahre aufzubewahren). Deshalb: zusammenfassen **und** archivieren, nicht nur zusammenfassen. Erst nach geprüftem Export löschen.
- Frage an den Steuerberater: „Reichen monatliche Summen des verbrauchten Prepaid-Guthabens pro Kunde als Aufzeichnung, wenn Paddle Merchant of Record ist?“ Davon hängt ab, ob die Archivdateien nach 24 Monaten gelöscht werden dürfen. Die Summen selbst werden nie gelöscht.

**Nur Verbrauchsbuchungen (`type = 'usage'`):**
- Sie machen fast alle Zeilen aus (eine pro Anfrage). Aufladungen, Erstattungen, Rückbuchungen und Korrekturen sind wenige und bleiben einzeln. Das ist auch nötig: Die Paddle-Verarbeitung prüft einzelne `ledger_entry`-Zeilen gegen Doppelbuchungen ([PaddleEventProcessor.php:164](src/Service/Billing/PaddleEventProcessor.php)).
- `lot_consumption` wird in der App nirgends gelesen (nur Nachvollziehbarkeit). `ledger_entry` wird gelesen von der Buchungs-API (Kunden), der Paddle-Prüfung und dem Dashboard (Gutschriften). Betroffen ist nur die Buchungs-API.

**Ablauf**

| Schritt | Was passiert |
|---|---|
| Monatlicher Job `archive-ledger` (z. B. am 2. um 04:00 UTC) | Für jeden Monat, der älter als N Monate ist (Default 6, wegen Rückbuchungsfristen; 3 möglich): Einzelzeilen exportieren, Summen schreiben, Einzelzeilen löschen. |
| Export | `ledger_entry` (usage), zugehörige `lot_consumption` und abgerechnete `usage_record` (`ledger_entry_id IS NOT NULL`) als `ledger-YYYY-MM.jsonl.gz`, dazu SHA-256-Prüfsumme. Ablage: `LEDGER_ARCHIVE_DIR` (Default `var/archive/ledger`, außerhalb von `public/`; auf dem Server ein persistentes Verzeichnis oder S3). |
| Summen | Neue Tabelle `ledger_summary` je Monat × Wallet × Modell: Anzahl Buchungen, Betrag, Tokens (In/Out), Umsatz (`cost`), OVH-Kosten (`upstream_cost`), Saldo am Monatsende (`balance_after` der letzten Buchung des Monats). Unique `(period_start, wallet_id, model)`. Bleibt dauerhaft. |
| Löschen | Erst nach geprüftem Export (Datei neu lesen, Zeilenzahl und Prüfsumme vergleichen). In Batches (z. B. 2.000), pro Wallet bzw. Kunde über die vorhandenen Indizes `idx_ledger_wallet_created` und `idx_usage_customer_created`. Reihenfolge: `usage_record` → `lot_consumption` → `ledger_entry`. |
| Jährlich | Keine eigene Verdichtung: 12 Monatszeilen pro Wallet und Modell sind vernachlässigbar, Jahressummen per `GROUP BY`. |
| Cronjob `purge-ledger-archive` (monatlich, z. B. am 2. um 04:30 UTC) | Archivdateien löschen, deren Monat älter als **24 Monate** ist. `ledger_summary` bleibt. |

**Technische Details**
- **Statustabelle `ledger_archive`** (ein Eintrag pro Monat): `period_start`, `status` (`exported` → `done`), `file`, `sha256`, Zeilenzahlen, `exported_at`, `completed_at`, `file_deleted_at`. Macht den Job wiederanlauffähig: Export und Summen werden in einer Transaktion als `exported` festgeschrieben, danach wird in Batches gelöscht, am Ende `done`. Bricht der Job ab, löscht der nächste Lauf weiter, ohne die Summen neu zu berechnen.
- **Löschsperre gezielt öffnen:** Die Trigger `ledger_entry_no_delete` und `lot_consumption_no_delete` erlauben DELETE nur, wenn (a) die Session-Variable `@ledger_archive_connection = CONNECTION_ID()` gesetzt ist, (b) es eine `usage`-Buchung ist und (c) ihr Monat in `ledger_archive` mit Status `exported`/`done` steht. UPDATE bleibt immer gesperrt. Gleiches Muster wie in der Wallet-Merge-Migration (`Version20261201095441`). Die Migration braucht Trigger-Rechte. Die Namen der Trigger bleiben gleich (der Test `ProsearchWalletMigrationTest` prüft sie).
- **Dashboard:** Für archivierte Monate liest es `ledger_summary`, für alle anderen `usage_record`. Grenze ist der erste nicht archivierte Monat, damit nichts doppelt gezählt wird, auch während ein Löschlauf noch läuft. Archivierte Monate werden ganz einbezogen, wenn sie sich mit dem gewählten Zeitraum überschneiden. Das im Dashboard als Fußnote vermerken.
- **Buchungs-API für Kunden:** Für archivierte Monate eine Summenzeile pro Monat und Modell statt einzelner Buchungen (`type: usage_summary`). Kunden brauchen die alten Einzelbuchungen laut Entscheidung nicht.
- **Ebenfalls auf Summen umstellen oder dokumentieren:** `GET /api/v1/usage` (Kunden-Auswertung) und `GET /admin/v1/reports/margin` lesen `usage_record`, dort fehlen archivierte Monate sonst.
- **Saldo:** `balance_after` bleibt richtig, weil jede Summenzeile den Saldo am Monatsende führt. Wallet und Guthaben-Posten (`credit_lot.remaining_amount`) sind nicht betroffen.
- **Konfiguration** in `app.yaml`: `app.archive.detail_months: 6`, `app.archive.file_retention_months: 24`, `app.archive.batch_size: 2000`, Verzeichnis über `LEDGER_ARCHIVE_DIR`.

**Tests**
- Buchungen eines alten Monats: Nach `archive-ledger` gibt es eine Summenzeile mit richtigen Werten, die Datei enthält alle Zeilen und die Prüfsumme passt. Die Einzelzeilen sind gelöscht, Aufladungen bleiben, `assertWalletConsistent` passt.
- Ein zweiter Lauf ändert nichts (idempotent). Ein Abbruch mitten im Löschen läuft beim nächsten Mal sauber weiter.
- Ein direktes `DELETE` ohne Session-Variable oder auf Nicht-`usage`-Buchungen scheitert weiterhin am Trigger.
- `purge-ledger-archive` 24 Monate später: Die Datei ist weg, `file_deleted_at` ist gesetzt, die Summen bleiben.
- Das Dashboard zeigt für archivierte Monate dieselben Summen wie vorher.

**Effekt:** Heute fallen pro Anfrage dauerhaft ~1,9 KB an. Danach bleiben pro Kunde und Monat nur eine Handvoll Summenzeilen, egal ob 1.000 oder 1 Mio. Anfragen.

**Aufwand:** 1–2 Tage, eigener Commit.

*Alternative (nicht gewählt):* Range-Partitionierung von `usage_record` nach Monat mit `DROP PARTITION`. Erfordert PK `(id, created_at)` und löst das Ledger-Wachstum nicht.

### Schritt 6 – UUIDs als `BINARY(16)`
- `CHAR(36)` → `BINARY(16)` (Doctrine-Typ `uuid` von `symfony/uid`) für alle IDs. Ca. −30 % bei allen Indizes.
- Großer Umbau: alle Entities, alle Raw-SQL-Queries in `WalletService`/`BillingQueries`/`NotificationService`, Trigger, Datenmigration. Erst angehen, wenn Speicher wirklich knapp wird.

### Wallet-Hotspot beobachten
- Alle Anfragen eines Kunden serialisieren auf der `wallet`-Zeile (`reserve`, `settle`). Bei einem Großkunden mit vielen parallelen Streams: `innodb_row_lock_waits` / Lock-Timeouts überwachen. Gegenmittel erst bei Bedarf (z. B. das offene Concurrency-Limit pro Kunde aus ARCHITEKTUR.md §0).

---

## Voraussetzungen / Betrieb
- **MySQL-Version:** lokal 5.7.44 (EOL seit 10/2023), Ziel laut ARCHITEKTUR.md MySQL 8 – Prod vor Schritt 3/5 auf 8.x bringen.
- Vor jeder Migration Backup; Schritte 3 und 4 sind Table-Rebuilds.
- Nach Umsetzung Messung wiederholen (100k synthetische Zeilen, `information_schema.tables`) und Lasttest mit realistischem Mix (Streaming, mehrere Kunden, ein Großkunde mit hoher Parallelität).

## Reihenfolge
1 → 2 → 3 → 4 umgesetzt (Commit steht aus). 5 (Ledger-Archiv) umgesetzt; vor dem ersten Löschen von Archivdateien die Rückfrage beim Steuerberater klären. 6 nur bei Bedarf.
