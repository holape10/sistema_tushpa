<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menú del restaurante: "Reporte: Tiempos de cocina" y "Qué preparar". Se dan a los administradores que ya tienen la
 * pantalla de cocina; en otros rubros MenuNegocio los oculta. Solo agrega opciones al menú: no toca ventas ni la cocina.
 */
return new class extends Migration
{
    private const NUEVOS = ['/reportes/tiempos-cocina' => 'Reporte: Tiempos de cocina', '/cocina/que-preparar' => 'Qué preparar'];

    public function up(): void
    {
        if (! Schema::hasTable('modulos')) {
            return;
        }
        $grupo = DB::table('modulos')->where('mod_url', '/reportes/consumo-cajas')->value('mod_gen')
            ?? DB::table('modulos')->where('mod_url', '/cocina')->value('mod_gen') ?? 'Restaurante';
        $ids = [];
        foreach (self::NUEVOS as $url => $nombre) {
            $ids[] = DB::table('modulos')->where('mod_url', $url)->value('mod_id')
                ?? DB::table('modulos')->insertGetId(['mod_nom' => $nombre, 'mod_url' => $url, 'mod_gen' => $grupo]);
        }
        if (! Schema::hasTable('modulos_usuario') || ! Schema::hasTable('role_user')) {
            return;
        }
        $usuarios = DB::table('modulos_usuario as mu')->join('modulos as m', 'm.mod_id', '=', 'mu.mod_id')->where('m.mod_url', '/cocina')
            ->join('role_user as r', 'r.user_IdUsuario', '=', 'mu.user_IdUsuario')->where('r.role_id', 2)
            ->pluck('mu.user_IdUsuario')->unique();
        foreach ($usuarios as $usuario) {
            foreach ($ids as $id) {
                if (! DB::table('modulos_usuario')->where('user_IdUsuario', $usuario)->where('mod_id', $id)->exists()) {
                    DB::table('modulos_usuario')->insert(['user_IdUsuario' => $usuario, 'mod_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('modulos')->whereIn('mod_url', array_keys(self::NUEVOS))->pluck('mod_id');
        DB::table('modulos_usuario')->whereIn('mod_id', $ids)->delete();
        DB::table('modulos')->whereIn('mod_id', $ids)->delete();
    }
};
