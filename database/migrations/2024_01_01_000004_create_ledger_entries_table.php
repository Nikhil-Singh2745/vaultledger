<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('transaction_id')->index();
            $table->ulid('account_id');
            $table->string('type', 10);
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);
            $table->string('description')->nullable();
            $table->string('reference_type', 60)->nullable();
            $table->string('reference_id', 36)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('account_id')->references('id')->on('ledger_accounts');
            $table->index(['account_id', 'created_at']);
            $table->index(['reference_type', 'reference_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
