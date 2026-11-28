<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_conversations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('wa_contact_id')
                ->constrained('wa_contacts')
                ->cascadeOnDelete();

            $table->string('mode', 20)
                ->default('commercial')
                ->index()
                ->comment('admin | commercial');

            $table->string('status', 20)
                ->default('open')
                ->index()
                ->comment('open | pending | handoff | closed');

            $table->dateTime('window_expires_at')
                ->nullable()
                ->comment('Ventana de servicio de 24 h de WhatsApp.');

            $table->dateTime('last_message_at')
                ->nullable()
                ->index();

            $table->unsignedInteger('message_count')
                ->default(0);

            $table->dateTime('handoff_at')
                ->nullable();

            $table->timestamps();

            $table->unique(['wa_contact_id', 'mode']);
            $table->index(['mode', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_conversations');
    }
};
