# Modèle de données comptable — Architecture MySQL (InnoDB)

## 1. Environnement et moteur de base de données

Le module comptable de **Hades-server** est conçu exclusivement pour **MySQL / MariaDB** via le pilote Laravel `mysql` (`pdo_mysql`).

| Paramètre | Valeur auditée |
| --- | --- |
| Serveur SQL | `10.4.32-MariaDB` (compatible protocole MySQL, `127.0.0.1:3306`) |
| Moteur de stockage | `InnoDB` (imposé explicitement sur toutes les tables comptables) |
| Jeu de caractères / Collation | `utf8mb4` / `utf8mb4_unicode_ci` |
| Mode SQL | `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION` |
| Contraintes `CHECK` | **Appliquées nativement** (erreur `SQLSTATE[23000] / 4025` en cas de violation) |
| Framework / Runtime | Laravel `13.49.0` / PHP `8.3.6` (64 bits) |
| Bases de données | `hades` (application), `hades_test` (suite PHPUnit MySQL) |

---

## 2. Politique stricte des types de données

- **Montants en XOF** : `BIGINT UNSIGNED` exclusivement (`entry_lines.debit`, `entry_lines.credit`). L'utilisation de `FLOAT`, `DOUBLE` ou `DECIMAL` est strictement interdite.
- **Identifiants** : `BIGINT UNSIGNED AUTO_INCREMENT` (cohérent avec `users.id`).
- **Dates d'exercice et d'écriture** : `DATE` (`fiscal_years.start_date`, `fiscal_years.end_date`, `entries.entry_date`).
- **Horodatages** : `DATETIME` (`created_at`, `updated_at`, `validated_at`, `closed_at`).
- **Piste d'audit** : `JSON` (`accounting_audit_logs.payload`).
- **Codes et libellés** : `VARCHAR`.
- **Statuts et types métier** : stockés en `VARCHAR(20)` contrôlés par contrainte `CHECK` en base et mappés vers des `enum` PHP typés côté application :
  - `App\Enums\EntryStatus` (`draft`, `validated`)
  - `App\Enums\FiscalYearStatus` (`open`, `closed`)
  - `App\Enums\AccountType` (`asset`, `liability`, `equity`, `revenue`, `expense`)
  - `App\Enums\JournalType` (`sales`, `purchases`, `bank`, `cash`, `general`)

---

## 3. Schéma relationnel des tables comptables (InnoDB)

Toutes les clés étrangères utilisent `ON DELETE RESTRICT ON UPDATE RESTRICT` afin d'empêcher toute suppression en cascade des données comptables historiques.

### 3.1 `companies`
- `id` `BIGINT UNSIGNED PRIMARY KEY`
- `code` `VARCHAR(32) NOT NULL UNIQUE`
- `name` `VARCHAR(255) NOT NULL`
- `currency` `VARCHAR(3) NOT NULL DEFAULT 'XOF'`
- `is_active` `TINYINT(1) NOT NULL DEFAULT 1`
- `created_at`, `updated_at` `DATETIME NULL`

### 3.2 `fiscal_years`
- `id` `BIGINT UNSIGNED PRIMARY KEY`
- `company_id` `BIGINT UNSIGNED NOT NULL` → FK `companies(id)`
- `code` `VARCHAR(32) NOT NULL`
- `label` `VARCHAR(150) NOT NULL`
- `start_date` `DATE NOT NULL`
- `end_date` `DATE NOT NULL`
- `status` `VARCHAR(20) NOT NULL DEFAULT 'open'`
- `closed_at` `DATETIME NULL`
- `closed_by` `BIGINT UNSIGNED NULL` → FK `users(id)`
- `created_at`, `updated_at` `DATETIME NULL`
- **Index** : `UNIQUE(company_id, code)`, `INDEX(company_id, start_date, end_date)`, `INDEX(company_id, status)`
- **Contraintes `CHECK`** :
  - `chk_fiscal_years_dates`: `start_date <= end_date`
  - `chk_fiscal_years_status`: `status IN ('open', 'closed')`

### 3.3 `accounts`
- `id` `BIGINT UNSIGNED PRIMARY KEY`
- `company_id` `BIGINT UNSIGNED NOT NULL` → FK `companies(id)`
- `code` `VARCHAR(32) NOT NULL`
- `name` `VARCHAR(255) NOT NULL`
- `type` `VARCHAR(20) NOT NULL`
- `is_active` `TINYINT(1) NOT NULL DEFAULT 1`
- `is_postable` `TINYINT(1) NOT NULL DEFAULT 1`
- `created_at`, `updated_at` `DATETIME NULL`
- **Index** : `UNIQUE(company_id, code)`, `INDEX(company_id, is_active, is_postable)`
- **Contrainte `CHECK`** : `chk_accounts_type`: `type IN ('asset', 'liability', 'equity', 'revenue', 'expense')`

