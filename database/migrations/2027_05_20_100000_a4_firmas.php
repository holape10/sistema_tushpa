<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sucursal: líneas para la firma del Comprador y del Vendedor al pie del comprobante A4 (apagado por defecto) */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('empresa_negocios') && ! Schema::hasColumn('empresa_negocios', 'a4_firmas')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->boolean('a4_firmas')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('empresa_negocios', 'a4_firmas')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->dropColumn('a4_firmas'));
        }
    }
};
