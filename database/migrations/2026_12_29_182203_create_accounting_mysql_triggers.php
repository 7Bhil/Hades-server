<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->dropTriggers();

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_fiscal_years_before_insert`
BEFORE INSERT ON `fiscal_years`
FOR EACH ROW
BEGIN
    DECLARE overlap_count BIGINT UNSIGNED DEFAULT 0;

    IF NEW.start_date > NEW.end_date THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Fiscal year start_date must be less than or equal to end_date.';
    END IF;

    SELECT COUNT(*) INTO overlap_count
    FROM `fiscal_years`
    WHERE `company_id` = NEW.company_id
      AND `start_date` <= NEW.end_date
      AND `end_date` >= NEW.start_date;

    IF overlap_count > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Fiscal year dates overlap with an existing fiscal year for this company.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_fiscal_years_before_update`
BEFORE UPDATE ON `fiscal_years`
FOR EACH ROW
BEGIN
    DECLARE overlap_count BIGINT UNSIGNED DEFAULT 0;
    DECLARE validated_count BIGINT UNSIGNED DEFAULT 0;
    DECLARE out_of_range_count BIGINT UNSIGNED DEFAULT 0;

    IF NEW.start_date > NEW.end_date THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Fiscal year start_date must be less than or equal to end_date.';
    END IF;

    IF OLD.status = 'closed' AND (
        NEW.status <> 'closed'
        OR NEW.company_id <> OLD.company_id
        OR NEW.start_date <> OLD.start_date
        OR NEW.end_date <> OLD.end_date
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Closed fiscal years cannot be reopened or have their period modified.';
    END IF;

    SELECT COUNT(*) INTO overlap_count
    FROM `fiscal_years`
    WHERE `company_id` = NEW.company_id
      AND `id` <> NEW.id
      AND `start_date` <= NEW.end_date
      AND `end_date` >= NEW.start_date;

    IF overlap_count > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Fiscal year dates overlap with an existing fiscal year for this company.';
    END IF;

    SELECT COUNT(*) INTO validated_count
    FROM `entries`
    WHERE `fiscal_year_id` = OLD.id
      AND `status` = 'validated';

    IF validated_count > 0 THEN
        IF NEW.company_id <> OLD.company_id THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Cannot change company_id of a fiscal year with validated entries.';
        END IF;

        SELECT COUNT(*) INTO out_of_range_count
        FROM `entries`
        WHERE `fiscal_year_id` = OLD.id
          AND `status` = 'validated'
          AND (`entry_date` < NEW.start_date OR `entry_date` > NEW.end_date);

        IF out_of_range_count > 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Cannot modify fiscal year dates to exclude validated entries.';
        END IF;
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_fiscal_years_before_delete`
BEFORE DELETE ON `fiscal_years`
FOR EACH ROW
BEGIN
    DECLARE validated_count BIGINT UNSIGNED DEFAULT 0;

    SELECT COUNT(*) INTO validated_count
    FROM `entries`
    WHERE `fiscal_year_id` = OLD.id
      AND `status` = 'validated';

    IF validated_count > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Cannot delete a fiscal year that contains validated entries.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_accounts_before_update`
BEFORE UPDATE ON `accounts`
FOR EACH ROW
BEGIN
    DECLARE validated_line_count BIGINT UNSIGNED DEFAULT 0;

    IF NEW.company_id <> OLD.company_id
       OR NEW.code <> OLD.code
       OR NEW.type <> OLD.type THEN
        SELECT COUNT(*) INTO validated_line_count
        FROM `entry_lines` el
        INNER JOIN `entries` e ON e.id = el.entry_id
        WHERE el.account_id = OLD.id
          AND e.status = 'validated';

        IF validated_line_count > 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Cannot modify company, code, or type of an account referenced by validated entries.';
        END IF;
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_accounts_before_delete`
BEFORE DELETE ON `accounts`
FOR EACH ROW
BEGIN
    DECLARE validated_line_count BIGINT UNSIGNED DEFAULT 0;

    SELECT COUNT(*) INTO validated_line_count
    FROM `entry_lines` el
    INNER JOIN `entries` e ON e.id = el.entry_id
    WHERE el.account_id = OLD.id
      AND e.status = 'validated';

    IF validated_line_count > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Cannot delete an account referenced by validated entries.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_journals_before_update`
BEFORE UPDATE ON `journals`
FOR EACH ROW
BEGIN
    DECLARE validated_entry_count BIGINT UNSIGNED DEFAULT 0;

    IF NEW.company_id <> OLD.company_id
       OR NEW.code <> OLD.code THEN
        SELECT COUNT(*) INTO validated_entry_count
        FROM `entries`
        WHERE `journal_id` = OLD.id
          AND `status` = 'validated';

        IF validated_entry_count > 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Cannot modify company or code of a journal referenced by validated entries.';
        END IF;
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_journals_before_delete`
BEFORE DELETE ON `journals`
FOR EACH ROW
BEGIN
    DECLARE validated_entry_count BIGINT UNSIGNED DEFAULT 0;

    SELECT COUNT(*) INTO validated_entry_count
    FROM `entries`
    WHERE `journal_id` = OLD.id
      AND `status` = 'validated';

    IF validated_entry_count > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Cannot delete a journal referenced by validated entries.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_entries_before_insert`
BEFORE INSERT ON `entries`
FOR EACH ROW
BEGIN
    DECLARE fy_company_id BIGINT UNSIGNED;
    DECLARE journal_company_id BIGINT UNSIGNED;
    DECLARE orig_company_id BIGINT UNSIGNED;
    DECLARE orig_status VARCHAR(20);

    IF NEW.status <> 'draft' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'New accounting entries must be created in draft status.';
    END IF;

    SELECT `company_id` INTO fy_company_id
    FROM `fiscal_years`
    WHERE `id` = NEW.fiscal_year_id;

    IF fy_company_id IS NULL OR fy_company_id <> NEW.company_id THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Fiscal year does not belong to the entry company.';
    END IF;

    SELECT `company_id` INTO journal_company_id
    FROM `journals`
    WHERE `id` = NEW.journal_id;

    IF journal_company_id IS NULL OR journal_company_id <> NEW.company_id THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Journal does not belong to the entry company.';
    END IF;

    IF NEW.reversal_of_entry_id IS NOT NULL THEN
        SELECT `company_id`, `status` INTO orig_company_id, orig_status
        FROM `entries`
        WHERE `id` = NEW.reversal_of_entry_id;

        IF orig_company_id IS NULL OR orig_company_id <> NEW.company_id THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Reversed entry must belong to the same company.';
        END IF;

        IF orig_status <> 'validated' THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Only validated accounting entries can be reversed.';
        END IF;
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_entries_before_update`
BEFORE UPDATE ON `entries`
FOR EACH ROW
BEGIN
    DECLARE fy_company_id BIGINT UNSIGNED;
    DECLARE fy_status VARCHAR(20);
    DECLARE fy_start DATE;
    DECLARE fy_end DATE;
    DECLARE journal_company_id BIGINT UNSIGNED;
    DECLARE journal_active TINYINT(1);
    DECLARE orig_company_id BIGINT UNSIGNED;
    DECLARE orig_status VARCHAR(20);
    DECLARE line_count BIGINT UNSIGNED DEFAULT 0;
    DECLARE total_debit BIGINT UNSIGNED DEFAULT 0;
    DECLARE total_credit BIGINT UNSIGNED DEFAULT 0;
    DECLARE invalid_account_count BIGINT UNSIGNED DEFAULT 0;

    IF OLD.status = 'validated' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Validated accounting entries are immutable and cannot be modified.';
    END IF;

    SELECT `company_id`, `status`, `start_date`, `end_date`
    INTO fy_company_id, fy_status, fy_start, fy_end
    FROM `fiscal_years`
    WHERE `id` = NEW.fiscal_year_id;

    IF fy_company_id IS NULL OR fy_company_id <> NEW.company_id THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Fiscal year does not belong to the entry company.';
    END IF;

    SELECT `company_id`, `is_active`
    INTO journal_company_id, journal_active
    FROM `journals`
    WHERE `id` = NEW.journal_id;

    IF journal_company_id IS NULL OR journal_company_id <> NEW.company_id THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Journal does not belong to the entry company.';
    END IF;

    IF NEW.reversal_of_entry_id IS NOT NULL THEN
        IF NEW.reversal_of_entry_id = NEW.id THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'An entry cannot reverse itself.';
        END IF;

        SELECT `company_id`, `status` INTO orig_company_id, orig_status
        FROM `entries`
        WHERE `id` = NEW.reversal_of_entry_id;

        IF orig_company_id IS NULL OR orig_company_id <> NEW.company_id THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Reversed entry must belong to the same company.';
        END IF;

        IF orig_status <> 'validated' THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Only validated accounting entries can be reversed.';
        END IF;
    END IF;

    IF OLD.status = 'draft' AND NEW.status = 'validated' THEN
        IF NEW.validated_at IS NULL OR NEW.validated_by IS NULL THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'validated_at and validated_by are required when validating an entry.';
        END IF;

        IF fy_status <> 'open' THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Cannot validate an entry in a closed fiscal year.';
        END IF;

        IF NEW.entry_date < fy_start OR NEW.entry_date > fy_end THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Entry date must be within the fiscal year period.';
        END IF;

        IF journal_active <> 1 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Cannot validate an entry in an inactive journal.';
        END IF;

        SELECT COUNT(*), COALESCE(SUM(`debit`), 0), COALESCE(SUM(`credit`), 0)
        INTO line_count, total_debit, total_credit
        FROM `entry_lines`
        WHERE `entry_id` = NEW.id;

        IF line_count < 2 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'An accounting entry must have at least two lines to be validated.';
        END IF;

        IF total_debit = 0 OR total_debit <> total_credit THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Accounting entry must be balanced with a strictly positive total.';
        END IF;

        SELECT COUNT(*) INTO invalid_account_count
        FROM `entry_lines` el
        LEFT JOIN `accounts` a ON a.id = el.account_id
        WHERE el.entry_id = NEW.id
          AND (a.id IS NULL OR a.company_id <> NEW.company_id OR a.is_active <> 1 OR a.is_postable <> 1);

        IF invalid_account_count > 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'All entry lines must reference active postable accounts belonging to the entry company.';
        END IF;
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_entries_before_delete`
BEFORE DELETE ON `entries`
FOR EACH ROW
BEGIN
    IF OLD.status = 'validated' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Validated accounting entries cannot be deleted.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_entry_lines_before_insert`
BEFORE INSERT ON `entry_lines`
FOR EACH ROW
BEGIN
    DECLARE parent_status VARCHAR(20);

    SELECT `status` INTO parent_status
    FROM `entries`
    WHERE `id` = NEW.entry_id;

    IF parent_status = 'validated' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Cannot add lines to a validated accounting entry.';
    END IF;

    IF NOT ((NEW.debit > 0 AND NEW.credit = 0) OR (NEW.credit > 0 AND NEW.debit = 0)) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'An entry line must have either a strictly positive debit or credit, never both.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_entry_lines_before_update`
BEFORE UPDATE ON `entry_lines`
FOR EACH ROW
BEGIN
    DECLARE old_parent_status VARCHAR(20);
    DECLARE new_parent_status VARCHAR(20);

    SELECT `status` INTO old_parent_status
    FROM `entries`
    WHERE `id` = OLD.entry_id;

    IF old_parent_status = 'validated' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Cannot modify lines of a validated accounting entry.';
    END IF;

    IF NEW.entry_id <> OLD.entry_id THEN
        SELECT `status` INTO new_parent_status
        FROM `entries`
        WHERE `id` = NEW.entry_id;

        IF new_parent_status = 'validated' THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Cannot move lines to a validated accounting entry.';
        END IF;
    END IF;

    IF NOT ((NEW.debit > 0 AND NEW.credit = 0) OR (NEW.credit > 0 AND NEW.debit = 0)) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'An entry line must have either a strictly positive debit or credit, never both.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_entry_lines_before_delete`
BEFORE DELETE ON `entry_lines`
FOR EACH ROW
BEGIN
    DECLARE parent_status VARCHAR(20);

    SELECT `status` INTO parent_status
    FROM `entries`
    WHERE `id` = OLD.entry_id;

    IF parent_status = 'validated' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Cannot delete lines of a validated accounting entry.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_accounting_audit_logs_before_update`
BEFORE UPDATE ON `accounting_audit_logs`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Accounting audit logs are append-only and cannot be modified.';
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER `trg_accounting_audit_logs_before_delete`
BEFORE DELETE ON `accounting_audit_logs`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Accounting audit logs are append-only and cannot be deleted.';
END
SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->dropTriggers();
    }

    private function dropTriggers(): void
    {
        $triggers = [
            'trg_accounting_audit_logs_before_delete',
            'trg_accounting_audit_logs_before_update',
            'trg_entry_lines_before_delete',
            'trg_entry_lines_before_update',
            'trg_entry_lines_before_insert',
            'trg_entries_before_delete',
            'trg_entries_before_update',
            'trg_entries_before_insert',
            'trg_journals_before_delete',
            'trg_journals_before_update',
            'trg_accounts_before_delete',
            'trg_accounts_before_update',
            'trg_fiscal_years_before_delete',
            'trg_fiscal_years_before_update',
            'trg_fiscal_years_before_insert',
        ];

        foreach ($triggers as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS `{$trigger}`");
        }
    }
};
