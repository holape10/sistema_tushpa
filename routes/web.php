<?php

use App\Http\Controllers\ActivoFijoController;
use App\Http\Controllers\AgenciaController;
use App\Http\Controllers\AgendaController;
use App\Http\Controllers\AlmacenController;
use App\Http\Controllers\AparienciaController;
use App\Http\Controllers\ArqueoCajaController;
use App\Http\Controllers\AsistenciaAdminController;
use App\Http\Controllers\AsistenciaController;
use App\Http\Controllers\AsistenteController;
use App\Http\Controllers\AutoservicioController;
use App\Http\Controllers\AvicolaController;
use App\Http\Controllers\AvisoCelularController;
use App\Http\Controllers\AvisosTelegramController;
use App\Http\Controllers\BancoController;
use App\Http\Controllers\BitacoraController;
use App\Http\Controllers\BuzonSunatController;
use App\Http\Controllers\CajaSinInternetController;
use App\Http\Controllers\CambioController;
use App\Http\Controllers\CampanaController;
use App\Http\Controllers\CartaController;
use App\Http\Controllers\CartaFotoController;
use App\Http\Controllers\CategoriaController;
use App\Http\Controllers\CentroCostoController;
use App\Http\Controllers\ClinicaArchivoController;
use App\Http\Controllers\ClinicaController;
use App\Http\Controllers\ClinicaFirmaController;
use App\Http\Controllers\ClinicaPresupuestoController;
use App\Http\Controllers\ClinicaRecordatorioController;
use App\Http\Controllers\ClinicaReporteController;
use App\Http\Controllers\CobroController;
use App\Http\Controllers\CocinaController;
use App\Http\Controllers\CocinaReporteController;
use App\Http\Controllers\ColegioConfigController;
use App\Http\Controllers\ColegioController;
use App\Http\Controllers\ColegioReporteController;
use App\Http\Controllers\ComandaCarritoController;
use App\Http\Controllers\ComandaMesaController;
use App\Http\Controllers\ComandasController;
use App\Http\Controllers\CompraController;
use App\Http\Controllers\ConcarController;
use App\Http\Controllers\ConsultaCpeController;
use App\Http\Controllers\ConsumoCajasController;
use App\Http\Controllers\ConsumoTrabajadorController;
use App\Http\Controllers\ContabilidadController;
use App\Http\Controllers\ContabilidadDbfController;
use App\Http\Controllers\ContabilidadRegistroController;
use App\Http\Controllers\ContactoController;
use App\Http\Controllers\ConteoCiegoController;
use App\Http\Controllers\ConteoFotoController;
use App\Http\Controllers\ContingenciaController;
use App\Http\Controllers\ContratoController;
use App\Http\Controllers\ControlInsumosController;
use App\Http\Controllers\CourierController;
use App\Http\Controllers\CourierCreditoController;
use App\Http\Controllers\CourierManifiestoController;
use App\Http\Controllers\CourierReclamoController;
use App\Http\Controllers\CourierRepartoController;
use App\Http\Controllers\CourierReporteController;
use App\Http\Controllers\CourierWebController;
use App\Http\Controllers\CuadernoController;
use App\Http\Controllers\CuentaController;
use App\Http\Controllers\CuponController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\DeliveryLiquidacionController;
use App\Http\Controllers\DescuentosCortesiasController;
use App\Http\Controllers\DiscotecaController;
use App\Http\Controllers\EmpresaController;
use App\Http\Controllers\EncuestaController;
use App\Http\Controllers\EntradaController;
use App\Http\Controllers\EntrenadorController;
use App\Http\Controllers\EstacionamientoController;
use App\Http\Controllers\EstudioController;
use App\Http\Controllers\FarmaciaController;
use App\Http\Controllers\FidelizacionController;
use App\Http\Controllers\FlujoCajaController;
use App\Http\Controllers\GastoController;
use App\Http\Controllers\GimnasioController;
use App\Http\Controllers\GimnasioReporteController;
use App\Http\Controllers\GuiaController;
use App\Http\Controllers\HotelController;
use App\Http\Controllers\ImportarAntiguoController;
use App\Http\Controllers\ImpresionController;
use App\Http\Controllers\InicioController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\KardexController;
use App\Http\Controllers\KardexSunatController;
use App\Http\Controllers\LineaTiempoController;
use App\Http\Controllers\LlamadorController;
use App\Http\Controllers\LoteController;
use App\Http\Controllers\MedioPagoController;
use App\Http\Controllers\MercaderiaParadaController;
use App\Http\Controllers\MermaController;
use App\Http\Controllers\MesaController;
use App\Http\Controllers\MetaMozoController;
use App\Http\Controllers\MiContratoController;
use App\Http\Controllers\MisComprobantesController;
use App\Http\Controllers\ModoSoporteController;
use App\Http\Controllers\MotorizadoController;
use App\Http\Controllers\NotaController;
use App\Http\Controllers\OrdenCompraController;
use App\Http\Controllers\PanaderiaController;
use App\Http\Controllers\PanaderiaEncargoController;
use App\Http\Controllers\PanaderiaRepartoController;
use App\Http\Controllers\PanaderoController;
use App\Http\Controllers\PanelDuenoController;
use App\Http\Controllers\PasajesWebController;
use App\Http\Controllers\PisoController;
use App\Http\Controllers\PlanillaController;
use App\Http\Controllers\PlanoMesasController;
use App\Http\Controllers\PosMovilController;
use App\Http\Controllers\PreciosCostoController;
use App\Http\Controllers\PreparadoController;
use App\Http\Controllers\PrestamoClienteController;
use App\Http\Controllers\PrestamoCobranzaController;
use App\Http\Controllers\PrestamoConfigController;
use App\Http\Controllers\PrestamoController;
use App\Http\Controllers\PrestamoReporteController;
use App\Http\Controllers\PrimerosPasosController;
use App\Http\Controllers\ProcesoController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\ProductoEtiquetaController;
use App\Http\Controllers\ProductoVozController;
use App\Http\Controllers\ProformaController;
use App\Http\Controllers\PromocionVentaController;
use App\Http\Controllers\PromotorController;
use App\Http\Controllers\PropinaController;
use App\Http\Controllers\PuntoVentaController;
use App\Http\Controllers\PuntoVentaIaController;
use App\Http\Controllers\PvGrifoController;
use App\Http\Controllers\PvTactilController;
use App\Http\Controllers\PwaController;
use App\Http\Controllers\RastreoController;
use App\Http\Controllers\RecetaController;
use App\Http\Controllers\RecetaExportarController;
use App\Http\Controllers\RentabilidadController;
use App\Http\Controllers\RepartidorController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\RequerimientoController;
use App\Http\Controllers\ReservaController;
use App\Http\Controllers\RespaldoEmpresaController;
use App\Http\Controllers\SedesController;
use App\Http\Controllers\SeguimientoController;
use App\Http\Controllers\SeguridadController;
use App\Http\Controllers\SeparadoController;
use App\Http\Controllers\SerieController;
use App\Http\Controllers\SireBandejaController;
use App\Http\Controllers\SireController;
use App\Http\Controllers\SireDbfController;
use App\Http\Controllers\SireDetalleController;
use App\Http\Controllers\SireVentasDetalleController;
use App\Http\Controllers\SocioController;
use App\Http\Controllers\SocioPortalController;
use App\Http\Controllers\SolicitudCartaController;
use App\Http\Controllers\SoporteController;
use App\Http\Controllers\SucursalController;
use App\Http\Controllers\SunatController;
use App\Http\Controllers\TiendaConfigController;
use App\Http\Controllers\TiendaController;
use App\Http\Controllers\TipoCambioController;
use App\Http\Controllers\TransferenciaController;
use App\Http\Controllers\TransporteController;
use App\Http\Controllers\TransporteGuiaController;
use App\Http\Controllers\TratamientoClinicoController;
use App\Http\Controllers\TributoController;
use App\Http\Controllers\TurnoController;
use App\Http\Controllers\TurnoExportarController;
use App\Http\Controllers\UsuarioController;
use App\Http\Controllers\VentaController;
use App\Http\Controllers\VentaMasivaController;
use App\Http\Middleware\ComandaDeLaPantalla;
use App\Http\Middleware\RegistrarVisita;
use App\Http\Middleware\SoloRaizDeMarca;
use App\Support\Sunat\Comunicados;

