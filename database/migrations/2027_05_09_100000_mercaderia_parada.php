<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menú "Reporte: Mercadería parada" (al lado del stock). Se da a los administradores que ya manejan inventarios
 * (comercio y farmacia); en otros rubros MenuNegocio lo oculta porque es propio de esos dos.
 */
return new class extends Migration
{
    private const URL = '/reportes/mercaderia-parada';

    public function up(): void
    {
        if (! Schema::hasTable('modulos')) {
            return;
        }
        $id = DB::table('modulos')->where('mod_url', self::URL)->value('mod_id');
        if (! $id) {
            $grupo = DB::table('modulos')->where('mod_url', '/kardex/stock')->value('mod_gen') ?? 'Almacén';
            $id = DB::table('modulos')->insertGetId(['mod_nom' => 'Reporte: Mercadería parada', 'mod_url' => self::URL, 'mod_gen' => $grupo]);
        }
        if (! Schema::hasTable('modulos_usuario') || ! Schema::hasTable('role_user')) {
            return;
        }
        $usuarios = DB::table('modulos_usuario as mu')->join('modulos as m', 'm.mod_id', '=', 'mu.mod_id')->where('m.mod_url', '/inventarios')
            ->join('role_user as r', 'r.user_IdUsuario', '=', 'mu.user_IdUsuario')->where('r.role_id', 2)
            ->pluck('mu.user_IdUsuario')->unique();
        foreach ($usuarios as $usuario) {
            if (! DB::table('modulos_usuario')->where('user_IdUsuario', $usuario)->where('mod_id', $id)->exists()) {
                DB::table('modulos_usuario')->insert(['user_IdUsuario' => $usuario, 'mod_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        if ($id = DB::table('modulos')->where('mod_url', self::URL)->value('mod_id')) {
            DB::table('modulos_usuario')->where('mod_id', $id)->delete();
            DB::table('modulos')->where('mod_id', $id)->delete();
        }
    }
};
