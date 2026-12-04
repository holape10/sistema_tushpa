<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Boticas: principio activo, laboratorio y tipo de medicamento de cada producto (listas de la empresa), más
 * concentración, registro sanitario y código DIGEMID. Las tres opciones del menú que decían «Pronto» pasan a funcionar.
 */
return new class extends Migration
{
    private const MENU = ['Principios Activos' => '/farmacia/principios', 'Laboratorio' => '/farmacia/laboratorios', 'Tipos Medicamentos' => '/farmacia/tipos'];

    public function up(): void
    {
        if (! Schema::hasTable('farmacia_listas')) {
            Schema::create('farmacia_listas', function (Blueprint $t) {
                $t->increments('id');
                $t->string('tipo', 12);
                $t->string('nombre', 255);
                $t->string('IdEmpresa', 11);
                $t->timestamps();
                $t->unique(['IdEmpresa', 'tipo', 'nombre']);
            });
        }
        $columnas = [
            'principio_activo_id' => fn (Blueprint $t) => $t->unsignedInteger('principio_activo_id')->nullable()->index(),
            'laboratorio_id' => fn (Blueprint $t) => $t->unsignedInteger('laboratorio_id')->nullable(),
            'tipo_medicamento_id' => fn (Blueprint $t) => $t->unsignedInteger('tipo_medicamento_id')->nullable(),
            'concentracion' => fn (Blueprint $t) => $t->string('concentracion', 80)->nullable(),
            'registro_sanitario' => fn (Blueprint $t) => $t->string('registro_sanitario', 30)->nullable(),
            'codigo_digemid' => fn (Blueprint $t) => $t->string('codigo_digemid', 20)->nullable(),
        ];
        foreach ($columnas as $columna => $crear) {
            if (! Schema::hasColumn('productos', $columna)) {
                Schema::table('productos', $crear);
            }
        }

        // Menú: las opciones «Pronto» de Farmacias ya tienen su pantalla; se dan a los administradores que usan el PV Farmacia
        foreach (self::MENU as $nombre => $url) {
            $id = DB::table('modulos')->where('mod_url', $url)->value('mod_id')
                ?? DB::table('modulos')->where('mod_nom', $nombre)->where('mod_url', '#')->value('mod_id');
            $id
                ? DB::table('modulos')->where('mod_id', $id)->update(['mod_url' => $url, 'mod_gen' => 'Farmacias'])
                : DB::table('modulos')->insert(['mod_nom' => $nombre, 'mod_url' => $url, 'mod_gen' => 'Farmacias']);
        }
        $referencia = DB::table('modulos')->where('mod_url', '/pv-farmacia')->value('mod_id');
        $nuevos = DB::table('modulos')->whereIn('mod_url', array_values(self::MENU))->pluck('mod_id');
        if ($referencia) {
            $admins = DB::table('modulos_usuario as mu')->join('role_user as r', 'r.user_IdUsuario', '=', 'mu.user_IdUsuario')
                ->where('mu.mod_id', $referencia)->where('r.role_id', 2)->distinct()->pluck('mu.user_IdUsuario');
            foreach ($admins as $usuario) {
                foreach ($nuevos as $modulo) {
                    if (! DB::table('modulos_usuario')->where('user_IdUsuario', $usuario)->where('mod_id', $modulo)->exists()) {
                        DB::table('modulos_usuario')->insert(['user_IdUsuario' => $usuario, 'mod_id' => $modulo, 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        foreach (['principio_activo_id', 'laboratorio_id', 'tipo_medicamento_id', 'concentracion', 'registro_sanitario', 'codigo_digemid'] as $columna) {
            if (Schema::hasColumn('productos', $columna)) {
                Schema::table('productos', fn (Blueprint $t) => $t->dropColumn($columna));
            }
        }
        Schema::dropIfExists('farmacia_listas');
    }
};