// Web pública del dominio principal (tushpa.app): va primero para que "/" de ese dominio sea la web y no el login
if ($dominioSitio = config('tenancy.dominio')) {
    Route::domain($dominioSitio)->name('sitio.')->middleware(RegistrarVisita::class)->group(base_path('routes/sitio.php'));
}
// El contrato de servicio de las empresas de una marca, en el dominio de la marca (wilcatsystems.pe/contrato/{enlace})
Route::middleware(SoloRaizDeMarca::class)->name('marca.')->group(function () {
    Route::get('/contrato/{token}', [ContratoController::class, 'pagina'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1,marca-contrato')->name('contrato');
    Route::get('/contrato/{token}/pdf', [ContratoController::class, 'pdf'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:20,1,marca-contrato-pdf')->name('contrato.pdf');
    Route::post('/contrato/{token}', [ContratoController::class, 'enviar'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,10,marca-contrato-enviar')->name('contrato.enviar');
});

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('home.usuario');
    }

    return redirect()->route('login');
});

Route::middleware('auth')->group(function () {
    Route::get('/comandas', [ComandasController::class, 'seleccionServicio'])->name('comandas.seleccion');
    Route::get('/comandas/mesas/{piso_id}', [ComandasController::class, 'getMesasPorPiso'])->name('comandas.mesas_por_piso');
    Route::post('/comandas/set-servicio', [ComandasController::class, 'setServiceData'])->name('comandas.set_servicio');
    Route::get('/comandas/menu', [ComandasController::class, 'menuPedido'])->middleware(ComandaDeLaPantalla::class)->name('comandas.menu');
    Route::get('/comandas/productos', [ComandasController::class, 'searchProducts'])->name('comandas.search_products');
    Route::post('/comandas/carrito/agregar', [ComandaCarritoController::class, 'addToCart'])->middleware(ComandaDeLaPantalla::class)->name('comandas.add_to_cart');
    Route::get('/comandas/opciones/{id}', [ComandaCarritoController::class, 'opcionesProducto'])->whereNumber('id')->name('comandas.opciones');
    Route::post('/comandas/carrito/actualizar', [ComandaCarritoController::class, 'updateCartItem'])->middleware(ComandaDeLaPantalla::class)->name('comandas.update_cart_item');
    Route::post('/comandas/carrito/quitar', [ComandaCarritoController::class, 'removeCartItem'])->middleware(ComandaDeLaPantalla::class)->name('comandas.remove_cart_item');
    Route::get('/comandas/carrito', [ComandaCarritoController::class, 'getCartDetails'])->middleware(ComandaDeLaPantalla::class)->name('comandas.get_cart_details');
    Route::post('/comandas/enviar', [ComandasController::class, 'enviarComanda'])->middleware(ComandaDeLaPantalla::class)->name('comandas.enviar');
    Route::post('/comandas/promotor', [ComandasController::class, 'asignarPromotor'])->middleware(ComandaDeLaPantalla::class)->name('comandas.promotor');
    Route::post('/comandas/mozo', [ComandasController::class, 'asignarMozo'])->middleware(ComandaDeLaPantalla::class)->name('comandas.mozo');
    Route::get('/promotores', [PromotorController::class, 'index'])->name('promotores.index');
    Route::post('/promotores/{usuario}/comision', [PromotorController::class, 'comision'])->whereNumber('usuario')->name('promotores.comision');
    // Modo discoteca: bolsa de tragos, pantalla de los televisores y vigilancia de la noche
    Route::controller(DiscotecaController::class)->prefix('discoteca')->name('discoteca.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/configuracion', 'guardar')->name('guardar');
        Route::post('/bolsa', 'trago')->name('trago');
        Route::post('/bolsa/{producto}/quitar', 'quitarTrago')->whereNumber('producto')->name('trago.quitar');
        Route::post('/pantalla/nuevo-enlace', 'nuevoEnlace')->name('nuevo_enlace');
        Route::post('/rey/{id}/telefono', 'telefonoRey')->whereNumber('id')->name('rey.telefono');
    });
    Route::get('/dedicatorias', [DiscotecaController::class, 'dedicatorias'])->name('dedicatorias.index');
    Route::post('/dedicatorias/{id}', [DiscotecaController::class, 'decidir'])->whereNumber('id')->name('dedicatorias.decidir');
    Route::get('/reportes/descuentos-cortesias', [DescuentosCortesiasController::class, 'index'])->name('descuentos.reporte');
    Route::get('/reportes/consumo-cajas', [ConsumoCajasController::class, 'index'])->name('consumo_cajas.index');
    Route::get('/reportes/propinas', [PropinaController::class, 'index'])->name('propinas.reporte');
    Route::get('/autoservicio', [AutoservicioController::class, 'index'])->name('autoservicio.index');
    Route::post('/autoservicio/pedido', [AutoservicioController::class, 'pedir'])->middleware('throttle:30,1')->name('autoservicio.pedir');
    Route::get('/encuestas', [EncuestaController::class, 'index'])->name('encuestas.index');
    Route::post('/encuestas/activar', [EncuestaController::class, 'activar'])->name('encuestas.activar');
    Route::post('/encuestas/qr-ticket', [EncuestaController::class, 'qrTicket'])->name('encuestas.qr_ticket');
    Route::get('/encuestas/mesa/{pedido}', [EncuestaController::class, 'qrPedido'])->whereNumber('pedido')->name('encuestas.qr_pedido');
    Route::post('/encuestas/telegram/{usuario}/recibir', [EncuestaController::class, 'telegramRecibir'])->whereNumber('usuario')->name('encuestas.telegram.recibir');
    Route::post('/encuestas/telegram/{usuario}/probar', [EncuestaController::class, 'telegramProbar'])->whereNumber('usuario')->middleware('throttle:10,1')->name('encuestas.telegram.probar');
    Route::get('/metas-mozos', [MetaMozoController::class, 'index'])->name('metas_mozo.index');
    Route::post('/metas-mozos', [MetaMozoController::class, 'guardar'])->name('metas_mozo.guardar');
    Route::get('/cupones', [CuponController::class, 'index'])->name('cupones.index');
    Route::post('/cupones/{id?}', [CuponController::class, 'guardar'])->whereNumber('id')->name('cupones.guardar');
    Route::post('/cupones/{id}/estado', [CuponController::class, 'estado'])->whereNumber('id')->name('cupones.estado');
    Route::get('/promociones', [PromocionVentaController::class, 'index'])->name('promociones.index');
    Route::post('/promociones/{id?}', [PromocionVentaController::class, 'guardar'])->whereNumber('id')->name('promociones.guardar');
    Route::post('/promociones/{id}/estado', [PromocionVentaController::class, 'estado'])->whereNumber('id')->name('promociones.estado');
    Route::post('/promociones/{id}/eliminar', [PromocionVentaController::class, 'eliminar'])->whereNumber('id')->name('promociones.eliminar');
    Route::get('/reportes/consumo-cajas/excel', [ConsumoCajasController::class, 'excel'])->name('consumo_cajas.excel');
    Route::get('/reportes/mercaderia-parada', [MercaderiaParadaController::class, 'index'])->name('mercaderia_parada.index');
    Route::get('/reportes/mercaderia-parada/excel', [MercaderiaParadaController::class, 'excel'])->name('mercaderia_parada.excel');
    Route::post('/comandas/carrito/vaciar', [ComandaCarritoController::class, 'clearCart'])->middleware(ComandaDeLaPantalla::class)->name('comandas.clear_cart');
    Route::get('/comandas/solicitudes', [SolicitudCartaController::class, 'index'])->name('comandas.solicitudes');
    Route::post('/avisos-celular', [AvisoCelularController::class, 'suscribir'])->name('avisos_celular.suscribir');
    Route::post('/avisos-celular/quitar', [AvisoCelularController::class, 'quitar'])->name('avisos_celular.quitar');
    Route::post('/comandas/solicitudes/{id}/aceptar', [SolicitudCartaController::class, 'aceptar'])->whereNumber('id')->name('comandas.solicitudes.aceptar');
    Route::post('/comandas/solicitudes/{id}/rechazar', [SolicitudCartaController::class, 'rechazar'])->whereNumber('id')->name('comandas.solicitudes.rechazar');
    Route::get('/comandas/pedido/{ped_id}', [ComandasController::class, 'getPedidoDetails'])->name('comandas.pedido_details');
    Route::get('/comandas/activos-llevar-delivery', [ComandasController::class, 'activosLlevarDelivery'])->name('comandas.activos_llevar_delivery');
    Route::post('/comandas/carrito/reducir-autorizado', [ComandaCarritoController::class, 'reducirItemAutorizado'])->middleware(ComandaDeLaPantalla::class)->name('comandas.reducir_autorizado');
    Route::post('/comandas/carrito/eliminar-autorizado', [ComandaCarritoController::class, 'eliminarItemAutorizado'])->middleware(ComandaDeLaPantalla::class)->name('comandas.eliminar_autorizado');
    Route::post('/comandas/carrito/eliminar-todo', [ComandaCarritoController::class, 'eliminarTodoAutorizado'])->middleware(ComandaDeLaPantalla::class)->name('comandas.eliminar_todo');
    Route::get('/comandas/precuenta/{ped_id}', [ComandasController::class, 'precuenta'])->whereNumber('ped_id')->name('comandas.precuenta');
    Route::get('/comandas/mesas-disponibles', [ComandaMesaController::class, 'mesasDisponibles'])->name('comandas.mesas_disponibles');
    Route::post('/comandas/cambiar-mesa', [ComandaMesaController::class, 'cambiarMesa'])->name('comandas.cambiar_mesa');
    Route::post('/comandas/unir-mesa', [ComandaMesaController::class, 'unirMesa'])->name('comandas.unir_mesa');
    Route::post('/comandas/juntar-libres', [ComandaMesaController::class, 'juntarLibres'])->name('comandas.juntar_libres');
    Route::post('/comandas/separar-mesa', [ComandaMesaController::class, 'separarMesa'])->name('comandas.separar_mesa');
});

Route::middleware('auth')->group(function () {
    // Turnos de caja
    Route::get('/turnos', [TurnoController::class, 'index'])->name('turnos.index');
    Route::post('/turnos/abrir', [TurnoController::class, 'abrir'])->name('turnos.abrir');
    Route::post('/turnos/cerrar', [TurnoController::class, 'cerrar'])->name('turnos.cerrar');
    Route::post('/turnos/movimiento', [TurnoController::class, 'movimiento'])->name('turnos.movimiento');
    Route::post('/turnos/movimiento/{id}/anular', [TurnoController::class, 'anularMovimiento'])->name('turnos.anular_movimiento');
    Route::get('/turnos/listado', [TurnoController::class, 'listado'])->name('turnos.listado');
    // Arqueo de caja: contar el efectivo de un turno abierto sin cerrarlo
    Route::get('/arqueos', [ArqueoCajaController::class, 'index'])->name('arqueos.index');
    // Comprobantes de contingencia (en papel) pasados al sistema
    Route::get('/contingencia', [ContingenciaController::class, 'index'])->name('contingencia.index');
    Route::get('/contingencia/excel', [ContingenciaController::class, 'excel'])->name('contingencia.excel');
    Route::post('/contingencia/enviar', [ContingenciaController::class, 'enviar'])->middleware('throttle:10,1')->name('contingencia.enviar');
    Route::get('/arqueos/turno/{turno}', [ArqueoCajaController::class, 'create'])->whereNumber('turno')->name('arqueos.create');
    Route::post('/arqueos/turno/{turno}', [ArqueoCajaController::class, 'store'])->whereNumber('turno')->name('arqueos.store');
    Route::get('/arqueos/diario', [ArqueoCajaController::class, 'diario'])->name('arqueos.diario');
    Route::get('/arqueos/{id}', [ArqueoCajaController::class, 'show'])->whereNumber('id')->name('arqueos.show');
    Route::get('/turnos/listado/excel', [TurnoExportarController::class, 'listadoExcel'])->name('turnos.listado.excel');
    Route::get('/turnos/listado/pdf', [TurnoExportarController::class, 'listadoPdf'])->name('turnos.listado.pdf');
    Route::get('/turnos/{id}/excel', [TurnoExportarController::class, 'turnoExcel'])->whereNumber('id')->name('turnos.excel');
    Route::get('/turnos/{id}/pdf', [TurnoExportarController::class, 'turnoPdf'])->whereNumber('id')->name('turnos.pdf');
    Route::get('/turnos/{id}', [TurnoController::class, 'show'])->whereNumber('id')->name('turnos.show');
    Route::post('/turnos/{id}/imprimir', [TurnoController::class, 'imprimir'])->whereNumber('id')->name('turnos.imprimir');
    Route::get('/turnos/{id}/productos', [TurnoController::class, 'productos'])->whereNumber('id')->name('turnos.productos');
    Route::get('/turnos/{id}/categorias', [TurnoController::class, 'categorias'])->whereNumber('id')->name('turnos.categorias');

    // Pantalla de cocina (KDS)
    Route::get('/cocina', [CocinaController::class, 'index'])->name('cocina.index');
    Route::get('/cocina/datos', [CocinaController::class, 'datos'])->name('cocina.datos');
    Route::post('/cocina/item/{id}/alternar', [CocinaController::class, 'alternarItem'])->whereNumber('id');
    Route::post('/cocina/ticket/{id}/listo', [CocinaController::class, 'listo'])->whereNumber('id');
    Route::post('/cocina/ticket/{id}/recuperar', [CocinaController::class, 'recuperar'])->whereNumber('id');
    Route::post('/cocina/configuracion', [CocinaController::class, 'configuracion'])->name('cocina.config');
    Route::post('/cocina/entregado/{ped_id}', [CocinaController::class, 'entregado'])->whereNumber('ped_id');
    Route::get('/reportes/tiempos-cocina', [CocinaReporteController::class, 'tiempos'])->name('cocina.tiempos');
    // Mis sedes: torre de control, liga, catálogo central, reparto de mercadería y cliente único (empresas con varias sucursales)
    Route::controller(SedesController::class)->prefix('sedes')->name('sedes.')->group(function () {
        Route::get('/', 'torre')->name('torre');
        Route::get('/torre/datos', 'torreDatos')->name('torre.datos');
        Route::get('/liga', 'liga')->name('liga');
        Route::get('/catalogo', 'catalogo')->name('catalogo');
        Route::post('/catalogo/copiar', 'copiar')->name('catalogo.copiar');
        Route::post('/catalogo/precios', 'precios')->name('catalogo.precios');
        Route::post('/catalogo/programar', 'programar')->name('catalogo.programar');
        Route::post('/catalogo/programar/{id}/anular', 'anularProgramado')->whereNumber('id')->name('catalogo.anular');
        Route::get('/reparto', 'reparto')->name('reparto');
        Route::post('/reparto', 'enviar')->middleware('throttle:20,1')->name('reparto.enviar');
        Route::get('/clientes', 'clientes')->name('clientes');
    });
    Route::get('/cocina/que-preparar', [CocinaReporteController::class, 'prevision'])->name('cocina.prevision');
    // Llamador: televisor para los clientes con los pedidos para llevar "Preparando" y "¡Listo!"
    Route::get('/llamador', [LlamadorController::class, 'index'])->name('llamador.index');
    Route::get('/llamador/datos', [LlamadorController::class, 'datos'])->name('llamador.datos');

    // Reservas
    // Clínica: historias clínicas y agenda de citas
    Route::controller(ClinicaController::class)->prefix('clinica')->name('clinica.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/pacientes', 'guardarPaciente')->name('paciente');
        Route::get('/pacientes/buscar', 'buscar')->name('buscar');
        Route::get('/historia/{id}', 'ver')->whereNumber('id')->name('historia');
        Route::post('/historia/{id}/ficha', 'guardarFicha')->whereNumber('id')->name('ficha');
        Route::post('/historia/{id}/atencion', 'nuevaAtencion')->whereNumber('id')->name('nueva_atencion');
        Route::get('/historia/{id}/imprimir', 'imprimirHistoria')->whereNumber('id')->name('imprimir');
        Route::get('/historia/{id}/consentimiento', 'consentimiento')->whereNumber('id')->name('consentimiento');
        Route::delete('/historia/{id}', 'eliminarHistoria')->whereNumber('id')->name('historia.eliminar');
        Route::get('/atencion/{id}', 'verAtencion')->whereNumber('id')->name('atencion');
        Route::post('/atencion/{id}', 'guardarAtencion')->whereNumber('id')->name('atencion.guardar');
        Route::post('/atencion/{id}/servicio', 'agregarServicio')->whereNumber('id')->name('atencion.servicio');
        Route::post('/atencion/{id}/cobro', 'resumenCobro')->whereNumber('id')->name('atencion.cobro');
        Route::delete('/atencion/{id}/servicio/{det}', 'quitarServicio')->whereNumber('id')->whereNumber('det');
        Route::get('/atencion/{id}/receta', 'receta')->whereNumber('id')->name('receta');
        Route::get('/especialidades', 'especialidades')->name('especialidades');
        Route::post('/especialidades', 'guardarEspecialidades')->name('especialidad');
    });
    // Registro de tratamientos: costo, sesiones con adelanto y saldo, y la firma del paciente en la tablet
    Route::controller(TratamientoClinicoController::class)->prefix('clinica')->name('clinica.tratamientos.')->group(function () {
        Route::get('/tratamientos', 'index')->name('index');
        Route::get('/historia/{id}/tratamientos', 'delPaciente')->whereNumber('id')->name('paciente');
        Route::post('/historia/{id}/tratamientos', 'guardar')->whereNumber('id')->name('guardar');
        Route::get('/historia/{id}/tratamientos/imprimir', 'imprimir')->whereNumber('id')->name('imprimir');
        Route::post('/tratamientos/{id}', 'editar')->whereNumber('id')->name('editar');
        Route::post('/tratamientos/{id}/sesion', 'sesion')->whereNumber('id')->name('sesion');
        // El administrador corrige o elimina lo registrado por error
        Route::delete('/tratamientos/{id}', 'eliminar')->whereNumber('id')->name('eliminar');
        Route::post('/tratamientos/sesion/{reg}', 'editarSesion')->whereNumber('reg')->name('sesion.editar');
        Route::delete('/tratamientos/sesion/{reg}', 'eliminarSesion')->whereNumber('reg')->name('sesion.eliminar');
        Route::post('/tratamientos/sesion/{reg}/firma', 'firmar')->whereNumber('reg')->name('firmar');
        Route::get('/tratamientos/sesion/{reg}/firma', 'firma')->whereNumber('reg')->name('firma');
    });
    Route::get('/clinica/reportes', [ClinicaReporteController::class, 'index'])->name('clinica.reportes');
    // Odontología: presupuestos firmados, radiografías y fotos, consentimientos, periodontograma, firmas y recordatorios
    Route::controller(ClinicaPresupuestoController::class)->prefix('clinica')->name('clinica.presupuestos.')->group(function () {
        Route::get('/historia/{id}/presupuestos', 'lista')->whereNumber('id')->name('lista');
        Route::post('/historia/{id}/presupuestos', 'guardar')->whereNumber('id')->name('guardar');
        Route::post('/presupuestos/{id}', 'actualizar')->whereNumber('id')->name('actualizar');
        Route::post('/presupuestos/{id}/estado', 'estado')->whereNumber('id')->name('estado');
        Route::get('/presupuestos/{id}/imprimir', 'imprimir')->whereNumber('id')->name('imprimir');
    });
    Route::controller(ClinicaArchivoController::class)->prefix('clinica')->name('clinica.archivos.')->group(function () {
        Route::get('/historia/{id}/archivos', 'lista')->whereNumber('id')->name('lista');
        Route::post('/historia/{id}/archivos', 'subir')->whereNumber('id')->name('subir');
        Route::get('/archivos/{id}', 'ver')->whereNumber('id')->name('ver');
        Route::post('/archivos/{id}', 'editar')->whereNumber('id')->name('editar');
        Route::delete('/archivos/{id}', 'eliminar')->whereNumber('id')->name('eliminar');
    });
    Route::controller(ClinicaFirmaController::class)->prefix('clinica/firma/{tipo}/{id}')->whereIn('tipo', ['sesion', 'presupuesto', 'consentimiento'])
        ->whereNumber('id')->name('clinica.firma.')->group(function () {
            Route::post('/', 'guardar')->name('guardar');
            Route::get('/enlace', 'enlace')->name('enlace');
            Route::get('/estado', 'estado')->name('estado');
            Route::get('/imagen', 'imagen')->name('imagen');
        });
    Route::post('/clinica/historia/{id}/consentimiento', [ClinicaController::class, 'crearConsentimiento'])->whereNumber('id')->name('clinica.consentimiento.crear');
    Route::get('/clinica/consentimiento/{con}', [ClinicaController::class, 'verConsentimiento'])->whereNumber('con')->name('clinica.consentimiento.ver');
    Route::get('/clinica/atencion/{id}/periodontograma', [ClinicaController::class, 'periodontograma'])->whereNumber('id')->name('clinica.periodontograma');
    Route::controller(ClinicaRecordatorioController::class)->prefix('clinica/recordatorios')->name('clinica.recordatorios')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'guardar')->name('.guardar');
        Route::post('/probar', 'probar')->middleware('throttle:10,10')->name('.probar');
        Route::post('/manual', 'manual')->name('.manual');
        Route::post('/telegram/verificar', 'telegramVerificar')->middleware('throttle:60,1')->name('.telegram.verificar');
        Route::post('/telegram/{usuario}/enlace', 'telegramEnlace')->whereNumber('usuario')->name('.telegram.enlace');
        Route::post('/telegram/{usuario}/quitar', 'telegramQuitar')->whereNumber('usuario')->name('.telegram.quitar');
        Route::post('/telegram/{usuario}/probar', 'telegramProbar')->whereNumber('usuario')->middleware('throttle:10,1')->name('.telegram.probar');
    });
    Route::controller(AgendaController::class)->prefix('clinica')->name('clinica.')->group(function () {
        Route::get('/agenda', 'index')->name('agenda');
        Route::get('/agenda/datos', 'datos')->name('agenda.datos');
        Route::post('/por-cobrar/{pedId}/quitar', 'quitarPorCobrar')->whereNumber('pedId')->name('porcobrar.quitar');
        Route::post('/citas', 'guardar')->name('cita');
        Route::post('/citas/{id}/estado', 'estado')->whereNumber('id')->name('cita.estado');
        Route::get('/citas/{id}/atender', 'atender')->whereNumber('id')->name('cita.atender');
    });

    // Socios (clubes y asociaciones)
    Route::controller(SocioController::class)->prefix('socios')->name('socios.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'guardar')->name('guardar');
        Route::get('/generar/previa', 'previa')->name('previa');
        Route::post('/generar', 'generar')->name('generar');
        Route::post('/cargos', 'cargar')->name('cargar');
        Route::post('/cargos/{id}/anular', 'anularCargo')->whereNumber('id')->name('anular_cargo');
        Route::post('/config', 'guardarConfig')->name('config');
        Route::post('/categorias', 'guardarCategoria')->name('categoria');
        Route::post('/desde-clientes', 'desdeClientes')->name('desde_clientes');
        Route::post('/eliminar', 'eliminar')->name('eliminar');
        Route::post('/poner-categoria', 'ponerCategoria')->name('poner_categoria');
        Route::get('/{id}', 'ver')->whereNumber('id')->name('ver');
        Route::post('/{id}/estado', 'estado')->whereNumber('id')->name('estado');
        Route::post('/{id}/clave', 'restablecerClave')->whereNumber('id')->name('clave');
        Route::post('/{id}/cobrar', 'cobrar')->whereNumber('id')->name('cobrar');
        Route::get('/{id}/carnet', 'carnet')->whereNumber('id')->name('carnet');
    });

    // Motorizados del delivery
    Route::get('/motorizados', [MotorizadoController::class, 'index'])->name('motorizados.index');
    Route::post('/motorizados', [MotorizadoController::class, 'guardar'])->name('motorizados.guardar');
    Route::post('/motorizados/asignar', [MotorizadoController::class, 'asignar'])->middleware(ComandaDeLaPantalla::class)->name('motorizados.asignar');
    Route::post('/motorizados/{id}/eliminar', [MotorizadoController::class, 'eliminar'])->whereNumber('id')->name('motorizados.eliminar');
    Route::post('/motorizados/{id}/enlace', [DeliveryController::class, 'enlaceMotorizado'])->whereNumber('id')->name('motorizados.enlace');

    // Delivery en vivo: mapa con los motorizados, estado y tiempos de cada pedido, enlace de seguimiento del cliente
    Route::controller(DeliveryController::class)->prefix('delivery')->name('delivery.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/estado', 'estado')->name('estado');
        Route::post('/local', 'local')->name('local');
        Route::post('/ubicacion', 'ubicacion')->middleware('throttle:30,1,delivery-ubicacion')->name('ubicacion');
        Route::get('/direccion', 'direccion')->middleware('throttle:30,1,delivery-direccion')->name('direccion');
        Route::post('/{id}/datos', 'datos')->whereNumber('id')->name('datos');
        Route::post('/{id}/estado', 'cambiarEstado')->whereNumber('id')->name('cambiar_estado');
        Route::get('/{id}/recorrido', 'recorrido')->whereNumber('id')->name('recorrido');
        Route::get('/{id}/sugerir', 'sugerir')->whereNumber('id')->name('sugerir');
        Route::post('/{id}/asignar', 'asignar')->whereNumber('id')->name('asignar');
        Route::post('/envio', 'envio')->name('envio');
        Route::post('/tarifas', 'tarifas')->name('tarifas');
        Route::get('/reporte', 'reporte')->name('reporte');
    });
    Route::get('/mis-repartos', [RepartidorController::class, 'mio'])->name('repartidor.mio');
    Route::get('/delivery/liquidacion', [DeliveryLiquidacionController::class, 'index'])->name('delivery.liquidacion');
    Route::post('/delivery/liquidacion', [DeliveryLiquidacionController::class, 'liquidar'])->name('delivery.liquidar');

    // Fidelización: puntos y premios
    Route::controller(FidelizacionController::class)->prefix('fidelizacion')->name('fidelizacion.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/config', 'guardarConfig')->name('config');
        Route::post('/reglas', 'guardarRegla')->name('regla');
        Route::post('/reglas/{id}/eliminar', 'eliminarRegla')->whereNumber('id')->name('regla.eliminar');
        Route::get('/previa', 'previa')->name('previa');
        Route::post('/reservar', 'reservar')->name('reservar');
        Route::post('/premios', 'guardarPremio')->name('premio');
        Route::get('/productos', 'productos')->name('productos');
        Route::get('/clientes', 'buscar')->name('buscar');
        Route::get('/clientes/{clicod}', 'cliente')->whereNumber('clicod')->name('cliente');
        Route::post('/clientes/{clicod}/canjear', 'canjear')->whereNumber('clicod')->name('canjear');
        Route::post('/clientes/{clicod}/ajustar', 'ajustar')->whereNumber('clicod')->name('ajustar');
    });

    // Ubigeos (INEI): buscar distrito por nombre
    Route::get('/ubigeos', [GuiaController::class, 'ubigeos'])->name('ubigeos');

    // Guías de remisión electrónicas
    // Conductores y vehículos de las guías (y su consulta por DNI y por placa en json.pe)
    Route::controller(TransporteGuiaController::class)->prefix('guias')->name('guias.')->group(function () {
        Route::get('/transporte', 'index')->name('transporte');
        Route::post('/transporte/conductor', 'guardarConductor')->name('transporte.conductor');
        Route::post('/transporte/vehiculo', 'guardarVehiculo')->name('transporte.vehiculo');
        Route::post('/transporte/{tipo}/{id}/eliminar', 'eliminar')->whereIn('tipo', ['conductor', 'vehiculo'])->whereNumber('id')->name('transporte.eliminar');
        Route::get('/conductor/{dni}', 'conductor')->where('dni', '[0-9A-Za-z]{6,15}')->middleware('throttle:30,1')->name('conductor');
        Route::get('/placa/{placa}', 'placa')->where('placa', '[0-9A-Za-z -]{4,10}')->middleware('throttle:30,1')->name('placa');
    });
    Route::controller(GuiaController::class)->prefix('guias')->name('guias.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/crear', 'crear')->name('crear');
        Route::post('/', 'guardar')->name('guardar');
        Route::get('/productos', 'productos')->name('productos');
        Route::get('/documento/{doc}', 'documento')->where('doc', '[0-9]{8,11}')->name('documento');
        Route::post('/{id}/enviar', 'enviar')->whereNumber('id')->name('enviar');
        Route::post('/{id}/consultar', 'consultar')->whereNumber('id')->name('consultar');
        Route::post('/{id}/eliminar', 'eliminar')->whereNumber('id')->name('eliminar');
        Route::get('/{id}/imprimir', 'imprimir')->whereNumber('id')->name('imprimir');
        Route::get('/{id}/pdf', 'pdf')->whereNumber('id')->name('pdf');
        Route::get('/{id}/{tipo}', 'archivo')->whereNumber('id')->whereIn('tipo', ['xml', 'cdr'])->name('archivo');
    });

    // Gimnasio: recepción, control de ingreso y panel del entrenador
    Route::controller(GimnasioController::class)->prefix('gimnasio')->name('gimnasio.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/clientes', 'lista')->name('lista');
        Route::post('/clientes', 'guardar')->name('guardar');
        Route::get('/clientes/{id}', 'ficha')->whereNumber('id')->name('ficha');
        Route::post('/clientes/{id}/estado', 'estado')->whereNumber('id')->name('estado');
        Route::post('/clientes/{id}/clave', 'restablecerClave')->whereNumber('id')->name('clave');
        Route::post('/clientes/{id}/vender', 'vender')->whereNumber('id')->name('vender');
        Route::post('/clientes/{id}/abonar', 'abonar')->whereNumber('id')->name('abonar');
        Route::get('/por-vencer', 'porVencer')->name('por_vencer');
        Route::post('/por-vencer/{memId}/avisado', 'avisado')->whereNumber('memId')->name('avisado');
        Route::post('/clientes/{id}/congelar', 'congelar')->whereNumber('id')->name('congelar');
        Route::post('/congelamientos/{id}', 'editarCongelamiento')->whereNumber('id')->name('congelamiento');
        Route::post('/congelamientos/{id}/anular', 'anularCongelamiento')->whereNumber('id')->name('congelamiento.anular');
        Route::post('/congelamientos/{id}/levantar', 'levantarCongelamiento')->whereNumber('id')->name('congelamiento.levantar');
        Route::post('/planes', 'guardarPlan')->name('plan');
        Route::get('/importar', 'importar')->name('importar');
        Route::post('/importar', 'importarSubir')->name('importar.subir');
        Route::post('/importar/confirmar', 'importarConfirmar')->name('importar.confirmar');
        Route::post('/importar/cancelar', 'importarCancelar')->name('importar.cancelar');
        Route::get('/acceso', 'acceso')->name('acceso');
        Route::get('/acceso/hoy', 'ingresosHoy')->name('acceso.hoy');
        Route::get('/asistencia', 'asistencia')->name('asistencia');
        Route::get('/asistencia/excel', 'asistenciaExcel')->name('asistencia.excel');
        Route::post('/acceso/marcar', 'marcar')->middleware('throttle:120,1')->name('acceso.marcar');
        Route::post('/acceso/aprobar', 'aprobar')->middleware('throttle:30,1')->name('acceso.aprobar');
    });
    Route::get('/gimnasio/reporte', [GimnasioReporteController::class, 'index'])->name('gimnasio.reporte');
    Route::controller(EntrenadorController::class)->prefix('gimnasio/entrenador')->name('entrenador.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/clientes/{id}', 'cliente')->whereNumber('id')->name('cliente');
        Route::post('/clientes/{id}/asignar', 'asignar')->whereNumber('id')->name('asignar');
        Route::post('/clientes/{id}/nutricion', 'guardarNutricion')->whereNumber('id')->name('nutricion');
        Route::post('/nutricion/{id}/quitar', 'quitarNutricion')->whereNumber('id')->name('nutricion.quitar');
        Route::post('/clientes/{id}/ficha', 'guardarFicha')->whereNumber('id')->name('ficha');
        Route::post('/clientes/{id}/medidas', 'guardarMedida')->whereNumber('id')->name('medidas');
        Route::post('/medidas/{id}/quitar', 'quitarMedida')->whereNumber('id')->name('medidas.quitar');
        Route::post('/clientes/{id}/rutina', 'guardarRutina')->whereNumber('id')->name('rutina');
        Route::post('/rutinas/{id}/quitar', 'quitarRutina')->whereNumber('id')->name('rutina.quitar');
        Route::get('/clientes/{id}/hoja', 'hoja')->whereNumber('id')->name('hoja');
    });

    // Préstamos (cobro diario "gota a gota", semanal o mensual)
    Route::controller(PrestamoController::class)->prefix('prestamos')->name('prestamos.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/nuevo', 'nuevo')->name('nuevo');
        Route::post('/', 'guardar')->name('guardar');
        Route::get('/{id}', 'ver')->whereNumber('id')->name('ver');
        Route::post('/{id}', 'editar')->whereNumber('id')->name('editar');
        Route::post('/{id}/pagar', 'pagar')->whereNumber('id')->middleware('throttle:60,1')->name('pagar');
        Route::post('/{id}/gestion', 'gestion')->whereNumber('id')->name('gestion');
        Route::post('/{id}/anular', 'anular')->whereNumber('id')->name('anular');
        Route::get('/{id}/tarjeta', 'tarjeta')->whereNumber('id')->name('tarjeta');
        Route::post('/pagos/{pag}/anular', 'anularPago')->whereNumber('pag')->name('pago.anular');
        Route::get('/pagos/{pag}/recibo', 'recibo')->whereNumber('pag')->name('recibo');
    });
    Route::controller(PrestamoClienteController::class)->prefix('prestamos/clientes')->name('prestamos.clientes')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'guardar')->name('.guardar');
        Route::get('/buscar', 'buscar')->name('.buscar');
        Route::get('/{id}', 'ficha')->whereNumber('id')->name('.ficha');
    });
    Route::get('/prestamos/cobranza', [PrestamoCobranzaController::class, 'index'])->name('prestamos.cobranza');
    Route::get('/prestamos/cobranza/datos', [PrestamoCobranzaController::class, 'datos'])->name('prestamos.cobranza.datos');
    Route::get('/prestamos/reportes', [PrestamoReporteController::class, 'index'])->name('prestamos.reportes');
    Route::get('/prestamos/configuracion', [PrestamoConfigController::class, 'index'])->name('prestamos.configuracion');

    // Avícola: venta por peso, precio del día, clientes (cuenta corriente y jabas), ingreso de pollo, beneficio, granja, mermas y reportes
    Route::controller(AvicolaController::class)->prefix('avicola')->name('avicola.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/vender', 'vender')->middleware('throttle:60,1')->name('vender');
        Route::post('/proforma', 'proforma')->middleware('throttle:60,1')->name('proforma');
        Route::post('/precios', 'precios')->name('precios');
        Route::get('/clientes', 'clientes')->name('clientes');
        Route::get('/clientes/{clicod}', 'cliente')->whereNumber('clicod')->name('cliente');
        Route::post('/clientes/{clicod}/abonar', 'abonar')->whereNumber('clicod')->name('abonar');
        Route::post('/clientes/{clicod}/jabas', 'jabas')->whereNumber('clicod')->name('jabas');
        Route::get('/ingresos', 'ingresos')->name('ingresos');
        Route::post('/ingresos', 'ingresar')->name('ingresar');
        Route::get('/beneficio', 'beneficio')->name('beneficio');
        Route::post('/beneficio', 'beneficiar')->name('beneficiar');
        Route::get('/granja', 'granja')->name('granja');
        Route::post('/granja', 'crearLote')->name('granja.crear');
        Route::get('/granja/{id}', 'lote')->whereNumber('id')->name('lote');
        Route::post('/granja/{id}/registro', 'registrarLote')->whereNumber('id')->name('lote.registro');
        Route::post('/granja/{id}/cerrar', 'cerrarLote')->whereNumber('id')->name('lote.cerrar');
        Route::get('/mermas', 'mermas')->name('mermas');
        Route::post('/mermas', 'registrarMerma')->name('mermas.guardar');
        Route::post('/mermas/{id}/anular', 'anularMerma')->whereNumber('id')->name('mermas.anular');
        Route::get('/reportes', 'reportes')->name('reportes');
        Route::get('/reportes/excel', 'excel')->name('reportes.excel');
        Route::get('/configuracion', 'configuracion')->name('configuracion');
        Route::post('/configuracion', 'guardarConfiguracion')->name('configuracion.guardar');
        Route::post('/configuracion/productos', 'crearTipicos')->name('configuracion.productos');
    });

    // Colegio: alumnos, pensiones, sorteo, reportes y configuración
    Route::controller(ColegioController::class)->prefix('colegio')->name('colegio.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/alumnos/buscar', 'buscar')->name('buscar');
        Route::post('/alumnos', 'guardar')->name('guardar');
        Route::get('/alumnos/{id}', 'ver')->whereNumber('id')->name('ver');
        Route::post('/alumnos/{id}/cobrar', 'cobrar')->whereNumber('id')->name('cobrar');
        Route::post('/alumnos/{id}/cargo', 'agregarCargo')->whereNumber('id')->name('cargo');
        Route::post('/alumnos/{id}/matricular', 'matricular')->whereNumber('id')->name('matricular');
        Route::post('/alumnos/{id}/retirar', 'retirar')->whereNumber('id')->name('retirar');
        Route::post('/cargos/{car}/becar', 'becar')->whereNumber('car')->name('becar');
        Route::post('/cargos/{car}/anular', 'anularCargo')->whereNumber('car')->name('anular');
        Route::post('/matriculas/{mat}/descuento', 'descuento')->whereNumber('mat')->name('descuento');
        Route::get('/sorteo', 'sorteo')->name('sorteo');
        Route::post('/sorteo', 'sortear')->name('sortear');
    });
    Route::get('/colegio/reportes', [ColegioReporteController::class, 'index'])->name('colegio.reportes');
    Route::get('/colegio/configuracion', [ColegioConfigController::class, 'index'])->name('colegio.configuracion');
    Route::post('/colegio/configuracion', [ColegioConfigController::class, 'guardar'])->name('colegio.configuracion.guardar');
    Route::post('/colegio/configuracion/grados', [ColegioConfigController::class, 'grados'])->name('colegio.configuracion.grados');
    Route::post('/prestamos/configuracion', [PrestamoConfigController::class, 'guardar'])->name('prestamos.configuracion.guardar');
    Route::post('/prestamos/configuracion/plan', [PrestamoConfigController::class, 'plan'])->name('prestamos.configuracion.plan');

    // Hotel / hospedaje
    Route::get('/hotel', [HotelController::class, 'index'])->name('hotel.index');
    Route::get('/hotel/estado', [HotelController::class, 'estado'])->name('hotel.estado');
    Route::get('/hotel/estadia/{id}', [HotelController::class, 'detalle'])->whereNumber('id')->name('hotel.detalle');
    Route::post('/hotel/ingresar', [HotelController::class, 'ingresar'])->name('hotel.ingresar');
    Route::post('/hotel/extender', [HotelController::class, 'extender'])->name('hotel.extender');
    Route::post('/hotel/consumo', [HotelController::class, 'consumo'])->name('hotel.consumo');
    Route::post('/hotel/salida', [HotelController::class, 'salida'])->name('hotel.salida');
    Route::post('/hotel/anular', [HotelController::class, 'anular'])->name('hotel.anular');
    Route::post('/hotel/exceso', [HotelController::class, 'cobrarExceso'])->name('hotel.exceso');
    Route::post('/hotel/quitar', [HotelController::class, 'quitarItem'])->name('hotel.quitar');
    Route::post('/hotel/cambiar', [HotelController::class, 'cambiarHabitacion'])->name('hotel.cambiar');
    Route::get('/hotel/reservas', [HotelController::class, 'reservas'])->name('hotel.reservas');
    Route::post('/hotel/reservas', [HotelController::class, 'guardarReserva'])->name('hotel.reserva');
    Route::post('/hotel/reservas/cancelar', [HotelController::class, 'cancelarReserva'])->name('hotel.reserva.cancelar');
    Route::post('/hotel/configurar', [HotelController::class, 'configurar'])->name('hotel.configurar');
    Route::get('/hotel/reporte', [HotelController::class, 'reporte'])->name('hotel.reporte');
    Route::post('/hotel/estado-habitacion', [HotelController::class, 'cambiarEstado'])->name('hotel.cambiar_estado');
    Route::post('/hotel/habitaciones', [HotelController::class, 'guardarHabitacion'])->name('hotel.habitacion');
    Route::delete('/hotel/habitaciones/{id}', [HotelController::class, 'eliminarHabitacion'])->whereNumber('id');
    Route::post('/hotel/servicios', [HotelController::class, 'guardarServicio'])->name('hotel.servicio');
    Route::delete('/hotel/servicios/{id}', [HotelController::class, 'quitarServicio'])->whereNumber('id');

    Route::get('/reservas', [ReservaController::class, 'index'])->name('reservas.index');
    Route::get('/reservas/hoy', [ReservaController::class, 'delDia'])->name('reservas.dia');
    Route::post('/reservas', [ReservaController::class, 'guardar'])->name('reservas.guardar');
    Route::post('/reservas/{id}', [ReservaController::class, 'guardar'])->whereNumber('id');
    Route::post('/reservas/{id}/estado', [ReservaController::class, 'estado'])->whereNumber('id');
    Route::post('/reservas/{id}/atender', [ReservaController::class, 'atender'])->whereNumber('id');

    // Impresión directa (sin vista previa) y configuración de impresoras
    Route::post('/impresion/comprobante/{id}', [ImpresionController::class, 'comprobante'])->whereNumber('id')->name('impresion.comprobante');
    Route::post('/impresion/precuenta/{ped_id}', [ImpresionController::class, 'precuenta'])->whereNumber('ped_id')->name('impresion.precuenta');
    Route::get('/impresoras', [ImpresionController::class, 'index'])->name('impresion.index');
    Route::post('/impresoras', [ImpresionController::class, 'guardarImpresora'])->name('impresion.guardar');
    Route::post('/impresoras/asignaciones', [ImpresionController::class, 'asignaciones'])->name('impresion.asignaciones');
    Route::post('/impresoras/equipo', [ImpresionController::class, 'equipo'])->name('impresion.equipo');
    Route::post('/impresoras/copias', [ImpresionController::class, 'copias'])->name('impresion.copias');
    Route::post('/impresoras/agente', [ImpresionController::class, 'descargarAgente'])->name('impresion.agente');
    Route::post('/impresoras/agente/codigo', [ImpresionController::class, 'codigoAgente'])->name('impresion.agente.codigo');
    Route::post('/impresoras/agente/comando', [ImpresionController::class, 'comandoAgente'])->name('impresion.agente.comando');
    Route::post('/impresoras/cola/{id}/reintentar', [ImpresionController::class, 'reintentar'])->whereNumber('id')->name('impresion.reintentar');
    Route::post('/impresoras/{id}', [ImpresionController::class, 'guardarImpresora'])->whereNumber('id')->name('impresion.actualizar');
    Route::post('/impresoras/{id}/prueba', [ImpresionController::class, 'prueba'])->whereNumber('id')->name('impresion.prueba');
    Route::post('/impresoras/{id}/sonido', [ImpresionController::class, 'pruebaSonido'])->whereNumber('id')->name('impresion.sonido');
    Route::get('/impresoras/{id}/diseno', [ImpresionController::class, 'diseno'])->whereNumber('id')->name('impresion.diseno');
    Route::post('/impresoras/{id}/diseno', [ImpresionController::class, 'guardarDiseno'])->whereNumber('id')->name('impresion.diseno.guardar');
    Route::post('/impresoras/{id}/diseno-a4', [ImpresionController::class, 'guardarDisenoA4'])->whereNumber('id')->name('impresion.diseno_a4.guardar');
    Route::post('/impresoras/{id}/vista', [ImpresionController::class, 'vista'])->whereNumber('id')->middleware('throttle:120,1')->name('impresion.vista');
    Route::delete('/impresoras/{id}', [ImpresionController::class, 'eliminarImpresora'])->whereNumber('id')->name('impresion.eliminar');

    // Panel de ventas
    Route::get('/ventas', [VentaController::class, 'index'])->name('ventas.index');
    Route::get('/ventas/exportar', [VentaController::class, 'exportar'])->name('ventas.exportar');

    // Venta masiva: comprobantes mensuales de los clientes con facturación mensual
    Route::get('/ventas/masiva', [VentaMasivaController::class, 'index'])->name('ventas.masiva');
    Route::post('/ventas/masiva/emitir', [VentaMasivaController::class, 'emitir'])->name('ventas.masiva.emitir');
    Route::post('/ventas/masiva/extra', [VentaMasivaController::class, 'extraAgregar'])->name('ventas.masiva.extra');
    Route::post('/ventas/masiva/extra/{id}/quitar', [VentaMasivaController::class, 'extraQuitar'])->whereNumber('id')->name('ventas.masiva.extra.quitar');
    Route::get('/ventas/masiva/zip', [VentaMasivaController::class, 'zip'])->name('ventas.masiva.zip');
    Route::get('/ventas/masiva/pdf/{id}', [VentaMasivaController::class, 'pdf'])->whereNumber('id')->name('ventas.masiva.pdf');
    Route::get('/ventas/{id}/detalle', [VentaController::class, 'detalle'])->whereNumber('id')->name('ventas.detalle');
    Route::post('/ventas/{id}/medios', [VentaController::class, 'actualizarMedios'])->whereNumber('id')->name('ventas.medios');
    Route::post('/ventas/{id}/anular', [VentaController::class, 'anular'])->whereNumber('id')->name('ventas.anular');
    Route::post('/ventas/{id}/consultar-sunat', [VentaController::class, 'consultarSunat'])->whereNumber('id')->middleware('throttle:30,1')->name('ventas.consultar_sunat');
    Route::post('/ventas/{id}/descartar', [VentaController::class, 'descartar'])->whereNumber('id')->name('ventas.descartar');
    // Corregir una venta aún no enviada a SUNAT (productos, cliente, pago y tipo de comprobante) desde el Punto Venta
    Route::get('/ventas/{id}/editar', [PuntoVentaController::class, 'editar'])->whereNumber('id')->name('ventas.editar');
    Route::post('/ventas/{id}/editar', [PuntoVentaController::class, 'guardarEdicion'])->whereNumber('id')->name('ventas.editar.guardar');
    Route::get('/ventas/{id}/whatsapp', [VentaController::class, 'whatsapp'])->whereNumber('id')->name('ventas.whatsapp');
    Route::post('/ventas/{id}/telegram', [VentaController::class, 'telegram'])->whereNumber('id')->middleware('throttle:30,1')->name('ventas.telegram');
    Route::get('/ventas/{id}/pdf', [VentaController::class, 'pdf'])->whereNumber('id')->name('ventas.pdf');
    Route::post('/ventas/{id}/telefono', [VentaController::class, 'telefono'])->whereNumber('id')->name('ventas.telefono');

    // Notas de crédito y débito electrónicas
    Route::get('/notas', [NotaController::class, 'index'])->name('notas.index');
    Route::get('/notas/nueva', [NotaController::class, 'create'])->name('notas.create');
    Route::post('/notas', [NotaController::class, 'store'])->name('notas.store');
    Route::get('/notas/datos/{id}', [NotaController::class, 'datos'])->whereNumber('id')->name('notas.datos');

    // Sucursales (empresa_negocios): datos, series y correlativos
    Route::get('/sucursales', [SucursalController::class, 'index'])->name('sucursales.index');
    Route::get('/sucursales/nueva', [SucursalController::class, 'create'])->name('sucursales.create');
    Route::post('/sucursales', [SucursalController::class, 'store'])->name('sucursales.store');
    Route::post('/sucursales/cambiar', [SucursalController::class, 'cambiar'])->name('sucursales.cambiar');
    Route::get('/sucursales/{id}/editar', [SucursalController::class, 'edit'])->whereNumber('id')->name('sucursales.edit');
    Route::patch('/sucursales/{id}', [SucursalController::class, 'update'])->whereNumber('id')->name('sucursales.update');

    // SUNAT: envío individual y resumen diario
    Route::get('/sunat/envios', [SunatController::class, 'envios'])->name('sunat.envios');
    Route::get('/sunat/campana', [SunatController::class, 'campana'])->name('sunat.campana');
    Route::post('/sunat/enviar/{id}', [SunatController::class, 'enviar'])->whereNumber('id')->name('sunat.enviar');
    Route::post('/sunat/fecha/{id}', [SunatController::class, 'cambiarFecha'])->whereNumber('id')->name('sunat.fecha');
    Route::get('/sunat/descargar/{id}/{tipo}', [SunatController::class, 'descargar'])->whereNumber('id')->name('sunat.descargar');
    Route::get('/sunat/resumenes', [SunatController::class, 'resumenes'])->name('sunat.resumenes');
    // Buzón SOL de SUNAT: lo que el sistema leyó del buzón de cada empresa (solo la lista: no abre las notificaciones)
    Route::get('/sunat/buzon', [BuzonSunatController::class, 'index'])->name('sunat.buzon');
    // Comunicados públicos de la web de SUNAT (no son del buzón de la empresa)
    Route::get('/sunat/comunicados', fn () => view('empresas.sunat.comunicados', ['comunicados' => Comunicados::recientes(60)]))->name('sunat.comunicados');
    Route::post('/sunat/buzon/{ruc}', [BuzonSunatController::class, 'guardar'])->where('ruc', '[0-9]{11}')->name('sunat.buzon.guardar');
    Route::post('/sunat/buzon/{ruc}/revisar', [BuzonSunatController::class, 'revisar'])->where('ruc', '[0-9]{11}')->middleware('throttle:6,10')->name('sunat.buzon.revisar');
    Route::post('/sunat/buzon/visto/{id}', [BuzonSunatController::class, 'visto'])->whereNumber('id')->name('sunat.buzon.visto');
    Route::post('/sunat/buzon/vistas', [BuzonSunatController::class, 'vistas'])->name('sunat.buzon.vistas');
    Route::post('/sunat/buzon/activar-todas', [BuzonSunatController::class, 'activarTodas'])->name('sunat.buzon.activar_todas');
    Route::post('/sunat/buzon/leer/{id}', [BuzonSunatController::class, 'leer'])->whereNumber('id')->middleware('throttle:10,10')->name('sunat.buzon.leer');
    Route::get('/sunat/buzon/leer/{id}', [BuzonSunatController::class, 'lectura'])->whereNumber('id')->name('sunat.buzon.lectura');
    Route::get('/sunat/buzon/{id}/archivo/{nombre}', [BuzonSunatController::class, 'archivo'])->whereNumber('id')->where('nombre', '[A-Za-z0-9_.\-]+')->name('sunat.buzon.archivo');
    Route::post('/sunat/resumenes', [SunatController::class, 'resumenEnviar'])->name('sunat.resumen_enviar');
    Route::post('/sunat/resumenes/{id}/consultar', [SunatController::class, 'resumenConsultar'])->whereNumber('id')->name('sunat.resumen_consultar');
    Route::post('/sunat/resumenes/{id}/liberar', [SunatController::class, 'resumenLiberar'])->whereNumber('id')->middleware('throttle:10,1')->name('sunat.resumen_liberar');
    Route::get('/sunat/consulta-cpe', [SunatController::class, 'consultaCpe'])->name('sunat.consulta_cpe');
    Route::post('/sunat/consulta-cpe', [SunatController::class, 'consultaCpeConsultar'])->middleware('throttle:30,1')->name('sunat.consulta_cpe.consultar');
    Route::get('/sunat/resumenes/{id}/{tipo}', [SunatController::class, 'resumenDescargar'])->whereNumber('id')->name('sunat.resumen_descargar');

    // Kardex y stock
    Route::get('/kardex', [KardexController::class, 'index'])->name('kardex.index');
    Route::get('/kardex/stock', [KardexController::class, 'stock'])->name('kardex.stock');
    Route::get('/kardex/excel', [KardexController::class, 'excel'])->name('kardex.excel');
    // Kardex oficial de SUNAT: formatos 12.1 y 13.1 con su archivo del PLE
    Route::get('/kardex/sunat', [KardexSunatController::class, 'index'])->name('kardex.sunat');
    Route::get('/kardex/sunat/txt', [KardexSunatController::class, 'txt'])->name('kardex.sunat.txt');
    Route::get('/kardex/sunat/excel', [KardexSunatController::class, 'excel'])->name('kardex.sunat.excel');
    Route::post('/kardex/sunat/codigos', [KardexSunatController::class, 'codigos'])->name('kardex.sunat.codigos');
    Route::get('/respaldo', [RespaldoEmpresaController::class, 'index'])->name('respaldo.index');
    Route::post('/respaldo/descargar', [RespaldoEmpresaController::class, 'descargar'])->middleware('throttle:3,10')->name('respaldo.descargar');
    // Procesos en segundo plano: su avance y el archivo que dejan listo
    Route::get('/procesos/{id}', [ProcesoController::class, 'show'])->whereNumber('id')->name('procesos.show');
    Route::get('/procesos/{id}/estado', [ProcesoController::class, 'estado'])->whereNumber('id')->name('procesos.estado');
    Route::get('/procesos/{id}/descargar', [ProcesoController::class, 'descargar'])->whereNumber('id')->name('procesos.descargar');
    // Mis comprobantes: los que TUSHPA (sistema principal) le emitió a esta empresa
    Route::get('/mis-comprobantes', [MisComprobantesController::class, 'index'])->name('mis-comprobantes.index');
    Route::get('/mis-comprobantes/{id}/pdf', [MisComprobantesController::class, 'pdf'])->whereNumber('id')->name('mis-comprobantes.pdf');
    Route::get('/mis-comprobantes/{id}/{tipo}', [MisComprobantesController::class, 'archivo'])->whereNumber('id')->whereIn('tipo', ['xml', 'cdr'])->name('mis-comprobantes.archivo');
    Route::get('/kardex/inventario', [KardexController::class, 'inventario'])->name('kardex.inventario');
    Route::get('/series', [SerieController::class, 'index'])->name('series.index');
    Route::get('/kardex/inventario/excel', [KardexController::class, 'inventarioExcel'])->name('kardex.inventario.excel');
    Route::post('/kardex/inventario/costos-raros', [KardexController::class, 'corregirCostos'])->name('kardex.costos_raros');
    Route::get('/kardex/movimiento', [KardexController::class, 'movimiento'])->name('kardex.movimiento');
    Route::post('/kardex/movimiento', [KardexController::class, 'guardarMovimiento'])->name('kardex.guardar_movimiento');
    // Ajustar stock: se escribe el stock real y se registra la diferencia (ingreso o salida)
    Route::post('/kardex/ajustar', [KardexController::class, 'ajustar'])->name('kardex.ajustar');
    Route::get('/kardex/movimientos', [KardexController::class, 'movimientos'])->name('kardex.movimientos');
    Route::get('/kardex/movimientos/{id}', [KardexController::class, 'verMovimiento'])->whereNumber('id')->name('kardex.movimiento.ver');
});

