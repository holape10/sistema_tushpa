<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Texto propio al pie del comprobante ("NO SE ACEPTAN CAMBIOS NI DEVOLUCIONES") y días de validez de las proformas.
 * La proforma guarda sus días al crearse: si después cambia la configuración, las ya entregadas no cambian.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('empresa_negocios', 'pie_comprobante')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->text('pie_comprobante')->nullable());
        }
        if (! Schema::hasColumn('empresa_negocios', 'proforma_dias')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->unsignedSmallInteger('proforma_dias')->nullable());
        }
        if (Schema::hasTable('proformas') && ! Schema::hasColumn('proformas', 'validez_dias')) {
            Schema::table('proformas', fn (Blueprint $t) => $t->unsignedSmallInteger('validez_dias')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['empresa_negocios' => ['pie_comprobante', 'proforma_dias'], 'proformas' => ['validez_dias']] as $tabla => $columnas) {
            foreach ($columnas as $columna) {
                if (Schema::hasColumn($tabla, $columna)) {
                    Schema::table($tabla, fn (Blueprint $t) => $t->dropColumn($columna));
                }
            }
        }
    }
};
