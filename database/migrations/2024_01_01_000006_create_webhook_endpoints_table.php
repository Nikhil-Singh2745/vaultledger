<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_endpoints', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('url');
            $table->string('secret', 64);
            $table->json('events');
            $table->boolean('is_active')->default(true)->index();
            $table->string('description')->nullable();

            $table->string('circuit_state', 20)->default('closed');
            $table->unsignedInteger('circuit_failure_count')->default(0);
            $table->timestamp('circuit_last_failure_at')->nullable();
            $table->timestamp('circuit_opened_at')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_endpoints');
    }
};
