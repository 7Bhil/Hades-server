<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('entries', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('company_id')
                ->constrained('companies')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreignId('fiscal_year_id')
                ->constrained('fiscal_years')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreignId('journal_id')
                ->constrained('journals')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->string('reference', 64)->nullable();
            $table->date('entry_date');
            $table->string('description', 255);
            $table->string('status', 20)->default('draft');
            $table->string('idempotency_key', 128)->nullable();
            $table->foreignId('reversal_of_entry_id')
                ->nullable()
                ->constrained('entries')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->dateTime('validated_at')->nullable();
            $table->foreignId('validated_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique(['company_id', 'idempotency_key'], 'uq_entries_company_idempotency');
            $table->index(['company_id', 'fiscal_year_id', 'entry_date'], 'idx_entries_company_fy_date');
            $table->index(['company_id', 'status'], 'idx_entries_company_status');
            $table->index(['journal_id', 'entry_date'], 'idx_entries_journal_date');
            $table->index('reversal_of_entry_id', 'idx_entries_reversal_of');
        });

        DB::statement("ALTER TABLE `entries` ADD CONSTRAINT `chk_entries_status` CHECK (`status` IN ('draft', 'validated'))");
        DB::statement("ALTER TABLE `entries` ADD CONSTRAINT `chk_entries_validated_metadata` CHECK ((`status` = 'draft' AND `validated_at` IS NULL AND `validated_by` IS NULL) OR (`status` = 'validated' AND `validated_at` IS NOT NULL AND `validated_by` IS NOT NULL))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('entries');
    }
};