Route::middleware('auth')->group(function () {
    Route::get('/cobrarmesa/{ped_id}', [CobroController::class, 'cobrar'])->name('cobros.cobrar');
    Route::get('/cobrarmesa/{ped_id}/separadas', [CobroController::class, 'separadas'])->name('cobros.separadas');
    Route::get('/comandas/punto-venta', [CobroController::class, 'directa'])->name('cobros.directa');
    Route::post('/comandas/punto-venta', [CobroController::class, 'registrarDirecta'])->name('cobros.directa.registrar');
    // Caja sin internet: la pantalla queda guardada en la PC; el paquete se baja con internet y las ventas suben al volver
    Route::get('/caja-sin-internet', [CajaSinInternetController::class, 'index'])->name('offline.index');
    Route::get('/caja-sin-internet/paquete', [CajaSinInternetController::class, 'paquete'])->name('offline.paquete');
    Route::post('/caja-sin-internet/sincronizar', [CajaSinInternetController::class, 'sincronizar'])->middleware('throttle:60,1')->name('offline.sincronizar');
    Route::post('/caja-sin-internet/descartar', [CajaSinInternetController::class, 'descartar'])->middleware('throttle:30,1')->name('offline.descartar');
    Route::get('/cobros/clientes', [CobroController::class, 'sugerirClientes'])->name('cobros.clientes');
    Route::get('/cobros/cupon', [CobroController::class, 'cupon'])->middleware('throttle:30,1')->name('cobros.cupon');
    Route::post('/cobros/registrar', [CobroController::class, 'registrar'])->name('cobros.registrar');
    Route::get('/cobros/cliente/{doc}', [CobroController::class, 'buscarCliente'])->name('cobros.cliente');
    Route::get('/voucher/{id}', [CobroController::class, 'voucher'])->name('cobros.voucher');
    Route::get('/voucher/{id}/rawbt', [CobroController::class, 'rawbt'])->whereNumber('id')->name('cobros.rawbt');

    // Cuentas por cobrar (ventas al crédito) y por pagar (compras al crédito)
    Route::prefix('/cuentas/{tipo}')->whereIn('tipo', ['cobrar', 'pagar'])->group(function () {
        Route::get('/', [CuentaController::class, 'index'])->name('cuentas.index');
        Route::get('/reporte', [CuentaController::class, 'reporte'])->name('cuentas.reporte');
        Route::post('/saldar-importadas', [CuentaController::class, 'saldarImportadas'])->name('cuentas.saldar_importadas');
        Route::get('/{id}/pagos', [CuentaController::class, 'pagos'])->whereNumber('id')->name('cuentas.pagos');
        // Cobrar el fiado por WhatsApp: abre el chat del cliente con su saldo y cómo pagar (gratis)
        Route::get('/whatsapp/{documento}', [CuentaController::class, 'whatsapp'])->where('documento', '[0-9A-Za-z-]{1,15}')->name('cuentas.whatsapp');
        Route::post('/{id}/pagar', [CuentaController::class, 'pagar'])->whereNumber('id')->name('cuentas.pagar');
        Route::post('/pago/{detId}/anular', [CuentaController::class, 'anularPago'])->whereNumber('detId')->name('cuentas.anular_pago');
        Route::get('/pago/{detId}/recibo', [CuentaController::class, 'recibo'])->whereNumber('detId')->name('cuentas.recibo');
        Route::post('/pago/{detId}/imprimir', [CuentaController::class, 'imprimirRecibo'])->whereNumber('detId')->middleware('throttle:30,1')->name('cuentas.imprimir_recibo');
    });

    // CONCAR: exportar ventas y compras como asientos
    Route::get('/concar', [ConcarController::class, 'index'])->name('concar.index');
    Route::post('/concar/config', [ConcarController::class, 'guardarConfig'])->name('concar.config');
    Route::get('/concar/{libro}/excel', [ConcarController::class, 'descargar'])->whereIn('libro', ['ventas', 'compras'])->name('concar.excel');
    Route::get('/concar/anexos', [ConcarController::class, 'anexos'])->name('concar.anexos');

    // Soporte: contacto del proveedor del sistema (todos los usuarios)
    Route::get('/soporte', [SoporteController::class, 'index'])->name('soporte');
    // Tickets de soporte (administrador): van al panel admin de quien creó la empresa
    Route::post('/soporte/tickets', [SoporteController::class, 'store'])->middleware('throttle:10,10')->name('soporte.store');
    Route::get('/soporte/tickets/{id}', [SoporteController::class, 'show'])->whereNumber('id')->name('soporte.ticket');
    Route::post('/soporte/tickets/{id}/responder', [SoporteController::class, 'responder'])->whereNumber('id')->middleware('throttle:30,10')->name('soporte.responder');
    Route::post('/soporte/tickets/{id}/cerrar', [SoporteController::class, 'cerrar'])->whereNumber('id')->name('soporte.cerrar');
    Route::get('/soporte/tickets/{id}/archivo/{mensaje}/{n}', [SoporteController::class, 'archivo'])->whereNumber(['id', 'mensaje', 'n'])->name('soporte.archivo');

    // Estudio contable: las empresas de sus clientes, quién trabaja cada una y el cambio de empresa
    Route::get('/estudio', [EstudioController::class, 'index'])->name('estudio.index');
    Route::post('/estudio/empresas', [EstudioController::class, 'guardar'])->name('estudio.guardar');
    Route::get('/estudio/importar/formato', [EstudioController::class, 'formato'])->name('estudio.importar.formato');
    Route::post('/estudio/importar', [EstudioController::class, 'importar'])->middleware('throttle:10,1')->name('estudio.importar');
    Route::post('/estudio/empresas/{ruc}/estado', [EstudioController::class, 'estado'])->where('ruc', '\d{11}')->name('estudio.estado');
    Route::post('/estudio/empresas/{ruc}/eliminar', [EstudioController::class, 'eliminar'])->where('ruc', '\d{11}')->name('estudio.eliminar');
    Route::post('/estudio/empresas/{ruc}/plan', [EstudioController::class, 'plan'])->where('ruc', '\d{11}')->middleware('throttle:10,1')->name('estudio.plan');
    Route::post('/estudio/empresas/{ruc}/configurar', [EstudioController::class, 'configurar'])->where('ruc', '\d{11}')->name('estudio.configurar');
    Route::post('/estudio/empresas/{ruc}/accesos', [EstudioController::class, 'accesos'])->where('ruc', '\d{11}')->name('estudio.accesos');
    Route::post('/estudio/cambiar', [EstudioController::class, 'cambiar'])->name('estudio.cambiar');
    Route::get('/estudio/elegir', [EstudioController::class, 'elegir'])->name('estudio.elegir');
    Route::get('/estudio/vencimientos', [EstudioController::class, 'vencimientos'])->name('estudio.vencimientos');
    Route::get('/estudio/descargas', [EstudioController::class, 'descargas'])->name('estudio.descargas');
    Route::post('/estudio/descargas/programacion', [EstudioController::class, 'programacion'])->name('estudio.descargas.programacion');
    Route::post('/estudio/descargas/ahora', [EstudioController::class, 'descargarAhora'])->name('estudio.descargas.ahora');
    Route::post('/estudio/vencimientos/declarado', [EstudioController::class, 'declarar'])->name('estudio.declarar');
    Route::post('/estudio/empresas/{ruc}/buen-contribuyente', [EstudioController::class, 'buenContribuyente'])->where('ruc', '\d{11}')->name('estudio.buen_contribuyente');

    // SIRE (SUNAT): credenciales, propuesta RVIE/RCE y cuadre con el sistema
    Route::get('/sire/credenciales', [SireController::class, 'credenciales'])->name('sire.credenciales');
    Route::post('/sire/credenciales', [SireController::class, 'guardarCredenciales'])->name('sire.credenciales.guardar');
    // Bandeja SIRE del estudio contable: las propuestas de todas sus empresas de una vez
    Route::get('/sire/bandeja', [SireBandejaController::class, 'index'])->name('sire.bandeja');
    Route::post('/sire/bandeja/{ruc}/{libro}/pedir', [SireBandejaController::class, 'pedir'])->where('ruc', '\d{11}')->whereIn('libro', ['ventas', 'compras'])->middleware('throttle:120,1')->name('sire.bandeja.pedir');
    Route::post('/sire/bandeja/{ruc}/{libro}/revisar', [SireBandejaController::class, 'revisar'])->where('ruc', '\d{11}')->whereIn('libro', ['ventas', 'compras'])->middleware('throttle:240,1')->name('sire.bandeja.revisar');

    // Otros › Contabilidad DBF: el tienfact.dbf de ventas armado con los comprobantes del sistema (sin esperar el SIRE)
    Route::get('/contabilidad-dbf', [ContabilidadDbfController::class, 'index'])->name('contabilidad_dbf.index');
    Route::get('/contabilidad-dbf/descargar', [ContabilidadDbfController::class, 'descargar'])->middleware('throttle:30,1')->name('contabilidad_dbf.descargar');

    // SIRE → sistema contable en FoxPro: revisar cuentas y montos y descargar tienfact.dbf / almaingr.dbf
    Route::get('/sire/dbf', [SireDbfController::class, 'index'])->name('sire.dbf');
    Route::post('/sire/dbf/guardar', [SireDbfController::class, 'guardar'])->name('sire.dbf.guardar');
    Route::post('/sire/dbf/aplicar', [SireDbfController::class, 'aplicar'])->name('sire.dbf.aplicar');
    Route::post('/sire/dbf/agregar', [SireDbfController::class, 'agregar'])->name('sire.dbf.agregar');
    Route::post('/sire/dbf/medio-pago', [SireDbfController::class, 'medioPago'])->name('sire.dbf.medio_pago');
    Route::post('/sire/dbf/agregado/{id}/quitar', [SireDbfController::class, 'quitarManual'])->whereNumber('id')->name('sire.dbf.quitar_manual');
    Route::post('/sire/dbf/{libro}/registrar', [SireDbfController::class, 'registrar'])->whereIn('libro', ['ventas', 'compras'])->name('sire.dbf.registrar');
    Route::get('/sire/dbf/{libro}/excel', [SireDbfController::class, 'excel'])->whereIn('libro', ['ventas', 'compras'])->name('sire.dbf.excel');
    Route::get('/sire/dbf/{libro}/imprimir', [SireDbfController::class, 'imprimir'])->whereIn('libro', ['ventas', 'compras'])->name('sire.dbf.imprimir');
    Route::get('/sire/dbf/{libro}/descargar', [SireDbfController::class, 'descargar'])->whereIn('libro', ['ventas', 'compras'])->name('sire.dbf.descargar');
    Route::get('/sire/dbf/{libro}/asientos', [SireDbfController::class, 'asientos'])->whereIn('libro', ['ventas', 'compras'])->name('sire.dbf.asientos');
    // Compras con su detalle (XML de cada factura) y cuenta contable por línea
    Route::get('/sire/compras/detalle', [SireDetalleController::class, 'index'])->name('sire.detalle');
    Route::post('/sire/compras/detalle/xml', [SireDetalleController::class, 'subir'])->name('sire.detalle.subir');
    Route::post('/sire/compras/detalle/traer', [SireDetalleController::class, 'traer'])->middleware('throttle:60,1')->name('sire.detalle.traer');
    Route::post('/sire/compras/detalle/preguntar', [SireDetalleController::class, 'preguntar'])->middleware('throttle:20,1')->name('sire.detalle.preguntar');
    Route::post('/sire/compras/detalle/cuenta', [SireDetalleController::class, 'cuenta'])->name('sire.detalle.cuenta');
    Route::post('/sire/compras/detalle/centro', [SireDetalleController::class, 'centro'])->name('sire.detalle.centro');
    Route::get('/sire/compras/detalle/excel', [SireDetalleController::class, 'excel'])->name('sire.detalle.excel');
    Route::get('/sire/compras/detalle/concar', [SireDetalleController::class, 'concar'])->name('sire.detalle.concar');
    Route::get('/sire/compras/detalle/{id}/pdf', [SireDetalleController::class, 'pdf'])->whereNumber('id')->name('sire.detalle.pdf');
    Route::get('/sire/compras/detalle/pdf-mes', [SireDetalleController::class, 'pdfMes'])->middleware('throttle:10,1')->name('sire.detalle.pdf_mes');
    Route::get('/sire/ventas/detalle', [SireVentasDetalleController::class, 'index'])->name('sire.ventas.detalle');
    Route::post('/sire/ventas/detalle/xml', [SireVentasDetalleController::class, 'subir'])->name('sire.ventas.detalle.subir');
    Route::get('/sire/ventas/detalle/{id}/pdf', [SireVentasDetalleController::class, 'pdf'])->whereNumber('id')->name('sire.ventas.pdf');
    Route::get('/sire/ventas/detalle/pdf-mes', [SireVentasDetalleController::class, 'pdfMes'])->middleware('throttle:10,1')->name('sire.ventas.pdf_mes');
    Route::get('/sire/{libro}', [SireController::class, 'index'])->whereIn('libro', ['ventas', 'compras'])->name('sire.index');
    Route::post('/sire/{libro}/solicitar', [SireController::class, 'solicitar'])->whereIn('libro', ['ventas', 'compras'])->name('sire.solicitar');
    Route::get('/sire/{libro}/solicitud/{id}/estado', [SireController::class, 'estado'])->whereIn('libro', ['ventas', 'compras'])->whereNumber('id')->name('sire.estado');
    Route::get('/sire/{libro}/solicitud/{id}/excel', [SireController::class, 'excel'])->whereIn('libro', ['ventas', 'compras'])->whereNumber('id')->name('sire.excel');
    Route::get('/sire/{libro}/solicitud/{id}/archivo', [SireController::class, 'archivo'])->whereIn('libro', ['ventas', 'compras'])->whereNumber('id')->name('sire.archivo');

    // Compras: ingreso de mercadería al kardex
    // Tipo de cambio SUNAT (apiperu.dev)
    Route::get('/tipo-cambio', [TipoCambioController::class, 'index'])->name('tipo_cambio.index');
    Route::get('/tipo-cambio/consultar', [TipoCambioController::class, 'consultar'])->middleware('throttle:30,1')->name('tipo_cambio.consultar');

    Route::get('/compras', [CompraController::class, 'index'])->name('compras.index');
    Route::get('/compras/nueva', [CompraController::class, 'create'])->name('compras.create');
    Route::post('/compras', [CompraController::class, 'store'])->name('compras.store');
    Route::post('/compras/leer', [CompraController::class, 'leer'])->middleware('throttle:20,1')->name('compras.leer');
    Route::get('/compras/{id}/editar', [CompraController::class, 'edit'])->whereNumber('id')->name('compras.edit');
    Route::put('/compras/{id}', [CompraController::class, 'update'])->whereNumber('id')->name('compras.update');
    Route::post('/compras/{id}/anular', [CompraController::class, 'anular'])->whereNumber('id')->name('compras.anular');
    Route::post('/compras/meses', [CompraController::class, 'mes'])->name('compras.mes');
    Route::post('/compras/{id}/recibir', [CompraController::class, 'recibir'])->whereNumber('id')->name('compras.recibir');
    // Órdenes de compra: pedido → aprobación del administrador → compra
    // Asistente IA (Claude): el administrador le pregunta por su negocio
    Route::get('/asistente', [AsistenteController::class, 'index'])->name('asistente.index');
    Route::post('/asistente/preguntar', [AsistenteController::class, 'preguntar'])->middleware('throttle:15,1')->name('asistente.preguntar');
    Route::post('/asistente/nueva', [AsistenteController::class, 'nueva'])->name('asistente.nueva');
    // Inventario ciego (cuenta sin ver el stock) y control de insumos (recetas vs. lo que faltó)
    Route::get('/conteo-ciego', [ConteoCiegoController::class, 'index'])->name('conteo_ciego.index');
    Route::get('/conteo-ciego/nuevo', [ConteoCiegoController::class, 'create'])->name('conteo_ciego.create');
    // Contar un producto con una foto (también en el inventario del administrador)
    Route::post('/inventario/contar-foto', [ConteoFotoController::class, 'contar'])->middleware('throttle:20,1')->name('inventario.contar_foto');
    Route::post('/conteo-ciego', [ConteoCiegoController::class, 'store'])->name('conteo_ciego.store');
    Route::get('/conteo-ciego/{id}', [ConteoCiegoController::class, 'show'])->whereNumber('id')->name('conteo_ciego.show');
    Route::post('/conteo-ciego/{id}/aplicar', [ConteoCiegoController::class, 'aplicar'])->whereNumber('id')->name('conteo_ciego.aplicar');
    Route::post('/conteo-ciego/{id}/descartar', [ConteoCiegoController::class, 'descartar'])->whereNumber('id')->name('conteo_ciego.descartar');
    Route::get('/control-insumos', [ControlInsumosController::class, 'index'])->name('control_insumos.index');
    // Requerimientos del día: cocina o almacén pide lo que falta, el administrador lo compra y lo registra como compra
    Route::get('/requerimientos', [RequerimientoController::class, 'index'])->name('requerimientos.index');
    Route::get('/requerimientos/nuevo', [RequerimientoController::class, 'create'])->name('requerimientos.create');
    Route::post('/requerimientos', [RequerimientoController::class, 'store'])->name('requerimientos.store');
    Route::get('/requerimientos/{id}', [RequerimientoController::class, 'show'])->whereNumber('id')->name('requerimientos.show');
    Route::get('/requerimientos/{id}/imprimir', [RequerimientoController::class, 'imprimir'])->whereNumber('id')->name('requerimientos.imprimir');
    Route::post('/requerimientos/{id}/marcar', [RequerimientoController::class, 'marcar'])->whereNumber('id')->name('requerimientos.marcar');
    Route::get('/requerimientos/{id}/editar', [RequerimientoController::class, 'editar'])->whereNumber('id')->name('requerimientos.editar');
    Route::post('/requerimientos/{id}/actualizar', [RequerimientoController::class, 'actualizar'])->whereNumber('id')->name('requerimientos.actualizar');
    // Pedidos por Telegram al administrador
    Route::post('/requerimientos/telegram/verificar', [RequerimientoController::class, 'telegramVerificar'])->middleware('throttle:60,1')->name('requerimientos.telegram.verificar');
    Route::post('/requerimientos/telegram/{usuario}/enlace', [RequerimientoController::class, 'telegramEnlace'])->whereNumber('usuario')->name('requerimientos.telegram.enlace');
    Route::post('/requerimientos/telegram/{usuario}/recibir', [RequerimientoController::class, 'telegramRecibir'])->whereNumber('usuario')->name('requerimientos.telegram.recibir');
    Route::post('/requerimientos/telegram/{usuario}/probar', [RequerimientoController::class, 'telegramProbar'])->whereNumber('usuario')->middleware('throttle:10,1')->name('requerimientos.telegram.probar');
    Route::post('/requerimientos/telegram/{usuario}/quitar', [RequerimientoController::class, 'telegramQuitar'])->whereNumber('usuario')->name('requerimientos.telegram.quitar');
    Route::post('/requerimientos/{id}/anular', [RequerimientoController::class, 'anular'])->whereNumber('id')->name('requerimientos.anular');
    Route::post('/requerimientos/{id}/despachar', [RequerimientoController::class, 'despachar'])->whereNumber('id')->name('requerimientos.despachar');
    Route::post('/requerimientos/{id}/recibir', [RequerimientoController::class, 'recibir'])->whereNumber('id')->name('requerimientos.recibir');
    Route::post('/requerimientos/{id}/anular-envio', [RequerimientoController::class, 'anularEnvio'])->whereNumber('id')->name('requerimientos.anular_envio');
    Route::post('/requerimientos/{id}/faltante/{linea}', [RequerimientoController::class, 'faltante'])->whereNumber(['id', 'linea'])->name('requerimientos.faltante');
    Route::match(['get', 'post'], '/requerimientos/produccion', [RequerimientoController::class, 'produccion'])->name('requerimientos.produccion');
    Route::match(['get', 'post'], '/requerimientos/enviar', [RequerimientoController::class, 'enviar'])->name('requerimientos.enviar');
    Route::get('/ordenes-compra', [OrdenCompraController::class, 'index'])->name('ordenes_compra.index');
    Route::get('/ordenes-compra/nueva', [OrdenCompraController::class, 'create'])->name('ordenes_compra.create');
    Route::post('/ordenes-compra', [OrdenCompraController::class, 'store'])->name('ordenes_compra.store');
    Route::get('/ordenes-compra/{id}', [OrdenCompraController::class, 'show'])->whereNumber('id')->name('ordenes_compra.show');
    Route::get('/ordenes-compra/{id}/editar', [OrdenCompraController::class, 'edit'])->whereNumber('id')->name('ordenes_compra.edit');
    Route::put('/ordenes-compra/{id}', [OrdenCompraController::class, 'update'])->whereNumber('id')->name('ordenes_compra.update');
    Route::post('/ordenes-compra/{id}/decidir', [OrdenCompraController::class, 'decidir'])->whereNumber('id')->name('ordenes_compra.decidir');
    Route::post('/ordenes-compra/{id}/anular', [OrdenCompraController::class, 'anular'])->whereNumber('id')->name('ordenes_compra.anular');
    Route::get('/ordenes-compra/{id}/imprimir', [OrdenCompraController::class, 'imprimir'])->whereNumber('id')->name('ordenes_compra.imprimir');
    Route::get('/ordenes-compra/productos', [OrdenCompraController::class, 'productos'])->name('ordenes_compra.productos');
    Route::get('/ordenes-compra/proveedor/{doc}', [OrdenCompraController::class, 'proveedor'])->where('doc', '[0-9]{8,11}')
        ->middleware('throttle:30,1')->name('ordenes_compra.proveedor');
    // Flujo de caja proyectado: lo que se va a cobrar y pagar en las próximas semanas
    Route::get('/flujo-caja', [FlujoCajaController::class, 'index'])->name('flujo_caja.index');
    Route::post('/flujo-caja/saldo', [FlujoCajaController::class, 'saldo'])->name('flujo_caja.saldo');
    Route::get('/flujo-caja/exportar', [FlujoCajaController::class, 'exportar'])->middleware('throttle:20,1')->name('flujo_caja.exportar');
    // Bancos y conciliación bancaria
    Route::get('/bancos', [BancoController::class, 'index'])->name('bancos.index');
    Route::post('/bancos', [BancoController::class, 'guardarCuenta'])->name('bancos.store');
    Route::get('/bancos/extracto/formato', [BancoController::class, 'formato'])->name('bancos.formato');
    Route::post('/bancos/movimiento/{movimiento}/anular', [BancoController::class, 'anularMovimiento'])->whereNumber('movimiento')->name('bancos.movimiento.anular');
    Route::get('/bancos/{id}', [BancoController::class, 'show'])->whereNumber('id')->name('bancos.show');
    Route::get('/bancos/{id}/editar', [BancoController::class, 'editar'])->whereNumber('id')->name('bancos.edit');
    Route::put('/bancos/{id}', [BancoController::class, 'guardarCuenta'])->whereNumber('id')->name('bancos.update');
    Route::post('/bancos/{id}/extracto', [BancoController::class, 'extracto'])->whereNumber('id')->middleware('throttle:20,1')->name('bancos.extracto');
    Route::post('/bancos/{id}/automatico', [BancoController::class, 'automatico'])->whereNumber('id')->name('bancos.automatico');
    Route::post('/bancos/{id}/conciliar', [BancoController::class, 'conciliar'])->whereNumber('id')->name('bancos.conciliar');
    Route::post('/bancos/{id}/deshacer', [BancoController::class, 'deshacer'])->whereNumber('id')->name('bancos.deshacer');
    Route::post('/bancos/{id}/registrar', [BancoController::class, 'registrar'])->whereNumber('id')->name('bancos.registrar');
    Route::post('/bancos/{id}/movimiento', [BancoController::class, 'movimiento'])->whereNumber('id')->name('bancos.movimiento');
    Route::get('/bancos/{id}/reporte/excel', [BancoController::class, 'reporteExcel'])->whereNumber('id')->name('bancos.reporte.excel');
    // Centros de costo
    Route::get('/centros-costo', [CentroCostoController::class, 'index'])->name('centros_costo.index');
    Route::post('/centros-costo', [CentroCostoController::class, 'guardar'])->name('centros_costo.store');
    Route::put('/centros-costo/{id}', [CentroCostoController::class, 'guardar'])->whereNumber('id')->name('centros_costo.update');
    Route::post('/centros-costo/locales', [CentroCostoController::class, 'crearLocales'])->name('centros_costo.locales');
    Route::get('/centros-costo/resultados', [CentroCostoController::class, 'reporte'])->name('centros_costo.reporte');
    Route::get('/centros-costo/resultados/excel', [CentroCostoController::class, 'excel'])->name('centros_costo.excel');
    // Activos fijos y depreciación
    Route::get('/activos-fijos', [ActivoFijoController::class, 'index'])->name('activos.index');
    Route::get('/activos-fijos/nuevo', [ActivoFijoController::class, 'create'])->name('activos.create');
    Route::post('/activos-fijos', [ActivoFijoController::class, 'guardar'])->name('activos.store');
    Route::get('/activos-fijos/excel', [ActivoFijoController::class, 'excel'])->name('activos.excel');
    Route::post('/activos-fijos/depreciar', [ActivoFijoController::class, 'depreciar'])->name('activos.depreciar');
    Route::post('/activos-fijos/deshacer', [ActivoFijoController::class, 'deshacer'])->name('activos.deshacer');
    Route::get('/activos-fijos/{id}', [ActivoFijoController::class, 'show'])->whereNumber('id')->name('activos.show');
    Route::get('/activos-fijos/{id}/editar', [ActivoFijoController::class, 'edit'])->whereNumber('id')->name('activos.edit');
    Route::put('/activos-fijos/{id}', [ActivoFijoController::class, 'guardar'])->whereNumber('id')->name('activos.update');
    Route::post('/activos-fijos/{id}/baja', [ActivoFijoController::class, 'baja'])->whereNumber('id')->name('activos.baja');
    Route::post('/compras/{id}/consultar-sunat', [CompraController::class, 'consultarSunat'])->whereNumber('id')->middleware('throttle:30,1')->name('compras.consultar_sunat');
    Route::post('/compras/validar-lote', [CompraController::class, 'validarLote'])->middleware('throttle:60,1')->name('compras.validar_lote');
    Route::get('/compras/productos', [CompraController::class, 'productos'])->name('compras.productos');
    Route::post('/compras/producto-nuevo', [CompraController::class, 'productoRapido'])->name('compras.producto_nuevo');
    Route::get('/compras/proveedores', [CompraController::class, 'proveedores'])->name('compras.proveedores');
    // ¿A qué proveedor le compro más barato? (por producto, el último costo de cada proveedor)
    Route::get('/compras/comparar-proveedores', [CompraController::class, 'comparar'])->name('compras.comparar');
    // Pedidos sugeridos: lo que se acaba, agrupado por el proveedor más barato, para pedírselo por WhatsApp
    Route::get('/compras/pedidos', [CompraController::class, 'pedidos'])->name('compras.pedidos');
    Route::get('/compras/proveedor/{doc}', [CompraController::class, 'proveedor'])->name('compras.proveedor');

    // Punto Venta (escritorio): venta directa con teclado y lector de barras
    Route::get('/punto-venta', [PuntoVentaController::class, 'index'])->name('pv.index');
    // Tomar Pedido: como una venta, pero solo guarda el pedido con su número del día; la caja lo trae por ese número
    Route::get('/pedidos', [PuntoVentaController::class, 'pedido'])->name('pv.pedido');
    Route::get('/pedidos/buscar', [PuntoVentaController::class, 'buscarPedido'])->middleware('throttle:120,1')->name('pv.pedido.buscar');
    Route::get('/punto-venta/stock-sucursales/{id}', [PuntoVentaController::class, 'stockSucursales'])->whereNumber('id')->middleware('throttle:120,1')->name('pv.stock_sucursales');
    // Pausar caja: mensaje grande para los clientes; se vuelve con la clave (el turno sigue abierto)
    Route::post('/punto-venta/pausa', [PuntoVentaController::class, 'pausar'])->middleware('throttle:30,1')->name('pv.pausa.pausar');
    Route::post('/punto-venta/pausa/reanudar', [PuntoVentaController::class, 'reanudar'])->middleware('throttle:30,1')->name('pv.pausa.reanudar');
    Route::post('/pedidos/{id}/anular', [PuntoVentaController::class, 'anularPedido'])->whereNumber('id')->middleware('throttle:60,1')->name('pv.pedido.anular');
    Route::post('/punto-venta/registrar', [PuntoVentaController::class, 'registrar'])->name('pv.registrar');
    // Punto Venta IA: el cajero arma y cobra la venta hablando
    Route::get('/punto-venta-ia', [PuntoVentaController::class, 'ia'])->name('pv.ia');
    Route::post('/punto-venta-ia/interpretar', [PuntoVentaIaController::class, 'interpretar'])->middleware('throttle:40,1')->name('pv.ia.interpretar');
    Route::get('/punto-venta-ia/buscar', [PuntoVentaIaController::class, 'buscar'])->middleware('throttle:120,1')->name('pv.ia.buscar');
    Route::post('/punto-venta-ia/producto', [PuntoVentaIaController::class, 'crearProducto'])->middleware('throttle:30,1')->name('pv.ia.producto');

    // Campañas (Navidad, escolar, Día de la Madre…): qué comprar según lo vendido el año pasado
    Route::get('/campanas', [CampanaController::class, 'index'])->name('campanas.index');

    // Cambio de producto ("cambio sí, devolución no"): desde el Panel de Ventas
    Route::get('/ventas/{venta}/cambio', [CambioController::class, 'create'])->whereNumber('venta')->name('cambios.create');
    Route::post('/ventas/{venta}/cambio', [CambioController::class, 'store'])->whereNumber('venta')->middleware('throttle:30,1')->name('cambios.store');
    Route::get('/cambios/{id}', [CambioController::class, 'show'])->whereNumber('id')->name('cambios.show');

    // Mantenimiento › Avisos por Telegram: la central de lo que le llega a cada administrador
    Route::get('/avisos-telegram', [AvisosTelegramController::class, 'index'])->name('avisos_telegram.index');
    Route::post('/avisos-telegram/verificar', [AvisosTelegramController::class, 'verificar'])->middleware('throttle:60,1')->name('avisos_telegram.verificar');
    Route::post('/avisos-telegram/{usuario}/enlace', [AvisosTelegramController::class, 'enlace'])->whereNumber('usuario')->name('avisos_telegram.enlace');
    Route::post('/avisos-telegram/{usuario}/guardar', [AvisosTelegramController::class, 'guardar'])->whereNumber('usuario')->name('avisos_telegram.guardar');
    Route::post('/avisos-telegram/{usuario}/probar', [AvisosTelegramController::class, 'probar'])->whereNumber('usuario')->middleware('throttle:10,1')->name('avisos_telegram.probar');
    Route::post('/avisos-telegram/{usuario}/quitar', [AvisosTelegramController::class, 'quitar'])->whereNumber('usuario')->name('avisos_telegram.quitar');

    // Mantenimiento › Apariencia: color, fondo y tamaño de letra del sistema (solo el administrador)
    Route::get('/apariencia', [AparienciaController::class, 'index'])->name('apariencia.index');
    Route::post('/apariencia', [AparienciaController::class, 'guardar'])->name('apariencia.guardar');

    // Separados (apartados): adelanto hoy, el producto queda reservado y se entrega al terminar de pagar
    Route::get('/separados', [SeparadoController::class, 'index'])->name('separados.index');
    Route::post('/separados', [SeparadoController::class, 'crear'])->name('separados.crear');
    Route::post('/separados/{id}/entregar', [SeparadoController::class, 'entregar'])->whereNumber('id')->name('separados.entregar');
    Route::get('/separados/{id}/whatsapp', [SeparadoController::class, 'whatsapp'])->whereNumber('id')->name('separados.whatsapp');

    // Pasar el cuaderno con foto (IA): cada hoja de ventas anotadas a mano se lee, se revisa y se registra como una venta
    Route::get('/punto-venta/cuaderno', [CuadernoController::class, 'index'])->name('cuaderno.index');
    Route::post('/punto-venta/cuaderno/leer', [CuadernoController::class, 'leer'])->middleware('throttle:20,1')->name('cuaderno.leer');
    Route::post('/punto-venta/cuaderno/registrar', [CuadernoController::class, 'registrar'])->middleware('throttle:60,1')->name('cuaderno.registrar');

    // PV Farmacia: punto de venta con lotes y vencimientos (FEFO)
    Route::get('/pv-farmacia', [PuntoVentaController::class, 'farmacia'])->name('pv.farmacia');
    Route::post('/pv-farmacia/registrar', [PuntoVentaController::class, 'registrarFarmacia'])->name('pv.farmacia.registrar');

    // Botica: principios activos, laboratorios, tipos de medicamento y el catálogo DIGEMID
    Route::get('/farmacia/digemid/buscar', [FarmaciaController::class, 'buscarDigemid'])->middleware('throttle:120,1')->name('farmacia.digemid.buscar');
    Route::post('/farmacia/digemid', [FarmaciaController::class, 'subirDigemid'])->middleware('throttle:5,1')->name('farmacia.digemid.subir');
    Route::get('/farmacia/{lista}', [FarmaciaController::class, 'index'])->whereIn('lista', ['principios', 'laboratorios', 'tipos'])->name('farmacia.lista');
    Route::post('/farmacia/{lista}', [FarmaciaController::class, 'guardar'])->whereIn('lista', ['principios', 'laboratorios', 'tipos'])->name('farmacia.lista.guardar');
    Route::put('/farmacia/{lista}/{id}', [FarmaciaController::class, 'actualizar'])->whereIn('lista', ['principios', 'laboratorios', 'tipos'])->whereNumber('id')->name('farmacia.lista.actualizar');
    Route::delete('/farmacia/{lista}/{id}', [FarmaciaController::class, 'eliminar'])->whereIn('lista', ['principios', 'laboratorios', 'tipos'])->whereNumber('id')->name('farmacia.lista.eliminar');

    // Lotes y vencimientos
    Route::get('/lotes', [LoteController::class, 'index'])->name('lotes.index');
    Route::get('/lotes/excel', [LoteController::class, 'exportar'])->name('lotes.exportar');
    Route::post('/lotes/configuracion', [LoteController::class, 'configuracion'])->name('lotes.configuracion');

    // PV táctil (pantallas táctiles): emite e imprime el comprobante
    Route::get('/pv', [PvTactilController::class, 'index'])->name('pv.tactil');
    Route::post('/pv/registrar', [PvTactilController::class, 'registrar'])->name('pv.tactil.registrar');

    // Importar datos del sistema antiguo (solo Administrador)
    Route::get('/importar-antiguo', [ImportarAntiguoController::class, 'index'])->name('importar.index');
    Route::post('/importar-antiguo/cargar', [ImportarAntiguoController::class, 'cargar'])->name('importar.cargar');
    Route::get('/importar-antiguo/revisar', [ImportarAntiguoController::class, 'revisar'])->name('importar.revisar');
    Route::post('/importar-antiguo/ejecutar', [ImportarAntiguoController::class, 'ejecutar'])->name('importar.ejecutar');
    Route::get('/importar-antiguo/cargado/{id}', [ImportarAntiguoController::class, 'cargado'])->whereNumber('id')->name('importar.cargado');
    Route::get('/importar-antiguo/resultado/{id}', [ImportarAntiguoController::class, 'resultado'])->whereNumber('id')->name('importar.resultado');
    Route::post('/importar-antiguo/eliminar', [ImportarAntiguoController::class, 'eliminar'])->name('importar.eliminar');

    // PV Grifo: combustible por importe o galones (placa para factura) y productos de la tienda
    Route::get('/pv-grifo', [PvGrifoController::class, 'index'])->name('pv.grifo');
    Route::post('/pv-grifo/registrar', [PvGrifoController::class, 'registrar'])->name('pv.grifo.registrar');
    Route::get('/pv-grifo/placas', [PvGrifoController::class, 'placas'])->name('pv.grifo.placas');

    // Precios vigentes (precio dinámico) para refrescar el catálogo del PV táctil sin recargar
    Route::get('/pv/precios', [PvTactilController::class, 'precios'])->name('pv.tactil.precios');

    // Proformas: se crean en los puntos de venta y se cobran abriéndolas en la caja
    Route::get('/proformas', [ProformaController::class, 'index'])->name('proformas.index');
    Route::post('/proformas/guardar', [ProformaController::class, 'guardar'])->name('proformas.guardar');
    // Pedido de WhatsApp: la IA arma la proforma con el mensaje o la foto de la lista del cliente
    Route::get('/proformas/whatsapp', [ProformaController::class, 'whatsapp'])->name('proformas.whatsapp');
    Route::post('/proformas/whatsapp/leer', [ProformaController::class, 'whatsappLeer'])->middleware('throttle:30,1')->name('proformas.whatsapp.leer');
    Route::get('/proformas/{id}/imprimir', [ProformaController::class, 'imprimir'])->whereNumber('id')->name('proformas.imprimir');
    Route::get('/proformas/{id}/pdf', [ProformaController::class, 'pdf'])->whereNumber('id')->name('proformas.pdf');
    Route::post('/proformas/{id}/directo', [ProformaController::class, 'directo'])->whereNumber('id')->middleware('throttle:30,1')->name('proformas.directo');
    Route::delete('/proformas/{id}', [ProformaController::class, 'destroy'])->whereNumber('id')->name('proformas.destroy');

    // PV Móvil: venta directa desde celular o tablet
    Route::get('/pv-movil', [PosMovilController::class, 'index'])->name('pos.movil');
    Route::get('/pv-movil/productos', [PosMovilController::class, 'productos'])->name('pos.productos');
    Route::post('/pv-movil/registrar', [PosMovilController::class, 'registrar'])->name('pos.registrar');
});

