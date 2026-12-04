<?php

namespace Tests\Flujos;

use App\Models\Central\Cliente;
use App\Models\Producto;
use App\Support\Digemid;
use App\Support\Farmacia;
use App\Support\Unidades;
use Illuminate\Support\Facades\DB;

/** Botica: principio activo, laboratorio y tipo de cada producto; las alternativas en la caja y el catálogo DIGEMID */
class FarmaciaTest extends FlujoTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app()->instance('tenancy.cliente', new Cliente(['rubro' => 'FARMACIA']));
    }

    private function medicamento(string $nombre, string $principio, string $laboratorio, float $precio): Producto
    {
        $this->post(route('productos.store'), ['promocion' => 0, 'pronom' => $nombre, 'propun' => $precio, 'umecod' => 'NIU',
            'principio_activo' => $principio, 'laboratorio' => $laboratorio, 'tipo_medicamento' => 'Genérico', 'concentracion' => '500 mg',
            'registro_sanitario' => 'EN-01234', 'codigo_digemid' => (string) crc32($nombre)])->assertSessionHasNoErrors();

        return Producto::where('id_empresa_negocio', $this->sucursal)->where('pronom', $nombre)->firstOrFail();
    }

    private function lista(string $tipo): array
    {
        return DB::table('farmacia_listas')->where('IdEmpresa', $this->usuario->IdEmpresa)->where('tipo', $tipo)->pluck('nombre', 'id')->all();
    }

    public function test_al_guardar_el_producto_los_nombres_nuevos_entran_a_las_listas_sin_repetirse(): void
    {
        $panadol = $this->medicamento('PANADOL 500MG', 'paracetamol', 'GSK', 6);
        $generico = $this->medicamento('PARACETAMOL GENFAR', ' Paracetamol ', 'Genfar', 2);

        $this->assertSame(['PARACETAMOL'], array_values($this->lista('PRINCIPIO')), 'El mismo principio escrito distinto no se repite.');
        $this->assertSame($panadol->principio_activo_id, $generico->principio_activo_id);
        $this->assertSame('GENÉRICO', DB::table('farmacia_listas')->where('id', $panadol->tipo_medicamento_id)->value('nombre'));
        $this->assertSame('EN-01234', $panadol->registro_sanitario);

        // Editar desde una pantalla que no trae los datos de botica no los borra
        $this->put(route('productos.update', $panadol->IdProducto), ['promocion' => 0, 'pronom' => 'PANADOL 500MG', 'propun' => 7, 'umecod' => 'NIU']);
        $this->assertSame($panadol->principio_activo_id, $panadol->fresh()->principio_activo_id);
    }

    public function test_el_mismo_medicamento_digemid_no_se_crea_dos_veces(): void
    {
        $panadol = $this->medicamento('PANADOL 500MG', 'PARACETAMOL', 'GSK', 6);

        $this->post(route('productos.store'), ['promocion' => 0, 'pronom' => 'PANADOL OTRO', 'propun' => 6, 'umecod' => 'NIU',
            'principio_activo' => 'PARACETAMOL', 'codigo_digemid' => $panadol->codigo_digemid])
            ->assertSessionHasErrors(['codigo_digemid' => 'Ya tienes este medicamento: PANADOL 500MG. Edítalo en vez de crear otro.']);
        $this->assertSame(1, Producto::where('id_empresa_negocio', $this->sucursal)->where('codigo_digemid', $panadol->codigo_digemid)->count());

        // Editar el mismo producto sin cambiar su código sí se puede
        $this->put(route('productos.update', $panadol->IdProducto), ['promocion' => 0, 'pronom' => 'PANADOL 500MG', 'propun' => 7, 'umecod' => 'NIU',
            'principio_activo' => 'PARACETAMOL', 'codigo_digemid' => $panadol->codigo_digemid])->assertSessionHasNoErrors();
    }

    public function test_la_caja_encuentra_por_principio_activo_todas_las_marcas(): void
    {
        $this->medicamento('PANADOL 500MG', 'PARACETAMOL', 'GSK', 6);
        $this->medicamento('ACETAMINOFEN MK', 'PARACETAMOL', 'MEDIFARMA', 2.5);
        $this->medicamento('IBUPROFENO 400', 'IBUPROFENO', 'GENFAR', 3);

        $lista = $this->getJson(route('pos.productos', ['q' => 'paracetamol']))->assertOk()->json();

        $this->assertEqualsCanonicalizing(['PANADOL 500MG', 'ACETAMINOFEN MK'], array_column($lista, 'nombre'));
        $this->assertSame(['PARACETAMOL', 'PARACETAMOL'], array_column($lista, 'principio'));
        $this->assertContains('MEDIFARMA', array_column($lista, 'laboratorio'));
    }

    public function test_no_se_quita_de_la_lista_lo_que_usa_un_producto(): void
    {
        $panadol = $this->medicamento('PANADOL 500MG', 'PARACETAMOL', 'GSK', 6);
        $libre = DB::table('farmacia_listas')->insertGetId(['tipo' => 'LABORATORIO', 'nombre' => 'BAYER', 'IdEmpresa' => $this->usuario->IdEmpresa]);

        $this->delete(route('farmacia.lista.eliminar', ['laboratorios', $panadol->laboratorio_id]))->assertSessionHas('error');
        $this->delete(route('farmacia.lista.eliminar', ['laboratorios', $libre]))->assertSessionHas('success');

        $this->assertSame(['GSK'], array_values($this->lista('LABORATORIO')));
        app()->forgetInstance('tenancy.cliente'); // la página completa necesita un cliente real del panel
        $this->get(route('farmacia.lista', 'laboratorios'))->assertOk()->assertSee('GSK');
        $this->get(route('productos.edit', $panadol->IdProducto))->assertOk()->assertSee('Principio activo')->assertSee('value="PARACETAMOL"', false);
    }

    public function test_ley_32033_cuenta_los_de_marca_que_tienen_su_generico_con_stock(): void
    {
        $marca = fn ($nombre, $principio) => $this->post(route('productos.store'), ['promocion' => 0, 'pronom' => $nombre, 'propun' => 9, 'umecod' => 'NIU',
            'principio_activo' => $principio, 'tipo_medicamento' => 'MARCA']);
        $marca('PANADOL', 'PARACETAMOL');
        $marca('DOLOCORDRALAN', 'IBUPROFENO');
        $marca('AMOXIL', 'AMOXICILINA');
        $this->medicamento('PARACETAMOL 500', 'PARACETAMOL', 'GENFAR', 1);
        $this->medicamento('IBUPROFENO 400', 'IBUPROFENO', 'GENFAR', 1);
        DB::table('producto_stock')->insert(['IdProducto' => Producto::where('pronom', 'PARACETAMOL 500')->where('id_empresa_negocio', $this->sucursal)->value('IdProducto'),
            'id_almacen' => $this->almacen, 'id_empresa_negocio' => $this->sucursal, 'stock' => 10, 'stock_inicial' => 10]);

        $ley = Farmacia::ley32033($this->sucursal);

        // El genérico de ibuprofeno está agotado: no cuenta
        $this->assertSame(['marca' => 3, 'con_generico' => 1, 'porcentaje' => 33.3], array_intersect_key($ley, array_flip(['marca', 'con_generico', 'porcentaje'])));
        $this->assertSame(['AMOXICILINA', 'IBUPROFENO'], $ley['faltan']);
    }

    public function test_cada_rubro_ve_sus_unidades_y_el_producto_conserva_la_suya(): void
    {
        $todas = DB::table('unidad_medida')->get(['umecod', 'umenom']);
        $botica = Unidades::delRubro($todas)->pluck('umecod')->all();

        $this->assertContains('BLI', $botica, 'La botica tiene blíster, tableta y cápsula.');
        $this->assertContains('TAB', $botica);
        $this->assertNotContains('GLL', $botica, 'Ni galones ni porciones.');
        $this->assertNotContains('POR', $botica);
        $this->assertContains('GLL', Unidades::delRubro($todas, ['GLL'])->pluck('umecod')->all(), 'Un producto que ya usa galón lo conserva.');

        app()->instance('tenancy.cliente', new Cliente(['rubro' => 'GENERAL']));
        $this->assertCount($todas->count(), Unidades::delRubro($todas), 'El comercio general ve todas.');
    }

    public function test_el_catalogo_digemid_se_lee_por_los_titulos_de_sus_columnas(): void
    {
        $hoja = [
            ['CATÁLOGO DE PRODUCTOS FARMACÉUTICOS'],
            ['Nom_Prod', 'Cod_Prod', 'Concent', 'Nom_Form_Farm', 'Nom_Form_Farm_Simplif', 'Presentac', 'Num_RegSan', 'Nom_Titular', 'Situacion'],
            ['Amoxicilina', '1001', '500 mg', 'Cápsula', 'CAP', 'Caja x 100', 'EN-00001', 'GENFAR PERU S.A.', 'ACT'],
            ['', '1002', '', '', '', '', '', '', ''],
        ];

        $filas = Digemid::leer($hoja);

        $this->assertCount(1, $filas, 'Sin nombre no entra.');
        $this->assertSame(['codigo' => '1001', 'nombre' => 'AMOXICILINA', 'concentracion' => '500 mg', 'forma' => 'Cápsula', 'registro' => 'EN-00001',
            'titular' => 'GENFAR PERU S.A.'], array_intersect_key($filas[0], array_flip(['codigo', 'nombre', 'concentracion', 'forma', 'registro', 'titular'])));
    }

    public function test_un_excel_que_no_es_el_catalogo_no_borra_lo_guardado(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'dig').'.csv';
        file_put_contents($ruta, "RUC,Razon social\n20100000001,EMPRESA SAC\n");

        try {
            $this->expectException(\RuntimeException::class);
            Digemid::importar($ruta, 'csv');
        } finally {
            @unlink($ruta);
        }
    }
}
