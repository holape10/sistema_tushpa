<?php

use App\Support\Unidades;
use Illuminate\Database\Migrations\Migration;

/** Unidades de botica: tableta, cápsula, blíster, vial, óvulo, supositorio y parche (las que falten) */
return new class extends Migration
{
    public function up(): void
    {
        Unidades::completar();
    }

    public function down(): void
    {
        // Se quedan: puede haber productos que ya las usan
    }
};
