<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La receta de panadería pasa a ser de 1 pan (como el plato del restobar) y la producción se registra solo con los
 * panes. Las recetas por bolsa se dividen entre los panes que salían; si queda menos de 1 kg o 1 L se escribe en
 * gramos o mililitros para que se lea fácil. Los panaderos que cobraban por bolsa pasan a cobrar por ciento con la
 * misma plata: 25 por bolsa de 1000 panes = 2.50 el ciento.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pan_recetas') || ! Schema::hasTable('pan_receta_insumos')) {
            return;
        }
        $porBolsa = DB::table('pan_recetas')->where('rendimiento', '!=', 1)->get(['id', 'rendimiento', 'id_empresa_negocio']);
        $panesPorBolsa = [];
        foreach ($porBolsa as $r) {
            $rendimiento = (float) $r->rendimiento;
            if ($rendimiento <= 0) {
                continue;
            }
            $panesPorBolsa[$r->id_empresa_negocio][] = $rendimiento;
            foreach (DB::table('pan_receta_insumos')->where('receta_id', $r->id)->get() as $i) {
                $cantidad = (float) $i->cantidad / $rendimiento;
                $ume = $i->umecod;
                if (in_array($ume, ['KGM', 'LTR'], true) && $cantidad < 1) {
                    [$cantidad, $ume] = [$cantidad * 1000, $ume === 'KGM' ? 'GRM' : 'MLT'];
                }
                DB::table('pan_receta_insumos')->where('id', $i->id)->update(['cantidad' => round($cantidad, 4), 'umecod' => $ume]);
            }
            DB::table('pan_recetas')->where('id', $r->id)->update(['rendimiento' => 1, 'tanda' => 'UNIDAD', 'updated_at' => now()]);
        }
        DB::table('pan_recetas')->where('tanda', '!=', 'UNIDAD')->update(['tanda' => 'UNIDAD']);

        if (Schema::hasTable('modulos')) {
            DB::table('modulos')->where('mod_url', '/panaderia/recetas')->update(['mod_nom' => 'Recetas de pan']);
        }
        if (Schema::hasTable('pan_panaderos')) {
            foreach (DB::table('pan_panaderos')->where('forma_pago', 'BOLSA')->get(['id', 'tarifa', 'id_empresa_negocio']) as $p) {
                $panes = $panesPorBolsa[$p->id_empresa_negocio] ?? [];
                $promedio = $panes ? array_sum($panes) / count($panes) : 100;
                DB::table('pan_panaderos')->where('id', $p->id)->update([
                    'forma_pago' => 'CIENTO', 'tarifa' => round((float) $p->tarifa / ($promedio / 100), 2), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Sin vuelta atrás: las recetas por pan siguen funcionando con el código anterior (rinden 1 pan por "bolsa")
    }
};
