<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Panadería: receta por bolsa (o tanda) con su rendimiento, la producción de cada turno (saca los insumos y
 * suma los panes al almacén) y el cuadre del día. Tablas nuevas; no toca las de ventas ni el kardex.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pan_recetas')) {
            Schema::create('pan_recetas', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('IdProducto')->unique();
                $t->decimal('rendimiento', 12, 2);
                $t->string('tanda', 20)->default('BOLSA');
                $t->unsignedBigInteger('id_empresa_negocio')->index();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('pan_receta_insumos')) {
            Schema::create('pan_receta_insumos', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('receta_id')->index();
                $t->unsignedInteger('IdInsumo');
                $t->decimal('cantidad', 14, 4);
                $t->string('umecod', 5);
            });
        }
        if (! Schema::hasTable('pan_producciones')) {
            Schema::create('pan_producciones', function (Blueprint $t) {
                $t->increments('id');
                $t->date('fecha');
                $t->string('turno', 12);
                $t->unsignedInteger('IdProducto');
                $t->decimal('tandas', 10, 2);
                $t->decimal('esperado', 12, 2);
                $t->decimal('producido', 12, 2);
                $t->decimal('costo_insumos', 12, 2)->default(0);
                $t->decimal('costo_unitario', 12, 4)->default(0);
                $t->unsignedInteger('id_almacen');
                $t->unsignedInteger('IdUsuario')->nullable();
                $t->string('estado', 10)->default('ACTIVA');
                $t->string('observacion', 150)->nullable();
                $t->unsignedBigInteger('id_empresa_negocio');
                $t->timestamps();
                $t->index(['id_empresa_negocio', 'fecha']);
            });
        }
        // Lo que gastó cada producción: con esto se devuelve tal cual al anularla
        if (! Schema::hasTable('pan_produccion_insumos')) {
            Schema::create('pan_produccion_insumos', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('produccion_id')->index();
                $t->unsignedInteger('IdInsumo');
                $t->decimal('cantidad', 14, 4);
                $t->decimal('costo', 12, 4)->default(0);
            });
        }

        if (! Schema::hasTable('modulos')) {
            return;
        }
        $nuevos = [];
        foreach ([['Producción', '/panaderia/produccion'], ['Recetas por bolsa', '/panaderia/recetas'], ['Cuadre del día', '/panaderia/cuadre']] as [$nom, $url]) {
            $nuevos[] = DB::table('modulos')->where('mod_url', $url)->value('mod_id')
                ?? DB::table('modulos')->insertGetId(['mod_nom' => $nom, 'mod_url' => $url, 'mod_gen' => 'Panadería']);
        }
        // Solo los administradores con el menú de varios rubros (la demo y "Todo el menú"); el resto lo recibe con su rubro
        $amplio = DB::table('modulos')->whereIn('mod_url', ['/gimnasio', '/clinica', '/hotel', '/estacionamiento', '/socios', '/pv-grifo', '/pv-farmacia', '/prestamos', '/colegio', '/courier', '/avicola'])->pluck('mod_id');
        $admins = DB::table('role_user')->where('role_id', 2)->pluck('user_IdUsuario');
        $usuarios = DB::table('modulos_usuario')->whereIn('user_IdUsuario', $admins)->whereIn('mod_id', $amplio)
            ->groupBy('user_IdUsuario')->havingRaw('COUNT(DISTINCT mod_id) >= 3')->pluck('user_IdUsuario');
        foreach ($usuarios as $usuario) {
            foreach ($nuevos as $mod) {
                if (! DB::table('modulos_usuario')->where('user_IdUsuario', $usuario)->where('mod_id', $mod)->exists()) {
                    DB::table('modulos_usuario')->insert(['user_IdUsuario' => $usuario, 'mod_id' => $mod, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('modulos')) {
            $mods = DB::table('modulos')->where('mod_gen', 'Panadería')->pluck('mod_id');
            DB::table('modulos_usuario')->whereIn('mod_id', $mods)->delete();
            DB::table('modulos')->whereIn('mod_id', $mods)->delete();
        }
        foreach (['pan_produccion_insumos', 'pan_producciones', 'pan_receta_insumos', 'pan_recetas'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
