<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_contacts', function (Blueprint $table) {
            $table->id();

            $table->string('wa_id', 40)
                ->unique()
                ->comment('Identificador de WhatsApp (teléfono internacional sin +).');

            $table->string('phone', 40)
                ->nullable()
                ->index();

            $table->string('name', 160)
                ->nullable();

            $table->string('role', 20)
                ->default('customer')
                ->index()
                ->comment('admin | customer | logistics');

            $table->boolean('is_authorized')
                ->default(false)
                ->comment('Puede ejecutar operaciones de administración.');

            $table->boolean('opt_in')
                ->default(true);

            $table->dateTime('opt_out_at')
                ->nullable();

            $table->dateTime('blocked_at')
                ->nullable();

            $table->dateTime('last_message_at')
                ->nullable()
                ->index();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_contacts');
    }
};
