<?php

namespace App\Support\Impresion;

use App\Http\Controllers\ReporteController;
use Dompdf\Adapter\CPDF;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * PDF de un reporte con miles de filas, escrito directo sobre el lienzo (sin pasar por HTML): el PDF en HTML de Dompdf
 * tarda minutos y se acaba la memoria del servidor con 3,000 filas; así salen 20,000 en segundos. Mismo aspecto que el
 * PDF de siempre: logo, título, empresa, periodo, resumen, cabecera en cada página, filas alternas, grupos y totales.
 */
class TablaPdf
{
    private const MARGEN = 28;

    private const LETRA = 7;

    private const FILA = 12;

    private const AZUL = [0.192, 0.180, 0.506];

    private const GRIS = [0.122, 0.161, 0.216];

    private const TENUE = [0.612, 0.639, 0.686];

    private CPDF $lienzo;

    private string $normal;

    private string $negrita;

    private float $y = 0;

    /** @var array<string, float> ancho de cada columna */
    private array $anchos = [];

    /**
     * @param  array{titulo: string, columnas: array<string, array{0: string, 1: string}>, filas: array<int, array>, totales?: array, resumen?: array, nota?: ?string}  $r
     */
    public static function generar(array $r, string $desde, string $hasta, string $sucursal, ?object $empresa, ?string $logo): string
    {
        return (new self)->dibujar($r, $desde, $hasta, $sucursal, $empresa, $logo);
    }

