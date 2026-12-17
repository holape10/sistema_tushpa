<?php

namespace Tests\Flujos;

use App\Http\Controllers\SucursalController;
use App\Models\Empresa;
use App\Models\Producto;
use App\Support\Antiguo\Importador;
use App\Support\Colas;
use App\Support\MenusUsuarios;
use App\Support\Procesos;
use App\Support\Seguridad\Dispositivos;
use App\Support\SucursalNueva;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * Migración desde el sistema anterior (como WILCAT): un respaldo en miniatura con lo que trae uno real — productos de una
 * sola lista con precio por sucursal, stock negativo, unidades inventadas, un número de boleta repetido, respuestas de
 * SUNAT por código, notas de pedido que reinician su número cada día, turnos y kardex.
 */
class ImportarAntiguoTest extends FlujoTestCase
{
    /** Como las que carga la pantalla: antiguo_{RUC}_{fecha} (solo esas se ven desde la empresa) */
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = 'antiguo_'.$this->usuario->IdEmpresa.'_20261030_120000';
        // La base antigua se crea por otra conexión: un CREATE DATABASE en la de la prueba cerraría su transacción
        config(['database.connections.antiguo_admin' => array_merge(config('database.connections.mysql'), ['database' => null])]);
        DB::connection('antiguo_admin')->statement('DROP DATABASE IF EXISTS `'.$this->base.'`');
        DB::connection('antiguo_admin')->statement('CREATE DATABASE `'.$this->base.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        Importador::conectar($this->base);
        $this->respaldoAntiguo();
    }

    protected function tearDown(): void
    {
        DB::connection('antiguo_admin')->statement('DROP DATABASE IF EXISTS `'.$this->base.'`');
        DB::purge(Importador::CONEXION);
        Colas::$fingir = null;
        parent::tearDown();
    }