### 3.4 `journals`
- `id` `BIGINT UNSIGNED PRIMARY KEY`
- `company_id` `BIGINT UNSIGNED NOT NULL` → FK `companies(id)`
- `code` `VARCHAR(16) NOT NULL`
- `name` `VARCHAR(150) NOT NULL`
- `type` `VARCHAR(20) NOT NULL DEFAULT 'general'`
- `is_active` `TINYINT(1) NOT NULL DEFAULT 1`
- `created_at`, `updated_at` `DATETIME NULL`
- **Index** : `UNIQUE(company_id, code)`, `INDEX(company_id, is_active)`
- **Contrainte `CHECK`** : `chk_journals_type`: `type IN ('sales', 'purchases', 'bank', 'cash', 'general')`

### 3.5 `entries`
- `id` `BIGINT UNSIGNED PRIMARY KEY`
- `company_id` `BIGINT UNSIGNED NOT NULL` → FK `companies(id)`
- `fiscal_year_id` `BIGINT UNSIGNED NOT NULL` → FK `fiscal_years(id)`
- `journal_id` `BIGINT UNSIGNED NOT NULL` → FK `journals(id)`
- `reference` `VARCHAR(64) NULL`
- `entry_date` `DATE NOT NULL`
- `description` `VARCHAR(255) NOT NULL`
- `status` `VARCHAR(20) NOT NULL DEFAULT 'draft'`
- `idempotency_key` `VARCHAR(128) NULL`
- `reversal_of_entry_id` `BIGINT UNSIGNED NULL` → FK `entries(id)`
- `validated_at` `DATETIME NULL`
- `validated_by` `BIGINT UNSIGNED NULL` → FK `users(id)`
- `created_by` `BIGINT UNSIGNED NULL` → FK `users(id)`
- `created_at`, `updated_at` `DATETIME NULL`
- **Index** :
  - `UNIQUE(company_id, idempotency_key)` (`uq_entries_company_idempotency`) : garantit l'idempotence par entreprise en base (les valeurs `NULL` multiples restent autorisées par MySQL).
  - `INDEX(company_id, fiscal_year_id, entry_date)`
  - `INDEX(company_id, status)`
  - `INDEX(journal_id, entry_date)`
  - `INDEX(reversal_of_entry_id)`
- **Contraintes `CHECK`** :
  - `chk_entries_status`: `status IN ('draft', 'validated')`
  - `chk_entries_validated_metadata`: métadonnées `validated_at` et `validated_by` obligatoirement nulles en `draft` et obligatoirement renseignées en `validated`.

### 3.6 `entry_lines`
- `id` `BIGINT UNSIGNED PRIMARY KEY`
- `entry_id` `BIGINT UNSIGNED NOT NULL` → FK `entries(id)`
- `account_id` `BIGINT UNSIGNED NOT NULL` → FK `accounts(id)`
- `line_number` `INT UNSIGNED NOT NULL`
- `description` `VARCHAR(255) NULL`
- `debit` `BIGINT UNSIGNED NOT NULL DEFAULT 0`
- `credit` `BIGINT UNSIGNED NOT NULL DEFAULT 0`
- `created_at`, `updated_at` `DATETIME NULL`
- **Index** : `UNIQUE(entry_id, line_number)`, `INDEX(entry_id)`, `INDEX(account_id)`
- **Contraintes `CHECK`** :
  - `chk_entry_lines_debit_non_negative`: `debit >= 0`
  - `chk_entry_lines_credit_non_negative`: `credit >= 0`
  - `chk_entry_lines_exclusive_positive`: `(debit > 0 AND credit = 0) OR (credit > 0 AND debit = 0)`

### 3.7 `accounting_audit_logs`
- `id` `BIGINT UNSIGNED PRIMARY KEY`
- `company_id` `BIGINT UNSIGNED NOT NULL` → FK `companies(id)`
- `entry_id` `BIGINT UNSIGNED NULL` → FK `entries(id)`
- `user_id` `BIGINT UNSIGNED NULL` → FK `users(id)`
- `action` `VARCHAR(64) NOT NULL`
- `payload` `JSON NOT NULL`
- `created_at` `DATETIME NOT NULL`
- **Index** : `INDEX(company_id, created_at)`, `INDEX(entry_id)`

---

## 4. Validation transactionnelle et équilibre comptable

La validation d'une écriture est orchestrée par `App\Services\Accounting\AccountingEntryService::validateEntry()` dans une transaction InnoDB :

