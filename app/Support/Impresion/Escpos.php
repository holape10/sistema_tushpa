<?php

namespace App\Support\Impresion;

/**
 * Arma los bytes ESC/POS de un ticket para impresoras térmicas (Epson y compatibles).
 * Sin dependencias: texto con tildes (página de códigos PC850), alineación, negrita, tamaños,
 * columnas, QR nativo de la impresora, logo (raster), corte y apertura de cajón.
 */
class Escpos
{
    private const ESC = "\x1B";

    private const GS = "\x1D";

    private string $buffer = '';

    /**
     * Lo mismo que va a la impresora, línea por línea y con su formato, para la vista previa en pantalla.
     *
     * @var list<array{tipo: string, texto?: string, alinear?: string, negrita?: bool, ancho?: int, alto?: int, fuente?: string, ruta?: ?string}>
     */
    private array $vista = [];

    /** @var array{alinear: string, negrita: bool, ancho: int, alto: int, fuente: string} */
    private array $estado = ['alinear' => 'izq', 'negrita' => false, 'ancho' => 1, 'alto' => 1, 'fuente' => 'a'];

    /**
     * @param  bool  $letraInvertida  ticketeras que imprimen la fuente A chica y la B grande (NES POS E804 y similares)
     */
    public function __construct(private int $columnas = 42, private bool $letraInvertida = false)
    {
        // Inicializa, elige la página de códigos PC850 (á é í ó ú ñ Ñ ° ...) y deja la letra normal pedida
        // (algunas ticketeras arrancan con la letra pequeña si no se les pide)
        $this->buffer = self::ESC.'@'.self::ESC.'t'."\x02".self::ESC.'M'.chr($letraInvertida ? 1 : 0);
    }

    /** El ticket para esa impresora (sus columnas y si tiene la letra invertida) */
    public static function para(object $impresora): self
    {
        return new self((int) $impresora->columnas, (bool) ($impresora->letra_invertida ?? false));
    }

    public function columnas(): int
    {
        return $this->columnas;
    }

    private function codificar(string $texto): string
    {
        $t = @iconv('UTF-8', 'CP850//TRANSLIT//IGNORE', $texto);

        return $t === false ? $texto : $t;
    }

    public function alinear(string $a): self
    {
        $this->buffer .= self::ESC.'a'.chr(['izq' => 0, 'centro' => 1, 'der' => 2][$a] ?? 0);
        $this->estado['alinear'] = in_array($a, ['izq', 'centro', 'der'], true) ? $a : 'izq';

        return $this;
    }

    public function negrita(bool $on = true): self
    {
        $this->buffer .= self::ESC.'E'.chr($on ? 1 : 0);
        $this->estado['negrita'] = $on;

        return $this;
    }

    /** Tamaño 1..8 de ancho y alto */
    public function tamano(int $ancho = 1, int $alto = 1): self
    {
        $this->buffer .= self::GS.'!'.chr((($ancho - 1) << 4) | ($alto - 1));
        [$this->estado['ancho'], $this->estado['alto']] = [$ancho, $alto];

        return $this;
    }

    /** Fuente A (normal) o B (pequeña, entran más letras por línea) */
    public function fuente(string $f = 'a'): self
    {
        $this->buffer .= self::ESC.'M'.chr(($f === 'b') !== $this->letraInvertida ? 1 : 0);
        $this->estado['fuente'] = $f === 'b' ? 'b' : 'a';

        return $this;
    }

    /** Caracteres por línea con la fuente B (más angosta) */
    public function columnasFuenteB(): int
    {
        return (int) round($this->columnas * 4 / 3);
    }

    public function texto(string $texto = ''): self
    {
        $this->buffer .= $this->codificar($texto)."\n";
        $this->vista[] = ['tipo' => 'texto', 'texto' => $texto] + $this->estado;

        return $this;
    }

    /** Texto largo partido en líneas del ancho del papel */
    public function parrafo(string $texto, ?int $ancho = null): self
    {
        foreach (explode("\n", wordwrap($texto, $ancho ?? $this->columnas, "\n", true)) as $l) {
            $this->texto($l);
        }

        return $this;
    }

    public function linea(string $caracter = '-'): self
    {
        return $this->texto(str_repeat($caracter, $this->columnas));
    }

    /** Texto a la izquierda y valor a la derecha en la misma línea */
    public function dosColumnas(string $izq, string $der): self
    {
        $espacio = $this->columnas - mb_strlen($der) - 1;
        $izq = mb_strlen($izq) > $espacio ? mb_substr($izq, 0, $espacio) : $izq;

        return $this->texto($izq.str_repeat(' ', max(1, $this->columnas - mb_strlen($izq) - mb_strlen($der))).$der);
    }

