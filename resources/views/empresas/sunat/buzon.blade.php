@extends('layouts.app')
@section('title', 'Buzón SUNAT')

@section('content')
@php
    $estados = \App\Support\Sunat\BuzonSol::ESTADOS;
    $leido = \App\Support\Sunat\BuzonSol::LEIDO;
@endphp
<div class="max-w-6xl mx-auto space-y-4" x-data="buzonSunat()">
    @include('empresas.partials.alert')

    <div class="flex flex-wrap items-center gap-3">
        <h1 class="text-xl font-black text-slate-800 flex-1">📩 Buzón SUNAT @if ($sinVer)<span class="ml-1 rounded-full bg-rose-600 px-2 py-0.5 text-xs text-white align-middle">{{ $sinVer }} sin ver</span>@endif</h1>
        <form class="flex flex-wrap gap-2">
            @if ($variasEmpresas)
                <select name="empresa" onchange="this.form.submit()" class="h-9 rounded-lg border-slate-300 text-sm">
                    <option value="">Todas las empresas</option>
                    @foreach ($empresas as $e)<option value="{{ $e->ruc }}" @selected($ruc === $e->ruc)>{{ $e->nombre }}</option>@endforeach
                </select>
            @endif
            @foreach (['todas' => 'Todas', 'notificaciones' => 'Notificaciones', 'mensajes' => 'Mensajes'] + ($conSunafil ? ['sunafil' => 'SUNAFIL'] : []) + ['nuevas' => 'Sin ver', 'urgentes' => 'Urgentes'] as $v => $t)
                <button name="ver" value="{{ $v }}" class="h-9 px-3 rounded-lg text-sm font-bold {{ $filtro === $v ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600' }}">{{ $t }}</button>
            @endforeach
        </form>
        @if ($puedeConfigurar && $variasEmpresas && $empresas->contains(fn ($e) => ! $e->activo && $e->conClave))
            <form method="POST" action="{{ route('sunat.buzon.activar_todas') }}" onsubmit="return confirm('¿Revisar el buzón de todas las empresas que tienen clave SOL?')">
                @csrf
                <button class="h-9 px-3 rounded-lg bg-white text-sm font-bold text-indigo-700 hover:bg-indigo-50">📩 Activar en todas</button>
            </form>
        @endif
        @if ($sinVer)
            <form method="POST" action="{{ route('sunat.buzon.vistas') }}" onsubmit="return confirm('¿Marcar todas como vistas?')">
                @csrf
                @if ($ruc)<input type="hidden" name="empresa" value="{{ $ruc }}">@endif
                <button class="h-9 px-3 rounded-lg bg-white text-sm font-bold text-emerald-700 hover:bg-emerald-50">✓ Marcar todas vistas</button>
            </form>
        @endif
    </div>

    {{-- Empresas: si se revisan, cómo fue la última vez y revisar ahora --}}
    <section class="bg-white rounded-2xl shadow-sm divide-y divide-slate-100">
        @foreach ($empresas as $e)
            @php $u = $ultimas[$e->ruc] ?? null; $ok = $u && in_array($u->estado, $leido, true); @endphp
            <div class="px-4 py-3 flex flex-wrap items-center gap-3" x-data="{ abierto: false }">
                <span class="w-2.5 h-2.5 rounded-full {{ ! $e->activo ? 'bg-slate-300' : ($ok ? 'bg-emerald-500' : ($u ? 'bg-rose-500' : 'bg-amber-400')) }}"></span>
                <div class="flex-1 min-w-[12rem]">
                    <p class="font-bold text-slate-800 leading-tight">{{ $e->nombre }} <span class="text-xs font-normal text-slate-400">{{ $e->ruc }}</span></p>
                    <p class="text-xs text-slate-500">
                        @if (! $e->activo) Sin revisar
                        @elseif ($u) {{ $estados[$u->estado] ?? $u->estado }} · {{ \Carbon\Carbon::parse($u->created_at)->format('d/m H:i') }}@if (! $ok && $u->mensaje) · {{ $u->mensaje }}@endif
                        @else Pendiente de la primera revisión @endif
                        @if ($e->usuario) · usuario {{ $e->usuario }} @endif
                    </p>
                    @if ($conSunafil && $e->activo && $e->sunafil)
                        @php $us = $ultimasSunafil[$e->ruc] ?? null; @endphp
                        <p class="text-xs text-slate-500">⚖️ SUNAFIL: {{ $us ? ($estados[$us->estado] ?? $us->estado).' · '.\Carbon\Carbon::parse($us->created_at)->format('d/m H:i') : 'pendiente de la primera revisión' }}
                            @if ($us && ! in_array($us->estado, $leido, true) && $us->mensaje) · {{ \Illuminate\Support\Str::limit($us->mensaje, 90) }}@endif</p>
                    @endif
                </div>
                @if ($e->activo)
                    <button type="button" @click="revisar('{{ $e->ruc }}', $el)" class="h-9 px-3 rounded-lg bg-indigo-50 text-indigo-700 text-xs font-bold hover:bg-indigo-100">↻ Revisar ahora</button>
                @endif
                @if ($puedeConfigurar)
                    <button type="button" @click="abierto = !abierto" class="h-9 px-3 rounded-lg text-xs font-bold text-slate-500 hover:bg-slate-100">⚙ Configurar</button>
                    <form x-show="abierto" x-cloak method="POST" action="{{ route('sunat.buzon.guardar', $e->ruc) }}" class="w-full grid gap-2 sm:grid-cols-[auto_1fr_1fr_auto] items-end rounded-xl bg-slate-50 p-3">
                        @csrf
                        <label class="inline-flex items-center gap-2 text-sm font-bold h-9">
                            <input type="hidden" name="activo" value="0"><input type="checkbox" name="activo" value="1" @checked($e->activo) class="rounded text-indigo-600"> Revisar este buzón</label>
                        @if ($conSunafil)
                            <label class="inline-flex items-center gap-2 text-sm font-bold h-9 sm:col-start-1">
                                <input type="hidden" name="sunafil" value="0"><input type="checkbox" name="sunafil" value="1" @checked($e->sunafil) class="rounded text-indigo-600"> ⚖️ También SUNAFIL</label>
                        @endif
                        <label class="text-xs font-semibold text-slate-500">Usuario SOL secundario <span class="font-normal">(opcional)</span>
                            <input name="buzon_usuario" value="{{ $e->usuario }}" maxlength="20" autocomplete="off" placeholder="{{ $e->conClave ? 'Clave SOL principal' : '' }}" class="mt-1 w-full h-9 rounded-lg border-slate-300 text-sm uppercase"></label>
                        <label class="text-xs font-semibold text-slate-500">Clave
                            <input type="password" name="buzon_clave" maxlength="100" autocomplete="new-password" placeholder="{{ $e->usuario ? '••••••' : '' }}" class="mt-1 w-full h-9 rounded-lg border-slate-300 text-sm"></label>
                        <div class="flex gap-2">
                            @if ($e->usuario)<label class="inline-flex items-center gap-1 text-xs text-slate-500 h-9"><input type="checkbox" name="quitar_secundario" value="1" class="rounded"> Quitar</label>@endif
                            <button class="h-9 px-4 rounded-lg bg-indigo-600 text-white text-sm font-bold">Guardar</button>
                        </div>
                    </form>
                @endif
            </div>
        @endforeach
    </section>

    <p x-show="aviso" x-text="aviso" x-cloak class="rounded-xl px-4 py-2 text-sm font-semibold" :class="avisoOk ? 'bg-emerald-50 text-emerald-800' : 'bg-rose-50 text-rose-700'"></p>

    {{-- Notificaciones --}}
    <section class="bg-white rounded-2xl shadow-sm overflow-hidden">
        @forelse ($notificaciones as $n)
            {{-- Al terminar de leer, la página vuelve a esta misma notificación, abierta y resaltada --}}
            <div id="n{{ $n->id }}" class="px-4 py-3 flex items-start gap-3 scroll-mt-24 transition {{ $loop->first ? '' : 'border-t border-slate-100' }}"
                 x-data="{ visto: @js((bool) $n->visto_at), abierta: location.hash === '#n{{ $n->id }}' }"
                 x-init="if (abierta) { $el.classList.add('bg-amber-50', 'ring-2', 'ring-amber-300'); $nextTick(() => $el.scrollIntoView({ block: 'start' })); setTimeout(() => $el.classList.remove('bg-amber-50', 'ring-2', 'ring-amber-300'), 4000); }">
                <span class="text-xl">{{ $n->urgente ? '🔴' : (($n->buzon ?? '') === 'SUNAFIL' ? '⚖️' : (($n->buzon ?? '') === 'MENSAJES' ? '📨' : '📩')) }}</span>
                <div class="flex-1 min-w-0">
                    <p class="leading-snug" :class="visto && !abierta ? 'font-medium text-slate-500' : 'font-semibold text-slate-900'">{{ $n->asunto }}</p>
                    <p class="text-xs text-slate-500 mt-0.5">{{ \Carbon\Carbon::parse($n->fecha)->format('d/m/Y H:i') }}
                        @if ($variasEmpresas && ! $ruc) · {{ $n->NomEmpresa }}@endif
                        @if (($n->buzon ?? '') === 'MENSAJES') · <span class="font-bold text-slate-600">MENSAJE</span>@endif
                        @if (($n->buzon ?? '') === 'SUNAFIL') · <span class="font-bold text-violet-700">SUNAFIL</span>@endif
                        @if ($n->etiqueta) · <span class="font-bold">{{ $n->etiqueta }}</span>@endif
                        @if ($n->leido_at) · <span class="text-sky-700">abierta el {{ \Carbon\Carbon::parse($n->leido_at)->format('d/m H:i') }}</span>@endif</p>
                    @if ($n->lectura && $n->lectura !== 'EN_COLA' && ! $n->leido_at)<p class="text-xs text-rose-600 mt-0.5">{{ $n->lectura }}</p>@endif
                    @if ($n->leido_at)
                        @php $archivos = json_decode((string) $n->archivos, true) ?: []; @endphp
                        <div x-show="abierta" x-cloak class="mt-2 rounded-xl bg-white ring-1 ring-slate-300 p-4 space-y-3">
                            @if ($n->detalle)<p class="text-base leading-relaxed text-slate-900 whitespace-pre-line">{{ $n->detalle }}</p>@endif
                            <div class="flex flex-wrap gap-2">
                                @foreach ($archivos as $a)
                                    <a href="{{ route('sunat.buzon.archivo', [$n->id, $a]) }}" target="_blank" class="h-8 px-3 inline-flex items-center rounded-lg bg-white ring-1 ring-slate-200 text-xs font-bold text-indigo-700 hover:bg-indigo-50">
                                        {{ $a === 'captura.png' ? '🖼 Cómo se ve en SUNAT' : '📄 '.$a }}</a>
                                @endforeach
                            </div>
                            @if (! $n->detalle && ! $archivos)<p class="text-sm text-slate-500">SUNAT no mostró más contenido.</p>@endif
                        </div>
                    @endif
                </div>
                @if ($n->leido_at)
                    <button type="button" @click="abierta = !abierta" class="shrink-0 h-8 px-3 rounded-lg bg-sky-50 text-sky-700 text-xs font-bold hover:bg-sky-100" x-text="abierta ? 'Cerrar' : '📄 Ver'"></button>
                @elseif (($n->buzon ?? '') === 'SUNAFIL')
                    <a href="{{ \App\Support\Sunat\BuzonSol::URL_SUNAFIL }}" target="_blank" rel="noopener" class="shrink-0 h-8 px-3 inline-flex items-center rounded-lg bg-violet-50 text-violet-700 text-xs font-bold hover:bg-violet-100">Abrir SUNAFIL ↗</a>
                @else
                    <button type="button" @click="leer({{ $n->id }}, $el)" class="shrink-0 h-8 px-3 rounded-lg bg-indigo-50 text-indigo-700 text-xs font-bold hover:bg-indigo-100">📖 Leer</button>
                @endif
                <button type="button" @click="marcar({{ $n->id }}, !visto).then(() => visto = !visto)" class="shrink-0 h-8 px-3 rounded-lg text-xs font-bold"
                        :class="visto ? 'text-slate-400 hover:bg-slate-100' : 'bg-emerald-50 text-emerald-700 hover:bg-emerald-100'" x-text="visto ? 'Visto' : '✓ Marcar visto'"></button>
            </div>
        @empty
            <p class="p-8 text-center text-slate-400">Sin notificaciones.</p>
        @endforelse
    </section>
    <div>{{ $notificaciones->links() }}</div>
