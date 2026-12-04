@extends('layouts.app')
@section('title', \App\Support\Farmacia::LISTAS[$tipo][0])
@section('content')
    @include('empresas.partials.alert')

    @php
        $esAdmin = auth()->user()->esAdmin();
        $ejemplos = ['PRINCIPIO' => 'Ej. PARACETAMOL', 'LABORATORIO' => 'Ej. GENFAR', 'TIPO' => 'Ej. GENÉRICO'];
    @endphp

    <div class="max-w-4xl mx-auto space-y-4">
        {{-- Las tres listas --}}
        <nav class="flex flex-wrap gap-2">
            @foreach (\App\Support\Farmacia::LISTAS as $t => [$titulo, , , $ruta])
                <a href="{{ route('farmacia.lista', $ruta) }}"
                   class="px-4 py-2 rounded-xl text-sm font-semibold {{ $t === $tipo ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 shadow-sm hover:bg-gray-50' }}">{{ $titulo }}</a>
            @endforeach
        </nav>

        <section class="bg-white rounded-2xl shadow-sm">
            <header class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
                <h2 class="flex-1 font-bold text-gray-800">{{ \App\Support\Farmacia::LISTAS[$tipo][0] }} <span class="text-gray-400 font-normal">({{ $elementos->count() }})</span></h2>
                <form method="GET" class="flex gap-2">
                    <input name="q" value="{{ $q }}" placeholder="Buscar" class="h-9 rounded-xl border-gray-300 text-sm">
                </form>
            </header>

            @if ($esAdmin)
                <form method="POST" action="{{ route('farmacia.lista.guardar', $lista) }}" class="flex gap-2 px-5 py-3 border-b border-gray-100">
                    @csrf
                    <input name="nombre" required maxlength="255" placeholder="{{ $ejemplos[$tipo] }}" class="flex-1 h-10 rounded-xl border-gray-300 text-sm uppercase">
                    <button class="px-4 h-10 rounded-xl bg-indigo-600 text-white text-sm font-semibold hover:bg-indigo-700">Agregar</button>
                </form>
            @endif

            <ul class="divide-y divide-gray-100">
                @forelse ($elementos as $id => $nombre)
                    <li x-data="{ editar: false }" class="flex items-center gap-3 px-5 py-2.5">
                        <span x-show="!editar" class="flex-1 text-sm font-medium text-gray-800">{{ $nombre }}</span>
                        @if ($esAdmin)
                            <form x-show="editar" x-cloak method="POST" action="{{ route('farmacia.lista.actualizar', [$lista, $id]) }}" class="flex-1 flex gap-2">
                                @csrf @method('PUT')
                                <input name="nombre" value="{{ $nombre }}" required maxlength="255" class="flex-1 h-9 rounded-xl border-gray-300 text-sm uppercase">
                                <button class="px-3 h-9 rounded-xl bg-indigo-600 text-white text-sm font-semibold">Guardar</button>
                            </form>
                        @endif
                        <span class="text-xs text-gray-400 whitespace-nowrap">{{ $usos[$id] ?? 0 }} producto(s)</span>
                        @if ($esAdmin)
                            <button type="button" @click="editar = !editar" class="text-gray-400 hover:text-indigo-600" title="Cambiar nombre">✏️</button>
                            @if (empty($usos[$id]))
                                <form method="POST" action="{{ route('farmacia.lista.eliminar', [$lista, $id]) }}" onsubmit="return confirm('¿Quitar {{ $nombre }}?')">
                                    @csrf @method('DELETE')
                                    <button class="text-gray-400 hover:text-rose-600" title="Quitar">🗑️</button>
                                </form>
                            @endif
                        @endif
                    </li>
                @empty
                    <li class="px-5 py-8 text-center text-sm text-gray-400">Aún no hay nada. Se llena solo al guardar los productos.</li>
                @endforelse
            </ul>
        </section>

        {{-- Ley 32033: los de marca deben tener su genérico en DCI disponible (mínimo 30 %, por ítem) --}}
        @if ($ley && $ley['marca'])
            @php $cumple = $ley['porcentaje'] >= \App\Support\Farmacia::MINIMO_GENERICOS; @endphp
            <section class="bg-white rounded-2xl shadow-sm p-5" x-data="{ ver: false }">
                <div class="flex flex-wrap items-center gap-3">
                    <span class="text-3xl font-extrabold {{ $cumple ? 'text-emerald-600' : 'text-rose-600' }}">{{ $ley['porcentaje'] }}%</span>
                    <div class="flex-1 min-w-0">
                        <h3 class="font-bold text-gray-800">Genéricos disponibles (Ley 32033)</h3>
                        <p class="text-sm text-gray-500">{{ $ley['con_generico'] }} de {{ $ley['marca'] }} medicamentos de marca tienen su genérico con stock. Mínimo {{ \App\Support\Farmacia::MINIMO_GENERICOS }}%.</p>
                    </div>
                    @if ($ley['faltan'])
                        <button type="button" @click="ver = !ver" class="text-sm font-semibold text-indigo-600 hover:underline">Sin genérico ({{ count($ley['faltan']) }})</button>
                    @endif
                </div>
                <ul x-show="ver" x-cloak class="mt-3 grid sm:grid-cols-2 gap-1 text-sm text-gray-700">
                    @foreach ($ley['faltan'] as $nombre)<li>• {{ $nombre }}</li>@endforeach
                </ul>
            </section>
        @endif

        {{-- Catálogo DIGEMID: uno solo para todas las boticas --}}
        @if ($digemid !== null)
            <section class="bg-white rounded-2xl shadow-sm p-5">
                <h3 class="font-bold text-gray-800">Catálogo DIGEMID</h3>
                <p class="mt-1 text-sm text-gray-500">
                    @if ($digemid['total'])
                        {{ number_format($digemid['total']) }} productos · actualizado {{ \Carbon\Carbon::parse($digemid['fecha'])->format('d/m/Y') }}.
                        Al crear un producto, búscalo y se llenan solos sus datos.
                    @else
                        Aún no está cargado. Sube el Excel del catálogo que descargas de DIGEMID.
                    @endif
                </p>
                @if ($esAdmin)
                    <form method="POST" action="{{ route('farmacia.digemid.subir') }}" enctype="multipart/form-data" class="mt-3 flex flex-wrap items-center gap-2"
                          x-data="{ subiendo: false }" @submit="subiendo = true">
                        @csrf
                        <input type="file" name="archivo" required accept=".xlsx,.xls,.csv" class="text-sm">
                        <button :disabled="subiendo" class="px-4 h-10 rounded-xl bg-emerald-600 text-white text-sm font-semibold hover:bg-emerald-700 disabled:opacity-60"
                                x-text="subiendo ? 'Cargando…' : 'Subir catálogo'"></button>
                    </form>
                @endif
            </section>
        @endif
    </div>
@endsection