    private function respaldoAntiguo(): void
    {
        $a = DB::connection(Importador::CONEXION);
        $ruc = $this->usuario->IdEmpresa;
        $tablas = [
            'empresa_negocios' => 'id_empresa_negocio INT, IdEmpresa VARCHAR(11), nombre_comercial VARCHAR(100), FseEmpresa VARCHAR(4), FnuEmpresa VARCHAR(8),
                BseEmpresa VARCHAR(4), BnuEmpresa VARCHAR(8), FcseEmpresa VARCHAR(4), FcnuEmpresa VARCHAR(8), ProSer VARCHAR(4), ProNum VARCHAR(8)',
            'almacenes' => 'id_almacen INT, descripcion VARCHAR(50), id_empresa_negocio INT, predeterminado INT',
            'unidad_medida' => 'umecod VARCHAR(3), umenom VARCHAR(50), umecin VARCHAR(5)',
            'productos' => 'IdProducto INT, procod VARCHAR(20), pronom VARCHAR(150), umecod VARCHAR(3), propun DECIMAL(10,2), propun1 DECIMAL(10,2),
                costo DECIMAL(10,2), promocion INT, tipo INT, pro_rel INT NULL, id_empresa_negocio INT',
            'producto_empresa' => 'IdProducto INT, id_empresa_negocio INT, precio DECIMAL(10,2), precio2 DECIMAL(10,2), precio3 DECIMAL(10,2)',
            'producto_stock' => 'IdProducto INT, id_empresa_negocio INT, id_almacen INT, stock DECIMAL(10,2)',
            'medios_pagos' => 'id_med_pag INT, nom_med_pag VARCHAR(50), id_empresa_negocio INT',
            'users' => 'IdUsuario INT, name VARCHAR(50), email VARCHAR(50), password VARCHAR(100), estusu INT, id_empresa_negocio INT',
            'role_user' => 'role_id INT, user_IdUsuario INT',
            'turnos' => 'id_turno INT, IdUsuario INT, apertura DATETIME, cierre DATETIME NULL, estado VARCHAR(20), monto DECIMAL(10,2), id_empresa_negocio INT',
            'usuario_facturacion' => 'IdCpe_cabecera INT, id_turno INT',
            'cpe_cabecera' => 'IdCpe_cabecera INT, tdocod VARCHAR(2), serdoc VARCHAR(4), numdoc INT, ccafem DATE, fecha_hora DATETIME, tdicod VARCHAR(1),
                ccandi VARCHAR(15), ccanom VARCHAR(100), ccaitv DECIMAL(12,2), ccatexo DECIMAL(12,2), moncod VARCHAR(3), estadopago VARCHAR(10),
                est_sunat VARCHAR(11), estado VARCHAR(20), ccacodsun VARCHAR(5), ccabaj DATE NULL, enviado INT, facturado INT,
                IdUsuario INT, IdUsuario_ven INT, id_empresa_negocio INT',
            'cpe_detalle' => 'IdCpe_detalle INT, IdCpe_cabecera INT, IdProducto INT, cdedes VARCHAR(150), cdecan DECIMAL(12,3), cdepuni DECIMAL(12,2), umecod VARCHAR(3)',
            'venta_medio_pago' => 'IdCpe_cabecera INT, id_med_pag INT, monto DECIMAL(12,2)',
            'movimientos_productos' => 'mov_pro_id INT, IdProducto INT, cantidad DECIMAL(12,3), stock DECIMAL(12,3), mov_tip VARCHAR(1), tdocod VARCHAR(2),
                IdCpe_cabecera INT, id_almacen INT, id_empresa_negocio INT, fecha_mov DATE, fecha_hora DATETIME NULL, fecha_registro DATETIME NULL',
        ];
        foreach ($tablas as $tabla => $columnas) {
            $a->statement("CREATE TABLE {$tabla} ({$columnas})");
        }

        $a->table('empresa_negocios')->insert(['id_empresa_negocio' => 20, 'IdEmpresa' => $ruc, 'nombre_comercial' => 'QUIÑONES',
            'FseEmpresa' => 'F002', 'FnuEmpresa' => '00000050', 'BseEmpresa' => 'B002', 'BnuEmpresa' => '00000100',
            'FcseEmpresa' => 'FN01', 'FcnuEmpresa' => '00000005', 'ProSer' => 'PR02', 'ProNum' => '00000007']);
        $a->table('empresa_negocios')->insert(['id_empresa_negocio' => 22, 'IdEmpresa' => $ruc, 'nombre_comercial' => 'TIENDA 2']);
        $a->table('almacenes')->insert(['id_almacen' => 20, 'descripcion' => 'TIENDA', 'id_empresa_negocio' => 20, 'predeterminado' => 1]);
        $a->table('unidad_medida')->insert([['umecod' => 'NIU', 'umenom' => 'Unidad', 'umecin' => 'UNI'],
            ['umecod' => '3H', 'umenom' => 'Kilogramo', 'umecin' => 'KG'], ['umecod' => 'PLA', 'umenom' => 'PLANCHA', 'umecin' => 'PLA']]);
        // Una sola lista de productos (de otra sucursal): esta sucursal los tiene por su precio en producto_empresa
        $a->table('productos')->insert([
            ['IdProducto' => 1, 'procod' => '001', 'pronom' => 'CEMENTO SOL', 'umecod' => '3H', 'propun' => 30, 'propun1' => 28, 'costo' => 25, 'promocion' => 0, 'tipo' => 1, 'id_empresa_negocio' => 99],
            ['IdProducto' => 2, 'procod' => '002', 'pronom' => 'TRIPLAY', 'umecod' => 'PLA', 'propun' => 5, 'propun1' => 0, 'costo' => 3, 'promocion' => 0, 'tipo' => 1, 'id_empresa_negocio' => 99],
        ]);
        $a->table('producto_empresa')->insert([['IdProducto' => 1, 'id_empresa_negocio' => 20, 'precio' => 32, 'precio2' => 29, 'precio3' => 0],
            ['IdProducto' => 2, 'id_empresa_negocio' => 20, 'precio' => 0, 'precio2' => 0, 'precio3' => 0]]);
        $a->table('producto_stock')->insert([['IdProducto' => 1, 'id_empresa_negocio' => 20, 'id_almacen' => 20, 'stock' => -7],
            ['IdProducto' => 2, 'id_empresa_negocio' => 20, 'id_almacen' => 20, 'stock' => 15]]);
        $a->table('medios_pagos')->insert(['id_med_pag' => 12, 'nom_med_pag' => 'EFECTIVO', 'id_empresa_negocio' => null]);
        $a->table('users')->insert(['IdUsuario' => 71, 'name' => 'REYNA', 'email' => 'reyna'.$ruc, 'password' => bcrypt('clave-antigua'), 'estusu' => 1, 'id_empresa_negocio' => 20]);
        // Vendedor de la otra sucursal (22) que también vendió en esta
        $a->table('users')->insert(['IdUsuario' => 72, 'name' => 'NICOLAS', 'email' => 'nicolas'.$ruc, 'password' => bcrypt('clave-antigua'), 'estusu' => 1, 'id_empresa_negocio' => 22]);
        $a->table('role_user')->insert([['role_id' => 5, 'user_IdUsuario' => 71], ['role_id' => 5, 'user_IdUsuario' => 72]]);
        // El sistema antiguo dejó este turno abierto
        $a->table('turnos')->insert(['id_turno' => 500, 'IdUsuario' => 71, 'apertura' => '2026-10-01 08:00:00', 'cierre' => null, 'estado' => 'Aperturado',
            'monto' => 100, 'id_empresa_negocio' => 20]);

        $cpe = fn (int $id, string $td, string $serie, int $num, float $total, array $extra = []) => $extra + ['IdCpe_cabecera' => $id, 'tdocod' => $td,
            'serdoc' => $serie, 'numdoc' => $num, 'ccafem' => '2026-10-01', 'fecha_hora' => '2026-10-01 10:00:00', 'tdicod' => '1', 'ccandi' => '00000000',
            'ccanom' => 'VARIOS', 'ccaitv' => $total, 'ccatexo' => $total, 'moncod' => 'PEN', 'estadopago' => 'CONTADO', 'est_sunat' => null, 'estado' => null,
            'ccacodsun' => null, 'ccabaj' => null, 'enviado' => 1, 'facturado' => 0, 'IdUsuario' => 71, 'IdUsuario_ven' => 71, 'id_empresa_negocio' => 20];
        $a->table('cpe_cabecera')->insert([
            // La misma boleta dos veces: una anulada en 0 y la buena
            $cpe(1001, '03', 'B002', 10, 0, ['estado' => 'ANULADO', 'ccabaj' => '2026-10-01', 'ccacodsun' => '8']),
            $cpe(1002, '03', 'B002', 10, 64, ['ccacodsun' => '0']),
            // 1033: SUNAT ya la tenía registrada de un envío anterior (está aceptada); sin medio de pago guardado
            $cpe(1003, '01', 'F002', 20, 30, ['ccacodsun' => '1033', 'enviado' => 0]),
            $cpe(1004, '15', 'PR02', 7, 90),
            // Notas de pedido: una ya cobrada (su boleta ya está) y dos pendientes con el mismo número en días distintos
            $cpe(1005, '16', 'NP01', 1, 64, ['facturado' => 1]),
            $cpe(1006, '16', 'NP01', 1, 32, ['ccafem' => '2026-10-02']),
            $cpe(1007, '16', 'NP01', 1, 5, ['ccafem' => '2026-10-03']),
            $cpe(1008, '03', 'B002', 11, 32, ['ccacodsun' => '0', 'IdUsuario_ven' => 72]),
        ]);
        $a->table('cpe_detalle')->insert([
            ['IdCpe_detalle' => 1, 'IdCpe_cabecera' => 1002, 'IdProducto' => 1, 'cdedes' => 'CEMENTO SOL', 'cdecan' => 2, 'cdepuni' => 32, 'umecod' => '3H'],
            ['IdCpe_detalle' => 2, 'IdCpe_cabecera' => 1003, 'IdProducto' => 1, 'cdedes' => 'CEMENTO SOL', 'cdecan' => 1, 'cdepuni' => 30, 'umecod' => '3H'],
            ['IdCpe_detalle' => 3, 'IdCpe_cabecera' => 1006, 'IdProducto' => 1, 'cdedes' => 'CEMENTO SOL', 'cdecan' => 1, 'cdepuni' => 32, 'umecod' => '3H'],
        ]);
        $a->table('venta_medio_pago')->insert(['IdCpe_cabecera' => 1002, 'id_med_pag' => 12, 'monto' => 64]);
        $a->table('usuario_facturacion')->insert([['IdCpe_cabecera' => 1002, 'id_turno' => 500], ['IdCpe_cabecera' => 1003, 'id_turno' => 500]]);
        $a->table('movimientos_productos')->insert([
            ['mov_pro_id' => 1, 'IdProducto' => 1, 'cantidad' => 4, 'stock' => 4, 'mov_tip' => 'I', 'tdocod' => '82', 'IdCpe_cabecera' => null, 'id_almacen' => 20, 'id_empresa_negocio' => 20, 'fecha_mov' => '2026-09-30'],
            ['mov_pro_id' => 2, 'IdProducto' => 1, 'cantidad' => 9, 'stock' => -5, 'mov_tip' => 'E', 'tdocod' => '03', 'IdCpe_cabecera' => 1002, 'id_almacen' => 20, 'id_empresa_negocio' => 20, 'fecha_mov' => '2026-10-01'],
        ]);
    }

