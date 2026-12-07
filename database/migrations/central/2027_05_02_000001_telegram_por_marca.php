<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cada marca puede tener su propio bot de Telegram (ALERTAS WS): sus clientes se vinculan con ese bot y sus avisos salen
 * por él. Cada vínculo guarda con qué bot se hizo (sin marca = el bot de TUSHPA), porque Telegram solo deja que le
 * escriba a alguien el bot al que esa persona le dio Iniciar.
 */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        if (! Schema::connection('central')->hasColumn('marcas', 'telegram_token')) {
            Schema::connection('central')->table('marcas', function (Blueprint $t) {
                $t->text('telegram_token')->nullable();
            });
        }
        if (Schema::connection('central')->hasTable('telegram_vinculos') && ! Schema::connection('central')->hasColumn('telegram_vinculos', 'marca_id')) {
            Schema::connection('central')->table('telegram_vinculos', function (Blueprint $t) {
                $t->unsignedBigInteger('marca_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('central')->hasColumn('telegram_vinculos', 'marca_id')) {
            Schema::connection('central')->table('telegram_vinculos', fn (Blueprint $t) => $t->dropColumn('marca_id'));
        }
        if (Schema::connection('central')->hasColumn('marcas', 'telegram_token')) {
            Schema::connection('central')->table('marcas', fn (Blueprint $t) => $t->dropColumn('telegram_token'));
        }
    }
};
