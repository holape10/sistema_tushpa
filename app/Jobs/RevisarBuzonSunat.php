<?php

namespace App\Jobs;

use App\Models\Central\Cliente;
use App\Models\Empresa;
use App\Support\AvisosTelegram;
use App\Support\Sunat\BuzonSol;
use App\Support\Tenancy\Tenancy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;

/**
 * "Revisar ahora" del Buzón SUNAT: el Chrome que entra a SUNAT corre en el trabajador de la cola (no dentro de Apache,
 * que tarda un minuto y en el servidor no puede abrir navegadores). Nunca dos revisiones a la vez del mismo RUC:
 * SUNAT deja una sola sesión.
 */
class RevisarBuzonSunat implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public string $base, public ?int $clienteId, public string $ruc) {}

    public function handle(): void
    {
        $candado = Cache::lock('buzon-sunat:'.$this->ruc, 300);
        if (! $candado->get()) {
            return;
        }
        $cliente = $this->clienteId ? Cliente::find($this->clienteId) : null;
        try {
            $revisar = function () use ($cliente) {
                $empresa = Empresa::find($this->ruc);
                if ($empresa) {
                    BuzonSol::revisar($empresa, $cliente);
                    AvisosTelegram::enviar();
                }
            };
            $cliente ? Tenancy::en($this->base, $revisar) : $revisar();
        } finally {
            $candado->release();
        }
    }
}
