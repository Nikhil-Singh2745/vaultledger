<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('external_id', 32)->unique();
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);
            $table->string('status', 30)->default('created')->index();
            $table->string('payment_method', 30)->nullable();
            $table->string('description')->nullable();
            $table->json('metadata')->nullable();

            $table->unsignedBigInteger('authorized_amount')->default(0);
            $table->unsignedBigInteger('captured_amount')->default(0);
            $table->unsignedBigInteger('refunded_amount')->default(0);

            $table->string('three_d_secure_status', 20)->nullable();
            $table->string('gateway_reference', 64)->nullable();
            $table->string('failure_reason')->nullable();

            $table->timestamp('canceled_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
