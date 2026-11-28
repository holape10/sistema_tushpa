<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ICBPER (impuesto a las bolsas plásticas): qué productos son bolsas y cuánto ICBPER lleva cada venta y cada línea.
 * Solo se agregan columnas (nada de lo que existe cambia).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('productos') && ! Schema::hasColumn('productos', 'icbper')) {
            Schema::table('productos', fn (Blueprint $t) => $t->boolean('icbper')->default(false));
        }
        if (Schema::hasTable('cpe_cabecera') && ! Schema::hasColumn('cpe_cabecera', 'icbper')) {
            Schema::table('cpe_cabecera', fn (Blueprint $t) => $t->decimal('icbper', 10, 2)->default(0));
        }
        if (Schema::hasTable('cpe_detalle') && ! Schema::hasColumn('cpe_detalle', 'icbper')) {
            Schema::table('cpe_detalle', fn (Blueprint $t) => $t->decimal('icbper', 10, 2)->default(0));
        }
    }

    public function down(): void
    {
        foreach (['cpe_detalle', 'cpe_cabecera', 'productos'] as $tabla) {
            if (Schema::hasColumn($tabla, 'icbper')) {
                Schema::table($tabla, fn (Blueprint $t) => $t->dropColumn('icbper'));
            }
        }
    }
};
