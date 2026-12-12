<?php

// Panel multi-empresa (base central). Se carga desde bootstrap/app.php con dominio admin.{dominio} y prefijo TENANCY_ADMIN_RUTA.

use App\Http\Controllers\Admin\AccesoController;
use App\Http\Controllers\Admin\AgendaController;
use App\Http\Controllers\Admin\AgenteController;
use App\Http\Controllers\Admin\AlertaController;
use App\Http\Controllers\Admin\AnuncioController;
use App\Http\Controllers\Admin\AsistenteController;
use App\Http\Controllers\Admin\BaseDatosController;
use App\Http\Controllers\Admin\CertificadoController;
use App\Http\Controllers\Admin\ClienteController;
use App\Http\Controllers\Admin\ComprobanteController;
use App\Http\Controllers\Admin\ContratoController;
use App\Http\Controllers\Admin\CorreccionProductosController;
use App\Http\Controllers\Admin\DatosCobroController;
use App\Http\Controllers\Admin\DiagnosticoController;
use App\Http\Controllers\Admin\ErrorController;
use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\Admin\MarcaController;
use App\Http\Controllers\Admin\PerfilController;
use App\Http\Controllers\Admin\PromocionController;
use App\Http\Controllers\Admin\ProspectoController;
use App\Http\Controllers\Admin\RespaldoController;
use App\Http\Controllers\Admin\ServidorController;
use App\Http\Controllers\Admin\SoporteIaController;
use App\Http\Controllers\Admin\TableroController;
use App\Http\Controllers\Admin\TelegramController;
use App\Http\Controllers\Admin\TicketController;
use App\Http\Controllers\Admin\TutorialController;
use App\Http\Controllers\Admin\UsuarioController;
use App\Http\Controllers\Admin\VisitaController;
use App\Http\Middleware\PanelActivo;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('admin.clientes.index'));

Route::get('/login', [LoginController::class, 'create'])->name('login');
Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:10,1');

