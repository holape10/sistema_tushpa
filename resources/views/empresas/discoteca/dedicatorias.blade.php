@extends('layouts.app')
@section('title', 'Dedicatorias')

@section('content')
{{-- La caja aprueba las dedicatorias pagadas: al aprobar sale en los televisores (se actualiza sola) --}}
<div x-data="dedicatorias(@js($lista))" x-init="iniciar()" class="max-w-4xl mx-auto space-y-4">
    <section class="rounded-3xl bg-gradient-to-br from-pink-500 via-rose-600 to-purple-800 text-white p-5 shadow-lg">
        <h1 class="text-2xl font-black">💌 Dedicatorias de la noche</h1>
        <p class="mt-1 text-white/90 text-sm">Revisa el mensaje y apruébalo: sale al momento en los televisores. Lo que no corresponda, recházalo.</p>
    </section>

    @unless ($activo)
        <div class="rounded-2xl bg-amber-50 ring-1 ring-amber-200 text-amber-900 p-4 text-sm">Las dedicatorias están apagadas. Actívalas en Modo discoteca eligiendo el producto de la dedicatoria.</div>
    @endunless

    <p x-show="aviso" x-text="aviso" x-cloak class="rounded-xl bg-indigo-50 text-indigo-800 px-4 py-2 text-sm font-semibold"></p>

    <template x-for="d in lista" :key="d.id">
        <section class="bg-white rounded-2xl shadow-sm p-4 flex flex-wrap items-center gap-3"
                 :class="d.estado === 'APROBADA' ? 'ring-2 ring-emerald-300' : (d.estado === 'RECHAZADA' ? 'opacity-50' : 'ring-2 ring-pink-300')">
            <div class="w-24">
                <p class="font-black text-gray-800" x-text="d.mesa"></p>
                <p class="text-xs text-gray-400" x-text="d.hora"></p>
            </div>
            <input x-model="d.mensaje" maxlength="120" :disabled="d.estado === 'RECHAZADA'" class="flex-1 min-w-[14rem] h-11 rounded-xl border-gray-300 font-semibold uppercase">
            <span x-show="d.estado === 'APROBADA'" class="text-xs font-bold text-emerald-700">✔ En pantalla</span>
            <span x-show="d.estado === 'RECHAZADA'" class="text-xs font-bold text-gray-500">Rechazada</span>
            <button type="button" @click="decidir(d, true)" class="h-11 px-4 rounded-xl bg-emerald-600 text-white text-sm font-bold"
                    x-text="d.estado === 'APROBADA' ? '↻ Mostrar otra vez' : '✓ Aprobar'"></button>
            <button type="button" x-show="d.estado !== 'RECHAZADA'" @click="decidir(d, false)" class="h-11 px-3 rounded-xl text-rose-600 text-sm font-bold hover:bg-rose-50">Rechazar</button>
        </section>
    </template>
    <p x-show="!lista.length" class="bg-white rounded-2xl shadow-sm p-8 text-center text-gray-400">Todavía no hay dedicatorias esta noche.</p>
</div>

<script>
    function dedicatorias(lista) {
        const csrf = document.querySelector('meta[name=csrf-token]').content;
        return {
            lista, aviso: '',
            iniciar() { setInterval(() => this.refrescar(), 10000); },
            async refrescar() {
                try {
                    const nuevas = await (await fetch(@js(route('dedicatorias.index')), { headers: { Accept: 'application/json' } })).json();
                    // Lo que se está escribiendo no se pisa
                    const actuales = Object.fromEntries(this.lista.map(d => [d.id, d]));
                    this.lista = nuevas.map(d => actuales[d.id] && !actuales[d.id].estado ? { ...d, mensaje: actuales[d.id].mensaje } : d);
                } catch (e) { /* sin conexión: sigue con lo último */ }
            },
            async decidir(d, aprobar) {
                const r = await fetch(@js(url('dedicatorias')) + '/' + d.id, { method: 'POST',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ aprobar, mensaje: d.mensaje }) });
                const j = await r.json().catch(() => ({}));
                if (!r.ok) { this.aviso = j.mensaje || 'No se pudo guardar.'; return; }
                d.estado = aprobar ? 'APROBADA' : 'RECHAZADA';
                this.aviso = aprobar ? '✓ Sale en los televisores ahora.' : 'Dedicatoria rechazada.';
            },
        };
    }
</script>
@endsection
