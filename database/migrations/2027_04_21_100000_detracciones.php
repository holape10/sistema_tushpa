<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Detracciones (SPOT): la factura sujeta lleva el bien o servicio (catálogo 54), su porcentaje, el monto y la cuenta del
 * Banco de la Nación del emisor. La empresa guarda su cuenta y, si quiere, el código que se aplica solo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('empresa') && ! Schema::hasColumn('empresa', 'detraccion_cuenta')) {
            Schema::table('empresa', function (Blueprint $t) {
                $t->string('detraccion_cuenta', 30)->nullable();
                $t->char('detraccion_codigo', 3)->nullable();
                $t->boolean('detraccion_auto')->default(false);
            });
        }
        if (Schema::hasTable('cpe_cabecera') && ! Schema::hasColumn('cpe_cabecera', 'detraccion_codigo')) {
            Schema::table('cpe_cabecera', function (Blueprint $t) {
                $t->char('detraccion_codigo', 3)->nullable();
                $t->decimal('detraccion_porcentaje', 5, 2)->nullable();
                $t->decimal('detraccion_monto', 12, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cpe_cabecera', 'detraccion_codigo')) {
            Schema::table('cpe_cabecera', fn (Blueprint $t) => $t->dropColumn(['detraccion_codigo', 'detraccion_porcentaje', 'detraccion_monto']));
        }
        if (Schema::hasColumn('empresa', 'detraccion_cuenta')) {
            Schema::table('empresa', fn (Blueprint $t) => $t->dropColumn(['detraccion_cuenta', 'detraccion_codigo', 'detraccion_auto']));
        }
    }
};
