<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Mis sedes": torre de control, liga de sucursales, catálogo central, reparto de mercadería y cliente único.
 * Crea la tabla de precios programados y la opción del menú, que se da solo a los administradores de empresas con más
 * de una sede. No toca ventas, stock ni caja.
 */
return new class extends Migration
{
    private const URL = '/sedes';

    public function up(): void
    {
        if (! Schema::hasTable('sedes_precios_programados')) {
            Schema::create('sedes_precios_programados', function (Blueprint $t) {
                $t->id();
                $t->string('IdEmpresa', 11)->index();
                $t->unsignedBigInteger('IdProducto');
                $t->string('pronom', 200);
                $t->decimal('precio', 12, 2);
                $t->dateTime('desde');
                $t->dateTime('hasta')->nullable();
                $t->string('estado', 10)->default('PENDIENTE')->index(); // PENDIENTE | APLICADO | HECHO | TERMINADO | ANULADO
                $t->json('anteriores')->nullable();                     // precio que tenía cada sede, para volver al terminar la promoción
                $t->dateTime('aplicado_at')->nullable();
                $t->unsignedInteger('IdUsuario')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('modulos')) {
            return;
        }
        $grupo = DB::table('modulos')->where('mod_url', '/dashboard')->value('mod_gen') ?? 'Principal';
        $id = DB::table('modulos')->where('mod_url', self::URL)->value('mod_id')
            ?? DB::table('modulos')->insertGetId(['mod_nom' => 'Mis sedes', 'mod_url' => self::URL, 'mod_gen' => $grupo]);
        if (! Schema::hasTable('modulos_usuario') || ! Schema::hasTable('role_user') || ! Schema::hasTable('empresa_negocios')) {
            return;
        }
        $empresas = DB::table('empresa_negocios')->groupBy('IdEmpresa')->havingRaw('COUNT(*) > 1')->pluck('IdEmpresa');
        $usuarios = DB::table('users as u')->join('role_user as r', 'r.user_IdUsuario', '=', 'u.IdUsuario')->where('r.role_id', 2)
            ->whereIn('u.IdEmpresa', $empresas)->pluck('u.IdUsuario')->unique();
        foreach ($usuarios as $usuario) {
            if (! DB::table('modulos_usuario')->where('user_IdUsuario', $usuario)->where('mod_id', $id)->exists()) {
                DB::table('modulos_usuario')->insert(['user_IdUsuario' => $usuario, 'mod_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('modulos')->where('mod_url', self::URL)->pluck('mod_id');
        DB::table('modulos_usuario')->whereIn('mod_id', $ids)->delete();
        DB::table('modulos')->whereIn('mod_id', $ids)->delete();
        Schema::dropIfExists('sedes_precios_programados');
    }
};
