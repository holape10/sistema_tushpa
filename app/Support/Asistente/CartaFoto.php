<?php

namespace App\Support\Asistente;

use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Models\User;
use App\Support\ImagenProducto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Cargar la carta con foto (Productos › Cargar carta): la IA lee una hoja de la carta del restaurante y devuelve sus
 * platos con la categoría y el precio. Una foto por hoja. Solo lee: la persona revisa la lista y al aceptar se crean las
 * categorías y los platos (como Preparado) con el mismo guardado de Nuevo Producto. Cada foto cuenta como una pregunta.
 */
class CartaFoto
{
    public const EXTENSIONES = 'jpg,jpeg,png,webp';

    /** La IA achica toda foto a unos 1568 px de lado: mandarla más grande solo la hace más lenta y pesada */
    private const LADO_FOTO = 1600;

    /** Una hoja de carta trae a lo mucho unos 150 platos */
    private const MAX_PLATOS = 200;

    private const ESQUEMA = [
        'type' => 'object', 'additionalProperties' => false, 'required' => ['es_carta', 'platos', 'respuesta'],
        'properties' => [
            'es_carta' => ['type' => 'boolean', 'description' => 'false si la foto no es una carta o menú con precios'],
            'platos' => ['type' => 'array', 'items' => [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['categoria', 'nombre', 'descripcion', 'precio'],
                'properties' => [
                    'categoria' => ['type' => 'string', 'description' => 'La sección de la carta donde está, en MAYÚSCULAS: "ENTRADAS", "PLATOS DE FONDO", "BEBIDAS"'],
                    'nombre' => ['type' => 'string', 'description' => 'Nombre del plato en MAYÚSCULAS. Si tiene tamaños, uno por tamaño: "POLLO A LA BRASA 1/4", "JARRA DE CHICHA 1 L"'],
                    'descripcion' => ['type' => ['string', 'null'], 'description' => 'Lo que lleva, si la carta lo dice (corto); si no, null'],
                    'precio' => ['type' => ['number', 'null'], 'description' => 'Precio en soles de ese plato o tamaño; null si no se lee'],
                ],
            ]],
            'respuesta' => ['type' => 'string', 'description' => 'Frase corta: cuántos platos leíste o qué no se pudo leer'],
        ],
    ];

