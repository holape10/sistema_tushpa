<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Casilla electrónica de SUNAFIL: se revisa con la misma Clave SOL, junto con el Buzón SUNAT (si la empresa la activa).
 * Cada revisión dice de qué sistema fue.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('empresa') && ! Schema::hasColumn('empresa', 'buzon_sunafil')) {
            Schema::table('empresa', fn (Blueprint $t) => $t->boolean('buzon_sunafil')->default(false));
        }
        if (Schema::hasTable('buzon_sunat_revisiones') && ! Schema::hasColumn('buzon_sunat_revisiones', 'sistema')) {
            Schema::table('buzon_sunat_revisiones', fn (Blueprint $t) => $t->string('sistema', 10)->default('SUNAT')->after('IdEmpresa'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('buzon_sunat_revisiones', 'sistema')) {
            Schema::table('buzon_sunat_revisiones', fn (Blueprint $t) => $t->dropColumn('sistema'));
        }
        if (Schema::hasColumn('empresa', 'buzon_sunafil')) {
            Schema::table('empresa', fn (Blueprint $t) => $t->dropColumn('buzon_sunafil'));
        }
    }
};
