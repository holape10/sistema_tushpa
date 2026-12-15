<?php

namespace App\Support;

use App\Models\EmpresaNegocio;
use App\Models\Producto;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\DB;

/**
 * Carta digital del restaurante: los clientes escanean el QR (general o de su mesa) y ven los platos
 * por categoría con su precio vigente, descripción e imagen. Es pública: no pide sesión.
 */
class Carta
{
    public const COLOR = '#4f46e5';

    /** Sucursal con la carta activa: la pedida o, sin número, la primera que la tenga activa */
    public static function sucursal(?int $id = null): ?EmpresaNegocio
    {
        return EmpresaNegocio::where('carta_activa', 1)->where('estado', 'Activo')
            ->when($id, fn ($q) => $q->where('id_empresa_negocio', $id))
            ->orderBy('id_empresa_negocio')->first();
    }

    /**
     * Categorías visibles con sus productos de venta (sin insumos), en el orden en que se crearon.
     *
     * @return array<int, array{id: int, nombre: string, productos: array<int, array{id: int, nombre: string, descripcion: ?string, precio: float, normal: float, img: ?string, presentaciones: array<int, array{id: int, nombre: string, precio: float, factor: float}>}>}>
     */
    public static function categorias(int $sucursal): array
    {
        $filas = DB::table('productos as p')
            ->join('categorias as c', 'c.cat_id', '=', 'p.cat_id')
            ->where('p.id_empresa_negocio', $sucursal)->where('p.proest', 'Activo')->whereNotIn('p.promocion', Producto::NO_VENDIBLES)
            ->where('c.visible', 1)
            ->orderBy('c.cat_id')->orderBy('p.IdProducto')
            ->get(['p.IdProducto', 'p.pronom', 'p.descripcion', 'p.propun', 'p.imagenproducto', 'p.cat_id', 'c.cat_nom']);
        $precios = Precios::vigentes($filas);
        $conOpciones = OpcionesPlato::conOpciones($filas->pluck('IdProducto'));
        $presentaciones = DB::table('producto_presentacion')->whereIn('IdProducto', $filas->pluck('IdProducto'))
            ->where('estado', 1)->where('precio', '>', 0)->orderBy('precio')->get(['id_presentacion', 'IdProducto', 'nombre', 'precio', 'factor'])->groupBy('IdProducto');

        return $filas->filter(fn ($p) => $precios[$p->IdProducto] > 0)
            ->groupBy('cat_id')
            ->map(fn ($productos) => [
                'id' => (int) $productos->first()->cat_id,
                'nombre' => $productos->first()->cat_nom,
                'productos' => $productos->map(fn ($p) => [
                    'id' => (int) $p->IdProducto,
                    'nombre' => $p->pronom,
                    'descripcion' => $p->descripcion,
                    'precio' => $precios[$p->IdProducto],
                    'normal' => (float) $p->propun,
                    'img' => $p->imagenproducto && is_file(public_path($p->imagenproducto)) ? asset($p->imagenproducto) : null,
                    'presentaciones' => ($presentaciones[$p->IdProducto] ?? collect())
                        ->map(fn ($x) => ['id' => (int) $x->id_presentacion, 'nombre' => $x->nombre, 'precio' => (float) $x->precio, 'factor' => (float) $x->factor])->values()->all(),
                    // Lleva entrada o arma tu trío: lo que el cliente elige al pedir (como el mozo en la comanda)
                    'opciones' => isset($conOpciones[$p->IdProducto]) ? OpcionesPlato::de((int) $p->IdProducto) : [],
                ])->values()->all(),
            ])->values()->all();
    }

    /** Enlace público de la carta (con la mesa, si es el QR de una mesa) */
    public static function url(int $sucursal, ?int $mesa = null): string
    {
        // El QR de la mesa va firmado: con la firma, el cliente puede pedir desde su mesa (si la sucursal lo permite)
        return url('/carta/'.$sucursal).($mesa ? '?mesa='.$mesa.'&k='.CartaMesa::firma($mesa) : '');
    }

    /** Código QR en SVG (sin internet ni JavaScript) */
    public static function qr(string $texto, int $tamano = 260): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle($tamano, 1), new SvgImageBackEnd));

        return preg_replace('/^<\?xml[^>]*>\s*/', '', $writer->writeString($texto));
    }

    /**
     * Horario en que recibe pedidos de fuera (delivery y recojo), por día: 1 = lunes … 7 = domingo.
     *
     * @return array<int, array{0: string, 1: string}>|null null = a toda hora
     */
    public static function horario(EmpresaNegocio $negocio): ?array
    {
        return json_decode((string) ($negocio->carta_horario ?? ''), true) ?: null;
    }

    /** ¿Recibe pedidos ahora? Si cierra pasada la medianoche (18:00 a 02:00), la madrugada cuenta como el día anterior */
    public static function abierto(EmpresaNegocio $negocio): bool
    {
        $horario = self::horario($negocio);
        if (! $horario) {
            return true;
        }
        $hora = now()->format('H:i');
        [$abre, $cierra] = $horario[now()->dayOfWeekIso] ?? [null, null];
        if ($abre !== null && $hora >= $abre && ($hora < $cierra || $cierra <= $abre)) {
            return true;
        }
        [$abreAyer, $cierraAyer] = $horario[now()->subDay()->dayOfWeekIso] ?? [null, null];

        return $abreAyer !== null && $cierraAyer <= $abreAyer && $hora < $cierraAyer;
    }

    /** "Atendemos mañana desde las 12:00 p. m." (para cuando está cerrado) */
    public static function proximaAtencion(EmpresaNegocio $negocio): string
    {
        $horario = self::horario($negocio) ?? [];
        for ($dias = 0; $dias <= 7; $dias++) {
            $dia = now()->addDays($dias);
            $abre = $horario[$dia->dayOfWeekIso][0] ?? null;
            if ($abre === null || ($dias === 0 && now()->format('H:i') >= $abre)) {
                continue;
            }
            $cuando = match ($dias) {
                0 => 'hoy', 1 => 'mañana', default => 'el '.$dia->locale('es')->dayName
            };
            [$h, $m] = explode(':', $abre);

            return "Atendemos {$cuando} desde las ".(((int) $h % 12) ?: 12).":{$m} ".((int) $h < 12 ? 'a. m.' : 'p. m.');
        }

        return '';
    }

    /** Color de la carta: el elegido por la sucursal o el índigo de TUSHPA */
    public static function color(EmpresaNegocio $negocio): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', (string) $negocio->carta_color) ? $negocio->carta_color : self::COLOR;
    }
}
