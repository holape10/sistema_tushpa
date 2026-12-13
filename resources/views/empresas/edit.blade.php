@extends('layouts.app')
@section('title', 'Editar empresa')
@section('content')
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    @include('empresas.partials.alert')

    @php
        $input = 'block w-full mt-1 rounded-xl border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500';
        $secciones = ['datos' => ['Datos', 'fa-building'], 'logo' => ['Logo', 'fa-image'], 'qr' => ['QR de pago', 'fa-qrcode'], 'sunat' => ['SUNAT', 'fa-file-code'],
                      'bancos' => ['Cuentas bancarias', 'fa-building-columns'], 'sire' => ['SIRE / API', 'fa-book'], 'certificado' => ['Certificado', 'fa-key']]
            + (\App\Support\MenuNegocio::disponible() ? ['menu' => ['Menú', 'fa-bars']] : [])
            + ($contrato ? ['contrato' => ['Contrato', 'fa-file-signature']] : []);
        $sireListo = \App\Support\Sunat\Sire::configurado($empresa);
        $logo = $empresa->LogEmpresa && is_file(public_path($empresa->LogEmpresa)) ? $empresa->LogEmpresa : null;
        $qrPago = \App\Support\QrPago::de((string) $empresa->IdEmpresa);
        $qrPrecuenta = \App\Support\QrPago::de((string) $empresa->IdEmpresa, \App\Support\QrPago::PRECUENTA);
        $venceCert = ($fechaVenceCert = \App\Support\Sunat\Certificado::venceParaCliente($empresa->fec_fin_cer, (string) $empresa->IdEmpresa)) ? \Carbon\Carbon::parse($fechaVenceCert) : null;
        $ojo = fn ($id) => '<button type="button" onclick="verClave(\''.$id.'\', this)" class="absolute right-2 top-1/2 -translate-y-1/2 mt-0.5 text-gray-400 hover:text-gray-600"><i class="fas fa-eye"></i></button>';
    @endphp

    @if ($errors->any())
        <div class="max-w-6xl mx-auto mb-4 rounded-xl bg-red-50 border border-red-200 text-red-700 px-4 py-3 text-sm">
            <ul class="list-disc list-inside space-y-1">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <form action="{{ route('empresas.update', $empresa->IdEmpresa) }}" method="POST" enctype="multipart/form-data" class="max-w-6xl mx-auto pb-24">
        @csrf @method('PATCH')

        {{-- Encabezado --}}
        <div class="rounded-2xl bg-gradient-to-r from-indigo-700 via-indigo-600 to-blue-600 text-white p-5 sm:p-6 mb-5 shadow-sm relative isolate overflow-hidden">
            <x-kene-adorno patron="meandro" />
            <div class="flex flex-col sm:flex-row sm:items-center gap-4">
                <div class="w-14 h-14 rounded-2xl bg-white flex items-center justify-center shrink-0 overflow-hidden">
                    @if ($logo)<img src="{{ asset($logo) }}" alt="" class="w-full h-full object-contain p-1">@else<i class="fas fa-building text-2xl text-indigo-600"></i>@endif
                </div>
                <div class="min-w-0 flex-1">
                    <p class="text-xs uppercase tracking-wider text-indigo-200">Empresa · RUC {{ $empresa->IdEmpresa }}</p>
                    <h2 class="text-xl sm:text-2xl font-extrabold truncate">{{ $empresa->NomEmpresa }}</h2>
                    <p class="text-sm text-indigo-100 truncate"><i class="fas fa-location-dot mr-1"></i>{{ $empresa->DirEmpresa }}</p>
                </div>
                <span class="self-start sm:self-center px-3 py-1 rounded-full text-xs font-bold {{ $empresa->produccion == '1' ? 'bg-emerald-400 text-emerald-950' : 'bg-amber-300 text-amber-950' }}">
                    SUNAT {{ $empresa->produccion == '1' ? 'PRODUCCIÓN' : 'BETA (pruebas)' }}</span>
            </div>
        </div>

        <div class="lg:grid lg:grid-cols-[200px_1fr] gap-6">
            {{-- Índice de secciones --}}
            <nav class="mb-4 lg:mb-0">
                <div class="flex lg:flex-col gap-1 overflow-x-auto lg:sticky lg:top-4 bg-white lg:bg-transparent rounded-2xl p-1 shadow-sm lg:shadow-none">
                    @foreach ($secciones as $id => [$nombre, $icono])
                        <a href="#{{ $id }}" class="flex items-center gap-2 px-3 py-2 rounded-xl text-sm font-semibold text-gray-600 hover:bg-indigo-50 hover:text-indigo-700 whitespace-nowrap">
                            <i class="fas {{ $icono }} w-4 text-center"></i>{{ $nombre }}</a>
                    @endforeach
                    <a href="{{ route('sucursales.index') }}" class="flex items-center gap-2 px-3 py-2 rounded-xl text-sm font-semibold text-indigo-600 hover:bg-indigo-50 whitespace-nowrap">
                        <i class="fas fa-store w-4 text-center"></i>Sucursales →</a>
                </div>
            </nav>

            <div class="space-y-5 min-w-0">
                {{-- Datos --}}
                <section id="datos" class="bg-white rounded-2xl shadow-sm scroll-mt-4">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center"><i class="fas fa-building"></i></span>
                        <div><h3 class="font-bold text-gray-800">Datos de la empresa</h3><p class="text-xs text-gray-400">Como figura en SUNAT.</p></div>
                    </header>
                    <div class="grid sm:grid-cols-6 gap-4 p-5">
                        <label class="text-sm font-medium text-gray-600 sm:col-span-2">RUC
                            <input value="{{ $empresa->IdEmpresa }}" readonly class="{{ $input }} bg-gray-100 text-gray-500 font-mono font-bold cursor-not-allowed"></label>
                        <label class="text-sm font-medium text-gray-600 sm:col-span-4">Razón social <span class="text-red-500">*</span>
                            <input name="nomEmpresa" value="{{ old('nomEmpresa', $empresa->NomEmpresa) }}" required maxlength="255" class="{{ $input }}"></label>
                        <label class="text-sm font-medium text-gray-600 sm:col-span-6">Dirección fiscal <span class="text-red-500">*</span>
                            <input name="dirEmpresa" value="{{ old('dirEmpresa', $empresa->DirEmpresa) }}" required maxlength="255" class="{{ $input }}"></label>
                    </div>
                </section>

                {{-- Logo --}}
                <section id="logo" class="bg-white rounded-2xl shadow-sm scroll-mt-4" x-data="{ vista: @js($logo ? asset($logo) : null) }">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-pink-50 text-pink-600 flex items-center justify-center"><i class="fas fa-image"></i></span>
                        <div><h3 class="font-bold text-gray-800">Logo de la empresa</h3>
                            <p class="text-xs text-gray-400">Súbelo a color: sale en el PDF A4, la foto para redes, tickets, la carta y la tienda. Las sucursales con logo propio lo usan en sus tickets
                                (<a href="{{ route('sucursales.index') }}" class="text-indigo-600 font-semibold">Sucursales → Editar</a>).</p></div>
                    </header>
                    <div class="p-5 flex flex-col sm:flex-row gap-5 sm:items-center">
                        <div class="w-32 h-32 shrink-0 rounded-2xl bg-gray-50 ring-1 ring-gray-200 flex items-center justify-center overflow-hidden">
                            <template x-if="vista"><img :src="vista" alt="" class="w-full h-full object-contain p-2"></template>
                            <template x-if="!vista"><span class="text-xs text-gray-400 text-center px-2">Sin logo</span></template>
                        </div>
                        <div class="flex-1 space-y-2">
                            <input type="file" name="logologin" accept="image/png,image/jpeg,image/webp"
                                   @change="vista = $event.target.files[0] ? URL.createObjectURL($event.target.files[0]) : vista"
                                   class="block w-full text-sm text-gray-600 file:mr-3 file:rounded-xl file:border-0 file:bg-indigo-50 file:px-4 file:py-2 file:font-semibold file:text-indigo-700 hover:file:bg-indigo-100">
                            <p class="text-xs text-gray-400">PNG, JPG o WebP de hasta 2 MB. Mejor con fondo blanco o transparente y en blanco y negro para la ticketera.</p>
                            @if ($logo)
                                <label class="inline-flex items-center gap-2 text-sm text-red-600 cursor-pointer">
                                    <input type="checkbox" name="quitar_logo" value="1" class="rounded text-red-600"> Quitar el logo</label>
                            @endif
                        </div>
                    </div>
                </section>

                {{-- QR de pago: uno para el A4 (puede ser el afiche del banco) y otro, solo el QR, para la precuenta --}}
                <section id="qr" class="bg-white rounded-2xl shadow-sm scroll-mt-4">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-sky-50 text-sky-600 flex items-center justify-center"><i class="fas fa-qrcode"></i></span>
                        <div><h3 class="font-bold text-gray-800">QR de pago</h3>
                            <p class="text-xs text-gray-400">Yape, Plin o el de tu banco.</p></div>
                    </header>
                    <div class="p-5 grid sm:grid-cols-2 gap-6">
                        @foreach (['qr_pago' => ['Para el A4', $qrPago, 'Puede ser el afiche de tu banco.'], 'qr_precuenta' => ['Para la precuenta', $qrPrecuenta, 'Solo el QR: sale pequeño en la ticketera.']] as $campo => [$titulo, $actual, $ayuda])
                            <div class="flex gap-4 items-center" x-data="{ vista: @js($actual ? asset($actual).'?v='.filemtime(public_path($actual)) : null) }">
                                <div class="w-28 h-28 shrink-0 rounded-2xl bg-gray-50 ring-1 ring-gray-200 flex items-center justify-center overflow-hidden">
                                    <template x-if="vista"><img :src="vista" alt="" class="w-full h-full object-contain p-2"></template>
                                    <template x-if="!vista"><span class="text-xs text-gray-400 text-center px-2">Sin QR</span></template>
                                </div>
                                <div class="flex-1 min-w-0 space-y-2">
                                    <p class="text-sm font-semibold text-gray-700">{{ $titulo }}</p>
                                    <input type="file" name="{{ $campo }}" accept="image/png,image/jpeg,image/webp"
                                           @change="vista = $event.target.files[0] ? URL.createObjectURL($event.target.files[0]) : vista"
                                           class="block w-full text-sm text-gray-600 file:mr-3 file:rounded-xl file:border-0 file:bg-indigo-50 file:px-4 file:py-2 file:font-semibold file:text-indigo-700 hover:file:bg-indigo-100">
                                    <p class="text-xs text-gray-400">{{ $ayuda }}</p>
                                    @error($campo)<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                                    @if ($actual)
                                        <label class="inline-flex items-center gap-2 text-sm text-red-600 cursor-pointer">
                                            <input type="checkbox" name="quitar_{{ $campo }}" value="1" class="rounded text-red-600"> Quitar</label>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>

                {{-- Cuentas bancarias del comprobante A4 --}}
                <section id="bancos" class="bg-white rounded-2xl shadow-sm scroll-mt-4"
                         x-data="{ cuentas: @js(old('cuentas', $empresa->cuentas_bancarias ?: [])) }">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center"><i class="fas fa-building-columns"></i></span>
                        <div class="flex-1"><h3 class="font-bold text-gray-800">Cuentas bancarias</h3>
                            <p class="text-xs text-gray-400">Salen al pie de las facturas y boletas en formato A4 (PDF), para que tus clientes te paguen. En los tickets no salen.</p></div>
                    </header>
                    <div class="p-5 space-y-3">
                        {{-- Sin cuentas se manda vacío: así se pueden borrar todas --}}
                        <input type="hidden" name="cuentas" value="" x-bind:disabled="cuentas.length > 0">
                        <template x-for="(c, i) in cuentas" :key="i">
                            <div class="grid grid-cols-2 sm:grid-cols-12 gap-2 items-end rounded-xl bg-gray-50 p-3">
                                <label class="col-span-2 sm:col-span-3 text-xs font-medium text-gray-600">Banco
                                    <input :name="`cuentas[${i}][banco]`" x-model="c.banco" maxlength="40" placeholder="BCP, INTERBANK, BBVA…" class="{{ $input }} uppercase"></label>
                                <label class="sm:col-span-2 text-xs font-medium text-gray-600">Moneda
                                    <select :name="`cuentas[${i}][moneda]`" x-model="c.moneda" class="{{ $input }}">
                                        <option value="PEN">Soles</option><option value="USD">Dólares</option></select></label>
                                <label class="sm:col-span-3 text-xs font-medium text-gray-600">N° de cuenta
                                    <input :name="`cuentas[${i}][numero]`" x-model="c.numero" maxlength="30" class="{{ $input }} font-mono"></label>
                                <label class="col-span-2 sm:col-span-3 text-xs font-medium text-gray-600">CCI
                                    <input :name="`cuentas[${i}][cci]`" x-model="c.cci" maxlength="30" class="{{ $input }} font-mono"></label>
                                <button type="button" @click="cuentas.splice(i, 1)" title="Quitar" class="col-span-2 sm:col-span-1 h-10 rounded-xl text-red-600 hover:bg-red-50"><i class="fas fa-trash"></i></button>
                            </div>
                        </template>
                        <p x-show="!cuentas.length" class="text-sm text-gray-400">Sin cuentas: el A4 no muestra este bloque.</p>
                        <button type="button" x-show="cuentas.length < 6" @click="cuentas.push({ banco: '', moneda: 'PEN', numero: '', cci: '' })"
                                class="px-4 py-2 rounded-xl bg-emerald-50 text-emerald-700 text-sm font-semibold hover:bg-emerald-100"><i class="fas fa-plus mr-1"></i> Agregar cuenta</button>
                    </div>
                </section>

                {{-- SUNAT --}}
                <section id="sunat" class="bg-white rounded-2xl shadow-sm scroll-mt-4">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-slate-100 text-slate-600 flex items-center justify-center"><i class="fas fa-file-code"></i></span>
                        <div><h3 class="font-bold text-gray-800">Facturación electrónica</h3><p class="text-xs text-gray-400">Conexión con SUNAT para enviar los comprobantes.</p></div>
                    </header>
                    <div class="grid sm:grid-cols-3 gap-4 p-5">
                        <label class="text-sm font-medium text-gray-600">Tipo de envío
                            <select name="tip_env_fac" class="{{ $input }}">
                                @forelse ($tip_env_fac as $tef)
                                    <option value="{{ $tef->tip_env_fac_id }}" @selected($empresa->tip_env_fac_id == $tef->tip_env_fac_id)>{{ $tef->tip_env_fac_des }}</option>
                                @empty
                                    <option value="1" @selected($empresa->tip_env_fac_id == 1)>SUNAT</option>
                                    <option value="2" @selected($empresa->tip_env_fac_id == 2)>OSE</option>
                                @endforelse
                            </select></label>
                        <label class="text-sm font-medium text-gray-600">Ambiente
                            <select name="produccion" class="{{ $input }}">
                                <option value="0" @selected($empresa->produccion == '0')>BETA (pruebas)</option>
                                <option value="1" @selected($empresa->produccion == '1')>PRODUCCIÓN</option>
                            </select></label>
                        {{-- Programado: una vez al día a la hora elegida (facturas una por una, boletas en resumen diario) --}}
                        <div x-data="{ envio: @js((string) old('envio', $empresa->tipo_envio ?? '1')) }">
                            <label class="text-sm font-medium text-gray-600">Envío a SUNAT
                                <select name="envio" x-model="envio" class="{{ $input }}">
                                    <option value="1">Automático (al emitir)</option>
                                    <option value="3">Programado (una vez al día)</option>
                                    <option value="0">Manual</option>
                                    @if (! in_array((string) $empresa->tipo_envio, ['0', '1', '3'], true))
                                        <option value="{{ $empresa->tipo_envio }}">Manual</option>
                                    @endif
                                </select></label>
                            <label x-show="envio === '3'" x-cloak class="block mt-2 text-sm font-medium text-gray-600">Todos los días a las
                                <input type="time" name="envio_hora" value="{{ old('envio_hora', $empresa->envio_hora ?: '19:00') }}" class="{{ $input }}">
                                <span class="block text-xs font-normal text-gray-500 mt-1">A esa hora las <b>facturas</b> (y sus notas) se envían una por una y las <b>boletas</b> en <b>resumen diario</b>.</span></label>
                        </div>
                        <label class="text-sm font-medium text-gray-600">Usuario SOL
                            <input name="txtWsUsuario" value="{{ old('txtWsUsuario', $empresa->wsusuario) }}" class="{{ $input }} uppercase"></label>
                        <label class="text-sm font-medium text-gray-600">Clave SOL
                            <span class="relative block"><input type="password" name="txtWsContrasena" id="txtWsContrasena" value="" autocomplete="new-password" placeholder="{{ $empresa->claveSunat ? 'Guardada · escribe para cambiarla' : 'Clave SOL' }}" class="{{ $input }} pr-9">{!! $ojo('txtWsContrasena') !!}</span></label>
                        <label class="text-sm font-medium text-gray-600">ICBPER (bolsas) S/
                            <input type="number" step="0.01" min="0" name="icbper" value="{{ old('icbper', $empresa->icbper) }}" class="{{ $input }}"></label>
                        {{-- Apagado de fábrica: con él, una boleta o factura que aún no se envió a SUNAT se anula como una nota de venta --}}
                        <label class="sm:col-span-3 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 cursor-pointer">
                            <input type="hidden" name="anular_sin_enviar" value="0">
                            <input type="checkbox" name="anular_sin_enviar" value="1" @checked(old('anular_sin_enviar', $empresa->anular_sin_enviar ?? false)) class="mt-0.5 rounded text-amber-600">
                            <span class="text-sm"><span class="font-semibold text-gray-800">Anular boletas y facturas que aún no se envían a SUNAT</span>
                                <span class="block text-xs text-gray-500">Se anulan en Ventas igual que una nota de venta (vuelve el stock y sale de la caja). Ya enviadas a SUNAT
                                    no se puede: solo con comunicación de baja o nota de crédito. Ojo: SUNAT verá ese número como faltante en la serie.</span></span>
                        </label>
                        {{-- Contingencia: solo las empresas que a veces emiten en papel (sin luz ni internet) ven la casilla en el Punto Venta --}}
                        <label class="sm:col-span-3 flex items-start gap-3 rounded-xl border border-violet-200 bg-violet-50 px-4 py-3 cursor-pointer">
                            <input type="hidden" name="usa_contingencia" value="0">
                            <input type="checkbox" name="usa_contingencia" value="1" @checked(old('usa_contingencia', $empresa->usa_contingencia ?? false)) class="mt-0.5 rounded text-violet-600">
                            <span class="text-sm"><span class="font-semibold text-gray-800">📝 Usa comprobantes de contingencia (en papel)</span>
                                <span class="block text-xs text-gray-500">Si a veces emiten boletas o facturas en papel (sin luz ni internet), el Punto Venta muestra la casilla
                                    «Comprobante en papel» para pasarlas al sistema después. Si no la usan, déjala apagada y no les aparece.</span></span>
                        </label>
                        {{-- Control de equipos: apagado; solo quien lo activa recibe los avisos de equipos nuevos --}}
                        <label class="sm:col-span-3 flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 cursor-pointer">
                            <input type="hidden" name="control_equipos" value="0">
                            <input type="checkbox" name="control_equipos" value="1" @checked(old('control_equipos', $empresa->control_equipos ?? false)) class="mt-0.5 rounded text-indigo-600">
                            <span class="text-sm"><span class="font-semibold text-gray-800">🔐 Controlar los equipos nuevos</span>
                                <span class="block text-xs text-gray-500">Avisa cuando un usuario entra desde una PC o celular nuevo y permite bloquearlo.
                                    Cambiar precios en masa, series o credenciales SUNAT solo se deja hacer desde un equipo confirmado.</span></span>
                        </label>
                    </div>
                </section>

                {{-- Menú: que cada negocio vea solo sus opciones --}}
                @if (\App\Support\MenuNegocio::disponible())
                <section id="menu" class="bg-white rounded-2xl shadow-sm scroll-mt-4">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-violet-50 text-violet-600 flex items-center justify-center"><i class="fas fa-bars"></i></span>
                        <div class="flex-1"><h3 class="font-bold text-gray-800">Menú</h3><p class="text-xs text-gray-400">Muestra solo lo que usa tu negocio.</p></div>
                    </header>
                    <div class="p-5 grid gap-4 sm:grid-cols-2">
                        @if (\App\Support\MenuNegocio::eligeTipoLocal())
                        <label class="text-sm font-medium text-gray-700">Tipo de local
                            <select name="tipo_local" class="mt-1 block w-full h-10 rounded-xl border-gray-300 text-sm">
                                @foreach (\App\Support\MenuNegocio::TIPOS_LOCAL as $clave => $nombre)
                                    <option value="{{ $clave }}" @selected(old('tipo_local', \App\Support\MenuNegocio::tipoLocal($empresa->IdEmpresa)) === $clave)>{{ $nombre }}</option>
                                @endforeach
                            </select></label>
                        @endif
                        <label class="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 cursor-pointer self-end">
                            <input type="hidden" name="menu_completo" value="0">
                            <input type="checkbox" name="menu_completo" value="1" @checked(old('menu_completo', $empresa->menu_completo ?? false)) class="mt-0.5 rounded text-indigo-600">
                            <span class="text-sm font-semibold text-gray-800">Ver todas las opciones del menú</span>
                        </label>
                    </div>
                </section>
                @endif

                {{-- Detracciones (SPOT) --}}
                @if (\App\Support\Detracciones::disponible())
                <section id="detracciones" class="bg-white rounded-2xl shadow-sm scroll-mt-4" x-data="{ codigo: @js(old('detraccion_codigo', $empresa->detraccion_codigo)) }">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center"><i class="fas fa-landmark"></i></span>
                        <div class="flex-1"><h3 class="font-bold text-gray-800">Detracciones</h3><p class="text-xs text-gray-400">Facturas de bienes o servicios sujetos al SPOT.</p></div>
                    </header>
                    <div class="p-5 grid gap-4 sm:grid-cols-3">
                        <label class="text-sm font-medium text-gray-700">Cuenta de detracciones (Banco de la Nación)
                            <input name="detraccion_cuenta" value="{{ old('detraccion_cuenta', $empresa->detraccion_cuenta) }}" maxlength="30" inputmode="numeric" placeholder="00-000-000000"
                                   class="mt-1 block w-full h-10 rounded-xl border-gray-300 text-sm font-mono"></label>
                        <label class="sm:col-span-2 text-sm font-medium text-gray-700">Bien o servicio que vendes
                            <select name="detraccion_codigo" x-model="codigo" class="mt-1 block w-full h-10 rounded-xl border-gray-300 text-sm">
                                <option value="">— Elegir —</option>
                                @foreach (\App\Support\Detracciones::CATALOGO as $cod => [$nombre, $pct])
                                    <option value="{{ $cod }}">{{ $cod }} · {{ $nombre }} ({{ $pct }}%)</option>
                                @endforeach
                            </select></label>
                        <label class="sm:col-span-3 flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 cursor-pointer">
                            <input type="hidden" name="detraccion_auto" value="0">
                            <input type="checkbox" name="detraccion_auto" value="1" @checked(old('detraccion_auto', $empresa->detraccion_auto ?? false)) class="mt-0.5 rounded text-indigo-600">
                            <span class="text-sm"><span class="font-semibold text-gray-800">Aplicar sola en las facturas desde S/ 700</span>
                                <span class="block text-xs text-gray-500">En el Punto de Venta se puede quitar o cambiar en cada factura.</span></span>
                        </label>
                    </div>
                </section>
                @endif

                {{-- SIRE / API SUNAT --}}
                <section id="sire" class="bg-white rounded-2xl shadow-sm scroll-mt-4">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center"><i class="fas fa-book"></i></span>
                        <div class="flex-1"><h3 class="font-bold text-gray-800">Credenciales de API SUNAT</h3><p class="text-xs text-gray-400">Para el SIRE y las guías de remisión.</p></div>
                        <span class="text-[11px] font-bold px-2 py-0.5 rounded-full {{ $sireListo ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-800' }}">{{ $sireListo ? 'Configurado' : 'Sin configurar' }}</span>
                    </header>
                    <div class="grid sm:grid-cols-2 gap-4 p-5">
                        <label class="text-sm font-medium text-gray-600">ID <span class="text-gray-400 font-normal">(client_id)</span>
                            <input name="sire_client_id" value="{{ old('sire_client_id', $empresa->client_id) }}" autocomplete="off" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" class="{{ $input }} font-mono"></label>
                        <label class="text-sm font-medium text-gray-600">CLAVE <span class="text-gray-400 font-normal">(client_secret)</span>
                            <span class="relative block"><input type="password" name="sire_client_secret" id="sire_client_secret" autocomplete="new-password"
                                placeholder="{{ $empresa->client_secret ? '•••••••• guardada (vacío = no cambiar)' : 'Pega la CLAVE de SUNAT' }}" class="{{ $input }} font-mono pr-9">{!! $ojo('sire_client_secret') !!}</span></label>
                        <label class="text-sm font-medium text-gray-600">Usuario SOL para el SIRE y las guías
                            <input name="sire_usuario" value="{{ old('sire_usuario', $empresa->sire_usuario) }}" maxlength="30" autocomplete="off"
                                   placeholder="Vacío = {{ $empresa->wsusuario ?: 'el de facturación' }}" class="{{ $input }} uppercase"></label>
                        <label class="text-sm font-medium text-gray-600">Clave SOL para el SIRE y las guías
                            <span class="relative block"><input type="password" name="sire_clave" id="sire_clave" autocomplete="new-password"
                                placeholder="{{ $empresa->sire_clave ? '•••••••• guardada (vacío = no cambiar)' : 'Vacío = la de facturación' }}" class="{{ $input }} pr-9">{!! $ojo('sire_clave') !!}</span></label>
                        <p class="sm:col-span-2 text-xs text-gray-500 bg-gray-50 rounded-xl px-4 py-3 leading-relaxed">
                            <i class="fas fa-circle-info mr-1 text-emerald-600"></i>En SUNAT SOL: <strong>Empresas → Credenciales de API SUNAT → Gestión Credenciales de API SUNAT</strong>;
                            copia el <strong>ID</strong> y la <strong>CLAVE</strong> y marca los permisos del SIRE y de guías. Al guardar se prueba la conexión. La CLAVE y la clave SOL se guardan cifradas.
                            <strong>Si envías por OSE</strong>, las guías usan este usuario y clave SOL (el de facturación es el del OSE).
                            @if ($sireListo)<a href="{{ route('sire.index', 'ventas') }}" class="ml-1 font-semibold text-emerald-700 hover:underline">Ir al SIRE Ventas →</a>@endif
                        </p>
                    </div>
                </section>

                {{-- Certificado digital --}}
                <section id="certificado" class="bg-white rounded-2xl shadow-sm scroll-mt-4">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center"><i class="fas fa-key"></i></span>
                        <div class="flex-1"><h3 class="font-bold text-gray-800">Certificado digital</h3><p class="text-xs text-gray-400">Firma los comprobantes. La vigencia se lee sola del certificado.</p></div>
                        @if ($venceCert)
                            <span class="text-[11px] font-bold px-2 py-0.5 rounded-full {{ $venceCert->isPast() ? 'bg-red-100 text-red-700' : ($venceCert->diffInDays(now()) < 30 ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-700') }}">
                                {{ $venceCert->isPast() ? 'Venció' : 'Vigente hasta' }} {{ $venceCert->format('d/m/Y') }}</span>
                        @endif
                    </header>
                    <div class="grid sm:grid-cols-2 gap-4 p-5">
                        <div class="text-sm font-medium text-gray-600">Archivo .pfx o .p12
                            <input type="file" name="txtCertificado" accept=".pfx,.p12"
                                   class="mt-1 block w-full text-sm text-gray-600 file:mr-3 file:rounded-xl file:border-0 file:bg-indigo-50 file:px-4 file:py-2 file:font-semibold file:text-indigo-700 hover:file:bg-indigo-100">
                            @if ($empresa->certificado)<p class="text-xs text-emerald-600 mt-1"><i class="fas fa-circle-check"></i> Cargado: {{ $empresa->certificado }}</p>@endif
                        </div>
                        <label class="text-sm font-medium text-gray-600">Contraseña del certificado
                            <span class="relative block"><input type="password" name="txtPassCert" id="txtPassCert" value="" autocomplete="new-password" placeholder="{{ $empresa->passcert ? 'Guardada · escribe para cambiarla' : 'Contraseña del certificado' }}" class="{{ $input }} pr-9">{!! $ojo('txtPassCert') !!}</span></label>
                    </div>
                </section>

                {{-- Su contrato de servicio con TUSHPA y los documentos que subió --}}
                @if ($contrato)
                    @php
                        $estadoContrato = \App\Support\Tenancy\Contratos::ESTADOS[$contrato->estado] ?? $contrato->estado;
                        $colorContrato = ['PENDIENTE' => 'bg-slate-100 text-slate-700', 'ENVIADO' => 'bg-sky-100 text-sky-800', 'APROBADO' => 'bg-emerald-100 text-emerald-800',
                            'OBSERVADO' => 'bg-amber-100 text-amber-900'][$contrato->estado] ?? 'bg-slate-100 text-slate-700';
                        $esImagen = fn ($ruta) => (bool) preg_match('/\.(jpe?g|png|webp)$/i', (string) $ruta);
                    @endphp
                    <section id="contrato" class="bg-white rounded-2xl shadow-sm scroll-mt-4">
                        <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                            <span class="w-9 h-9 rounded-xl bg-violet-50 text-violet-600 flex items-center justify-center"><i class="fas fa-file-signature"></i></span>
                            <div class="flex-1"><h3 class="font-bold text-gray-800">Contrato de servicio {{ config('contrato.proveedor.marca') }}</h3>
                                <p class="text-xs text-gray-400">{{ \App\Support\Tenancy\Contratos::numero($contrato) }} · {{ \App\Support\Tenancy\Contratos::PERIODOS[$contrato->periodo] ?? $contrato->periodo }} · S/ {{ number_format((float) $contrato->monto, 2) }}</p></div>
                            <span class="text-[11px] font-bold px-2 py-0.5 rounded-full {{ $colorContrato }}">{{ $estadoContrato }}</span>
                        </header>
                        <div class="p-5 space-y-4">
                            @if ($contrato->estado === 'OBSERVADO')<p class="text-sm text-amber-900 bg-amber-50 rounded-xl px-3 py-2"><b>Observación:</b> {{ $contrato->observacion }}</p>@endif
                            <div class="flex flex-wrap gap-2">
                                @if (\App\Support\Tenancy\Contratos::editable($contrato) && \Illuminate\Support\Facades\Route::has('sitio.contrato'))
                                    <a href="{{ \App\Support\Tenancy\Contratos::enlace($contrato) }}" target="_blank" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-sm font-semibold">
                                        <i class="fas fa-pen-nib mr-1"></i>{{ $contrato->estado === 'OBSERVADO' ? 'Corregir mi contrato' : 'Firmar mi contrato' }}</a>
                                @endif
                                <a href="{{ route('mi_contrato.pdf') }}" target="_blank" class="px-4 py-2 rounded-xl bg-indigo-50 text-indigo-700 text-sm font-semibold"><i class="fas fa-file-pdf mr-1"></i>Ver contrato (PDF)</a>
                            </div>
                            @if ($contrato->firmado_el)
                                <p class="text-xs text-gray-500">Firmado por <b>{{ $contrato->firmante }}</b> (DNI {{ $contrato->firmante_dni }}) el {{ \Carbon\Carbon::parse($contrato->firmado_el)->format('d/m/Y H:i') }}.</p>
                                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                                    @foreach (['dni_frente' => 'DNI delantero', 'dni_reverso' => 'DNI posterior', 'firma' => 'Firma', 'escaneado' => 'Contrato firmado'] as $campo => $texto)
                                        @if ($contrato->{$campo})
                                            <a href="{{ route('mi_contrato.archivo', $campo) }}" target="_blank" class="block rounded-xl ring-1 ring-gray-200 p-2 text-center hover:ring-indigo-300">
                                                @if ($esImagen($contrato->{$campo}))<img src="{{ route('mi_contrato.archivo', $campo) }}" alt="{{ $texto }}" class="w-full h-24 object-contain bg-gray-50 rounded-lg">
                                                @else<span class="flex h-24 items-center justify-center text-3xl bg-gray-50 rounded-lg">📄</span>@endif
                                                <span class="block mt-1 text-xs font-semibold text-gray-600">{{ $texto }}</span>
                                            </a>
                                        @endif
                                    @endforeach
                                </div>
                            @else
                                <p class="text-sm text-gray-500">Aún no lo firmas: sube tu DNI y fírmalo desde el celular, la tablet o la PC con el botón de arriba.</p>
                            @endif
                        </div>
                    </section>
                @endif
            </div>
        </div>

        {{-- Barra de guardar fija --}}
        <div class="fixed bottom-0 inset-x-0 z-30 bg-white/90 backdrop-blur border-t border-gray-200">
            <div class="max-w-6xl mx-auto px-4 py-3 flex items-center justify-end gap-3">
                <a href="{{ route('empresas.index') }}" class="px-5 py-2.5 rounded-xl bg-gray-100 text-gray-700 font-semibold hover:bg-gray-200">Cancelar</a>
                <button class="px-6 py-2.5 rounded-xl bg-indigo-600 text-white font-semibold hover:bg-indigo-700 shadow"><i class="fas fa-floppy-disk mr-1"></i> Guardar cambios</button>
            </div>
        </div>
    </form>

    <script>
        function verClave(id, boton) {
            const campo = document.getElementById(id);
            campo.type = campo.type === 'password' ? 'text' : 'password';
            boton.querySelector('i').className = 'fas ' + (campo.type === 'password' ? 'fa-eye' : 'fa-eye-slash');
        }
    </script>
@endsection
