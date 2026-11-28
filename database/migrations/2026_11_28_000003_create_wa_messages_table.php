<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_messages', function (Blueprint $table) {
            $table->id();

            $table->foreignId('wa_conversation_id')
                ->constrained('wa_conversations')
                ->cascadeOnDelete();

            $table->string('wa_message_id', 120)
                ->nullable()
                ->unique()
                ->comment('ID del mensaje en WhatsApp; evita duplicados por reintentos.');

            $table->string('direction', 12)
                ->index()
                ->comment('inbound | outbound');

            $table->string('type', 30)
                ->default('text')
                ->comment('text | image | document | audio | interactive | button | template');

            $table->text('body')
                ->nullable();

            $table->json('media')
                ->nullable();

            $table->string('status', 20)
                ->default('received')
                ->index()
                ->comment('received | queued | sent | delivered | read | failed | skipped');

            $table->text('error')
                ->nullable();

            $table->json('raw')
                ->nullable();

            $table->dateTime('sent_at')
                ->nullable();

            $table->dateTime('delivered_at')
                ->nullable();

            $table->dateTime('read_at')
                ->nullable();

            $table->timestamps();

            $table->index(['wa_conversation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_messages');
    }
};
