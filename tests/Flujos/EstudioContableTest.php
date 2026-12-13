<?php

namespace Tests\Flujos;

use App\Models\Central\Cliente;
use App\Models\Empresa;
use App\Models\User;
use App\Support\Contabilidad\Dbf;
use App\Support\Contabilidad\SireDbf;
use App\Support\Estudio;
use App\Support\EstudioImportar;
use App\Support\Excel;
use App\Support\ExcelLector;
use App\Support\Sunat\Sire;
use App\Support\Sunat\XmlJsonPe;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as Peticion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\CompraXmlTest;

/** Estudio contable: las empresas de sus clientes en una misma base, sin que se cruce la información entre ellas */
class EstudioContableTest extends FlujoTestCase
{
    private const EMPRESA_A = '20553510661';

    private const EMPRESA_B = '20100070970';

    private string $estudio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->estudio = (string) $this->usuario->IdEmpresa;
        Estudio::activar($this->estudio);
        foreach ([self::EMPRESA_A => 'LLAMA PE SA', self::EMPRESA_B => 'SUPERMERCADOS PERUANOS SA'] as $ruc => $nombre) {
            $this->post(route('estudio.guardar'), ['ruc' => $ruc, 'razon_social' => $nombre, 'direccion' => 'IQUITOS'])->assertSessionHasNoErrors();
        }
    }

    private function cambiar(string $ruc, ?User $usuario = null): void
    {
        $this->actingAs($usuario ?? $this->usuario)->post(route('estudio.cambiar'), ['ruc' => $ruc])->assertRedirect(route('inicio'));
        ($usuario ?? $this->usuario)->refresh();
    }

    private function contador(): User
    {
        $u = $this->usuario->replicate();
        $u->email = 'contador'.$this->usuario->IdUsuario.'@prueba.test';
        $u->save();
        DB::table('role_user')->insert(['role_id' => 4, 'user_IdUsuario' => $u->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);

        return $u;
    }

    public function test_el_buzon_sunat_se_activa_por_empresa_y_se_ven_todas_juntas(): void
    {
        // Con su Clave SOL principal se activa; sin clave no queda activado
        $this->post(route('estudio.configurar', self::EMPRESA_A), ['sol_usuario' => 'LLAMA01', 'sol_clave' => 'secreta', 'buzon_activo' => 1])->assertSessionHasNoErrors();
        $this->post(route('estudio.configurar', self::EMPRESA_B), ['buzon_activo' => 1])->assertSessionHasNoErrors();
        $this->assertSame([1, 0], [(int) DB::table('empresa')->where('IdEmpresa', self::EMPRESA_A)->value('buzon_activo'),
            (int) DB::table('empresa')->where('IdEmpresa', self::EMPRESA_B)->value('buzon_activo')]);
        $this->get(route('estudio.index'))->assertOk()->assertSee('📩 Buzón');

        DB::table('buzon_sunat')->insert([
            ['IdEmpresa' => self::EMPRESA_A, 'huella' => sha1('a'), 'asunto' => 'Notificación de Orden de Pago N° 0230030998877', 'fecha' => '2026-10-20 10:00:00'],
            ['IdEmpresa' => self::EMPRESA_B, 'huella' => sha1('b'), 'asunto' => 'Notificación Carta N° 009491320267M0300', 'fecha' => '2026-10-21 10:00:00'],
        ]);
        $this->get(route('sunat.buzon'))->assertOk()->assertSee('Orden de Pago N° 0230030998877')->assertSee('009491320267M0300')
            ->assertSee('LLAMA PE SA')->assertSee('SUPERMERCADOS PERUANOS SA');
    }

    public function test_el_tipo_de_empresa_lleva_el_total_de_las_ventas_a_su_campo_del_tienfact(): void
    {
        $ruc = '20601312710';
        $this->post(route('estudio.guardar'), ['ruc' => $ruc, 'razon_social' => 'CONSORCIO FLUVIAL', 'tipo_empresa' => 'SERVICIO'])->assertSessionHasNoErrors();
        $this->assertSame('SERVICIO', Estudio::tipoEmpresa($ruc));
        $this->get(route('estudio.index'))->assertOk()->assertSee('Tipo de empresa')->assertSee('Servicio');
        $this->post(route('estudio.guardar'), ['ruc' => '20100047218', 'razon_social' => 'OTRA', 'tipo_empresa' => 'MINERIA'])->assertSessionHasErrors('tipo_empresa');

        $venta = ['excluido' => false, 'tipo' => '01', 'serie' => 'F001', 'numero' => '7', 'ruc' => '20553510661', 'doc_tipo' => '6', 'nombre' => 'CLIENTE SA',
            'fecha' => '2026-05-10', 'vence' => null, 'moneda' => 'PEN', 'tc' => 1.0, 'anulado' => false, 'ref' => null,
            'ctacargo' => '1212', 'ctaabono' => '70111', 'ctacance' => null,
            'montos' => ['exporta' => 0, 'gravada' => 100, 'igv' => 18, 'exonerada' => 0, 'inafecta' => 0, 'isc' => 0, 'icbper' => 0, 'otros' => 0, 'total' => 118]];
        $campos = fn () => array_intersect_key(Dbf::leer(SireDbf::tienfact($ruc, '202605', [$venta]))[0], array_flip(['SERVI', 'MERCA', 'PROTE', 'OTR']));

        $this->assertEquals(['SERVI' => 118.0, 'MERCA' => 0.0, 'PROTE' => 0.0, 'OTR' => 0.0], array_map('floatval', $campos()));
        // Al editarla se cambia el tipo: el total pasa a su nuevo campo
        $this->post(route('estudio.configurar', $ruc), ['tipo_empresa' => 'COMERCIO'])->assertSessionHasNoErrors();
        $this->assertEquals(['SERVI' => 0.0, 'MERCA' => 118.0, 'PROTE' => 0.0, 'OTR' => 0.0], array_map('floatval', $campos()));
        $this->post(route('estudio.configurar', $ruc), ['tipo_empresa' => 'OTROS']);
        $this->assertEquals(118.0, (float) $campos()['OTR']);
    }

    public function test_una_empresa_registrada_por_error_se_elimina_escribiendo_su_ruc(): void
    {
        $this->post(route('estudio.configurar', self::EMPRESA_B), ['cta_compras' => '601111'])->assertSessionHasNoErrors();
        $this->cambiar(self::EMPRESA_B);
        $this->cambiar($this->estudio);
        $sucursalB = Estudio::sucursalDe(self::EMPRESA_B);
        // Un contador que se quedó trabajando en ella vuelve a la empresa del estudio
        $contador = $this->contador();
        Estudio::guardarAccesos(self::EMPRESA_B, [$contador->IdUsuario]);
        $this->cambiar(self::EMPRESA_B, $contador);

        $this->actingAs($this->usuario)->post(route('estudio.eliminar', self::EMPRESA_B), ['confirmacion' => self::EMPRESA_A])->assertSessionHas('error');
        $this->assertDatabaseHas('empresa', ['IdEmpresa' => self::EMPRESA_B]);

        $this->post(route('estudio.eliminar', self::EMPRESA_B), ['confirmacion' => self::EMPRESA_B])->assertSessionHas('success');
        foreach (['empresa', 'estudio_empresas', 'estudio_accesos', 'concar_config', 'empresa_negocios'] as $tabla) {
            $this->assertDatabaseMissing($tabla, ['IdEmpresa' => self::EMPRESA_B]);
        }
        $this->assertDatabaseMissing('almacenes', ['id_empresa_negocio' => $sucursalB]);
        $contador->refresh();
        $this->assertSame([$this->estudio, Estudio::sucursalDe($this->estudio)], [(string) $contador->IdEmpresa, (int) $contador->id_empresa_negocio]);
        $this->assertSame(0, DB::table('role_user')->where('id_empresa_negocio', $sucursalB)->count());
        // La otra empresa sigue intacta
        $this->assertDatabaseHas('empresa', ['IdEmpresa' => self::EMPRESA_A]);
    }

    public function test_no_se_elimina_una_empresa_con_datos_de_trabajo_ni_la_del_estudio(): void
    {
        DB::table('sire_ajustes')->insert(['IdEmpresa' => self::EMPRESA_A, 'libro' => 'compras', 'periodo' => '202611', 'clave' => 'X-1', 'created_at' => now(), 'updated_at' => now()]);

        $this->post(route('estudio.eliminar', self::EMPRESA_A), ['confirmacion' => self::EMPRESA_A])->assertSessionHas('error', fn ($m) => str_contains($m, 'sire_ajustes'));
        $this->assertDatabaseHas('empresa', ['IdEmpresa' => self::EMPRESA_A]);
        $this->post(route('estudio.eliminar', $this->estudio), ['confirmacion' => $this->estudio])->assertNotFound();
    }

    public function test_el_estudio_registra_empresas_y_trabaja_en_cada_una(): void
    {
        $this->get(route('estudio.index'))->assertOk()->assertSee('LLAMA PE SA')->assertSee('SUPERMERCADOS PERUANOS SA')->assertSee('Faltan credenciales');
        $sucursalA = Estudio::sucursalDe(self::EMPRESA_A);
        $this->assertNotNull($sucursalA, 'Cada empresa nace con su sucursal.');
        $this->assertTrue(DB::table('almacenes')->where('id_empresa_negocio', $sucursalA)->exists(), 'Y su almacén.');

        // RUC repetido o inventado no
        $this->post(route('estudio.guardar'), ['ruc' => self::EMPRESA_A, 'razon_social' => 'OTRA'])->assertSessionHasErrors('ruc');
        $this->post(route('estudio.guardar'), ['ruc' => '20553510662', 'razon_social' => 'INVENTADA'])->assertSessionHasErrors('ruc');

        $this->cambiar(self::EMPRESA_A);
        $this->assertSame([self::EMPRESA_A, $sucursalA], [(string) $this->usuario->IdEmpresa, (int) $this->usuario->id_empresa_negocio]);
        $this->assertSame($sucursalA, (int) DB::table('role_user')->where('user_IdUsuario', $this->usuario->IdUsuario)->value('id_empresa_negocio'));
        $this->get(route('inicio'))->assertOk()->assertSee('Empresa en la que trabajas', false)->assertSee('bg-amber-100', false);

        // Los usuarios del estudio se siguen administrando aunque se esté dentro de un cliente
        $this->get(route('usuarios.index'))->assertOk()->assertSee($this->usuario->email);
    }

    public function test_al_ingresar_elige_con_cual_de_sus_empresas_trabajar(): void
    {
        $contador = $this->contador();
        foreach ([self::EMPRESA_A, self::EMPRESA_B] as $ruc) {
            $this->post(route('estudio.accesos', $ruc), ['usuarios' => [$contador->IdUsuario]])->assertSessionHas('success');
        }
        Auth::logout();

        $this->post('/login', ['email' => $contador->email, 'password' => 'clave-de-prueba'])->assertRedirect(route('estudio.elegir'));

        $this->get(route('estudio.elegir'))->assertOk()->assertSee('¿Con qué empresa vas a trabajar?')
            ->assertSee('LLAMA PE SA')->assertSee('SUPERMERCADOS PERUANOS SA')
            ->assertViewHas('empresas', fn ($e) => $e->pluck('IdEmpresa')->sort()->values()->all() === [self::EMPRESA_B, self::EMPRESA_A]);
        $this->post(route('estudio.cambiar'), ['ruc' => self::EMPRESA_B])->assertRedirect(route('inicio'));
        $this->assertSame(self::EMPRESA_B, (string) $contador->fresh()->IdEmpresa);
    }

    public function test_los_vencimientos_sunat_se_ordenan_por_fecha_y_se_marcan_al_declarar(): void
    {
        // 14 de noviembre: se declara octubre. RUC terminado en 0 vence el lunes 16 y en 1 el martes 17
        $this->travelTo('2026-11-14 09:00');
        $contador = $this->contador();
        $this->post(route('estudio.accesos', self::EMPRESA_A), ['usuarios' => [$contador->IdUsuario]]);
        $this->post(route('estudio.accesos', self::EMPRESA_B), ['usuarios' => [$contador->IdUsuario]]);

        $this->actingAs($contador)->get(route('estudio.vencimientos'))->assertOk()
            ->assertSeeInOrder(['Octubre 2026', 'Lunes 16 de noviembre', 'SUPERMERCADOS PERUANOS SA', 'Martes 17 de noviembre', 'LLAMA PE SA'])
            ->assertDontSee('⭐ Buen contrib.')
            ->assertViewHas('lista', fn ($l) => $l->pluck('dias', 'IdEmpresa')->all() === [self::EMPRESA_B => 2, self::EMPRESA_A => 3]);

        $this->post(route('estudio.declarar'), ['ruc' => self::EMPRESA_B, 'periodo' => '202610', 'declarado' => 1])->assertSessionHas('success');
        $this->get(route('estudio.elegir'))->assertOk()->assertSee('1 de 2 declaradas')
            ->assertViewHas('vencimientos', fn ($v) => $v[self::EMPRESA_B]->declarado !== null && $v[self::EMPRESA_A]->declarado === null);
        // Se puede desmarcar si fue un error; y nunca marcar una empresa ajena
        $this->post(route('estudio.declarar'), ['ruc' => self::EMPRESA_B, 'periodo' => '202610', 'declarado' => 0]);
        $this->assertFalse(DB::table('estudio_declaraciones')->where('IdEmpresa', self::EMPRESA_B)->exists());
        $this->post(route('estudio.declarar'), ['ruc' => $this->estudio, 'periodo' => '202610', 'declarado' => 1])->assertForbidden();
        $this->post(route('estudio.buen_contribuyente', self::EMPRESA_A))->assertForbidden();
    }

    public function test_un_buen_contribuyente_vence_despues_que_los_demas(): void
    {
        $this->travelTo('2026-11-14 09:00');
        $this->post(route('estudio.buen_contribuyente', self::EMPRESA_A))->assertSessionHas('success');

        $lista = Estudio::vencimientos($this->usuario, '202610')->keyBy('IdEmpresa');
        $this->assertSame(['BC', '2026-11-24'], [$lista[self::EMPRESA_A]->grupo, $lista[self::EMPRESA_A]->vence->toDateString()]);
        $this->get(route('estudio.vencimientos', ['periodo' => '209901']))->assertNotFound();
    }

    public function test_el_panel_sabe_cuantas_empresas_lleva_el_estudio(): void
    {
        // Base central de mentira en memoria, con este estudio como cliente
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('central');
        Schema::connection('central')->create('clientes', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('estudio_empresas')->nullable();
            $t->unsignedInteger('estudio_inactivas')->nullable();
        });
        DB::connection('central')->table('clientes')->insert(['id' => 7]);
        app()->instance('tenancy.cliente', (new Cliente)->forceFill(['id' => 7, 'ruc' => $this->estudio]));
        $panel = fn () => (array) DB::connection('central')->table('clientes')->where('id', 7)->first(['estudio_empresas', 'estudio_inactivas']);

        $this->post(route('estudio.guardar'), ['ruc' => '20600695771', 'razon_social' => 'NUBEFACT SA'])->assertSessionHasNoErrors();
        $this->assertSame(['estudio_empresas' => 3, 'estudio_inactivas' => 0], $panel());

        $this->post(route('estudio.estado', self::EMPRESA_B))->assertSessionHas('success');
        $this->assertSame(['estudio_empresas' => 2, 'estudio_inactivas' => 1], $panel());
    }

    public function test_con_una_sola_empresa_entra_directo(): void
    {
        $contador = $this->contador();
        $this->post(route('estudio.accesos', self::EMPRESA_A), ['usuarios' => [$contador->IdUsuario]])->assertSessionHas('success');
        Auth::logout();

        $this->post('/login', ['email' => $contador->email, 'password' => 'clave-de-prueba'])->assertRedirect(route('inicio'));
    }

    public function test_cada_usuario_solo_ve_las_empresas_que_le_asignaron(): void
    {
        $contador = $this->contador();
        $this->post(route('estudio.accesos', self::EMPRESA_A), ['usuarios' => [$contador->IdUsuario]])->assertSessionHas('success');

        // La empresa del estudio es solo del administrador: el contador ve únicamente las que le asignaron
        $this->assertSame([self::EMPRESA_A], Estudio::empresas($contador)->pluck('IdEmpresa')->all());
        $this->assertContains($this->estudio, Estudio::empresas($this->usuario)->pluck('IdEmpresa')->all(), 'El administrador sí la ve.');
        $this->actingAs($contador)->post(route('estudio.cambiar'), ['ruc' => $this->estudio])->assertForbidden();
        $this->actingAs($contador)->post(route('estudio.cambiar'), ['ruc' => self::EMPRESA_B])->assertForbidden();
        $this->cambiar(self::EMPRESA_A, $contador);
        $this->assertSame(self::EMPRESA_A, (string) $contador->IdEmpresa);
        $this->actingAs($contador)->get(route('estudio.index'))->assertForbidden();
    }

    public function test_las_credenciales_sire_ya_configuradas_solo_las_cambia_el_administrador(): void
    {
        $contador = $this->contador();
        DB::table('role_user')->where('user_IdUsuario', $contador->IdUsuario)->update(['role_id' => 15]);
        foreach (['/sire/credenciales', '/sire/compras'] as $url) {
            DB::table('modulos_usuario')->insert(['user_IdUsuario' => $contador->IdUsuario, 'mod_id' => DB::table('modulos')->where('mod_url', $url)->value('mod_id')]);
        }
        Estudio::guardarAccesos(self::EMPRESA_A, [$contador->IdUsuario]);
        $this->cambiar(self::EMPRESA_A, $contador);
        $empresa = Empresa::find(self::EMPRESA_A);
        $empresa->client_id = 'ID-DEL-ADMIN';
        $empresa->client_secret = 'clave-del-admin';
        $empresa->save();

        $this->actingAs($contador)->get(route('sire.credenciales'))->assertOk()->assertSee('Solo el');
        $this->actingAs($contador)->post(route('sire.credenciales.guardar'), ['client_id' => 'OTRO-ID', 'client_secret' => 'otra'])->assertForbidden();
        $this->assertSame('ID-DEL-ADMIN', Empresa::find(self::EMPRESA_A)->client_id);
    }

    public function test_si_le_quitan_el_acceso_o_se_desactiva_la_empresa_vuelve_al_estudio(): void
    {
        $contador = $this->contador();
        Estudio::guardarAccesos(self::EMPRESA_A, [$contador->IdUsuario]);
        Estudio::guardarAccesos(self::EMPRESA_B, [$contador->IdUsuario]);
        $this->cambiar(self::EMPRESA_A, $contador);

        // Le quitan A: pasa a la otra que tiene (nunca a la del estudio)
        Estudio::guardarAccesos(self::EMPRESA_A, []);
        $this->actingAs($contador)->get(route('inicio'))->assertOk();
        $this->assertSame([self::EMPRESA_B, Estudio::sucursalDe(self::EMPRESA_B)], [(string) $contador->fresh()->IdEmpresa, (int) $contador->fresh()->id_empresa_negocio]);

        // Sin ninguna empresa no tiene dónde trabajar: sale con el aviso
        Estudio::guardarAccesos(self::EMPRESA_B, []);
        $this->actingAs($contador->fresh())->get(route('inicio'))->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->actingAs($this->usuario);

        // El administrador en una empresa que se desactiva también vuelve
        $this->cambiar(self::EMPRESA_B);
        $this->post(route('estudio.estado', self::EMPRESA_B))->assertSessionHas('success');
        $this->get(route('inicio'))->assertOk();
        $this->assertSame($this->estudio, (string) $this->usuario->fresh()->IdEmpresa);
    }

    public function test_una_sucursal_de_otra_empresa_nunca_se_queda(): void
    {
        $this->cambiar(self::EMPRESA_A);
        // RUC de A con la sucursal de B (por ejemplo, un cambio a medias): se corrige antes de mostrar nada
        DB::table('users')->where('IdUsuario', $this->usuario->IdUsuario)->update(['id_empresa_negocio' => Estudio::sucursalDe(self::EMPRESA_B)]);
        $this->flushSession();
        $this->actingAs($this->usuario->fresh())->get(route('inicio'))->assertOk();
        $this->assertSame([$this->estudio, $this->sucursal], [(string) $this->usuario->fresh()->IdEmpresa, (int) $this->usuario->fresh()->id_empresa_negocio]);
    }

    public function test_la_informacion_de_una_empresa_no_se_ve_en_otra(): void
    {
        // Datos de la empresa B con marcas fáciles de buscar
        $sucB = Estudio::sucursalDe(self::EMPRESA_B);
        $emp = DB::table('empleado')->insertGetId(['emp_nom' => 'TRABAJADORMARCAB', 'emp_ape_pat' => 'PRUEBA', 'emp_ape_mat' => '.', 'emp_num_doc' => '40000001',
            'tdicod' => '1', 'rol_id' => 4, 'est_cod' => '1', 'id_empresa_negocio' => $sucB]);
        DB::table('planilla_trabajadores')->insert(['emp_id' => $emp, 'IdEmpresa' => self::EMPRESA_B, 'cargo' => 'CARGOMARCAB', 'fecha_ingreso' => '2026-01-01',
            'sueldo' => 1500, 'asignacion_familiar' => false, 'sistema_pension' => 'ONP', 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('conta_plan')->insert(['IdEmpresa' => self::EMPRESA_B, 'cuenta' => '999991', 'descripcion' => 'CUENTAMARCAB', 'nivel' => 6, 'tipo' => 'GASTO',
            'naturaleza' => 'D', 'imputable' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('empresa')->where('IdEmpresa', self::EMPRESA_B)->update(['client_id' => 'IDSIREMARCAB']);
        DB::table('compras_xml')->insert(['IdEmpresa' => self::EMPRESA_B, 'ruc_emisor' => '20600695771', 'razon_emisor' => 'EMISORMARCAB', 'tipo' => '01',
            'serie' => 'F001', 'numero' => '1', 'fecha' => now()->subMonth()->format('Y-m-15'), 'moneda' => 'PEN', 'igv' => 0, 'total' => 10, 'created_at' => now(), 'updated_at' => now()]);
        $marcas = ['TRABAJADORMARCAB', 'CARGOMARCAB', 'CUENTAMARCAB', 'IDSIREMARCAB', 'EMISORMARCAB'];

        $pantallas = ['/planilla/trabajadores', '/planilla', '/planilla/parametros', '/contabilidad/plan', '/contabilidad/diario', '/contabilidad/mayor',
            '/contabilidad/balance', '/tributos', '/concar', '/sire/credenciales', '/sire/compras', '/sire/ventas', '/sire/compras/detalle', '/sire/dbf',
            '/asistencia/jornadas', '/asistencia/tareo', '/asistencia/matriz', '/inicio'];

        // En la empresa A no aparece nada de B
        $this->cambiar(self::EMPRESA_A);
        foreach ($pantallas as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            foreach ($marcas as $marca) {
                $this->assertStringNotContainsString($marca, $html, "{$url} de la empresa A muestra datos de B ({$marca}).");
            }
        }

        // En B sí se ven (la prueba de arriba revisa pantallas que de verdad muestran esos datos)
        $this->cambiar(self::EMPRESA_B);
        $vistas = '';
        foreach ($pantallas as $url) {
            $vistas .= $this->get($url)->assertOk()->getContent();
        }
        foreach ($marcas as $marca) {
            $this->assertStringContainsString($marca, $vistas, "Ninguna pantalla de B muestra {$marca}: la prueba no estaría revisando nada.");
        }
    }

    public function test_una_base_sin_estudio_sigue_igual(): void
    {
        DB::table('estudio_empresas')->delete();
        Estudio::olvidar();
        $this->get(route('inicio'))->assertOk()->assertDontSee('Empresa en la que trabajas', false);
        $this->get(route('estudio.index'))->assertNotFound();
    }

    public function test_el_plan_limita_cuantas_empresas_activas_lleva_el_estudio(): void
    {
        app()->instance('tenancy.cliente', (new Cliente)->forceFill(['id' => 999999, 'ruc' => $this->estudio, 'max_empresas' => 2]));
        $this->get(route('estudio.index'))->assertOk()->assertSee('Llegaste al límite de tu plan');
        $this->post(route('estudio.guardar'), ['ruc' => '20600695771', 'razon_social' => 'NUBEFACT SA'])->assertSessionHas('error');
        $this->assertFalse(DB::table('empresa')->where('IdEmpresa', '20600695771')->exists());

        // Desactiva una que ya no lleva: entra otra, pero la desactivada ya no puede volver sin cupo
        $this->post(route('estudio.estado', self::EMPRESA_A))->assertSessionHas('success');
        $this->post(route('estudio.guardar'), ['ruc' => '20600695771', 'razon_social' => 'NUBEFACT SA'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->post(route('estudio.estado', self::EMPRESA_A))->assertSessionHas('error');
        $this->assertSame(2, Estudio::activas());
    }

    public function test_importa_las_empresas_del_excel_con_lo_del_sire_y_omite_las_que_ya_existen(): void
    {
        // El formato se descarga con sus columnas (las del SIRE incluidas)
        $formato = $this->get(route('estudio.importar.formato'))->assertOk()->assertDownload('formato_empresas_estudio.xlsx');
        $titulos = ExcelLector::filas($formato->getFile()->getPathname(), 'xlsx', EstudioImportar::HOJA)[0];
        $this->assertSame(array_column(EstudioImportar::COLUMNAS, 0), $titulos);

        $fila = fn (string $ruc, string $razon, array $mas = []) => array_values(array_merge(array_fill_keys(array_keys(EstudioImportar::COLUMNAS), ''),
            ['ruc' => $ruc, 'razon_social' => $razon], $mas));
        $excel = (new Excel)->hoja(EstudioImportar::HOJA, $titulos, [
            $fila('20600695771', 'Nueva con todo SAC', ['sol_usuario' => 'solnueva', 'sol_clave' => 'CLAVE-SOL-N', 'client_id' => 'ID-N', 'client_secret' => 'SECRETO-N', 'cta_compras' => '601111']),
            $fila(self::EMPRESA_A, 'YA EXISTE'),
            $fila('20553510662', 'RUC INVENTADO'),
            array_fill(0, count($titulos), ''),
            $fila('10609005110', 'PERSONA NATURAL SIN SIRE'),
        ])->guardar();

        $this->post(route('estudio.importar'), ['archivo' => new UploadedFile($excel, 'empresas.xlsx', null, null, true)])
            ->assertRedirect(route('estudio.index'))->assertSessionHas('success')
            ->assertSessionHas('importacion', fn ($r) => array_values($r['nuevas']) === ['20600695771', '10609005110'] && array_values($r['omitidas']) === [self::EMPRESA_A]
                && count($r['errores']) === 1 && array_values($r['sinSire']) === ['10609005110']);

        $nueva = Empresa::find('20600695771');
        $this->assertSame('NUEVA CON TODO SAC', $nueva->NomEmpresa);
        $this->assertTrue(Sire::configurado($nueva), 'Con lo del SIRE del Excel ya puede traer su propuesta.');
        $this->assertNotSame('CLAVE-SOL-N', DB::table('empresa')->where('IdEmpresa', '20600695771')->value('sol_clave'), 'Las claves se guardan cifradas.');
        $this->assertSame('601111', DB::table('concar_config')->where('IdEmpresa', '20600695771')->value('cta_compras'));
        $this->assertTrue(DB::table('estudio_empresas')->where('IdEmpresa', '10609005110')->where('activa', true)->exists());
        $this->assertSame('LLAMA PE SA', DB::table('empresa')->where('IdEmpresa', self::EMPRESA_A)->value('NomEmpresa'), 'La que ya existía no se toca.');
    }

    /** @return array<string, array{string}> */
    public static function otrosFormatos(): array
    {
        return ['Excel 97-2003' => ['libro.xls'], 'LibreOffice' => ['libro.ods']];
    }

    #[DataProvider('otrosFormatos')]
    public function test_importa_las_empresas_desde_otros_formatos_de_excel(string $archivo): void
    {
        // El libro de prueba trae el RUC escrito como número y la hoja Empresas no es la primera
        $copia = tempnam(sys_get_temp_dir(), 'imp');
        copy(base_path('tests/fixtures/excel/'.$archivo), $copia);

        $this->post(route('estudio.importar'), ['archivo' => new UploadedFile($copia, 'empresas.'.pathinfo($archivo, PATHINFO_EXTENSION), null, null, true)])
            ->assertSessionHasNoErrors()->assertSessionHas('importacion', fn ($r) => array_values($r['nuevas']) === ['20600695771', '10609005110']);
        $this->assertSame('COMPAÑÍA AMAZÓNICA DEMO S.A.C.', Empresa::find('20600695771')->NomEmpresa);
        $this->assertSame('PERSONA NATURAL ÑANDÚ', Empresa::find('10609005110')->NomEmpresa);
    }

    public function test_el_importador_no_acepta_archivos_que_no_son_hojas_de_calculo(): void
    {
        $this->post(route('estudio.importar'), ['archivo' => UploadedFile::fake()->create('empresas.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('archivo');
    }

    public function test_con_el_api_y_la_clave_sol_principal_el_sire_esta_listo_sin_usuario_secundario(): void
    {
        // El usuario SOL del SIRE es opcional: sin él se entra con la Clave SOL principal (y así se ve en la lista)
        $this->post(route('estudio.configurar', self::EMPRESA_A), ['client_id' => 'ID-API-A', 'client_secret' => 'SECRETO-API-A',
            'sol_usuario' => 'solprina', 'sol_clave' => 'CLAVE-SOL-A'])->assertSessionHasNoErrors();

        $this->get(route('estudio.index'))->assertOk()->assertSee('SIRE ✔')->assertSee('Faltan credenciales', false);
        $this->assertTrue(Sire::configurado(Empresa::find(self::EMPRESA_A)));
    }

    public function test_cada_empresa_guarda_sus_credenciales_cifradas_y_sus_cuentas(): void
    {
        $this->post(route('estudio.configurar', self::EMPRESA_A), [
            'client_id' => 'ID-API-A', 'client_secret' => 'SECRETO-API-A', 'sire_usuario' => 'usuarioa', 'sire_clave' => 'CLAVE-SIRE-A',
            'sol_usuario' => 'solprina', 'sol_clave' => 'CLAVE-SOL-A', 'cta_compras' => '63141', 'cta_por_pagar' => '42121',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $fila = DB::table('empresa')->where('IdEmpresa', self::EMPRESA_A)->first();
        $this->assertSame(['ID-API-A', 'USUARIOA', 'SOLPRINA'], [$fila->client_id, $fila->sire_usuario, $fila->sol_usuario]);
        foreach (['client_secret' => 'SECRETO-API-A', 'sire_clave' => 'CLAVE-SIRE-A', 'sol_clave' => 'CLAVE-SOL-A'] as $campo => $clave) {
            $this->assertNotSame($clave, $fila->{$campo}, "{$campo} se guarda cifrada.");
            $this->assertSame($clave, decrypt($fila->{$campo}, false));
        }
        $this->assertSame(['63141', '42121'], [DB::table('concar_config')->where('IdEmpresa', self::EMPRESA_A)->value('cta_compras'),
            DB::table('concar_config')->where('IdEmpresa', self::EMPRESA_A)->value('cta_por_pagar')]);
        $this->assertNull(DB::table('concar_config')->where('IdEmpresa', self::EMPRESA_B)->value('cta_compras'), 'La otra empresa no se toca.');

        // Las claves nunca se muestran; si no se escriben, se conservan
        $this->get(route('estudio.index'))->assertOk()->assertSee('SIRE ✔')->assertSee('SOL ✔')
            ->assertDontSee('SECRETO-API-A')->assertDontSee('CLAVE-SIRE-A')->assertDontSee('CLAVE-SOL-A');
        $this->post(route('estudio.configurar', self::EMPRESA_A), ['client_id' => 'ID-API-A', 'sire_usuario' => 'USUARIOA', 'sol_usuario' => 'SOLPRINA'])->assertSessionHas('success');
        $this->assertSame('CLAVE-SOL-A', decrypt(DB::table('empresa')->where('IdEmpresa', self::EMPRESA_A)->value('sol_clave'), false));
        // El propio estudio también se configura (sale primero en la lista)
        $this->get(route('estudio.index'))->assertSeeInOrder(['TU ESTUDIO', 'Importar plan contable']);
        $this->post(route('estudio.configurar', $this->estudio), ['tipo_empresa' => 'SERVICIO', 'cta_compras' => '601111'])->assertSessionHas('success');
        $this->assertSame('SERVICIO', Estudio::tipoEmpresa($this->estudio));
        $this->post(route('estudio.configurar', '20999999990'), ['client_id' => 'X'])->assertNotFound();
    }

    public function test_el_plan_contable_se_importa_desde_configurar_tambien_el_del_estudio(): void
    {
        $excel = fn () => new UploadedFile((new Excel)->hoja('Plan', [['Pckey', 'Nomcta', 'Tipcta', 'Orden1', 'Cargo', 'Abono']],
            [['60', 'COMPRAS', '1', '', '', ''], ['60111', 'MERCADERÖAS MANUFACTURADAS', '3', '', '20111', '61111']])->guardar(), 'plan.xlsx', null, null, true);

        foreach ([self::EMPRESA_A, $this->estudio] as $ruc) {
            $this->post(route('estudio.plan', $ruc), ['archivo' => $excel()])->assertSessionHas('success', fn ($m) => str_contains($m, '2 cuentas leídas'));
            $this->assertSame('MERCADERÍAS MANUFACTURADAS', DB::table('conta_plan')->where('IdEmpresa', $ruc)->where('cuenta', '60111')->value('descripcion'));
        }
        // Solo en su empresa: la otra no recibe el plan
        $this->assertFalse(DB::table('conta_plan')->where('IdEmpresa', self::EMPRESA_B)->where('cuenta', '60111')->exists());
    }

    public function test_cada_empresa_trae_sus_xml_con_su_propia_clave_sol_y_se_cuentan_en_el_panel(): void
    {
        // Base central de mentira en memoria para el contador del panel
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'services.jsonpe.token' => 'token-de-prueba']);
        DB::purge('central');
        Schema::connection('central')->create('clientes', fn (Blueprint $t) => $t->id());
        (include database_path('migrations/central/2027_01_22_000001_estudios_y_consumo_xml.php'))->up();
        app()->instance('tenancy.cliente', (new Cliente)->forceFill(['id' => 7, 'ruc' => $this->estudio, 'sol_usuario' => 'SOLDELESTUDIO', 'sol_clave' => 'clave-estudio']));

        foreach ([self::EMPRESA_A => 'SOLA', self::EMPRESA_B => 'SOLB'] as $ruc => $usuario) {
            DB::table('empresa')->where('IdEmpresa', $ruc)->update(['sol_usuario' => $usuario, 'sol_clave' => encrypt('clave-'.$usuario, false)]);
        }
        $zip = tempnam(sys_get_temp_dir(), 'zip');
        $z = new \ZipArchive;
        $z->open($zip, \ZipArchive::OVERWRITE);
        $z->addFromString('F001-134277.xml', CompraXmlTest::factura(self::EMPRESA_A));
        $z->close();
        Http::fake(['*' => Http::response(['success' => true, 'data' => ['xml_base64' => base64_encode(file_get_contents($zip))]])]);

        $this->cambiar(self::EMPRESA_A);
        $this->assertNotNull(XmlJsonPe::traer(self::EMPRESA_A, '20553510661', '01', 'F001', '134277')['xml']);
        Http::assertSent(fn (Peticion $p) => $p['ruc'] === self::EMPRESA_A && $p['usuario'] === 'SOLA' && $p['password'] === 'clave-SOLA');
        Http::assertNotSent(fn (Peticion $p) => $p['usuario'] === 'SOLB' || $p['usuario'] === 'SOLDELESTUDIO');

        $mes = DB::connection('central')->table('consumo_xml')->where('cliente_id', 7)->first();
        $this->assertSame([1, 1], [(int) $mes->consultas, (int) $mes->traidos], 'El panel cuenta cada XML pedido a json.pe.');

        // Una empresa sin su Clave SOL no usa la del estudio
        DB::table('empresa')->where('IdEmpresa', self::EMPRESA_B)->update(['sol_usuario' => null, 'sol_clave' => null]);
        $this->cambiar(self::EMPRESA_B);
        $this->assertStringContainsString('Empresas del estudio', (string) XmlJsonPe::falta());
        $this->assertTrue(XmlJsonPe::traer(self::EMPRESA_B, '20553510661', '01', 'F001', '1')['detener']);
        Http::assertSentCount(1);
    }

    public function test_guardar_desde_una_pestana_de_otra_empresa_se_rechaza(): void
    {
        // Pestaña 1 abierta en A; en la pestaña 2 se cambió a B
        $this->cambiar(self::EMPRESA_A);
        $this->get(route('inicio'))->assertOk()->assertSee('<meta name="empresa-activa" content="'.self::EMPRESA_A.'">', false);
        $this->cambiar(self::EMPRESA_B);

        // Lo que se guarda desde la pantalla de A no cae en B
        $this->postJson(route('estudio.configurar', self::EMPRESA_A), ['cta_compras' => '63141'], ['X-Empresa' => self::EMPRESA_A])
            ->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'recarga la página'));
        $this->from(route('inicio'))->post(route('estudio.configurar', self::EMPRESA_A), ['cta_compras' => '63141', '_empresa' => self::EMPRESA_A])
            ->assertRedirect(route('inicio'))->assertSessionHas('error');
        $this->assertNull(DB::table('concar_config')->where('IdEmpresa', self::EMPRESA_A)->value('cta_compras'));

        // Desde una pantalla de la empresa actual sí se guarda, y el selector de una pestaña vieja sigue funcionando
        $this->postJson(route('estudio.configurar', self::EMPRESA_A), ['cta_compras' => '63141'], ['X-Empresa' => self::EMPRESA_B])->assertRedirect();
        $this->post(route('estudio.cambiar'), ['ruc' => self::EMPRESA_A, '_empresa' => self::EMPRESA_B])->assertRedirect(route('inicio'));
        $this->assertSame(self::EMPRESA_A, (string) $this->usuario->fresh()->IdEmpresa);
    }

    public function test_dos_pc_con_el_mismo_usuario_trabajan_cada_una_en_su_empresa(): void
    {
        $meta = fn (string $ruc) => '<meta name="empresa-activa" content="'.$ruc.'">';
        $this->cambiar(self::EMPRESA_A);
        $pc1 = session()->all();

        // En otra PC, con el mismo usuario, se cambia a B
        $this->flushSession();
        $this->cambiar(self::EMPRESA_B);
        $pc2 = session()->all();

        // La primera PC sigue en A (antes saltaba a B) y la segunda en B
        $this->flushSession();
        $this->withSession($pc1)->get(route('inicio'))->assertOk()->assertSee($meta(self::EMPRESA_A), false);
        $this->flushSession();
        $this->withSession($pc2)->get(route('inicio'))->assertOk()->assertSee($meta(self::EMPRESA_B), false);

        // Al volver a ingresar sigue en la última que se eligió
        $this->flushSession();
        $this->get(route('inicio'))->assertOk()->assertSee($meta(self::EMPRESA_B), false);
    }

    public function test_al_registrar_la_empresa_se_ponen_de_una_vez_sus_claves_y_cuentas(): void
    {
        $this->post(route('estudio.guardar'), ['ruc' => '20600695771', 'razon_social' => 'NUBEFACT SA',
            'sol_usuario' => 'nubeprin', 'sol_clave' => 'CLAVE-PRINCIPAL', 'client_id' => 'ID-API', 'client_secret' => 'SECRETO-API',
            'cta_compras' => '6365', 'cta_por_pagar' => '42121'])->assertSessionHasNoErrors()->assertSessionHas('success');

        $fila = DB::table('empresa')->where('IdEmpresa', '20600695771')->first();
        $this->assertSame(['NUBEPRIN', 'ID-API'], [$fila->sol_usuario, $fila->client_id]);
        $this->assertSame('CLAVE-PRINCIPAL', decrypt($fila->sol_clave, false));
        $this->assertSame('6365', DB::table('concar_config')->where('IdEmpresa', '20600695771')->value('cta_compras'));
    }

    public function test_el_sire_entra_con_la_clave_sol_principal_si_no_hay_otro_usuario(): void
    {
        $this->post(route('estudio.configurar', self::EMPRESA_A), ['client_id' => 'ID-A', 'client_secret' => 'SECRETO-A', 'sol_usuario' => 'PRINCIPAL', 'sol_clave' => 'CLAVE-PRIN']);
        Http::fake(['*oauth2/token*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]), '*' => Http::response([])]);

        $empresa = Empresa::find(self::EMPRESA_A);
        $this->assertTrue(Sire::configurado($empresa), 'Con la Clave SOL principal basta.');
        (new Sire($empresa))->token();
        Http::assertSent(fn (Peticion $p) => $p['username'] === self::EMPRESA_A.'PRINCIPAL' && $p['password'] === 'CLAVE-PRIN');

        // Si se puso un usuario secundario para el SIRE, entra con ese
        $this->post(route('estudio.configurar', self::EMPRESA_A), ['client_id' => 'ID-A', 'sire_usuario' => 'SIRE01', 'sire_clave' => 'CLAVE-SIRE', 'sol_usuario' => 'PRINCIPAL']);
        (new Sire(Empresa::find(self::EMPRESA_A)))->token(true);
        Http::assertSent(fn (Peticion $p) => $p['username'] === self::EMPRESA_A.'SIRE01' && $p['password'] === 'CLAVE-SIRE');
    }

    public function test_tambien_se_registran_personas_naturales_con_ruc_10(): void
    {
        $this->post(route('estudio.guardar'), ['ruc' => '10609005110', 'razon_social' => 'PERSONA NATURAL CON NEGOCIO'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertTrue(Estudio::puede($this->usuario, '10609005110'));
        $this->cambiar('10609005110');
        $this->assertSame('10609005110', (string) $this->usuario->IdEmpresa);
    }
}