    /** Fila de producto: descripción (partida si es larga) y debajo cantidad x precio = total */
    public function item(string $descripcion, float $cantidad, float $precio, float $total): self
    {
        $this->parrafo($descripcion);
        $cant = rtrim(rtrim(number_format($cantidad, 2, '.', ''), '0'), '.');

        return $this->dosColumnas('  '.$cant.' x '.number_format($precio, 2), number_format($total, 2));
    }

    public function avanzar(int $lineas = 1): self
    {
        $this->buffer .= self::ESC.'d'.chr(max(0, min(255, $lineas)));
        for ($i = 0; $i < min($lineas, 3); $i++) {
            $this->vista[] = ['tipo' => 'texto', 'texto' => ''] + $this->estado;
        }

        return $this;
    }

    /** QR generado por la propia impresora (modelo 2) */
    public function qr(string $datos, int $tamano = 5): self
    {
        $this->vista[] = ['tipo' => 'qr', 'texto' => $datos] + $this->estado;
        $datos = $this->codificar($datos);
        $len = strlen($datos) + 3;
        $this->buffer .= self::GS."(k\x04\x00\x31\x41\x32\x00"                       // modelo 2
            .self::GS."(k\x03\x00\x31\x43".chr(max(1, min(16, $tamano)))            // tamaño del módulo
            .self::GS."(k\x03\x00\x31\x45\x31"                                        // corrección de error M
            .self::GS.'(k'.chr($len % 256).chr(intdiv($len, 256))."\x31\x50\x30".$datos // datos
            .self::GS."(k\x03\x00\x31\x51\x30";                                       // imprimir

        return $this;
    }

    /**
     * Código de barras Code 128 dibujado por la propia impresora (GS k), con el texto debajo.
     *
     * @param  int  $alto  alto en puntos (80 ≈ 1 cm)
     * @param  int  $modulo  ancho de la barra más delgada (2 a 6)
     */
    public function codigoBarras(string $datos, int $alto = 80, int $modulo = 2): self
    {
        $contenido = CodigoBarras::datosEscpos($datos);
        if (strlen($contenido) <= 2) {
            return $this;
        }
        $this->vista[] = ['tipo' => 'barras', 'texto' => CodigoBarras::limpiar($datos)] + $this->estado;
        $this->buffer .= self::GS.'h'.chr(max(1, min(255, $alto)))      // alto
            .self::GS.'w'.chr(max(2, min(6, $modulo)))                     // ancho del módulo
            .self::GS.'H'."\x02"                                           // texto debajo
            .self::GS.'f'."\x00"
            .self::GS.'k'."\x49".chr(min(255, strlen($contenido))).$contenido."\n";

        return $this;
    }

    /** Filas de puntos por cada bloque del logo: bloques chicos para que la ticketera no se llene ni se apague */
    private const FILAS_POR_BLOQUE = 48;

    /** Desde cuánto negro (fracción de puntos) un logo se considera "pesado" para la ticketera */
    private const LOGO_MUY_NEGRO = 0.35;

