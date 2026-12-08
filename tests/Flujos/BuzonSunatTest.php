<?php

namespace Tests\Flujos;

use App\Models\Empresa;
use App\Support\Sunat\BuzonSol;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOut;
use Symfony\Component\Process\Process as SymfonyProcess;

/** Buzón SOL de SUNAT: lo que el lector trae se guarda una sola vez, nunca se da por vacío sin confirmar y se configura por empresa */
class BuzonSunatTest extends FlujoTestCase
{
    /** @var list<array> lo que pidió el sistema al lector */
    private array $pedidos = [];

    protected function tearDown(): void
    {
        BuzonSol::$lector = null;
        parent::tearDown();
    }

    private function lectorDevuelve(array $respuesta): void
    {
        BuzonSol::$lector = function (array $datos) use ($respuesta) {
            $this->pedidos[] = $datos;

            return $respuesta;
        };
    }

    private function empresa(): Empresa
    {
        $e = Empresa::find($this->usuario->IdEmpresa);
        $e->forceFill(['buzon_activo' => true, 'buzon_usuario' => 'BUZON01', 'buzon_clave' => 'secreta'])->save();

        return $e->refresh();
    }

    public function test_si_sunat_no_responde_a_tiempo_queda_como_error_sin_romper_la_revision(): void
    {
        $empresa = $this->empresa();
        Process::fake(function () {
            $sinTiempo = new SymfonyProcess(['node']);

            throw new ProcessTimedOutException(new SymfonyTimedOut($sinTiempo, SymfonyTimedOut::TYPE_GENERAL), new FakeProcessResult);
        });

        $r = BuzonSol::revisar($empresa, null);

        $this->assertSame('ERROR', $r['estado']);
        $this->assertStringContainsString('tardó demasiado', $r['mensaje']);
        $this->assertSame('ERROR', DB::table('buzon_sunat_revisiones')->where('IdEmpresa', $empresa->IdEmpresa)->orderByDesc('id')->value('estado'));
    }

    public function test_guarda_cada_notificacion_una_sola_vez_y_marca_las_urgentes(): void
    {
        $empresa = $this->empresa();
        $mensajes = [
            ['asunto' => 'Notificación de Resolución de Ejecución Coactiva N° 0230060123456', 'fecha' => '01/12/2026 10:15:00', 'etiqueta' => 'IMPORTANTE'],
            ['asunto' => 'Constancia de presentación PDT 621', 'fecha' => '28/11/2026 18:02:00', 'etiqueta' => ''],
        ];
        $this->lectorDevuelve(['estado' => 'OK', 'total' => 2, 'mensajes' => $mensajes]);

        $r = BuzonSol::revisar($empresa, null);

        $this->assertSame(['OK', 2], [$r['estado'], $r['nuevas']]);
        $this->assertSame([$empresa->IdEmpresa, 'BUZON01', 'secreta'], [$this->pedidos[0]['ruc'], $this->pedidos[0]['usuario'], $this->pedidos[0]['clave']],
            'Entra con el usuario secundario del buzón.');
        $coactiva = DB::table('buzon_sunat')->where('numero', '0230060123456')->first();
        $this->assertSame(['RESOLUCIÓN DE EJECUCIÓN COACTIVA', 1], [$coactiva->tipo, (int) $coactiva->urgente]);
        $this->assertSame(0, (int) DB::table('buzon_sunat')->where('asunto', 'like', 'Constancia%')->value('urgente'));

        // La siguiente revisión: lo mismo más una nueva
        $this->lectorDevuelve(['estado' => 'OK', 'total' => 3, 'mensajes' => [...$mensajes,
            ['asunto' => 'Notificación de Orden de Pago N° 0230030998877', 'fecha' => '02/12/2026 08:00:00', 'etiqueta' => '']]]);
        $this->assertSame(1, BuzonSol::revisar($empresa, null)['nuevas']);
        $this->assertSame(3, DB::table('buzon_sunat')->where('IdEmpresa', $empresa->IdEmpresa)->count());
    }