    private function importar(): array
    {
        return (new Importador)->importar($this->usuario, 20, ['secciones' => array_keys(Importador::SECCIONES), 'dia0' => 'domingo']);
    }

    /** La tabla empresa del sistema antiguo con sus credenciales SUNAT */
    private function empresaAntigua(array $datos): void
    {
        $a = DB::connection(Importador::CONEXION);
        $a->statement('CREATE TABLE empresa (IdEmpresa VARCHAR(11), wsusuario VARCHAR(255), claveSunat VARCHAR(255), passcert VARCHAR(255),
            client_id VARCHAR(100), client_secret VARCHAR(100), produccion VARCHAR(5))');
        $a->table('empresa')->insert($datos + ['IdEmpresa' => $this->usuario->IdEmpresa]);
    }

    public function test_trae_las_credenciales_sunat_y_solo_falta_subir_el_certificado(): void
    {
        // Recién creada: el usuario SOL de relleno (TUSHPA01) cuenta como no puesto
        DB::table('empresa')->where('IdEmpresa', $this->usuario->IdEmpresa)->update(['wsusuario' => 'TUSHPA01', 'claveSunat' => null, 'passcert' => null,
            'client_id' => null, 'client_secret' => null]);
        $this->empresaAntigua(['wsusuario' => 'devsoft1', 'claveSunat' => 'DevSoft1', 'passcert' => 'SAMANTA2027',
            'client_id' => '0d2aa664-0000-1111', 'client_secret' => 'I7HZfhvg1xkTKS', 'produccion' => '1']);

        $r = (new Importador)->importar($this->usuario, 20, ['secciones' => ['credenciales']]);

        $empresa = Empresa::find($this->usuario->IdEmpresa);
        $this->assertSame(['DEVSOFT1', 'DevSoft1', 'SAMANTA2027', '0d2aa664-0000-1111', 'I7HZfhvg1xkTKS'],
            [$empresa->wsusuario, $empresa->claveSunat, $empresa->passcert, $empresa->client_id, $empresa->client_secret]);
        $this->assertNotSame('DevSoft1', DB::table('empresa')->where('IdEmpresa', $this->usuario->IdEmpresa)->value('claveSunat'), 'La clave se guarda cifrada');
        $this->assertSame(5, $r['secciones']['credenciales']['actualizados']);
        $this->assertStringContainsString('Solo falta subir el certificado', implode(' ', $r['avisos']));
        $this->assertStringContainsString('PRODUCCIÓN', implode(' ', $r['avisos']));
    }

    public function test_no_pisa_lo_ya_puesto_ni_trae_las_claves_de_prueba_del_sistema_antiguo(): void
    {
        DB::table('empresa')->where('IdEmpresa', $this->usuario->IdEmpresa)->update(['client_id' => null, 'client_secret' => null, 'passcert' => null]);
        $empresa = Empresa::find($this->usuario->IdEmpresa);
        $empresa->wsusuario = 'YAPUESTO';
        $empresa->save();
        $this->empresaAntigua(['wsusuario' => 'FACTURA1', 'claveSunat' => 'Factura1', 'client_id' => 'ID-ANTIGUO']);

        (new Importador)->importar($this->usuario, 20, ['secciones' => ['credenciales']]);

        $empresa->refresh();
        $this->assertSame(['YAPUESTO', 'ID-ANTIGUO'], [$empresa->wsusuario, $empresa->client_id]);
    }

    private function importado(string $nombre): object
    {
        return DB::table('productos')->where('id_empresa_negocio', $this->sucursal)->where('pronom', $nombre)->first();
    }

    public function test_cada_sucursal_recibe_sus_productos_con_su_precio_y_unidades_oficiales_de_sunat(): void
    {
        $this->importar();

        $cemento = $this->importado('CEMENTO SOL');
        $this->assertEquals(32.0, (float) $cemento->propun, 'El precio de esta sucursal, no el general.');
        $this->assertEquals(29.0, (float) $cemento->precio2);
        $this->assertNull($cemento->precio3);
        $this->assertSame('KGM', $cemento->umecod, '3H "Kilogramo" se cambia por el código oficial.');
        $this->assertSame('NIU', $this->importado('TRIPLAY')->umecod, 'PLA no existe en SUNAT: queda como Unidad.');
        $this->assertEquals(5.0, (float) $this->importado('TRIPLAY')->propun, 'Sin precio de la sucursal, el general.');
        $this->assertFalse(DB::table('unidad_medida')->whereIn('umecod', ['3H', 'PLA'])->exists());
    }

    public function test_el_stock_queda_igual_al_antiguo_aunque_sea_negativo_con_su_kardex_historico(): void
    {
        $this->importar();

        $this->assertEquals(-7.0, $this->stock(Producto::find($this->importado('CEMENTO SOL')->IdProducto)));
        $this->assertEquals(15.0, $this->stock(Producto::find($this->importado('TRIPLAY')->IdProducto)));
        $venta = DB::table('cpe_cabecera')->where('serdoc', 'B002')->where('numdoc', 10)->value('IdCpe_cabecera');
        $this->assertSame(1, DB::table('movimientos_productos')->where('IdCpe_cabecera', $venta)->where('mov_tip', 'E')->count(),
            'El kardex antiguo queda enlazado a la venta importada.');
    }

    public function test_las_ventas_quedan_con_su_estado_sunat_vendedor_turno_y_sin_duplicados(): void
    {
        $this->importar();

        $boletas = DB::table('cpe_cabecera')->where('id_empresa_negocio', $this->sucursal)->where('serdoc', 'B002')->where('numdoc', 10)->get();
        $this->assertCount(1, $boletas);
        $this->assertEquals(64.0, (float) $boletas[0]->ccaitv, 'De la boleta repetida queda la aceptada, no la anulada en 0.');
        $this->assertSame('ACEPTADO', $boletas[0]->est_sunat);

        $factura = DB::table('cpe_cabecera')->where('serdoc', 'F002')->where('numdoc', 20)->first();
        $this->assertSame('ACEPTADO', $factura->est_sunat, '1033 = ya registrada en SUNAT antes: está aceptada.');
        $vendedora = DB::table('users')->where('email', 'reyna'.$this->usuario->IdEmpresa)->first();
        $this->assertEquals($vendedora->IdUsuario, $factura->IdUsuario_ven);
        $this->assertSame([5], DB::table('role_user')->where('user_IdUsuario', $vendedora->IdUsuario)->pluck('role_id')->map(fn ($r) => (int) $r)->all());
        $this->assertEquals(30.0, (float) DB::table('venta_medio_pago')->where('IdCpe_cabecera', $factura->IdCpe_cabecera)->sum('monto'),
            'Al contado sin medio de pago antiguo: queda cobrada en efectivo.');

        $turno = DB::table('turnos')->where('id_turno', $factura->id_turno)->first();
        $this->assertSame('CERRADO', $turno->estado, 'El turno que el sistema antiguo dejó abierto entra cerrado.');
        $this->assertEquals($vendedora->IdUsuario, $turno->IdUsuario);
    }

