<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agencia de viajes: el dinero que no va en el comprobante. Lo que el cliente entrega por el pasaje cuando solo se factura
 * el cargo (COBRO) y lo que la agencia le paga a la aerolínea o empresa de transporte (PAGO).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('agv_movimientos')) {
            Schema::create('agv_movimientos', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('id_empresa_negocio')->index();
                $t->string('tipo', 8);                              // COBRO (del cliente) · PAGO (a la empresa del pasaje)
                $t->unsignedBigInteger('venta_id')->nullable()->index();
                $t->unsignedBigInteger('proveedor_id')->nullable()->index();
                $t->date('fecha');
                $t->decimal('monto', 12, 2);
                $t->unsignedInteger('id_med_pag')->nullable()->index(); // vacío: se pagó por fuera (no mueve caja ni bancos)
                $t->string('operacion', 30)->nullable();
                $t->unsignedInteger('mov_caj_id')->nullable();      // su movimiento de caja, si fue en efectivo
                $t->string('estado', 10)->default('REGISTRADO');    // REGISTRADO · ANULADO
                $t->unsignedInteger('IdUsuario')->nullable();
                $t->timestamps();
            });
        }
        if (Schema::hasTable('agv_ventas') && ! Schema::hasColumn('agv_ventas', 'saldo_pasaje')) {
            Schema::table('agv_ventas', function (Blueprint $t) {
                $t->decimal('saldo_pasaje', 12, 2)->default(0);     // lo que el cliente aún debe del pasaje (fuera del comprobante)
                $t->unsignedBigInteger('pago_id')->nullable()->index(); // con qué pago a la empresa se canceló
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('agv_ventas', 'saldo_pasaje')) {
            Schema::table('agv_ventas', fn (Blueprint $t) => $t->dropColumn(['saldo_pasaje', 'pago_id']));
        }
        Schema::dropIfExists('agv_movimientos');
    }
};