    private function dibujar(array $r, string $desde, string $hasta, string $sucursal, ?object $empresa, ?string $logo): string
    {
        $opciones = new Options;
        $opciones->set('defaultFont', 'DejaVu Sans');
        $opciones->set('isRemoteEnabled', false);
        $dompdf = new Dompdf($opciones);
        $this->lienzo = new CPDF('a4', count($r['columnas']) > 6 ? 'landscape' : 'portrait', $dompdf);
        $metricas = $dompdf->getFontMetrics();
        $this->normal = $metricas->getFont('DejaVu Sans', 'normal');
        $this->negrita = $metricas->getFont('DejaVu Sans', 'bold');

        $columnas = $r['columnas'];
        $filas = $r['filas'] ?? [];
        $this->anchos = $this->anchos($columnas, $filas);

        // Encabezado del reporte (solo en la primera página)
        $this->y = self::MARGEN;
        $ancho = $this->lienzo->get_width() - 2 * self::MARGEN;
        if ($logo && is_file($logo)) {
            try {
                [$w, $h] = getimagesize($logo) ?: [0, 0];
                if ($w > 0 && $h > 0) {
                    $alto = 34;
                    $largo = min(120, $alto * $w / $h);
                    $this->lienzo->image($logo, self::MARGEN + $ancho - $largo, $this->y, $largo, $largo * $h / $w);
                }
            } catch (\Throwable) {
                // Sin logo: el reporte sale igual
            }
        }
        $this->texto(self::MARGEN, mb_strtoupper($r['titulo']), 11, self::AZUL, true);
        $this->y += 16;
        $registros = count(array_filter($filas, fn ($f) => ! isset($f['_grupo'])));
        $this->texto(self::MARGEN, trim(($empresa->NomEmpresa ?? '').' · RUC '.($empresa->IdEmpresa ?? '').' · '.$sucursal), self::LETRA + 0.5, self::GRIS, true);
        $this->y += 11;
        $this->texto(self::MARGEN, 'Del '.date('d/m/Y', strtotime($desde)).' al '.date('d/m/Y', strtotime($hasta)).' · '.number_format($registros).' registro(s)', self::LETRA + 0.5, self::GRIS);
        $this->y += 13;
        $this->lienzo->line(self::MARGEN, $this->y, self::MARGEN + $ancho, $this->y, self::AZUL, 1.5);
        $this->y += 6;
        if (! empty($r['resumen'])) {
            $x = self::MARGEN;
            foreach ($r['resumen'] as $res) {
                $txt = $res[0].': '.(isset($res[2]) ? 'S/ '.number_format((float) $res[1], 2) : $res[1]);
                $w = $this->lienzo->get_text_width($txt, $this->negrita, self::LETRA) + 12;
                if ($x + $w > self::MARGEN + $ancho) {
                    $x = self::MARGEN;
                    $this->y += 16;
                }
                $this->lienzo->filled_rectangle($x, $this->y, $w, 13, [0.933, 0.949, 1]);
                $this->texto($x + 6, $txt, self::LETRA, self::GRIS, true, 3);
                $x += $w + 5;
            }
            $this->y += 20;
        }

        $this->cabecera($columnas);
        if (! $filas) {
            $this->fila(['Sin datos en el periodo.'], [$ancho], [false], false, self::TENUE);
        }
        $par = false;
        foreach ($filas as $f) {
            $this->siHaceFalta($columnas);
            if (isset($f['_grupo'])) {
                $this->lienzo->filled_rectangle(self::MARGEN, $this->y, $ancho, self::FILA, [0.945, 0.961, 0.976]);
                $ultima = array_key_last($this->anchos);
                $this->fila([$f['_grupo'], isset($f['_grupo_total']) ? ReporteController::texto($f['_grupo_total'], 'money') : ''],
                    [$ancho - $this->anchos[$ultima], $this->anchos[$ultima]], [false, true], true);
                $par = false;

                continue;
            }
            if ($par) {
                $this->lienzo->filled_rectangle(self::MARGEN, $this->y, $ancho, self::FILA, [0.976, 0.980, 0.984]);
            }
            $par = ! $par;
            $valores = $derecha = [];
            foreach ($columnas as $k => [, $tipo]) {
                $valores[] = ReporteController::texto($f[$k] ?? '', $tipo);
                $derecha[] = $this->esNumero($tipo);
            }
            $this->fila($valores, array_values($this->anchos), $derecha, false);
            $this->lienzo->line(self::MARGEN, $this->y, self::MARGEN + $ancho, $this->y, [0.898, 0.906, 0.922], 0.4);
        }

        if ($filas) {
            $this->siHaceFalta($columnas);
            $this->lienzo->filled_rectangle(self::MARGEN, $this->y, $ancho, self::FILA + 2, [0.878, 0.906, 1]);
            $this->lienzo->line(self::MARGEN, $this->y, self::MARGEN + $ancho, $this->y, self::AZUL, 1);
            $valores = [];
            $i = 0;
            foreach ($columnas as $k => [, $tipo]) {
                $valores[] = $i++ === 0 ? 'TOTALES' : (isset($r['totales'][$k]) ? ReporteController::texto($r['totales'][$k], $tipo) : '');
            }
            $this->fila($valores, array_values($this->anchos), array_fill(0, count($valores), true), true);
        }
        if (! empty($r['nota'])) {
            $this->y += 6;
            $this->texto(self::MARGEN, (string) $r['nota'], self::LETRA, [0.706, 0.325, 0.035]);
        }

        // Pie de cada página
        $pie = 'Generado el '.now()->format('d/m/Y H:i').' · Sistema '.config('marca.nombre').' · Página {PAGE_NUM} de {PAGE_COUNT}';
        $this->lienzo->page_text(self::MARGEN + $ancho - $this->lienzo->get_text_width(str_replace(['{PAGE_NUM}', '{PAGE_COUNT}'], '000', $pie), $this->normal, 6.5),
            $this->lienzo->get_height() - self::MARGEN + 8, $pie, $this->normal, 6.5, self::TENUE);

        return $this->lienzo->output();
    }

    /** Cabecera azul de la tabla (se repite en cada página) */
    private function cabecera(array $columnas): void
    {
        $ancho = array_sum($this->anchos);
        $this->lienzo->filled_rectangle(self::MARGEN, $this->y, $ancho, self::FILA + 3, self::AZUL);
        $this->fila(array_map(fn ($c) => mb_strtoupper($c[0]), array_values($columnas)), array_values($this->anchos),
            array_map(fn ($c) => $this->esNumero($c[1]), array_values($columnas)), true, [1, 1, 1], 1.5);
        $this->y += 3;
    }

