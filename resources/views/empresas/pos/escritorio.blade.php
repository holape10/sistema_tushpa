@extends('layouts.app')
@section('title', $farmacia ? 'PV Farmacia' : (! empty($ia) ? 'Punto Venta IA' : 'Punto Venta'))

@section('barra_compacta', '1')
@section('content')
@php($separados = \App\Support\Separados::disponible())
@php($usaBalanza = \App\Models\Producto::where('id_empresa_negocio', auth()->user()->id_empresa_negocio)->whereIn('umecod', ['KGM', 'GRM'])->where('proest', 'Activo')->exists())
@include('partials.pantalla_completa')
<div x-data="puntoVenta" x-init="iniciar()" @keydown.window="teclaGlobal($event)" class="max-w-[100rem] mx-auto">

    @if (! empty($ia))
        @include('empresas.pos.partials.asistente_voz')
    @endif

    @if ($farmacia)
        <div class="flex flex-wrap items-center gap-2 mb-3 text-xs">
            <span class="px-3 py-1 rounded-full bg-teal-600 text-white font-bold">💊 PV FARMACIA</span>
            <span class="text-slate-500">Sale primero el lote que vence antes.</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-emerald-500"></span>Vigente</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-amber-500"></span>Vence en {{ $diasAlerta }} días o menos</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-rose-600"></span>Vencido</span>
            <a href="{{ route('lotes.index') }}" class="ml-auto text-teal-700 font-semibold hover:underline">Ver lotes y vencimientos →</a>
        </div>
    @endif

    <div class="grid lg:grid-cols-12 gap-4 items-start">

        {{-- ================= IZQUIERDA: búsqueda, detalle y medios de pago ================= --}}
        <div class="lg:col-span-7 space-y-4 min-w-0">

            @if ($modoPedido ?? false)
                {{-- Tomar Pedido: se arma como una venta, pero solo se guarda el pedido con su número del día (no imprime ni cobra) --}}
                <div class="rounded-2xl bg-indigo-600 text-white px-4 py-3 flex flex-wrap items-center gap-3 shadow-sm">
                    <span class="text-lg font-black flex-1" x-text="proformaId ? '🧾 Pedido N° ' + pedidoAbierto : '🧾 Tomar Pedido'">🧾 Tomar Pedido</span>
                    <template x-if="!proformaId">
                        <span class="flex items-center gap-2">
                            <input x-model="numeroPedido" @keydown.enter.prevent.stop="buscarPedido()" inputmode="numeric" autocomplete="off" placeholder="N° pedido"
                                   class="h-10 w-28 rounded-xl border-0 text-center text-lg font-black text-slate-800 focus:ring-4 focus:ring-indigo-300">
                            <button type="button" @click="buscarPedido()" :disabled="buscandoPedido" class="h-10 px-4 rounded-xl bg-white/20 hover:bg-white/30 text-sm font-bold disabled:opacity-50">Abrir</button>
                        </span>
                    </template>
                    <template x-if="proformaId">
                        <span class="flex items-center gap-2">
                            <button type="button" @click="anularPedido()" :disabled="procesando" class="h-10 px-4 rounded-xl bg-rose-500 hover:bg-rose-600 text-sm font-bold disabled:opacity-50">Anular pedido</button>
                            <button type="button" @click="nuevaVenta()" class="h-10 px-4 rounded-xl bg-white/20 hover:bg-white/30 text-sm font-bold">Nuevo</button>
                        </span>
                    </template>
                </div>
            @elseif (! $soloPedido && ($negocio->trabaja_pedidos ?? false))
                {{-- Caja de una sucursal que trabaja con pedidos: el número del pedido trae sus productos para cobrar e imprimir --}}
                <div class="flex flex-wrap items-center gap-2 rounded-2xl bg-amber-50 ring-1 ring-amber-200 px-3 py-2">
                    <label for="numero-pedido" class="text-sm font-black text-amber-900">🧾 N° DE PEDIDO <span class="font-semibold text-amber-700">(F3)</span></label>
                    <input id="numero-pedido" x-model="numeroPedido" @keydown.enter.prevent.stop="buscarPedido()" inputmode="numeric" autocomplete="off" placeholder="Ej. 7"
                           class="h-11 w-28 rounded-xl border-amber-300 text-center text-xl font-black text-slate-800 focus:ring-amber-300 focus:border-amber-500">
                    <button type="button" @click="buscarPedido()" :disabled="buscandoPedido" class="h-11 px-4 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-sm font-bold disabled:opacity-50"
                            x-text="buscandoPedido ? 'Buscando…' : 'Traer pedido'">Traer pedido</button>
                </div>
            @endif

            {{-- Buscador: nombre, código o lector de barras --}}
            <div class="relative" @click.outside="resultadosAbiertos = false" x-show="!(edicion && edicion.soloCabecera)">
                <div class="flex gap-2">
                <div class="relative flex-1 min-w-0">
                    <svg class="w-7 h-7 absolute left-4 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z"/></svg>
                    <input x-ref="buscador" type="search" autocomplete="off" x-model="busqueda"
                           @input="cantidadPendiente = 1" @input.debounce.200ms="buscar()" @focus="resultadosAbiertos = resultados.length > 0"
                           @keydown.enter.prevent.stop="enterBuscador()" @keydown.arrow-down.prevent="moverResultado(1)" @keydown.arrow-up.prevent="moverResultado(-1)"
                           @keydown.escape="resultadosAbiertos = false"
                           :placeholder="escuchando ? 'Te escucho… di el producto (ej. 3 inca kola)' : 'Buscar producto o escanear código…  (F2)'"
                           class="w-full h-16 pl-14 pr-12 rounded-2xl border-0 shadow-sm text-2xl font-bold text-slate-800 placeholder:text-slate-300 placeholder:font-normal focus:ring-4 focus:ring-indigo-300">
                    <span x-show="buscando" x-cloak class="absolute right-5 top-1/2 -translate-y-1/2 w-5 h-5 border-2 border-indigo-500 border-t-transparent rounded-full animate-spin"></span>
                </div>
                {{-- Buscar por voz (Chrome / Edge): "3 inca kola" --}}
                <button type="button" x-show="vozDisponible" x-cloak @click="alternarVoz()" :aria-pressed="escuchando"
                        :class="escuchando ? 'bg-rose-500 animate-pulse' : 'bg-indigo-600 hover:bg-indigo-500'"
                        class="w-16 h-16 shrink-0 rounded-2xl text-white flex items-center justify-center shadow-sm"
                        :title="escuchando ? 'Escuchando… (clic para detener)' : 'Buscar por voz'" aria-label="Buscar por voz">
                    <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 11a7 7 0 01-14 0m7 7v4m-4 0h8M12 15a3 3 0 003-3V5a3 3 0 00-6 0v7a3 3 0 003 3z"/></svg>
                </button>
                {{-- Balanza por cable (Chrome/Edge): con productos por kilo; el peso entra solo en la cantidad --}}
                <button type="button" x-show="balanzaDisponible()" x-cloak @click="conectarBalanza()"
                        :class="balanza.conectada ? 'bg-amber-500 hover:bg-amber-400 w-auto px-3' : 'bg-slate-700 hover:bg-slate-600 w-16'"
                        class="h-16 shrink-0 rounded-2xl text-white flex flex-col items-center justify-center shadow-sm leading-tight"
                        :title="balanza.conectada ? 'Balanza conectada (clic para configurar o desconectar)' : 'Conectar la balanza'" aria-label="Balanza">
                    <span class="text-2xl">⚖️</span>
                    <span x-show="balanza.conectada" class="text-xs font-extrabold" x-text="balanza.kg !== null ? num(balanza.kg) + ' kg' : '—'"></span>
                </button>
                {{-- Escanear con la cámara (celular, tablet o webcam), para quien no tiene lector de barras --}}
                <button type="button" @click="escanearCamara()" class="w-16 h-16 shrink-0 rounded-2xl bg-emerald-500 hover:bg-emerald-400 text-white flex items-center justify-center shadow-sm"
                        title="Escanear código con la cámara" aria-label="Escanear código con la cámara">
                    <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 7V5a2 2 0 012-2h2M17 3h2a2 2 0 012 2v2M21 17v2a2 2 0 01-2 2h-2M7 21H5a2 2 0 01-2-2v-2M7 8v8M10 8v8M13 8v8M17 8v8"/></svg>
                </button>
                </div>
                <div x-show="resultadosAbiertos" x-cloak
                     class="absolute z-30 left-0 right-0 mt-2 bg-white rounded-2xl shadow-2xl ring-2 ring-indigo-400 overflow-hidden max-h-[65vh] overflow-y-auto">
                    <template x-for="(p, i) in resultados" :key="p.id">
                        <button type="button" @click="agregar(p)" @mouseenter="resultadoActivo = i"
                                :class="i === resultadoActivo ? 'bg-indigo-600 text-white' : 'text-slate-800'"
                                class="w-full flex items-center gap-4 px-5 py-3 text-left border-b border-slate-100 last:border-0">
                            <template x-if="cfg.fotos">
                                <span class="w-12 h-12 shrink-0 rounded-xl bg-slate-100 overflow-hidden flex items-center justify-center">
                                    <template x-if="p.imagen"><img :src="p.imagen" alt="" loading="lazy" class="w-full h-full object-cover"></template>
                                </span>
                            </template>
                            <span class="flex-1 min-w-0">
                                <span class="block text-xl font-bold leading-snug" x-text="p.nombre"></span>
                                <span class="block text-sm opacity-70">
                                    <span x-text="p.codigo"></span>
                                    <template x-if="p.stock !== null"><span x-text="' · Stock ' + num(p.stock) + ' ' + (p.unidad || '')"></span></template>
                                    <template x-if="p.presentaciones && p.presentaciones.length">
                                        <span x-text="' · ' + p.presentaciones.map(x => x.nombre).join(', ')"></span>
                                    </template>
                                </span>
                                {{-- Botica: principio activo, concentración y laboratorio --}}
                                <template x-if="p.principio">
                                    <span class="block text-sm font-semibold opacity-80" x-text="'💊 ' + [p.principio, p.concentracion, p.laboratorio].filter(Boolean).join(' · ')"></span>
                                </template>
                                {{-- Productos con lote (farmacia, minimarket…): el lote que saldrá primero --}}
                                <template x-if="p.lotes && p.lotes.length">
                                    <span class="mt-1 inline-flex flex-wrap items-center gap-1.5 text-xs font-semibold">
                                        <span class="px-2 py-0.5 rounded-full text-white" :class="colorLote(p.lotes[0])"
                                              x-text="'Lote ' + p.lotes[0].lote + ' · ' + textoVence(p.lotes[0])"></span>
                                        <span x-show="p.lotes.length > 1" class="opacity-70" x-text="'+' + (p.lotes.length - 1) + ' lote(s) más'"></span>
                                    </span>
                                </template>
                                <template x-if="p.control_lote && (!p.lotes || !p.lotes.length)">
                                    <span class="mt-1 inline-block text-xs font-semibold px-2 py-0.5 rounded-full bg-slate-200 text-slate-600">Sin lotes registrados</span>
                                </template>
                            </span>
                            <span class="text-right whitespace-nowrap">
                                <span class="block text-xl font-extrabold" x-text="soles(p.precio)"></span>
                                <span x-show="p.dinamico" class="block text-xs font-bold opacity-80" x-text="'⚡ precio dinámico · normal ' + soles(p.precio_normal)"></span>
                                {{-- Las otras marcas con el mismo principio activo (si este falta o el cliente busca algo más barato) --}}
                                <span x-show="p.principio" role="button" tabindex="-1" @click.stop="alternativas(p)"
                                      class="mt-1 inline-block text-xs font-bold px-2 py-1 rounded-lg bg-emerald-100 text-emerald-800 hover:bg-emerald-200">Alternativas</span>
                            </span>
                        </button>
                    </template>
                    <p x-show="!resultados.length && !buscando" class="px-5 py-6 text-center text-slate-400">No se encontró “<span x-text="busqueda"></span>”<span x-show="cfg.soloConStock"> con stock</span>.</p>
                </div>
            </div>

            {{-- Más vendidos: los productos que más se mueven en la sucursal, un toque y entran (o teclas 1 a 9 fuera de las casillas) --}}
            <div x-show="cfg.masVendidos.length && !(edicion && edicion.soloCabecera)" x-cloak>
                <div class="flex items-center justify-between mx-1 mb-1.5 text-[11px] font-bold tracking-wide text-slate-500">
                    <span>⭐ MÁS VENDIDOS · UN TOQUE Y ENTRA</span><span class="font-semibold text-slate-400">teclas 1 a 9</span>
                </div>
                <div class="grid grid-cols-3 sm:grid-cols-5 xl:grid-cols-9 gap-2">
                    <template x-for="(p, i) in cfg.masVendidos" :key="p.id">
                        <button type="button" @click="tocarRapido(i)" :title="p.nombre"
                                :class="rapidoTocado === i ? 'ring-2 ring-indigo-500 bg-indigo-50' : 'bg-white hover:bg-indigo-50'"
                                class="relative h-20 rounded-2xl shadow-sm border border-slate-200 flex flex-col items-center justify-center gap-0.5 px-1 transition">
                            <span class="absolute top-1 left-2 text-[11px] font-bold text-indigo-300" x-text="i + 1"></span>
                            <template x-if="cfg.fotos && p.imagen"><img :src="p.imagen" alt="" loading="lazy" class="w-8 h-8 rounded-lg object-cover"></template>
                            <span class="text-[11px] font-bold text-slate-800 text-center leading-tight line-clamp-2" x-text="p.nombre"></span>
                            <span class="text-[11px] font-bold text-indigo-600" x-text="'S/ ' + num2(p.precio)"></span>
                        </button>
                    </template>
                </div>
            </div>

            {{-- Proforma abierta --}}
            <div x-show="proformaId" x-cloak class="flex flex-wrap items-center gap-2 rounded-2xl bg-violet-600 text-white px-4 py-3 shadow-sm">
                <span class="font-bold">📄 Proforma <span x-text="proformaNumero"></span></span>
                <span class="text-sm text-violet-100 flex-1">REGISTRAR o IMPRIMIR la cobra (emite el comprobante) · PROFORMA guarda los cambios.</span>
                <button type="button" @click="soltarProforma()" class="text-xs font-semibold px-3 py-1.5 rounded-lg bg-white/15 hover:bg-white/25">Desvincular</button>
            </div>

            {{-- Atención de la clínica por cobrar --}}
            <div x-show="clinicaId" x-cloak class="flex flex-wrap items-center gap-2 rounded-2xl bg-teal-600 text-white px-4 py-3 shadow-sm">
                <span class="font-bold">🩺 Atención <span x-text="clinicaNombre"></span></span>
                <span class="text-sm text-teal-50 flex-1">REGISTRAR o IMPRIMIR la cobra y sale de "Por cobrar". Puedes agregar o quitar algo antes de cobrar.</span>
                <a href="{{ route('clinica.agenda') }}" class="text-xs font-semibold px-3 py-1.5 rounded-lg bg-white/15 hover:bg-white/25">Volver a la agenda</a>
            </div>

            {{-- Venta abierta para corregirla --}}
            <div x-show="edicion" x-cloak class="flex flex-wrap items-center gap-2 rounded-2xl bg-amber-500 text-white px-4 py-3 shadow-sm">
                <span class="font-bold">✏️ Editando <span x-text="edicion?.numero"></span></span>
                <span class="text-sm text-amber-50 flex-1"
                      x-text="edicion?.soloCabecera ? 'Venta de mesa o con descuento/cortesía: cambia el comprobante, el cliente o el pago (los productos se quedan). REGISTRAR guarda.'
                                                   : 'Corrige productos, cliente, pago o el tipo de comprobante. REGISTRAR guarda los cambios.'"></span>
                <a href="{{ route('ventas.index') }}" class="text-xs font-semibold px-3 py-1.5 rounded-lg bg-white/20 hover:bg-white/30">Salir sin guardar</a>
            </div>

            {{-- Detalle (en una venta de mesa que se corrige, los productos no cambian) --}}
            <fieldset :disabled="!!(edicion && edicion.soloCabecera)" class="min-w-0">
            <section class="bg-white rounded-2xl shadow-sm overflow-hidden">
                <div class="flex flex-wrap items-center gap-2 px-3 sm:px-4 py-3 bg-slate-800 text-white">
                    <h2 class="font-bold tracking-wide flex-1">DETALLE <span x-show="carrito.length" x-cloak class="text-slate-300 font-normal" x-text="'· ' + carrito.length + (carrito.length === 1 ? ' línea' : ' líneas')"></span></h2>
                    <button type="button" x-show="carrito.length" x-cloak @click="vaciar()" class="text-xs px-2.5 py-1.5 rounded-lg text-rose-200 hover:bg-white/10">Vaciar</button>
                    <button type="button" @click="lineaLibre()" title="Agregar una línea escrita a mano (sin producto)"
                            class="text-sm font-bold px-3 py-1.5 rounded-lg bg-emerald-500 hover:bg-emerald-400">+ Línea libre</button>
                    {{-- Línea libre dictada: "disco de embrague 3 unidades a 12 soles" --}}
                    <button type="button" x-show="vozDisponible" x-cloak @click="vozLineaLibre()"
                            :class="dictandoLinea ? 'bg-rose-500 animate-pulse' : 'bg-emerald-600 hover:bg-emerald-500'"
                            :title="dictandoLinea ? 'Te escucho… (clic para detener)' : 'Dictar una línea libre: «disco de embrague 3 unidades a 12 soles»'"
                            class="text-sm font-bold px-3 py-1.5 rounded-lg flex items-center gap-1.5">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 11a7 7 0 01-14 0m7 7v4m-4 0h8M12 15a3 3 0 003-3V5a3 3 0 00-6 0v7a3 3 0 003 3z"/></svg>
                        <span x-text="dictandoLinea ? 'Te escucho…' : 'Dictar'"></span>
                    </button>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-slate-50 text-slate-500 text-xs uppercase">
                            <tr>
                                <th class="text-left px-2 sm:px-4 py-2">Producto</th>
                                <th class="px-1 sm:px-2 py-2 w-16 sm:w-24">Cant.</th>
                                <th class="px-1 sm:px-2 py-2 w-20 sm:w-28">P. Unit.</th>
                                <th class="hidden sm:table-cell text-right px-4 py-2 w-28">Total</th>
                                <th x-show="cfg.bonificaciones" class="px-1 py-2 w-12 text-center" title="Bonificación: va gratis">Bonif.</th>
                                <th class="w-8 sm:w-10"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <template x-for="(it, i) in carrito" :key="it.key">
                                <tr :class="it.flash ? 'bg-emerald-50' : ''" class="transition-colors duration-500">
                                    <td class="px-2 sm:px-4 py-1.5">
                                        <input type="text" x-model="it.descripcion" :id="'des-' + it.key" maxlength="150"
                                               @keydown.enter.prevent="enfocar('cant-' + it.key)"
                                               :placeholder="it.id ? '' : 'Descripción (línea libre)'"
                                               class="w-full bg-transparent border-0 border-b border-transparent hover:border-slate-200 focus:border-indigo-400 focus:ring-0 px-0 py-1 font-semibold uppercase text-slate-800">
                                        <span class="block text-[11px] text-slate-400 -mt-0.5">
                                            <span class="sm:hidden font-bold text-slate-700" x-text="soles(totalDe(it)) + ' · '"></span>
                                            {{-- «Vender solo por presentaciones»: en la misma línea, lo que se vende según su unidad (Docena x12), sin la etiqueta de abajo --}}
                                            <template x-if="cfg.soloPresentaciones"><span><span x-text="it.id ? it.codigo + ' · ' : ''"></span><span x-show="it.id" class="font-bold text-indigo-700" x-text="nombrePresentacion(it)"></span><span x-show="!it.id" x-text="esTexto(it) ? '📝 Texto (S/ 0): se imprime, no va a SUNAT' : 'Línea libre · no mueve stock'"></span></span></template>
                                            <template x-if="!cfg.soloPresentaciones"><span x-text="it.id ? it.codigo + (it.unidad ? ' · ' + it.unidad : '') : (esTexto(it) ? '📝 Texto (S/ 0): se imprime, no va a SUNAT' : 'Línea libre · no mueve stock')"></span></template>
                                            {{-- Línea libre: la caja elige la unidad (los productos llevan la suya y no se cambia) --}}
                                            <template x-if="!it.id">
                                                <select x-model="it.umecod" title="Unidad de medida" class="ml-1 h-6 py-0 pl-1.5 pr-6 rounded-md border-slate-200 text-[11px] font-semibold text-slate-600">
                                                    <template x-for="u in cfg.unidades" :key="u.umecod"><option :value="u.umecod" :selected="u.umecod === it.umecod" x-text="u.umenom"></option></template>
                                                </select>
                                            </template>
                                            <span x-show="it.dinamico && !it.presentacion" class="text-emerald-600 font-semibold"> · ⚡ precio dinámico</span><span x-show="it.mayorAuto" class="text-violet-600 font-bold"> · 📦 precio por mayor</span><span x-show="it.listaAuto" class="text-violet-600 font-bold"> · ⭐ precio del cliente</span>
                                            <span x-show="it.stock !== null && it.cantidad * (it.factor || 1) > it.stock" class="text-rose-500" x-text="' · Stock disponible: ' + num(it.stock) + ' ' + (it.unidad || '')"></span>
                                        </span>
                                        {{-- Presentación elegida al agregar (para cambiarla, quita la línea y agrégala otra vez) --}}
                                        <template x-if="!cfg.soloPresentaciones && it.presentaciones && it.presentaciones.length">
                                            <span class="mt-1 inline-block px-2 py-0.5 rounded-lg bg-indigo-50 text-[11px] font-bold text-indigo-800" x-text="'📦 ' + nombrePresentacion(it)"></span>
                                        </template>
                                        {{-- Electrodomésticos: la serie (o IMEI) de cada unidad; se escanea o se elige de las disponibles --}}
                                        <template x-if="it.control_serie">
                                            <div class="mt-1.5 rounded-lg bg-sky-50 border border-sky-200 px-2 py-1.5">
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span class="text-[11px] font-bold text-sky-800">🔢 Series</span>
                                                    <template x-for="s in it.series" :key="s">
                                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-sky-600 text-white text-[11px] font-semibold">
                                                            <span x-text="s"></span><button type="button" @click="quitarSerie(it, s)" class="opacity-80 hover:opacity-100" aria-label="Quitar serie">✕</button>
                                                        </span>
                                                    </template>
                                                    <input type="text" x-model="it.serieTexto" :id="'serie-' + it.key" :list="'series-' + it.key" autocomplete="off"
                                                           @keydown.enter.prevent="agregarSerie(it)" @change="agregarSerie(it)"
                                                           placeholder="Escanea o elige la serie…" class="h-7 w-48 rounded-lg border-sky-300 text-[11px] uppercase">
                                                    <datalist :id="'series-' + it.key"><template x-for="s in seriesLibres(it)" :key="s"><option :value="s"></option></template></datalist>
                                                </div>
                                                <p class="text-[10px] mt-0.5" :class="it.series.length ? 'text-sky-700' : 'text-rose-600 font-semibold'"
                                                   x-text="(it.series.length ? it.series.length + ' unidad(es)' : 'Falta la serie') + ' · ' + seriesLibres(it).length + ' disponible(s)' + (it.garantia ? ' · garantía ' + it.garantia + ' meses' : '')"></p>
                                            </div>
                                        </template>
                                        {{-- Productos con lote: lote a vender (automático = el que vence antes) y de qué lotes sale --}}
                                        <template x-if="it.lotes && it.lotes.length">
                                            <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                                <select x-model="it.lote" class="h-7 py-0 pl-2 pr-7 rounded-lg border-teal-200 bg-teal-50 text-[11px] font-semibold text-teal-800">
                                                    <option value="">Automático (vence primero)</option>
                                                    <template x-for="l in it.lotes" :key="l.lote">
                                                        <option :value="l.lote" :disabled="l.vencido" :selected="it.lote === l.lote"
                                                                x-text="'Lote ' + l.lote + ' · ' + textoVence(l) + ' · stock ' + num(l.stock)"></option>
                                                    </template>
                                                </select>
                                                <template x-for="pl in planLotes(it)" :key="pl.lote ?? 'sin'">
                                                    <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold"
                                                          :class="pl.lote ? colorLote(pl, true) : 'bg-slate-100 text-slate-500'"
                                                          x-text="(pl.lote ? 'L. ' + pl.lote + ' (' + textoVence(pl) + ')' : 'Sin lote') + ' × ' + num(pl.cantidad)"></span>
                                                </template>
                                            </div>
                                        </template>
                                    </td>
                                    <td class="px-1 sm:px-2 py-1.5">
                                        <input type="number" step="any" min="0.001" x-model.number="it.cantidad" :id="'cant-' + it.key"
                                               @keydown.enter.prevent="enfocar('pre-' + it.key)" @change="normalizar(it)" :readonly="!!it.control_serie"
                                               :title="it.control_serie ? 'La cantidad es la cantidad de series elegidas' : ''"
                                               :class="it.control_serie ? 'bg-slate-100 cursor-not-allowed' : ''"
                                               class="w-full rounded-lg border-slate-200 text-center font-bold focus:ring-indigo-300 focus:border-indigo-400">
                                    </td>
                                    <td class="px-1 sm:px-2 py-1.5">
                                        <input type="number" step="any" min="0.01" x-model.number="it.precio" :id="'pre-' + it.key"
                                               @keydown.enter.prevent="$refs.buscador.focus()" @change="normalizar(it)" :readonly="!cfg.editarPrecio && it.id"
                                               :class="!cfg.editarPrecio && it.id ? 'border-slate-200 bg-slate-50 text-slate-700 cursor-not-allowed' : 'border-dashed border-amber-300 bg-amber-50 text-amber-900'"
                                               class="w-full rounded-lg text-right font-semibold focus:ring-amber-200 focus:border-amber-400">
                                    </td>
                                    {{-- Total: se puede escribir para redondear hasta 5 céntimos (2.35 × 11 = 25.85 → 25.90); la cantidad y el precio no cambian --}}
                                    <td class="hidden sm:table-cell px-1 sm:px-2 py-1.5 text-right whitespace-nowrap">
                                        <span x-show="it.bonif" class="inline-block px-2 py-1 rounded-lg bg-rose-50 text-xs font-extrabold text-rose-600">🎁 BONIFICACIÓN</span>
                                        <input x-show="!it.bonif" type="number" step="0.01" min="0" :value="totalLineaDe(it).toFixed(2)" title="Escribe el total para redondear (hasta 5 céntimos)"
                                               @change="cambiarTotal(it, $event.target.value); $event.target.value = totalLineaDe(it).toFixed(2)" @keydown.enter.prevent="$event.target.blur()"
                                               :class="!it.bonif && Math.abs(totalLineaDe(it) - redondear(it.cantidad * it.precio)) >= 0.005 ? 'border-emerald-300 bg-emerald-50 text-emerald-800' : 'border-transparent hover:border-slate-200'"
                                               class="w-24 rounded-lg text-right font-bold text-slate-800 focus:ring-indigo-300 focus:border-indigo-400">
                                        <span x-show="!it.bonif && Math.abs(totalLineaDe(it) - redondear(it.cantidad * it.precio)) >= 0.005" x-cloak class="block text-[10px] font-semibold text-emerald-700">redondeado</span>
                                        {{-- Descuento por producto (en soles), si la sucursal permite descuentos --}}
                                        <template x-if="cfg.descuentos && !edicion && !it.bonif">
                                            <label class="mt-1 flex items-center justify-end gap-1 text-[11px] font-semibold" :class="descuentoDe(it) > 0 ? 'text-amber-700' : 'text-slate-400'">
                                                Dscto. S/
                                                <input type="number" step="0.01" min="0" x-model="it.dscto" placeholder="0.00" title="Descuento a este producto (en soles)"
                                                       class="w-16 h-7 rounded-md border-slate-200 text-right text-xs font-bold" :class="descuentoDe(it) > 0 ? 'border-amber-300 bg-amber-50' : ''">
                                            </label>
                                        </template>
                                        <span x-show="descuentoDe(it) > 0" x-cloak class="block text-[11px] font-bold text-amber-800" x-text="'= ' + soles(totalDe(it))"></span>
                                    </td>
                                    <td x-show="cfg.bonificaciones" class="px-1 py-1.5 text-center">
                                        <input type="checkbox" x-model="it.bonif" :disabled="!it.id" :title="it.id ? 'Bonificación: va gratis' : 'Solo los productos se bonifican'"
                                               class="h-5 w-5 rounded border-slate-300 text-rose-600 focus:ring-rose-300">
                                    </td>
                                    <td class="pr-1 sm:pr-2">
                                        <button type="button" @click="quitar(i)" class="p-1.5 rounded-lg text-slate-300 hover:text-rose-600 hover:bg-rose-50" aria-label="Quitar línea">
                                            <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                                        </button>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <p x-show="!carrito.length" class="py-12 text-center text-slate-400">
                        Busca un producto o escanea su código para empezar.<br>
                        <span class="text-xs">Enter en cantidad → precio → vuelve al buscador</span>
                    </p>
                </div>
                <div class="px-4 py-3 border-t border-slate-100">
                    <label class="text-xs font-bold text-slate-500 uppercase">Observaciones</label>
                    <textarea x-model="observaciones" rows="1" maxlength="100" class="mt-1 w-full rounded-xl border-slate-200 text-sm focus:ring-indigo-300 focus:border-indigo-400"></textarea>
                </div>
            </section>
            </fieldset>

            {{-- Medios de pago (solo contado) --}}
            <section x-show="esContado" class="bg-white rounded-2xl shadow-sm p-4">
                <div class="flex flex-wrap items-end gap-2">
                    <label class="flex-1 min-w-[160px]">
                        <span class="text-xs font-bold text-slate-500 uppercase">Medio de pago</span>
                        <select x-model="nuevoMedio" class="mt-1 w-full h-11 rounded-xl border-slate-200 font-semibold">
                            <template x-for="m in cfg.medios" :key="m.id">
                                <option :value="m.id" x-text="m.nombre + (m.comision > 0 ? ' (+' + num(m.comision) + '%)' : '')"></option>
                            </template>
                        </select>
                    </label>
                    <label class="w-40">
                        <span class="text-xs font-bold text-slate-500 uppercase">Monto</span>
                        <input type="number" step="any" min="0" x-model.number="nuevoMonto" @keydown.enter.prevent="agregarMedio()" :placeholder="num(Math.max(0, diferencia))"
                               class="mt-1 w-full h-11 rounded-xl border-slate-200 text-right font-semibold">
                    </label>
                    <button type="button" @click="agregarMedio()" class="h-11 px-5 rounded-xl bg-emerald-500 hover:bg-emerald-600 text-white font-bold">+ Agregar</button>
                </div>

                <table class="w-full text-sm mt-3">
                    <thead class="text-xs uppercase text-slate-500 border-b border-slate-100">
                        <tr>
                            <th class="text-left py-2">Medio</th>
                            <th class="py-2 w-24 sm:w-32">Monto</th>
                            <th class="hidden sm:table-cell text-center py-2">% Com.</th>
                            <th class="hidden sm:table-cell text-right py-2">Comisión</th>
                            <th class="text-right py-2">Total</th>
                            <th class="w-8"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-50">
                        <template x-for="(m, i) in medios" :key="m.id">
                            <tr>
                                <td class="py-1.5 font-semibold">
                                    <span x-text="m.nombre"></span>
                                    <span x-show="m.auto" class="ml-1 text-[10px] font-semibold text-indigo-500 bg-indigo-50 px-1.5 py-0.5 rounded" title="Se ajusta solo con el resto del total">AUTO</span>
                                    <input x-show="String(m.nombre).toUpperCase() !== 'EFECTIVO'" type="text" maxlength="30" x-model="m.operacion" placeholder="N° operación"
                                           class="mt-1 block w-full max-w-[11rem] h-8 rounded-lg border-slate-200 text-xs font-normal uppercase">
                                </td>
                                <td class="py-1.5">
                                    <input type="number" step="any" min="0" :value="montoDe(m).toFixed(2)" @change="editarMonto(m, $event.target.value)"
                                           class="w-full h-9 rounded-lg border-slate-200 text-right font-semibold">
                                </td>
                                <td class="hidden sm:table-cell text-center py-1.5 text-slate-500" x-text="num(m.comision) + '%'"></td>
                                <td class="hidden sm:table-cell text-right py-1.5 text-rose-600" x-text="soles(comisionDe(m))"></td>
                                <td class="text-right py-1.5 font-semibold" x-text="soles(montoDe(m) + comisionDe(m))"></td>
                                <td class="text-right">
                                    <button type="button" @click="quitarMedio(i)" class="p-1 rounded text-slate-300 hover:text-rose-600" aria-label="Quitar medio">✕</button>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                    <tfoot>
                        <tr class="border-t border-slate-200">
                            <td class="pt-2 font-bold text-slate-500 uppercase text-xs">Total pagado</td>
                            <td colspan="4" class="pt-2 text-right text-lg font-extrabold whitespace-nowrap" x-text="soles(sumaMedios + comisionTotal)"></td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
                {{-- QR de cobro (Yape, Plin…): el cliente escanea; cuando el pago llega al celular del negocio, se cobra e imprime --}}
                <template x-for="m in medios.filter(x => x.qr && montoDe(x) > 0)" :key="'qr' + m.id">
                    <div class="mt-3 flex flex-wrap items-center gap-4 rounded-2xl bg-violet-50 ring-1 ring-violet-200 p-3">
                        <button type="button" @click="qrGrande = m" title="Mostrar en grande al cliente"><img :src="m.qr" alt="QR" class="h-32 w-32 rounded-xl bg-white object-contain ring-1 ring-violet-200"></button>
                        <div class="flex-1 min-w-[180px] space-y-2">
                            <p class="text-sm font-bold text-violet-900">Escanea con <span x-text="m.nombre"></span></p>
                            <p class="text-2xl font-black text-violet-700" x-text="soles(montoDe(m) + comisionDe(m))"></p>
                            <div class="flex flex-wrap gap-2">
                                <button type="button" @click="qrGrande = m" class="h-9 px-3 rounded-lg bg-white ring-1 ring-violet-300 text-violet-700 text-xs font-bold">⛶ Mostrar al cliente</button>
                                <button type="button" @click="registrar(true)" :disabled="procesando" class="h-9 px-3 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold disabled:opacity-50">✔ Ya pagó: cobrar e imprimir</button>
                            </div>
                            <p class="text-[11px] text-violet-600">Confirma en el celular del negocio que llegó el pago antes de cobrar.</p>
                        </div>
                    </div>
                </template>
                <p x-show="carrito.length && Math.abs(diferencia) > 0.009" x-cloak class="mt-2 rounded-lg bg-amber-50 text-amber-800 text-sm px-3 py-2">
                    <strong x-text="diferencia > 0 ? 'Falta por pagar:' : 'Excede el total por:'"></strong> <span x-text="soles(Math.abs(diferencia))"></span>
                </p>
            </section>

            {{-- Crédito: en una sola cuota (al vencimiento) o en varias, con su fecha y monto (van a SUNAT y salen impresas) --}}
            <section x-show="!esContado" x-cloak class="bg-white rounded-2xl shadow-sm p-4 space-y-3">
                <div class="flex flex-wrap items-center gap-2">
                    <p class="flex-1 text-xs font-bold text-slate-500 uppercase">Cuotas del crédito</p>
                    <label class="text-xs text-slate-500">Dividir en
                        <input type="number" min="2" max="36" x-model.number="nCuotas" class="w-16 h-9 rounded-lg border-slate-200 text-sm text-center"></label>
                    <label class="text-xs text-slate-500">cada
                        <input type="number" min="1" max="365" x-model.number="diasCuota" class="w-16 h-9 rounded-lg border-slate-200 text-sm text-center"> días</label>
                    <button type="button" @click="dividirCuotas()" class="h-9 px-3 rounded-lg bg-indigo-50 hover:bg-indigo-100 text-indigo-700 text-sm font-bold">Dividir</button>
                    <button type="button" @click="agregarCuota()" class="h-9 px-3 rounded-lg bg-slate-100 hover:bg-slate-200 text-sm font-bold">+ Cuota</button>
                </div>
                <p x-show="!cuotas.length" class="text-sm text-slate-500">Una sola cuota de <b x-text="soles(total)"></b> que vence el <b x-text="fecVen ? fecVen.split('-').reverse().join('/') : '—'"></b>.
                    Para pagar en partes, usa <b>Dividir</b> o <b>+ Cuota</b>.</p>
                <template x-for="(c, i) in cuotas" :key="i">
                    <div class="grid grid-cols-[2rem_1fr_1fr_2rem] items-center gap-2">
                        <span class="text-sm font-bold text-slate-500 text-center" x-text="i + 1"></span>
                        <input type="date" x-model="c.fecha" @change="sincronizarVencimiento()" :min="fechaEmision || cfg.hoy" class="h-10 rounded-xl border-slate-200 text-sm">
                        <input type="number" step="0.01" min="0.01" x-model.number="c.monto" class="h-10 rounded-xl border-slate-200 text-sm text-right font-semibold">
                        <button type="button" @click="quitarCuota(i)" class="text-slate-400 hover:text-rose-600 text-lg" title="Quitar">×</button>
                    </div>
                </template>
                <p x-show="cuotas.length" class="text-sm text-right" :class="Math.abs(sumaCuotas - total) > 0.009 ? 'text-rose-600 font-bold' : 'text-emerald-700 font-semibold'"
                   x-text="'Suman ' + soles(sumaCuotas) + ' de ' + soles(total) + (Math.abs(sumaCuotas - total) > 0.009 ? ' (deben ser iguales)' : ' ✔')"></p>
            </section>
        </div>

        {{-- ================= DERECHA: comprobante, cliente y totales ================= --}}
        <div class="lg:col-span-5 space-y-4 lg:sticky lg:top-0 min-w-0">

            <section class="bg-white rounded-2xl shadow-sm p-4 space-y-3">
                <div class="flex items-center justify-between">
                    <h2 class="text-xs font-bold text-slate-500 uppercase">Comprobante</h2>
                    @if ($turno)
                        <span class="flex items-center gap-2">
                            <span class="text-[11px] text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded-full font-semibold">Turno N° {{ $turno->turno }}</span>
                            <button type="button" @click="$dispatch('pausar-caja')" title="Dejar la caja en pausa (el turno sigue abierto)"
                                    class="text-[11px] font-bold text-slate-600 bg-slate-100 hover:bg-slate-200 px-2 py-0.5 rounded-full">⏸ Pausar</button>
                        </span>
                    @else
                        <span class="text-[11px] text-violet-700 bg-violet-50 px-2 py-0.5 rounded-full font-semibold">🧾 Vendedor: solo pedidos (la caja los cobra)</span>
                    @endif
                </div>
                <div class="grid gap-1.5 p-1 bg-slate-100 rounded-xl" :style="`grid-template-columns: repeat(${cfg.comprobantes.length}, minmax(0, 1fr))`">
                    <template x-for="c in cfg.comprobantes" :key="c.tdocod">
                        <button type="button" @click="elegirComprobante(c.tdocod)"
                                {{-- El elegido bien marcado (relleno de color y check), que se note aun en pantallas de baja resolución --}}
                                :class="tdocod === c.tdocod ? 'bg-indigo-600 text-white shadow-md ring-2 ring-indigo-300' : 'text-slate-500 hover:bg-white hover:text-slate-700'"
                                class="h-10 rounded-lg text-sm font-bold transition" :aria-pressed="tdocod === c.tdocod"
                                x-text="(tdocod === c.tdocod ? '✓ ' : '') + nombreComprobante(c.tdocod)"></button>
                    </template>
                </div>
                {{-- Vendedor (si varios venden en la misma PC), forma de pago y fechas en una sola fila --}}
                <div class="grid gap-2" :style="`grid-template-columns: repeat(${2 + (cfg.vendedores.length ? 1 : 0) + (esContado ? 0 : 1)}, minmax(0, 1fr))`">
                    <label x-show="cfg.vendedores.length" x-cloak>
                        <span class="text-xs font-semibold" :class="vendedor ? 'text-slate-500' : 'text-amber-700'">🧑‍💼 Vendedor</span>
                        <select x-model.number="vendedor" @change="guardarVendedor()" class="mt-1 w-full h-10 rounded-xl text-sm font-semibold"
                                :class="vendedor ? 'border-slate-200' : 'border-amber-400 bg-amber-50 ring-1 ring-amber-300'">
                            <option value="">¿Quién vendió?</option>
                            <template x-for="v in cfg.vendedores" :key="v.id"><option :value="v.id" x-text="v.nombre" :selected="v.id === vendedor"></option></template>
                        </select>
                    </label>
                    <label>
                        <span class="text-xs font-semibold text-slate-500">F. Pago</span>
                        <select x-model="estadopago" @change="cambioEstadoPago()" class="mt-1 w-full h-10 rounded-xl border-slate-200 text-sm font-semibold">
                            <template x-for="e in cfg.estadopagos" :key="e.cre_dia_id">
                                <option :value="e.cre_dia_id" x-text="e.cre_dia_nom" :selected="e.cre_dia_id == estadopago"></option>
                            </template>
                        </select>
                    </label>
                    <label>
                        <span class="text-xs font-semibold text-slate-500">F. Emisión</span>
                        <input type="date" x-model="fechaEmision" name="fecha_emision" class="mt-1 w-full h-10 rounded-xl border-slate-200 text-sm font-semibold focus:ring-2 focus:ring-indigo-300">
                    </label>
                    <label x-show="!esContado" x-cloak>
                        <span class="text-xs font-semibold text-slate-500">F. Vencim.</span>
                        <input type="date" x-model="fecVen" :min="cfg.hoy" class="mt-1 w-full h-10 rounded-xl border-slate-200 text-sm">
                    </label>
                </div>
                {{-- Detracción: en facturas, si la empresa tiene su cuenta del Banco de la Nación --}}
                <div x-show="tdocod === '01' && cfg.detraccion" x-cloak class="rounded-xl ring-1 px-3 py-2 space-y-2" :class="detrUsar ? 'ring-amber-300 bg-amber-50' : 'ring-slate-200'">
                    <label class="flex items-center gap-2 text-sm font-semibold text-slate-700 cursor-pointer">
                        <input type="checkbox" :checked="detrUsar" @change="detr.tocado = true; detr.usar = $event.target.checked" class="rounded text-amber-600">
                        Detracción
                        <span x-show="detrUsar" class="ml-auto text-xs font-bold text-amber-800" x-text="'S/ ' + detrMonto.toFixed(2) + ' · neto ' + soles(total - detrMonto)"></span>
                    </label>
                    <select x-show="detrUsar" x-model="detr.codigo" class="w-full h-9 rounded-lg border-amber-200 text-xs">
                        <option value="">— Bien o servicio —</option>
                        <template x-for="(v, k) in (cfg.detraccion ? cfg.detraccion.catalogo : {})" :key="k">
                            <option :value="k" x-text="k + ' · ' + v[0] + ' (' + v[1] + '%)'" :selected="k === detr.codigo"></option>
                        </template>
                    </select>
                </div>
                {{-- Contingencia: pasar al sistema una factura o boleta que se hizo en papel (sin luz ni internet); solo si la empresa la usa --}}
                @if ($turno && \App\Support\Contingencia::activa((string) auth()->user()->IdEmpresa))
                    <div x-show="['01', '03'].includes(tdocod)" class="rounded-xl ring-1 px-3 py-2" :class="contingencia.activa ? 'ring-violet-300 bg-violet-50' : 'ring-slate-200'">
                        <label class="flex items-center gap-2 text-sm font-semibold text-slate-700 cursor-pointer">
                            <input type="checkbox" x-model="contingencia.activa" class="rounded text-violet-600">
                            📝 Comprobante en papel (contingencia)
                        </label>
                        <div x-show="contingencia.activa" x-cloak class="mt-2 grid grid-cols-2 gap-2">
                            <label class="text-xs font-semibold text-slate-500">Serie impresa
                                <input x-model="contingencia.serie" maxlength="4" inputmode="numeric" placeholder="0001" class="mt-1 w-full h-9 rounded-lg border-slate-200 text-sm font-bold"></label>
                            <label class="text-xs font-semibold text-slate-500">N° impreso
                                <input type="number" min="1" x-model="contingencia.numero" class="mt-1 w-full h-9 rounded-lg border-slate-200 text-sm font-bold"></label>
                            <p class="col-span-2 text-[11px] text-violet-700">Pon la fecha del papel en F. Emisión. Se envía a SUNAT como electrónico con esa misma serie y número (si pasó el plazo, SUNAT lo acepta con observaciones).</p>
                        </div>
                    </div>
                @endif
            </section>

            <section class="bg-white rounded-2xl shadow-sm p-4 space-y-2">
                <div class="flex items-center justify-between">
                    <h2 class="text-xs font-bold text-slate-500 uppercase">Cliente</h2>
                    <button type="button" @click="nuevoCliente()" class="text-xs font-bold px-3 py-1.5 rounded-lg bg-emerald-500 hover:bg-emerald-600 text-white">Nuevo cliente</button>
                </div>
                <div class="flex gap-2">
                    <select x-model="cliente.tdicod" class="h-10 w-28 shrink-0 rounded-xl border-slate-200 text-sm" aria-label="Tipo de documento">
                        <template x-for="d in cfg.documentos" :key="d.tdicod">
                            <option :value="d.tdicod" x-text="d.tdides" :selected="d.tdicod === cliente.tdicod"></option>
                        </template>
                    </select>
                    <input x-ref="doc" type="text" inputmode="numeric" maxlength="15" x-model="cliente.num" @focus="if (esPortador) $event.target.select()"
                           @input="autoBuscarDoc()" @keydown.enter.prevent="buscarDoc()" @blur="blurDoc()"
                           placeholder="DNI / RUC" class="flex-1 min-w-0 h-10 rounded-xl border-slate-200 font-semibold" aria-label="Número de documento">
                    <button type="button" @click="buscarDoc()" :disabled="buscandoDoc" class="h-10 w-10 shrink-0 rounded-xl bg-indigo-600 text-white flex items-center justify-center disabled:opacity-60" aria-label="Buscar documento">
                        <svg x-show="!buscandoDoc" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z"/></svg>
                        <span x-show="buscandoDoc" x-cloak class="w-4 h-4 border-2 border-white border-t-transparent rounded-full animate-spin"></span>
                    </button>
                </div>
                <div class="relative" @click.outside="sugerencias = []">
                    <input type="text" x-model="cliente.nom" @input.debounce.250ms="sugerirClientes()" @focus="if (esPortador) $event.target.select()"
                           @keydown.arrow-down.prevent="sugActiva = Math.min(sugActiva + 1, sugerencias.length - 1)"
                           @keydown.arrow-up.prevent="sugActiva = Math.max(sugActiva - 1, 0)"
                           @keydown.enter.prevent="sugerencias[sugActiva] && usarCliente(sugerencias[sugActiva])"
                           placeholder="Nombre o razón social (escribe para buscar)" autocomplete="off"
                           class="w-full h-10 rounded-xl border-slate-200 text-sm uppercase font-semibold" aria-label="Nombre o razón social">
                    <ul x-show="sugerencias.length" x-cloak class="absolute z-20 left-0 right-0 mt-1 bg-white rounded-xl shadow-xl ring-1 ring-black/5 max-h-56 overflow-y-auto">
                        <template x-for="(c, i) in sugerencias" :key="c.num">
                            <li @mousedown.prevent="usarCliente(c)" :class="i === sugActiva ? 'bg-indigo-50' : ''" class="px-3 py-2 cursor-pointer border-b border-slate-50 last:border-0">
                                <p class="text-sm font-semibold" x-text="c.nom"></p>
                                <p class="text-xs text-slate-400" x-text="(c.tdicod === '6' ? 'RUC ' : 'DOC ') + c.num"></p>
                            </li>
                        </template>
                    </ul>
                </div>
                <input type="text" x-model="cliente.dir" placeholder="Dirección" maxlength="150" list="pv_dirs_cliente" @focus="cliente.dirs && cliente.dirs.length > 1 && $event.target.select()"
                       class="w-full h-10 rounded-xl border-slate-200 text-sm" aria-label="Dirección">
                <datalist id="pv_dirs_cliente"><template x-for="d in (cliente.dirs || [])" :key="d"><option :value="d"></option></template></datalist>
                <p x-show="cliente.dirs && cliente.dirs.length > 1" x-cloak class="mt-0.5 text-[11px] text-indigo-600" x-text="'🏢 ' + cliente.dirs.length + ' direcciones: toca el campo para elegir la sucursal'"></p>
                <p x-show="msgCliente.texto" x-cloak class="text-xs" :class="msgCliente.ok ? 'text-emerald-600' : 'text-rose-600'" x-text="msgCliente.texto"></p>
                {{-- Lo que debe el cliente y su límite de crédito --}}
                <p x-show="cliente.credito && (cliente.credito.deuda > 0 || cliente.credito.limite > 0 || cliente.credito.sin_credito)" x-cloak class="text-xs font-semibold"
                   :class="cliente.credito && (cliente.credito.vencido > 0 || cliente.credito.sin_credito || (cliente.credito.limite > 0 && cliente.credito.deuda + total > cliente.credito.limite)) ? 'text-rose-600' : 'text-slate-500'"
                   x-text="cliente.credito ? ('Debe ' + soles(cliente.credito.deuda) + (cliente.credito.vencido > 0 ? ' · vencido ' + soles(cliente.credito.vencido) : '')
                        + (cliente.credito.limite > 0 ? ' · límite ' + soles(cliente.credito.limite) + ' · disponible ' + soles(cliente.credito.disponible) : '') + (cliente.credito.sin_credito ? ' · SIN CRÉDITO' : '')) : ''"></p>
            </section>

            <section class="bg-white rounded-2xl shadow-sm p-4">
                {{-- Descuento a la venta (si la sucursal lo permite) --}}
                <template x-if="cfg.descuentos && !edicion">
                    <div class="mb-3 rounded-xl ring-1 px-3 py-2" :class="montoDescuento > 0 || descuentoProductos > 0 ? 'ring-amber-300 bg-amber-50' : 'ring-slate-200'">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-sm font-bold text-slate-700">🏷️ Descuento</span>
                            <select x-model="descuento.tipo" class="h-9 rounded-lg border-slate-200 text-sm font-bold" aria-label="Tipo de descuento">
                                <option value="S">S/</option><option value="P">%</option>
                            </select>
                            <input type="number" step="0.01" min="0" x-model="descuento.valor" placeholder="0.00" aria-label="Descuento"
                                   class="w-24 h-9 rounded-lg border-slate-200 text-right font-bold">
                            <input type="text" x-model="descuento.motivo" maxlength="80" placeholder="Motivo (opcional)" aria-label="Motivo del descuento"
                                   class="flex-1 min-w-[8rem] h-9 rounded-lg border-slate-200 text-sm">
                        </div>
                        <p x-show="montoDescuento > 0" class="mt-1 text-xs font-semibold text-amber-800"
                           x-text="'Venta ' + soles(bruto) + ' − descuento ' + soles(montoDescuento) + ' (' + porcentajeDescuento.toFixed(1) + '%) = ' + soles(base)"></p>
                        <p x-show="descuentoProductos > 0" class="mt-1 text-xs font-semibold text-amber-800" x-text="'Descuento por productos: ' + soles(descuentoProductos)"></p>
                        <label x-show="pideClaveDescuento" class="mt-1 flex items-center gap-2 text-xs text-rose-700 font-semibold">
                            <span x-text="textoClaveDescuento"></span>: clave del administrador
                            <input type="password" x-model="descuento.clave" autocomplete="off" class="h-8 w-40 rounded-lg border-rose-200 text-sm">
                        </label>
                    </div>
                </template>
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                    <div>
                        <p class="text-xs font-semibold text-slate-500">Total</p>
                        <p class="text-2xl font-extrabold text-indigo-700" x-text="num2(total)"></p>
                    </div>
                    <div>
                        <p class="text-xs font-semibold text-slate-500">Comisión (+)</p>
                        <p class="text-2xl font-extrabold" :class="comisionTotal > 0 ? 'text-rose-600' : 'text-slate-300'" x-text="num2(comisionTotal)"></p>
                    </div>
                    <label>
                        <span class="text-xs font-semibold text-slate-500">Paga con</span>
                        <input type="number" step="any" min="0" x-model.number="paga" placeholder="0.00" :disabled="!esContado"
                               class="w-full h-10 rounded-xl border-2 border-emerald-300 text-right text-lg font-bold focus:ring-emerald-200 focus:border-emerald-500 disabled:bg-slate-50">
                    </label>
                    <div>
                        <p class="text-xs font-semibold text-slate-500">Vuelto</p>
                        <p class="text-2xl font-extrabold" :class="paga > 0 && paga < total ? 'text-rose-600' : 'text-emerald-600'" x-text="paga > 0 ? num2(paga - total) : '0.00'"></p>
                    </div>
                </div>

                <div class="grid grid-cols-2 {{ $soloPedido ? '' : ($separados ? 'sm:grid-cols-5' : 'sm:grid-cols-4') }} gap-2 mt-4">
                    @unless ($soloPedido)
                    <button type="button" @click="registrar(true)" :disabled="procesando"
                            class="h-14 rounded-xl bg-emerald-500 hover:bg-emerald-600 text-white font-extrabold tracking-wide shadow disabled:opacity-50">
                        IMPRIMIR<span class="block text-[10px] font-semibold opacity-80">F9</span>
                    </button>
                    <button type="button" @click="registrar(false)" :disabled="procesando"
                            class="h-14 rounded-xl bg-sky-600 hover:bg-sky-700 text-white font-extrabold tracking-wide shadow disabled:opacity-50">
                        REGISTRAR<span class="block text-[10px] font-semibold opacity-80">F10</span>
                    </button>
                    @endunless
                    <button type="button" @click="guardarProforma()" :disabled="procesando || edicion" title="Guardar como proforma (no emite comprobante)"
                            class="h-14 rounded-xl bg-violet-600 hover:bg-violet-700 text-white font-extrabold tracking-wide shadow disabled:opacity-50">
                        <span x-text="proformaId ? 'GUARDAR {{ $soloPedido ? 'PEDIDO' : 'PROF.' }}' : '{{ $soloPedido ? 'GUARDAR PEDIDO' : 'PROFORMA' }}'"></span><span class="block text-[10px] font-semibold opacity-80">F8</span>
                    </button>
                    @if ($separados && ! $soloPedido)
                        {{-- Separar (apartado): deja un adelanto y el producto queda reservado hasta que termine de pagar --}}
                        <button type="button" @click="abrirSeparar()" :disabled="procesando || edicion" title="El cliente deja un adelanto y se lo lleva cuando termine de pagar"
                                class="h-14 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-extrabold tracking-wide shadow disabled:opacity-50">
                            SEPARAR<span class="block text-[10px] font-semibold opacity-80">apartado</span>
                        </button>
                    @endif
                    <button type="button" @click="cancelar()" :disabled="procesando"
                            class="h-14 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-extrabold tracking-wide shadow disabled:opacity-50">
                        CANCELAR
                    </button>
                </div>
                {{-- Puntos del cliente (fidelización): debajo de los botones para no dejar un hueco entre ellos. Solo al cobrar (no al tomar pedidos) --}}
                @unless ($soloPedido)
                    <div data-fidelizacion data-doc="cliente.num" data-total="total" class="mt-3 empty:hidden"></div>
                @endunless
                <p x-show="procesando" x-cloak class="text-center text-sm text-slate-500 mt-2">Registrando…</p>

                {{-- La proforma recién guardada, en pantalla: verla, imprimirla otra vez o abrirla en A4 para descargarla --}}
                <template x-if="verProforma && ultimaProforma">
                    <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4" @click.self="verProforma = false" @keydown.escape.window="verProforma = false">
                        <div class="w-full max-w-lg bg-white rounded-2xl shadow-2xl overflow-hidden flex flex-col max-h-[92vh]">
                            <div class="flex items-center gap-3 px-4 py-3 bg-violet-600 text-white">
                                <p class="flex-1 font-bold">📄 Proforma <span x-text="ultimaProforma.numero"></span> · <span x-text="soles(ultimaProforma.total)"></span></p>
                                <button type="button" @click="verProforma = false" class="text-2xl leading-none text-white/80 hover:text-white" aria-label="Cerrar">×</button>
                            </div>
                            <p x-show="ultimaProforma.impresora" class="px-4 py-2 text-sm bg-emerald-50 text-emerald-800">🖨 Ya se mandó a la impresora <strong x-text="ultimaProforma.impresora"></strong>.</p>
                            <iframe :src="ultimaProforma.imprimir + '?embebida=1'" class="w-full flex-1 min-h-[55vh] bg-slate-100" title="Proforma"></iframe>
                            <div class="flex flex-wrap justify-end gap-2 px-4 py-3 border-t border-slate-100">
                                <a :href="ultimaProforma.imprimir + '?formato=A4'" target="_blank" class="h-10 px-4 inline-flex items-center rounded-xl bg-slate-100 text-slate-700 text-sm font-semibold hover:bg-slate-200">Ver en A4 / descargar</a>
                                <button type="button" @click="imprimirProforma()" class="h-10 px-4 rounded-xl bg-violet-600 text-white text-sm font-bold hover:bg-violet-700">🖨 Imprimir</button>
                                <button type="button" @click="verProforma = false" class="h-10 px-4 rounded-xl bg-slate-900 text-white text-sm font-bold">Listo</button>
                            </div>
                        </div>
                    </div>
                </template>

                {{-- Última proforma (en Tomar Pedido no: el pedido no se imprime) --}}
                <template x-if="ultimaProforma && !PV.modoPedido">
                    <div class="mt-3 flex items-center justify-between gap-2 rounded-xl bg-violet-50 px-3 py-2 text-sm">
                        <span class="text-violet-800">Proforma: <strong x-text="ultimaProforma.numero"></strong> · <span x-text="soles(ultimaProforma.total)"></span></span>
                        <span class="flex gap-2 shrink-0">
                            <button type="button" @click="imprimirProforma()" class="text-xs font-semibold text-violet-700 hover:underline">Imprimir</button>
                            <button type="button" @click="verProforma = true" class="text-xs font-semibold text-violet-700 hover:underline">Ver</button>
                            <a href="{{ route('proformas.index') }}" class="text-xs font-semibold text-violet-700 hover:underline">Todas</a>
                        </span>
                    </div>
                </template>

                {{-- Última venta --}}
                <template x-if="ultima">
                    <div class="mt-3 flex items-center justify-between gap-2 rounded-xl bg-slate-50 px-3 py-2 text-sm">
                        <span class="text-slate-600">Última: <strong x-text="ultima.numero"></strong> · <span x-text="soles(ultima.total)"></span>
                            <template x-if="ultima.vuelto > 0"><span class="text-emerald-600 font-semibold" x-text="' · Vuelto ' + soles(ultima.vuelto)"></span></template>
                        </span>
                        <span class="flex gap-2 shrink-0">
                            <button type="button" @click="imprimirUltima()" class="text-xs font-semibold text-indigo-700 hover:underline">Reimprimir</button>
                            <a :href="ultima.ticket.replace('embed=1', 'embed=0')" target="_blank" class="text-xs font-semibold text-indigo-700 hover:underline">Ver</a>
                        </span>
                    </div>
                </template>
            </section>
        </div>
    </div>

    {{-- Modal: elegir presentación al seleccionar un producto que se vende de varias formas --}}
    <div x-show="elegir" x-cloak class="fixed inset-0 z-[70] bg-slate-900/60 flex items-center justify-center p-4" @click.self="cerrarElegir()">
        <div x-show="elegir" x-transition class="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden">
            <div class="px-6 pt-5 pb-3 flex items-center gap-4">
                <template x-if="cfg.fotos && elegir?.p.imagen">
                    <img :src="elegir.p.imagen" alt="" class="w-20 h-20 shrink-0 rounded-2xl object-cover bg-slate-100 ring-1 ring-slate-200">
                </template>
                <div class="min-w-0">
                    <p class="text-xs font-bold uppercase tracking-wide text-indigo-600">¿Cómo lo vendes?</p>
                    <p class="text-xl font-extrabold text-slate-800 leading-tight" x-text="elegir?.p.nombre"></p>
                    <p class="text-xs text-slate-400 mt-1">Flechas + Enter, o el número de la opción · Esc para cancelar</p>
                </div>
            </div>
            <template x-if="!cfg.soloPresentaciones">
            <div class="px-4 pb-4 space-y-2 max-h-[60vh] overflow-y-auto">
                <template x-for="(op, i) in (elegir?.opciones || [])" :key="i">
                    <button type="button" @click="elegirOpcion(i)" @mouseenter="elegirActivo = i"
                            :class="i === elegirActivo ? 'bg-indigo-600 text-white ring-4 ring-indigo-200' : 'bg-slate-50 text-slate-800 hover:bg-slate-100'"
                            class="w-full flex items-center gap-4 px-4 py-3 rounded-2xl text-left transition">
                        <span class="w-9 h-9 shrink-0 rounded-xl flex items-center justify-center font-extrabold"
                              :class="i === elegirActivo ? 'bg-white/20' : 'bg-white shadow-sm text-indigo-600'" x-text="i + 1"></span>
                        <span class="flex-1 min-w-0">
                            <span class="block text-lg font-bold leading-tight" x-text="op ? op.nombre : (elegir?.p.unidad || 'Unidad')"></span>
                            <span class="block text-xs opacity-75"
                                  x-text="(op && !op.alterno ? 'Trae ' + num(op.factor) + ' ' + (elegir?.p.unidad || '') : (op ? (elegir?.p.unidad || 'Unidad') + ' a otro precio' : 'Unidad base'))
                                          + (elegir?.p.stock !== null && elegir?.p.stock !== undefined ? ' · Stock ' + num((elegir.p.stock) / (op ? op.factor : 1)) : '')"></span>
                        </span>
                        <span class="text-xl font-extrabold whitespace-nowrap" x-text="soles(op ? op.precio : elegir?.p.precio)"></span>
                    </button>
                </template>
            </div>
            </template>
            <template x-if="cfg.soloPresentaciones">
            {{-- Tabla compacta como el sistema antiguo: unidad de medida, factor, precios y stock de cada forma de venta --}}
            <div class="px-4 pb-4 max-h-[60vh] overflow-y-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-[11px] font-bold uppercase text-slate-400 border-b border-slate-200">
                            <th class="py-1.5 pl-2 text-left w-8">#</th>
                            <th class="py-1.5 text-left">U.M.</th>
                            <th class="py-1.5 text-right">Factor</th>
                            <th class="py-1.5 text-right">Precio</th>
                            <th x-show="elegirTiene('precio2')" class="py-1.5 text-right">May.</th>
                            <th x-show="elegirTiene('precio3')" class="py-1.5 text-right">Esp.</th>
                            <th class="py-1.5 pr-2 text-right">Stock</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="(op, i) in (elegir?.opciones || [])" :key="i">
                            <tr @click="elegirOpcion(i)" @mouseenter="elegirActivo = i"
                                :class="i === elegirActivo ? 'bg-indigo-600 text-white' : 'hover:bg-slate-50 text-slate-700'"
                                class="cursor-pointer border-b border-slate-100 last:border-0">
                                <td class="py-2 pl-2 font-bold" :class="i === elegirActivo ? '' : 'text-indigo-600'" x-text="i + 1"></td>
                                <td class="py-2">
                                    <span class="font-bold" x-text="op && !op.alterno ? (op.unidad || op.nombre) : (elegir?.p.unidad || 'Unidad')"></span>
                                    <span x-show="op && op.alterno" class="text-xs opacity-75" x-text="' · ' + (op?.nombre || 'otro precio')"></span>
                                    <span x-show="op && !op.alterno && op.nombre && op.nombre !== elegir?.p.nombre" class="block text-[11px] opacity-75 leading-tight" x-text="op?.nombre"></span>
                                </td>
                                <td class="py-2 text-right" x-text="num(op ? op.factor : 1)"></td>
                                <td class="py-2 text-right font-extrabold whitespace-nowrap" x-text="soles(op ? op.precio : elegir?.p.precio)"></td>
                                <td x-show="elegirTiene('precio2')" class="py-2 text-right whitespace-nowrap" x-text="op?.precio2 ? soles(op.precio2) : ''"></td>
                                <td x-show="elegirTiene('precio3')" class="py-2 text-right whitespace-nowrap" x-text="op?.precio3 ? soles(op.precio3) : ''"></td>
                                <td class="py-2 pr-2 text-right" x-text="elegir?.p.stock !== null && elegir?.p.stock !== undefined ? num(elegir.p.stock / (op ? op.factor : 1)) : ''"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            </template>
        </div>
    </div>

    {{-- Modal: cantidad y precio antes de pasar al detalle (Enter avanza; al agregar el cursor vuelve al buscador) --}}
    <template x-if="pedir">
    <div class="fixed inset-0 z-[70] bg-slate-900/60 flex items-center justify-center p-4" @click.self="cerrarPedir()">
        <form @submit.prevent="confirmarPedir()" class="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden">
            <div class="px-6 pt-5 pb-3 bg-indigo-600 text-white flex items-center gap-4">
                <template x-if="cfg.fotos && pedir?.p.imagen">
                    <img :src="pedir.p.imagen" alt="" class="w-20 h-20 shrink-0 rounded-2xl object-cover bg-white ring-2 ring-white/40">
                </template>
                <div class="min-w-0">
                    <p class="text-xs font-bold uppercase tracking-wide text-indigo-200">Ingresar cantidad y precio</p>
                    <p class="text-xl font-extrabold leading-tight" x-text="pedir?.p.nombre"></p>
                    <p class="text-sm text-indigo-100" x-text="pedir?.detalle + (pedir?.p.stock !== null && pedir?.p.stock !== undefined ? ' · Stock ' + num(pedir.p.stock / (pedir.pres ? pedir.pres.factor : 1)) : '')"></p>
                </div>
            </div>
            {{-- Varias sucursales: el stock de este producto en las otras tiendas (se abre solo si aquí no hay) --}}
            <template x-if="cfg.rutas.stockOtras && pedir?.p.id">
                <div class="px-6 pt-4 -mb-2">
                    <button type="button" x-show="!pedir.otras" @click="verOtrasTiendas()" class="text-sm font-bold text-indigo-700 hover:underline">🏬 Ver stock en otras tiendas <span class="text-xs font-semibold text-slate-400">F7</span></button>
                    <div x-show="pedir.otras" class="rounded-2xl bg-slate-50 ring-1 ring-slate-200 p-3 text-sm">
                        <p class="mb-1 text-xs font-bold uppercase text-slate-500">🏬 Otras tiendas</p>
                        <p x-show="pedir.otras?.cargando" class="text-slate-400">Buscando…</p>
                        <p x-show="pedir.otras?.error" class="text-rose-600 font-semibold" x-text="pedir.otras?.error"></p>
                        <template x-for="s in (pedir.otras?.lista || [])" :key="s.sucursal">
                            <div class="flex items-center gap-3 py-1.5 border-t border-slate-200 first-of-type:border-0">
                                <span class="flex-1 min-w-0">
                                    <span class="block font-bold text-slate-800" x-text="s.sucursal"></span>
                                    <span class="block text-xs text-slate-500 truncate" x-text="[s.direccion, s.telefono ? '☎ ' + s.telefono : ''].filter(Boolean).join(' · ')"></span>
                                </span>
                                <span class="text-xs text-slate-500" x-text="soles(s.precio)"></span>
                                <span class="px-2.5 py-1 rounded-full text-sm font-extrabold" :class="s.stock > 0 ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-500'"
                                      x-text="num(s.stock)"></span>
                            </div>
                        </template>
                        <p x-show="pedir.otras && !pedir.otras.cargando && !pedir.otras.error && !pedir.otras.lista.length" class="text-slate-400">No está en otras tiendas.</p>
                    </div>
                </div>
            </template>
            <div class="p-6 grid grid-cols-2 gap-4">
                <label class="block">
                    <span class="text-xs font-bold uppercase text-slate-500">Cantidad</span>
                    <span x-show="pedir?.porPeso" x-cloak class="ml-1 normal-case text-xs font-bold" :class="balanza.estable ? 'text-emerald-600' : 'text-amber-600'"
                          x-text="balanza.estable ? '⚖ de la balanza' : '⚖ pesando…'"></span>
                    <input id="pedir-cantidad" type="number" step="any" min="0.001" x-model.number="pedir.cantidad" @focus="$event.target.select()" @input="pedir.aMano = true; pedir.importe = null"
                           @keydown.enter.prevent="cfg.editarPrecio ? enfocar('pedir-precio') : confirmarPedir()"
                           class="mt-1 w-full h-16 rounded-2xl border-2 border-indigo-300 text-center text-3xl font-extrabold text-slate-800 focus:ring-4 focus:ring-indigo-200 focus:border-indigo-500">
                </label>
                <label class="block">
                    <span class="text-xs font-bold uppercase text-slate-500">Precio <span x-show="cfg.editarPrecio && (!cfg.puedeBajar || !cfg.puedeSubir)" class="normal-case font-normal" x-text="cfg.puedeBajar ? '(solo se puede bajar)' : '(solo se puede subir)'"></span></span>
                    <input id="pedir-precio" type="number" step="any" min="0" x-model.number="pedir.precio" :readonly="!cfg.editarPrecio" @focus="$event.target.select()"
                           @input="pedir.importe !== null && pedirPorTotal(pedir.importe)"
                           @keydown.enter.prevent="confirmarPedir()"
                           :class="cfg.editarPrecio ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-slate-200 bg-slate-100 text-slate-500 cursor-not-allowed'"
                           class="mt-1 w-full h-16 rounded-2xl border-2 text-center text-3xl font-extrabold focus:ring-4 focus:ring-amber-200">
                </label>
                {{-- "Deme 9 soles": se escribe el total y sale la cantidad --}}
                <label class="col-span-2 flex items-center justify-end gap-3 text-lg text-slate-500">Total S/
                    <input id="pedir-total" type="number" step="0.01" min="0" :value="pedirTotal.toFixed(2)" @focus="$event.target.select()" title="Escribe el total y se calcula la cantidad"
                           @change="pedirPorTotal($event.target.value); $event.target.value = pedirTotal.toFixed(2)"
                           @keydown.enter.prevent="pedirPorTotal($event.target.value); confirmarPedir()"
                           class="w-40 h-12 rounded-2xl border-2 border-slate-200 text-right text-2xl font-extrabold text-slate-800 focus:ring-4 focus:ring-indigo-200 focus:border-indigo-500">
                </label>
            </div>
            <div class="px-6 pb-6 grid grid-cols-2 gap-3">
                <button type="submit" class="h-14 rounded-2xl bg-emerald-600 hover:bg-emerald-700 text-white text-lg font-extrabold">✓ Agregar a la lista</button>
                <button type="button" @click="cerrarPedir()" class="h-14 rounded-2xl bg-rose-500 hover:bg-rose-600 text-white text-lg font-extrabold">✕ Cancelar <span class="text-xs font-semibold opacity-80">Esc</span></button>
            </div>
        </form>
    </div>
    </template>

    {{-- Separar: adelanto, medio, hasta cuándo lo recoge y su celular (el cliente ya está en la venta) --}}
    <template x-if="separado">
        <div class="fixed inset-0 z-[70] bg-slate-900/60 flex items-center justify-center p-4" @click.self="separado = null" @keydown.escape.window="separado = null">
            <form @submit.prevent="separar(true)" class="bg-white rounded-3xl shadow-2xl w-full max-w-md overflow-hidden">
                <div class="px-6 py-4 bg-amber-500 text-white">
                    <p class="text-xl font-extrabold">📦 Separar para <span x-text="cliente.nom"></span></p>
                    <p class="text-sm text-amber-50">Total <b x-text="soles(total)"></b> · el producto queda reservado y se entrega cuando termine de pagar.</p>
                </div>
                <div class="p-6 grid grid-cols-2 gap-3">
                    <label class="col-span-2 block text-xs font-bold uppercase text-slate-500">Adelanto que deja
                        <input id="separar-adelanto" type="number" step="0.01" min="0.01" x-model="separado.adelanto" class="mt-1 w-full h-14 rounded-2xl border-2 border-amber-300 text-center text-3xl font-extrabold"></label>
                    <label class="block text-xs font-bold uppercase text-slate-500">Paga con
                        <select x-model.number="separado.medio" class="mt-1 w-full h-11 rounded-xl border-slate-300 text-sm">
                            <template x-for="m in cfg.medios" :key="m.id"><option :value="m.id" x-text="m.nombre"></option></template>
                        </select></label>
                    <label class="block text-xs font-bold uppercase text-slate-500">Recoge hasta
                        <input type="date" x-model="separado.vence" :min="cfg.hoy" class="mt-1 w-full h-11 rounded-xl border-slate-300 text-sm"></label>
                    <label class="col-span-2 block text-xs font-bold uppercase text-slate-500">Celular (para avisarle por WhatsApp)
                        <input x-model="separado.telefono" inputmode="tel" maxlength="15" placeholder="987654321" class="mt-1 w-full h-11 rounded-xl border-slate-300 text-sm"></label>
                    <p class="col-span-2 text-right text-lg text-slate-500">Falta <b class="text-2xl text-rose-600" x-text="soles(Math.max(total - (Number(separado.adelanto) || 0), 0))"></b></p>
                </div>
                <div class="px-6 pb-6 grid grid-cols-2 gap-3">
                    <button :disabled="procesando" class="h-14 rounded-2xl bg-amber-500 hover:bg-amber-600 text-white text-lg font-extrabold disabled:opacity-50">📦 Separar e imprimir</button>
                    <button type="button" @click="separado = null" class="h-14 rounded-2xl bg-slate-200 text-slate-700 text-lg font-extrabold">Cancelar</button>
                </div>
            </form>
        </div>
    </template>

    {{-- Impresión del ticket sin salir de la pantalla --}}
    <iframe x-ref="impresion" class="hidden" title="Impresión"></iframe>

    {{-- Avisos --}}
    <div class="fixed top-16 right-4 z-[80] flex flex-col items-end gap-2 pointer-events-none">
        <template x-for="t in avisos" :key="t.id">
            <div class="pointer-events-auto max-w-sm rounded-xl px-4 py-3 text-sm font-semibold shadow-xl"
                 :class="t.tipo === 'error' ? 'bg-rose-600 text-white' : (t.tipo === 'ok' ? 'bg-emerald-600 text-white' : 'bg-slate-800 text-white')"
                 x-text="t.texto"></div>
        </template>
    </div>

    {{-- QR en grande para mostrarlo al cliente --}}
    <div x-show="qrGrande" x-cloak class="fixed inset-0 z-[70] flex items-center justify-center bg-slate-900/80 p-4" @click.self="qrGrande = null" @keydown.escape.window="qrGrande = null">
        <div class="w-full max-w-md rounded-3xl bg-white p-6 text-center shadow-2xl">
            <p class="text-lg font-bold text-slate-700">Escanea con <span x-text="qrGrande?.nombre"></span></p>
            <p class="text-4xl font-black text-violet-700 my-2" x-text="qrGrande ? soles(montoDe(qrGrande) + comisionDe(qrGrande)) : ''"></p>
            <img :src="qrGrande?.qr" alt="QR de cobro" class="mx-auto w-full max-w-xs rounded-2xl ring-1 ring-slate-200 object-contain">
            <div class="mt-5 flex gap-2">
                <button type="button" @click="qrGrande = null" class="flex-1 h-12 rounded-xl bg-slate-100 font-bold text-slate-700">Cerrar</button>
                <button type="button" @click="qrGrande = null; registrar(true)" :disabled="procesando" class="flex-1 h-12 rounded-xl bg-emerald-600 font-bold text-white disabled:opacity-50">✔ Ya pagó: cobrar e imprimir</button>
            </div>
        </div>
    </div>
    @if ($modoPedido ?? false)
        {{-- Pedido guardado: su número del día, grande, para decírselo al cliente --}}
        <div x-show="pedidoGuardado" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
             x-effect="pedidoGuardado && $nextTick(() => $refs.okPedido && $refs.okPedido.focus())">
            <div class="w-full max-w-sm rounded-3xl bg-white p-8 text-center shadow-2xl">
                <p class="text-lg font-bold text-slate-600" x-text="pedidoGuardado && pedidoGuardado.editada ? '✔ Pedido actualizado' : '✔ Pedido guardado'">✔ Pedido guardado</p>
                <p class="text-xs font-semibold uppercase tracking-widest text-slate-400 mt-3">Número de pedido</p>
                <p class="text-8xl font-black leading-none text-indigo-600" x-text="pedidoGuardado && pedidoGuardado.pedido"></p>
                <p class="mt-3 text-slate-600">Total <b x-text="soles(pedidoGuardado ? pedidoGuardado.total : 0)"></b></p>
                <button type="button" x-ref="okPedido" @click="pedidoGuardado = null; $nextTick(() => $refs.buscador.focus())"
                        class="mt-6 h-12 w-full rounded-2xl bg-indigo-600 text-white font-bold hover:bg-indigo-700">Nuevo pedido</button>
            </div>
        </div>
    @endif
