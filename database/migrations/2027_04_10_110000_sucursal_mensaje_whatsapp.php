<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** El mensaje con el que la sucursal envía el comprobante por WhatsApp (vacío = el mensaje del sistema) */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('empresa_negocios', 'mensaje_whatsapp')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->text('mensaje_whatsapp')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('empresa_negocios', 'mensaje_whatsapp')) {
            Schema::table('empresa_negocios', fn (Blueprint $t) => $t->dropColumn('mensaje_whatsapp'));
        }
    }
};
