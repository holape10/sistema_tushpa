<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menú según el negocio (App\Support\MenuNegocio):
 *  - empresa.tipo_local: restobar, hotel o club que es RESTAURANTE, DISCOTECA o AMBOS (vacío = se deduce de lo que usa)
 *  - empresa.menu_completo: ver todas las opciones del menú, sin ocultar las de otros rubros
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('empresa')) {
            return;
        }
        Schema::table('empresa', function (Blueprint $t) {
            if (! Schema::hasColumn('empresa', 'tipo_local')) {
                $t->string('tipo_local', 12)->nullable();
            }
            if (! Schema::hasColumn('empresa', 'menu_completo')) {
                $t->boolean('menu_completo')->default(false);
            }
        });
    }

    public function down(): void
    {
        foreach (['tipo_local', 'menu_completo'] as $columna) {
            if (Schema::hasColumn('empresa', $columna)) {
                Schema::table('empresa', fn (Blueprint $t) => $t->dropColumn($columna));
            }
        }
    }
};
