@extends('layouts.app')
@section('title', $compra ? 'Compra ' . $compra['serie'] . '-' . $compra['numero'] : 'Nueva compra')

@section('content')
<div x-data="compraForm" x-init="iniciar()" @keydown.window="teclaGlobal($event)" class="max-w-[100rem] mx-auto space-y-4">

    <div class="flex flex-wrap items-center gap-3">
        <a href="{{ route('compras.index') }}" class="text-sm text-slate-500 hover:text-indigo-700">← Compras</a>
        <h1 class="text-lg font-bold flex-1" x-text="titulo"></h1>
        <template x-if="!soloLectura">
            <div class="flex gap-2">
                <a href="{{ route('compras.index') }}" class="h-10 px-4 inline-flex items-center rounded-xl bg-white border border-slate-300 text-sm font-semibold">Cancelar</a>
                <button type="button" @click="guardar()" :disabled="guardando"
                        class="h-10 px-5 rounded-xl bg-emerald-500 hover:bg-emerald-600 text-white text-sm font-bold disabled:opacity-50">
                    <span x-text="guardando ? 'Guardando…' : (cfg.compra ? 'Guardar cambios' : 'Registrar compra') + '  (F9)'"></span>
                </button>
            </div>
        </template>
    </div>

    @if (session('error'))<div class="rounded-xl bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 text-sm">{{ session('error') }}</div>@endif

    {{-- Leer el comprobante: foto o PDF (con IA) o el XML de la factura (exacto y gratis); llena el formulario para revisarlo --}}
    @unless ($compra)
        <form method="POST" action="{{ route('compras.leer') }}" enctype="multipart/form-data" x-data="{ leyendo: false }" @submit="leyendo = true"
              class="rounded-2xl bg-gradient-to-r from-violet-50 to-indigo-50 ring-1 ring-indigo-100 p-4 flex flex-wrap items-center gap-3">
            @csrf
            <x-tushi-vivo estado="reposo" :tam="44" ::data-estado="leyendo ? 'leyendo' : 'reposo'" />
            <div class="flex-1 min-w-56">
                <p class="font-bold text-indigo-900">📷 ¿Tienes el comprobante? Deja que Tushi llene la compra</p>
                <p class="text-xs text-indigo-800">Toma una foto o sube el PDF (lo lee la IA) o el XML de la factura electrónica (exacto y sin costo). Luego solo revisas y guardas.</p>
            </div>
            <label class="h-11 px-5 inline-flex items-center gap-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-bold cursor-pointer" :class="leyendo && 'opacity-60 pointer-events-none'">
                <span x-text="leyendo ? 'Leyendo… (unos segundos)' : '📷 Foto, PDF o XML'"></span>
                <input type="file" name="archivo" accept="image/*,application/pdf,.pdf,.xml,.zip" class="hidden" @change="$el.form.requestSubmit()">
            </label>
        </form>
    @endunless

    <template x-if="avisosLectura.length || pendientes.length">
        <div class="rounded-2xl bg-amber-50 ring-1 ring-amber-200 p-4 space-y-2">
            <template x-for="a in avisosLectura"><p class="text-sm text-amber-900">⚠️ <span x-text="a"></span></p></template>
            <p x-show="totalLeido > 0" class="text-sm text-amber-900">Total del comprobante: <b x-text="'S/ ' + num2(totalLeido)"></b> · compara con el total de abajo antes de guardar.</p>
            <template x-if="pendientes.length">
                <div class="space-y-2">
                    <p class="text-sm font-bold text-amber-900">Estas líneas no las reconocí en tus productos. Búscalo o créalo (la próxima vez de este proveedor se llenará solo):</p>
                    <template x-for="(pd, i) in pendientes" :key="pd.key">
                        <div class="flex flex-wrap items-center gap-2 rounded-xl bg-white px-3 py-2 ring-1 ring-amber-100">
                            <span class="flex-1 min-w-48 text-sm"><b x-text="pd.descripcion"></b>
                                <span class="text-xs text-slate-500" x-text="' · ' + num(pd.cantidad) + ' ' + (pd.unidad || '') + ' a S/ ' + num2(pd.costo) + ' c/u'"></span></span>
                            <button type="button" @click="buscarPendiente(i)" class="h-8 px-3 rounded-lg bg-indigo-50 text-indigo-700 text-xs font-bold">🔎 Buscar</button>
                            <button type="button" @click="crearPendiente(i)" class="h-8 px-3 rounded-lg bg-emerald-50 text-emerald-700 text-xs font-bold">+ Crear producto</button>
                            <button type="button" @click="quitarPendiente(i)" class="h-8 px-2 rounded-lg text-slate-400 text-xs" title="No pasarla a la compra">✕</button>
                        </div>
                    </template>
                </div>
            </template>
        </div>
    </template>

    <div x-show="soloLectura" x-cloak class="rounded-xl bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 text-sm">
        Esta compra está <strong>anulada</strong>: su mercadería ya salió del stock. Solo se puede consultar.
    </div>

    <fieldset :disabled="soloLectura" class="grid xl:grid-cols-12 gap-4">
        {{-- Documento --}}
        <section class="xl:col-span-7 bg-white rounded-2xl shadow-sm p-4">
            <h2 class="text-xs font-bold text-slate-500 uppercase mb-3">Documento</h2>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <label class="col-span-2 sm:col-span-1 text-xs font-semibold text-slate-500">Tipo
                    <select x-model="doc.tdocod" class="mt-1 w-full h-10 rounded-xl border-slate-300 text-sm font-semibold">
                        <template x-for="(nombre, cod) in cfg.documentos" :key="cod">
                            <option :value="cod" x-text="nombre" :selected="cod === doc.tdocod"></option>
                        </template>
                    </select>
                </label>
                <label class="text-xs font-semibold text-slate-500">Serie
                    <input x-model="doc.serie" maxlength="4" placeholder="F001" class="mt-1 w-full h-10 rounded-xl border-slate-300 text-sm font-semibold uppercase">
                </label>
                <label class="text-xs font-semibold text-slate-500">Número
                    <input x-model="doc.numero" maxlength="8" inputmode="numeric" placeholder="123" class="mt-1 w-full h-10 rounded-xl border-slate-300 text-sm font-semibold">
                </label>
                <label class="text-xs font-semibold text-slate-500">Almacén
                    <select x-model="doc.id_almacen" class="mt-1 w-full h-10 rounded-xl border-slate-300 text-sm">
                        <template x-for="a in cfg.almacenes" :key="a.id_almacen">
                            <option :value="a.id_almacen" x-text="a.descripcion" :selected="a.id_almacen == doc.id_almacen"></option>
                        </template>
                    </select>
                </label>
                <label class="text-xs font-semibold text-slate-500">F. Emisión
                    <input type="date" x-model="doc.fecEmi" class="mt-1 w-full h-10 rounded-xl border-slate-300 text-sm">
                </label>
                <label class="text-xs font-semibold text-slate-500" title="Fecha en la que la mercadería entra al kardex">F. Ingreso mercadería
                    <input type="date" x-model="doc.fecIng" class="mt-1 w-full h-10 rounded-xl border-slate-300 text-sm">
                </label>
                <label class="text-xs font-semibold text-slate-500">F. Pago
                    <select x-model="doc.estadopago" @change="cambioPago()" class="mt-1 w-full h-10 rounded-xl border-slate-300 text-sm font-semibold">
                        <template x-for="e in cfg.estadopagos" :key="e.cre_dia_id">
                            <option :value="e.cre_dia_id" x-text="e.cre_dia_nom" :selected="e.cre_dia_id == doc.estadopago"></option>
                        </template>
                    </select>
                </label>
                <label x-show="!esContado" x-cloak class="text-xs font-semibold text-slate-500">F. Vencimiento
                    <input type="date" x-model="doc.fecVen" :min="doc.fecEmi" class="mt-1 w-full h-10 rounded-xl border-slate-300 text-sm">
                </label>
                <label class="text-xs font-semibold text-slate-500">Moneda
                    <select x-model="doc.moneda" class="mt-1 w-full h-10 rounded-xl border-slate-300 text-sm">
                        <option value="PEN">Soles (S/)</option>
                        <option value="USD">Dólares ($)</option>
                    </select>
                </label>
                <label x-show="doc.moneda === 'USD'" x-cloak class="text-xs font-semibold text-slate-500">Tipo de cambio
                    <div class="mt-1 flex gap-1">
                        <input type="number" step="0.001" min="0" x-model.number="doc.tip_cam" class="w-full h-10 rounded-xl border-slate-300 text-sm text-right">
                        <button type="button" @click="consultarTipoCambio()" :disabled="buscandoTc" title="Traer el tipo de cambio SUNAT (venta) de la fecha de emisión"
                                class="h-10 px-3 rounded-xl bg-indigo-600 text-white text-xs font-bold whitespace-nowrap disabled:opacity-50" x-text="buscandoTc ? '...' : 'SUNAT'"></button>
                    </div>
                    <span x-show="tcInfo" x-text="tcInfo" class="block mt-1 text-[11px] font-normal text-slate-400"></span>
                </label>
            </div>
        </section>

        {{-- Proveedor --}}
        <section class="xl:col-span-5 bg-white rounded-2xl shadow-sm p-4 space-y-2">
            <h2 class="text-xs font-bold text-slate-500 uppercase">Proveedor</h2>
            <div class="flex gap-2">
                <select x-model="prov.tdicod" class="h-10 w-28 shrink-0 rounded-xl border-slate-300 text-sm" aria-label="Tipo de documento">
                    <template x-for="d in cfg.documentosIdentidad" :key="d.tdicod">
                        <option :value="d.tdicod" x-text="d.tdides" :selected="d.tdicod === prov.tdicod"></option>
                    </template>
                </select>
                <input x-ref="provNum" x-model="prov.num" @input="autoBuscarProv()" @keydown.enter.prevent="buscarProv()" maxlength="11" inputmode="numeric"
                       placeholder="RUC / DNI" class="flex-1 min-w-0 h-10 rounded-xl border-slate-300 font-semibold" aria-label="Documento del proveedor">
                <button type="button" @click="buscarProv()" :disabled="buscandoProv" class="h-10 w-10 shrink-0 rounded-xl bg-indigo-600 text-white flex items-center justify-center disabled:opacity-60" aria-label="Buscar proveedor">
                    <svg x-show="!buscandoProv" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z"/></svg>
                    <span x-show="buscandoProv" x-cloak class="w-4 h-4 border-2 border-white border-t-transparent rounded-full animate-spin"></span>
                </button>
            </div>
            <div class="relative" @click.outside="sugerencias = []">
                <input x-model="prov.nom" @input.debounce.250ms="sugerirProv()" autocomplete="off" placeholder="Nombre o razón social (escribe para buscar)"
                       @keydown.arrow-down.prevent="sugActiva = Math.min(sugActiva + 1, sugerencias.length - 1)" @keydown.arrow-up.prevent="sugActiva = Math.max(sugActiva - 1, 0)"
                       @keydown.enter.prevent="sugerencias[sugActiva] && usarProv(sugerencias[sugActiva])"
                       class="w-full h-10 rounded-xl border-slate-300 text-sm font-semibold uppercase" aria-label="Nombre del proveedor">
                <ul x-show="sugerencias.length" x-cloak class="absolute z-20 left-0 right-0 mt-1 bg-white rounded-xl shadow-xl ring-1 ring-black/5 max-h-56 overflow-y-auto">
                    <template x-for="(p, i) in sugerencias" :key="p.num">
                        <li @mousedown.prevent="usarProv(p)" :class="i === sugActiva ? 'bg-indigo-50' : ''" class="px-3 py-2 cursor-pointer border-b border-slate-50 last:border-0">
                            <p class="text-sm font-semibold" x-text="p.nom"></p>
                            <p class="text-xs text-slate-400" x-text="p.num"></p>
                        </li>
                    </template>
                </ul>
            </div>
            <input x-model="prov.dir" placeholder="Dirección" class="w-full h-10 rounded-xl border-slate-300 text-sm" aria-label="Dirección del proveedor">
            <p x-show="msgProv.texto" x-cloak class="text-xs" :class="msgProv.ok ? 'text-emerald-600' : 'text-rose-600'" x-text="msgProv.texto"></p>
        </section>

        {{-- Detalle --}}
        <section class="xl:col-span-12 bg-white rounded-2xl shadow-sm overflow-hidden">
            <div class="p-4 flex flex-wrap items-center gap-3 border-b border-slate-100">
                <div class="relative flex-1 min-w-[260px]" @click.outside="resultadosAbiertos = false">
                    <svg class="w-5 h-5 absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z"/></svg>
                    <input x-ref="buscador" type="search" x-model="busqueda" autocomplete="off" @input.debounce.200ms="buscar()"
                           @keydown.enter.prevent="enterBuscador()" @keydown.arrow-down.prevent="moverResultado(1)" @keydown.arrow-up.prevent="moverResultado(-1)" @keydown.escape="resultadosAbiertos = false"
                           placeholder="{{ \App\Support\Rubros::permite('insumos') ? 'Buscar producto o insumo, o escanear código…  (F2)' : 'Buscar producto o escanear código…  (F2)' }}"
                           class="w-full h-12 pl-10 pr-3 rounded-xl border-slate-300 text-lg font-semibold focus:ring-indigo-300 focus:border-indigo-400">
                    <div x-show="resultadosAbiertos" x-cloak class="absolute z-30 left-0 right-0 mt-1 bg-white rounded-xl shadow-2xl ring-2 ring-indigo-400 max-h-[55vh] overflow-y-auto">
                        <template x-for="(p, i) in resultados" :key="p.id">
                            <button type="button" @click="agregar(p)" @mouseenter="resultadoActivo = i"
                                    :class="i === resultadoActivo ? 'bg-indigo-600 text-white' : ''" class="w-full flex items-center gap-3 px-4 py-2.5 text-left border-b border-slate-100 last:border-0">
                                <span class="flex-1 min-w-0">
                                    <span class="block font-bold" x-text="p.nombre"></span>
                                    <span class="block text-xs opacity-70" x-text="p.codigo + (p.insumo ? ' · INSUMO' : '') + (p.control_lote ? ' · LOTE' : '') + ' · Stock ' + num(p.stock)"></span>
                                    <span x-show="p.mejor" class="block text-xs font-semibold" :class="i === resultadoActivo ? 'text-amber-200' : 'text-emerald-700'"
                                          x-text="p.mejor ? '💡 Más barato: ' + p.mejor.proveedor + ' a ' + num2(p.mejor.costo) : ''"></span>
                                </span>
                                <span class="text-sm font-semibold whitespace-nowrap" x-text="'Últ. costo ' + num2(p.costo)"></span>
                            </button>
                        </template>
                        <div x-show="!resultados.length && !buscando" class="px-4 py-5 text-center text-slate-400 text-sm">Sin resultados ({{ \App\Support\Rubros::permite('preparados') ? 'combos y preparados' : 'los combos' }} no se compran).
                            <button type="button" @click="abrirNuevo()" class="block mx-auto mt-2 px-4 py-2 rounded-xl bg-emerald-600 text-white font-bold">+ Crear “<span x-text="busqueda"></span>”</button></div>
                    </div>
                </div>
                <button type="button" @click="abrirNuevo()" class="h-12 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-bold whitespace-nowrap"
                        title="Crea el producto aquí mismo, sin perder lo que llevas de la compra">+ Nuevo producto</button>
                @if (\App\Support\Rubros::permite('lotes'))
                <label class="flex items-center gap-2 text-sm text-slate-600">
                    <input type="checkbox" x-model="conLote" class="rounded text-indigo-600"> Lote y vencimiento
                </label>
                @endif
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-slate-800 text-white text-[11px] uppercase">
                        <tr>
                            <th class="px-2 py-2 w-28">Tipo IGV</th>
                            <th class="text-left px-2 py-2 min-w-[200px]">Producto</th>
                            <th class="px-2 py-2 w-20">Cant.</th>
                            <th class="px-2 py-2 w-24 bg-lime-700/60">Costo s/IGV</th>
                            <th class="px-2 py-2 w-24 bg-amber-600/60">Costo U.</th>
                            <th class="px-2 py-2 w-24 bg-lime-700/60">Subtotal</th>
                            <th class="px-2 py-2 w-28 bg-amber-600/60">Total</th>
                            <th class="px-2 py-2 w-20">Flete total</th>
                            <th class="px-2 py-2 w-20">Flete und.</th>
                            <th class="px-2 py-2 w-24" title="Costo unitario + flete por unidad (en soles): es el que se guarda en el producto">Costo final</th>
                            <th x-show="conLote" class="px-2 py-2 w-28">Lote</th>
                            <th x-show="conLote" class="px-2 py-2 w-36">Vence</th>
                            <th class="w-8"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <template x-for="(it, i) in items" :key="it.key">
                            <tr :class="it.flash ? 'bg-emerald-50' : ''" class="transition-colors duration-500">
                                <td class="px-2 py-1">
                                    <select x-model="it.tip_igv" class="w-full h-9 rounded-lg border-slate-200 text-xs">
                                        <template x-for="(nombre, cod) in cfg.tiposIgv" :key="cod">
                                            <option :value="cod" x-text="nombre" :selected="cod === it.tip_igv"></option>
                                        </template>
                                    </select>
                                </td>
                                <td class="px-2 py-1">
                                    <span class="block font-semibold leading-tight" x-text="it.nombre"></span>
                                    <span x-show="it.presentacion_nombre && !cfg.soloPresentaciones" class="inline-block mt-0.5 px-2 py-0.5 rounded-lg bg-indigo-50 text-[11px] font-bold text-indigo-800" x-text="'📦 ' + it.presentacion_nombre + ' (entran ' + num(it.cantidad * it.factor) + ')'"></span>
                                    <span class="block text-[11px] text-slate-400"><span x-text="it.codigo"></span><span x-show="it.presentacion_nombre && cfg.soloPresentaciones" class="font-bold text-indigo-700" x-text="' · ' + it.presentacion_nombre + ' (entran ' + num(it.cantidad * it.factor) + ')'"></span><span x-show="it.control_lote" class="ml-1 px-1.5 rounded bg-teal-100 text-teal-700 font-semibold">LOTE</span><span x-show="it.control_serie" class="ml-1 px-1.5 rounded bg-sky-100 text-sky-700 font-semibold">SERIE</span></span>
                                    {{-- Electrodomésticos: una serie por línea (el lector de código de barras escribe y salta de línea) --}}
                                    <template x-if="it.control_serie">
                                        <div class="mt-1">
                                            <textarea x-model="it.series" :id="'series-' + it.key" @input="contarSeries(it)" rows="2" placeholder="Escanea o escribe las series, una por línea"
                                                      class="w-full rounded-lg border-sky-300 bg-sky-50 text-xs uppercase font-mono"></textarea>
                                            <span class="text-[10px]" :class="seriesDe(it).length === Math.round(it.cantidad * (it.factor || 1)) ? 'text-sky-700' : 'text-rose-600 font-semibold'"
                                                  x-text="seriesDe(it).length + ' de ' + Math.round(it.cantidad * (it.factor || 1)) + ' series'"></span>
                                        </div>
                                    </template>
                                </td>
                                <td class="px-2 py-1"><input type="number" step="any" min="0.01" :id="'cant-' + it.key" x-model.number="it.cantidad" @keydown.enter.prevent="enfocar('costo-' + it.key)"
                                                             class="w-full h-9 rounded-lg border-slate-200 text-center font-bold"></td>
                                <td class="px-2 py-1 bg-lime-50"><input type="number" step="any" min="0" :value="fmt4(valUni(it))" @change="setValUni(it, $event.target.value)"
                                                                        class="w-full h-9 rounded-lg border-lime-200 bg-transparent text-right"></td>
                                <td class="px-2 py-1 bg-amber-50"><input type="number" step="any" min="0" :id="'costo-' + it.key" x-model.number="it.costo" @keydown.enter.prevent="$refs.buscador.focus()"
                                                                         class="w-full h-9 rounded-lg border-amber-200 bg-transparent text-right font-semibold"></td>
                                <td class="px-2 py-1 bg-lime-50"><input type="number" step="any" min="0" :value="subtotal(it).toFixed(2)" @change="setSubtotal(it, $event.target.value)"
                                                                        class="w-full h-9 rounded-lg border-lime-200 bg-transparent text-right"></td>
                                <td class="px-2 py-1 bg-amber-50"><input type="number" step="any" min="0" :value="total(it).toFixed(2)" @change="setTotal(it, $event.target.value)"
                                                                         class="w-full h-9 rounded-lg border-amber-200 bg-transparent text-right font-bold"></td>
                                <td class="px-2 py-1"><input type="number" step="any" min="0" x-model.number="it.flete" class="w-full h-9 rounded-lg border-slate-200 text-right"></td>
                                <td class="px-2 py-1 text-right text-slate-500" x-text="num2(fleteUnd(it))"></td>
                                <td class="px-2 py-1 text-right font-bold text-indigo-700" x-text="num2(costoFinal(it))"></td>
                                <td x-show="conLote" class="px-2 py-1"><input x-model="it.lote" maxlength="50" :placeholder="it.control_lote ? 'Obligatorio' : ''"
                                    :class="it.control_lote && !String(it.lote || '').trim() ? 'border-rose-300 bg-rose-50' : 'border-slate-200'" class="w-full h-9 rounded-lg text-xs uppercase"></td>
                                <td x-show="conLote" class="px-2 py-1"><input type="date" x-model="it.vencimiento" :min="doc.fecIng"
                                    :class="it.control_lote && !it.vencimiento ? 'border-rose-300 bg-rose-50' : 'border-slate-200'" class="w-full h-9 rounded-lg text-xs"></td>
                                <td class="pr-2 text-right">
                                    <button type="button" @click="items.splice(i, 1)" class="p-1 rounded text-slate-300 hover:text-rose-600" aria-label="Quitar">✕</button>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
                <p x-show="!items.length" class="py-10 text-center text-slate-400 text-sm">
                    Busca o escanea los productos de la factura. Enter en cantidad → costo → vuelve al buscador.
                </p>
            </div>

            <div class="grid sm:grid-cols-[1fr_auto] gap-4 p-4 border-t border-slate-100 bg-slate-50/60">
                <div class="space-y-2">
                    <label class="block text-xs font-semibold text-slate-500">Observaciones
                        <textarea x-model="doc.observaciones" rows="2" maxlength="255" class="mt-1 w-full rounded-xl border-slate-300 text-sm"></textarea>
                    </label>
                    <label x-show="!cfg.compra" class="flex items-start gap-2 text-sm text-slate-600">
                        <input type="checkbox" x-model="enTransito" class="mt-0.5 rounded text-amber-600">
                        <span>🚚 <strong>La mercadería aún no llega</strong> (en tránsito): registra la factura, pero el stock sube recién cuando la recibas desde la lista de compras</span>
                    </label>
                    <p x-show="cfg.compra && cfg.compra.en_transito" class="text-sm font-semibold text-amber-700">🚚 Mercadería en tránsito: el stock subirá cuando la recibas desde la lista de compras.</p>
                    <label class="flex items-center gap-2 text-sm text-slate-600">
                        <input type="checkbox" x-model="actualizarCosto" class="rounded text-indigo-600">
                        Actualizar el costo de los productos con el <strong>costo final</strong> de esta compra
                    </label>
                </div>
                <dl class="grid grid-cols-5 sm:grid-cols-1 gap-x-6 gap-y-1 text-sm min-w-[220px]">
                    <div class="sm:flex sm:justify-between"><dt class="text-slate-500 text-xs sm:text-sm">Gravada</dt><dd class="font-semibold" x-text="num2(totales.grav)"></dd></div>
                    <div class="sm:flex sm:justify-between"><dt class="text-slate-500 text-xs sm:text-sm">Exonerada</dt><dd class="font-semibold" x-text="num2(totales.exo)"></dd></div>
                    <div class="sm:flex sm:justify-between"><dt class="text-slate-500 text-xs sm:text-sm">Inafecta</dt><dd class="font-semibold" x-text="num2(totales.inaf)"></dd></div>
                    <div class="sm:flex sm:justify-between"><dt class="text-slate-500 text-xs sm:text-sm">IGV</dt><dd class="font-semibold" x-text="num2(totales.igv)"></dd></div>
                    <div class="sm:flex sm:justify-between sm:border-t sm:border-slate-200 sm:pt-1"><dt class="text-slate-700 font-bold">Total</dt>
                        <dd class="text-xl font-extrabold text-indigo-700" x-text="(doc.moneda === 'USD' ? '$ ' : 'S/ ') + num2(totales.total)"></dd></div>
                </dl>
            </div>
        </section>
    </fieldset>

    <div class="fixed top-16 right-4 z-[80] flex flex-col items-end gap-2 pointer-events-none">
        <template x-for="t in avisos" :key="t.id">
            <div class="pointer-events-auto max-w-sm rounded-xl px-4 py-3 text-sm font-semibold shadow-xl"
                 :class="t.tipo === 'error' ? 'bg-rose-600 text-white' : 'bg-slate-800 text-white'" x-text="t.texto"></div>
        </template>
    </div>
    {{-- Modal: elegir presentación al seleccionar un producto que se compra de varias formas --}}
    <div x-show="elegir && !cfg.soloPresentaciones" x-cloak class="fixed inset-0 z-[70] bg-slate-900/60 flex items-center justify-center p-4" @click.self="elegir = null">
        <div x-show="elegir" x-transition class="bg-white rounded-3xl shadow-2xl w-full max-w-md p-5">
            <p class="text-xs font-bold uppercase tracking-wide text-indigo-600">¿Cómo lo compras?</p>
            <p class="text-lg font-extrabold text-slate-800 leading-tight mb-1" x-text="elegir?.nombre"></p>
            <p class="text-xs text-slate-400 mb-3">Elige la presentación (o su número). Esc para cancelar.</p>
            <div class="space-y-2 max-h-[60vh] overflow-y-auto">
                <button type="button" @click="agregar(elegir, null)" @mouseenter="elegirActivo = 0" :class="elegirActivo === 0 ? 'ring-2 ring-indigo-500' : ''" class="w-full flex items-center gap-3 px-4 py-3 rounded-2xl bg-slate-50 hover:bg-slate-100 text-left">
                    <span class="w-8 h-8 rounded-lg bg-white shadow-sm flex items-center justify-center font-bold text-indigo-600">1</span>
                    <span class="flex-1"><span class="block font-bold" x-text="elegir?.unidad || 'Unidad'"></span><span class="block text-xs text-slate-500">Unidad base</span></span>
                    <span class="text-sm font-bold text-slate-600" x-text="'Costo S/ ' + num(elegir?.costo)"></span>
                </button>
                <template x-for="(pr, k) in (elegir?.presentaciones || [])" :key="pr.id">
                    <button type="button" @click="agregar(elegir, pr)" @mouseenter="elegirActivo = k + 1" :class="elegirActivo === k + 1 ? 'ring-2 ring-indigo-500' : ''" class="w-full flex items-center gap-3 px-4 py-3 rounded-2xl bg-indigo-50 hover:bg-indigo-100 text-left">
                        <span class="w-8 h-8 rounded-lg bg-white shadow-sm flex items-center justify-center font-bold text-indigo-600" x-text="k + 2"></span>
                        <span class="flex-1"><span class="block font-bold text-indigo-900" x-text="pr.nombre"></span>
                            <span class="block text-xs text-indigo-500" x-text="'Trae ' + num(pr.factor) + ' ' + (elegir?.unidad || '') + ' · entran ' + num(pr.factor) + ' al stock por cada una'"></span></span>
                        <span class="text-sm font-bold text-indigo-700" x-text="'S/ ' + num((elegir?.costo || 0) * pr.factor)"></span>
                    </button>
                </template>
            </div>
            <button type="button" @click="elegir = null; $refs.buscador.focus()" class="mt-3 w-full h-11 rounded-xl bg-slate-200 font-bold">Cancelar</button>
        </div>
    </div>

    {{-- «Vender solo por presentaciones»: tabla compacta con las mismas opciones que en la caja --}}
    <div x-show="elegir && cfg.soloPresentaciones" x-cloak class="fixed inset-0 z-[70] bg-slate-900/60 flex items-center justify-center p-4" @click.self="elegir = null">
        <div x-show="elegir" x-transition class="bg-white rounded-2xl shadow-2xl w-full max-w-xl p-4">
            <p class="text-xs font-bold uppercase tracking-wide text-indigo-600">¿Cómo lo compras?</p>
            <p class="text-lg font-extrabold text-slate-800 leading-tight" x-text="elegir?.nombre"></p>
            <p class="text-xs text-slate-400 mb-2">Flechas + Enter, o el número · Esc para cancelar</p>
            <div class="max-h-[60vh] overflow-y-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-[11px] font-bold uppercase text-slate-400 border-b border-slate-200">
                            <th class="py-1.5 pl-2 text-left w-8">#</th>
                            <th class="py-1.5 text-left">U.M.</th>
                            <th class="py-1.5 text-right">Factor</th>
                            <th class="py-1.5 text-right">Costo</th>
                            <th class="py-1.5 pr-2 text-right">Stock</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="(pr, k) in opcionesElegir()" :key="pr ? pr.id : 'base'">
                            <tr @click="agregar(elegir, pr)" @mouseenter="elegirActivo = k"
                                :class="k === elegirActivo ? 'bg-indigo-600 text-white' : 'hover:bg-indigo-50'"
                                class="cursor-pointer border-b border-slate-100 last:border-0">
                                <td class="py-2 pl-2 font-bold" :class="k === elegirActivo ? '' : 'text-indigo-600'" x-text="k + 1"></td>
                                <td class="py-2">
                                    <span class="font-bold" x-text="pr ? (pr.unidad || pr.nombre) : (elegir?.unidad || 'Unidad')"></span>
                                    <span x-show="pr && pr.nombre && pr.nombre !== elegir?.nombre" class="block text-[11px] opacity-75 leading-tight" x-text="pr?.nombre"></span>
                                </td>
                                <td class="py-2 text-right" x-text="num(pr ? pr.factor : 1)"></td>
                                <td class="py-2 text-right font-extrabold whitespace-nowrap" x-text="'S/ ' + num((elegir?.costo || 0) * (pr ? pr.factor : 1))"></td>
                                <td class="py-2 pr-2 text-right" x-text="num((elegir?.stock || 0) / (pr ? pr.factor : 1))"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <button type="button" @click="elegir = null; $refs.buscador.focus()" class="mt-3 w-full h-10 rounded-xl bg-slate-200 font-bold">Cancelar</button>
        </div>
    </div>

    {{-- Modal: crear un producto que aún no existe, sin salir de la compra --}}
    <template x-if="nuevo">
        <div class="fixed inset-0 z-[70] bg-slate-900/60 flex items-center justify-center p-4" @click.self="cerrarNuevo()" @keydown.escape.window="cerrarNuevo()">
            <form @submit.prevent="guardarNuevo()" class="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 pt-5 pb-3 bg-emerald-600 text-white">
                    <p class="text-xs font-bold uppercase tracking-wide text-emerald-100">Nuevo producto</p>
                    <p class="text-sm text-emerald-50">Se crea y pasa a la compra. Lo demás (foto, presentaciones…) lo completas después en Productos.</p>
                </div>
                <div class="p-6 grid grid-cols-2 gap-3">
                    <label class="col-span-2 block text-xs font-bold uppercase text-slate-500">Nombre
                        <input id="nuevo-nombre" x-model="nuevo.pronom" required maxlength="150" class="mt-1 w-full h-11 rounded-xl border-slate-300 text-base font-semibold uppercase">
                    </label>
                    <label class="block text-xs font-bold uppercase text-slate-500">Tipo
                        <select x-model="nuevo.promocion" class="mt-1 w-full h-11 rounded-xl border-slate-300 text-sm">
                            @foreach ($tiposNuevo as $t)<option value="{{ $t }}">{{ $t === 4 ? 'Insumo (no se vende)' : 'Producto' }}</option>@endforeach
                        </select>
                    </label>
                    <label class="block text-xs font-bold uppercase text-slate-500">Unidad
                        <select x-model="nuevo.umecod" class="mt-1 w-full h-11 rounded-xl border-slate-300 text-sm">
                            @foreach ($unidades as $u)<option value="{{ $u->umecod }}">{{ $u->umenom }}</option>@endforeach
                        </select>
                    </label>
                    <label class="block text-xs font-bold uppercase text-slate-500">Categoría
                        <select x-model="nuevo.cat_id" class="mt-1 w-full h-11 rounded-xl border-slate-300 text-sm">
                            <option value="">— Sin categoría —</option>
                            @foreach ($categorias as $c)<option value="{{ $c->cat_id }}">{{ $c->cat_nom }}</option>@endforeach
                        </select>
                    </label>
                    <label class="block text-xs font-bold uppercase text-slate-500">Código de barras
                        <input x-model="nuevo.codigo_barra" maxlength="50" placeholder="Opcional" class="mt-1 w-full h-11 rounded-xl border-slate-300 text-sm">
                    </label>
                    <label class="block text-xs font-bold uppercase text-slate-500">Costo (con IGV)
                        <input type="number" step="any" min="0" x-model="nuevo.costo" class="mt-1 w-full h-11 rounded-xl border-amber-300 bg-amber-50 text-right font-bold">
                    </label>
                    <label class="block text-xs font-bold uppercase text-slate-500" x-show="nuevo.promocion != 4">Precio de venta
                        <input type="number" step="any" min="0" x-model="nuevo.propun" :required="nuevo.promocion != 4" class="mt-1 w-full h-11 rounded-xl border-emerald-300 bg-emerald-50 text-right font-bold">
                    </label>
                    <p x-show="nuevo.error" class="col-span-2 text-sm font-semibold text-rose-600" x-text="nuevo.error"></p>
                </div>
                <div class="px-6 pb-6 grid grid-cols-2 gap-3">
                    <button type="submit" :disabled="nuevo.guardando" class="h-12 rounded-2xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-60 text-white font-extrabold"
                            x-text="nuevo.guardando ? 'Creando…' : '✓ Crear y agregar'"></button>
                    <button type="button" @click="cerrarNuevo()" class="h-12 rounded-2xl bg-slate-200 font-extrabold text-slate-700">Cancelar</button>
                </div>
            </form>
        </div>
    </template>

    {{-- Modal: cantidad y costo antes de pasar al detalle (Enter avanza; al agregar el cursor vuelve al buscador) --}}
    <template x-if="pedir">
        <div class="fixed inset-0 z-[70] bg-slate-900/60 flex items-center justify-center p-4" @click.self="cerrarPedir()">
            <form @submit.prevent="confirmarPedir()" class="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 pt-5 pb-3 bg-indigo-600 text-white">
                    <p class="text-xs font-bold uppercase tracking-wide text-indigo-200">Ingresar cantidad y costo</p>
                    <p class="text-xl font-extrabold leading-tight" x-text="pedir.p.nombre"></p>
                    <p class="text-sm text-indigo-100" x-text="pedir.detalle"></p>
                </div>
                <div class="p-6 grid grid-cols-2 gap-4">
                    <label class="block">
                        <span class="text-xs font-bold uppercase text-slate-500">Cantidad</span>
                        <input id="pedir-cantidad" type="number" step="any" min="0.01" x-model.number="pedir.cantidad" @focus="$event.target.select()"
                               @keydown.enter.prevent="enfocar('pedir-costo')"
                               class="mt-1 w-full h-16 rounded-2xl border-2 border-indigo-300 text-center text-3xl font-extrabold text-slate-800 focus:ring-4 focus:ring-indigo-200 focus:border-indigo-500">
                    </label>
                    <label class="block">
                        <span class="text-xs font-bold uppercase text-slate-500">Costo unit. (con IGV)</span>
                        <input id="pedir-costo" type="number" step="any" min="0" x-model.number="pedir.costo" @focus="$event.target.select()"
                               @keydown.enter.prevent="confirmarPedir()"
                               class="mt-1 w-full h-16 rounded-2xl border-2 border-amber-300 bg-amber-50 text-center text-3xl font-extrabold text-amber-900 focus:ring-4 focus:ring-amber-200">
                    </label>
                    <p class="col-span-2 text-right text-lg text-slate-500">Total <span class="text-2xl font-extrabold text-slate-800" x-text="'S/ ' + num2((Number(pedir.cantidad) || 0) * (Number(pedir.costo) || 0))"></span></p>
                </div>
                <div class="px-6 pb-6 grid grid-cols-2 gap-3">
                    <button type="submit" class="h-14 rounded-2xl bg-emerald-600 hover:bg-emerald-700 text-white text-lg font-extrabold">✓ Agregar a la lista</button>
                    <button type="button" @click="cerrarPedir()" class="h-14 rounded-2xl bg-rose-500 hover:bg-rose-600 text-white text-lg font-extrabold">✕ Cancelar <span class="text-xs font-semibold opacity-80">Esc</span></button>
                </div>
            </form>
        </div>
    </template>
