<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Discotecas y bares: la meta de venta de cada noche (una por día de la semana: el sábado no vende lo mismo que el
 * miércoles) y el % de comisión de cada promotor sobre lo que consumen sus mesas. Vacíos, nada cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('empresa_negocios', 'metas_noche')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->json('metas_noche')->nullable());
        }
        if (! Schema::hasColumn('users', 'comision_promotor')) {
            Schema::table('users', fn (Blueprint $t) => $t->decimal('comision_promotor', 5, 2)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('empresa_negocios', 'metas_noche')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->dropColumn('metas_noche'));
        }
        if (Schema::hasColumn('users', 'comision_promotor')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('comision_promotor'));
        }
    }
};
