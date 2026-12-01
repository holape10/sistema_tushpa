@extends('layouts.app')
@section('title', 'Avisos por Telegram')

@section('content')
{{-- Mantenimiento › Avisos por Telegram: la central de lo que le llega a cada administrador (gratis, el bot del sistema) --}}
<div x-data="avisosTelegram(@js($admins))" class="max-w-5xl mx-auto space-y-4">
    <section class="rounded-3xl bg-gradient-to-br from-sky-500 to-indigo-700 text-white p-5 sm:p-6 shadow-lg">
        <h1 class="text-2xl sm:text-3xl font-black">✈️ Avisos por Telegram</h1>
        <p class="mt-1 text-white/90">Todo lo que pasa en tu negocio, en tu celular: el resumen de ventas a la hora que quieras, alertas al momento,
            cambios de precios y más. Aquí eliges qué le llega a cada administrador.</p>
        <p class="mt-2 text-sm text-white/90">💬 Además, cuando quieras, <b>pregúntale al bot</b>: "¿cuánto vendí hoy?", "¿qué se está acabando?", "¿quién me debe más?"</p>
    </section>

    @unless ($configurado)
        <div class="rounded-2xl bg-amber-50 ring-1 ring-amber-200 text-amber-900 p-4 text-sm">Telegram aún no está activo en el servidor. Pídele a soporte que lo active.</div>
    @endunless

    <p x-show="aviso" x-text="aviso" x-cloak class="rounded-xl bg-indigo-50 text-indigo-800 px-4 py-2 text-sm"></p>

    <template x-for="a in admins" :key="a.id">
        <section class="bg-white rounded-2xl shadow-sm overflow-hidden">
            <div class="flex flex-wrap items-center gap-3 p-4 border-b border-gray-100">
                <div class="flex-1 min-w-[12rem]">
                    <p class="font-extrabold text-gray-800" x-text="a.nombre"></p>
                    <p x-show="!a.vinculado" class="text-xs text-gray-500">Sin Telegram: vincúlalo para que le lleguen los avisos</p>
                    {{-- Hasta 3 Telegram por administrador (el suyo, el de su socio, el de su encargado…) --}}
                    <div x-show="a.vinculado" class="mt-1 flex flex-wrap gap-1.5">
                        <template x-for="t in a.telegrams" :key="t.id ?? 0">
                            <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700">
                                ✔ <span x-text="t.nombre"></span>
                                <button type="button" x-show="t.id && a.telegrams.length > 1" @click="quitarUno(a, t)" class="ml-0.5 text-rose-500 hover:text-rose-700" title="Quitar este Telegram">✕</button>
                            </span>
                        </template>
                    </div>
                </div>
                <template x-if="!a.enlace && a.telegrams.length < 3">
                    <button type="button" @click="vincular(a)" class="h-10 px-4 rounded-xl bg-sky-600 text-white text-sm font-bold"
                            x-text="a.vinculado ? '+ Otro Telegram (' + a.telegrams.length + ' de 3)' : 'Vincular Telegram'"></button>
                </template>
                <template x-if="a.enlace">
                    <span class="flex flex-wrap items-center gap-2 text-sm">
                        <a :href="a.enlace" target="_blank" class="h-10 px-4 inline-flex items-center rounded-xl bg-sky-50 text-sky-700 font-bold">Abrir en Telegram ↗</a>
                        <span class="text-gray-500">esperando que toque <b>Iniciar</b>…</span>
                    </span>
                </template>
                <template x-if="a.vinculado">
                    <span class="flex flex-wrap gap-2">
                        <button type="button" @click="probar(a)" class="h-10 px-3 rounded-xl bg-gray-100 text-sm font-bold">Enviar prueba</button>
                        <button type="button" @click="quitar(a)" class="h-10 px-3 rounded-xl text-rose-600 text-sm font-bold hover:bg-rose-50">Desvincular</button>
                    </span>
                </template>
            </div>

            <div class="p-4 grid sm:grid-cols-2 gap-3" :class="!a.vinculado && 'opacity-60'">
                @foreach ($tipos as $col => [$nombre, $explica])
                    <label class="flex items-start gap-3 rounded-xl p-3 ring-1 cursor-pointer" :class="a.avisos[@js($col)] ? 'ring-emerald-300 bg-emerald-50' : 'ring-gray-200'">
                        <input type="checkbox" x-model="a.avisos[@js($col)]" @change="guardar(a)" class="mt-1 rounded text-emerald-600">
                        <span class="flex-1">
                            <span class="block font-bold text-gray-800">{{ $nombre }}</span>
                            <span class="block text-xs text-gray-500">{{ $explica }}</span>
                            @if ($col === 'telegram_resumen')
                                <span x-show="a.avisos.telegram_resumen" class="mt-2 flex items-center gap-2 text-xs font-semibold text-gray-600" @click.stop>
                                    Que llegue a las
                                    <select x-model="a.hora" @change="guardar(a)" class="h-8 rounded-lg border-gray-300 text-sm">
                                        @foreach (\App\Support\AvisosTelegram::HORAS as $h)<option value="{{ $h }}">{{ $h }}</option>@endforeach
                                    </select>
                                    <span class="font-normal text-gray-400">(en la mañana llega el del día anterior)</span>
                                </span>
                            @endif
                        </span>
                    </label>
                @endforeach
            </div>
        </section>
    </template>
    <p x-show="!admins.length" class="bg-white rounded-2xl shadow-sm p-8 text-center text-gray-500">No hay administradores activos en tu empresa.</p>