    public function test_las_tildes_danadas_de_sunat_se_guardan_bien_y_salen_en_el_inicio(): void
    {
        $empresa = $this->empresa();
        $this->lectorDevuelve(['estado' => 'OK', 'mensajes' => [
            ['asunto' => 'NotificaciÃ³n de ResoluciÃ³n Coactiva NÂ° 1230071042313', 'fecha' => '18/06/2026 15:00:00'],
            ['asunto' => 'Notificación Carta N° 009491320267M0300', 'fecha' => '16/11/2026 16:49:00'],
        ]]);

        BuzonSol::revisar($empresa, null);

        $coactiva = DB::table('buzon_sunat')->where('numero', '1230071042313')->first();
        $this->assertSame(['Notificación de Resolución Coactiva N° 1230071042313', 1], [$coactiva->asunto, (int) $coactiva->urgente]);
        $this->get(route('inicio'))->assertOk()->assertSee('2 notificación(es) de SUNAT sin ver')->assertSee('1 urgente(s)');

        $this->from(route('sunat.buzon'))->post(route('sunat.buzon.vistas'))->assertSessionHas('success');
        $this->assertSame(0, DB::table('buzon_sunat')->whereNull('visto_at')->count());
        $this->get(route('inicio'))->assertOk()->assertDontSee('de SUNAT sin ver');
    }

    public function test_leer_trae_el_contenido_y_el_pdf_de_la_notificacion(): void
    {
        Storage::fake('local');
        $empresa = $this->empresa();
        $this->lectorDevuelve(['estado' => 'OK', 'mensajes' => [['asunto' => 'Notificación de Orden de Pago N° 0230030998877', 'fecha' => '02/12/2026 08:00:00']]]);
        BuzonSol::revisar($empresa, null);
        $id = (int) DB::table('buzon_sunat')->value('id');

        // El lector abre esa notificación (por su fecha y número) y deja en la carpeta lo que bajó de SUNAT
        BuzonSol::$lector = function (array $datos) {
            $this->pedidos[] = $datos;
            file_put_contents($datos['carpeta'].'/OP_0230030998877.pdf', '%PDF-1.4 prueba');
            file_put_contents($datos['carpeta'].'/captura.png', 'png');

            return ['estado' => 'LEIDO', 'detalle' => "Orden de Pago N° 0230030998877\nImporte: S/ 1,250.00", 'archivos' => [['nombre' => 'OP_0230030998877.pdf'], ['nombre' => '../.env']]];
        };
        $this->postJson(route('sunat.buzon.leer', $id))->assertOk()->assertJson(['estado' => 'LEIDO']);

        $this->assertSame(['fecha' => '02/12/2026 08:00', 'numero' => '0230030998877', 'buzon' => 'NOTIFICACIONES'], end($this->pedidos)['leer']);
        $n = DB::table('buzon_sunat')->where('id', $id)->first();
        $this->assertNotNull($n->leido_at);
        $this->assertSame(['OP_0230030998877.pdf', 'captura.png'], json_decode($n->archivos, true), 'Solo lo que de verdad está en su carpeta.');
        $this->get(route('sunat.buzon'))->assertOk()->assertSee('Importe: S/ 1,250.00')->assertSee('📄 Ver');
        $this->get(route('sunat.buzon.archivo', [$id, 'OP_0230030998877.pdf']))->assertOk();
        $this->get(route('sunat.buzon.archivo', [$id, 'otro.pdf']))->assertNotFound();
    }