</div>
@endsection

@push('scripts')
<script>
    window.COMPRA = {
        csrf: @json(csrf_token()),
        compra: @json($compra),
        desdeOrden: @json($desdeOrden ?? null),
        documentos: @json($documentos),
        tiposIgv: @json($tiposIgv),
        tipIgvPred: @json($tipIgvPred),
        tipoNuevo: @json($tiposNuevo[0] ?? 0),
        estadopagos: @json($estadopagos),
        almacenes: @json($almacenes),
        documentosIdentidad: @json($documentosIdentidad),
        factorIgv: @json(\App\Support\Comprobante::FACTOR_IGV),
        // «Vender solo por presentaciones» de la sucursal: en la compra salen las mismas opciones que en la caja
        soloPresentaciones: @json((bool) (\Illuminate\Support\Facades\DB::table('empresa_negocios')->where('id_empresa_negocio', auth()->user()->id_empresa_negocio)->first()->solo_presentaciones ?? false)),
        hoy: @json(now()->toDateString()),
        rutas: {
            guardar: @json($compra ? route('compras.update', $compra['id']) : route('compras.store')),
            metodo: @json($compra ? 'PUT' : 'POST'),
            productos: @json(route('compras.productos')),
            productoNuevo: @json(route('compras.producto_nuevo')),
            proveedores: @json(route('compras.proveedores')),
            proveedor: @json(url('compras/proveedor')),
            tipoCambio: @json(route('tipo_cambio.consultar')),
        },
    };
</script>
<script src="{{ asset('js/compras.js') }}?v={{ filemtime(public_path('js/compras.js')) }}"></script>
@endpush
