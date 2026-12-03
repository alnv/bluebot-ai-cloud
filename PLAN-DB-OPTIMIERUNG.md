# Plan: DB-Optimierung für hohe Last

Stand: 03.12.2026 · Status: **offen, noch nicht umgesetzt**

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

## Schritt 1 – `CheckWalletThreshold` nur bei Bedarf senden

**Problem:** [WalletService.php:176](src/Service/Wallet/WalletService.php) dispatcht bei *jedem* bezahlten Aufruf eine Nachricht → 1 INSERT in `messenger_messages` + Worker-Abholung + `checkWallet()`-Query, obwohl fast nie eine Benachrichtigung fällig ist.

**Umsetzung:**
- In `settle()` den Wallet-Lock erweitern: `SELECT id, balance, reserved, balance_after_last_topup, threshold_notified_at, zero_notified_at FROM wallet … FOR UPDATE`.
- Kundeneinstellungen `notification_threshold_percent` und `notify_on_zero` liefert schon die Auth-Query ([ApiKeyAuthenticator](src/Security/ApiKeyAuthenticator.php) joint `customer`) → in `ApiKeyUser` aufnehmen und über `ProxyContext`/`UsageData` bis `settle()` durchreichen. **Nicht** `customer` per `FOR UPDATE` mitsperren.
- Nach der Transaktion nur dispatchen, wenn `ThresholdPolicy::shouldNotifyThreshold(...)` oder `shouldNotifyZero(...)` mit `balanceAfter` true ist. `NotificationService::checkWallet()` bleibt unverändert die maßgebliche Prüfung (inkl. `claim()`), der Vorfilter spart nur die unnötigen Nachrichten.
- Grenzfall: Kunde ändert Schwelle während Requests laufen → schlimmstenfalls einen Aufruf verspätet; der nächste Aufruf greift. Akzeptabel.

**Tests:** `ThresholdPolicyTest` reicht für die Logik; in `WalletServiceTest` prüfen, dass oberhalb der Schwelle keine Nachricht im In-Memory-Transport landet und beim Unterschreiten genau eine.

**Aufwand:** klein · **Effekt:** ~1 INSERT + 1 DELETE + 1 SELECT weniger pro Aufruf.

---

## Schritt 2 – Rate-Limiter und Locks auf Redis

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

## Schritt 3 – `usage_record` komprimieren

**Messung:** `ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=8` → **770 B → 364 B (−53 %)**.

**Umsetzung:**
- Neue Migration: `ALTER TABLE usage_record ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=8`.
- Voraussetzung: `innodb_file_per_table=1` (lokal gesetzt, in Prod prüfen).
- Läuft als Table-Rebuild → bei großer Tabelle im Wartungsfenster oder mit `pt-online-schema-change`/`gh-ost`.
- Optional ebenfalls für `ledger_entry` testen. Achtung: Rebuild von `ledger_entry` berührt die Immutability-Trigger nicht (ALTER ist kein UPDATE), trotzdem vorher Backup.
- CPU-Last nach Umstellung beobachten.

**Aufwand:** klein · **Effekt:** ~400 B/Aufruf weniger.

---

## Schritt 4 – Redundante Indizes entfernen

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

### Schritt 5 – Partitionierung und Archivierung von `usage_record`
- Range-Partitionierung nach `created_at` (monatlich). Einschränkung MySQL: Partitionierte Tabellen dürfen keine Fremdschlüssel haben und der Partitionsschlüssel muss Teil jedes Unique-Keys/PK sein → PK auf `(id, created_at)` ändern; `usage_record` hat aktuell keine FKs, passt.
- Alte Partitionen exportieren (z. B. S3) und per `DROP PARTITION` entfernen. Vorher klären, wie lange `usage_record` mit Ledger-Bezug aufbewahrt werden muss (das Ledger selbst ist der Buchungsbeleg und bleibt).
- `ledger_entry`/`lot_consumption` sind per Trigger unveränderlich → Archivierung dort nur mit eigenem, bewusst entworfenem Prozess.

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
1 → 2 → 3 → 4 jeweils als eigener Commit; 5 und 6 nur bei Bedarf.
