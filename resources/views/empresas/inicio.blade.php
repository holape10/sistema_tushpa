@extends('layouts.app')
@section('title', 'Inicio')
@section('content')
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        .acceso { background: linear-gradient(135deg, var(--c) 0%, color-mix(in srgb, var(--c) 72%, #000) 100%); }
        .acceso:hover { transform: translateY(-6px); box-shadow: 0 18px 30px -10px color-mix(in srgb, var(--c) 70%, transparent); filter: brightness(1.06); }
        .acceso:hover .acceso-fondo { transform: rotate(-8deg) scale(1.15); }
    </style>

    @php
        // Sin el RUC/DNI delante (el usuario administrador se llama "RUC RAZÓN SOCIAL")
        $nombre = trim(preg_replace(['/^\d{8,11}\s+/', '/[\s.]+$/'], '', auth()->user()->apeusu ?: auth()->user()->name)) ?: auth()->user()->name;
        $totalAccesos = $grupos->flatten(1)->count();
        $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    @endphp

    <div class="space-y-4" x-data="{ q: '', todos: @js($grupos->flatten(1)->map(fn ($a) => $a['nombre'].' '.$a['grupo'])->merge($reportes->map(fn ($r) => 'reporte '.$r['nombre']))->values()), ver(t) { const n = s => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase(); return !this.q.trim() || n(t).includes(n(this.q.trim())); } }">
        {{-- Cabecera: fecha y empresa --}}
        <div class="relative overflow-hidden rounded-2xl bg-gradient-to-br from-indigo-700 via-indigo-600 to-violet-600 text-white px-4 py-3 shadow-lg isolate">
            <x-kene-adorno />
            <div class="relative flex flex-wrap items-center gap-3">
                <div class="min-w-0 mr-auto">
                    <p class="text-indigo-200 text-xs font-medium" x-data="{ t: '' }" x-init="const f = () => t = new Date().toLocaleString('es-PE', { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }); f(); setInterval(f, 30000)" x-text="t"></p>
                    <h1 class="text-lg md:text-xl font-extrabold leading-tight truncate">{{ $nombre }}</h1>
                </div>
                @if ($dia)
                    <a href="{{ url('/sunat/envios') }}" class="rounded-xl bg-white/10 hover:bg-white/20 px-3 py-1.5 text-sm font-bold">
                        <i class="fas fa-cloud-arrow-up mr-1 text-indigo-200"></i>SUNAT: {{ $pendientesSunat ? $pendientesSunat.' pendiente(s)' : 'al día ✔' }}</a>
                @endif
            </div>
        </div>

        @if ($dia)
            {{-- Tu día: lo vendido contra el mismo día de la semana pasada, la meta y la curva de hoy sobre un día normal --}}
            @php
                $c = $dia['curva'];
                $tope = max(1, max(array_filter(array_merge($c['normal'], $c['hoy']), fn ($v) => $v !== null) ?: [1]));
                $x = fn ($i) => round($i * 600 / 23, 1);
                $y = fn ($v) => round(150 - $v / $tope * 140, 1);
                $normal = collect($c['normal'])->map(fn ($v, $i) => $x($i).','.$y($v))->implode(' ');
                $hoyPts = collect($c['hoy'])->filter(fn ($v) => $v !== null)->map(fn ($v, $i) => $x($i).','.$y($v));
                $ultimo = $hoyPts->keys()->last();
                $var = $dia['variacion'];
            @endphp
            <section class="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] bg-white rounded-2xl shadow-sm p-4">
                <div class="space-y-3">
                    <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Vendido hoy</p>
                    <p class="text-4xl font-black text-slate-800 leading-none">{{ $soles($dia['total']) }}</p>
                    @if ($var !== null)
                        <p class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-sm font-bold {{ $var >= 0 ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700' }}">
                            {{ $var >= 0 ? '▲' : '▼' }} {{ abs($var) }}% <span class="font-medium">vs el {{ $dia['dia'] }} pasado a esta hora ({{ $soles($dia['antes']) }})</span></p>
                    @elseif ($dia['antes'] <= 0)
                        <p class="text-sm text-slate-400">El {{ $dia['dia'] }} pasado a esta hora no había ventas.</p>
                    @endif
                    <div class="flex gap-6 text-sm">
                        <p><span class="block text-xs text-slate-400">Comprobantes</span><b class="text-lg text-slate-700">{{ $dia['tickets'] }}</b></p>
                        <p><span class="block text-xs text-slate-400">Ticket promedio</span><b class="text-lg text-slate-700">{{ $soles($dia['promedio']) }}</b></p>
                    </div>
                    @if ($dia['meta'])
                        <div>
                            <div class="flex justify-between text-xs font-semibold text-slate-500"><span>{{ $dia['metaTexto'] }}: {{ $soles($dia['meta']) }}</span><span>{{ $dia['avance'] }}%</span></div>
                            <div class="mt-1 h-2.5 rounded-full bg-slate-100 overflow-hidden"><div class="h-full rounded-full {{ $dia['avance'] >= 100 ? 'bg-emerald-500' : 'bg-indigo-500' }}" style="width: {{ min(100, $dia['avance']) }}%"></div></div>
                            <p class="mt-1 text-xs text-slate-400">{{ $dia['avance'] >= 100 ? '¡Meta cumplida! 🎉' : 'Faltan '.$soles(max(0, $dia['meta'] - $dia['total'])) }}</p>
                        </div>
                    @endif
                </div>
                <div>
                    <div class="flex items-center gap-4 text-xs font-semibold text-slate-500 mb-1">
                        <span class="inline-flex items-center gap-1.5"><span class="w-3 h-1.5 rounded bg-indigo-600"></span>Hoy</span>
                        <span class="inline-flex items-center gap-1.5"><span class="w-3 h-3 rounded bg-slate-200"></span>Un {{ $dia['dia'] }} normal (promedio de 4 semanas)</span>
                    </div>
                    <svg viewBox="0 0 600 170" class="w-full h-40" preserveAspectRatio="none" role="img" aria-label="Ventas acumuladas de hoy por hora">
                        <polygon points="0,150 {{ $normal }} 600,150" fill="#e2e8f0" />
                        @if ($hoyPts->count() > 1)
                            <polyline points="{{ $hoyPts->implode(' ') }}" fill="none" stroke="#4f46e5" stroke-width="3" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
                        @endif
                        @if ($ultimo !== null)
                            <circle cx="{{ $x($ultimo) }}" cy="{{ $y($c['hoy'][$ultimo]) }}" r="5" fill="#4f46e5" />
                        @endif
                        @foreach ([0, 6, 12, 18] as $i)
                            <text x="{{ $x($i) + 2 }}" y="166" font-size="11" fill="#94a3b8">{{ \App\Support\PanelDueno::hora($c['horas'][$i]) }}</text>
                        @endforeach
                    </svg>
                </div>
            </section>
        @endif

        @if ($panaderia && ($panaderia['sugerencia']->isNotEmpty() || $panaderia['encargos']->isNotEmpty()))
            <section class="grid gap-3 sm:grid-cols-2">
                @if ($panaderia['sugerencia']->isNotEmpty())
                    <a href="{{ route('panaderia.produccion') }}" class="block bg-white rounded-2xl shadow-sm p-4 hover:ring-2 hover:ring-amber-300">
                        <p class="font-bold text-slate-800">🥖 Para hornear hoy</p>
                        <ul class="mt-1 text-sm text-slate-600">
                            @foreach ($panaderia['sugerencia'] as $sg)
                                <li class="flex justify-between"><span>{{ $sg['nombre'] }}</span><b>{{ rtrim(rtrim(number_format($sg['bolsas'], 1), '0'), '.') }} {{ mb_strtolower($sg['tanda']) }}{{ $sg['bolsas'] == 1 ? '' : 's' }}</b></li>
                            @endforeach
                        </ul>
                        <p class="mt-1 text-xs text-slate-400">Según lo que salió este día las últimas 4 semanas.</p>
                    </a>
                @endif
                @if ($panaderia['encargos']->isNotEmpty())
                    <a href="{{ route('panaderia.encargos') }}" class="block bg-white rounded-2xl shadow-sm p-4 hover:ring-2 hover:ring-pink-300">
                        <p class="font-bold text-slate-800">🎂 Encargos por entregar</p>
                        <ul class="mt-1 text-sm text-slate-600">
                            @foreach ($panaderia['encargos']->take(6) as $e)
                                <li class="flex justify-between gap-2"><span class="truncate">{{ $e->pronom }} · {{ $e->clinom }}</span>
                                    <b class="{{ $e->fecha_entrega < now()->toDateString() ? 'text-red-600' : '' }}">{{ $e->fecha_entrega === now()->toDateString() ? 'Hoy' : \Carbon\Carbon::parse($e->fecha_entrega)->format('d/m') }}{{ $e->hora ? ' '.$e->hora : '' }}</b></li>
                            @endforeach
                        </ul>
                    </a>
                @endif
            </section>
        @endif

        @if ($caja || $vendedor || $contador)
            {{-- Lo de cada rol: la caja del cajero, los pedidos del vendedor, el SIRE del contador --}}
            <section class="grid gap-3 sm:grid-cols-2">
                @if ($caja)
                    <div class="rounded-2xl bg-white shadow-sm p-4 flex flex-wrap items-center gap-4">
                        <span class="w-12 h-12 rounded-xl flex items-center justify-center text-xl {{ $caja['abierta'] ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700' }}"><i class="fas fa-cash-register"></i></span>
                        <div class="flex-1 min-w-[10rem]">
                            @if ($caja['abierta'])
                                <p class="font-black text-slate-800">Tu caja está abierta desde las {{ $caja['desde'] }}</p>
                                <p class="text-sm text-slate-500">Vendido en tu turno: <b>{{ $soles($caja['ventas']) }}</b>@if ($caja['efectivo'] !== null) · Efectivo que debe haber: <b>{{ $soles($caja['efectivo']) }}</b>@endif</p>
                            @else
                                <p class="font-black text-slate-800">Tu caja está cerrada</p>
                                <p class="text-sm text-slate-500">Ábrela con el monto inicial para empezar a vender.</p>
                            @endif
                        </div>
                        <a href="{{ $caja['abierta'] ? url('/punto-venta') : route('turnos.index') }}" class="h-12 px-6 inline-flex items-center rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-black">
                            {{ $caja['abierta'] ? 'Ir a vender →' : 'Abrir caja' }}</a>
                    </div>
                @endif
                @if ($vendedor)
                    <div class="rounded-2xl bg-white shadow-sm p-4 flex flex-wrap items-center gap-4">
                        <span class="w-12 h-12 rounded-xl bg-sky-100 text-sky-700 flex items-center justify-center text-xl"><i class="fas fa-clipboard-list"></i></span>
                        <div class="flex-1 min-w-[10rem]">
                            <p class="font-black text-slate-800">Hoy armaste {{ $vendedor['pedidos'] }} pedido(s) · {{ $soles($vendedor['total']) }}</p>
                            <p class="text-sm text-slate-500">{{ $vendedor['cobrados'] }} ya cobrado(s) en caja</p>
                        </div>
                        <a href="{{ route(auth()->user()->rutaInicio() === 'pv.pedido' ? 'pv.pedido' : 'pv.index') }}" class="h-12 px-6 inline-flex items-center rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-black">Tomar pedido →</a>
                    </div>
                @endif
                @if ($contador)
                    @php $periodo = now()->subMonthNoOverflow()->format('Ym'); @endphp
                    <div class="rounded-2xl bg-white shadow-sm p-4 flex flex-wrap items-center gap-3">
                        <span class="w-12 h-12 rounded-xl bg-blue-100 text-blue-700 flex items-center justify-center text-xl"><i class="fas fa-landmark"></i></span>
                        <div class="flex-1 min-w-[10rem]">
                            <p class="font-black text-slate-800">Toca declarar {{ now()->subMonthNoOverflow()->locale('es')->translatedFormat('F Y') }}</p>
                            <p class="text-sm text-slate-500">Revisa compras y ventas con su detalle antes de descargar.</p>
                        </div>
                        <a href="{{ route('sire.detalle', ['periodo' => $periodo]) }}" class="h-10 px-4 inline-flex items-center rounded-xl bg-indigo-600 text-white text-sm font-bold">Compras</a>
                        <a href="{{ route('sire.ventas.detalle', ['periodo' => $periodo]) }}" class="h-10 px-4 inline-flex items-center rounded-xl bg-indigo-50 text-indigo-700 text-sm font-bold">Ventas</a>
                    </div>
                @endif
            </section>
        @endif

        @if ($dia || $descubrimientos)
            <section class="grid gap-4 lg:items-start {{ $dia && $descubrimientos ? 'lg:grid-cols-2' : '' }}">
                @if ($dia)
                    {{-- Atiende esto hoy: lo que el sistema ya sabe que falta, con su botón --}}
                    <div class="bg-white rounded-2xl shadow-sm p-4">
                        <h2 class="font-black text-slate-800 mb-3">📋 Atiende esto hoy</h2>
                        @forelse ($pendientes as $p)
                            <div class="flex items-center gap-3 py-2.5 {{ $loop->first ? '' : 'border-t border-slate-100' }}">
                                <span class="text-2xl w-8 text-center">{{ $p['icono'] }}</span>
                                <div class="flex-1 min-w-0">
                                    <p class="font-bold text-slate-800 leading-tight">{{ $p['titulo'] }}</p>
                                    <p class="text-xs text-slate-500 truncate">{{ $p['detalle'] }}</p>
                                </div>
                                <a href="{{ $p['url'] }}" class="shrink-0 h-9 px-3 inline-flex items-center rounded-lg text-xs font-bold {{ $p['nivel'] === 'alto' ? 'bg-rose-600 text-white hover:bg-rose-700' : 'bg-indigo-50 text-indigo-700 hover:bg-indigo-100' }}">{{ $p['boton'] }}</a>
                            </div>
                        @empty
                            <div class="flex items-center gap-3 rounded-xl bg-emerald-50 p-4">
                                <span class="text-3xl">✅</span>
                                <div><p class="font-black text-emerald-800">Todo en orden</p><p class="text-sm text-emerald-700">No hay nada pendiente por ahora.</p></div>
                            </div>
                        @endforelse
                    </div>
                @endif
                @if ($descubrimientos)
                    {{-- Lo que el sistema descubrió en tus ventas --}}
                    <div class="rounded-2xl p-4 text-white bg-gradient-to-br from-violet-700 via-indigo-700 to-slate-900 shadow-sm">
                        <h2 class="font-black mb-3">✨ Lo que descubrí en tus ventas</h2>
                        <div class="space-y-2.5">
                            @foreach ($descubrimientos as $d)
                                <div class="flex gap-3 rounded-xl bg-white/10 p-3">
                                    <span class="text-2xl">{{ $d['icono'] }}</span>
                                    <p class="flex-1 text-sm leading-snug">{{ $d['texto'] }}
                                        @if ($d['url'])<a href="{{ $d['url'] }}" class="ml-1 font-bold text-amber-300 hover:underline whitespace-nowrap">Ver →</a>@endif</p>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </section>
        @endif

        @if ($requerimientos->isNotEmpty())
            <section class="rounded-2xl bg-indigo-50 ring-1 ring-indigo-200 p-4 sm:p-5">
                <div class="flex flex-wrap items-center gap-2 mb-3">
                    <h2 class="font-black text-indigo-900">📝 Requerimientos por comprar ({{ $requerimientos->count() }})</h2>
                    <span class="text-sm text-indigo-800">Lo que pidió cocina o almacén. Ábrelo en el mercado y marca lo que compras.</span>
                    <a href="{{ route('requerimientos.index', ['estado' => 'PENDIENTE']) }}" class="ml-auto text-sm font-bold text-indigo-900 underline">Ver todos</a>
                </div>
                <div class="flex flex-wrap gap-2">
                    @foreach ($requerimientos as $rq)
                        <a href="{{ route('requerimientos.show', $rq->id) }}" class="inline-flex items-center gap-2 rounded-xl bg-white px-3 py-2 text-sm shadow-sm ring-1 ring-indigo-200 hover:ring-indigo-400">
                            <b class="font-mono text-indigo-700">{{ \App\Support\Requerimientos::codigo($rq) }}</b>
                            @if ($rq->urgente)<span class="rounded-md bg-rose-600 px-1.5 text-xs font-black text-white">URGENTE</span>@endif
                            @if ($rq->estado === 'EN CAMINO')<span class="rounded-md bg-sky-600 px-1.5 text-xs font-black text-white">🚚 POR RECIBIR</span>@endif
                            <span class="text-gray-700">para el {{ \Carbon\Carbon::parse($rq->fecha_para)->locale('es')->isoFormat('ddd D') }} · {{ $rq->lineas }} producto(s){{ $rq->sucursal_origen ? ' · lo pide la sede '.$rq->sede : '' }}</span>
                            <span class="text-xs text-gray-400">{{ $rq->pidio }}</span>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif

        @if ($rapidos->isNotEmpty())
            {{-- Accesos rápidos: los que este usuario más usa (el sistema los aprende solo) --}}
            <section>
                <h2 class="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-slate-500 mb-2">
                    ⚡ Lo que más usas <span class="kene kene-franja flex-1 h-3 text-slate-300" aria-hidden="true"></span>
                </h2>
                <div class="grid gap-3 grid-cols-2 sm:grid-cols-3 lg:grid-cols-6">
                    @foreach ($rapidos as $a)
                        <a href="{{ $a['url'] }}" style="--c: {{ $a['color'] }}"
                           class="acceso group relative isolate overflow-hidden rounded-2xl text-white shadow-md transition duration-300 h-28 flex flex-col items-center justify-center gap-2 px-2 text-center">
                            <i class="acceso-fondo fas {{ $a['icono'] }} absolute -right-3 -bottom-4 transition duration-500 text-7xl" style="opacity:.14"></i>
                            <span class="relative w-11 h-11 text-xl rounded-xl bg-white/20 ring-1 ring-white/30 flex items-center justify-center"><i class="fas {{ $a['icono'] }}"></i></span>
                            <span class="relative font-extrabold uppercase leading-tight text-xs md:text-sm">{{ $a['nombre'] }}</span>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Todas las opciones del menú, plegadas (el menú lateral ya las tiene) --}}
        <details class="group bg-white/60 rounded-2xl" @if (! $dia && $rapidos->isEmpty()) open @endif>
            <summary class="cursor-pointer select-none list-none flex items-center gap-2 px-4 py-3 text-sm font-bold text-slate-600 hover:text-indigo-700">
                <i class="fas fa-chevron-right transition group-open:rotate-90"></i> Todas mis opciones ({{ $totalAccesos }})
            </summary>
            <div class="px-4 pb-4">
                <label class="relative block w-full sm:w-72 mb-4">
                    <i class="fas fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-sm"></i>
                    <input x-model="q" type="search" placeholder="Buscar opción…" class="w-full h-9 rounded-xl border-slate-300 text-sm pl-9">
                </label>
            @forelse ($grupos as $grupo => $accesos)
                @php $principal = $grupo === 'Principal'; @endphp
                <section class="mb-7" x-data="{ lista: @js($accesos->map(fn ($a) => $a['nombre'].' '.$a['grupo'])) }" x-show="lista.some(t => ver(t))">
                    <h2 class="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-slate-500 mb-3">
                        {{ $principal ? 'Accesos principales' : $grupo }}
                        <span class="kene kene-franja flex-1 h-3 text-slate-300" aria-hidden="true"></span>
                    </h2>
                    <div class="grid gap-4 {{ $principal ? 'grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5' : 'grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 xl:grid-cols-6' }}">
                        @foreach ($accesos as $a)
                            <a href="{{ $a['url'] }}" x-show="ver(@js($a['nombre'] . ' ' . $a['grupo']))" style="--c: {{ $a['color'] }}"
                               class="acceso group relative isolate overflow-hidden rounded-2xl text-white shadow-md transition duration-300 flex flex-col {{ $principal ? 'h-40' : 'h-32' }}">
                                <x-kene-esquina />
                                <i class="acceso-fondo fas {{ $a['icono'] }} absolute -right-3 -bottom-4 transition duration-500 {{ $principal ? 'text-8xl' : 'text-7xl' }}" style="opacity:.14"></i>
                                <div class="relative flex-1 flex flex-col items-center justify-center gap-2 px-3 text-center">
                                    <span class="{{ $principal ? 'w-16 h-16 text-3xl' : 'w-12 h-12 text-xl' }} rounded-2xl bg-white/20 ring-1 ring-white/30 flex items-center justify-center shadow-inner">
                                        <i class="fas {{ $a['icono'] }}"></i>
                                    </span>
                                    <span class="font-extrabold uppercase leading-tight {{ $principal ? 'text-sm md:text-base' : 'text-xs md:text-sm' }}">{{ $a['nombre'] }}</span>
                                </div>
                                <div class="relative bg-black/15 text-[11px] font-medium py-1.5 text-center group-hover:bg-black/25 transition">
                                    Click para entrar <i class="fas fa-circle-arrow-right ml-0.5 group-hover:translate-x-1 transition inline-block"></i>
                                </div>
                            </a>
                        @endforeach
                    </div>
                </section>
            @empty
                <div class="bg-white rounded-2xl p-10 text-center text-slate-500 shadow-sm">
                    <i class="fas fa-lock text-4xl mb-3 text-slate-300"></i>
                    <p>Aún no tienes opciones asignadas en tu menú. Pide al administrador que te las active.</p>
                </div>
            @endforelse

            @if ($reportes->isNotEmpty())
                <section class="mb-7" x-data="{ lista: @js($reportes->map(fn ($r) => 'reporte '.$r['nombre'])) }" x-show="lista.some(t => ver(t))">
                    <h2 class="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-slate-500 mb-3">
                        Reportes <span class="kene kene-franja flex-1 h-3 text-slate-300" aria-hidden="true"></span>
                    </h2>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($reportes as $r)
                            <a href="{{ $r['url'] }}" x-show="ver(@js('reporte ' . $r['nombre']))"
                               class="inline-flex items-center gap-2 rounded-xl bg-white shadow-sm ring-1 ring-slate-200 px-3.5 py-2 text-sm font-medium text-slate-700 hover:ring-indigo-400 hover:text-indigo-700 hover:-translate-y-0.5 transition">
                                <i class="fas fa-chart-column text-indigo-500"></i> {{ $r['nombre'] }}
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif

            <p x-show="q.trim() && !todos.some(t => ver(t))" x-cloak class="text-center text-slate-500 py-8">
                No hay opciones con “<span x-text="q"></span>”.
            </p>
            </div>
        </details>
    </div>
@endsection
