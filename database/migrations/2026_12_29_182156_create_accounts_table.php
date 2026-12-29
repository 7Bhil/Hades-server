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
        Schema::create('accounts', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('company_id')
                ->constrained('companies')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->string('code', 32);
            $table->string('name', 255);
            $table->string('type', 20);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_postable')->default(true);
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique(['company_id', 'code'], 'uq_accounts_company_code');
            $table->index(['company_id', 'is_active', 'is_postable'], 'idx_accounts_company_active');
        });

        DB::statement("ALTER TABLE `accounts` ADD CONSTRAINT `chk_accounts_type` CHECK (`type` IN ('asset', 'liability', 'equity', 'revenue', 'expense'))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
