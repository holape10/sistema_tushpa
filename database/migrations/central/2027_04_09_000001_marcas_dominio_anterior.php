<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El dominio anterior de una marca: cuando la marca cambia de dominio, sus empresas siguen abriendo también por el
 * anterior. Así la caja sin internet de cada PC (que guardó sus ventas en el navegador con la dirección anterior) puede
 * subirlas. WILCAT pasó de wilcatsystems.pe a wilcat.pe.
 */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        if (! Schema::connection('central')->hasColumn('marcas', 'dominio_anterior')) {
            Schema::connection('central')->table('marcas', function (Blueprint $t) {
                $t->string('dominio_anterior', 100)->nullable()->after('dominio');
            });
        }
        DB::connection('central')->table('marcas')->where('dominio', 'wilcat.pe')->whereNull('dominio_anterior')
            ->update(['dominio_anterior' => 'wilcatsystems.pe']);
    }

    public function down(): void
    {
        if (Schema::connection('central')->hasColumn('marcas', 'dominio_anterior')) {
            Schema::connection('central')->table('marcas', function (Blueprint $t) {
                $t->dropColumn('dominio_anterior');
            });
        }
    }
};