// Asistencia: el celular del trabajador abre este enlace firmado al escanear el QR del kiosko (sin sesión)
Route::get('/asistencia/m/{emp}/{accion}', [AsistenciaController::class, 'celular'])
    ->whereNumber('emp')->whereIn('accion', ['check_in_1', 'check_out_1', 'check_in_2', 'check_out_2'])
    ->middleware('throttle:30,1')->name('asistencia.celular');

// App instalable (PWA): manifiesto por empresa (sin sesión)
Route::get('/manifest.webmanifest', [PwaController::class, 'manifest'])->name('pwa.manifest');

// Pantalla de la discoteca para los televisores (sin sesión, con la clave de su enlace)
Route::get('/pantalla/{token}', [DiscotecaController::class, 'pantalla'])->where('token', '[A-Za-z0-9]{32}')->middleware('throttle:60,1')->name('pantalla.ver');
Route::get('/carta/{sucursal}/bolsa', [DiscotecaController::class, 'bolsaCarta'])->whereNumber('sucursal')->middleware('throttle:60,1')->name('carta.bolsa');
Route::get('/pantalla/{token}/datos', [DiscotecaController::class, 'datos'])->where('token', '[A-Za-z0-9]{32}')->middleware('throttle:120,1')->name('pantalla.datos');

