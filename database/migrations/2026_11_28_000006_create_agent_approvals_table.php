<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_approvals', function (Blueprint $table) {
            $table->id();

            $table->foreignId('wa_contact_id')
                ->nullable()
                ->constrained('wa_contacts')
                ->nullOnDelete();

            $table->string('action', 80)
                ->index()
                ->comment('Operación sensible a confirmar.');

            $table->json('payload')
                ->nullable();

            $table->string('code_hash', 255)
                ->comment('Hash del código de confirmación; nunca el código en claro.');

            $table->string('status', 20)
                ->default('pending')
                ->index()
                ->comment('pending | confirmed | rejected | expired');

            $table->dateTime('expires_at')
                ->index();

            $table->dateTime('confirmed_at')
                ->nullable();

            $table->string('confirmed_by', 40)
                ->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_approvals');
    }
};
