@extends('layouts.app')
@section('title', 'Compras')

@section('content')
<div class="max-w-7xl mx-auto space-y-4">
    @if (session('success'))
        <div class="rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-3 text-sm">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="rounded-xl bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 text-sm">{{ session('error') }}</div>
    @endif
    @if ($subidos = session('precios_compra'))
        {{-- La compra subió el costo de productos que se revenden: con el mismo precio ahora ganan menos --}}
        <div class="rounded-xl bg-rose-50 border border-rose-200 text-rose-900 px-4 py-3 text-sm flex flex-wrap items-center gap-3">
            <span>📈 Con esta compra, <b>{{ $subidos['cantidad'] }} producto(s)</b> te cuestan más y ahora ganas menos.</span>
            <a href="{{ route('productos.precios_costo', ['compra' => $subidos['compra']]) }}" class="ml-auto h-9 px-4 inline-flex items-center rounded-lg bg-rose-600 text-white font-bold">Revisar precios</a>
        </div>
    @endif

    <div class="flex flex-wrap items-end gap-3">
        <form method="GET" class="flex flex-wrap items-end gap-2 flex-1">
            <label class="text-xs font-semibold text-slate-500">Desde
                <input type="date" name="desde" value="{{ $desde }}" class="block mt-1 h-10 rounded-xl border-slate-300 text-sm">
            </label>
            <label class="text-xs font-semibold text-slate-500">Hasta
                <input type="date" name="hasta" value="{{ $hasta }}" class="block mt-1 h-10 rounded-xl border-slate-300 text-sm">
            </label>
            <label class="text-xs font-semibold text-slate-500">Estado
                <select name="estado" class="block mt-1 h-10 rounded-xl border-slate-300 text-sm">
                    <option value="Registrado" @selected($estado === 'Registrado')>Registradas</option>
                    <option value="Anulado" @selected($estado === 'Anulado')>Anuladas</option>
                    <option value="transito" @selected($estado === 'transito')>En tránsito (por recibir)</option>
                    <option value="todos" @selected($estado === 'todos')>Todas</option>
                </select>
            </label>
            <label class="text-xs font-semibold text-slate-500 flex-1 min-w-[180px]">Buscar
                <input type="search" name="q" value="{{ $q }}" placeholder="Proveedor, RUC o serie-número" class="block w-full mt-1 h-10 rounded-xl border-slate-300 text-sm">
            </label>
            <button class="h-10 px-4 rounded-xl bg-slate-800 text-white text-sm font-semibold">Filtrar</button>
        </form>
        {{-- Validación masiva en SUNAT: de 10 en 10 hasta terminar (se ve el avance) --}}
        <div x-data="validarCompras(@js(route('compras.validar_lote')), @js($desde), @js($hasta), {{ $porValidar }})" class="contents">
            <button type="button" @click="iniciar()" :disabled="trabajando || !faltan" title="Consulta en SUNAT las compras de estas fechas que faltan"
                    class="h-10 px-4 inline-flex items-center rounded-xl bg-white ring-1 ring-emerald-300 text-emerald-700 hover:bg-emerald-50 text-sm font-bold disabled:opacity-50"
                    x-text="trabajando ? 'Validando… ' + hechas + ' de ' + total : (faltan ? '🔎 Validar ' + faltan + ' en SUNAT' : '✔ Todas validadas')"></button>
            <template x-teleport="body">
                <div x-show="resumen" x-cloak class="fixed bottom-4 right-4 z-50 w-96 max-w-[calc(100vw-2rem)] rounded-2xl bg-white shadow-2xl ring-1 ring-slate-200 p-4 text-sm">
                    <div class="flex items-center gap-2 mb-2"><b class="flex-1">Validación en SUNAT</b><button type="button" @click="resumen = false; location.reload()" class="text-slate-400">✕</button></div>
                    <div class="h-2 rounded-full bg-slate-100 overflow-hidden mb-2"><div class="h-full bg-emerald-500 transition-all" :style="`width: ${total ? Math.round(hechas * 100 / total) : 0}%`"></div></div>
                    <p class="text-slate-600" x-text="error || (trabajando ? 'Consultando…' : 'Listo: ' + hechas + ' consultada(s).')" :class="error ? 'text-rose-700 font-semibold' : ''"></p>
                    <p x-show="malas.length" class="mt-2 font-bold text-rose-700" x-text="malas.length + ' con problema:'"></p>
                    <ul class="mt-1 max-h-40 overflow-y-auto text-xs space-y-0.5">
                        <template x-for="m in malas"><li><b x-text="m.documento"></b> <span x-text="m.proveedor"></span> · <span class="font-bold text-rose-700" x-text="m.estado"></span></li></template>
                    </ul>
                </div>
            </template>
        </div>
        <a href="{{ route('compras.pedidos') }}" class="h-10 px-4 inline-flex items-center rounded-xl bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-100 text-sm font-bold">🛒 Armar pedidos</a>
        <a href="{{ route('compras.comparar') }}" class="h-10 px-4 inline-flex items-center rounded-xl bg-sky-50 text-sky-700 ring-1 ring-sky-200 hover:bg-sky-100 text-sm font-bold">🏷️ ¿A quién le compro más barato?</a>
        <a href="{{ route('compras.create') }}" class="h-10 px-5 inline-flex items-center rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-bold">+ Nueva compra</a>
    </div>

    @if ($enTransito && $estado !== 'transito')
        <a href="{{ route('compras.index', ['estado' => 'transito', 'desde' => '2000-01-01', 'hasta' => now()->toDateString()]) }}"
           class="flex items-center gap-2 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 px-4 py-3 text-sm font-semibold hover:bg-amber-100">
            🚚 {{ $enTransito }} compra(s) con mercadería en tránsito: aún no está en tu almacén. Ver y recibir →</a>
    @endif

    {{-- Candado de meses: lo ya declarado no se toca (el mismo cierre del Libro Diario) --}}
    @php
        $nombreMes = fn ($p) => \Illuminate\Support\Str::ucfirst(\Carbon\Carbon::createFromFormat('!Ym', $p)->locale('es')->isoFormat('MMMM YYYY'));
        $mesCerrado = fn ($fecha) => $fecha && in_array(substr(str_replace('-', '', (string) $fecha), 0, 6), $mesesCerrados, true);
    @endphp
    @if (auth()->user()->esAdmin())
        <details class="bg-white rounded-2xl shadow-sm" @if (session('success') && str_contains((string) session('success'), 'cerrado') || str_contains((string) session('success'), 'abierto')) open @endif>
            <summary class="cursor-pointer list-none px-4 py-3 flex flex-wrap items-center gap-2">
                <span class="font-bold text-slate-700">🔒 Meses cerrados</span>
                @forelse (array_slice($mesesCerrados, 0, 4) as $p)
                    <span class="rounded-full bg-slate-100 text-slate-600 text-xs font-semibold px-2 py-0.5">{{ $nombreMes($p) }}</span>
                @empty
                    <span class="text-xs text-slate-400">Ninguno todavía</span>
                @endforelse
                @if (count($mesesCerrados) > 4)<span class="text-xs text-slate-400">y {{ count($mesesCerrados) - 4 }} más</span>@endif
                <span class="ml-auto text-xs text-indigo-700 font-semibold">Administrar ▾</span>
            </summary>
            <div class="px-4 pb-4 space-y-3 text-sm">
                <p class="text-slate-500">Cuando ya declaraste un mes, ciérralo: sus compras y gastos ya no se podrán registrar, editar ni anular
                    (el stock, los costos y lo declarado quedan como están). Es el mismo cierre del Libro Diario.</p>
                <form method="POST" action="{{ route('compras.mes') }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    <input type="hidden" name="accion" value="cerrar">
                    <label class="text-xs font-semibold text-slate-500">Mes a cerrar
                        <input type="month" name="mes" value="{{ now()->subMonth()->format('Y-m') }}" max="{{ now()->format('Y-m') }}" required class="block mt-1 h-10 rounded-xl border-slate-300 text-sm"></label>
                    <button class="h-10 px-4 rounded-xl bg-slate-800 hover:bg-slate-900 text-white text-sm font-bold"
                            onclick="return confirm('¿Cerrar este mes? Sus compras y gastos ya no se podrán cambiar.')">🔒 Cerrar mes</button>
                </form>
                @if ($mesesCerrados)
                    <div class="flex flex-wrap gap-2">
                        @foreach ($mesesCerrados as $p)
                            <form method="POST" action="{{ route('compras.mes') }}" class="inline-flex items-center gap-2 rounded-xl bg-slate-50 ring-1 ring-slate-200 pl-3 pr-1 py-1">
                                @csrf
                                <input type="hidden" name="accion" value="abrir">
                                <input type="hidden" name="mes" value="{{ substr($p, 0, 4).'-'.substr($p, 4, 2) }}">
                                <span class="font-semibold text-slate-700">🔒 {{ $nombreMes($p) }}</span>
                                <button class="text-xs font-semibold text-rose-600 hover:bg-rose-50 rounded-lg px-2 py-1"
                                        onclick="return confirm('¿Reabrir {{ $nombreMes($p) }}? Se podrán cambiar sus compras y gastos (queda en la bitácora).')">Reabrir</button>
                            </form>
                        @endforeach
                    </div>
                @endif
            </div>
        </details>
    @endif

    <div class="grid grid-cols-3 gap-3">
        <div class="bg-white rounded-2xl shadow-sm p-4">
            <p class="text-xs font-semibold text-slate-500">Compras</p>
            <p class="text-2xl font-extrabold">{{ $totales->cantidad ?? 0 }}</p>
        </div>
        <div class="bg-white rounded-2xl shadow-sm p-4">
            <p class="text-xs font-semibold text-slate-500">Total comprado (S/)</p>
            <p class="text-2xl font-extrabold text-indigo-700">{{ number_format($totales->total ?? 0, 2) }}</p>
        </div>
        <div class="bg-white rounded-2xl shadow-sm p-4">
            <p class="text-xs font-semibold text-slate-500">Por pagar (crédito)</p>
            <p class="text-2xl font-extrabold {{ ($totales->por_pagar ?? 0) > 0 ? 'text-rose-600' : 'text-slate-300' }}">{{ number_format($totales->por_pagar ?? 0, 2) }}</p>
        </div>
    </div>

    <div class="bg-white rounded-2xl shadow-sm overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-slate-50 text-slate-500 text-xs uppercase">
                <tr>
                    <th class="text-left px-4 py-3">Fecha</th>
                    <th class="text-left px-4 py-3">Documento</th>
                    <th class="text-left px-4 py-3">Proveedor</th>
                    <th class="text-left px-4 py-3">Pago</th>
                    <th class="text-right px-4 py-3">Total</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($compras as $c)
                    <tr class="{{ $c->est_compra === 'Anulado' ? 'bg-rose-50/40 text-slate-400' : '' }}">
                        <td class="px-4 py-3 whitespace-nowrap">
                            {{ \Carbon\Carbon::parse($c->com_fec)->format('d/m/Y') }}
                            @if ($c->com_fec_ing && $c->com_fec_ing !== $c->com_fec)
                                <span class="block text-[11px] text-slate-400">Ingresó {{ \Carbon\Carbon::parse($c->com_fec_ing)->format('d/m/Y') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <span class="font-semibold">{{ $c->com_doc_ser }}-{{ $c->com_doc_num }}</span>
                            <span class="block text-[11px] text-slate-400">{{ $documentos[$c->tdocod] ?? $c->tdocod }}</span>
                        </td>
                        <td class="px-4 py-3">
                            <span class="font-semibold">{{ $c->prov_raz }}</span>
                            <span class="block text-[11px] text-slate-400">{{ $c->prov_ruc }}</span>
                            @if ($s = $ssco[preg_match('/^\d{11}$/', (string) $c->prov_ruc) ? $c->prov_ruc : $c->prov_num] ?? null)
                                <span class="inline-block mt-0.5 rounded bg-rose-600 px-1.5 text-[10px] font-black text-white" title="{{ \App\Support\Sunat\Ssco::NOMBRES[$s->tipo] }}: su factura no da crédito fiscal ni sustenta gasto">⛔ SSCO</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            {{ $c->cre_dia_nom }}
                            @if ($c->saldofactura > 0)
                                <span class="block text-[11px] text-rose-600">Debe {{ number_format($c->saldofactura, 2) }} · vence {{ \Carbon\Carbon::parse($c->com_fec_ven)->format('d/m/Y') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right font-bold whitespace-nowrap">
                            {{ $c->mon_id === 'USD' ? '$' : 'S/' }} {{ number_format($c->total_com, 2) }}
                            @if ($c->est_compra === 'Anulado')<span class="block text-[11px] font-semibold text-rose-600">ANULADA</span>@endif
                            @if ($c->est_compra === 'Registrado' && $c->en_transito)
                                <span class="block text-[11px] font-semibold text-amber-700">🚚 EN TRÁNSITO · {{ \Carbon\Carbon::parse($c->com_fec)->diffInDays(now()) }} día(s)</span>
                            @endif
                            @if ($c->orden_compra)<span class="block text-[11px] text-slate-400">{{ $c->orden_compra }}</span>@endif
                        </td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            @if ($c->est_compra !== 'Anulado' && in_array($c->tdocod, ['01', '03', '07', '08'], true))
                                <span class="mr-3">@include('empresas.sunat._boton_consultar', ['url' => route('compras.consultar_sunat', $c->com_cab_id),
                                    'estado' => $c->sunat_consultado ?? null ? $c->sunat_estado : null, 'consultado' => $c->sunat_consultado ?? null])</span>
                            @endif
                            @php $bloqueada = $mesCerrado($c->com_fec) || $mesCerrado($c->com_fec_ing); @endphp
                            @if ($c->est_compra === 'Registrado' && $c->en_transito)
                                <form method="POST" action="{{ route('compras.recibir', $c->com_cab_id) }}" class="inline-flex items-center gap-1 mr-3"
                                      onsubmit="return confirm('¿Llegó la mercadería de {{ $c->com_doc_ser }}-{{ $c->com_doc_num }}? Entrará al stock del almacén.')">
                                    @csrf
                                    <input type="date" name="fecha" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="h-8 rounded-lg border-slate-300 text-xs">
                                    <button class="h-8 px-2 rounded-lg bg-amber-500 hover:bg-amber-600 text-white text-xs font-bold">Recibir</button>
                                </form>
                            @endif
                            @if ($bloqueada)<span class="text-xs font-semibold text-slate-400 mr-3" title="Mes cerrado: ya no se edita ni se anula">🔒 Mes cerrado</span>@endif
                            <a href="{{ route('compras.edit', $c->com_cab_id) }}" class="text-xs font-semibold text-indigo-700 hover:underline mr-3">
                                {{ $c->est_compra === 'Registrado' && ! $bloqueada ? 'Editar' : 'Ver' }}
                            </a>
                            @if ($c->est_compra === 'Registrado' && ! $bloqueada)
                                <form method="POST" action="{{ route('compras.anular', $c->com_cab_id) }}" class="inline"
                                      onsubmit="return confirm('¿Anular la compra {{ $c->com_doc_ser }}-{{ $c->com_doc_num }}? Su mercadería saldrá del stock.')">
                                    @csrf
                                    <button class="text-xs font-semibold text-rose-600 hover:underline">Anular</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-12 text-center text-slate-400">No hay compras en este rango. Registra una con “+ Nueva compra”.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div>{{ $compras->links() }}</div>
</div>
<script>
    function validarCompras(url, desde, hasta, faltan) {
        return {
            faltan, total: faltan, hechas: 0, trabajando: false, resumen: false, error: '', malas: [],
            async iniciar() {
                this.trabajando = true; this.resumen = true; this.error = ''; this.malas = []; this.hechas = 0; this.total = this.faltan;
                try {
                    while (this.faltan > 0) {
                        const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify({ desde, hasta }) });
                        const d = await r.json().catch(() => ({}));
                        for (const h of d.hechas || []) { this.hechas++; if (h.color !== 'emerald') this.malas.push(h); }
                        this.faltan = d.faltan ?? 0;
                        if (!r.ok) { this.error = d.error || 'No se pudo consultar.'; break; }
                        if (!(d.hechas || []).length) break;
                    }
                } catch (e) { this.error = 'Sin conexión con el servidor.'; }
                this.trabajando = false;
            },
        };
    }
</script>
@endsection