// Consulta pública de comprobantes: {subdominio}/cpe (sin sesión). La validación en SUNAT gasta consultas: con límite
Route::get('/cpe', [ConsultaCpeController::class, 'index'])->name('cpe.consulta');
Route::post('/cpe', [ConsultaCpeController::class, 'consultar'])->middleware('throttle:10,1')->name('cpe.consultar');
// Firma del paciente en su celular (QR / enlace firmado que vence en 30 minutos, sin usuario)
Route::get('/firmar/{tipo}/{id}', [ClinicaFirmaController::class, 'remota'])->whereIn('tipo', ['sesion', 'presupuesto', 'consentimiento'])->whereNumber('id')
    ->middleware(['signed', 'throttle:30,1'])->name('clinica.firma.remota');
Route::post('/firmar/{tipo}/{id}', [ClinicaFirmaController::class, 'guardarRemota'])->whereIn('tipo', ['sesion', 'presupuesto', 'consentimiento'])->whereNumber('id')
    ->middleware(['signed', 'throttle:10,1']);
Route::get('/cpe/archivo/{id}/{tipo}', [ConsultaCpeController::class, 'archivo'])->whereNumber('id')->whereIn('tipo', ['xml', 'cdr'])
    ->middleware(['signed', 'throttle:30,1'])->name('cpe.archivo');

