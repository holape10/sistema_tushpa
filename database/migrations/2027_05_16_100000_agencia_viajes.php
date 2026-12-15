<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Agencia de viajes: vende pasajes de otras empresas (aerolíneas, buses, lanchas) con varios pasajeros por venta, su
 * comisión y su cargo por servicio. Tablas nuevas; no toca las de ventas (el comprobante se emite como cualquier venta).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Cómo trabaja cada sucursal: cómo factura y el cargo por servicio de siempre
        if (! Schema::hasTable('agv_config')) {
            Schema::create('agv_config', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('id_empresa_negocio')->unique();
                // TOTAL: el comprobante por todo · DETALLADO: pasaje y cargo en líneas aparte · SERVICIO: solo el cargo (el pasaje lo factura la empresa)
                $t->string('modo_factura', 12)->default('TOTAL');
                $t->decimal('cargo_defecto', 10, 2)->default(0);
                $t->timestamps();
            });
        }
        // Las empresas cuyos pasajes vende, con la comisión que le pagan
        if (! Schema::hasTable('agv_proveedores')) {
            Schema::create('agv_proveedores', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('id_empresa_negocio')->index();
                $t->string('nombre', 100);
                $t->string('tipo', 12)->default('AEREO');          // AEREO · TERRESTRE · FLUVIAL · OTRO
                $t->string('emision', 12)->default('CONSOLIDADOR'); // GDS (la agencia emite) · CONSOLIDADOR · WEB
                $t->string('comision_tipo', 12)->default('NINGUNA'); // NINGUNA · PORCENTAJE (de la tarifa) · MONTO (por pasajero)
                $t->decimal('comision_valor', 10, 2)->default(0);
                $t->boolean('activo')->default(true);
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('agv_ventas')) {
            Schema::create('agv_ventas', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('id_empresa_negocio')->index();
                $t->string('codigo', 12)->unique();
                $t->unsignedBigInteger('proveedor_id');
                $t->string('origen', 80);
                $t->string('destino', 80);
                $t->dateTime('salida');
                $t->string('numero', 30)->nullable();             // vuelo o bus
                $t->dateTime('regreso')->nullable();
                $t->string('numero_regreso', 30)->nullable();
                $t->string('reserva', 30)->nullable();            // código de reserva (PNR) de la empresa
                $t->string('modo_factura', 12);
                $t->unsignedInteger('IdCpe_cabecera')->nullable()->index();
                $t->string('clinum', 15)->nullable();
                $t->string('clinom', 200)->nullable();
                $t->string('telefono', 20)->nullable();
                $t->decimal('total_pasajes', 12, 2)->default(0);  // tarifas + tasas
                $t->decimal('total_cargos', 12, 2)->default(0);
                $t->decimal('total_comision', 12, 2)->default(0);
                $t->decimal('total', 12, 2)->default(0);          // lo que paga el cliente
                $t->string('estado', 12)->default('VENDIDO');     // VENDIDO · ANULADO
                $t->date('pagado_proveedor')->nullable();         // cuándo se le pagó a la empresa
                $t->string('observacion', 300)->nullable();
                $t->unsignedInteger('IdUsuario')->nullable();
                $t->timestamps();
                $t->index(['id_empresa_negocio', 'created_at']);
            });
        }
        if (! Schema::hasTable('agv_pasajeros')) {
            Schema::create('agv_pasajeros', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('venta_id')->index();
                $t->string('tdicod', 2)->default('1');            // 1 DNI · 4 C. extranjería · 7 pasaporte · 0 sin documento (menor)
                $t->string('doc', 20)->nullable();
                $t->string('nombre', 150);
                $t->date('fecha_nac')->nullable();
                $t->string('tipo', 8)->default('ADULTO');         // ADULTO · NINO · INFANTE
                $t->string('boleto', 30)->nullable();             // número de boleto o ticket
                $t->decimal('tarifa', 10, 2)->default(0);
                $t->decimal('tasas', 10, 2)->default(0);
                $t->decimal('cargo', 10, 2)->default(0);
                $t->decimal('comision', 10, 2)->default(0);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('modulos')) {
            return;
        }
        $nuevos = [];
        foreach ([['Vender pasajes', '/agencia'], ['Empresas y comisiones', '/agencia/proveedores'], ['Reporte de la agencia', '/agencia/reporte'],
            ['Configurar agencia', '/agencia/configuracion']] as [$nom, $url]) {
            $nuevos[] = DB::table('modulos')->where('mod_url', $url)->value('mod_id')
                ?? DB::table('modulos')->insertGetId(['mod_nom' => $nom, 'mod_url' => $url, 'mod_gen' => 'Agencia de viajes']);
        }
        // Solo los administradores con el menú de varios rubros (la demo y "Todo el menú"); el resto lo recibe con su rubro
        $amplio = DB::table('modulos')->whereIn('mod_url', ['/gimnasio', '/clinica', '/hotel', '/estacionamiento', '/socios', '/pv-grifo', '/pv-farmacia', '/prestamos', '/colegio', '/courier', '/avicola'])->pluck('mod_id');
        $admins = DB::table('role_user')->where('role_id', 2)->pluck('user_IdUsuario');
        $usuarios = DB::table('modulos_usuario')->whereIn('user_IdUsuario', $admins)->whereIn('mod_id', $amplio)
            ->groupBy('user_IdUsuario')->havingRaw('COUNT(DISTINCT mod_id) >= 3')->pluck('user_IdUsuario');
        foreach ($usuarios as $usuario) {
            foreach ($nuevos as $mod) {
                if (! DB::table('modulos_usuario')->where('user_IdUsuario', $usuario)->where('mod_id', $mod)->exists()) {
                    DB::table('modulos_usuario')->insert(['user_IdUsuario' => $usuario, 'mod_id' => $mod, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('modulos')) {
            $mods = DB::table('modulos')->where('mod_gen', 'Agencia de viajes')->pluck('mod_id');
            DB::table('modulos_usuario')->whereIn('mod_id', $mods)->delete();
            DB::table('modulos')->whereIn('mod_id', $mods)->delete();
        }
        foreach (['agv_pasajeros', 'agv_ventas', 'agv_proveedores', 'agv_config'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