    public function test_las_proformas_y_solo_las_notas_de_pedido_sin_cobrar_quedan_para_la_caja(): void
    {
        $this->importar();

        $proformas = DB::table('proformas')->where('id_empresa_negocio', $this->sucursal)->orderBy('id_proforma')->get();
        $this->assertSame(['PR02-7', 'NP01-1', 'NP01-2'], $proformas->map(fn ($p) => $p->serie.'-'.$p->numero)->all(),
            'La nota de pedido cobrada no pasa; las pendientes con el mismo número reciben uno nuevo.');
        $this->assertSame(['PENDIENTE'], $proformas->pluck('estado')->unique()->values()->all());
        $this->assertSame('Nota de pedido NP01-1 del 03/10/2026', $proformas[2]->observaciones);
        $this->assertSame(1, DB::table('proforma_detalle')->where('id_proforma', $proformas[1]->id_proforma)->count());
    }

    public function test_cada_correlativo_sigue_la_serie_que_usaba_la_sucursal_antigua(): void
    {
        $this->importar();

        $s = DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->first();
        $this->assertSame(['F002', 50, 'B002', 100, 'FN01', 5, 'PR02', 7],
            [$s->FseEmpresa, (int) $s->FnuEmpresa, $s->BseEmpresa, (int) $s->BnuEmpresa, $s->SerNCF, (int) $s->NumNCF, $s->SerProforma, (int) $s->NumProforma]);
    }

    public function test_importar_dos_veces_no_duplica(): void
    {
        $this->importar();
        $this->importar();

        $this->assertSame(3, DB::table('cpe_cabecera')->where('id_empresa_negocio', $this->sucursal)->count());
        $this->assertSame(3, DB::table('proformas')->where('id_empresa_negocio', $this->sucursal)->count());
        $this->assertSame(1, DB::table('turnos')->where('id_empresa_negocio', $this->sucursal)->where('estado', 'CERRADO')->count());
    }

    public function test_desde_la_pantalla_se_importan_todas_las_sucursales_y_cada_venta_queda_con_su_vendedor(): void
    {
        $otra = DB::table('empresa_negocios')->insertGetId(['IdEmpresa' => $this->usuario->IdEmpresa, 'tipo_negocio' => 'TIENDA 2',
            'nombre_comercial' => 'TIENDA 2', 'direccion' => 'JR. PRUEBA 2', 'estado' => 'Activo']);
        DB::table('almacenes')->insert(['descripcion' => 'TIENDA 2', 'predeterminado' => 1, 'id_empresa_negocio' => $otra, 'direccion' => '-', 'ubigeo' => '']);

        // Se importa en segundo plano (aquí sin trabajador de colas, en el momento): la pantalla de avance y luego el resultado
        Colas::$fingir = false;
        $avance = $this->post(route('importar.ejecutar'), ['bd' => $this->base, 'mapa' => [20 => $this->sucursal, 22 => $otra],
            'secciones' => array_keys(Importador::SECCIONES), 'dia0' => 'domingo'])->assertRedirect();
        $proceso = DB::table('procesos')->where('tipo', 'importar')->latest('id')->first();
        $this->assertSame('LISTO', $proceso->estado, (string) $proceso->mensaje);
        $this->get($avance->headers->get('Location'))->assertOk()->assertSee(route('importar.resultado', $proceso->id), false);
        $this->get(route('importar.resultado', $proceso->id))->assertOk()->assertSee('Importación terminada')->assertSee('QUIÑONES')->assertSee('TIENDA 2');

        $nicolas = DB::table('users')->where('email', 'nicolas'.$this->usuario->IdEmpresa)->first();
        $this->assertEquals($otra, $nicolas->id_empresa_negocio, 'Cada usuario queda en su sucursal.');
        $this->assertEquals($nicolas->IdUsuario, DB::table('cpe_cabecera')->where('serdoc', 'B002')->where('numdoc', 11)->value('IdUsuario_ven'),
            'La venta de la principal hecha por el vendedor de la otra sucursal queda con su vendedor.');
    }

    public function test_la_pantalla_propone_a_que_sucursal_va_cada_sucursal_antigua(): void
    {
        $this->get(route('importar.revisar', ['bd' => $this->base]))->assertOk()
            ->assertSee('¿A qué sucursal va cada una?')->assertSee('name="mapa[20]"', false)->assertSee('name="mapa[22]"', false);
    }

    public function test_dos_sucursales_antiguas_no_pueden_ir_a_la_misma(): void
    {
        $this->post(route('importar.ejecutar'), ['bd' => $this->base, 'mapa' => [20 => $this->sucursal, 22 => $this->sucursal],
            'secciones' => ['clientes'], 'dia0' => 'domingo'])->assertSessionHasErrors('mapa');
    }

    public function test_los_usuarios_importados_solo_reciben_el_menu_de_la_empresa(): void
    {
        // El panel le dio a la empresa solo estas opciones (el menú de su administrador principal)
        $menu = DB::table('modulos')->whereIn('mod_nom', ['Inicio', 'Punto Venta', 'Proformas'])->pluck('mod_id')->all();
        DB::table('modulos_usuario')->where('user_IdUsuario', $this->usuario->IdUsuario)->delete();
        foreach ($menu as $m) {
            DB::table('modulos_usuario')->insert(['user_IdUsuario' => $this->usuario->IdUsuario, 'mod_id' => $m]);
        }

        $this->importar();

        $vendedora = DB::table('users')->where('email', 'reyna'.$this->usuario->IdEmpresa)->value('IdUsuario');
        $suyos = DB::table('modulos_usuario as mu')->join('modulos as m', 'm.mod_id', '=', 'mu.mod_id')
            ->where('mu.user_IdUsuario', $vendedora)->orderBy('m.mod_nom')->pluck('m.mod_nom')->all();
        $this->assertSame(['Inicio', 'Proformas', 'Punto Venta'], $suyos, 'Lo de su rol (vendedor) que la empresa tiene; nada más.');
    }