    public function test_lee_los_dos_buzones_de_sunat_notificaciones_y_mensajes(): void
    {
        $empresa = $this->empresa();
        $this->lectorDevuelve(['estado' => 'OK', 'mensajes' => [
            ['asunto' => 'Notificación Carta N° 000185820267M0300', 'fecha' => '06/03/2026 16:32:00', 'buzon' => 'NOTIFICACIONES'],
            ['asunto' => 'Constancia de presentación PDT 621', 'fecha' => '20/11/2026 18:00:00', 'buzon' => 'MENSAJES'],
            ['asunto' => 'Recuerda tu fecha de vencimiento', 'fecha' => '25/11/2026 09:00:00', 'buzon' => 'MENSAJES'],
        ]]);

        $this->assertSame(3, BuzonSol::revisar($empresa, null)['nuevas']);

        $this->assertSame(['MENSAJES' => 2, 'NOTIFICACIONES' => 1], DB::table('buzon_sunat')->groupBy('buzon')->orderBy('buzon')
            ->selectRaw('buzon, COUNT(*) as n')->pluck('n', 'buzon')->map(fn ($n) => (int) $n)->all());
        // El Inicio avisa solo las notificaciones (lo legal), no los mensajes
        $this->get(route('inicio'))->assertOk()->assertSee('1 notificación(es) de SUNAT sin ver');
        // La campanita de arriba muestra lo que nadie vio, de los dos buzones
        $this->assertMatchesRegularExpression('/title="Buzón SUNAT".*?<span[^>]*>\s*3\s*<\/span>/s', $this->get(route('sunat.buzon'))->assertOk()->getContent());
        // Filtro Mensajes (la notificación ya vista no sale ni en la campanita)
        DB::table('buzon_sunat')->where('buzon', 'NOTIFICACIONES')->update(['visto_at' => now()]);
        $this->get(route('sunat.buzon', ['ver' => 'mensajes']))->assertOk()->assertSee('Recuerda tu fecha de vencimiento')->assertDontSee('000185820267M0300');

        // Al abrir un mensaje, el lector va al Buzón Mensajes
        $id = (int) DB::table('buzon_sunat')->where('asunto', 'Recuerda tu fecha de vencimiento')->value('id');
        BuzonSol::$lector = function (array $datos) {
            $this->pedidos[] = $datos;

            return ['estado' => 'NO_ENCONTRADA', 'mensaje' => 'No se encontró esa notificación en el buzón.'];
        };
        $this->postJson(route('sunat.buzon.leer', $id));
        $this->assertSame('MENSAJES', end($this->pedidos)['leer']['buzon']);
    }

    public function test_con_sunafil_activo_revisa_tambien_su_casilla_con_la_misma_clave(): void
    {
        config(['services.sunat_buzon.sunafil_activo' => true]);
        $empresa = $this->empresa();
        $empresa->forceFill(['buzon_sunafil' => true])->save();
        BuzonSol::$lector = function (array $datos) {
            $this->pedidos[] = $datos;

            return ($datos['sistema'] ?? 'SUNAT') === 'SUNAFIL'
                ? ['estado' => 'OK', 'mensajes' => [['asunto' => 'Citación a inspección laboral', 'fecha' => '01/12/2026 00:00:00', 'buzon' => 'SUNAFIL']]]
                : ['estado' => 'VACIO', 'total' => 0, 'mensajes' => []];
        };

        $r = BuzonSol::revisar($empresa->refresh(), null);

        $this->assertSame(['SUNAT', 'SUNAFIL'], array_map(fn ($p) => $p['sistema'] ?? 'SUNAT', $this->pedidos));
        $this->assertSame(['VACIO', 1], [$r['estado'], $r['nuevas']]);
        $sunafil = DB::table('buzon_sunat')->where('buzon', 'SUNAFIL')->first();
        $this->assertSame(1, (int) $sunafil->urgente, 'Una citación a inspección es urgente.');
        $this->assertSame(['SUNAFIL', 'SUNAT'], DB::table('buzon_sunat_revisiones')->orderBy('sistema')->pluck('sistema')->all());
        $this->get(route('sunat.buzon', ['ver' => 'sunafil']))->assertOk()->assertSee('Citación a inspección laboral')->assertSee('Abrir SUNAFIL');
        $this->postJson(route('sunat.buzon.leer', $sunafil->id))->assertStatus(422);
    }

