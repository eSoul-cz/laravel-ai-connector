<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The audit log: no arguments, only their size and hash. The principal (its auth provider and id, because ids of two providers
        // collide) and the client are plain values, the log outlives both.
        Schema::create('ai_connector_tool_calls', function (Blueprint $table): void {
            $table->id();
            $table->string('user_provider', 64)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('client_id', 64)->nullable();
            $table->string('client_name')->nullable();
            $table->string('token_id', 80)->nullable();
            $table->string('tool');
            $table->string('effect', 16);
            $table->string('status', 16);
            $table->string('detail')->nullable();
            $table->json('affected')->nullable();
            $table->unsignedInteger('argument_bytes');
            $table->char('argument_hash', 64);
            $table->string('ip', 45)->nullable();
            $table->unsignedInteger('duration_ms');
            $table->dateTime('called_at');

            $table->index(['user_provider', 'user_id', 'called_at'], 'ai_connector_calls_user_called_idx');
            $table->index(['client_id', 'called_at'], 'ai_connector_calls_client_called_idx');
            $table->index('called_at', 'ai_connector_calls_called_idx');
        });

        Schema::create('ai_connector_user_blocks', function (Blueprint $table): void {
            // No foreign key: the principal may be in any table (`users`, a staff table), named by its auth provider and id.
            $table->string('user_provider', 64);
            $table->unsignedBigInteger('user_id');
            $table->dateTime('blocked_at');
            $table->unsignedBigInteger('blocked_by')->nullable();

            $table->primary(['user_provider', 'user_id']);
        });

        Schema::create('ai_connector_settings', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('value')->nullable();
            $table->unsignedBigInteger('changed_by')->nullable();
            $table->dateTime('changed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_connector_settings');
        Schema::dropIfExists('ai_connector_user_blocks');
        Schema::dropIfExists('ai_connector_tool_calls');
    }
};