    public function test_recortar_quita_solo_las_opciones_que_la_empresa_no_tiene(): void
    {
        $menu = DB::table('modulos')->whereIn('mod_nom', ['Inicio', 'Punto Venta'])->pluck('mod_id')->all();
        $extra = DB::table('modulos')->where('mod_nom', 'Planillas y Boletas')->value('mod_id');
        DB::table('modulos_usuario')->where('user_IdUsuario', $this->usuario->IdUsuario)->delete();
        foreach ($menu as $m) {
            DB::table('modulos_usuario')->insert(['user_IdUsuario' => $this->usuario->IdUsuario, 'mod_id' => $m]);
        }
        $otro = $this->usuario->replicate();
        $otro->email = 'importado'.uniqid();
        $otro->save();
        DB::table('role_user')->insert(['role_id' => 2, 'user_IdUsuario' => $otro->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);
        foreach (array_merge($menu, [$extra]) as $m) {
            DB::table('modulos_usuario')->insert(['user_IdUsuario' => $otro->IdUsuario, 'mod_id' => $m]);
        }

        $this->assertSame([['usuario' => $otro->email, 'quitar' => 1]], MenusUsuarios::recortar(false));
        $this->assertSame(3, DB::table('modulos_usuario')->where('user_IdUsuario', $otro->IdUsuario)->count(), 'Sin aplicar no se toca nada.');

        MenusUsuarios::recortar(true);
        $this->assertEqualsCanonicalizing($menu, DB::table('modulos_usuario')->where('user_IdUsuario', $otro->IdUsuario)->pluck('mod_id')->map(fn ($m) => (int) $m)->all());
        $this->assertSame(2, DB::table('modulos_usuario')->where('user_IdUsuario', $this->usuario->IdUsuario)->count(), 'El administrador principal no se toca.');
    }

    public function test_hasta_fin_de_mes_entran_productos_con_el_mismo_nombre_y_distinto_codigo(): void
    {
        DB::connection(Importador::CONEXION)->table('productos')->insert(['IdProducto' => 3, 'procod' => '003', 'pronom' => 'CEMENTO SOL', 'umecod' => 'NIU',
            'propun' => 35, 'propun1' => 0, 'costo' => 26, 'promocion' => 0, 'tipo' => 1, 'id_empresa_negocio' => 20]);

        $this->importar();
        $this->importar();

        $this->assertSame(['001' => 32.0, '003' => 35.0], DB::table('productos')->where('id_empresa_negocio', $this->sucursal)->where('pronom', 'CEMENTO SOL')
            ->orderBy('procod')->pluck('propun', 'procod')->map(fn ($p) => (float) $p)->all(), 'Dos productos (cada uno con su código), sin duplicarse al repetir.');
    }

    public function test_desde_el_mes_siguiente_el_mismo_nombre_vuelve_a_ser_el_mismo_producto(): void
    {
        DB::connection(Importador::CONEXION)->table('productos')->insert(['IdProducto' => 3, 'procod' => '003', 'pronom' => 'CEMENTO SOL', 'umecod' => 'NIU',
            'propun' => 35, 'propun1' => 0, 'costo' => 26, 'promocion' => 0, 'tipo' => 1, 'id_empresa_negocio' => 20]);
        $this->travelTo('2026-12-01 09:00');

        $this->importar();

        $this->assertSame(1, DB::table('productos')->where('id_empresa_negocio', $this->sucursal)->where('pronom', 'CEMENTO SOL')->count());
    }

    public function test_las_ventas_importadas_sin_costo_toman_el_costo_del_producto(): void
    {
        $this->importar();

        $boleta = DB::table('cpe_cabecera')->where('serdoc', 'B002')->where('numdoc', 10)->value('IdCpe_cabecera');
        $this->assertEquals(25.0, (float) DB::table('cpe_detalle')->where('IdCpe_cabecera', $boleta)->value('costo'),
            'El sistema antiguo no guardó el costo: sin esto la venta salía con 100% de utilidad.');
    }

    public function test_lo_rechazado_por_sunat_entra_descartado_y_las_cuentas_con_su_estado_real(): void
    {
        $a = DB::connection(Importador::CONEXION);
        $a->table('cpe_cabecera')->insert(['IdCpe_cabecera' => 1009, 'tdocod' => '01', 'serdoc' => 'F002', 'numdoc' => 21, 'ccafem' => '2026-10-01',
            'fecha_hora' => '2026-10-01 11:00:00', 'tdicod' => '6', 'ccandi' => '20100070970', 'ccanom' => 'CLIENTE SAC', 'ccaitv' => 50, 'ccatexo' => 50,
            'moncod' => 'PEN', 'estadopago' => 'CREDITO', 'ccacodsun' => '1032', 'enviado' => 0, 'facturado' => 0, 'IdUsuario' => 71, 'IdUsuario_ven' => 71, 'id_empresa_negocio' => 20]);
        $a->statement('CREATE TABLE cuentas_cobrar (cue_cob_id INT, IdCpe_cabecera INT, total DECIMAL(12,2), abono DECIMAL(12,2), saldo DECIMAL(12,2), estado_cob VARCHAR(20), fec_ven DATE)');
        $a->table('cuentas_cobrar')->insert([
            ['cue_cob_id' => 1, 'IdCpe_cabecera' => 1003, 'total' => 30, 'abono' => 0, 'saldo' => 30, 'estado_cob' => 'pendiente', 'fec_ven' => '2026-11-01'],
            ['cue_cob_id' => 2, 'IdCpe_cabecera' => 1009, 'total' => 50, 'abono' => 0, 'saldo' => 50, 'estado_cob' => 'pendiente', 'fec_ven' => '2026-11-01'],
            ['cue_cob_id' => 3, 'IdCpe_cabecera' => 1008, 'total' => 32, 'abono' => 0, 'saldo' => 32, 'estado_cob' => 'ELIMINADO', 'fec_ven' => '2026-11-01'],
        ]);

        $avisos = $this->importar()['avisos'];

        $rechazada = DB::table('cpe_cabecera')->where('serdoc', 'F002')->where('numdoc', 21)->first();
        $this->assertSame(['RECHAZADO', 'DESCARTADO'], [$rechazada->est_sunat, $rechazada->ccabaj], 'No cuenta como venta.');
        $estado = fn (string $serie, int $num) => DB::table('cuentas_cobrar as k')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'k.IdCpe_cabecera')
            ->where('c.serdoc', $serie)->where('c.numdoc', $num)->value('k.estado_cob');
        $this->assertSame(['PENDIENTE', 'ANULADO', 'ANULADO'], [$estado('F002', 20), $estado('F002', 21), $estado('B002', 11)]);
        $this->assertTrue(collect($avisos)->contains(fn ($x) => str_contains($x, 'RECHAZADOS por SUNAT')));
    }

