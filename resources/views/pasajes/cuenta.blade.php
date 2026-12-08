@extends('pasajes.layout')
@section('titulo', 'Mi cuenta')
@section('contenido')
    {{-- Si viene de elegir su asiento, la cuenta nueva ya trae el DNI y el nombre que escribió (y su elección lo espera al volver) --}}
    <div class="max-w-md mx-auto mb-3"><a href="{{ $volver }}" class="inline-flex items-center h-10 px-4 rounded-xl bg-white shadow-sm text-sm font-bold text-gray-700">← Regresar</a></div>
    <div x-data="{ nueva: @js((bool) old('nombre')), borrador: null, buscando: false, aviso: '',
            async buscarDoc() {
                const doc = String(this.$refs.doc.value || '').trim();
                if (!/^(\d{8}|\d{11})$/.test(doc)) { this.aviso = 'Escribe un DNI de 8 dígitos o un RUC de 11.'; return; }
                this.aviso = ''; this.buscando = true;
                try {
                    const r = await fetch(@js(url('pasajes/'.$negocio->id_empresa_negocio.'/documento')) + '/' + doc, { headers: { Accept: 'application/json' } });
                    const j = r.status === 429 ? null : await r.json().catch(() => null);
                    if (j && j.ok) this.$refs.nombre.value = j.nombre; else this.aviso = j?.mensaje || 'No lo encontré: escribe tu nombre.';
                } catch (e) { this.aviso = 'Sin conexión: escribe tu nombre.'; } finally { this.buscando = false; }
            } }" x-init="
            try { const b = JSON.parse(localStorage.getItem('pasaje-borrador') || 'null'); borrador = b && b.seleccion && b.seleccion[0] ? b.seleccion[0] : null; } catch (e) {}
            if (borrador) { $nextTick(() => { $refs.doc.value ||= borrador.doc || ''; $refs.nombre.value ||= borrador.nombre || ''; }); }"
         class="max-w-md mx-auto bg-white rounded-2xl shadow-sm p-5 space-y-4">
        <p x-show="borrador" x-cloak class="rounded-xl bg-emerald-50 px-3 py-2 text-sm font-semibold text-emerald-800">Tu asiento te espera: ingresa o crea tu cuenta y vuelves a tu reserva.</p>
        <div class="grid grid-cols-2 gap-1 rounded-xl bg-slate-100 p-1">
            <button type="button" @click="nueva = false" :class="!nueva ? 'bg-white shadow' : ''" class="h-10 rounded-lg font-bold text-sm">Ingresar</button>
            <button type="button" @click="nueva = true" :class="nueva ? 'bg-white shadow' : ''" class="h-10 rounded-lg font-bold text-sm">Crear cuenta</button>
        </div>
        @if ($errors->any())
            <p class="rounded-xl bg-rose-50 px-3 py-2 text-sm font-semibold text-rose-700">{{ $errors->first() }}</p>
        @endif

        <form x-show="!nueva" method="POST" action="{{ route('pasajes.ingresar', $negocio->id_empresa_negocio) }}" class="space-y-3">
            @csrf
            <input type="hidden" name="volver" value="{{ $volver }}">
            <label class="block text-sm font-semibold text-gray-600">DNI o documento
                <input name="doc" value="{{ old('doc') }}" required maxlength="15" inputmode="numeric" class="mt-1 w-full h-11 rounded-xl border-gray-300"></label>
            <label class="block text-sm font-semibold text-gray-600">Contraseña
                <input name="password" type="password" required maxlength="60" class="mt-1 w-full h-11 rounded-xl border-gray-300"></label>
            <button class="w-full h-12 rounded-xl bg-indigo-600 font-bold text-white">Ingresar</button>
        </form>

        <form x-show="nueva" x-cloak method="POST" action="{{ route('pasajes.registro', $negocio->id_empresa_negocio) }}" class="space-y-3">
            @csrf
            <input type="hidden" name="volver" value="{{ $volver }}">
            <label class="block text-sm font-semibold text-gray-600">DNI o documento
                <span class="mt-1 flex gap-1">
                    <input name="doc" x-ref="doc" value="{{ old('doc') }}" required maxlength="15" inputmode="numeric" class="flex-1 min-w-0 h-11 rounded-xl border-gray-300">
                    <button type="button" @click="buscarDoc()" :disabled="buscando" class="h-11 px-3 rounded-xl bg-indigo-600 text-xs font-bold text-white disabled:opacity-50"
                            x-text="buscando ? '…' : '🔍 Buscar'">🔍 Buscar</button>
                </span>
                <span x-show="aviso" x-text="aviso" class="block mt-1 text-xs font-semibold text-rose-600"></span></label>
            <label class="block text-sm font-semibold text-gray-600">Nombres y apellidos
                <input name="nombre" x-ref="nombre" value="{{ old('nombre') }}" required maxlength="150" class="mt-1 w-full h-11 rounded-xl border-gray-300 uppercase"></label>
            <label class="block text-sm font-semibold text-gray-600">Celular
                <input name="celular" value="{{ old('celular') }}" required maxlength="20" inputmode="tel" class="mt-1 w-full h-11 rounded-xl border-gray-300"></label>
            <label class="block text-sm font-semibold text-gray-600">Correo (opcional)
                <input name="email" type="email" value="{{ old('email') }}" maxlength="120" class="mt-1 w-full h-11 rounded-xl border-gray-300"></label>
            <label class="block text-sm font-semibold text-gray-600">Contraseña
                <input name="password" type="password" required minlength="6" maxlength="60" class="mt-1 w-full h-11 rounded-xl border-gray-300"></label>
            <label class="block text-sm font-semibold text-gray-600">Repite la contraseña
                <input name="password_confirmation" type="password" required minlength="6" maxlength="60" class="mt-1 w-full h-11 rounded-xl border-gray-300"></label>
            <button class="w-full h-12 rounded-xl bg-indigo-600 font-bold text-white">Crear cuenta</button>
        </form>
    </div>
@endsection
