@extends('layouts.app')
@section('title', 'Editar Sucursal')
@section('content')
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    @include('empresas.partials.alert')

    @php
        $input = 'block w-full mt-1 rounded-xl border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500';
        $campo = fn($nombre) => old($nombre, $sucursal->$nombre);
        // Cada grupo llena su fila: sin tarjetas sueltas ni huecos
        $grupos = [
            ['titulo' => 'Comprobantes de venta', 'icono' => 'fa-receipt', 'claves' => ['01', '03', '13'], 'columnas' => 'sm:grid-cols-3'],
            ['titulo' => 'Notas de crédito y de débito', 'icono' => 'fa-file-circle-minus', 'claves' => ['07F', '07B', '08F', '08B'], 'columnas' => 'sm:grid-cols-2 xl:grid-cols-4'],
            ['titulo' => 'Proformas y guías de remisión', 'icono' => 'fa-file-lines', 'claves' => ['PR', 'GR'], 'columnas' => 'sm:grid-cols-2'],
        ];
        $logoPropio = $sucursal->logo_suc && is_file(public_path($sucursal->logo_suc)) ? $sucursal->logo_suc : null;
        $logoEmpresa = \App\Support\LogoNegocio::de(null, \Illuminate\Support\Facades\DB::table('empresa')->where('IdEmpresa', $sucursal->IdEmpresa)->value('LogEmpresa'));
        // Clases completas (Tailwind no detecta clases armadas por partes)
        $azul = ['badge' => 'bg-blue-100 text-blue-700', 'texto' => 'text-blue-700'];
        $verde = ['badge' => 'bg-emerald-100 text-emerald-700', 'texto' => 'text-emerald-700'];
        $gris = ['badge' => 'bg-slate-100 text-slate-700', 'texto' => 'text-slate-700'];
        $rojo = ['badge' => 'bg-rose-100 text-rose-700', 'texto' => 'text-rose-700'];
        $ambar = ['badge' => 'bg-amber-100 text-amber-700', 'texto' => 'text-amber-700'];
        $violeta = ['badge' => 'bg-violet-100 text-violet-700', 'texto' => 'text-violet-700'];
        $colores = ['01' => $azul, '03' => $verde, '13' => $gris, '07F' => $rojo, '07B' => $rojo, '08F' => $ambar, '08B' => $ambar, 'PR' => $violeta, 'GR' => $azul];
        $nombresCortos = ['01' => 'Factura', '03' => 'Boleta', '13' => 'Nota de venta', '07F' => 'Crédito · facturas', '07B' => 'Crédito · boletas', '08F' => 'Débito · facturas', '08B' => 'Débito · boletas', 'PR' => 'Proforma', 'GR' => 'Guía remitente'];
        $secciones = ['datos' => ['Datos y logo', 'fa-store'], 'direccion' => ['Dirección', 'fa-location-dot'], 'series' => ['Series', 'fa-hashtag'],
                      'impresion' => ['Impresión', 'fa-print'], 'venta' => ['Venta', 'fa-cash-register']];
    @endphp

    <form method="POST" action="{{ route('sucursales.update', $sucursal->id_empresa_negocio) }}" enctype="multipart/form-data" class="max-w-6xl mx-auto pb-24"
          x-data="{ formato: @js($campo('formato_impresion') ?: 'TICKET'), igv: @js((string) $campo('tip_igv_pred')), pred: @js((string) $campo('tdocod_pred')), stock: @js((string) ($campo('control_stock') ?: 'libre')) }">
        @csrf @method('PATCH')

        {{-- Encabezado --}}
        <div class="rounded-2xl bg-gradient-to-r from-indigo-700 via-indigo-600 to-violet-600 text-white p-5 sm:p-6 mb-5 shadow-sm relative isolate overflow-hidden">
            <x-kene-adorno patron="cruces" />
            <div class="flex flex-col sm:flex-row sm:items-center gap-4">
                <div class="w-14 h-14 rounded-2xl {{ ($logoPropio ?: $logoEmpresa) ? 'bg-white' : 'bg-white/15' }} flex items-center justify-center text-2xl shrink-0 overflow-hidden">
                    @if ($logoPropio ?: $logoEmpresa)<img src="{{ asset($logoPropio ?: $logoEmpresa) }}" alt="" class="w-full h-full object-contain p-1">@else<i class="fas fa-store"></i>@endif
                </div>
                <div class="min-w-0 flex-1">
                    <p class="text-xs uppercase tracking-wider text-indigo-200">Sucursal · RUC {{ $sucursal->IdEmpresa }}</p>
                    <h2 class="text-xl sm:text-2xl font-extrabold truncate">{{ $sucursal->nombre_comercial }}</h2>
                    <p class="text-sm text-indigo-100 truncate"><i class="fas fa-location-dot mr-1"></i>{{ $sucursal->direccion }}</p>
                </div>
                <span class="self-start sm:self-center px-3 py-1 rounded-full text-xs font-bold {{ $sucursal->estado === 'Activo' ? 'bg-emerald-400 text-emerald-950' : 'bg-white/20' }}">{{ strtoupper($sucursal->estado) }}</span>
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
                </div>
            </nav>

            <div class="space-y-5 min-w-0">
                {{-- Datos generales --}}
                <section id="datos" class="bg-white rounded-2xl shadow-sm scroll-mt-4">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center"><i class="fas fa-store"></i></span>
                        <div><h3 class="font-bold text-gray-800">Datos de la sucursal</h3><p class="text-xs text-gray-400">Cómo se muestra el negocio en los comprobantes.</p></div>
                    </header>
                    <div class="grid sm:grid-cols-6 gap-4 p-5">
                        <label class="text-sm font-medium text-gray-600 sm:col-span-4">Nombre comercial
                            <input name="nombre_comercial" value="{{ $campo('nombre_comercial') }}" required maxlength="255" class="{{ $input }}"></label>
                        <label class="text-sm font-medium text-gray-600 sm:col-span-2">Estado
                            <select name="estado" class="{{ $input }}">
                                @foreach (['Activo', 'Inactivo'] as $e)<option @selected($campo('estado') == $e)>{{ $e }}</option>@endforeach
                            </select></label>
                        <label class="text-sm font-medium text-gray-600 sm:col-span-6">Descripción / tipo de negocio
                            <input name="tipo_negocio" value="{{ $campo('tipo_negocio') }}" maxlength="255" placeholder="Ej. SERIE 1, LOCAL CENTRO" class="{{ $input }}">
                            <span class="block text-xs font-normal text-gray-400 mt-1">Sale junto al nombre al elegir la sucursal (arriba y en el login), no en los comprobantes: úsala para distinguir sucursales con el mismo nombre.</span></label>
                        <label class="text-sm font-medium text-gray-600 sm:col-span-6">Teléfonos / celulares
                            <input name="telefono" value="{{ $campo('telefono') }}" maxlength="150" placeholder="Ej. 917 872369 - 933 902802 - 991 409574" class="{{ $input }}"></label>
                        <label class="text-sm font-medium text-gray-600 sm:col-span-3">Correo
                            <input type="email" name="correo" value="{{ $campo('correo') }}" maxlength="255" placeholder="ventas@minegocio.com" class="{{ $input }}"></label>
                        <label class="text-sm font-medium text-gray-600 sm:col-span-3">Web
                            <input name="web" value="{{ $campo('web') }}" maxlength="255" placeholder="www.minegocio.com" class="{{ $input }}"></label>

                        {{-- Logo propio de la sucursal; sin logo propio usa el de la empresa --}}
                        <div class="sm:col-span-6 rounded-2xl border border-gray-200 p-4 flex flex-col sm:flex-row gap-4 sm:items-center"
                             x-data="{ vista: @js($logoPropio ? asset($logoPropio) : null), quitar: false }">
                            <div class="w-24 h-24 shrink-0 rounded-2xl bg-gray-50 ring-1 ring-gray-200 flex items-center justify-center overflow-hidden">
                                <template x-if="vista && !quitar"><img :src="vista" alt="" class="w-full h-full object-contain p-2"></template>
                                <template x-if="!vista || quitar">
                                    @if ($logoEmpresa)<img src="{{ asset($logoEmpresa) }}" alt="" class="w-full h-full object-contain p-2 opacity-50">@else<span class="text-xs text-gray-400 text-center px-2">Sin logo</span>@endif
                                </template>
                            </div>
                            <div class="flex-1 space-y-1.5">
                                <p class="text-sm font-semibold text-gray-700">Logo de esta sucursal</p>
                                <p class="text-xs text-gray-500" x-show="!vista || quitar">
                                    {{ $logoEmpresa ? 'Ahora usa el logo de la empresa (el de la imagen). Sube uno si esta sucursal tiene el suyo.' : 'Sin logo: los tickets salen solo con el nombre. Sube uno si quieres.' }}</p>
                                <p class="text-xs text-emerald-600" x-show="vista && !quitar"><i class="fas fa-circle-check"></i> Tickets, carta y tienda de esta sucursal salen con este logo (puede ser en blanco y negro para la ticketera). El PDF A4 y la foto para redes usan el logo a color de la empresa.</p>
                                <input type="file" name="logo_suc" accept="image/png,image/jpeg,image/webp"
                                       @change="if ($event.target.files[0]) { vista = URL.createObjectURL($event.target.files[0]); quitar = false }"
                                       class="block w-full text-sm text-gray-600 file:mr-3 file:rounded-xl file:border-0 file:bg-indigo-50 file:px-4 file:py-2 file:font-semibold file:text-indigo-700 hover:file:bg-indigo-100">
                                @if ($logoPropio)
                                    <label class="inline-flex items-center gap-2 text-sm text-red-600 cursor-pointer">
                                        <input type="checkbox" name="quitar_logo_suc" value="1" x-model="quitar" class="rounded text-red-600"> Quitar el logo propio (usará el de la empresa)</label>
                                @endif
                            </div>
                        </div>
                    </div>
                </section>

                {{-- Dirección fiscal --}}
                <section id="direccion" class="bg-white rounded-2xl shadow-sm scroll-mt-4">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-sky-50 text-sky-600 flex items-center justify-center"><i class="fas fa-location-dot"></i></span>
                        <div><h3 class="font-bold text-gray-800">Dirección del establecimiento</h3><p class="text-xs text-gray-400">Viaja en cada comprobante electrónico. Si falta, SUNAT pone observaciones.</p></div>
                    </header>
                    <div class="grid sm:grid-cols-4 gap-4 p-5">
                        <label class="text-sm font-medium text-gray-600 sm:col-span-4">Dirección
                            <input name="direccion" value="{{ $campo('direccion') }}" required maxlength="255" class="{{ $input }}"></label>
                        <div class="text-sm font-medium text-gray-600 sm:col-span-3">Ciudad / distrito <span class="font-normal text-gray-400">(escribe y elige; el ubigeo, departamento y provincia salen solos)</span>
                            <div class="mt-1">@include('empresas.partials.ubigeo', ['name' => 'ubigeo', 'valor' => $campo('ubigeo')])</div></div>
                        <label class="text-sm font-medium text-gray-600">Código de establecimiento SUNAT
                            <input name="codigofiscal" value="{{ $campo('codigofiscal') }}" maxlength="4" inputmode="numeric" placeholder="0000" class="{{ $input }} font-mono">
                            <span class="text-xs font-normal text-gray-400">0000 = domicilio fiscal (principal)</span></label>
                    </div>
                </section>

                {{-- Series y correlativos --}}
                <section id="series" class="bg-white rounded-2xl shadow-sm scroll-mt-4">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-violet-50 text-violet-600 flex items-center justify-center"><i class="fas fa-hashtag"></i></span>
                        <div><h3 class="font-bold text-gray-800">Series y correlativos</h3>
                            <p class="text-xs text-gray-400">El correlativo es el <strong>último número usado</strong>; el próximo sale con +1. No puede bajar de lo ya emitido.</p></div>
                    </header>
                    <div class="p-5 space-y-6">
                        @foreach ($grupos as $g)
                            <div>
                                <p class="text-xs font-bold uppercase tracking-wider text-gray-500 mb-2"><i class="fas {{ $g['icono'] }} mr-1"></i>{{ $g['titulo'] }}</p>
                                <div class="grid {{ $g['columnas'] }} gap-3">
                                    @foreach ($g['claves'] as $clave)
                                        @php $c = $series[$clave]; $color = $colores[$clave]; @endphp
                                        <div class="rounded-2xl border border-gray-200 p-4 hover:border-indigo-300 hover:shadow-sm transition"
                                             x-data="{ serie: @js($campo($c['serie'])), num: {{ (int) $campo($c['numero']) }}, original: @js((string) $sucursal->{$c['serie']}), emitido: {{ (int) $ultimos[$clave] }},
                                                       get nueva() { return (this.serie || '').toUpperCase() !== (this.original || '').toUpperCase() } }">
                                            <div class="flex items-center justify-between mb-3">
                                                <span class="font-semibold text-gray-700 text-sm">{{ $nombresCortos[$clave] }}</span>
                                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold {{ $color['badge'] }}">{{ $c['tdocod'] ?? $clave }}</span>
                                            </div>
                                            <div class="grid grid-cols-5 gap-2">
                                                <label class="col-span-2 text-xs text-gray-500">Serie
                                                    <input name="{{ $c['serie'] }}" x-model="serie" required maxlength="4" class="{{ $input }} uppercase font-mono font-bold text-center"></label>
                                                <label class="col-span-3 text-xs text-gray-500">Último usado
                                                    <input type="number" name="{{ $c['numero'] }}" x-model.number="num" min="0" required class="{{ $input }} font-mono text-right"></label>
                                            </div>
                                            <div class="mt-3 rounded-xl bg-gray-50 px-3 py-2">
                                                <p class="text-[10px] uppercase text-gray-400">Próximo</p>
                                                <p class="font-mono font-extrabold {{ $color['texto'] }}" x-text="(serie || '').toUpperCase() + '-' + String((parseInt(num) || 0) + 1).padStart(8, '0')"></p>
                                                <p x-show="!nueva" class="text-[10px] text-gray-400">Emitido en el sistema: {{ $ultimos[$clave] ?: 'ninguno' }}</p>
                                                <p x-show="nueva" x-cloak class="text-[10px] text-indigo-600 font-semibold">Serie nueva: pon 0 en "Último usado" para empezar en el 1.</p>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                        @if (\Illuminate\Support\Facades\Schema::hasColumn('empresa_negocios', 'offline_serie_sucursal'))
                            <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 px-4 py-3 cursor-pointer">
                                <input type="checkbox" name="offline_serie_sucursal" value="1" @checked($campo('offline_serie_sucursal')) class="mt-0.5 rounded text-indigo-600">
                                <span><span class="font-semibold text-gray-800">📶 Sin internet, seguir con estas series</span>
                                    <span class="block text-xs text-gray-500">Solo si esta sucursal tiene <strong>una sola caja</strong>. Si se cae el internet, la caja sigue con el mismo correlativo en vez de usar una serie aparte.</span></span>
                            </label>
                        @endif
                        <p class="text-xs text-gray-400"><i class="fas fa-circle-info mr-1"></i>SUNAT exige que la nota de una factura use una serie que empiece con <strong>F</strong> y la de una boleta con <strong>B</strong>.</p>
                    </div>
                </section>

                {{-- Impresión --}}
                <section id="impresion" class="bg-white rounded-2xl shadow-sm scroll-mt-4">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center"><i class="fas fa-print"></i></span>
                        <div><h3 class="font-bold text-gray-800">Formato de impresión</h3><p class="text-xs text-gray-400">Cómo se imprimen y se ven los comprobantes de esta sucursal.</p></div>
                    </header>
                    <div class="grid sm:grid-cols-2 gap-4 p-5">
                        <label class="relative cursor-pointer rounded-2xl border-2 p-4 flex gap-4 items-center transition"
                               :class="formato === 'TICKET' ? 'border-indigo-500 bg-indigo-50/50' : 'border-gray-200 hover:border-gray-300'">
                            <input type="radio" name="formato_impresion" value="TICKET" x-model="formato" class="sr-only">
                            <div class="w-14 h-20 shrink-0 rounded bg-white border border-gray-300 shadow-sm p-1.5 flex flex-col gap-1">
                                <span class="h-1 w-3/4 mx-auto bg-gray-400 rounded"></span><span class="h-0.5 bg-gray-200"></span>
                                <span class="h-0.5 bg-gray-300"></span><span class="h-0.5 bg-gray-300"></span><span class="h-0.5 bg-gray-300"></span>
                                <span class="h-0.5 bg-gray-200 mt-auto"></span><span class="h-1 w-1/2 ml-auto bg-gray-500 rounded"></span>
                            </div>
                            <div>
                                <p class="font-bold text-gray-800">Ticket 80 mm</p>
                                <p class="text-xs text-gray-500">Impresora térmica de caja. Lo usa la mayoría.</p>
                                <span x-show="formato === 'TICKET'" class="inline-block mt-1 text-[10px] font-bold text-indigo-700"><i class="fas fa-circle-check"></i> SELECCIONADO</span>
                            </div>
                        </label>
                        <label class="relative cursor-pointer rounded-2xl border-2 p-4 flex gap-4 items-center transition"
                               :class="formato === 'A4' ? 'border-indigo-500 bg-indigo-50/50' : 'border-gray-200 hover:border-gray-300'">
                            <input type="radio" name="formato_impresion" value="A4" x-model="formato" class="sr-only">
                            <div class="w-16 h-20 shrink-0 rounded bg-white border border-gray-300 shadow-sm p-1.5 flex flex-col gap-1">
                                <div class="flex justify-between"><span class="h-2 w-5 bg-gray-400 rounded"></span><span class="h-2.5 w-5 border border-gray-400 rounded-sm"></span></div>
                                <span class="h-1.5 bg-gray-100 border border-gray-200 rounded-sm"></span>
                                <span class="h-0.5 bg-gray-300"></span><span class="h-0.5 bg-gray-300"></span><span class="h-0.5 bg-gray-300"></span>
                                <span class="h-1 w-2/5 ml-auto bg-gray-500 rounded mt-auto"></span>
                            </div>
                            <div>
                                <p class="font-bold text-gray-800">Hoja A4</p>
                                <p class="text-xs text-gray-500">Impresora normal o PDF para enviar al cliente.</p>
                                <span x-show="formato === 'A4'" class="inline-block mt-1 text-[10px] font-bold text-indigo-700"><i class="fas fa-circle-check"></i> SELECCIONADO</span>
                            </div>
                        </label>
                        {{-- Diseño de la hoja A4: el de colores o uno simple en blanco y negro (menos tinta), con líneas propias en la cabecera --}}
                        <div class="sm:col-span-2 rounded-xl border border-gray-200 p-4 space-y-3" x-data="{ diseno: @js($campo('diseno_a4') ?: 'MODERNO') }">
                            <p class="text-sm font-medium text-gray-600">Diseño de la hoja A4 y del PDF</p>
                            <div class="grid sm:grid-cols-2 gap-3">
                                @foreach (['MODERNO' => ['Moderno', 'Con colores y fondos.'], 'SIMPLE' => ['Simple (blanco y negro)', 'Solo líneas negras: gasta menos tinta.']] as $v => [$t, $d])
                                    <label class="cursor-pointer rounded-xl border-2 px-4 py-3 transition" :class="diseno === '{{ $v }}' ? 'border-indigo-500 bg-indigo-50/50' : 'border-gray-200 hover:border-gray-300'">
                                        <input type="radio" name="diseno_a4" value="{{ $v }}" x-model="diseno" class="sr-only">
                                        <span class="font-bold text-gray-800">{{ $t }}</span><span class="block text-xs text-gray-500">{{ $d }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <label x-show="diseno === 'SIMPLE'" x-cloak class="flex items-start gap-3 rounded-xl bg-gray-50 px-4 py-3 cursor-pointer">
                                <input type="checkbox" name="a4_cancelado_grande" value="1" @checked($campo('a4_cancelado_grande')) class="mt-0.5 rounded text-indigo-600">
                                <span><span class="text-sm font-semibold text-gray-700">"CANCELADO" grande al medio en las ventas al contado</span>
                                    <span class="block text-xs text-gray-500">Sin las líneas de fecha y firma (ya está pagado). Las ventas al crédito siguen con fecha y firma.</span></span>
                            </label>
                            <label class="flex items-start gap-3 rounded-xl bg-gray-50 px-4 py-3 cursor-pointer">
                                <input type="checkbox" name="a4_firmas" value="1" @checked($campo('a4_firmas')) class="mt-0.5 rounded text-indigo-600">
                                <span><span class="text-sm font-semibold text-gray-700">✍️ Firmas de Comprador y Vendedor al pie</span>
                                    <span class="block text-xs text-gray-500">Dos líneas para firmar la hoja impresa.</span></span>
                            </label>
                            <label class="block">
                                <span class="text-sm text-gray-600">Direcciones o líneas extra de la cabecera <span class="text-gray-400">(opcional)</span></span>
                                <textarea name="cabecera_a4" rows="3" maxlength="500" class="mt-1 w-full rounded-xl border-gray-300 text-sm"
                                          placeholder="Ej.: PRINCIPAL: AV. ALMIRANTE GRAU 1656 - SUCURSAL: CAL. LOS TRIUNFADORES MZA. C LOTE 20">{{ $campo('cabecera_a4') }}</textarea>
                                <span class="text-xs text-gray-400">Salen debajo del nombre, una por línea. Si aquí ya escribes la dirección de esta sucursal, no se repite.</span>
                            </label>
                            <label class="block">
                                <span class="text-sm text-gray-600">Giro o actividad del negocio <span class="text-gray-400">(opcional, sale en cursiva)</span></span>
                                <textarea name="giro_a4" rows="2" maxlength="300" class="mt-1 w-full rounded-xl border-gray-300 text-sm"
                                          placeholder="Ej.: VENTA DE ARENA BLANCA, AMARILLA Y TIERRA DE COMPACTO DE 18 M3.&#10;VENTA DE MATERIALES DE CONSTRUCCIÓN Y DERIVADOS.">{{ $campo('giro_a4') }}</textarea>
                            </label>
                        </div>
                        {{-- Textos de cada cliente: salen en A4 y ticket --}}
                        <div class="sm:col-span-2 rounded-xl border-2 border-gray-200 px-4 py-3">
                            <label for="pie_comprobante" class="font-semibold text-gray-800">🧾 Texto al pie del comprobante</label>
                            <textarea id="pie_comprobante" name="pie_comprobante" rows="3" maxlength="500" class="mt-2 w-full rounded-xl border-gray-300 text-sm"
                                      placeholder="NO SE ACEPTAN CAMBIOS NI DEVOLUCIONES&#10;UNA VEZ SALIDA LA MERCADERÍA">{{ $campo('pie_comprobante') }}</textarea>
                            <span class="block text-xs text-gray-500">Sale en el A4 y en el ticket de facturas, boletas y notas de venta. Vacío = no sale.</span>
                        </div>
                        <div class="sm:col-span-2 rounded-xl border-2 border-gray-200 px-4 py-3">
                            <label for="proforma_dias" class="font-semibold text-gray-800">📅 Proforma válida por</label>
                            <div class="mt-2 flex items-center gap-2 text-sm text-gray-700">
                                <input id="proforma_dias" name="proforma_dias" type="number" min="1" max="365" value="{{ $campo('proforma_dias') }}" placeholder="7" class="w-24 rounded-xl border-gray-300 text-sm"> días
                            </div>
                            <span class="block mt-1 text-xs text-gray-500">Sale en las proformas nuevas con su fecha de vencimiento. Vacío = no sale.</span>
                        </div>
                        <p class="sm:col-span-2 text-xs text-gray-400"><i class="fas fa-circle-info mr-1"></i>Desde el Panel de ventas siempre puedes ver un comprobante en el otro formato. La impresión directa a la impresora térmica (agente) sigue en ticket.</p>
                    </div>
                </section>

                {{-- Configuración de venta --}}
                <section id="venta" class="bg-white rounded-2xl shadow-sm scroll-mt-4">
                    <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                        <span class="w-9 h-9 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center"><i class="fas fa-cash-register"></i></span>
                        <div><h3 class="font-bold text-gray-800">Configuración de venta</h3><p class="text-xs text-gray-400">Valores con los que arranca cada venta.</p></div>
                    </header>
                    <div class="p-5 space-y-5">
                        <div>
                            <p class="text-sm font-medium text-gray-600 mb-2">Afectación del IGV de los productos</p>
                            <div class="grid sm:grid-cols-2 gap-3">
                                @foreach (['10' => ['Gravado', 'Cobra IGV (18%)'], '20' => ['Exonerado', 'Sin IGV (Amazonía, etc.)']] as $v => [$t, $d])
                                    <label class="relative cursor-pointer rounded-xl border-2 px-4 py-3 transition" :class="igv === '{{ $v }}' ? 'border-indigo-500 bg-indigo-50/50' : 'border-gray-200 hover:border-gray-300'">
                                        <input type="radio" name="tip_igv_pred" value="{{ $v }}" x-model="igv" class="sr-only">
                                        <span class="font-bold text-gray-800">{{ $v }} · {{ $t }}</span><span class="block text-xs text-gray-500">{{ $d }}</span>
                                    </label>
                                @endforeach
                            </div>
                            {{-- MYPE de restaurante / hotel: IGV especial en lo que se cobra desde Comandas y Hotel (Ley 31556 y 32219) --}}
                            @php $tasaHoy = round((\App\Support\Comprobante::factorRestaurante() - 1) * 100, 2); @endphp
                            <label x-show="igv === '10'" class="mt-3 flex items-start gap-3 rounded-xl border border-gray-200 px-4 py-3 cursor-pointer">
                                <input type="checkbox" name="igv_restaurante" value="1" @checked($campo('igv_restaurante') ?? true) class="mt-0.5 rounded text-indigo-600">
                                <span class="text-sm"><span class="font-bold text-gray-800">Restaurante / hotel MYPE: IGV especial ({{ rtrim(rtrim(number_format($tasaHoy, 2), '0'), '.') }}% este año)</span>
                                    <span class="block text-xs text-gray-500">Lo que se cobra desde Comandas (mesa, llevar, delivery) y Hotel sale con la tasa especial: 10.5% en 2026 y 15% en 2027 (cambia sola cada año).
                                        Desmárcalo si la empresa no cumple los requisitos (ventas hasta 1,700 UIT al año, 70% o más de sus ingresos de restaurante u hotel y sin vinculación con otras empresas): entonces vende con 18%.</span></span>
                            </label>
                        </div>
                        <div>
                            <p class="text-sm font-medium text-gray-600 mb-2">¿Se puede vender sin stock?</p>
                            <div class="grid sm:grid-cols-3 gap-3">
                                @foreach (\App\Support\ControlStock::NIVELES as $v => [$t, $d])
                                    <label class="relative cursor-pointer rounded-xl border-2 px-4 py-3 transition" :class="stock === '{{ $v }}' ? 'border-indigo-500 bg-indigo-50/50' : 'border-gray-200 hover:border-gray-300'">
                                        <input type="radio" name="control_stock" value="{{ $v }}" x-model="stock" class="sr-only">
                                        <span class="font-bold text-gray-800">{{ $v === 'libre' ? '🟡' : ($v === 'productos' ? '🟢' : '✅') }} {{ $t }}</span><span class="block text-xs text-gray-500 mt-0.5">{{ $d }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                        {{-- Descuentos a la venta: Punto de venta (comercios) y cobro del restaurante --}}
                        <div class="rounded-xl border-2 border-gray-200 px-4 py-3 space-y-2">
                            <label class="flex items-start gap-3 cursor-pointer">
                                <input type="checkbox" name="permite_descuentos" value="1" @checked($campo('permite_descuentos')) class="mt-0.5 rounded text-indigo-600">
                                <span><span class="font-bold text-gray-800">🏷️ Permitir descuentos a la venta</span>
                                    <span class="block text-xs text-gray-500">En el Punto de venta (y al cobrar en el restaurante), en soles o en %. La caja puede hasta el máximo de abajo; más que eso,
                                        el administrador o con su clave. Cada descuento queda en la bitácora y en el reporte "Descuentos y Cortesías".</span></span>
                            </label>
                            <label class="flex items-center gap-3 pl-7 text-sm text-gray-700">Máximo para caja sin clave del administrador
                                <span class="flex items-center gap-1"><input type="number" name="descuento_max_cajero" min="0" step="0.5"
                                    value="{{ old('descuento_max_cajero', rtrim(rtrim(number_format((float) ($sucursal->descuento_max_cajero ?? 10), 2, '.', ''), '0'), '.')) }}"
                                    class="w-20 h-9 rounded-lg border-gray-300 text-sm text-center">
                                    <select name="descuento_max_tipo" class="h-9 rounded-lg border-gray-300 text-sm font-bold" aria-label="Máximo en % o en soles">
                                        <option value="P" @selected(old('descuento_max_tipo', $sucursal->descuento_max_tipo ?? 'P') !== 'S')>%</option>
                                        <option value="S" @selected(old('descuento_max_tipo', $sucursal->descuento_max_tipo ?? 'P') === 'S')>S/ (soles)</option>
                                    </select></span>
                            </label>
                            <label class="flex flex-wrap items-center gap-3 pl-7 text-sm text-gray-700">Máximo por producto sin clave del administrador
                                <span class="flex items-center gap-1"><input type="number" name="descuento_item_max" min="0" step="0.5"
                                    value="{{ old('descuento_item_max', rtrim(rtrim(number_format((float) ($sucursal->descuento_item_max ?? 0), 2, '.', ''), '0'), '.')) }}"
                                    class="w-20 h-9 rounded-lg border-gray-300 text-sm text-center">
                                    <select name="descuento_item_tipo" class="h-9 rounded-lg border-gray-300 text-sm font-bold" aria-label="Máximo por producto en soles o en %">
                                        <option value="S" @selected(old('descuento_item_tipo', $sucursal->descuento_item_tipo ?? 'S') !== 'P')>S/ (soles)</option>
                                        <option value="P" @selected(old('descuento_item_tipo', $sucursal->descuento_item_tipo ?? 'S') === 'P')>%</option>
                                    </select></span>
                                <span class="block w-full text-xs text-gray-500">En el Punto de venta cada producto tiene su casilla "Dscto." (en soles). 0 = la caja siempre necesita la clave.</span>
                            </label>
                        </div>
                        {{-- Código interno de cada producto en el ticket --}}
                        <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 px-4 py-3 cursor-pointer">
                            <input type="checkbox" name="ticket_codigo" value="1" @checked($campo('ticket_codigo')) class="mt-0.5 rounded text-indigo-600">
                            <span><span class="font-bold text-gray-800">🔖 Mostrar el código interno en el ticket y en el A4</span>
                                <span class="block text-xs text-gray-500">Debajo de cada producto sale su código (ej. CAR-45W). Apagado, salen como siempre.</span></span>
                        </label>
                        {{-- Bonificaciones en el Punto de venta: la línea marcada va gratis (operación gratuita ante SUNAT) --}}
                        <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 px-4 py-3 cursor-pointer">
                            <input type="checkbox" name="permite_bonificaciones" value="1" @checked($campo('permite_bonificaciones')) class="mt-0.5 rounded text-indigo-600">
                            <span><span class="font-bold text-gray-800">🎁 Bonificaciones en el Punto de venta</span>
                                <span class="block text-xs text-gray-500">Sale la columna "Bonif." en cada producto: marcado, va gratis (ej. lleva 20 y le regalas 2). Se imprime BONIFICACIÓN,
                                    descuenta el stock y ante SUNAT va como operación gratuita con su precio de referencia.</span></span>
                        </label>
                        {{-- Redondeo automático del total de cada línea en el Punto de venta (cantidades con decimales: 2.35 kg × S/ 11) --}}
                        <div class="rounded-xl border-2 border-gray-200 px-4 py-3 space-y-2">
                            <p class="font-bold text-gray-800">🪙 Redondear el total de cada línea a 10 céntimos (Punto de venta)</p>
                            <p class="text-xs text-gray-500">Para cantidades con decimales (2.35 kg × S/ 11 = 25.85). La cantidad y el precio no cambian; solo el total de la línea.</p>
                            <div class="grid sm:grid-cols-3 gap-2 text-sm">
                                @foreach (['' => ['Sin redondeo', 'Como siempre: 25.85.'], 'CERCANO' => ['Al más cercano', '25.85 → 25.90 · 25.84 → 25.80.'], 'ABAJO' => ['Hacia abajo', '25.85 → 25.80. A favor del cliente (INDECOPI).']] as $v => [$t, $d])
                                    <label class="flex items-start gap-2 rounded-xl ring-1 ring-gray-200 px-3 py-2 cursor-pointer has-[:checked]:ring-indigo-400 has-[:checked]:bg-indigo-50">
                                        <input type="radio" name="redondeo_linea" value="{{ $v }}" @checked((string) $campo('redondeo_linea') === $v) class="mt-0.5 text-indigo-600">
                                        <span><b>{{ $t }}</b><span class="block text-xs text-gray-500">{{ $d }}</span></span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                        {{-- Cierre de caja ciego: el cajero cuenta sin ver lo esperado (antirrobo) --}}
                        <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 px-4 py-3 cursor-pointer hover:border-gray-300">
                            <input type="checkbox" name="cierre_ciego" value="1" @checked($campo('cierre_ciego')) class="mt-0.5 rounded text-indigo-600">
                            <span><span class="font-bold text-gray-800">🙈 Cierre de caja ciego</span>
                                <span class="block text-xs text-gray-500 mt-0.5">El cajero no ve lo vendido ni cuánto efectivo debería haber: al cerrar el turno cuenta la caja y escribe cuánto hay (obligatorio). La diferencia se ve recién al cerrar y, si falta dinero, te llega el aviso al celular. El administrador siempre ve todo.</span></span>
                        </label>
                        @if (str_starts_with((string) $sucursal->IdEmpresa, '10'))
                        {{-- Persona natural: por seguridad, el ticket compacto puede salir sin su nombre --}}
                        <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 px-4 py-3 cursor-pointer hover:border-gray-300">
                            <input type="checkbox" name="ocultar_titular" value="1" @checked($campo('ocultar_titular')) class="mt-0.5 rounded text-indigo-600">
                            <span><span class="font-bold text-gray-800">🔒 No imprimir mi nombre en el ticket</span>
                                <span class="block text-xs text-gray-500 mt-0.5">Con el diseño "Pequeño y compacto", el ticket sale solo con el nombre comercial de la sucursal (o tu logo) y el RUC, sin tus nombres y apellidos. Pon el nombre comercial arriba para que el ticket tenga un nombre.</span></span>
                        </label>
                        @endif
                        @if (\App\Support\Rubros::permite('restaurante'))
                        <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 px-4 py-3 cursor-pointer hover:border-gray-300">
                            <input type="checkbox" name="comandas_solo_mesas" value="1" @checked($campo('comandas_solo_mesas')) class="mt-0.5 rounded text-indigo-600">
                            <span><span class="font-bold text-gray-800">🍽️ Mozos y promotores solo atienden mesas</span>
                                <span class="block text-xs text-gray-500 mt-0.5">En Comandas no ven "Para llevar", "Delivery" ni "Punto de venta" (solo administrador y caja). Sin marcar, mozos y promotores tienen "Para llevar".</span></span>
                        </label>
                        {{-- Cómo ve el mozo las mesas: cuadrícula (como siempre) o el plano del local --}}
                        <div class="rounded-xl border-2 border-gray-200 px-4 py-3" x-data="{ vista: @js(old('vista_mesas', $sucursal->vista_mesas ?: 'GRILLA')) }">
                            <p class="font-bold text-gray-800">🗺️ Cómo se ven las mesas en Comandas</p>
                            <div class="mt-2 grid sm:grid-cols-2 gap-2">
                                @foreach (['GRILLA' => ['▦ Cuadrícula', 'Como siempre: las mesas en orden, una al lado de otra.'], 'PLANO' => ['🗺️ Plano del local', 'Las mesas y boxes donde están de verdad, con la barra, el DJ y la entrada.']] as $valor => [$titulo, $detalle])
                                    <label class="relative cursor-pointer rounded-xl border-2 px-3 py-2 transition" :class="vista === '{{ $valor }}' ? 'border-indigo-500 bg-indigo-50/50' : 'border-gray-200 hover:border-gray-300'">
                                        <input type="radio" name="vista_mesas" value="{{ $valor }}" x-model="vista" class="sr-only">
                                        <span class="font-bold text-gray-800">{{ $titulo }}</span><span class="block text-xs text-gray-500">{{ $detalle }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <a href="{{ route('mesas.plano') }}" class="mt-2 inline-flex h-9 items-center rounded-lg bg-indigo-600 px-4 text-sm font-bold text-white hover:bg-indigo-700">✏️ Diseñar el plano del local</a>
                            <span class="ml-2 text-xs text-gray-500" x-show="vista === 'PLANO'">Arrastra las mesas, crea boxes VIP y pon la barra. Las mesas que no pongas en el plano salen debajo.</span>
                        </div>
                        {{-- Foto para redes: botón en la comanda de la mesa y el marco a gusto de la sucursal (con vista previa) --}}
                        <div class="rounded-xl border-2 border-gray-200 px-4 py-3"
                             x-data="marcoRedesSucursal({ activo: @js((bool) $campo('foto_redes')), estilo: @js(old('foto_marco_estilo', $sucursal->foto_marco_estilo ?: 'DEGRADADO')),
                                color: @js(old('foto_marco_color', $sucursal->foto_marco_color ?: '#111827')), texto: @js(old('foto_texto', $sucursal->foto_texto) ?? ''),
                                nombre: @js($sucursal->nombre_comercial), logo: @js(($logoEmpresa ?: $logoPropio) ? asset($logoEmpresa ?: $logoPropio) : null) })">
                            <label class="flex items-start gap-3 cursor-pointer">
                                <input type="checkbox" name="foto_redes" value="1" x-model="activo" class="mt-0.5 rounded text-indigo-600">
                                <span><span class="font-bold text-gray-800">📸 Foto para redes</span>
                                    <span class="block text-xs text-gray-500 mt-0.5">En la comanda de la mesa, mozos y promotores ven el botón "Foto para redes": con el permiso del cliente toman la foto con su celular, sale con el marco del local y la comparten en Facebook, Instagram, WhatsApp o TikTok. La foto no se guarda en el sistema.</span></span>
                            </label>
                            <div x-show="activo" x-cloak class="mt-3 grid gap-4 sm:grid-cols-[1fr_220px]">
                                <div class="space-y-3">
                                    <div>
                                        <p class="text-sm font-semibold text-gray-700 mb-1">Estilo del marco</p>
                                        <div class="grid grid-cols-3 gap-2">
                                            @foreach (['DEGRADADO' => ['🌅', 'Sombra', 'Sobre la foto'], 'BANDA' => ['▬', 'Franja', 'Debajo de la foto'], 'BORDE' => ['🖼️', 'Marco', 'Alrededor, tipo polaroid']] as $valor => [$icono, $titulo, $detalle])
                                                <label class="relative cursor-pointer rounded-xl border-2 px-2 py-2 text-center transition" :class="estilo === '{{ $valor }}' ? 'border-indigo-500 bg-indigo-50/50' : 'border-gray-200 hover:border-gray-300'">
                                                    <input type="radio" name="foto_marco_estilo" value="{{ $valor }}" x-model="estilo" class="sr-only">
                                                    <span class="block text-lg">{{ $icono }}</span><span class="block text-sm font-bold text-gray-800">{{ $titulo }}</span>
                                                    <span class="block text-[11px] text-gray-500">{{ $detalle }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    </div>
                                    <div>
                                        <p class="text-sm font-semibold text-gray-700 mb-1">Color</p>
                                        <div class="flex flex-wrap items-center gap-2">
                                            @foreach (['#111827', '#ffffff', '#b91c1c', '#c2410c', '#ca8a04', '#15803d', '#1d4ed8', '#7e22ce', '#db2777'] as $muestra)
                                                <button type="button" @click="color = '{{ $muestra }}'" title="{{ $muestra }}" class="h-8 w-8 rounded-full ring-1 ring-gray-300"
                                                        :class="color.toLowerCase() === '{{ $muestra }}' ? 'ring-4 ring-indigo-400' : ''" style="background: {{ $muestra }}"></button>
                                            @endforeach
                                            <label class="flex items-center gap-1 text-xs text-gray-500">Otro <input type="color" name="foto_marco_color" x-model="color" class="h-8 w-10 cursor-pointer rounded border-gray-300 p-0.5"></label>
                                        </div>
                                    </div>
                                    <label class="block">
                                        <span class="text-sm font-semibold text-gray-700">Texto debajo del nombre</span>
                                        <input name="foto_texto" x-model="texto" maxlength="60" placeholder="Ej.: @cocoroco.sanantonio · ¡Gracias por visitarnos!" class="mt-1 block w-full h-10 rounded-lg border-gray-300 text-sm">
                                        <span class="text-xs text-gray-500">Vacío = sale la fecha del día.</span>
                                    </label>
                                    <p class="text-xs text-gray-500">El logo es el de <b>Empresas → Editar</b> (súbelo a color). El de esta sucursal queda para los tickets.</p>
                                </div>
                                <div>
                                    <p class="text-sm font-semibold text-gray-700 mb-1">Así sale</p>
                                    <img :src="vista" alt="Vista previa del marco" class="w-full rounded-xl shadow ring-1 ring-gray-200" x-show="vista">
                                </div>
                            </div>
                        </div>
                        {{-- Mozos y promotores solo con el Wi-Fi del local (sus celulares salen a internet con la IP pública del local) --}}
                        <div class="rounded-xl border-2 border-gray-200 px-4 py-3" x-data="{ ip: @js(old('ip_mozos', $sucursal->ip_mozos)) }">
                            <p class="font-bold text-gray-800">📶 Mozos y promotores solo con el Wi-Fi del local</p>
                            <p class="text-xs text-gray-500 mt-0.5 mb-2">Si se conectan con sus datos móviles u otra red, no pueden entrar y se les cierra la sesión. Administrador y caja entran desde cualquier red. Vacío = sin restricción.</p>
                            <div class="flex flex-wrap gap-2">
                                <input name="ip_mozos" x-model="ip" maxlength="255" placeholder="IP pública del local (varias separadas por coma)" class="flex-1 min-w-56 h-10 rounded-lg border-gray-300 text-sm">
                                <button type="button" @click="ip = ip ? (ip.split(',').map(s => s.trim()).includes(@js(request()->ip())) ? ip : ip + ', ' + @js(request()->ip())) : @js(request()->ip())"
                                        class="h-10 px-3 rounded-lg bg-indigo-50 text-indigo-700 text-sm font-semibold hover:bg-indigo-100">Usar la IP de esta conexión ({{ request()->ip() }})</button>
                            </div>
                            <p class="text-xs text-amber-700 mt-2">Toca el botón estando conectado al Wi-Fi del local. Si tu proveedor de internet cambia la IP (por ejemplo al reiniciar el módem), vuelve a tocarlo.</p>
                        </div>
                        {{-- Descuentos y cortesías al cobrar en el restaurante (cobrar mesa y PV Restaurante) --}}
                        <div class="rounded-xl border-2 border-gray-200 px-4 py-3 space-y-3">
                            <p class="font-bold text-gray-800">🏷️ Descuentos y cortesías al cobrar <span class="font-normal text-xs text-gray-500">(cobrar mesa y PV Restaurante)</span></p>
                            <label class="flex items-start gap-3 cursor-pointer">
                                <input type="checkbox" name="permite_cortesias" value="1" @checked($campo('permite_cortesias')) class="mt-0.5 rounded text-indigo-600">
                                <span><span class="font-semibold text-gray-800">Permitir cortesías 🎁</span>
                                    <span class="block text-xs text-gray-500">El producto va gratis con su motivo. Ante SUNAT es una operación gratuita y sí descuenta el stock. Todo sale en el reporte "Descuentos y Cortesías".</span></span>
                            </label>
                            <label class="flex items-start gap-3 cursor-pointer">
                                <input type="checkbox" name="permite_propina" value="1" @checked($campo('permite_propina')) class="mt-0.5 rounded text-indigo-600">
                                <span><span class="font-semibold text-gray-800">Recibir propina 💝</span>
                                    <span class="block text-xs text-gray-500">Al cobrar se puede anotar la propina (5%, 10% o un monto). No va en el comprobante ni suma a la venta; sale en el turno y en el reporte "Propinas" por mozo.</span></span>
                            </label>
                            <label class="flex flex-wrap items-center gap-3 text-sm text-gray-700">💵 <span class="font-semibold text-gray-800">Cobrar en dólares:</span> tipo de cambio
                                <span class="flex items-center gap-1">S/ <input type="number" name="tipo_cambio_usd" min="0" max="20" step="0.001"
                                    value="{{ old('tipo_cambio_usd', $sucursal->tipo_cambio_usd !== null ? rtrim(rtrim(number_format((float) $sucursal->tipo_cambio_usd, 3, '.', ''), '0'), '.') : '') }}"
                                    placeholder="3.75" class="w-24 h-9 rounded-lg border-gray-300 text-sm text-center"></span>
                                <span class="block w-full text-xs text-gray-500">Vacío = no se cobra en dólares. La venta sigue en soles; la caja ve cuántos dólares recibió. Actualízalo cuando cambie.</span>
                            </label>
                        </div>
                        @else
                            {{-- Opciones de restaurante: este negocio no las usa, se guardan como están --}}
                            @foreach (['comandas_solo_mesas', 'permite_cortesias', 'permite_propina', 'foto_redes'] as $opcion)
                                @if ($campo($opcion))<input type="hidden" name="{{ $opcion }}" value="1">@endif
                            @endforeach
                            @foreach (['foto_marco_estilo', 'foto_marco_color', 'foto_texto', 'vista_mesas'] as $opcion)
                                <input type="hidden" name="{{ $opcion }}" value="{{ $sucursal->$opcion }}">
                            @endforeach
                            <input type="hidden" name="tipo_cambio_usd" value="{{ $sucursal->tipo_cambio_usd }}">
                            <input type="hidden" name="ip_mozos" value="{{ $sucursal->ip_mozos }}">
                        @endif
                        {{-- Clínicas: el doctor cobra sus atenciones (con su propio turno de caja) o las deja a recepción --}}
                        @if (\App\Support\Rubros::permite('doctores'))
                            <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 px-4 py-3 cursor-pointer">
                                <input type="checkbox" name="clinica_doctor_cobra" value="1" @checked($campo('clinica_doctor_cobra')) class="mt-0.5 rounded text-indigo-600">
                                <span><span class="font-semibold text-gray-800">🩺 Los doctores pueden cobrar sus atenciones</span>
                                    <span class="block text-xs text-gray-500">Al terminar una atención, el doctor elige cobrarla ahí mismo (abre su propio turno de caja) o enviarla a recepción.
                                        Apagado: el doctor termina y recepción cobra.</span></span>
                            </label>
                        @elseif ($campo('clinica_doctor_cobra'))
                            <input type="hidden" name="clinica_doctor_cobra" value="1">
                        @endif
                        {{-- Pausar caja sola: si nadie la usa esos minutos, queda en pausa con «Caja cerrada» y pide la clave --}}
                        <label class="flex flex-wrap items-center gap-3 rounded-xl border-2 border-gray-200 px-4 py-3">
                            <span class="flex-1 min-w-[14rem]"><span class="font-semibold text-gray-800">⏸ Pausar la caja sola</span>
                                <span class="block text-xs text-gray-500">Si nadie usa el Punto Venta esos minutos, queda en «Caja cerrada» y pide la clave para volver. 0 = nunca.</span></span>
                            <span class="flex items-center gap-2 text-sm text-gray-600">
                                <input type="number" name="pausa_inactividad" min="0" max="120" value="{{ (int) $campo('pausa_inactividad') }}" class="w-20 rounded-lg border-gray-300 text-sm text-center"> min</span>
                        </label>
                        {{-- Etiquetas de la balanza etiquetadora (supermercados): al escanearlas entra el producto con su peso o precio --}}
                        <div x-data="{ etiquetas: @js((bool) $campo('balanza_etiqueta')) }" class="rounded-xl border-2 border-gray-200 px-4 py-3">
                            <label class="flex items-start gap-3 cursor-pointer">
                                <input type="checkbox" name="balanza_etiqueta" value="1" x-model="etiquetas" class="mt-0.5 rounded text-indigo-600">
                                <span><span class="font-semibold text-gray-800">⚖️ Lee etiquetas de balanza</span>
                                    <span class="block text-xs text-gray-500">Para la fruta, carne o queso pesados en una balanza que imprime etiqueta (código que empieza con 2). El PLU de la balanza es el código del producto.</span></span>
                            </label>
                            <div x-show="etiquetas" x-cloak class="mt-3 grid sm:grid-cols-2 gap-3 text-sm">
                                <label class="font-medium text-gray-600">El código empieza con
                                    <input name="balanza_prefijo" value="{{ $campo('balanza_prefijo') ?: '2' }}" maxlength="2" inputmode="numeric" class="mt-1 block w-full rounded-lg border-gray-300 text-sm"></label>
                                <label class="font-medium text-gray-600">La etiqueta trae
                                    <select name="balanza_modo" class="mt-1 block w-full rounded-lg border-gray-300 text-sm">
                                        @foreach (\App\Support\EtiquetaBalanza::MODOS as $valor => $texto)<option value="{{ $valor }}" @selected(($campo('balanza_modo') ?: 'PESO') === $valor)>{{ $texto }}</option>@endforeach
                                    </select></label>
                            </div>
                        </div>
                        {{-- Trabaja con pedidos: el vendedor toma el pedido (número del día) y la caja lo cobra con ese número --}}
                        <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 px-4 py-3 cursor-pointer">
                            <input type="checkbox" name="trabaja_pedidos" value="1" @checked($campo('trabaja_pedidos')) class="mt-0.5 rounded text-indigo-600">
                            <span><span class="font-semibold text-gray-800">🧾 Trabaja con pedidos</span>
                                <span class="block text-xs text-gray-500">El vendedor arma el pedido en <b>Ventas › Tomar Pedido</b> (como una venta, sin imprimir) y le sale un número: 1, 2, 3… (vuelve a 1 cada día).
                                    En la caja aparece el campo <b>N° de pedido</b>: se escribe ese número, salen sus productos y recién ahí se cobra e imprime.</span></span>
                        </label>
                        {{-- Varias personas venden en la misma PC: en el Punto Venta se elige quién vendió --}}
                        <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 px-4 py-3 cursor-pointer">
                            <input type="checkbox" name="pv_elegir_vendedor" value="1" @checked($campo('pv_elegir_vendedor')) class="mt-0.5 rounded text-indigo-600">
                            <span><span class="font-semibold text-gray-800">🧑‍💼 Elegir el vendedor en el Punto Venta</span>
                                <span class="block text-xs text-gray-500">Para cuando varios usan la misma computadora: antes de cobrar se elige quién hizo la venta, entre los usuarios con <b>rol Vendedor</b> de esta sucursal. Sale en el ticket
                                    («Vendedor: …») y en el reporte de ventas por vendedor. La PC recuerda el último elegido.</span></span>
                        </label>
                        {{-- El mensaje con el que se envía el comprobante por WhatsApp --}}
                        <div class="rounded-xl border-2 border-gray-200 px-4 py-3">
                            <label for="mensaje_whatsapp" class="font-semibold text-gray-800">💬 Mensaje del comprobante por WhatsApp</label>
                            <textarea id="mensaje_whatsapp" name="mensaje_whatsapp" rows="5" maxlength="1000"
                                      class="mt-2 w-full rounded-xl border-gray-300 text-sm">{{ old('mensaje_whatsapp', $sucursal->mensaje_whatsapp ?? '') ?: \App\Http\Controllers\VentaController::MENSAJE_WHATSAPP }}</textarea>
                            <span class="block text-xs text-gray-500">Se reemplazan solos: <b>{cliente}</b> <b>{empresa}</b> <b>{tipo}</b> <b>{numero}</b> <b>{total}</b> <b>{link}</b>.
                                *texto* sale en negrita. Bórralo todo para volver al mensaje original.</span>
                        </div>
                        {{-- Empresas propias (la de una marca): el PDF le llega por Telegram al cliente que usa el sistema --}}
                        @if (\App\Support\ComprobantesTelegram::emisorPermitido((string) $sucursal->IdEmpresa))
                            <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 px-4 py-3 cursor-pointer">
                                <input type="checkbox" name="telegram_comprobantes" value="1" @checked($campo('telegram_comprobantes')) class="mt-0.5 rounded text-indigo-600">
                                <span><span class="font-semibold text-gray-800">✈️ Enviar el PDF por Telegram a los clientes que usan el sistema</span>
                                    <span class="block text-xs text-gray-500">Al emitirle una factura o boleta, le llega sola a sus administradores que activaron Avisos por Telegram.</span></span>
                            </label>
                        @endif
                        {{-- Productos con presentaciones: se venden solo por ellas (la unidad base no sale para elegir) --}}
                        <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 px-4 py-3 cursor-pointer">
                            <input type="checkbox" name="solo_presentaciones" value="1" @checked($campo('solo_presentaciones')) class="mt-0.5 rounded text-indigo-600">
                            <span><span class="font-semibold text-gray-800">📦 Vender solo por presentaciones</span>
                                <span class="block text-xs text-gray-500">Al vender y comprar solo salen las presentaciones, en tabla, con su unidad de medida.</span></span>
                        </label>
                        {{-- Fotos de los productos en los botones de venta (miniaturas livianas) --}}
                        <label class="flex items-start gap-3 rounded-xl border-2 border-gray-200 px-4 py-3 cursor-pointer">
                            <input type="checkbox" name="imagenes_venta" value="1" @checked($campo('imagenes_venta')) class="mt-0.5 rounded text-indigo-600">
                            <span><span class="font-semibold text-gray-800">🖼️ Mostrar fotos de los productos al vender</span>
                                <span class="block text-xs text-gray-500">En los botones de las comandas y de los puntos de venta sale una foto pequeña de cada producto (el que tiene foto).
                                    Las fotos se achican solas al subirlas para que todo siga rápido, también en el celular.</span></span>
                        </label>
                        <div>
                            <p class="text-sm font-medium text-gray-600 mb-2">Comprobante que sale seleccionado al cobrar</p>
                            <div class="grid grid-cols-3 gap-3">
                                @foreach (['13' => ['Nota de venta', 'fa-file-lines'], '03' => ['Boleta', 'fa-file-invoice'], '01' => ['Factura', 'fa-file-invoice-dollar']] as $v => [$t, $i])
                                    <label class="relative cursor-pointer rounded-xl border-2 px-3 py-3 text-center transition" :class="pred === '{{ $v }}' ? 'border-indigo-500 bg-indigo-50/50 text-indigo-700' : 'border-gray-200 text-gray-600 hover:border-gray-300'">
                                        <input type="radio" name="tdocod_pred" value="{{ $v }}" x-model="pred" class="sr-only">
                                        <i class="fas {{ $i }} text-xl"></i><span class="block text-sm font-bold mt-1">{{ $t }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </section>
            </div>
        </div>

        {{-- Barra de guardar fija --}}
        <div class="fixed bottom-0 inset-x-0 z-30 bg-white/90 backdrop-blur border-t border-gray-200">
            <div class="max-w-6xl mx-auto px-4 py-3 flex items-center justify-end gap-3">
                <span class="hidden sm:block mr-auto text-xs text-gray-400">Los cambios de series aplican desde el próximo comprobante.</span>
                <a href="{{ route('sucursales.index') }}" class="px-5 py-2.5 rounded-xl bg-gray-100 text-gray-700 font-semibold hover:bg-gray-200">Cancelar</a>
                <button class="px-6 py-2.5 rounded-xl bg-indigo-600 text-white font-semibold hover:bg-indigo-700 shadow"><i class="fas fa-floppy-disk mr-1"></i> Guardar cambios</button>
            </div>
        </div>
    </form>
@endsection

@include('empresas.comandas.partials.foto_redes_marco')
@push('scripts')
<script>
    /** Vista previa del marco de la foto para redes con una foto de ejemplo; se redibuja al cambiar estilo, color o texto */
    function marcoRedesSucursal(cfg) {
        return {
            ...cfg, vista: null, ejemplo: null, logoImg: null,
            async init() {
                const c = document.createElement('canvas');
                c.width = 900; c.height = 1200;
                const x = c.getContext('2d');
                const g = x.createLinearGradient(0, 0, 900, 1200);
                g.addColorStop(0, '#fde68a'); g.addColorStop(1, '#f472b6');
                x.fillStyle = g; x.fillRect(0, 0, 900, 1200);
                x.fillStyle = 'rgba(255,255,255,.75)';
                [[300, 480, 120], [600, 500, 110]].forEach(([cx, cy, rr]) => {
                    x.beginPath(); x.arc(cx, cy, rr, 0, Math.PI * 2); x.fill();
                    x.beginPath(); x.ellipse(cx, cy + rr * 3, rr * 1.7, rr * 1.9, 0, Math.PI, 0); x.fill();
                });
                this.ejemplo = await cargarImagenRedes(c.toDataURL('image/jpeg', 0.85));
                if (this.logo) {
                    try { this.logoImg = await cargarImagenRedes(this.logo); } catch (e) { this.logoImg = null; }
                }
                this.dibujar();
                ['estilo', 'color', 'texto', 'activo'].forEach(campo => this.$watch(campo, () => this.dibujar()));
            },
            dibujar() {
                if (!this.ejemplo) return;
                this.vista = marcoFotoRedes(this.ejemplo, this.logoImg, { nombre: this.nombre, estilo: this.estilo, color: this.color, texto: this.texto })
                    .toDataURL('image/jpeg', 0.8);
            },
        };
    }
</script>
@endpush