// PDF A4 del comprobante que se envía por WhatsApp (enlace firmado, sin sesión)
Route::get('/cpe/pdf/{id}', [VentaController::class, 'pdfPublico'])->whereNumber('id')
    ->middleware(['signed', 'throttle:30,1'])->name('comprobante.pdf');

// QR de la guía de remisión impresa: datos del traslado y estado en SUNAT (sin sesión)
Route::get('/guia/v/{token}', [GuiaController::class, 'verificar'])->where('token', '[A-Za-z0-9]{32}')
    ->middleware('throttle:60,1')->name('guias.verificar');

// Portería: el QR del carnet de socio muestra si está al día (sin sesión)
Route::get('/socio/v/{token}', [SocioController::class, 'verificar'])->where('token', '[A-Za-z0-9]{32}')
    ->middleware('throttle:60,1')->name('socios.verificar');

// Portal del socio: {subdominio}/socio (estado de cuenta, pagos y carnet digital; sin sesión del sistema)
Route::prefix('socio')->name('socio.portal')->controller(SocioPortalController::class)->group(function () {
    Route::get('/', 'index');
    Route::post('/ingresar', 'entrar')->middleware('throttle:20,1')->name('.entrar');
    Route::post('/salir', 'salir')->name('.salir');
    Route::post('/clave', 'cambiarClave')->middleware('throttle:10,1')->name('.clave');
    Route::get('/estado', 'estado')->middleware('throttle:30,1')->name('.estado');
    Route::get('/comprobante/{id}', 'comprobante')->whereNumber('id')->middleware('throttle:30,1')->name('.comprobante');
    Route::post('/congelar', 'congelar')->middleware('throttle:10,1')->name('.congelar');
});

// Gestión de preparados: porciones del día
Route::middleware('auth')->prefix('preparados')->name('preparados.')->controller(PreparadoController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/controlar', 'controlar')->name('controlar');
    Route::post('/anotar', 'anotar')->name('anotar');
    Route::post('/guardar', 'guardarTodo')->name('guardar');
});

// Entradas del menú y platos que llevan entrada
Route::middleware('auth')->prefix('entradas')->name('entradas.')->controller(EntradaController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'guardar')->name('guardar');
    Route::post('/platos', 'platos')->name('platos');
    Route::post('/{id}', 'actualizar')->whereNumber('id')->name('actualizar');
});

// Agencia de viajes: pasajes de otras empresas con varios pasajeros, comisiones y cómo factura
Route::middleware('auth')->prefix('agencia')->name('agencia.')->controller(AgenciaController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/vender', 'vender')->name('vender');
    Route::get('/ventas/{id}', 'ver')->whereNumber('id')->name('ver');
    Route::post('/ventas/{id}/anular', 'anular')->whereNumber('id')->name('anular');
    Route::get('/proveedores', 'proveedores')->name('proveedores');
    Route::post('/proveedores', 'guardarProveedor')->name('proveedores.guardar');
    Route::post('/proveedores/{id}', 'guardarProveedor')->whereNumber('id')->name('proveedores.actualizar');
    Route::get('/reporte', 'reporte')->name('reporte');
    Route::post('/reporte/pagar', 'pagarProveedor')->name('pagar');
    Route::post('/pagos/{id}/anular', 'anularPago')->whereNumber('id')->name('pagos.anular');
    Route::post('/ventas/{id}/cobrar', 'cobrar')->whereNumber('id')->name('cobrar');
    Route::get('/configuracion', 'configuracion')->name('configuracion');
    Route::post('/configuracion', 'guardarConfiguracion')->name('configuracion.guardar');
});

// Panadería: recetas por bolsa, producción por turno y cuadre del día
Route::middleware('auth')->prefix('panaderia')->name('panaderia.')->controller(PanaderiaController::class)->group(function () {
    Route::get('/produccion', 'produccion')->name('produccion');
    Route::post('/produccion', 'producir')->name('producir');
    Route::post('/produccion/{id}/anular', 'anular')->whereNumber('id')->name('anular');
    Route::get('/recetas', 'recetas')->name('recetas');
    Route::post('/recetas', 'guardarReceta')->name('recetas.guardar');
    Route::delete('/recetas/{id}', 'eliminarReceta')->whereNumber('id')->name('recetas.eliminar');
    Route::get('/cuadre', 'cuadre')->name('cuadre');
    Route::post('/cuadre/baja', 'darDeBaja')->name('baja');
});
Route::middleware('auth')->prefix('panaderia')->name('panaderia.')->group(function () {
    Route::controller(PanaderoController::class)->group(function () {
        Route::get('/panaderos', 'index')->name('panaderos');
        Route::post('/panaderos', 'guardar')->name('panaderos.guardar');
        Route::post('/panaderos/{id}', 'guardar')->whereNumber('id')->name('panaderos.actualizar');
        Route::post('/panaderos/{id}/movimiento', 'movimiento')->whereNumber('id')->name('panaderos.movimiento');
        Route::post('/panaderos/movimientos/{id}/anular', 'anularMovimiento')->whereNumber('id')->name('panaderos.movimiento.anular');
        Route::get('/panaderos/{id}/pagar', 'pagar')->whereNumber('id')->name('panaderos.pagar');
        Route::post('/panaderos/{id}/pagar', 'registrarPago')->whereNumber('id')->name('panaderos.pagar.guardar');
        Route::get('/pagos/{id}', 'verPago')->whereNumber('id')->name('pagos.ver');
        Route::post('/pagos/{id}/anular', 'anularPago')->whereNumber('id')->name('pagos.anular');
    });
    Route::controller(PanaderiaRepartoController::class)->prefix('reparto')->name('reparto')->group(function () {
        Route::get('/', 'index');
        Route::get('/clientes', 'clientes')->name('.clientes');
        Route::post('/clientes', 'crearCliente')->name('.clientes.crear');
        Route::get('/precios/{clicod}', 'precios')->whereNumber('clicod')->name('.precios');
        Route::post('/', 'salida')->name('.salida');
        Route::get('/bodegas', 'bodegas')->name('.bodegas');
        Route::get('/bodegas/{clicod}', 'cuenta')->whereNumber('clicod')->name('.cuenta');
        Route::post('/bodegas/{clicod}/cobrar', 'cobrar')->whereNumber('clicod')->name('.cobrar');
        Route::post('/cobros/{id}/anular', 'anularCobro')->whereNumber('id')->name('.cobro.anular');
        Route::get('/fijos', 'fijos')->name('.fijos');
        Route::post('/fijos', 'guardarFijo')->name('.fijos.guardar');
        Route::post('/fijos/cargar', 'cargarFijos')->name('.fijos.cargar');
        Route::post('/fijos/{id}', 'guardarFijo')->whereNumber('id')->name('.fijos.actualizar');
        Route::post('/fijos/{id}/pausar', 'quitarFijo')->whereNumber('id')->name('.fijos.pausar');
        Route::get('/{id}', 'ver')->whereNumber('id')->name('.ver');
        Route::post('/{id}/comprobante', 'comprobante')->whereNumber('id')->name('.comprobante');
        Route::post('/{id}/liquidar', 'liquidar')->whereNumber('id')->name('.liquidar');
        Route::post('/{id}/anular', 'anular')->whereNumber('id')->name('.anular');
        Route::get('/{id}/nota', 'nota')->whereNumber('id')->name('.nota');
    });
    Route::controller(PanaderiaEncargoController::class)->prefix('encargos')->name('encargos')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'crear')->name('.crear');
        Route::post('/{id}/cobrar', 'cobrar')->whereNumber('id')->name('.cobrar');
        Route::post('/{id}/estado', 'estado')->whereNumber('id')->name('.estado');
        Route::get('/{id}/whatsapp', 'whatsapp')->whereNumber('id')->name('.whatsapp');
    });
    Route::get('/reportes', [PanaderiaController::class, 'reportes'])->name('reportes');
});

// Mermas: lo que se pierde sin venderse
Route::middleware('auth')->prefix('mermas')->name('mermas.')->controller(MermaController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/productos', 'productos')->name('productos');
    Route::post('/', 'guardar')->name('guardar');
    Route::post('/{id}/anular', 'anular')->whereNumber('id')->name('anular');
});

// Recetas y food cost de los platos (Administrador)
Route::middleware('auth')->prefix('recetas')->name('recetas.')->controller(RecetaController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/rentabilidad', [RentabilidadController::class, 'index'])->name('rentabilidad');
    Route::get('/rentabilidad/excel', [RentabilidadController::class, 'excel'])->name('rentabilidad.excel');
    Route::get('/exportar/excel', [RecetaExportarController::class, 'excel'])->name('exportar.excel');
    Route::get('/exportar/pdf', [RecetaExportarController::class, 'pdf'])->name('exportar.pdf');
    Route::post('/exportar/ticket', [RecetaExportarController::class, 'ticket'])->name('exportar.ticket');
    Route::get('/exportar/ticket', [RecetaExportarController::class, 'ticketNavegador'])->name('exportar.ticket.navegador');
    Route::get('/insumos', 'insumos')->name('insumos');
    Route::post('/insumos', 'crearInsumo')->name('insumo.crear');
    Route::get('/{id}', 'editar')->whereNumber('id')->name('editar');
    Route::get('/{id}/receta', 'receta')->whereNumber('id')->name('receta');
    Route::post('/{id}', 'guardar')->whereNumber('id')->name('guardar');
});

