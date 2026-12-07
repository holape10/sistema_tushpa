<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Panadería, fase 3: pedidos fijos de las bodegas (se cargan solos cada día), boleta o factura del reparto,
 * encargos de pastelería (tortas con fecha de entrega y adelanto) y reportes. Solo tablas de panadería.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['cpe_id' => fn (Blueprint $t) => $t->unsignedInteger('cpe_id')->nullable(),
            'fijo_id' => fn (Blueprint $t) => $t->unsignedInteger('fijo_id')->nullable()->index()] as $columna => $crear) {
            if (Schema::hasTable('pan_repartos') && ! Schema::hasColumn('pan_repartos', $columna)) {
                Schema::table('pan_repartos', $crear);
            }
        }
        if (! Schema::hasTable('pan_fijos')) {
            Schema::create('pan_fijos', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('clicod')->index();
                $t->string('turno', 12);
                $t->string('dias', 7)->default('1111111');
                $t->string('repartidor', 80)->nullable();
                $t->boolean('activo')->default(true);
                $t->unsignedBigInteger('id_empresa_negocio')->index();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('pan_fijos_detalle')) {
            Schema::create('pan_fijos_detalle', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('fijo_id')->index();
                $t->unsignedInteger('IdProducto');
                $t->decimal('cantidad', 12, 2);
            });
        }
        if (! Schema::hasTable('pan_encargos')) {
            Schema::create('pan_encargos', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('numero');
                $t->unsignedInteger('IdCpe_cabecera')->nullable();
                $t->string('clinum', 15);
                $t->string('clinom', 200);
                $t->string('telefono', 20)->nullable();
                $t->unsignedInteger('IdProducto');
                $t->decimal('cantidad', 10, 2)->default(1);
                $t->decimal('precio', 12, 2);
                $t->decimal('total', 12, 2);
                $t->string('detalle', 300)->nullable();
                $t->date('fecha_entrega');
                $t->string('hora', 5)->nullable();
                $t->string('estado', 10)->default('PENDIENTE');
                $t->unsignedInteger('IdUsuario')->nullable();
                $t->timestamp('entregado_at')->nullable();
                $t->unsignedBigInteger('id_empresa_negocio');
                $t->timestamps();
                $t->index(['id_empresa_negocio', 'fecha_entrega']);
            });
        }

        if (! Schema::hasTable('modulos')) {
            return;
        }
        $nuevos = [];
        foreach ([['Encargos y tortas', '/panaderia/encargos'], ['Reportes de panadería', '/panaderia/reportes']] as [$nom, $url]) {
            $nuevos[] = DB::table('modulos')->where('mod_url', $url)->value('mod_id')
                ?? DB::table('modulos')->insertGetId(['mod_nom' => $nom, 'mod_url' => $url, 'mod_gen' => 'Panadería']);
        }
        // Quien ya tiene el menú de panadería (su rubro o la demo) recibe también estas opciones
        $produccion = DB::table('modulos')->where('mod_url', '/panaderia/produccion')->value('mod_id');
        if ($produccion) {
            foreach (DB::table('modulos_usuario')->where('mod_id', $produccion)->pluck('user_IdUsuario') as $usuario) {
                foreach ($nuevos as $mod) {
                    if (! DB::table('modulos_usuario')->where('user_IdUsuario', $usuario)->where('mod_id', $mod)->exists()) {
                        DB::table('modulos_usuario')->insert(['user_IdUsuario' => $usuario, 'mod_id' => $mod, 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('modulos')) {
            $mods = DB::table('modulos')->whereIn('mod_url', ['/panaderia/encargos', '/panaderia/reportes'])->pluck('mod_id');
            DB::table('modulos_usuario')->whereIn('mod_id', $mods)->delete();
            DB::table('modulos')->whereIn('mod_id', $mods)->delete();
        }
        foreach (['pan_encargos', 'pan_fijos_detalle', 'pan_fijos'] as $t) {
            Schema::dropIfExists($t);
        }
        foreach (['cpe_id', 'fijo_id'] as $columna) {
            if (Schema::hasColumn('pan_repartos', $columna)) {
                Schema::table('pan_repartos', fn (Blueprint $t) => $t->dropColumn($columna));
            }
        }
    }
};
