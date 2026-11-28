<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_usage_daily', function (Blueprint $table) {
            $table->id();

            $table->date('usage_date')
                ->index();

            $table->string('provider', 40)
                ->comment('ollama | deepseek');

            $table->string('model', 120);

            $table->unsignedInteger('runs')
                ->default(0);

            $table->unsignedBigInteger('tokens_in')
                ->default(0);

            $table->unsignedBigInteger('tokens_out')
                ->default(0);

            $table->decimal('cost', 12, 6)
                ->default(0);

            $table->timestamps();

            $table->unique(['usage_date', 'provider', 'model']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_usage_daily');
    }
};
