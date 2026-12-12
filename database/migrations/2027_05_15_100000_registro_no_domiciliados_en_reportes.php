<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reportes › Compras No Domiciliados SUNAT (8.2): solo se crea la opción del menú. No se le da a nadie aquí: igual sale
 * en la lista de reportes de Compras, y el panel la asigna a quien la pida.
 */
return new class extends Migration
{
    private const URL = '/reportes/registro-no-domiciliados';

    public function up(): void
    {
        if (! Schema::hasTable('modulos') || DB::table('modulos')->where('mod_url', self::URL)->exists()) {
            return;
        }
        DB::table('modulos')->insert(['mod_nom' => 'Reporte: Compras No Domiciliados SUNAT', 'mod_url' => self::URL,
            'mod_gen' => DB::table('modulos')->where('mod_url', '/reportes/compras')->value('mod_gen') ?? 'Compras']);
    }

    public function down(): void
    {
        $ids = DB::table('modulos')->where('mod_url', self::URL)->pluck('mod_id');
        DB::table('modulos_usuario')->whereIn('mod_id', $ids)->delete();
        DB::table('modulos')->whereIn('mod_id', $ids)->delete();
    }
};
