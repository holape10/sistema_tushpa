<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modo discoteca (todo apagado hasta que el dueño lo active):
 *  - la pantalla para los televisores (enlace con su clave, sin usuario): ranking de mesas, celebración de botellas
 *    y la bolsa de tragos
 *  - la bolsa de tragos: cada trago con su precio más bajo y más alto
 *  - la configuración (qué se muestra, desde cuánto se celebra, la vigilancia de la noche)
 *  - el menú "Modo discoteca" para los administradores que usan Comandas
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('empresa_negocios', 'discoteca')) {
            Schema::table('empresa_negocios', function (Blueprint $t) {
                $t->json('discoteca')->nullable();
                $t->string('pantalla_token', 40)->nullable();
            });
        }
        if (! Schema::hasTable('bolsa_tragos')) {
            Schema::create('bolsa_tragos', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('id_empresa_negocio')->index();
                $t->unsignedBigInteger('IdProducto');
                $t->decimal('precio_min', 10, 2);
                $t->decimal('precio_max', 10, 2);
                $t->boolean('activo')->default(true);
                $t->timestamps();
                $t->unique(['id_empresa_negocio', 'IdProducto']);
            });
        }

        if (Schema::hasTable('modulos') && Schema::hasTable('modulos_usuario')) {
            $id = DB::table('modulos')->where('mod_url', '/discoteca')->value('mod_id');
            if (! $id) {
                $grupo = DB::table('modulos')->where('mod_url', '/comandas')->value('mod_gen') ?? 'Principal';
                $id = DB::table('modulos')->insertGetId(['mod_nom' => 'Modo discoteca', 'mod_url' => '/discoteca', 'mod_gen' => $grupo]);
            }
            $admins = DB::table('modulos_usuario as mu')->join('modulos as m', 'm.mod_id', '=', 'mu.mod_id')->where('m.mod_url', '/comandas')
                ->join('role_user as r', 'r.user_IdUsuario', '=', 'mu.user_IdUsuario')->where('r.role_id', 2)->pluck('mu.user_IdUsuario')->unique();
            foreach ($admins as $usuario) {
                if (! DB::table('modulos_usuario')->where('user_IdUsuario', $usuario)->where('mod_id', $id)->exists()) {
                    DB::table('modulos_usuario')->insert(['user_IdUsuario' => $usuario, 'mod_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('modulos')) {
            $id = DB::table('modulos')->where('mod_url', '/discoteca')->value('mod_id');
            DB::table('modulos_usuario')->where('mod_id', $id)->delete();
            DB::table('modulos')->where('mod_id', $id)->delete();
        }
        Schema::dropIfExists('bolsa_tragos');
        if (Schema::hasColumn('empresa_negocios', 'discoteca')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->dropColumn(['discoteca', 'pantalla_token']));
        }
    }
};
