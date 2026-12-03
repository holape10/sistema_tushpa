<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - cliente.limite_credito: hasta cuánto se le puede deber (vacío = sin límite, como siempre)
 * - producto_presentacion: su Precio x Mayor, su Precio Especial y su costo (la caja, la lista de precios del cliente y
 *   las compras los usan igual que los del producto)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cliente') && ! Schema::hasColumn('cliente', 'limite_credito')) {
            Schema::table('cliente', fn (Blueprint $t) => $t->decimal('limite_credito', 12, 2)->nullable());
        }
        if (Schema::hasTable('producto_presentacion') && ! Schema::hasColumn('producto_presentacion', 'precio2')) {
            Schema::table('producto_presentacion', function (Blueprint $t) {
                $t->decimal('precio2', 15, 2)->nullable();
                $t->decimal('precio3', 15, 2)->nullable();
                $t->decimal('costo', 15, 4)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('producto_presentacion', 'precio2')) {
            Schema::table('producto_presentacion', fn (Blueprint $t) => $t->dropColumn(['precio2', 'precio3', 'costo']));
        }
        if (Schema::hasColumn('cliente', 'limite_credito')) {
            Schema::table('cliente', fn (Blueprint $t) => $t->dropColumn('limite_credito'));
        }
    }
};
