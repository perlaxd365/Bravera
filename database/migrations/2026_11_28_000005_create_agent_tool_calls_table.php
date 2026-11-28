<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_tool_calls', function (Blueprint $table) {
            $table->id();

            $table->foreignId('agent_run_id')
                ->constrained('agent_runs')
                ->cascadeOnDelete();

            $table->string('tool', 80)
                ->index();

            $table->string('risk', 20)
                ->default('read')
                ->comment('read | ordinary | sensitive');

            $table->json('arguments')
                ->nullable()
                ->comment('Argumentos ya redactados (sin datos sensibles).');

            $table->string('status', 20)
                ->default('ok')
                ->index()
                ->comment('ok | error | rejected');

            $table->string('idempotency_key', 120)
                ->nullable()
                ->index();

            $table->unsignedInteger('duration_ms')
                ->nullable();

            $table->text('error')
                ->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_tool_calls');
    }
};
