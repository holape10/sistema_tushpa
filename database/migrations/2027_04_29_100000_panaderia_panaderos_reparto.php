<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Panadería, fase 2: panaderos con su forma de pago (bolsa, ciento, turno, día, semana o mes), adelantos, bonos,
 * descuentos y pagos; y reparto a bodegas con liquidación, cobros, saldo y el precio de cada bodega.
 * Solo tablas nuevas de panadería.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pan_panaderos')) {
            Schema::create('pan_panaderos', function (Blueprint $t) {
                $t->increments('id');
                $t->string('nombre', 120);
                $t->string('documento', 15)->nullable();
                $t->string('telefono', 20)->nullable();
                $t->string('cargo', 12)->default('MAESTRO');
                $t->string('forma_pago', 8)->default('BOLSA');
                $t->decimal('tarifa', 10, 2)->default(0);
                $t->boolean('activo')->default(true);
                $t->unsignedBigInteger('id_empresa_negocio')->index();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('pan_produccion_panaderos')) {
            Schema::create('pan_produccion_panaderos', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('produccion_id')->index();
                $t->unsignedInteger('panadero_id')->index();
                $t->unsignedInteger('pago_id')->nullable()->index();
            });
        }
        if (! Schema::hasTable('pan_panadero_movimientos')) {
            Schema::create('pan_panadero_movimientos', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('panadero_id')->index();
                $t->date('fecha');
                $t->string('tipo', 10);
                $t->decimal('monto', 10, 2);
                $t->string('nota', 150)->nullable();
                $t->unsignedInteger('gasto_id')->nullable();
                $t->unsignedInteger('pago_id')->nullable()->index();
                $t->string('estado', 10)->default('ACTIVO');
                $t->unsignedInteger('IdUsuario')->nullable();
                $t->unsignedBigInteger('id_empresa_negocio')->index();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('pan_pagos')) {
            Schema::create('pan_pagos', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('panadero_id')->index();
                $t->date('desde');
                $t->date('hasta');
                $t->decimal('ganado', 12, 2)->default(0);
                $t->decimal('bonos', 12, 2)->default(0);
                $t->decimal('adelantos', 12, 2)->default(0);
                $t->decimal('descuentos', 12, 2)->default(0);
                $t->decimal('total', 12, 2)->default(0);
                $t->string('detalle', 150)->nullable();
                $t->unsignedInteger('id_med_pag')->nullable();
                $t->unsignedInteger('gasto_id')->nullable();
                $t->date('fecha');
                $t->string('estado', 10)->default('ACTIVO');
                $t->unsignedInteger('IdUsuario')->nullable();
                $t->unsignedBigInteger('id_empresa_negocio')->index();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('pan_repartos')) {
            Schema::create('pan_repartos', function (Blueprint $t) {
                $t->increments('id');
                $t->date('fecha');
                $t->string('turno', 12);
                $t->unsignedInteger('clicod')->index();
                $t->string('repartidor', 80)->nullable();
                $t->string('estado', 10)->default('RUTA');
                $t->decimal('llevado', 12, 2)->default(0);
                $t->decimal('importe', 12, 2)->default(0);
                $t->unsignedInteger('id_almacen');
                $t->string('observacion', 150)->nullable();
                $t->unsignedInteger('IdUsuario')->nullable();
                $t->unsignedBigInteger('id_empresa_negocio');
                $t->timestamp('liquidado_at')->nullable();
                $t->timestamps();
                $t->index(['id_empresa_negocio', 'fecha']);
            });
        }
        if (! Schema::hasTable('pan_reparto_detalle')) {
            Schema::create('pan_reparto_detalle', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('reparto_id')->index();
                $t->unsignedInteger('IdProducto');
                $t->decimal('llevado', 12, 2);
                $t->decimal('devuelto', 12, 2)->default(0);
                $t->decimal('malogrado', 12, 2)->default(0);
                $t->decimal('precio', 10, 4)->default(0);
                $t->decimal('importe', 12, 2)->default(0);
                $t->unsignedInteger('merma_id')->nullable();
            });
        }
        if (! Schema::hasTable('pan_cobros')) {
            Schema::create('pan_cobros', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('clicod')->index();
                $t->date('fecha');
                $t->decimal('monto', 12, 2);
                $t->unsignedInteger('id_med_pag')->nullable();
                $t->unsignedInteger('mov_caj_id')->nullable();
                $t->unsignedInteger('reparto_id')->nullable()->index();
                $t->string('nota', 150)->nullable();
                $t->string('estado', 10)->default('ACTIVO');
                $t->unsignedInteger('IdUsuario')->nullable();
                $t->unsignedBigInteger('id_empresa_negocio')->index();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('pan_precios_cliente')) {
            Schema::create('pan_precios_cliente', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('clicod');
                $t->unsignedInteger('IdProducto');
                $t->decimal('precio', 10, 4);
                $t->unsignedBigInteger('id_empresa_negocio');
                $t->unique(['clicod', 'IdProducto']);
            });
        }

        if (! Schema::hasTable('modulos')) {
            return;
        }
        $nuevos = [];
        foreach ([['Panaderos y pagos', '/panaderia/panaderos'], ['Reparto a bodegas', '/panaderia/reparto']] as [$nom, $url]) {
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
            $mods = DB::table('modulos')->whereIn('mod_url', ['/panaderia/panaderos', '/panaderia/reparto'])->pluck('mod_id');
            DB::table('modulos_usuario')->whereIn('mod_id', $mods)->delete();
            DB::table('modulos')->whereIn('mod_id', $mods)->delete();
        }
        foreach (['pan_precios_cliente', 'pan_cobros', 'pan_reparto_detalle', 'pan_repartos', 'pan_pagos', 'pan_panadero_movimientos',
            'pan_produccion_panaderos', 'pan_panaderos'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
