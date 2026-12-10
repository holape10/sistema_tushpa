<?php

namespace App\Support\Sedes;

use App\Support\Buscar;
use App\Support\Creditos;
use App\Support\Notas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cliente único: un cliente es de la empresa, no de una sede. Sus puntos (cliente.puntos) y su crédito
 * (Creditos::estado, que suma la deuda de todas las sedes) ya valen en cualquier sucursal; aquí se ve todo junto:
 * cuánto compra en cada sede, sus puntos ganados y canjeados en cada una, lo que debe y sus últimas compras.
 */
class ClienteUnico
{
    /** @return Collection<int, object> clientes de la empresa que coinciden con lo buscado */
    public static function buscar(string $ruc, string $texto): Collection
    {
        $texto = trim($texto);
        if (mb_strlen($texto) < 2) {
            return collect();
        }

        return DB::table('cliente')->where('rucemp', $ruc)
            ->tap(fn ($q) => Buscar::palabras($q, $texto, ['clinom', 'clinum']))
            ->orderBy('clinom')->limit(20)->get(['clicod', 'clinum', 'clinom', 'telefono']);
    }

    /**
     * @return ?array{cliente: object, puntos: int, credito: array, sedes: Collection, ultimas: Collection, total: float, compras: int}
     */
    public static function ficha(string $ruc, int $clicod): ?array
    {
        $cliente = DB::table('cliente')->where('rucemp', $ruc)->where('clicod', $clicod)->first();
        if (! $cliente) {
            return null;
        }
        $sedes = DB::table('empresa_negocios')->where('IdEmpresa', $ruc)->orderBy('id_empresa_negocio')->pluck('nombre_comercial', 'id_empresa_negocio');
        // Sus compras se reconocen por el documento (ccandi), que es lo que queda en el comprobante en cualquier sede
        $compras = fn () => DB::table('cpe_cabecera as c')->where('c.IdEmpresa', $ruc)->where('c.ccandi', $cliente->clinum)->whereNull('c.ccabaj');
        $porSede = $compras()->groupBy('c.id_empresa_negocio')
            ->selectRaw('c.id_empresa_negocio as sede, SUM('.Notas::SIGNO_SQL.' * c.ccaitv) as total, SUM(c.tdocod <> \'07\') as compras, MAX(c.fecha_hora) as ultima')
            ->get()->keyBy('sede');
        $puntos = Schema::hasTable('fid_movimientos') ? DB::table('fid_movimientos')->where('clicod', $clicod)->groupBy('id_empresa_negocio')
            ->selectRaw('id_empresa_negocio as sede, SUM(CASE WHEN puntos > 0 THEN puntos ELSE 0 END) as ganados, SUM(CASE WHEN tipo = \'CANJE\' THEN -puntos ELSE 0 END) as canjeados')
            ->get()->keyBy('sede') : collect();
        $deudas = Schema::hasTable('cuentas_cobrar') ? DB::table('cuentas_cobrar as cc')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'cc.IdCpe_cabecera')
            ->where('c.IdEmpresa', $ruc)->where('c.ccandi', $cliente->clinum)->whereIn('cc.estado_cob', ['PENDIENTE', 'PARCIAL'])->where('cc.saldo', '>', 0)
            ->groupBy('c.id_empresa_negocio')->selectRaw('c.id_empresa_negocio as sede, SUM(cc.saldo) as deuda')->pluck('deuda', 'sede') : collect();

        $filas = $sedes->map(fn ($nombre, $id) => (object) [
            'id' => (int) $id, 'nombre' => (string) $nombre,
            'total' => round((float) ($porSede[$id]->total ?? 0), 2), 'compras' => (int) ($porSede[$id]->compras ?? 0),
            'ultima' => $porSede[$id]->ultima ?? null,
            'ganados' => (int) ($puntos[$id]->ganados ?? 0), 'canjeados' => (int) ($puntos[$id]->canjeados ?? 0),
            'deuda' => round((float) ($deudas[$id] ?? 0), 2),
        ])->filter(fn ($f) => $f->compras || $f->ganados || $f->canjeados || $f->deuda)->sortByDesc('total')->values();

        return [
            'cliente' => $cliente,
            'puntos' => (int) ($cliente->puntos ?? 0),
            'credito' => Creditos::estado($ruc, (string) $cliente->clinum),
            'sedes' => $filas,
            'total' => round($filas->sum('total'), 2),
            'compras' => $filas->sum('compras'),
            'ultimas' => $compras()->orderByDesc('c.fecha_hora')->limit(15)
                ->get(['c.IdCpe_cabecera', 'c.fecha_hora', 'c.tdocod', 'c.serdoc', 'c.numdoc', 'c.ccaitv', 'c.id_empresa_negocio'])
                ->each(fn ($c) => $c->sede = (string) ($sedes[$c->id_empresa_negocio] ?? '')),
            'favoritos' => DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
                ->where('c.IdEmpresa', $ruc)->where('c.ccandi', $cliente->clinum)->whereNull('c.ccabaj')->whereNotIn('c.tdocod', ['07', '08'])
                ->groupBy('d.cdedes')->orderByDesc(DB::raw('SUM(d.cdecan)'))->limit(5)
                ->get([DB::raw('d.cdedes as nombre'), DB::raw('SUM(d.cdecan) as cantidad')]),
        ];
    }
}