    public function test_los_servicios_entran_como_servicio_sin_stock_ni_kardex(): void
    {
        $a = DB::connection(Importador::CONEXION);
        $a->table('productos')->insert(['IdProducto' => 5, 'procod' => '005', 'pronom' => 'SERVICIO DE LIJA DE CHASIS', 'umecod' => 'NIU', 'propun' => 250,
            'propun1' => 0, 'costo' => 0, 'promocion' => 0, 'tipo' => 1, 'id_empresa_negocio' => 99]);
        $a->table('producto_empresa')->insert(['IdProducto' => 5, 'id_empresa_negocio' => 20, 'precio' => 250, 'precio2' => 0, 'precio3' => 0]);
        $a->table('producto_stock')->insert(['IdProducto' => 5, 'id_empresa_negocio' => 20, 'id_almacen' => 20, 'stock' => -181930]);
        $a->table('movimientos_productos')->insert(['mov_pro_id' => 9, 'IdProducto' => 5, 'cantidad' => 3, 'stock' => -181930, 'mov_tip' => 'E', 'tdocod' => '01',
            'IdCpe_cabecera' => 1003, 'id_almacen' => 20, 'id_empresa_negocio' => 20, 'fecha_mov' => '2026-10-01']);

        $avisos = $this->importar()['avisos'];

        $servicio = $this->importado('SERVICIO DE LIJA DE CHASIS');
        $this->assertSame(Producto::SERVICIO, (int) $servicio->promocion);
        $this->assertFalse(DB::table('producto_stock')->where('IdProducto', $servicio->IdProducto)->where('stock', '<>', 0)->exists(), 'Sin stock negativo.');
        $this->assertSame(0, DB::table('movimientos_productos')->where('IdProducto', $servicio->IdProducto)->count(), 'Sin kardex.');
        $this->assertTrue(collect($avisos)->contains(fn ($x) => str_contains($x, 'entraron como SERVICIO')));
    }

    public function test_las_bonificaciones_del_sistema_antiguo_entran_como_bonificacion_y_quedan_activadas(): void
    {
        $a = DB::connection(Importador::CONEXION);
        $a->table('cpe_cabecera')->insert(['IdCpe_cabecera' => 1010, 'tdocod' => '03', 'serdoc' => 'B002', 'numdoc' => 12, 'ccafem' => '2026-10-01',
            'fecha_hora' => '2026-10-01 12:00:00', 'tdicod' => '1', 'ccandi' => '00000000', 'ccanom' => 'VARIOS', 'ccaitv' => 64, 'ccatexo' => 64,
            'moncod' => 'PEN', 'estadopago' => 'CONTADO', 'ccacodsun' => '0', 'enviado' => 1, 'facturado' => 0, 'IdUsuario' => 71, 'IdUsuario_ven' => 71, 'id_empresa_negocio' => 20]);
        // El sistema antiguo guardaba la bonificación con precio 0.001 (queda en 0.00) y la línea en S/ 0
        $a->table('cpe_detalle')->insert([
            ['IdCpe_detalle' => 10, 'IdCpe_cabecera' => 1010, 'IdProducto' => 1, 'cdedes' => 'CEMENTO SOL', 'cdecan' => 2, 'cdepuni' => 32, 'umecod' => '3H'],
            ['IdCpe_detalle' => 11, 'IdCpe_cabecera' => 1010, 'IdProducto' => 2, 'cdedes' => 'TRIPLAY', 'cdecan' => 1, 'cdepuni' => 0.001, 'umecod' => 'PLA'],
        ]);

        $this->importar();

        $boleta = DB::table('cpe_cabecera')->where('serdoc', 'B002')->where('numdoc', 12)->value('IdCpe_cabecera');
        $lineas = DB::table('cpe_detalle')->where('IdCpe_cabecera', $boleta)->orderBy('IdCpe_detalle')->get();
        $this->assertSame([[0, null], [1, 'BONIFICACIÓN']], $lineas->map(fn ($l) => [(int) $l->cortesia, $l->cortesia_motivo])->all());
        $this->assertSame(1, (int) DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->value('permite_bonificaciones'),
            'Daba bonificaciones: sigue pudiendo darlas en el Punto de venta.');
    }

    public function test_una_compra_registrada_dos_veces_con_su_deuda_no_tumba_el_historial(): void
    {
        // ATENAS: la misma factura de compra dos veces en el sistema antiguo, cada una con su cuenta por pagar
        $a = DB::connection(Importador::CONEXION);
        $a->statement('CREATE TABLE compras_cabecera (com_cab_id INT, prov_id INT NULL, tdocod VARCHAR(2), com_doc_ser VARCHAR(4), com_doc_num VARCHAR(8),
            com_fec DATE, total_com DECIMAL(12,2), id_empresa_negocio INT)');
        $a->statement('CREATE TABLE cuentas_pagar (cue_pag_id INT, com_cab_id INT, total DECIMAL(12,2), abono DECIMAL(12,2), saldo DECIMAL(12,2), estado_cob VARCHAR(20), fec_ven DATE)');
        foreach ([3511, 3512] as $i => $id) {
            $a->table('compras_cabecera')->insert(['com_cab_id' => $id, 'prov_id' => null, 'tdocod' => '01', 'com_doc_ser' => 'F001', 'com_doc_num' => '00000777',
                'com_fec' => '2026-10-01', 'total_com' => 500, 'id_empresa_negocio' => 20]);
            $a->table('cuentas_pagar')->insert(['cue_pag_id' => $i + 1, 'com_cab_id' => $id, 'total' => 500, 'abono' => 0, 'saldo' => 500,
                'estado_cob' => 'pendiente', 'fec_ven' => '2026-11-01']);
        }

        $r = $this->importar();

        $this->assertArrayNotHasKey('error', $r['secciones']['historial'] ?? [], implode(' | ', $r['avisos']));
        $compra = DB::table('compras_cabecera')->where('id_empresa_negocio', $this->sucursal)->where('com_doc_ser', 'F001')->pluck('com_cab_id');
        $this->assertCount(1, $compra, 'La factura repetida entra una sola vez');
        $this->assertSame(1, DB::table('cuentas_pagar')->where('com_cab_id', $compra[0])->count(), 'Con una sola deuda');
        $this->assertTrue(DB::table('cpe_cabecera')->where('id_empresa_negocio', $this->sucursal)->where('serdoc', 'B002')->exists(), 'Y las ventas sí entran');
    }

