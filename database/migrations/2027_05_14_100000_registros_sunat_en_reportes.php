<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reportes › Registro de Ventas SUNAT (14.1) y Registro de Compras SUNAT (8.1): solo se crean las opciones del menú.
 * No se le dan a nadie aquí: igual salen en la lista de reportes de Ventas y Compras, y el panel las asigna a quien las pida.
 */
return new class extends Migration
{
    private const OPCIONES = [
        '/reportes/registro-ventas' => ['Reporte: Registro de Ventas SUNAT', '/reportes/sunat', 'Ventas'],
        '/reportes/registro-compras' => ['Reporte: Registro de Compras SUNAT', '/reportes/compras', 'Compras'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('modulos')) {
            return;
        }
        foreach (self::OPCIONES as $url => [$nombre, $vecino, $grupo]) {
            if (! DB::table('modulos')->where('mod_url', $url)->exists()) {
                DB::table('modulos')->insert(['mod_nom' => $nombre, 'mod_url' => $url,
                    'mod_gen' => DB::table('modulos')->where('mod_url', $vecino)->value('mod_gen') ?? $grupo]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('modulos')->whereIn('mod_url', array_keys(self::OPCIONES))->pluck('mod_id');
        DB::table('modulos_usuario')->whereIn('mod_id', $ids)->delete();
        DB::table('modulos')->whereIn('mod_id', $ids)->delete();
    }
};
