<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_audit_logs', function (Blueprint $table) {
            $table->id();

            $table->string('actor', 80)
                ->index()
                ->comment('Número o identificador que originó la acción.');

            $table->string('action', 120)
                ->index();

            $table->string('entity_type', 80)
                ->nullable();

            $table->string('entity_id', 80)
                ->nullable();

            $table->json('before')
                ->nullable();

            $table->json('after')
                ->nullable();

            $table->string('ip', 45)
                ->nullable();

            $table->timestamps();

            $table->index(['entity_type', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_audit_logs');
    }
};
