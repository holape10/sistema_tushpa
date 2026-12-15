<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedidos del cliente desde la carta (delivery o recojo en el local): esperan en carta_solicitudes, como los del QR de
 * mesa, hasta que caja los confirma. La sucursal elige si acepta recojo y en qué horario recibe pedidos.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('empresa_negocios')) {
            Schema::table('empresa_negocios', function (Blueprint $t) {
                if (! Schema::hasColumn('empresa_negocios', 'carta_recojo')) {
                    $t->boolean('carta_recojo')->default(false);
                }
                if (! Schema::hasColumn('empresa_negocios', 'carta_horario')) {
                    $t->text('carta_horario')->nullable();      // {"1": ["12:00", "22:00"]}: 1 = lunes; vacío = a toda hora
                }
            });
        }
        if (Schema::hasTable('carta_solicitudes') && ! Schema::hasColumn('carta_solicitudes', 'datos')) {
            Schema::table('carta_solicitudes', function (Blueprint $t) {
                $t->unsignedInteger('mes_id')->nullable()->change();   // el pedido web no es de una mesa
                $t->json('datos')->nullable();                         // teléfono, dirección, ubicación, pago, envío…
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('carta_solicitudes', 'datos')) {
            Schema::table('carta_solicitudes', fn (Blueprint $t) => $t->dropColumn('datos'));
        }
        foreach (['carta_recojo', 'carta_horario'] as $columna) {
            if (Schema::hasColumn('empresa_negocios', $columna)) {
                Schema::table('empresa_negocios', fn (Blueprint $t) => $t->dropColumn($columna));
            }
        }
    }
};
