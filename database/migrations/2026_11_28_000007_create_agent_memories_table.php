<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_memories', function (Blueprint $table) {
            $table->id();

            $table->foreignId('wa_conversation_id')
                ->unique()
                ->constrained('wa_conversations')
                ->cascadeOnDelete();

            $table->text('summary')
                ->nullable();

            $table->json('facts')
                ->nullable();

            $table->unsignedInteger('version')
                ->default(1);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_memories');
    }
};
