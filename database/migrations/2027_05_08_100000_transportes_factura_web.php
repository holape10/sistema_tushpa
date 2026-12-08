<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reserva por internet con factura: el pasajero deja su RUC y razón social, y la caja la cobra con esos datos
 * sin volver a preguntar. Solo columnas nuevas y vacías.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tra_pasajes') && ! Schema::hasColumn('tra_pasajes', 'ruc_web')) {
            Schema::table('tra_pasajes', function (Blueprint $t) {
                $t->string('ruc_web', 11)->nullable();
                $t->string('razon_web', 150)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tra_pasajes', 'ruc_web')) {
            Schema::table('tra_pasajes', fn (Blueprint $t) => $t->dropColumn(['ruc_web', 'razon_web']));
        }
    }
};
