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
        Schema::create('fiscal_years', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('company_id')
                ->constrained('companies')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->string('code', 32);
            $table->string('label', 150);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 20)->default('open');
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('closed_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique(['company_id', 'code'], 'uq_fiscal_years_company_code');
            $table->index(['company_id', 'start_date', 'end_date'], 'idx_fiscal_years_company_dates');
            $table->index(['company_id', 'status'], 'idx_fiscal_years_company_status');
        });

        DB::statement('ALTER TABLE `fiscal_years` ADD CONSTRAINT `chk_fiscal_years_dates` CHECK (`start_date` <= `end_date`)');
        DB::statement("ALTER TABLE `fiscal_years` ADD CONSTRAINT `chk_fiscal_years_status` CHECK (`status` IN ('open', 'closed'))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fiscal_years');
    }
};
