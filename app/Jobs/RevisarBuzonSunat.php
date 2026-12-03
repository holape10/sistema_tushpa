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
use Illuminate\Support\Facades\DB;

/**
 * "Revisar ahora" y "Leer" del Buzón SUNAT: el Chrome que entra a SUNAT corre en el trabajador de la cola (no dentro de
 * Apache, que tarda un minuto y en el servidor no puede abrir navegadores). Nunca dos a la vez del mismo RUC: SUNAT deja
 * una sola sesión. Con $notificacion, abre esa notificación y guarda su contenido; sin ella, revisa la lista.
 */
class RevisarBuzonSunat implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public string $base, public ?int $clienteId, public string $ruc, public ?int $notificacion = null) {}

    public function handle(): void
    {
        $cliente = $this->clienteId ? Cliente::find($this->clienteId) : null;
        $trabajo = function () use ($cliente) {
            $candado = Cache::lock('buzon-sunat:'.$this->ruc, 300);
            if (! $candado->get()) {
                if ($this->notificacion) {
                    DB::table('buzon_sunat')->where('id', $this->notificacion)
                        ->update(['lectura' => 'Ya se estaba revisando este buzón: vuelve a intentar en un minuto.', 'updated_at' => now()]);
                }

                return;
            }
            try {
                $empresa = Empresa::find($this->ruc);
                if (! $empresa) {
                    return;
                }
                $this->notificacion ? BuzonSol::leerNotificacion($empresa, $this->notificacion, $cliente) : BuzonSol::revisar($empresa, $cliente);
                AvisosTelegram::enviar();
            } finally {
                $candado->release();
            }
        };
        $cliente ? Tenancy::en($this->base, $trabajo) : $trabajo();
    }
}