</div>

<script>
    function buzonSunat() {
        const csrf = document.querySelector('meta[name=csrf-token]').content;
        const post = (url, datos = {}) => fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(datos) });
        return {
            aviso: '', avisoOk: true,
            async revisar(ruc, boton) {
                boton.disabled = true;
                const texto = boton.textContent;
                boton.textContent = 'Revisando…';
                try {
                    const r = await post(@js(url('sunat/buzon')) + '/' + ruc + '/revisar');
                    const d = await r.json().catch(() => ({}));
                    this.avisoOk = r.ok;
                    this.aviso = r.status === 429 ? 'Espera unos minutos para volver a revisar.'
                        : (d.texto || 'No se pudo revisar') + (d.nuevas ? ' · ' + d.nuevas + ' nueva(s)' : '') + (!r.ok && d.mensaje ? ': ' + d.mensaje : '');
                    if (r.status === 202) { this.avisoOk = true; setTimeout(() => location.reload(), 75000); }
                    else if (r.ok && d.nuevas) setTimeout(() => location.reload(), 1200);
                } catch (e) {
                    this.avisoOk = false; this.aviso = 'Sin conexión.';
                } finally {
                    boton.disabled = false; boton.textContent = texto;
                }
            },
            marcar(id, visto) { return post(@js(url('sunat/buzon/visto')) + '/' + id, { visto }); },
            async leer(id, boton) {
                if (!confirm('Al abrirla, SUNAT la marcará como leída. ¿Abrir?')) return;
                boton.disabled = true;
                boton.textContent = 'Abriendo…';
                const url = @js(url('sunat/buzon/leer')) + '/' + id;
                const fin = (ok, texto) => {
                    if (ok) { location.hash = 'n' + id; location.reload(); return; }
                    this.avisoOk = false; this.aviso = texto || 'No se pudo abrir.';
                    boton.disabled = false; boton.textContent = '📖 Leer';
                };
                try {
                    const r = await post(url);
                    const d = await r.json().catch(() => ({}));
                    if (r.status === 429) return fin(false, 'Espera unos minutos para volver a intentar.');
                    if (r.status !== 202) return fin(d.estado === 'LEIDO', d.texto);
                    // En la cola: se pregunta cada 5 segundos (hasta 5 minutos)
                    for (let i = 0; i < 60; i++) {
                        await new Promise(ok => setTimeout(ok, 5000));
                        const e = await (await fetch(url, { headers: { Accept: 'application/json' } })).json().catch(() => ({}));
                        if (e.estado === 'LEIDO') return fin(true);
                        if (e.estado === 'ERROR') return fin(false, e.texto);
                    }
                    fin(false, 'SUNAT está demorando: revisa en unos minutos.');
                } catch (e) { fin(false, 'Sin conexión.'); }
            },
        };
    }
</script>
@endsection
