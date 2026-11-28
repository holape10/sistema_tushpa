<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** "Tomar Pedido" sale en el menú al nivel de Punto Venta (grupo Principal), no dentro de Ventas */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('modulos')) {
            DB::table('modulos')->where('mod_url', '/pedidos')->update(['mod_gen' => 'Principal']);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('modulos')) {
            DB::table('modulos')->where('mod_url', '/pedidos')->update(['mod_gen' => 'Ventas']);
        }
    }
};
