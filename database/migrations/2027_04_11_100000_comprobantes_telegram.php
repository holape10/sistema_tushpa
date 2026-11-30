<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comprobantes por Telegram a los clientes que usan el sistema: la opción de la sucursal y lo que se mandó de cada
 * comprobante (a cuántos administradores llegó, o por qué no).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('empresa_negocios', 'telegram_comprobantes')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->boolean('telegram_comprobantes')->default(false));
        }
        if (! Schema::hasTable('envios_telegram')) {
            Schema::create('envios_telegram', function (Blueprint $t) {
                $t->unsignedInteger('IdCpe_cabecera')->primary();
                $t->unsignedSmallInteger('enviados')->default(0);
                $t->string('error', 250)->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('envios_telegram');
        if (Schema::hasColumn('empresa_negocios', 'telegram_comprobantes')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->dropColumn('telegram_comprobantes'));
        }
    }
};