// Estacionamiento / valet parking: operación, configuración, abonados y reporte
Route::middleware('auth')->prefix('estacionamiento')->name('estacionamiento.')->controller(EstacionamientoController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/estado', 'estado')->name('estado');
    Route::post('/entrada', 'entrada')->name('entrada');
    Route::get('/buscar', 'buscar')->name('buscar');
    Route::get('/tickets/{id}', 'detalle')->whereNumber('id')->name('detalle');
    Route::get('/tickets/{id}/imprimir', 'imprimir')->whereNumber('id')->name('imprimir');
    Route::post('/tickets/{id}/cobrar', 'cobrar')->whereNumber('id')->name('cobrar');
    Route::post('/tickets/{id}/solicitar', 'solicitar')->whereNumber('id')->name('solicitar');
    Route::post('/tickets/{id}/espacio', 'moverEspacio')->whereNumber('id')->name('espacio');
    Route::post('/tickets/{id}/anular', 'anular')->whereNumber('id')->name('anular');
    Route::post('/tarifas', 'guardarTarifa')->name('tarifa');
    Route::post('/espacios', 'generarEspacios')->name('espacios.generar');
    Route::post('/espacios/{id}', 'guardarEspacio')->whereNumber('id')->name('espacios.guardar');
    Route::post('/espacios/{id}/quitar', 'quitarEspacio')->whereNumber('id')->name('espacios.quitar');
    Route::get('/abonados', 'abonados')->name('abonados');
    Route::post('/abonados', 'venderPension')->name('abonados.vender');
    Route::post('/abonados/{id}', 'editarAbonado')->whereNumber('id')->name('abonados.editar');
    Route::get('/reporte', 'reporte')->name('reporte');
});
// Courier: envíos, guía con QR, despacho, recepción y entrega con clave; tarifas por ruta y agencias
// Transportes: venta de pasajes sobre el plano de asientos, salidas, unidades (con su plano), rutas y manifiesto
Route::middleware('auth')->prefix('transportes')->name('transportes.')->controller(TransporteController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/salidas/{id}/vender', 'vender')->whereNumber('id')->middleware('throttle:60,1')->name('vender');
    Route::get('/salidas/{id}/manifiesto', 'manifiesto')->whereNumber('id')->name('manifiesto');
    Route::get('/salidas', 'salidasIndex')->name('salidas');
    Route::post('/salidas', 'salidaGuardar')->name('salidas.guardar');
    Route::post('/salidas/{id}/estado', 'salidaEstado')->whereNumber('id')->name('salidas.estado');
    Route::get('/unidades', 'unidadesIndex')->name('unidades');
    Route::get('/unidades/plantilla/{clave}', 'plantilla')->where('clave', '[A-Z0-9_]{2,20}')->name('unidades.plantilla');
    Route::post('/unidades', 'unidadGuardar')->name('unidades.guardar');
    Route::post('/unidades/armar', 'armar')->name('unidades.armar');
    Route::get('/rutas', 'rutasIndex')->name('rutas');
    Route::post('/rutas', 'rutaGuardar')->name('rutas.guardar');
    Route::get('/salidas/{id}/estado', 'estado')->whereNumber('id')->name('estado');
    Route::post('/salidas/{id}/reservar', 'reservar')->whereNumber('id')->middleware('throttle:60,1')->name('reservar');
    Route::post('/reservas/{grupo}/cobrar', 'cobrarReserva')->where('grupo', '[A-Z0-9]{10}')->middleware('throttle:60,1')->name('reservas.cobrar');
    Route::post('/reservas/{grupo}/liberar', 'liberarReserva')->where('grupo', '[A-Z0-9]{10}')->name('reservas.liberar');
    Route::post('/pasajes/{id}/cambiar', 'cambiar')->whereNumber('id')->name('pasajes.cambiar');
    Route::get('/boleto/{grupo}', 'boleto')->where('grupo', '[A-Z0-9]{10}')->name('boleto');
    Route::get('/embarque', 'embarque')->name('embarque');
    Route::post('/embarque', 'embarcar')->middleware('throttle:120,1')->name('embarcar');
    Route::get('/reporte', 'reporte')->name('reporte');
    Route::post('/gastos', 'gastoGuardar')->name('gastos.guardar');
    Route::post('/gastos/{id}/quitar', 'gastoQuitar')->whereNumber('id')->name('gastos.quitar');
    Route::get('/configuracion', 'configuracion')->name('configuracion');
    Route::post('/configuracion', 'configuracionGuardar')->name('configuracion.guardar');
});
// Pasajes por internet (sin sesión del sistema): el pasajero con su cuenta reserva y paga por Yape, Plin…; la caja confirma
Route::prefix('pasajes')->name('pasajes.')->controller(PasajesWebController::class)->middleware('throttle:120,1,pasajes-web')->group(function () {
    Route::get('/{sucursal?}', 'index')->whereNumber('sucursal')->name('web');
    Route::get('/{sucursal}/salida/{id}', 'ver')->whereNumber(['sucursal', 'id'])->name('salida');
    Route::post('/{sucursal}/salida/{id}/reservar', 'reservar')->whereNumber(['sucursal', 'id'])->middleware('throttle:10,10,pasajes-reservar')->name('reservar');
    Route::get('/{sucursal}/documento/{doc}', 'documento')->whereNumber('sucursal')->where('doc', '\d{8}|\d{11}')->middleware('throttle:15,10,pasajes-documento')->name('documento');
    Route::get('/{sucursal}/cuenta', 'cuenta')->whereNumber('sucursal')->name('cuenta');
    Route::post('/{sucursal}/registro', 'registro')->whereNumber('sucursal')->middleware('throttle:5,10,pasajes-registro')->name('registro');
    Route::post('/{sucursal}/ingresar', 'ingresar')->whereNumber('sucursal')->middleware('throttle:10,10,pasajes-ingresar')->name('ingresar');
    Route::post('/{sucursal}/salir', 'salir')->whereNumber('sucursal')->name('salir');
    Route::get('/{sucursal}/mis-pasajes', 'mis')->whereNumber('sucursal')->name('mis');
    Route::get('/{sucursal}/boleto/{grupo}', 'boleto')->whereNumber('sucursal')->where('grupo', '[A-Z0-9]{10}')->name('boleto');
});

Route::middleware('auth')->prefix('courier')->name('courier.')->controller(CourierController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/nuevo', 'nuevo')->name('nuevo');
    Route::post('/', 'guardar')->name('guardar');
    Route::get('/documento/{doc}', 'documento')->where('doc', '[0-9]{8,11}')->middleware('throttle:30,1')->name('documento');
    Route::post('/avanzar', 'avanzar')->name('avanzar');
    Route::get('/{id}', 'ver')->whereNumber('id')->name('ver');
    Route::get('/{id}/guia', 'guia')->whereNumber('id')->name('guia');
    Route::post('/{id}/entregar', 'entregar')->whereNumber('id')->name('entregar');
    Route::post('/{id}/cobrar', 'cobrar')->whereNumber('id')->name('cobrar');
    Route::post('/{id}/anular', 'anular')->whereNumber('id')->name('anular');
    Route::get('/tarifas', 'tarifas')->name('tarifas');
    Route::post('/tarifas/general', 'guardarConfig')->name('tarifas.general');
    Route::post('/tarifas/ruta', 'guardarTarifa')->name('tarifas.ruta');
    Route::post('/tarifas/ruta/{id}/quitar', 'quitarTarifa')->whereNumber('id')->name('tarifas.quitar');
    Route::post('/agencias', 'guardarAgencia')->name('agencias.guardar');
    Route::get('/prerregistro/{codigo}', 'prerregistro')->where('codigo', '[A-Za-z0-9]{6}')->name('prerregistro');
    Route::post('/{id}/devolver', 'devolver')->whereNumber('id')->name('devolver');
    Route::post('/{id}/reclamo', 'reclamar')->whereNumber('id')->name('reclamar');
});
Route::middleware('auth')->prefix('courier')->name('courier.')->group(function () {
    Route::controller(CourierManifiestoController::class)->prefix('manifiestos')->name('manifiestos.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'crear')->name('crear');
        Route::get('/{id}', 'ver')->whereNumber('id')->name('ver');
        Route::get('/{id}/imprimir', 'imprimir')->whereNumber('id')->name('imprimir');
        Route::post('/{id}/cargar', 'cargar')->whereNumber('id')->name('cargar');
        Route::post('/{id}/quitar/{env}', 'quitar')->whereNumber(['id', 'env'])->name('quitar');
        Route::post('/{id}/despachar', 'despachar')->whereNumber('id')->name('despachar');
        Route::post('/{id}/recibir', 'recibir')->whereNumber('id')->name('recibir');
        Route::post('/{id}/anular', 'anular')->whereNumber('id')->name('anular');
    });
    Route::get('/reparto', [CourierRepartoController::class, 'index'])->name('reparto');
    Route::post('/reparto/asignar', [CourierRepartoController::class, 'asignar'])->name('reparto.asignar');
    Route::post('/reparto/liquidar', [CourierRepartoController::class, 'liquidar'])->name('reparto.liquidar');
    Route::get('/reportes', [CourierReporteController::class, 'index'])->name('reportes');
    Route::post('/aliados/{age}/liquidar', [CourierReporteController::class, 'liquidarAliado'])->whereNumber('age')->name('aliados.liquidar');
    Route::controller(CourierCreditoController::class)->prefix('creditos')->name('creditos.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'guardar')->name('guardar');
        Route::get('/{clicod}', 'cuenta')->whereNumber('clicod')->name('cuenta');
        Route::post('/{clicod}/facturar', 'facturar')->whereNumber('clicod')->name('facturar');
    });
    Route::get('/reclamos', [CourierReclamoController::class, 'index'])->name('reclamos');
    Route::post('/reclamos/{id}', [CourierReclamoController::class, 'responder'])->whereNumber('id')->name('reclamos.responder');
});
// El motorizado del courier entra con su enlace personal (sin sesión)
Route::prefix('courier/repartidor/{token}')->where(['token' => '[A-Za-z0-9]{32}'])->name('courier.repartidor')->controller(CourierRepartoController::class)->group(function () {
    Route::get('/', 'ruta')->middleware('throttle:60,1,courier-repartidor')->name('');
    Route::post('/{id}/entregar', 'entregar')->whereNumber('id')->middleware('throttle:30,1,courier-repartidor-accion')->name('.entregar');
    Route::post('/{id}/no-entregado', 'noEntregado')->whereNumber('id')->middleware('throttle:30,1,courier-repartidor-accion')->name('.no');
});
// El cliente sigue su envío con su número de guía o el QR, cotiza, se pre-registra o reclama (sin sesión)
Route::get('/rastreo', [RastreoController::class, 'index'])->middleware('throttle:60,1,rastreo')->name('rastreo');
Route::get('/rastreo/{codigo}', [RastreoController::class, 'ver'])->where('codigo', '[A-Za-z0-9]{10}')->middleware('throttle:60,1,rastreo')->name('rastreo.ver');
Route::post('/rastreo/{codigo}/telegram', [RastreoController::class, 'telegram'])->where('codigo', '[A-Za-z0-9]{10}')->middleware('throttle:10,10,rastreo-telegram')->name('rastreo.telegram');
Route::get('/rastreo/{codigo}/telegram', [RastreoController::class, 'telegramListo'])->where('codigo', '[A-Za-z0-9]{10}')->middleware('throttle:30,10,rastreo-telegram-listo')->name('rastreo.telegram.listo');
Route::get('/rastreo/{codigo}/reclamo', [CourierWebController::class, 'reclamo'])->where('codigo', '[A-Za-z0-9]{10}')->middleware('throttle:30,1,rastreo')->name('rastreo.reclamo');
Route::post('/rastreo/{codigo}/reclamo', [CourierWebController::class, 'reclamar'])->where('codigo', '[A-Za-z0-9]{10}')->middleware('throttle:6,10,courier-reclamo')->name('rastreo.reclamar');
Route::get('/envios', [CourierWebController::class, 'index'])->middleware('throttle:60,1,courier-web')->name('envios.web');
Route::post('/envios/cotizar', [CourierWebController::class, 'cotizar'])->middleware('throttle:30,1,courier-cotizar')->name('envios.cotizar');
Route::post('/envios/prerregistro', [CourierWebController::class, 'prerregistrar'])->middleware('throttle:5,10,courier-prerregistro')->name('envios.prerregistrar');

// El cliente escanea el QR de su ticket: ve su tiempo y pide su auto (sin sesión)
Route::get('/valet/{codigo}', [EstacionamientoController::class, 'publico'])->where('codigo', '[A-Za-z0-9]{10}')->middleware('throttle:60,1')->name('valet.ver');
Route::post('/valet/{codigo}', [EstacionamientoController::class, 'pedir'])->where('codigo', '[A-Za-z0-9]{10}')->middleware('throttle:10,1')->name('valet.pedir');

// Delivery: el motorizado entra con su enlace personal y el cliente sigue su pedido con el código que le llega por WhatsApp (sin sesión)
Route::prefix('repartidor/{token}')->where(['token' => '[A-Za-z0-9]{32}'])->name('repartidor.')->controller(RepartidorController::class)->group(function () {
    Route::get('/', 'index')->middleware('throttle:60,1,repartidor')->name('index');
    Route::get('/pedidos', 'pedidos')->middleware('throttle:60,1,repartidor-pedidos')->name('pedidos');
    Route::post('/estado', 'cambiarEstado')->middleware('throttle:30,1,repartidor-estado')->name('estado');
    Route::post('/posicion', 'posicion')->middleware('throttle:30,1,repartidor-posicion')->name('posicion');
});
Route::get('/pedido/{token}', [SeguimientoController::class, 'index'])->where('token', '[A-Za-z0-9]{10}')->middleware('throttle:60,1,seguimiento')->name('pedido.seguimiento');
Route::get('/pedido/{token}/estado', [SeguimientoController::class, 'estado'])->where('token', '[A-Za-z0-9]{10}')->middleware('throttle:60,1,seguimiento-estado')->name('pedido.seguimiento.estado');

// Carta digital con QR: configuración (Administrador) y la carta pública que ven los clientes (sin sesión)
Route::middleware('auth')->prefix('carta')->name('carta.')->controller(CartaController::class)->group(function () {
    Route::get('/configuracion', 'configuracion')->name('config');
    Route::post('/configuracion', 'guardar')->name('guardar');
    Route::get('/imprimir', 'imprimir')->name('imprimir');
});
Route::get('/carta/{sucursal?}', [CartaController::class, 'ver'])->whereNumber('sucursal')->middleware('throttle:120,1')->name('carta.ver');
Route::post('/carta/{sucursal}/envio', [CartaController::class, 'envio'])->whereNumber('sucursal')->middleware('throttle:30,1,carta-envio')->name('carta.envio');
Route::post('/carta/{sucursal}/pedido', [CartaController::class, 'pedir'])->whereNumber('sucursal')->middleware('throttle:10,10,carta-pedido')->name('carta.pedir');
// Desde el QR de la mesa: pedir, llamar al mozo o pedir la cuenta, y ver si el mozo ya lo atendió
Route::get('/carta/{sucursal}/mesa/{mesa}/consumo', [CartaController::class, 'consumoMesa'])->whereNumber(['sucursal', 'mesa'])->middleware('throttle:30,1,carta-consumo')->name('carta.consumo');
Route::post('/carta/{sucursal}/mesa/{mesa}', [CartaController::class, 'solicitarMesa'])->whereNumber(['sucursal', 'mesa'])->middleware('throttle:12,5,carta-mesa')->name('carta.mesa');
Route::get('/carta/{sucursal}/solicitud/{token}', [CartaController::class, 'estadoSolicitud'])->whereNumber('sucursal')->where('token', '[A-Za-z0-9]{32}')
    ->middleware('throttle:60,1,carta-solicitud')->name('carta.solicitud');

// Encuesta de satisfacción: el cliente la abre con el QR de su ticket (sin sesión)
Route::get('/encuesta/{codigo}', [EncuestaController::class, 'ver'])->where('codigo', 'P?\d+-[a-f0-9]{10}')->middleware('throttle:60,1,encuesta')->name('encuesta.ver');
Route::post('/encuesta/{codigo}', [EncuestaController::class, 'responder'])->where('codigo', 'P?\d+-[a-f0-9]{10}')->middleware('throttle:10,1,encuesta-responder')->name('encuesta.responder');

// Tienda virtual pública de la empresa: {subdominio}/tiendavirtual (sin sesión del sistema)
Route::prefix('tiendavirtual')->name('tienda.')->controller(TiendaController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/ingresar', 'login')->name('login');
    Route::post('/ingresar', 'entrar')->middleware('throttle:20,1')->name('entrar');
    Route::get('/registro', 'registro')->name('registro');
    Route::post('/registro', 'registrar')->middleware('throttle:10,1')->name('registrar');
    Route::post('/salir', 'salir')->name('salir');
    Route::get('/mi-cuenta', 'cuenta')->name('cuenta');
    Route::post('/mi-cuenta/clave', 'cambiarClave')->name('clave');
    Route::post('/pedido', 'pedido')->middleware('throttle:20,1')->name('pedido');
});

Route::middleware('auth')->group(function () {
    Route::get('/tienda/configuracion', [TiendaConfigController::class, 'edit'])->name('tienda.config');
    Route::post('/tienda/configuracion', [TiendaConfigController::class, 'update'])->name('tienda.config.guardar');
});

Route::middleware('auth')->group(function () {
    // Asistencia: kiosko de marcación
    Route::get('/asistencia', [AsistenciaController::class, 'kiosko'])->name('asistencia.kiosko');
    Route::get('/asistencia/estado', [AsistenciaController::class, 'estado'])->name('asistencia.estado');
    Route::post('/asistencia/lector', [AsistenciaController::class, 'marcarLector'])->name('asistencia.lector');
    Route::post('/asistencia/cara', [AsistenciaController::class, 'marcarCara'])->middleware('throttle:60,1')->name('asistencia.cara');
    Route::get('/asistencia/qr/{emp}', [AsistenciaController::class, 'qr'])->whereNumber('emp')->name('asistencia.qr');
    Route::post('/asistencia/autorizar', [AsistenciaController::class, 'autorizar'])->name('asistencia.autorizar');

    // Asistencia: administración y reportes
    Route::get('/asistencia/turnos', [AsistenciaAdminController::class, 'turnos'])->name('asistencia.turnos');
    Route::post('/asistencia/turnos', [AsistenciaAdminController::class, 'turnoGuardar'])->name('asistencia.turnos.guardar');
    Route::put('/asistencia/turnos/{id}', [AsistenciaAdminController::class, 'turnoActualizar'])->whereNumber('id')->name('asistencia.turnos.actualizar');
    Route::delete('/asistencia/turnos/{id}', [AsistenciaAdminController::class, 'turnoEliminar'])->whereNumber('id')->name('asistencia.turnos.eliminar');
    Route::get('/asistencia/matriz', [AsistenciaAdminController::class, 'matriz'])->name('asistencia.matriz');
    Route::post('/asistencia/matriz', [AsistenciaAdminController::class, 'matrizGuardar'])->name('asistencia.matriz.guardar');
    Route::post('/asistencia/matriz/copiar', [AsistenciaAdminController::class, 'matrizCopiar'])->name('asistencia.matriz.copiar');
    Route::get('/asistencia/motivos', [AsistenciaAdminController::class, 'motivos'])->name('asistencia.motivos');
    Route::post('/asistencia/motivos/{id?}', [AsistenciaAdminController::class, 'motivoGuardar'])->whereNumber('id')->name('asistencia.motivos.guardar');
    Route::delete('/asistencia/motivos/{id}', [AsistenciaAdminController::class, 'motivoEliminar'])->whereNumber('id')->name('asistencia.motivos.eliminar');
    Route::get('/asistencia/configuracion', [AsistenciaAdminController::class, 'configuracion'])->name('asistencia.configuracion');
    Route::post('/asistencia/configuracion/ip', [AsistenciaAdminController::class, 'configuracionIp'])->name('asistencia.configuracion.ip');
    Route::post('/asistencia/feriados', [AsistenciaAdminController::class, 'feriadoGuardar'])->name('asistencia.feriados.guardar');
    Route::delete('/asistencia/feriados/{id}', [AsistenciaAdminController::class, 'feriadoEliminar'])->whereNumber('id')->name('asistencia.feriados.eliminar');
    Route::get('/asistencia/tareo', [AsistenciaAdminController::class, 'tareo'])->name('asistencia.tareo');
    Route::get('/asistencia/jornadas', [AsistenciaAdminController::class, 'jornadas'])->name('asistencia.jornadas');
});

