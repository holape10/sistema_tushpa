<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seguimiento por Telegram de un envío del courier: el cliente toca "Avisarme por Telegram" en el rastreo, da Iniciar al
 * bot y le llega un mensaje cada vez que su envío avanza. Va aparte de telegram_vinculos porque no es un usuario del
 * sistema: es quien sigue una guía.
 */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        if (! Schema::connection('central')->hasTable('telegram_seguimientos')) {
            Schema::connection('central')->create('telegram_seguimientos', function (Blueprint $t) {
                $t->id();
                $t->string('codigo', 16)->unique();
                $t->string('base', 64);
                $t->string('referencia', 20);
                $t->string('chat_id', 32)->nullable();
                $t->string('nombre', 120)->nullable();
                $t->unsignedBigInteger('marca_id')->nullable();
                $t->timestamp('created_at')->nullable();
                $t->timestamp('vinculado_at')->nullable();
                $t->index(['base', 'referencia']);
            });
        }
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('telegram_seguimientos');
    }
};