</div>

<script>
    function avisosTelegram(admins) {
        const csrf = document.querySelector('meta[name=csrf-token]').content;
        const post = async (url, datos = {}) => (await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(datos) })).json();
        const ruta = (a, accion) => @js(url('avisos-telegram')) + '/' + a.id + '/' + accion;
        return {
            admins, aviso: '',
            async vincular(a) {
                const r = await post(ruta(a, 'enlace'));
                if (!r.ok) { this.aviso = r.mensaje; return; }
                a.enlace = r.enlace;
                window.open(r.enlace, '_blank');
                this.esperar(45);
            },
            // Cada 4 s pregunta si ya tocó Iniciar; al vincularse queda con el resumen y las alertas prendidos
            async esperar(vueltas) {
                const r = await post(@js(route('avisos_telegram.verificar')));
                this.admins.forEach(a => {
                    const lista = (r.telegrams || {})[a.id] || [];
                    if (a.enlace && lista.length > a.telegrams.length) {
                        const primero = !a.vinculado;
                        a.vinculado = true; a.enlace = null; a.telegrams = lista;
                        if (primero && !Object.values(a.avisos).some(Boolean)) { a.avisos.telegram_resumen = true; if ('telegram_alertas' in a.avisos) a.avisos.telegram_alertas = true; this.guardar(a); }
                        this.aviso = '✔ ' + a.nombre + ': Telegram vinculado (' + lista.length + ' de 3).';
                    }
                });
                if (this.admins.some(a => a.enlace) && vueltas > 1) setTimeout(() => this.esperar(vueltas - 1), 4000);
            },
            async guardar(a) {
                const r = await post(ruta(a, 'guardar'), { avisos: a.avisos, hora: a.hora });
                this.aviso = r.ok ? '✓ Guardado para ' + a.nombre + '.' : (r.message || 'No se pudo guardar.');
            },
            async probar(a) { this.aviso = 'Enviando…'; const r = await post(ruta(a, 'probar')); this.aviso = r.mensaje; },
            async quitarUno(a, t) {
                if (!confirm('¿Quitar el Telegram de ' + t.nombre + '? Ya no le llegarán los avisos de ' + a.nombre + '.')) return;
                const r = await post(ruta(a, 'quitar'), { vinculo: t.id });
                if (r.telegrams) a.telegrams = r.telegrams;
                this.aviso = 'Listo: se quitó el Telegram de ' + t.nombre + '.';
            },
            async quitar(a) {
                if (!confirm('¿Desvincular ' + (a.telegrams.length > 1 ? 'todos los Telegram' : 'el Telegram') + ' de ' + a.nombre + '? Ya no le llegará ningún aviso.')) return;
                await post(ruta(a, 'quitar'));
                a.vinculado = false; a.enlace = null; a.telegrams = []; Object.keys(a.avisos).forEach(k => a.avisos[k] = false);
                this.aviso = 'Listo: ' + a.nombre + ' ya no recibe avisos.';
            },
        };
    }
</script>
@endsection