    /**
     * @return array{platos: list<array{categoria: string, nombre: string, descripcion: ?string, precio: ?float, existe: bool}>, respuesta: string}
     */
    public static function leer(User $user, UploadedFile $foto): array
    {
        if ($motivo = Asistente::bloqueoComun()) {
            throw new \RuntimeException($motivo);
        }
        $base = tempnam(sys_get_temp_dir(), 'carta');
        $temporal = $base.'.webp';
        try {
            if (! ImagenProducto::redimensionar($foto->getRealPath(), $temporal, self::LADO_FOTO, ImagenProducto::orientacion($foto->getRealPath()))) {
                throw new \RuntimeException('No se pudo abrir la foto. Toma una foto JPG o PNG.');
            }
            $imagen = base64_encode((string) file_get_contents($temporal));
        } finally {
            @unlink($temporal);
            @unlink($base);
        }
        $categorias = DB::table('categorias')->where('id_empresa_negocio', $user->id_empresa_negocio)->orderBy('cat_nom')->limit(80)->pluck('cat_nom')->implode(', ');
        $modelo = ConteoFoto::modelo();

        $uso = ['entrada' => 0, 'salida' => 0, 'lectura' => 0, 'escritura' => 0];
        $error = null;
        $datos = null;
        try {
            $r = Asistente::llamar([
                'model' => $modelo, 'maxTokens' => 12000,
                'system' => [['type' => 'text', 'text' => 'Pasas al sistema la carta de un restaurante peruano leyendo la foto de una de sus hojas. '
                    .'Devuelve TODOS los platos y bebidas que tienen precio, en el orden de la carta, cada uno con la sección (categoría) en la que está. '
                    .'Si un plato tiene varios tamaños o presentaciones con precio distinto (personal/familiar, 1/4, 1/2, entero, vaso/jarra), devuelve uno por cada tamaño con su precio. '
                    .'La foto puede estar girada o de lado: léela en el sentido del texto. Copia los nombres y precios tal como están impresos: no inventes precios; si uno no se lee, precio null. '
                    .'Si la sección se parece a una categoría existente, usa la existente. Si un plato no tiene sección a la vista, usa la sección de arriba o "CARTA". '
                    .'No incluyas textos que no son platos (horarios, teléfonos, promociones sin precio).']],
                'outputConfig' => ['format' => ['type' => 'json_schema', 'schema' => self::ESQUEMA]],
                'messages' => [['role' => 'user', 'content' => [
                    ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/webp', 'data' => $imagen]],
                    ['type' => 'text', 'text' => 'Categorías existentes: '.($categorias ?: '(ninguna)')."\n\nPasa los platos de esta hoja de la carta."],
                ]]],
                'requestOptions' => ['timeout' => 110],
            ]);
            $uso = ['entrada' => (int) ($r->usage->inputTokens ?? 0), 'salida' => (int) ($r->usage->outputTokens ?? 0),
                'lectura' => (int) ($r->usage->cacheReadInputTokens ?? 0), 'escritura' => (int) ($r->usage->cacheCreationInputTokens ?? 0)];
            $json = collect($r->content)->first(fn ($b) => $b->type === 'text')?->text;
            $datos = $r->stopReason === 'end_turn' && $json ? json_decode($json, true) : null;
            if (! is_array($datos) || empty($datos['es_carta']) || empty($datos['platos'])) {
                $error = 'No se leen platos en la foto. Tómala de frente, con buena luz y que se lean los precios.';
            }
        } catch (AuthenticationException $e) {
            report($e);
            $error = 'La clave de la IA no es válida en el servidor.';
        } catch (RateLimitException|OverloadedException $e) {
            $error = 'La IA está ocupada. Intenta de nuevo en un minuto.';
        } catch (BadRequestException $e) {
            // Se guarda el motivo real en el registro para poder corregirlo
            report($e);
            $error = 'La IA no aceptó la foto ('.mb_substr((string) ($e->getAPIMessage() ?? $e->getMessage()), 0, 120).').';
        } catch (APIStatusException $e) {
            report($e);
            $error = 'La IA no respondió (error '.($e->status ?? '?').'). Intenta de nuevo en un momento.';
        } catch (APITimeoutException $e) {
            report($e);
            $error = 'La IA demoró demasiado. Intenta de nuevo o toma la hoja en dos fotos.';
        } catch (APIConnectionException $e) {
            report($e);
            $error = 'No se pudo conectar con la IA ('.mb_substr($e->getMessage(), 0, 120).').';
        }
        Asistente::anotar($user, 'Cargar carta con foto', $modelo, $uso, 0, $error);
        if ($error) {
            throw new \RuntimeException($error);
        }

        // Lo que ya existe en la sucursal se marca: al crear se salta
        $existentes = DB::table('productos')->where('id_empresa_negocio', $user->id_empresa_negocio)->pluck('pronom')
            ->map(fn ($n) => mb_strtoupper(trim((string) $n)))->flip();
        $platos = [];
        foreach (array_slice($datos['platos'], 0, self::MAX_PLATOS) as $p) {
            $nombre = mb_strtoupper(mb_substr(trim(preg_replace('/\s+/', ' ', (string) $p['nombre'])), 0, 150));
            if ($nombre === '') {
                continue;
            }
            $descripcion = trim((string) ($p['descripcion'] ?? ''));
            $platos[] = [
                'categoria' => mb_strtoupper(mb_substr(trim((string) $p['categoria']), 0, 50)) ?: 'CARTA',
                'nombre' => $nombre,
                'descripcion' => $descripcion !== '' ? mb_substr($descripcion, 0, 250) : null,
                'precio' => $p['precio'] !== null && (float) $p['precio'] > 0 ? round((float) $p['precio'], 2) : null,
                'existe' => $existentes->has($nombre),
            ];
        }

        return ['platos' => $platos, 'respuesta' => mb_substr(trim((string) ($datos['respuesta'] ?? '')), 0, 200)];
    }
}
