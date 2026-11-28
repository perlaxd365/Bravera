<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_contacts', function (Blueprint $table) {
            if (! Schema::hasColumn('wa_contacts', 'is_personal')) {
                $table->boolean('is_personal')
                    ->default(false)
                    ->after('is_authorized')
                    ->index()
                    ->comment('Contacto personal/familiar: el agente no responde ni procesa sus mensajes.');
            }
        });
    }

    public function down(): void
    {
        Schema::table('wa_contacts', function (Blueprint $table) {
            if (Schema::hasColumn('wa_contacts', 'is_personal')) {
                $table->dropColumn('is_personal');
            }
        });
    }
};