    public function test_sunafil_apagado_no_se_revisa_ni_se_muestra(): void
    {
        $empresa = $this->empresa();
        $empresa->forceFill(['buzon_sunafil' => true])->save();
        $this->lectorDevuelve(['estado' => 'VACIO', 'total' => 0, 'mensajes' => []]);

        BuzonSol::revisar($empresa->refresh(), null);

        $this->assertSame(['SUNAT'], array_map(fn ($p) => $p['sistema'] ?? 'SUNAT', $this->pedidos));
        $this->get(route('sunat.buzon'))->assertOk()->assertDontSee('SUNAFIL');
    }

    public function test_si_no_pudo_leer_la_lista_no_lo_da_por_vacio(): void
    {
        $empresa = $this->empresa();
        $this->lectorDevuelve(['estado' => 'SIN_CONFIRMAR', 'mensaje' => 'Entró al buzón pero no pudo leer la lista.', 'mensajes' => []]);

        $r = BuzonSol::revisar($empresa, null);

        $this->assertSame('SIN_CONFIRMAR', $r['estado']);
        $this->assertSame('SIN_CONFIRMAR', DB::table('buzon_sunat_revisiones')->where('IdEmpresa', $empresa->IdEmpresa)->value('estado'));
        $this->get(route('sunat.buzon'))->assertOk()->assertSee('No se pudo leer la lista')->assertDontSee('buzón vacío');
    }

    public function test_sin_ninguna_clave_no_intenta_entrar(): void
    {
        $empresa = Empresa::find($this->usuario->IdEmpresa);
        $empresa->forceFill(['buzon_activo' => true, 'buzon_usuario' => null, 'buzon_clave' => null, 'sol_usuario' => null, 'sol_clave' => null])->save();
        $this->lectorDevuelve(['estado' => 'OK', 'mensajes' => []]);

        $this->assertSame('SIN_CLAVE', BuzonSol::revisar($empresa->refresh(), null)['estado']);
        $this->assertSame([], $this->pedidos);
    }

    public function test_el_administrador_lo_activa_revisa_ahora_y_marca_visto(): void
    {
        $ruc = $this->usuario->IdEmpresa;
        Empresa::find($ruc)->forceFill(['sol_usuario' => null, 'sol_clave' => null])->save();

        // Sin clave SOL guardada no deja activarlo
        $this->from(route('sunat.buzon'))->post(route('sunat.buzon.guardar', $ruc), ['activo' => 1])->assertSessionHasErrors('buzon_usuario');
        $this->from(route('sunat.buzon'))->post(route('sunat.buzon.guardar', $ruc), ['activo' => 1, 'buzon_usuario' => 'buzon01', 'buzon_clave' => 'secreta'])
            ->assertSessionHas('success');
        $empresa = Empresa::find($ruc);
        $this->assertSame([true, 'BUZON01', 'secreta'], [(bool) $empresa->buzon_activo, $empresa->buzon_usuario, $empresa->buzon_clave]);
        $this->assertNotSame('secreta', DB::table('empresa')->where('IdEmpresa', $ruc)->value('buzon_clave'), 'La clave se guarda cifrada.');

        $this->lectorDevuelve(['estado' => 'OK', 'total' => 1, 'mensajes' => [['asunto' => 'Notificación de Requerimiento N° 0222240012345', 'fecha' => '02/12/2026 09:30:00']]]);
        $this->postJson(route('sunat.buzon.revisar', $ruc))->assertOk()->assertJson(['estado' => 'OK', 'nuevas' => 1]);

        $this->get(route('sunat.buzon'))->assertOk()->assertSee('Notificación de Requerimiento N° 0222240012345')->assertSee('1 sin ver');
        $id = DB::table('buzon_sunat')->value('id');
        $this->postJson(route('sunat.buzon.visto', $id), ['visto' => true])->assertOk();
        $this->assertNotNull(DB::table('buzon_sunat')->where('id', $id)->value('visto_at'));
        $this->get(route('sunat.buzon', ['ver' => 'nuevas']))->assertOk()->assertSee('Sin notificaciones.');
    }
}
