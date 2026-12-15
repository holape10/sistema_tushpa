<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Consumo de los trabajadores al crédito: cada descuento de su pago (a mano o con la planilla) y qué cuentas por cobrar
 * canceló, para poder anularlo. En la planilla va en su propia columna.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('descuentos_trabajador')) {
            Schema::create('descuentos_trabajador', function (Blueprint $t) {
                $t->id();
                $t->string('IdEmpresa', 11)->index();
                $t->unsignedInteger('emp_id')->index();
                $t->string('documento', 15)->index();                    // su DNI: con él se le vendió
                $t->date('fecha');
                $t->decimal('monto', 12, 2);
                $t->unsignedInteger('planilla_id')->nullable()->index(); // vacío: se descontó a mano
                $t->string('estado', 10)->default('REGISTRADO');         // REGISTRADO · ANULADO
                $t->unsignedInteger('IdUsuario')->nullable();
                $t->timestamps();
            });
        }
        if (Schema::hasTable('cuentas_cobrar_detalle') && ! Schema::hasColumn('cuentas_cobrar_detalle', 'descuento_trab_id')) {
            Schema::table('cuentas_cobrar_detalle', fn (Blueprint $t) => $t->unsignedBigInteger('descuento_trab_id')->nullable()->index());
        }
        if (Schema::hasTable('planilla_detalle') && ! Schema::hasColumn('planilla_detalle', 'consumos')) {
            Schema::table('planilla_detalle', fn (Blueprint $t) => $t->decimal('consumos', 10, 2)->default(0)->after('adelantos'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('planilla_detalle', 'consumos')) {
            Schema::table('planilla_detalle', fn (Blueprint $t) => $t->dropColumn('consumos'));
        }
        if (Schema::hasColumn('cuentas_cobrar_detalle', 'descuento_trab_id')) {
            Schema::table('cuentas_cobrar_detalle', fn (Blueprint $t) => $t->dropColumn('descuento_trab_id'));
        }
        Schema::dropIfExists('descuentos_trabajador');
    }
};
