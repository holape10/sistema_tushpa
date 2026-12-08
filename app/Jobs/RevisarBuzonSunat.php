<?php

namespace App\Jobs;

use App\Models\Central\Cliente;
use App\Models\Empresa;
use App\Support\AvisosTelegram;
use App\Support\Colas;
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
 * una sola sesión. Con $notificacion, abre esa notificación; si no, revisa la lista del Buzón SUNAT y, si la empresa
 * revisa SUNAFIL, deja en la cola otra tarea para su casilla (cada una con su tiempo: juntas pasan el límite).
 */
class RevisarBuzonSunat implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    /** Chrome tiene hasta 4 minutos en SUNAT; lo demás (guardar, avisar por Telegram) necesita su margen */
    public int $timeout = 420;

    public function __construct(public string $base, public ?int $clienteId, public string $ruc, public ?int $notificacion = null, public string $sistema = 'SUNAT') {}

    public function handle(): void
    {
        $cliente = $this->clienteId ? Cliente::find($this->clienteId) : null;
        $sigueSunafil = false;
        $trabajo = function () use ($cliente, &$sigueSunafil) {
            $candado = Cache::lock('buzon-sunat:'.$this->ruc, 420);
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
                if ($this->notificacion) {
                    BuzonSol::leerNotificacion($empresa, $this->notificacion, $cliente);
                } elseif ($this->sistema === 'SUNAFIL') {
                    BuzonSol::revisarSunafil($empresa, $cliente);
                } else {
                    BuzonSol::revisar($empresa, $cliente, false);
                    $sigueSunafil = BuzonSol::revisaSunafil($empresa);
                }
                AvisosTelegram::enviar();
            } finally {
                $candado->release();
            }
        };
        $cliente ? Tenancy::en($this->base, $trabajo) : $trabajo();
        if ($sigueSunafil) {
            Colas::despachar(new self($this->base, $this->clienteId, $this->ruc, null, 'SUNAFIL'));
        }
    }
}