1. Démarrage d'une transaction SQL (`DB::transaction`).
2. Verrouillage exclusif de l'écriture (`SELECT ... FOR UPDATE`).
3. Vérification du statut `draft`.
4. Verrouillage (`FOR UPDATE`) et comptage des lignes (`>= 2`).
5. Verrouillage et vérification de validité de tous les comptes (`is_active = 1`, `is_postable = 1`).
6. Vérification de l'appartenance de chaque compte à `entry.company_id`.
7. Verrouillage de l'exercice comptable et du journal : exercice `open`, `entry_date` comprise dans `[start_date, end_date]`, journal actif appartenant à la même entreprise.
8. Agrégation SQL entière 64 bits sans flottants : `CAST(COALESCE(SUM(debit), 0) AS UNSIGNED)` et `CAST(COALESCE(SUM(credit), 0) AS UNSIGNED)`.
9. Vérification d'égalité exacte entre débit total et crédit total (comparaison entière exacte, zéro conversion `float`).
10. Vérification que le total est strictement supérieur à `0`.
11. Transition vers le statut `validated` via la garde interne `Entry::withinValidationService()` (toute modification directe du statut via Eloquent hors service est bloquée).
12. Enregistrement de `validated_at` et `validated_by`.
13. Écriture d'une entrée immuable dans `accounting_audit_logs` (payload JSON).
14. Validation (`COMMIT`) de la transaction, ou `ROLLBACK` intégral en cas d'erreur.

---

## 5. Triggers MySQL implémentés

Les 15 triggers sont créés dans `database/migrations/2026_12_29_182203_create_accounting_mysql_triggers.php`, chacun via un appel distinct à `DB::unprepared()` (sans directive client `DELIMITER`, compatible `pdo_mysql`) et supprimés proprement dans `down()`.

| Table | Trigger | Rôle |
| --- | --- | --- |
| `entries` | `trg_entries_before_insert` | Impose le statut initial `draft`, vérifie l'entreprise de l'exercice, du journal et de l'écriture contre-passée (qui doit être `validated`). |
| `entries` | `trg_entries_before_update` | Interdit toute modification (y compris changement de statut) d'une écriture `validated`. Lors d'une transition `draft -> validated`, revérifie en SQL l'exercice ouvert, la date, le journal, `>= 2` lignes, l'équilibre débit/crédit > 0 et l'appartenance/validité des comptes. |
| `entries` | `trg_entries_before_delete` | Interdit la suppression d'une écriture `validated`. |
| `entry_lines` | `trg_entry_lines_before_insert` | Interdit l'ajout de lignes à une écriture `validated` et vérifie l'exclusivité débit/crédit > 0. |
| `entry_lines` | `trg_entry_lines_before_update` | Interdit la modification ou le déplacement de lignes liées à une écriture `validated`. |
| `entry_lines` | `trg_entry_lines_before_delete` | Interdit la suppression de lignes d'une écriture `validated`. |
| `fiscal_years` | `trg_fiscal_years_before_insert` | Vérifie `start_date <= end_date` et interdit le chevauchement d'exercices pour une même entreprise. |
| `fiscal_years` | `trg_fiscal_years_before_update` | Interdit la réouverture d'un exercice clos, le chevauchement, ou la réduction de période excluant des écritures validées. |
| `fiscal_years` | `trg_fiscal_years_before_delete` | Interdit la suppression d'un exercice contenant des écritures validées. |
| `accounts` | `trg_accounts_before_update` | Interdit la modification de `company_id`, `code` ou `type` d'un compte référencé par des écritures validées. |
| `accounts` | `trg_accounts_before_delete` | Interdit la suppression d'un compte référencé par des écritures validées. |
| `journals` | `trg_journals_before_update` | Interdit la modification de `company_id` ou `code` d'un journal référencé par des écritures validées. |
| `journals` | `trg_journals_before_delete` | Interdit la suppression d'un journal référencé par des écritures validées. |
| `accounting_audit_logs` | `trg_accounting_audit_logs_before_update` | Rend la piste d'audit strictement append-only (interdit `UPDATE`). |
| `accounting_audit_logs` | `trg_accounting_audit_logs_before_delete` | Rend la piste d'audit strictement append-only (interdit `DELETE`). |

---

## 6. Correction par contre-passation et exercices comptables

- **Contre-passation (`AccountingEntryService::reverseEntry`)** : crée une nouvelle écriture liée via `reversal_of_entry_id` avec des lignes aux débits et crédits inversés dans un exercice ouvert, sans jamais modifier l'écriture validée d'origine.
- **Exercices comptables (`FiscalYearService`)** : la création d'exercice verrouille la ligne `companies` parente via `SELECT ... FOR UPDATE` afin de sérialiser les créations concurrentes et empêcher toute course au chevauchement, en complément des triggers MySQL.

---

## 7. Vérification et tests MySQL

Les tests s'exécutent contre la base MySQL dédiée `hades_test` (configurée dans `phpunit.xml`) :

- `tests/Feature/AccountingEntryMySqlTest.php` : moteur InnoDB, types `BIGINT UNSIGNED`, équilibre/déséquilibre, écriture sans lignes, immutabilité Eloquent & SQL des écritures et lignes validées, blocage de validation directe, idempotence par entreprise, exercice clos, date hors exercice, compte d'une autre entreprise, contre-passation, contraintes `CHECK`, protections indirectes (comptes, journaux, exercices, audit).
- `tests/Feature/AccountingConcurrencyMySqlTest.php` : validation concurrente multi-processus sur une même écriture brouillon avec contention réelle sur le verrou InnoDB `SELECT ... FOR UPDATE`.