    /** Página nueva si la fila ya no entra */
    private function siHaceFalta(array $columnas): void
    {
        if ($this->y + self::FILA + 2 > $this->lienzo->get_height() - self::MARGEN) {
            $this->lienzo->new_page();
            $this->y = self::MARGEN;
            $this->cabecera($columnas);
        }
    }

    /**
     * @param  array<int, string>  $valores
     * @param  array<int, float>  $anchos
     * @param  array<int, bool>  $derecha
     */
    private function fila(array $valores, array $anchos, array $derecha, bool $negrita, array $color = self::GRIS, float $arriba = 2.5): void
    {
        $x = self::MARGEN;
        $fuente = $negrita ? $this->negrita : $this->normal;
        foreach ($valores as $i => $v) {
            $w = $anchos[$i] ?? 0;
            $v = $this->recortar((string) $v, $w - 6, $fuente);
            $tx = ! empty($derecha[$i]) ? $x + $w - 3 - $this->lienzo->get_text_width($v, $fuente, self::LETRA) : $x + 3;
            $this->lienzo->text($tx, $this->y + $arriba, $v, $fuente, self::LETRA, $color);
            $x += $w;
        }
        $this->y += self::FILA;
    }

    private function texto(float $x, string $texto, float $tamano, array $color, bool $negrita = false, float $arriba = 0): void
    {
        $this->lienzo->text($x, $this->y + $arriba, $texto, $negrita ? $this->negrita : $this->normal, $tamano, $color);
    }

    /** Lo que no entra en la columna se corta con "…" */
    private function recortar(string $texto, float $maximo, string $fuente): string
    {
        if ($texto === '' || $this->lienzo->get_text_width($texto, $fuente, self::LETRA) <= $maximo) {
            return $texto;
        }
        $largo = mb_strlen($texto);
        while ($largo > 1 && $this->lienzo->get_text_width(mb_substr($texto, 0, $largo).'…', $fuente, self::LETRA) > $maximo) {
            $largo = (int) floor($largo * 0.9);
        }

        return mb_substr($texto, 0, max(1, $largo)).'…';
    }

    private function esNumero(string $tipo): bool
    {
        return in_array($tipo, ['money', 'num', 'pct'], true);
    }

    /**
     * Ancho de cada columna según su texto más largo; si no entran en la hoja se achican las de texto (los números no).
     *
     * @return array<string, float>
     */
    private function anchos(array $columnas, array $filas): array
    {
        $disponible = $this->lienzo->get_width() - 2 * self::MARGEN;
        $naturales = [];
        foreach ($columnas as $k => [$titulo, $tipo]) {
            // El texto más largo de la columna (por caracteres) y se mide solo ese
            $largo = mb_strtoupper($titulo);
            foreach ($filas as $f) {
                if (! isset($f['_grupo']) && isset($f[$k])) {
                    $v = ReporteController::texto($f[$k], $tipo);
                    if (mb_strlen($v) > mb_strlen($largo)) {
                        $largo = $v;
                    }
                }
            }
            $naturales[$k] = max(30, $this->lienzo->get_text_width($largo, $this->negrita, self::LETRA) + 8);
        }
        $total = array_sum($naturales);
        if ($total <= $disponible) {
            // Sobra espacio: se reparte entre las columnas de texto
            $textos = array_filter(array_keys($naturales), fn ($k) => ! $this->esNumero($columnas[$k][1]));
            $extra = ($disponible - $total) / max(1, count($textos) ?: count($naturales));
            foreach ($textos ?: array_keys($naturales) as $k) {
                $naturales[$k] += $extra;
            }

            return $naturales;
        }
        $numeros = array_sum(array_filter($naturales, fn ($w, $k) => $this->esNumero($columnas[$k][1]), ARRAY_FILTER_USE_BOTH));
        $textos = $total - $numeros;
        $factor = $textos > 0 ? max(0.1, ($disponible - $numeros) / $textos) : $disponible / $total;
        foreach ($naturales as $k => $w) {
            if ($textos <= 0 || ! $this->esNumero($columnas[$k][1])) {
                $naturales[$k] = $w * $factor;
            }
        }

        return $naturales;
    }
}