</div>
@unless ($soloPedido)
    @include('empresas.pos.partials.pausa', ['pausa' => $pausa ?? null, 'inactividad' => (int) ($negocio->pausa_inactividad ?? 0)])
@endunless
@unless ($soloPedido)
<script src="{{ asset('js/fidelizacion-pos.js') }}?v={{ filemtime(public_path('js/fidelizacion-pos.js')) }}" data-previa="{{ route('fidelizacion.previa') }}" data-reservar="{{ route('fidelizacion.reservar') }}" data-csrf="{{ csrf_token() }}"></script>
@endunless
@endsection

@push('scripts')
<script>
    window.PV = {
        usuario: @json(auth()->user()->IdUsuario),
        // Solo el administrador cambia el precio de los productos (las líneas libres siempre se escriben)
        // Todos pueden SUBIR el precio; BAJARLO solo con el permiso «Bajar el precio de lista» (el servidor también lo valida)
        // Subir y bajar el precio de lista: cada uno con su permiso (Usuarios › acciones). El servidor también lo valida
        puedeBajar: @json(auth()->user()->puede('cambiar_precio')),
        puedeSubir: @json(auth()->user()->puede('subir_precio')),
        editarPrecio: @json(auth()->user()->puede('cambiar_precio') || auth()->user()->puede('subir_precio')),
        // Vendedor sin caja: solo guarda pedidos (proformas) que la caja cobra
        soloPedido: @json($soloPedido ?? false),
        // Tomar Pedido: guarda el pedido con su número del día (no imprime); la caja lo trae por ese número
        modoPedido: @json($modoPedido ?? false),
        buscarPedido: @json(($modoPedido ?? false) || (! ($soloPedido ?? false) && ($negocio->trabaja_pedidos ?? false)) ? route('pv.pedido.buscar') : null),
        anularPedido: @json(($modoPedido ?? false) ? route('pv.pedido.anular', 0) : null),
        // Sucursal con «Elegir el vendedor en el Punto Venta»: quiénes pueden figurar como vendedor
        vendedores: @json($vendedores ?? []),
        sucursal: @json((int) auth()->user()->id_empresa_negocio),
        csrf: @json(csrf_token()),
        comprobantes: @json($comprobantes),
        tdocodPred: @json($negocio->tdocod_pred ?? '13'),
        soloPresentaciones: @json((bool) ($negocio->solo_presentaciones ?? false)),
        // Sucursal que vende solo con stock: lo que no tiene no entra a la venta
        soloConStock: @json(($negocio->control_stock ?? 'libre') !== 'libre'),
        // Redondeo automático del total de cada línea a 10 céntimos: '' (no), CERCANO o ABAJO
        redondeo: @json((string) ($negocio->redondeo_linea ?? '')),
        // Columna "Bonif.": la línea marcada va gratis (operación gratuita ante SUNAT)
        bonificaciones: @json((bool) ($negocio->permite_bonificaciones ?? false)),
        // Descuento a la venta (Sucursales › Descuentos): hasta el máximo del cajero; más, con la clave del administrador
        descuentos: @json((bool) ($negocio->permite_descuentos ?? false)),
        descuentoMax: @json((float) ($negocio->descuento_max_cajero ?? 10)),
        descuentoMaxTipo: @json(($negocio->descuento_max_tipo ?? 'P') === 'S' ? 'S' : 'P'),
        // Descuento por producto: el máximo por línea sin la clave del administrador
        descuentoItemMax: @json((float) ($negocio->descuento_item_max ?? 0)),
        descuentoItemTipo: @json(($negocio->descuento_item_tipo ?? 'S') === 'P' ? 'P' : 'S'),
        esAdmin: @json(auth()->user()->esAdmin()),
        estadopagos: @json($estadopagos),
        // Detracciones: solo si la empresa puso su cuenta del Banco de la Nación (Mantenimiento › Empresas)
        detraccion: @json(($empDetr = \App\Support\Detracciones::disponible() ? \App\Models\Empresa::find(auth()->user()->IdEmpresa) : null)?->detraccion_cuenta
            ? ['codigo' => (string) $empDetr->detraccion_codigo, 'auto' => (bool) $empDetr->detraccion_auto, 'catalogo' => \App\Support\Detracciones::CATALOGO] : null),
        medios: @json($mediospagos),
        documentos: @json($documentos),
        // Unidades para las líneas libres
        unidades: @json(\Illuminate\Support\Facades\DB::table('unidad_medida')->orderByRaw("umecod = 'NIU' DESC")->orderBy('umenom')->get(['umecod', 'umenom'])),
        hoy: @json(now()->format('Y-m-d')),
        farmacia: @json($farmacia),
        diasAlerta: @json($diasAlerta),
        // Sucursales › «Mostrar fotos de los productos al vender»: la foto sale en las ventanas de cantidad y presentación
        fotos: @json(\App\Support\ImagenProducto::enVentas((int) auth()->user()->id_empresa_negocio)),
        // Balanza: el botón sale si la sucursal vende algo por kilo o por gramo
        balanza: @json($usaBalanza),
        // Botones rápidos: los que más se venden en la sucursal (últimos 30 días)
        masVendidos: @json($masVendidos ?? []),
        proforma: @json($proforma),
        // Atención de la clínica por cobrar (llega desde la Agenda o al terminar la atención)
        clinica: @json($clinica ?? null),
        agendaClinica: @json(route('clinica.agenda')),
        // Venta abierta para corregirla desde el Panel de Ventas
        edicion: @json($edicion ?? null),
        // Separados (apartados)
        separados: @json($separados ? ['crear' => route('separados.crear'), 'dias' => \App\Support\Separados::DIAS] : null),
        rutas: {
            proforma: @json(route('proformas.guardar')),
            productos: @json(route('pos.productos')),
            registrar: @json($farmacia ? route('pv.farmacia.registrar') : route('pv.registrar')),
            editar: @json(! empty($edicion) ? route('ventas.editar.guardar', $edicion['id']) : null),
            panel: @json(route('ventas.index')),
            clientes: @json(route('cobros.clientes')),
            cliente: @json(url('cobros/cliente')),
            iaInterpretar: @json(route('pv.ia.interpretar')),
            iaBuscar: @json(route('pv.ia.buscar')),
            iaProducto: @json(route('pv.ia.producto')),
            stockOtras: @json(($otrasTiendas ?? false) ? url('punto-venta/stock-sucursales') : null),
        },
    };
</script>
<script src="{{ asset('js/impresion.js') }}?v={{ filemtime(public_path('js/impresion.js')) }}" data-url="{{ url('impresion/comprobante') }}" data-csrf="{{ csrf_token() }}"></script>
@if (! empty($ia))
    {{-- Punto Venta IA: se suma al Punto Venta (debe cargarse antes) --}}
    <script src="{{ asset('js/punto-venta-ia.js') }}?v={{ filemtime(public_path('js/punto-venta-ia.js')) }}"></script>
@endif
<script src="{{ asset('js/precio-mayor.js') }}?v={{ filemtime(public_path('js/precio-mayor.js')) }}"></script>
<script src="{{ asset('js/balanza.js') }}?v={{ filemtime(public_path('js/balanza.js')) }}"></script>
<script src="{{ asset('js/escaner-barras.js') }}?v={{ filemtime(public_path('js/escaner-barras.js')) }}"></script>
<script src="{{ asset('js/linea-voz.js') }}?v={{ filemtime(public_path('js/linea-voz.js')) }}"></script>
<script src="{{ asset('js/punto-venta.js') }}?v={{ filemtime(public_path('js/punto-venta.js')) }}"></script>
@endpush
