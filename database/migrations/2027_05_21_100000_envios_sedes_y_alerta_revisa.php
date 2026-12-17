<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Envíos entre sedes completos (lotes, unidades, series y qué pasó con lo que no llegó) y la alerta "Revisa esto".
 * Solo agrega: los envíos de antes se quedan como están (con las columnas nuevas vacías).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->agregar('requerimientos_detalle', [
            // Lo que salió del almacén de origen, por lote y en su unidad: [{lote, vencimiento, cantidad}]
            'lotes' => fn (Blueprint $t) => $t->text('lotes')->nullable(),
            'series' => fn (Blueprint $t) => $t->text('series')->nullable(),
            // Cuántas unidades de la sede que recibe hay en una de la que envía (1 caja = 12 unidades)
            'factor' => fn (Blueprint $t) => $t->decimal('factor', 16, 6)->nullable(),
            'costo_envio' => fn (Blueprint $t) => $t->decimal('costo_envio', 14, 4)->nullable(),
            // Lo que no llegó: VOLVIO al almacén de origen o se dio por PERDIDO (merma)
            'falta_estado' => fn (Blueprint $t) => $t->string('falta_estado', 10)->nullable(),
            'falta_por' => fn (Blueprint $t) => $t->unsignedInteger('falta_por')->nullable(),
            'falta_at' => fn (Blueprint $t) => $t->dateTime('falta_at')->nullable(),
        ]);
        $this->agregar('requerimientos', ['aviso_demora_at' => fn (Blueprint $t) => $t->dateTime('aviso_demora_at')->nullable()]);
        // En qué envío o transferencia viajó la serie por última vez (R12 = requerimiento, T34 = transferencia)
        $this->agregar('producto_series', ['envio_ref' => fn (Blueprint $t) => $t->string('envio_ref', 20)->nullable()->index()]);
        $this->agregar('users', ['telegram_revisa' => fn (Blueprint $t) => $t->boolean('telegram_revisa')->default(false)]);

        // Cada precuenta impresa con su total: si después se cobra menos, se sabe cuánto decía
        if (! Schema::hasTable('precuentas')) {
            Schema::create('precuentas', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('ped_id')->index();
                $t->unsignedBigInteger('id_empresa_negocio');
                $t->unsignedInteger('IdUsuario')->nullable();
                $t->decimal('total', 12, 2);
                $t->dateTime('creado');
                $t->index(['id_empresa_negocio', 'creado']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('precuentas');
        foreach (['requerimientos_detalle' => ['lotes', 'series', 'factor', 'costo_envio', 'falta_estado', 'falta_por', 'falta_at'],
            'requerimientos' => ['aviso_demora_at'], 'producto_series' => ['envio_ref'], 'users' => ['telegram_revisa']] as $tabla => $columnas) {
            foreach ($columnas as $columna) {
                if (Schema::hasTable($tabla) && Schema::hasColumn($tabla, $columna)) {
                    Schema::table($tabla, fn (Blueprint $t) => $t->dropColumn($columna));
                }
            }
        }
    }

    /** @param  array<string, Closure>  $columnas */
    private function agregar(string $tabla, array $columnas): void
    {
        if (! Schema::hasTable($tabla)) {
            return;
        }
        foreach ($columnas as $nombre => $crear) {
            if (! Schema::hasColumn($tabla, $nombre)) {
                Schema::table($tabla, $crear);
            }
        }
    }
};
