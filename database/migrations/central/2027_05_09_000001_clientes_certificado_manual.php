<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vencimiento del certificado puesto a mano desde el panel (por ejemplo, hasta cuándo pagó el cliente su certificado).
 * El cliente ve esta fecha; si está vacía, ve la real del certificado (cert_vence). Para firmar se usa siempre la real.
 */
return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        if (! Schema::connection('central')->hasColumn('clientes', 'cert_vence_manual')) {
            Schema::connection('central')->table('clientes', fn (Blueprint $t) => $t->date('cert_vence_manual')->nullable());
        }
    }

    public function down(): void
    {
        Schema::connection('central')->table('clientes', fn (Blueprint $t) => $t->dropColumn('cert_vence_manual'));
    }
};