Route::middleware(['auth:superadmin', PanelActivo::class])->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/tablero', [TableroController::class, 'index'])->name('tablero');
    // Agenda: la de cada usuario y la general de su marca, con avisos por Telegram
    Route::get('/agenda', [AgendaController::class, 'index'])->name('agenda.index');
    Route::post('/agenda/telegram/enlace', [AgendaController::class, 'telegramEnlace'])->name('agenda.telegram.enlace');
    Route::post('/agenda/telegram/verificar', [AgendaController::class, 'telegramVerificar'])->middleware('throttle:60,1')->name('agenda.telegram.verificar');
    Route::post('/agenda/telegram/quitar', [AgendaController::class, 'telegramQuitar'])->name('agenda.telegram.quitar');
    Route::post('/agenda/telegram/probar', [AgendaController::class, 'telegramProbar'])->middleware('throttle:10,1')->name('agenda.telegram.probar');
    Route::post('/agenda/{id?}', [AgendaController::class, 'guardar'])->whereNumber('id')->name('agenda.guardar');
    Route::post('/agenda/{id}/eliminar', [AgendaController::class, 'eliminar'])->whereNumber('id')->name('agenda.eliminar');
    Route::get('/clientes', [ClienteController::class, 'index'])->name('clientes.index');
    Route::get('/clientes/nuevo', [ClienteController::class, 'create'])->name('clientes.create');
    Route::post('/clientes', [ClienteController::class, 'store'])->name('clientes.store');
    Route::get('/clientes/{cliente}/editar', [ClienteController::class, 'edit'])->whereNumber('cliente')->name('clientes.edit');
    Route::patch('/clientes/{cliente}', [ClienteController::class, 'update'])->whereNumber('cliente')->name('clientes.update');
    Route::post('/clientes/{cliente}/estado', [ClienteController::class, 'estado'])->whereNumber('cliente')->name('clientes.estado');
    Route::post('/clientes/{cliente}/aviso', [ClienteController::class, 'aviso'])->whereNumber('cliente')->name('clientes.aviso');
    Route::post('/clientes/{cliente}/aviso/quitar', [ClienteController::class, 'quitarAviso'])->whereNumber('cliente')->name('clientes.aviso.quitar');
    Route::post('/clientes/{cliente}/https', [ClienteController::class, 'https'])->whereNumber('cliente')->name('clientes.https');
    Route::post('/clientes/{cliente}/pagado', [ClienteController::class, 'pagado'])->whereNumber('cliente')->name('clientes.pagado');
    Route::post('/clientes/{cliente}/eliminar', [ClienteController::class, 'eliminar'])->whereNumber('cliente')->name('clientes.eliminar');
    Route::post('/clientes/{cliente}/eliminar-todo', [ClienteController::class, 'eliminarTodo'])->whereNumber('cliente')->name('clientes.eliminar.todo');
    Route::get('/clientes/{cliente}/reiniciar', [ClienteController::class, 'reiniciarPrevia'])->whereNumber('cliente')->name('clientes.reiniciar');
    Route::post('/clientes/{cliente}/reiniciar', [ClienteController::class, 'reiniciar'])->whereNumber('cliente')->name('clientes.reiniciar.confirmar');
    Route::get('/mensajes', [ClienteController::class, 'mensajesWeb'])->name('mensajes.index');
    Route::get('/logos', [ClienteController::class, 'logos'])->name('logos.index');
    Route::get('/agente', [AgenteController::class, 'index'])->name('agente.index');
    Route::post('/agente', [AgenteController::class, 'subir'])->name('agente.subir');
    Route::get('/respaldos', [RespaldoController::class, 'index'])->name('respaldos.index');
    Route::post('/respaldos/crear', [RespaldoController::class, 'crear'])->name('respaldos.crear');
    Route::post('/respaldos/todas', [RespaldoController::class, 'crearTodas'])->name('respaldos.todas');
    Route::get('/respaldos/todas/descargar', [RespaldoController::class, 'descargarTodas'])->name('respaldos.todas.descargar');
    Route::get('/respaldos/descargar', [RespaldoController::class, 'descargar'])->name('respaldos.descargar');
    Route::post('/respaldos/eliminar', [RespaldoController::class, 'eliminar'])->name('respaldos.eliminar');
    Route::post('/respaldos/restaurar', [RespaldoController::class, 'restaurar'])->name('respaldos.restaurar');
    Route::post('/respaldos/huerfana/eliminar', [RespaldoController::class, 'eliminarHuerfana'])->name('respaldos.huerfana.eliminar');
    Route::post('/logos', [ClienteController::class, 'logosSubir'])->name('logos.subir');
    Route::post('/logos/eliminar', [ClienteController::class, 'logoEliminar'])->name('logos.eliminar');
    Route::post('/mensajes/{id}/atendido', [ClienteController::class, 'mensajeWebAtendido'])->whereNumber('id')->name('mensajes.atendido');
    Route::get('/planes', [ClienteController::class, 'planesIndex'])->name('planes.index');
    Route::post('/planes/{plan?}', [ClienteController::class, 'planesGuardar'])->whereNumber('plan')->name('planes.guardar');
    Route::post('/planes/{plan}/eliminar', [ClienteController::class, 'planesEliminar'])->whereNumber('plan')->name('planes.eliminar');
    Route::get('/visitas', [VisitaController::class, 'index'])->name('visitas.index');
    Route::get('/anuncios', [AnuncioController::class, 'index'])->name('anuncios.index');
    Route::post('/anuncios/{id?}', [AnuncioController::class, 'guardar'])->whereNumber('id')->name('anuncios.guardar');
    Route::post('/anuncios/{id}/estado', [AnuncioController::class, 'estado'])->whereNumber('id')->name('anuncios.estado');
    Route::post('/anuncios/{id}/eliminar', [AnuncioController::class, 'eliminar'])->whereNumber('id')->name('anuncios.eliminar');
    Route::get('/promociones', [PromocionController::class, 'index'])->name('promociones.index');
    Route::post('/promociones/{id?}', [PromocionController::class, 'guardar'])->whereNumber('id')->name('promociones.guardar');
    Route::post('/promociones/{id}/estado', [PromocionController::class, 'estado'])->whereNumber('id')->name('promociones.estado');
    Route::post('/promociones/{id}/eliminar', [PromocionController::class, 'eliminar'])->whereNumber('id')->name('promociones.eliminar');
    Route::get('/tutoriales', [TutorialController::class, 'index'])->name('tutoriales.index');
    Route::post('/tutoriales/{id?}', [TutorialController::class, 'guardar'])->whereNumber('id')->name('tutoriales.guardar');
    Route::post('/tutoriales/{id}/eliminar', [TutorialController::class, 'eliminar'])->whereNumber('id')->name('tutoriales.eliminar');
    Route::get('/certificados', [CertificadoController::class, 'index'])->name('certificados.index');
    Route::post('/certificados/{id?}', [CertificadoController::class, 'guardar'])->whereNumber('id')->name('certificados.guardar');
    Route::post('/certificados/{id}/eliminar', [CertificadoController::class, 'eliminar'])->whereNumber('id')->name('certificados.eliminar');
    Route::get('/prospectos', [ProspectoController::class, 'index'])->name('prospectos.index');
    Route::get('/prospectos/excel', [ProspectoController::class, 'excel'])->name('prospectos.excel');
    Route::post('/prospectos/carta/{id}/contactado', [ProspectoController::class, 'contactado'])->whereNumber('id')->name('prospectos.contactado');
    Route::get('/clientes/{cliente}/accesos', [AccesoController::class, 'index'])->whereNumber('cliente')->name('clientes.accesos');
    Route::post('/clientes/{cliente}/accesos/{usuario}', [AccesoController::class, 'clave'])->whereNumber(['cliente', 'usuario'])->middleware('throttle:20,1')->name('clientes.accesos.clave');
    // Equipos de la empresa: soporte los autoriza o bloquea (si se quedó sin un equipo de confianza)
    Route::post('/clientes/{cliente}/equipos/{id}', [AccesoController::class, 'equipo'])->whereNumber('cliente')->where('id', '[0-9]+|todos')->middleware('throttle:30,1')->name('clientes.equipos');
    // Contrato de servicio: generarlo, ver el DNI y el contrato firmado, aprobarlo u observarlo
    Route::get('/clientes/{cliente}/contrato', [ContratoController::class, 'index'])->whereNumber('cliente')->name('clientes.contrato');
    Route::post('/clientes/{cliente}/contrato', [ContratoController::class, 'generar'])->whereNumber('cliente')->name('clientes.contrato.generar');
    Route::post('/clientes/{cliente}/contrato/{id}/revisar', [ContratoController::class, 'revisar'])->whereNumber(['cliente', 'id'])->name('clientes.contrato.revisar');
    Route::get('/clientes/{cliente}/contrato/{id}/pdf', [ContratoController::class, 'pdf'])->whereNumber(['cliente', 'id'])->name('clientes.contrato.pdf');
    Route::get('/clientes/{cliente}/contrato/{id}/{campo}', [ContratoController::class, 'archivo'])->whereNumber(['cliente', 'id'])
        ->whereIn('campo', ['dni_frente', 'dni_reverso', 'firma', 'escaneado'])->name('clientes.contrato.archivo');
    // Alertas (⚠️): cambios delicados de la empresa para revisar y descartar; y su bitácora en Excel
    Route::get('/clientes/{cliente}/alertas', [AlertaController::class, 'index'])->whereNumber('cliente')->name('clientes.alertas');
    Route::post('/clientes/{cliente}/alertas/descartar', [AlertaController::class, 'descartar'])->whereNumber('cliente')->name('clientes.alertas.descartar');
    Route::get('/clientes/{cliente}/bitacora/excel', [AlertaController::class, 'bitacoraExcel'])->whereNumber('cliente')->middleware('throttle:10,1')->name('clientes.bitacora.excel');
    // 🩺 Soporte de la empresa: diagnóstico con arreglos de un clic, ver su sistema como uno de sus usuarios y su línea de tiempo
    Route::get('/clientes/{cliente}/diagnostico', [DiagnosticoController::class, 'index'])->whereNumber('cliente')->name('clientes.diagnostico');
    Route::post('/clientes/{cliente}/diagnostico/arreglar', [DiagnosticoController::class, 'herramienta'])->whereNumber('cliente')->middleware('throttle:30,1')->name('clientes.diagnostico.arreglar');
    Route::post('/clientes/{cliente}/soporte/{usuario}', [DiagnosticoController::class, 'soporte'])->whereNumber(['cliente', 'usuario'])->middleware('throttle:20,1')->name('clientes.soporte');
    Route::get('/clientes/{cliente}/linea-tiempo', [DiagnosticoController::class, 'lineaTiempo'])->whereNumber('cliente')->name('clientes.linea_tiempo');
    Route::get('/clientes/{cliente}/comprobantes', [ComprobanteController::class, 'index'])->whereNumber('cliente')->name('clientes.comprobantes');
    Route::post('/clientes/{cliente}/comprobantes/resumen', [ComprobanteController::class, 'resumen'])->whereNumber('cliente')->name('clientes.comprobantes.resumen');
    Route::post('/clientes/{cliente}/comprobantes/resumenes/{res}/ticket', [ComprobanteController::class, 'ticket'])->whereNumber(['cliente', 'res'])->middleware('throttle:30,1')->name('clientes.comprobantes.ticket');
    Route::post('/clientes/{cliente}/comprobantes/resumen-dia', [ComprobanteController::class, 'resumenDia'])->whereNumber('cliente')->name('clientes.comprobantes.resumen_dia');
    Route::get('/clientes/{cliente}/comprobantes/{id}/pdf', [ComprobanteController::class, 'pdf'])->whereNumber(['cliente', 'id'])->name('clientes.comprobantes.pdf');
    Route::post('/clientes/{cliente}/guias/{id}', [ComprobanteController::class, 'guia'])->whereNumber(['cliente', 'id'])->name('clientes.guias.accion');
    Route::post('/clientes/{cliente}/comprobantes/{id}', [ComprobanteController::class, 'accion'])->whereNumber(['cliente', 'id'])->name('clientes.comprobantes.accion');
    Route::post('/cartas/{id}/estado', [VisitaController::class, 'cartaEstado'])->whereNumber('id')->name('cartas.estado');
    Route::get('/tickets', [TicketController::class, 'index'])->name('tickets.index');
    Route::get('/tickets/{id}', [TicketController::class, 'show'])->whereNumber('id')->name('tickets.show');
    Route::post('/tickets/{id}/responder', [TicketController::class, 'responder'])->whereNumber('id')->name('tickets.responder');
    Route::post('/tickets/{id}/estado', [TicketController::class, 'estado'])->whereNumber('id')->name('tickets.estado');
    Route::get('/tickets/{id}/archivo/{mensaje}/{n}', [TicketController::class, 'archivo'])->whereNumber(['id', 'mensaje', 'n'])->name('tickets.archivo');
    // Marcas: revendedores con dominio propio (solo el dueño)
    Route::get('/marcas', [MarcaController::class, 'index'])->name('marcas.index');
    Route::post('/marcas/{id?}', [MarcaController::class, 'guardar'])->whereNumber('id')->name('marcas.guardar');
    Route::get('/usuarios', [UsuarioController::class, 'index'])->name('usuarios.index');
    Route::post('/usuarios', [UsuarioController::class, 'store'])->name('usuarios.store');
    Route::post('/usuarios/{usuario}/permiso', [UsuarioController::class, 'permiso'])->whereNumber('usuario')->name('usuarios.permiso');
    Route::post('/usuarios/{usuario}/base-datos', [UsuarioController::class, 'permisoBaseDatos'])->whereNumber('usuario')->name('usuarios.base_datos');
    Route::post('/usuarios/{usuario}/estado', [UsuarioController::class, 'estado'])->whereNumber('usuario')->name('usuarios.estado');
    Route::post('/usuarios/{usuario}/clave', [UsuarioController::class, 'clave'])->whereNumber('usuario')->name('usuarios.clave');
    // Mis cuentas y QR de cobro (cada usuario, también el dueño, puede tener varios)
    // Monitor de errores del sistema (solo el dueño)
    Route::get('/errores', [ErrorController::class, 'index'])->name('errores.index');
    // Quién usa el bot de Telegram, con filtro por empresa (solo el dueño)
    Route::get('/telegram', [TelegramController::class, 'index'])->name('telegram.index');
    // Asistente IA: gasto del mes y qué empresas lo tienen (solo el dueño)
    Route::get('/asistente', [AsistenteController::class, 'index'])->name('asistente.index');
    // Estado del servidor: memoria, disco, MySQL y cuánto pesa la base de cada empresa (solo el dueño)
    Route::get('/servidor', [ServidorController::class, 'index'])->name('servidor.index');
    // Corregir productos de una empresa con un Excel (precios, nombres, costos, estado, stock), sin su usuario (solo el dueño)
    Route::get('/corregir-productos', [CorreccionProductosController::class, 'index'])->name('correccion_productos.index');
    Route::post('/corregir-productos', [CorreccionProductosController::class, 'revisar'])->name('correccion_productos.revisar');
    Route::post('/corregir-productos/vaciar', [CorreccionProductosController::class, 'vaciar'])->middleware('throttle:5,1')->name('correccion_productos.vaciar');
    Route::post('/corregir-productos/{token}', [CorreccionProductosController::class, 'aplicar'])->name('correccion_productos.aplicar');
    // Explorador de bases de solo lectura: tablas, filas y consultas SELECT (solo el dueño)
    Route::get('/base-datos', [BaseDatosController::class, 'index'])->name('basedatos.index');
    Route::post('/base-datos/consulta', [BaseDatosController::class, 'consulta'])->middleware('throttle:60,1')->name('basedatos.consulta');
    // Edición directa en la tabla (celdas, filas borradas y nuevas), aplicada toda junta con la segunda clave abierta
    Route::post('/base-datos/tabla', [BaseDatosController::class, 'tabla'])->middleware('throttle:30,1')->name('basedatos.tabla');
    // Asistente IA que escribe la consulta, y la segunda clave para poder cambiar datos (cada cambio queda registrado)
    Route::post('/base-datos/ia', [BaseDatosController::class, 'ia'])->middleware('throttle:20,1')->name('basedatos.ia');
    Route::post('/base-datos/clave', [BaseDatosController::class, 'clave'])->middleware('throttle:5,1')->name('basedatos.clave');
    Route::post('/base-datos/desbloquear', [BaseDatosController::class, 'desbloquear'])->middleware('throttle:5,1')->name('basedatos.desbloquear');
    Route::post('/base-datos/bloquear', [BaseDatosController::class, 'bloquear'])->name('basedatos.bloquear');
    // Soporte con IA: preguntas sobre la base de una empresa (solo lectura)
    Route::get('/soporte-ia', [SoporteIaController::class, 'index'])->name('soporte_ia.index');
    Route::post('/soporte-ia/{cliente}', [SoporteIaController::class, 'preguntar'])->whereNumber('cliente')->middleware('throttle:20,1')->name('soporte_ia.preguntar');
    Route::post('/soporte-ia/{cliente}/nueva', [SoporteIaController::class, 'nueva'])->whereNumber('cliente')->name('soporte_ia.nueva');
    Route::post('/asistente/{cliente}', [AsistenteController::class, 'guardar'])->whereNumber('cliente')->name('asistente.guardar');
    // Manuales del asistente: tutoriales en PDF que la IA lee una vez para explicar cómo se hace cada cosa
    Route::post('/asistente/manuales', [AsistenteController::class, 'subirManual'])->middleware('throttle:10,1')->name('asistente.manuales.subir');
    Route::post('/asistente/manuales/{id}/leer', [AsistenteController::class, 'leerManual'])->whereNumber('id')->middleware('throttle:10,1')->name('asistente.manuales.leer');
    Route::post('/asistente/manuales/{id}/eliminar', [AsistenteController::class, 'eliminarManual'])->whereNumber('id')->name('asistente.manuales.eliminar');
    Route::post('/errores/probar', [ErrorController::class, 'probar'])->middleware('throttle:5,1')->name('errores.probar');
    Route::post('/errores/resolver-todos', [ErrorController::class, 'resolverTodos'])->name('errores.resolver_todos');
    Route::post('/errores/{id}/resolver', [ErrorController::class, 'resolver'])->whereNumber('id')->name('errores.resolver');
    Route::get('/mis-cobros', [DatosCobroController::class, 'index'])->name('cobros.index');
    Route::post('/mis-cobros/cuenta/{id?}', [DatosCobroController::class, 'guardarCuenta'])->whereNumber('id')->name('cobros.cuenta');
    Route::post('/mis-cobros/qr/{id?}', [DatosCobroController::class, 'guardarQr'])->whereNumber('id')->name('cobros.qr');
    Route::post('/mis-cobros/{id}/eliminar', [DatosCobroController::class, 'eliminar'])->whereNumber('id')->name('cobros.eliminar');
    Route::post('/mis-cobros/whatsapp', [DatosCobroController::class, 'guardarWhatsapp'])->name('cobros.whatsapp');
    // Mi perfil: foto, nombre, celular, cumpleaños y contraseña (una vez por semana)
    Route::get('/mi-perfil', [PerfilController::class, 'index'])->name('perfil');
    Route::post('/mi-perfil', [PerfilController::class, 'guardar'])->name('perfil.guardar');
    Route::post('/mi-perfil/foto/quitar', [PerfilController::class, 'quitarFoto'])->name('perfil.foto.quitar');
    Route::post('/mi-perfil/clave', [PerfilController::class, 'clave'])->middleware('throttle:10,1')->name('perfil.clave');
    Route::get('/subdominio/{sub}', [ClienteController::class, 'revisarSubdominio'])->where('sub', '[A-Za-z0-9-]{1,40}')->name('subdominio');
    Route::get('/ruc/{ruc}', [ClienteController::class, 'consultarRuc'])->where('ruc', '\d{11}')->name('ruc');
    // Buscar la ciudad o el distrito (ubigeo) al crear la empresa
    Route::get('/ubigeos', [ClienteController::class, 'ubigeos'])->name('ubigeos');
});
