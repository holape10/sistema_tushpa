<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Buzón SUNAT: leer la notificación en el sistema (a pedido). Se guarda su texto, sus archivos (PDF) y cuándo se abrió:
 * al abrirla, SUNAT la marca como leída.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('buzon_sunat') && ! Schema::hasColumn('buzon_sunat', 'leido_at')) {
            Schema::table('buzon_sunat', function (Blueprint $t) {
                $t->longText('detalle')->nullable();
                $t->text('archivos')->nullable();
                $t->dateTime('leido_at')->nullable();
                $t->string('lectura', 255)->nullable();   // EN_COLA o por qué no se pudo leer
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('buzon_sunat', 'leido_at')) {
            Schema::table('buzon_sunat', fn (Blueprint $t) => $t->dropColumn(['detalle', 'archivos', 'leido_at', 'lectura']));
        }
    }
};
