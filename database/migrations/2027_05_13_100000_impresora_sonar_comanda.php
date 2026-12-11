<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Impresora que suena (pitido o timbre en el puerto del cajón) cada vez que llega una comanda: cocina con ruido */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('configuracion_impresoras') && ! Schema::hasColumn('configuracion_impresoras', 'sonar_comanda')) {
            Schema::table('configuracion_impresoras', function (Blueprint $table) {
                $table->tinyInteger('sonar_comanda')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('configuracion_impresoras', 'sonar_comanda')) {
            Schema::table('configuracion_impresoras', function (Blueprint $table) {
                $table->dropColumn('sonar_comanda');
            });
        }
    }
};
