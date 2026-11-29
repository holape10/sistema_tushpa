<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cancelación de cada compra del SIRE: forma de pago (almaingr.FPAGO: 01 contado, 02 crédito) y N° de operación
 * (almaingr.NCHEQUE). El medio "99 CRÉDITO" de antes pasa a forma de pago 02 (el 99 queda como "otros medios").
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sire_ajustes') || Schema::hasColumn('sire_ajustes', 'fpago')) {
            return;
        }
        Schema::table('sire_ajustes', function (Blueprint $t) {
            $t->string('fpago', 2)->nullable();
            $t->string('ncheque', 15)->nullable();
        });
        if (Schema::hasColumn('sire_ajustes', 'mpago')) {
            DB::table('sire_ajustes')->where('mpago', '99')->update(['fpago' => '02', 'mpago' => null]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sire_ajustes', 'fpago')) {
            Schema::table('sire_ajustes', fn (Blueprint $t) => $t->dropColumn(['fpago', 'ncheque']));
        }
    }
};