    /**
     * Logo PNG/JPG convertido a raster de 1 bit (GS v 0). Se ignora si no se puede leer.
     * Un logo muy negro y alto hace que las ticketeras con fuente débil se reinicien a medio imprimir:
     * a esos se les limita el alto; los demás salen a su tamaño de siempre. Se envía en bloques de pocas filas.
     */
    public function logo(?string $ruta, int $anchoMax = 384, int $altoMaxSiEsNegro = 220): self
    {
        if (! $ruta || ! is_file($ruta) || ! function_exists('imagecreatefromstring')) {
            return $this;
        }
        $img = @imagecreatefromstring((string) file_get_contents($ruta));
        if (! $img) {
            return $this;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $escala = min(1, $anchoMax / $w);
        if ($h * $escala > $altoMaxSiEsNegro && $this->fraccionNegra($img, $w, $h) >= self::LOGO_MUY_NEGRO) {
            $escala = min($escala, $altoMaxSiEsNegro / $h);
        }
        if ($escala < 1) {
            [$nw, $nh] = [max(1, (int) round($w * $escala)), max(1, (int) round($h * $escala))];
            $esc = imagecreatetruecolor($nw, $nh);
            imagefill($esc, 0, 0, imagecolorallocate($esc, 255, 255, 255));
            imagecopyresampled($esc, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $img = $esc;
            [$w, $h] = [$nw, $nh];
        }
        $this->alinear('centro');
        $this->vista[] = ['tipo' => 'logo', 'ruta' => $ruta] + $this->estado;
        // Varias ticketeras (Advance y otras genéricas) no centran las imágenes con ESC a: el logo salía pegado a la
        // izquierda. Se le pone el margen blanco de la izquierda dentro de la misma imagen y se manda alineado a la
        // izquierda: sale centrado en todas. Solo el margen izquierdo, para no pasarse si el papel imprime menos puntos.
        $margen = max(0, intdiv($this->puntosPapel() - $w, 2));
        if ($margen > 0) {
            $con = imagecreatetruecolor($w + $margen, $h);
            imagefill($con, 0, 0, imagecolorallocate($con, 255, 255, 255));
            imagecopy($con, $img, $margen, 0, 0, 0, $w, $h);
            [$img, $w] = [$con, $w + $margen];
            $this->buffer .= self::ESC.'a'."\x00";
        }
        $bytesFila = (int) ceil($w / 8);
        for ($desde = 0; $desde < $h; $desde += self::FILAS_POR_BLOQUE) {
            $filas = min(self::FILAS_POR_BLOQUE, $h - $desde);
            $this->buffer .= self::GS."v0\x00".chr($bytesFila % 256).chr(intdiv($bytesFila, 256)).chr($filas % 256).chr(intdiv($filas, 256))
                .$this->filasLogo($img, $w, $bytesFila, $desde, $filas);
        }
        if ($margen > 0) {
            $this->buffer .= self::ESC.'a'."\x01"; // lo que sigue, centrado como antes
        }

        return $this;
    }

    /** Puntos de ancho que imprime el papel: 58 mm (32 columnas) = 384; 80 mm = 576 */
    public function puntosPapel(): int
    {
        return $this->columnas <= 32 ? 384 : 576;
    }

    /** Fracción de puntos que salen negros (muestreando la imagen cada pocos píxeles) */
    private function fraccionNegra(\GdImage $img, int $w, int $h): float
    {
        $paso = max(1, intdiv(min($w, $h), 120));
        [$negros, $total] = [0, 0];
        for ($y = 0; $y < $h; $y += $paso) {
            for ($x = 0; $x < $w; $x += $paso) {
                $negros += $this->esNegro($img, $x, $y) ? 1 : 0;
                $total++;
            }
        }

        return $total ? $negros / $total : 0;
    }

    private function esNegro(\GdImage $img, int $x, int $y): bool
    {
        $c = imagecolorat($img, $x, $y);
        $a = ($c >> 24) & 0x7F;                       // transparencia = blanco
        $gris = ((($c >> 16) & 0xFF) * 0.3 + (($c >> 8) & 0xFF) * 0.59 + ($c & 0xFF) * 0.11);

        return $a < 64 && $gris < 128;
    }

    /** Bytes de 1 bit (negro = 1) de unas filas del logo */
    private function filasLogo(\GdImage $img, int $w, int $bytesFila, int $desde, int $filas): string
    {
        $datos = '';
        for ($y = $desde; $y < $desde + $filas; $y++) {
            for ($bx = 0; $bx < $bytesFila; $bx++) {
                $byte = 0;
                for ($b = 0; $b < 8; $b++) {
                    $x = $bx * 8 + $b;
                    if ($x < $w && $this->esNegro($img, $x, $y)) {
                        $byte |= (0x80 >> $b);
                    }
                }
                $datos .= chr($byte);
            }
        }

        return $datos;
    }

    public function cortar(): self
    {
        $this->buffer .= self::GS.'V'."\x42\x00"; // avanza y corta
        $this->vista[] = ['tipo' => 'corte'] + $this->estado;

        return $this;
    }

    /**
     * Aviso sonoro: pitido del parlante interno (ESC B, en las ticketeras que lo traen) y un pulso en los dos pines del
     * puerto del cajón, donde se conecta un timbre externo de cocina (RJ11). La que no tiene parlante lo ignora.
     * Sin el pulso cuando esa ticketera tiene un cajón de dinero (si no, cada comanda abriría la caja).
     */
    public function sonar(bool $porElCajon = true, int $veces = 3): self
    {
        $this->buffer .= self::ESC.'B'.chr(max(1, min(9, $veces))).chr(3);
        if ($porElCajon) {
            $this->buffer .= self::ESC.'p'."\x00\x19\xFA".self::ESC.'p'."\x01\x19\xFA";
        }

        return $this;
    }

    /** Pulso al cajón de dinero */
    public function abrirCajon(): self
    {
        $this->buffer .= self::ESC.'p'."\x00\x19\xFA";

        return $this;
    }

    public function bytes(): string
    {
        return $this->buffer;
    }

    /** @return list<array<string, mixed>> las líneas del ticket con su formato (vista previa) */
    public function vista(): array
    {
        return $this->vista;
    }
}
