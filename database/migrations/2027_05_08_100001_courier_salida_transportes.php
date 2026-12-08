<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Encomiendas en los buses de la empresa: el manifiesto del courier puede ir en una salida de Transportes. Al marcar la
 * salida como partida, sus manifiestos se despachan solos. Solo una columna nueva y vacía.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cou_manifiestos') && ! Schema::hasColumn('cou_manifiestos', 'tra_salida_id')) {
            Schema::table('cou_manifiestos', function (Blueprint $t) {
                $t->unsignedBigInteger('tra_salida_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cou_manifiestos', 'tra_salida_id')) {
            Schema::table('cou_manifiestos', fn (Blueprint $t) => $t->dropColumn('tra_salida_id'));
        }
    }
};