    public function test_las_ventas_sin_turno_ni_medio_de_pago_no_tumban_el_historial(): void
    {
        // Contado, sin medio de pago guardado y sin turno de caja en el sistema antiguo (EPC tenía miles así)
        $a = DB::connection(Importador::CONEXION);
        $a->table('cpe_cabecera')->insert(['IdCpe_cabecera' => 1011, 'tdocod' => '03', 'serdoc' => 'B002', 'numdoc' => 13, 'ccafem' => '2026-10-02',
            'fecha_hora' => '2026-10-02 09:00:00', 'tdicod' => '1', 'ccandi' => '00000000', 'ccanom' => 'VARIOS', 'ccaitv' => 32, 'ccatexo' => 32,
            'moncod' => 'PEN', 'estadopago' => 'CONTADO', 'ccacodsun' => '0', 'enviado' => 1, 'facturado' => 0, 'IdUsuario' => 71, 'IdUsuario_ven' => 71, 'id_empresa_negocio' => 20]);
        $a->table('cpe_detalle')->insert(['IdCpe_detalle' => 12, 'IdCpe_cabecera' => 1011, 'IdProducto' => 1, 'cdedes' => 'CEMENTO SOL', 'cdecan' => 1, 'cdepuni' => 32, 'umecod' => '3H']);
        // Sola: MySQL rechaza el turno vacío cuando la fila va sola (en grupo la dejaba pasar, por eso no se veía antes)
        $a->table('cpe_cabecera')->where('IdCpe_cabecera', '<>', 1011)->whereIn('tdocod', ['01', '03'])->delete();

        $r = $this->importar();

        $this->assertArrayNotHasKey('error', $r['secciones']['historial'] ?? [], implode(' | ', $r['avisos']));
        $boleta = DB::table('cpe_cabecera')->where('serdoc', 'B002')->where('numdoc', 13)->value('IdCpe_cabecera');
        $this->assertEquals(32.0, (float) DB::table('venta_medio_pago')->where('IdCpe_cabecera', $boleta)->sum('monto'), 'Queda cobrada con el medio predeterminado.');
    }

