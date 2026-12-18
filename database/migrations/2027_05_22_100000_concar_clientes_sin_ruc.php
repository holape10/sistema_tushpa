<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** CONCAR: boletas al contado detalladas por DNI (como hasta ahora) o todas al anexo de "clientes varios" */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('concar_config') && ! Schema::hasColumn('concar_config', 'clientes_sin_ruc')) {
            Schema::table('concar_config', fn (Blueprint $t) => $t->string('clientes_sin_ruc', 6)->default('DNI'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('concar_config', 'clientes_sin_ruc')) {
            Schema::table('concar_config', fn (Blueprint $t) => $t->dropColumn('clientes_sin_ruc'));
        }
    }
};
