<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accesos rápidos del Inicio: cuántas veces abre cada usuario cada pantalla, para mostrarle las que más usa.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('menu_uso')) {
            Schema::create('menu_uso', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('IdUsuario');
                $t->string('ruta', 120);
                $t->unsignedInteger('veces')->default(0);
                $t->dateTime('ultimo')->nullable();
                $t->unique(['IdUsuario', 'ruta']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_uso');
    }
};
