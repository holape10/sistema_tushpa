<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Control de equipos (Seguridad › Equipos y sesiones) como opción de la empresa, apagado: solo la que lo activa recibe
 * los avisos de equipos nuevos y frena las acciones delicadas desde equipos sin confirmar.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('empresa', 'control_equipos')) {
            Schema::table('empresa', fn (Blueprint $t) => $t->boolean('control_equipos')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('empresa', 'control_equipos')) {
            Schema::table('empresa', fn (Blueprint $t) => $t->dropColumn('control_equipos'));
        }
    }
};
