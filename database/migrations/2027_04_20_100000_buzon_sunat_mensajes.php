<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Buzón SUNAT: SUNAT tiene dos buzones, "Buzón Notificaciones" (lo legal) y "Buzón Mensajes" (avisos). Cada una dice
 * de cuál vino; lo que ya se leyó era del de Notificaciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('buzon_sunat') && ! Schema::hasColumn('buzon_sunat', 'buzon')) {
            Schema::table('buzon_sunat', fn (Blueprint $t) => $t->string('buzon', 20)->default('NOTIFICACIONES')->after('IdEmpresa'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('buzon_sunat', 'buzon')) {
            Schema::table('buzon_sunat', fn (Blueprint $t) => $t->dropColumn('buzon'));
        }
    }
};
