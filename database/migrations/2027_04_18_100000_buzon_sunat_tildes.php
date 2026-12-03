<?php

use App\Support\Sunat\BuzonSol;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Buzón SUNAT: las notificaciones ya leídas con las tildes dañadas ("NotificaciÃ³n") quedan bien escritas, con su tipo,
 * número y si es urgente (antes no se reconocían por las tildes).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('buzon_sunat')) {
            return;
        }
        foreach (DB::table('buzon_sunat')->where(fn ($q) => $q->where('asunto', 'like', '%Ã%')->orWhere('asunto', 'like', '%Â%'))->get() as $f) {
            $asunto = BuzonSol::reparar((string) $f->asunto);
            if ($asunto === $f->asunto) {
                continue;
            }
            $datos = BuzonSol::datos((string) $f->IdEmpresa, $asunto, Carbon::parse($f->fecha));
            if (DB::table('buzon_sunat')->where('IdEmpresa', $f->IdEmpresa)->where('huella', $datos['huella'])->where('id', '!=', $f->id)->exists()) {
                DB::table('buzon_sunat')->where('id', $f->id)->delete();

                continue;
            }
            DB::table('buzon_sunat')->where('id', $f->id)->update(['asunto' => $asunto, 'etiqueta' => $f->etiqueta ? BuzonSol::reparar((string) $f->etiqueta) : null] + $datos);
        }
    }

    public function down(): void
    {
        // Nada que deshacer: solo se corrigieron tildes
    }
};
