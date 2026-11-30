<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opción de la sucursal: los productos con presentaciones se venden solo por sus presentaciones (Unidad, Display, Caja…);
 * la unidad base del producto no sale para elegir en los puntos de venta.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('empresa_negocios', 'solo_presentaciones')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->boolean('solo_presentaciones')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('empresa_negocios', 'solo_presentaciones')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->dropColumn('solo_presentaciones'));
        }
    }
};
