<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_runs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('wa_message_id')
                ->unique()
                ->constrained('wa_messages')
                ->cascadeOnDelete();

            $table->string('status', 20)
                ->default('pending')
                ->index()
                ->comment('pending | processing | done | failed | skipped');

            $table->unsignedTinyInteger('attempts')
                ->default(0);

            $table->string('lease_owner', 120)
                ->nullable()
                ->comment('Identificador del agente que tomó el trabajo.');

            $table->dateTime('lease_until')
                ->nullable()
                ->index();

            $table->string('model', 120)
                ->nullable();

            $table->unsignedInteger('tokens_in')
                ->default(0);

            $table->unsignedInteger('tokens_out')
                ->default(0);

            $table->decimal('cost', 12, 6)
                ->default(0);

            $table->unsignedInteger('latency_ms')
                ->nullable();

            $table->text('error')
                ->nullable();

            $table->dateTime('started_at')
                ->nullable();

            $table->dateTime('finished_at')
                ->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_runs');
    }
};