Route::middleware('auth')->group(function () {
    // Gastos (servicios, alquiler, honorarios…) e importación desde el SIRE
    Route::get('/gastos', [GastoController::class, 'index'])->name('gastos.index');
    Route::get('/gastos/reporte', [GastoController::class, 'reporte'])->name('gastos.reporte');
    Route::post('/gastos/{id?}', [GastoController::class, 'guardar'])->whereNumber('id')->name('gastos.guardar');
    Route::post('/gastos/{id}/anular', [GastoController::class, 'anular'])->whereNumber('id')->name('gastos.anular');
    Route::post('/gastos/{id}/consultar-sunat', [GastoController::class, 'consultarSunat'])->whereNumber('id')->middleware('throttle:30,1')->name('gastos.consultar_sunat');
    Route::post('/gastos/categorias/{id?}', [GastoController::class, 'categoriaGuardar'])->whereNumber('id')->name('gastos.categoria');
    Route::get('/gastos/sire', [GastoController::class, 'sire'])->name('gastos.sire');
    Route::post('/gastos/sire', [GastoController::class, 'sireImportar'])->name('gastos.sire.importar');

    // Planilla y boletas de pago
    Route::get('/planilla', [PlanillaController::class, 'index'])->name('planilla.index');
    Route::get('/planilla/costo-laboral', [PlanillaController::class, 'costoLaboral'])->name('planilla.costo_laboral');
    Route::post('/planilla/generar', [PlanillaController::class, 'generar'])->name('planilla.generar');
    Route::post('/planilla/fila/{id}', [PlanillaController::class, 'fila'])->whereNumber('id')->name('planilla.fila');
    Route::delete('/planilla/fila/{id}', [PlanillaController::class, 'quitar'])->whereNumber('id')->name('planilla.quitar');
    Route::post('/planilla/{id}/asistencia', [PlanillaController::class, 'traerAsistencia'])->whereNumber('id')->name('planilla.asistencia');
    Route::post('/planilla/{id}/consumos', [PlanillaController::class, 'traerConsumos'])->whereNumber('id')->name('planilla.consumos');
    Route::post('/planilla/{id}/cerrar', [PlanillaController::class, 'cerrar'])->whereNumber('id')->name('planilla.cerrar');
    Route::post('/planilla/{id}/reabrir', [PlanillaController::class, 'reabrir'])->whereNumber('id')->name('planilla.reabrir');
    Route::get('/planilla/{id}/boletas', [PlanillaController::class, 'boletas'])->whereNumber('id')->name('planilla.boletas');
    Route::get('/planilla/trabajadores', [PlanillaController::class, 'trabajadores'])->name('planilla.trabajadores');
    Route::post('/planilla/trabajadores/{emp}', [PlanillaController::class, 'trabajadorGuardar'])->whereNumber('emp')->name('planilla.trabajador');
    Route::get('/planilla/parametros', [PlanillaController::class, 'parametros'])->name('planilla.parametros');
    Route::post('/planilla/parametros', [PlanillaController::class, 'parametrosGuardar'])->name('planilla.parametros.guardar');

    // Contactos: clientes y proveedores
    Route::get('/contactos/sunat/{doc}', [ContactoController::class, 'sunat'])->name('contactos.sunat');
    Route::get('/{tipo}', [ContactoController::class, 'index'])->whereIn('tipo', ['clientes', 'proveedores'])->name('contactos.index');
    Route::post('/{tipo}/{id?}', [ContactoController::class, 'guardar'])->whereIn('tipo', ['clientes', 'proveedores'])->whereNumber('id')->name('contactos.guardar');
    Route::delete('/{tipo}/{id}', [ContactoController::class, 'eliminar'])->whereIn('tipo', ['clientes', 'proveedores'])->whereNumber('id')->name('contactos.eliminar');
    Route::get('/{tipo}/{id}/historial', [ContactoController::class, 'historial'])->whereIn('tipo', ['clientes', 'proveedores'])->whereNumber('id')->name('contactos.historial');

    // Reportes de ventas y compras (pantalla, Excel y PDF)
    Route::get('/reportes', [ReporteController::class, 'index'])->name('reportes.index');
    Route::post('/reportes/rentabilidad/completar-costos', [ReporteController::class, 'completarCostos'])->name('reportes.completar_costos');
    Route::get('/reportes/{clave}', [ReporteController::class, 'ver'])->name('reportes.ver');

    // Resumen tributario
    Route::get('/tributos', [TributoController::class, 'index'])->name('tributos.index');
    Route::post('/tributos/configuracion', [TributoController::class, 'config'])->name('tributos.config');
});

// Contabilidad (solo Administrador)
Route::middleware('auth')->prefix('contabilidad')->name('contabilidad.')->group(function () {
    Route::get('/plan', [ContabilidadController::class, 'plan'])->name('plan');
    Route::get('/plan/excel', [ContabilidadController::class, 'planExcel'])->name('plan.excel');
    Route::post('/plan/importar', [ContabilidadController::class, 'planImportar'])->middleware('throttle:10,1')->name('plan.importar');
    Route::post('/plan', [ContabilidadController::class, 'cuentaGuardar'])->name('cuenta.guardar');
    Route::delete('/plan/{id}', [ContabilidadController::class, 'cuentaEliminar'])->whereNumber('id')->name('cuenta.eliminar');
    Route::post('/configuracion', [ContabilidadController::class, 'configGuardar'])->name('config');
    Route::get('/centralizar/{tipo}', [ContabilidadController::class, 'centralizar'])->whereIn('tipo', ['ventas', 'compras'])->name('centralizar');
    Route::post('/centralizar/{tipo}', [ContabilidadController::class, 'centralizarEjecutar'])->whereIn('tipo', ['ventas', 'compras'])->name('centralizar.ejecutar');
    Route::get('/diario', [ContabilidadController::class, 'diario'])->name('diario');
    // Libros electrónicos para el PLE de SUNAT: Diario (5.1), su plan contable (5.3) y Mayor (6.1), en un ZIP
    Route::get('/ple', [ContabilidadController::class, 'ple'])->name('ple');
    Route::post('/asientos/{id?}', [ContabilidadController::class, 'asientoGuardar'])->whereNumber('id')->name('asiento.guardar');
    Route::delete('/asientos/{id}', [ContabilidadController::class, 'asientoEliminar'])->whereNumber('id')->name('asiento.eliminar');
    Route::post('/periodo', [ContabilidadController::class, 'periodoEstado'])->name('periodo');
    Route::get('/mayor', [ContabilidadController::class, 'mayor'])->name('mayor');
    Route::get('/balance', [ContabilidadController::class, 'balance'])->name('balance');
    Route::get('/estados', [ContabilidadController::class, 'estados'])->name('estados');
    // Registro de ventas y compras contable (solo montos): cada comprobante genera su asiento
    Route::get('/registro/{tipo}', [ContabilidadRegistroController::class, 'index'])->whereIn('tipo', ['ventas', 'compras'])->name('registro');
    Route::get('/registro/{tipo}/documento/{doc}', [ContabilidadRegistroController::class, 'documento'])->whereIn('tipo', ['ventas', 'compras'])
        ->where('doc', '\d{8}|\d{11}')->middleware('throttle:30,1')->name('registro.documento');
    Route::post('/registro/{tipo}/{id?}', [ContabilidadRegistroController::class, 'guardar'])->whereIn('tipo', ['ventas', 'compras'])->whereNumber('id')->name('registro.guardar');
    Route::delete('/registro/{tipo}/{id}', [ContabilidadRegistroController::class, 'eliminar'])->whereIn('tipo', ['ventas', 'compras'])->whereNumber('id')->name('registro.eliminar');
});

Route::middleware('auth')->group(function () {
    // Almacén: almacenes, inventarios (conteo físico / saldo inicial) y transferencias entre almacenes
    Route::get('/almacenes', [AlmacenController::class, 'index'])->name('almacenes.index');
    Route::post('/almacenes', [AlmacenController::class, 'store'])->name('almacenes.store');
    Route::put('/almacenes/{id}', [AlmacenController::class, 'update'])->whereNumber('id')->name('almacenes.update');
    Route::post('/almacenes/{id}/predeterminado', [AlmacenController::class, 'predeterminado'])->whereNumber('id')->name('almacenes.predeterminado');
    Route::delete('/almacenes/{id}', [AlmacenController::class, 'destroy'])->whereNumber('id')->name('almacenes.destroy');

    Route::get('/inventarios', [InventarioController::class, 'index'])->name('inventarios.index');
    Route::get('/inventarios/nuevo', [InventarioController::class, 'create'])->name('inventarios.create');
    Route::post('/inventarios', [InventarioController::class, 'store'])->name('inventarios.store');
    Route::get('/inventarios/plantilla', [InventarioController::class, 'plantilla'])->name('inventarios.plantilla');
    Route::post('/inventarios/leer-excel', [InventarioController::class, 'leerExcel'])->name('inventarios.leer_excel');
    Route::get('/inventarios/{id}', [InventarioController::class, 'show'])->whereNumber('id')->name('inventarios.show');
    Route::get('/inventarios/{id}/excel', [InventarioController::class, 'exportar'])->whereNumber('id')->name('inventarios.exportar');

    Route::get('/transferencias', [TransferenciaController::class, 'index'])->name('transferencias.index');
    Route::get('/transferencias/nueva', [TransferenciaController::class, 'create'])->name('transferencias.create');
    Route::post('/transferencias', [TransferenciaController::class, 'store'])->name('transferencias.store');
    Route::get('/transferencias/{id}', [TransferenciaController::class, 'show'])->whereNumber('id')->name('transferencias.show');
    Route::post('/transferencias/{id}/anular', [TransferenciaController::class, 'anular'])->whereNumber('id')->name('transferencias.anular');
    Route::post('/transferencias/{id}/recibir', [TransferenciaController::class, 'recibir'])->whereNumber('id')->name('transferencias.recibir');

    // Productos en Excel (antes del resource para que no choquen con productos/{producto})
    Route::get('/productos/exportar', [ProductoController::class, 'exportar'])->name('productos.exportar');
    Route::get('/productos/plantilla', [ProductoController::class, 'plantilla'])->name('productos.plantilla');
    Route::post('/productos/importar', [ProductoController::class, 'importar'])->name('productos.importar');
    // Crear productos hablando (IA): nombre, precio, stock inicial y presentaciones
    Route::post('/productos/voz/interpretar', [ProductoVozController::class, 'interpretar'])->middleware('throttle:30,1')->name('productos.voz.interpretar');
    Route::post('/productos/foto/leer', [ProductoVozController::class, 'foto'])->middleware('throttle:30,1')->name('productos.foto.leer');
    Route::post('/productos/voz/crear', [ProductoVozController::class, 'crear'])->middleware('throttle:30,1')->name('productos.voz.crear');
    Route::post('/productos/carta/leer', [CartaFotoController::class, 'leer'])->middleware('throttle:30,1')->name('productos.carta.leer');
    Route::post('/productos/carta/crear', [CartaFotoController::class, 'crear'])->middleware('throttle:10,1')->name('productos.carta.crear');
    // Etiquetas con código de barras (ticketera, impresora de etiquetas o PDF)
    // Precios por costo: lo que subió de costo en las compras y ahora gana menos, con el precio que mantiene su ganancia
    Route::get('/productos/precios-costo', [PreciosCostoController::class, 'index'])->name('productos.precios_costo');
    Route::post('/productos/precios-costo', [PreciosCostoController::class, 'guardar'])->name('productos.precios_costo.guardar');
    Route::get('/productos/etiquetas', [ProductoEtiquetaController::class, 'index'])->name('productos.etiquetas');
    Route::get('/productos/etiquetas/buscar', [ProductoEtiquetaController::class, 'buscar'])->name('productos.etiquetas.buscar');
    Route::post('/productos/etiquetas', [ProductoEtiquetaController::class, 'imprimir'])->middleware('throttle:30,1')->name('productos.etiquetas.imprimir');

    Route::resource('productos', ProductoController::class)->except('show');
    Route::resource('categorias', CategoriaController::class)->except('show');
    Route::get('mesas/plano', [PlanoMesasController::class, 'index'])->name('mesas.plano');
    Route::post('mesas/plano/{piso}', [PlanoMesasController::class, 'guardar'])->whereNumber('piso')->name('mesas.plano.guardar');
    Route::post('mesas/lote', [MesaController::class, 'lote'])->name('mesas.lote');
    Route::resource('mesas', MesaController::class)->except('show');
    Route::resource('pisos', PisoController::class)->except('show');
    Route::resource('mediospagos', MedioPagoController::class)->except('show')->parameters(['mediospagos' => 'medioPago']);
    Route::get('/usuarios/dni/{dni}', [UsuarioController::class, 'consultarDni'])->where('dni', '\d{8}')->middleware('throttle:20,1')->name('usuarios.dni');
    // Lo que los trabajadores consumen al crédito y se les descuenta de su pago
    Route::get('/usuarios/consumos', [ConsumoTrabajadorController::class, 'index'])->name('usuarios.consumos');
    Route::get('/usuarios/consumos/{empId}', [ConsumoTrabajadorController::class, 'detalle'])->whereNumber('empId')->name('usuarios.consumos.detalle');
    Route::post('/usuarios/consumos/{empId}/descontar', [ConsumoTrabajadorController::class, 'descontar'])->whereNumber('empId')->name('usuarios.consumos.descontar');
    Route::post('/usuarios/consumos/descuentos/{id}/anular', [ConsumoTrabajadorController::class, 'anular'])->whereNumber('id')->name('usuarios.consumos.anular');
    Route::resource('usuarios', UsuarioController::class)->except('show');
});

Route::get('/home', function () {
    return redirect()->route(auth()->user()->rutaInicio());
})->middleware('auth')->name('home.usuario');

Route::middleware('auth')->group(function () {
    Route::get('/empresas', [EmpresaController::class, 'index'])->name('empresas.index');
    Route::get('/empresa/{id}/editar', [EmpresaController::class, 'edit'])->name('empresas.edit');
    Route::patch('/empresa/{id}/update', [EmpresaController::class, 'update'])->name('empresas.update');
    // Su contrato de servicio con TUSHPA: el PDF y los documentos que subió (Editar empresa → Contrato)
    Route::get('/empresa/contrato/pdf', [MiContratoController::class, 'pdf'])->name('mi_contrato.pdf');
    Route::get('/empresa/contrato/{campo}', [MiContratoController::class, 'archivo'])->whereIn('campo', ['dni_frente', 'dni_reverso', 'firma', 'escaneado'])->name('mi_contrato.archivo');
});

// Registro inicial: público solo mientras no exista ninguna empresa (ver EmpresaController::puedeRegistrar)
Route::get('/config', [EmpresaController::class, 'crearempresa'])->name('empresa.config');
Route::post('/config', [EmpresaController::class, 'store'])->name('empresa.store');
Route::get('/api/ruc/{ruc}', [EmpresaController::class, 'consultaRucSunat'])->middleware('throttle:30,1')->name('api.ruc');

// Route::get('/config', [EmpresaController::class, 'crearempresa'])->name('empresa.config');
// Route::post('/config', [EmpresaController::class, 'store'])->name('empresa.store');
// Route::get('/api/ruc/{ruc}', [EmpresaController::class, 'consultaRucSunat']);

Route::get('/inicio', [InicioController::class, 'index'])
    ->middleware(['auth'])
    ->name('inicio');

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth'])
    ->name('dashboard');

// Línea de tiempo: qué hizo cada usuario en el día (solo el administrador)
Route::get('/actividad', [LineaTiempoController::class, 'index'])
    ->middleware(['auth'])
    ->name('actividad.index');

// Guía de primeros pasos (empresa nueva) y bienvenida (usuario nuevo)
Route::post('/primeros-pasos/ocultar', [PrimerosPasosController::class, 'ocultar'])->middleware(['auth'])->name('primeros-pasos.ocultar');
Route::post('/primeros-pasos/bienvenida', [PrimerosPasosController::class, 'bienvenida'])->middleware(['auth'])->name('primeros-pasos.bienvenida');

// Seguridad: equipos y sesiones de cada usuario (solo el administrador)
Route::get('/seguridad/equipos', [SeguridadController::class, 'index'])->middleware(['auth'])->name('seguridad.equipos');
Route::post('/seguridad/equipos/{id}', [SeguridadController::class, 'accion'])->whereNumber('id')->middleware(['auth', 'throttle:30,1'])->name('seguridad.equipos.accion');

// Bitácora de cambios: quién cambió qué y qué había antes (solo el administrador; solo se ve y se exporta)
Route::get('/bitacora', [BitacoraController::class, 'index'])
    ->middleware(['auth'])
    ->name('bitacora.index');
Route::get('/bitacora/exportar', [BitacoraController::class, 'exportar'])
    ->middleware(['auth', 'throttle:10,1'])
    ->name('bitacora.exportar');

// Panel del dueño: cómo va el negocio, horas pico, ranking del equipo, alertas y resumen del día por WhatsApp
Route::middleware('auth')->prefix('panel-dueno')->name('dueno.')->controller(PanelDuenoController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/resumen-dia', 'resumenDia')->name('resumen_dia');
    Route::get('/revisa-esto', 'revisa')->name('revisa');
    Route::post('/configuracion', 'configuracion')->name('configuracion');
    // Resumen del día y deudas de clientes por Telegram (el bot de los recordatorios, gratis)
    Route::post('/telegram/verificar', 'telegramVerificar')->middleware('throttle:60,1')->name('telegram.verificar');
    Route::post('/telegram/{usuario}/enlace', 'telegramEnlace')->whereNumber('usuario')->name('telegram.enlace');
    Route::post('/telegram/{usuario}/recibir', 'telegramRecibir')->whereNumber('usuario')->name('telegram.recibir');
    Route::post('/telegram/{usuario}/probar', 'telegramProbar')->whereNumber('usuario')->middleware('throttle:10,1')->name('telegram.probar');
    Route::post('/telegram/{usuario}/quitar', 'telegramQuitar')->whereNumber('usuario')->name('telegram.quitar');
});

// Modo soporte ("Ver como el cliente" desde el panel): enlace de un solo uso para entrar y el botón para salir
Route::get('/soporte/entrar/{token}', [ModoSoporteController::class, 'entrar'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:20,1')->name('soporte.entrar');
Route::post('/soporte/salir', [ModoSoporteController::class, 'salir'])->name('soporte.salir');

require __DIR__.'/auth.php';
