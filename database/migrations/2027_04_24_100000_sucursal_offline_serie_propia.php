<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sucursal con una sola caja: sin internet sigue con la serie de la sucursal (B001…) en vez de la serie propia de la PC */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('empresa_negocios', 'offline_serie_sucursal')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->boolean('offline_serie_sucursal')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('empresa_negocios', 'offline_serie_sucursal')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->dropColumn('offline_serie_sucursal'));
        }
    }
};
