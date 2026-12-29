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
        Schema::create('entry_lines', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('entry_id')
                ->constrained('entries')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreignId('account_id')
                ->constrained('accounts')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->unsignedInteger('line_number');
            $table->string('description', 255)->nullable();
            $table->unsignedBigInteger('debit')->default(0);
            $table->unsignedBigInteger('credit')->default(0);
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique(['entry_id', 'line_number'], 'uq_entry_lines_entry_line_number');
            $table->index('entry_id', 'idx_entry_lines_entry');
            $table->index('account_id', 'idx_entry_lines_account');
        });

        DB::statement('ALTER TABLE `entry_lines` ADD CONSTRAINT `chk_entry_lines_debit_non_negative` CHECK (`debit` >= 0)');
        DB::statement('ALTER TABLE `entry_lines` ADD CONSTRAINT `chk_entry_lines_credit_non_negative` CHECK (`credit` >= 0)');
        DB::statement('ALTER TABLE `entry_lines` ADD CONSTRAINT `chk_entry_lines_exclusive_positive` CHECK ((`debit` > 0 AND `credit` = 0) OR (`credit` > 0 AND `debit` = 0))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('entry_lines');
    }
};