    public function test_una_copia_del_sistema_nuevo_subida_aqui_avisa_donde_va_en_vez_de_404(): void
    {
        // ATENAS subió su copia-tushpa-….sql (del sistema nuevo): se cargó, pero sus productos no tienen la estructura antigua
        $copia = 'antiguo_'.$this->usuario->IdEmpresa.'_20261030_130000';
        $admin = DB::connection('antiguo_admin');
        $admin->statement("DROP DATABASE IF EXISTS `{$copia}`");
        $admin->statement("CREATE DATABASE `{$copia}`");
        $admin->statement("CREATE TABLE `{$copia}`.productos (IdProducto INT, pronom VARCHAR(150))");
        $archivo = Procesos::carpeta(Tenancy::baseActual()).'/carga-prueba-'.uniqid().'.json';
        file_put_contents($archivo, json_encode(['bd' => $copia, 'ejecutadas' => 148, 'tablas' => 31, 'errores' => []]));
        $id = DB::table('procesos')->insertGetId(['tipo' => 'importar_carga', 'descripcion' => 'Cargar', 'estado' => 'LISTO', 'archivo' => $archivo,
            'IdUsuario' => $this->usuario->IdUsuario, 'created_at' => now(), 'updated_at' => now()]);

        try {
            $this->get(route('importar.cargado', $id))->assertRedirect(route('importar.index'))
                ->assertSessionHasErrors(['archivo' => 'Ese archivo no es un respaldo del sistema antiguo. Si es una copia de seguridad de este sistema (copia-tushpa-…), no se importa aquí: se restaura desde el panel de administración, en Respaldos.']);
            $this->assertEmpty($admin->select('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$copia]), 'La base temporal que no sirve se borra');
        } finally {
            @unlink($archivo);
            $admin->statement("DROP DATABASE IF EXISTS `{$copia}`");
        }
    }

    public function test_trae_las_impresoras_con_la_de_cada_categoria_y_cada_cajero_sin_pisar_lo_configurado(): void
    {
        $a = DB::connection(Importador::CONEXION);
        $a->statement('CREATE TABLE configuracion_impresoras (Id INT, descripcion VARCHAR(255), ruta VARCHAR(255), IdEmpresa INT NULL, id_empresa_negocio INT, predeterminado VARCHAR(2))');
        $a->table('configuracion_impresoras')->insert([
            ['Id' => 1, 'descripcion' => 'caja', 'ruta' => 'DESKTOP-J23EALJ/TICKET', 'IdEmpresa' => null, 'id_empresa_negocio' => 20, 'predeterminado' => '1'],
            ['Id' => 2, 'descripcion' => 'COCINA', 'ruta' => '192.168.1.50:9100', 'IdEmpresa' => null, 'id_empresa_negocio' => 20, 'predeterminado' => '0'],
            ['Id' => 3, 'descripcion' => 'OTRA SUCURSAL', 'ruta' => 'PC2/TICKET', 'IdEmpresa' => null, 'id_empresa_negocio' => 22, 'predeterminado' => '1'],
        ]);
        $a->statement('CREATE TABLE categorias (cat_id INT, cat_nom VARCHAR(100), impresora INT NULL)');
        $a->table('categorias')->insert(['cat_id' => 7, 'cat_nom' => 'PLATOS', 'impresora' => 2]);
        $a->statement('ALTER TABLE users ADD terminal INT NULL');
        $a->table('users')->where('IdUsuario', 71)->update(['terminal' => 1]);

        $r = $this->importar();

        $nuevas = DB::table('configuracion_impresoras')->where('id_empresa_negocio', $this->sucursal)->orderBy('Id')->get();
        $this->assertSame([['CAJA', 'DESKTOP-J23EALJ/TICKET', 'COMPARTIDO', 1], ['COCINA', '192.168.1.50:9100', 'RED', 0]],
            $nuevas->map(fn ($i) => [$i->descripcion, $i->ruta, $i->tip_conex_imp, (int) $i->predeterminado])->all(), 'Solo las de esta sucursal');
        $this->assertSame((int) $nuevas[1]->Id, (int) DB::table('categorias')->where('id_empresa_negocio', $this->sucursal)->where('cat_nom', 'PLATOS')->value('impresora'));
        $this->assertSame((int) $nuevas[0]->Id, (int) DB::table('users')->where('email', 'reyna'.$this->usuario->IdEmpresa)->value('terminal'));
        $this->assertSame(2, $r['secciones']['impresoras']['creados']);

        // Otra vez: no se duplican
        $this->importar();
        $this->assertSame(2, DB::table('configuracion_impresoras')->where('id_empresa_negocio', $this->sucursal)->count());
    }

    public function test_las_credenciales_se_revisan_al_lanzar_desde_un_equipo_de_confianza_y_va_una_importacion_a_la_vez(): void
    {
        Dispositivos::$enPruebas = true;
        DB::table('empresa')->where('IdEmpresa', $this->usuario->IdEmpresa)->update(['control_equipos' => 1]);
        try {
            $datos = ['bd' => $this->base, 'mapa' => [20 => $this->sucursal], 'dia0' => 'domingo'];
            $this->withCookie(Dispositivos::COOKIE, str_repeat('A', 40))->get(route('inicio'));   // el equipo de siempre (de confianza)
            $nuevo = $this->withCookie(Dispositivos::COOKIE, str_repeat('B', 40))->withSession([Dispositivos::INGRESO => true]);

            // Desde un equipo nuevo: las credenciales no (en segundo plano ya no se podría revisar), lo demás sí
            $nuevo->post(route('importar.ejecutar'), $datos + ['secciones' => ['clientes', 'credenciales']])->assertSessionHasErrors('secciones');
            $this->assertSame(0, DB::table('procesos')->where('tipo', 'importar')->count());

            // Mientras una importación sigue en curso, no se lanza otra
            DB::table('procesos')->insert(['tipo' => 'importar', 'descripcion' => 'Importar', 'estado' => 'EN PROCESO', 'IdUsuario' => $this->usuario->IdUsuario,
                'created_at' => now(), 'updated_at' => now()]);
            $this->withCookie(Dispositivos::COOKIE, str_repeat('A', 40))->post(route('importar.ejecutar'), $datos + ['secciones' => ['clientes']])
                ->assertSessionHasErrors(['secciones' => 'Ya hay una importación en curso: espera a que termine (puedes verla en Procesos).']);
        } finally {
            Dispositivos::$enPruebas = false;
        }
    }

    /** Importaron todo con una sola sucursal y después crearon la otra copiando los productos: se importa solo la que falta */
    public function test_la_sucursal_creada_despues_recibe_lo_suyo_sin_duplicar_ni_repetir_series(): void
    {
        $this->get(route('importar.revisar', ['bd' => $this->base]))->assertOk()->assertSee('El sistema antiguo tiene 2 sucursales y aquí hay 1');
        $this->importar();
        $principal = fn () => [DB::table('cpe_cabecera')->where('id_empresa_negocio', $this->sucursal)->count(),
            DB::table('productos')->where('id_empresa_negocio', $this->sucursal)->count(), (float) $this->importado('CEMENTO SOL')->propun];
        $antes = $principal();
        $negocio = DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->first();
        $series = ['FseEmpresa' => 'F009', 'BseEmpresa' => 'B009'];
        foreach (SucursalController::SERIES as $c) {
            $series[$c['serie']] ??= 'X009';
        }
        $otra = (int) SucursalNueva::crear($this->usuario, ['nombre_comercial' => 'SEGUNDO PISO', 'direccion' => 'JR. 2', 'ubigeo' => '160101'] + $series, $this->sucursal)->id_empresa_negocio;
        $copiados = DB::table('productos')->where('id_empresa_negocio', $otra)->count();
        // En el sistema antiguo las dos tenían puesta la misma serie de boletas
        DB::connection(Importador::CONEXION)->table('empresa_negocios')->where('id_empresa_negocio', 22)->update(['BseEmpresa' => $negocio->BseEmpresa, 'BnuEmpresa' => '100']);

        $this->get(route('importar.revisar', ['bd' => $this->base]))->assertOk()->assertSee('(ya importada)')->assertSee('déjala en «No importar»', false);
        $r = Importador::porSucursales($this->usuario, [22 => $otra], ['secciones' => array_keys(Importador::SECCIONES), 'dia0' => 'domingo']);

        $this->assertSame($antes, $principal(), 'La que ya estaba importada no cambia.');
        $this->assertSame($copiados, DB::table('productos')->where('id_empresa_negocio', $otra)->count(), 'Los productos copiados se reconocen: '.implode(' | ', $r[22]['avisos']));
        $this->assertSame('B009', DB::table('empresa_negocios')->where('id_empresa_negocio', $otra)->value('BseEmpresa'), 'No repite la serie de la principal.');
        $this->assertSame(0, DB::table('cpe_cabecera')->where('id_empresa_negocio', $otra)->whereIn('serdoc', ['B002', 'F002'])->count());
    }

    public function test_la_comision_de_la_tarjeta_llega_con_su_medio_y_sus_ventas_cuadran(): void
    {
        $a = DB::connection(Importador::CONEXION);
        $a->statement('ALTER TABLE medios_pagos ADD comision DECIMAL(10,2) NULL');
        $a->statement('ALTER TABLE cpe_cabecera ADD comision DECIMAL(10,2) NULL');
        $a->statement('ALTER TABLE cpe_detalle ADD cdevve DECIMAL(10,2) NULL');
        $a->table('medios_pagos')->insert(['id_med_pag' => 13, 'nom_med_pag' => 'TARJETA', 'comision' => 4]);
        // La factura de S/ 30 se pagó con tarjeta: el total subió a 31.20 y el pago quedó guardado sin la comisión
        $a->table('cpe_cabecera')->where('IdCpe_cabecera', 1003)->update(['ccaitv' => 31.20, 'comision' => 1.20]);
        $a->table('cpe_detalle')->where('IdCpe_cabecera', 1003)->update(['cdevve' => 30]);
        $a->table('venta_medio_pago')->insert(['IdCpe_cabecera' => 1003, 'id_med_pag' => 13, 'monto' => 30]);
        // En la empresa nueva ya existe TARJETA, sin comisión
        $tarjeta = DB::table('medios_pagos')->insertGetId(['nom_med_pag' => 'TARJETA', 'IdEmpresa' => $this->usuario->IdEmpresa,
            'id_empresa_negocio' => $this->sucursal, 'predeterminado' => '0']);

        $this->importar();

        $this->assertEquals(4.0, (float) DB::table('medios_pagos')->where('id_med_pag', $tarjeta)->value('comision'));
        $factura = DB::table('cpe_cabecera')->where('serdoc', 'F002')->where('numdoc', 20)->value('IdCpe_cabecera');
        $this->assertEquals(31.20, (float) DB::table('venta_medio_pago')->where('IdCpe_cabecera', $factura)->value('monto'));
        $this->assertEquals(31.20, (float) DB::table('cpe_detalle')->where('IdCpe_cabecera', $factura)->sum('cdevve'));
    }
}
