<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modo discoteca, segunda parte (apagado hasta activarlo):
 *  - dedicatorias: el cliente paga su mensaje (un producto "Dedicatoria" con su nota) y la caja lo aprueba para la pantalla
 *  - Rey de la noche: el box que más consumió gana un cupón para su próxima visita
 *  - el menú "Dedicatorias" para administradores y caja que usan Comandas
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dedicatorias')) {
            Schema::create('dedicatorias', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('id_empresa_negocio')->index();
                $t->unsignedInteger('ped_det_id')->unique();
                $t->string('estado', 12);                 // APROBADA | RECHAZADA
                $t->string('mensaje', 120)->nullable();
                $t->unsignedInteger('IdUsuario')->nullable();
                $t->dateTime('aprobada_at')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('reyes_noche')) {
            Schema::create('reyes_noche', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('id_empresa_negocio');
                $t->date('noche');
                $t->unsignedBigInteger('mes_id')->nullable();
                $t->string('mesa', 60);
                $t->string('zona', 60)->nullable();
                $t->decimal('total', 12, 2);
                $t->unsignedBigInteger('cupon_id')->nullable();
                $t->string('cupon_codigo', 30)->nullable();
                $t->string('telefono', 20)->nullable();
                $t->timestamps();
                $t->unique(['id_empresa_negocio', 'noche']);
            });
        }

        if (Schema::hasTable('modulos') && Schema::hasTable('modulos_usuario')) {
            $id = DB::table('modulos')->where('mod_url', '/dedicatorias')->value('mod_id');
            if (! $id) {
                $grupo = DB::table('modulos')->where('mod_url', '/comandas')->value('mod_gen') ?? 'Principal';
                $id = DB::table('modulos')->insertGetId(['mod_nom' => 'Dedicatorias', 'mod_url' => '/dedicatorias', 'mod_gen' => $grupo]);
            }
            $usuarios = DB::table('modulos_usuario as mu')->join('modulos as m', 'm.mod_id', '=', 'mu.mod_id')->where('m.mod_url', '/comandas')
                ->join('role_user as r', 'r.user_IdUsuario', '=', 'mu.user_IdUsuario')->whereIn('r.role_id', [2, 4])->pluck('mu.user_IdUsuario')->unique();
            foreach ($usuarios as $usuario) {
                if (! DB::table('modulos_usuario')->where('user_IdUsuario', $usuario)->where('mod_id', $id)->exists()) {
                    DB::table('modulos_usuario')->insert(['user_IdUsuario' => $usuario, 'mod_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('modulos')) {
            $id = DB::table('modulos')->where('mod_url', '/dedicatorias')->value('mod_id');
            DB::table('modulos_usuario')->where('mod_id', $id)->delete();
            DB::table('modulos')->where('mod_id', $id)->delete();
        }
        Schema::dropIfExists('reyes_noche');
        Schema::dropIfExists('dedicatorias');
    }
};
