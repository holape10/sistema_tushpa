@extends('layouts.app')
@section('title', 'Reparto de mercadería')
@section('content')
    @include('empresas.sedes._nav')
    @php $R = \App\Support\Sedes\RepartoMercaderia::class; @endphp

    <div class="max-w-7xl space-y-4">
        <p class="text-sm text-gray-500">Lo que sobra o está parado en una sede y se acaba en otra (ventas de los últimos {{ $R::DIAS_VENTA }} días). Se envía desde el almacén principal.</p>

        @if ($sugerencias->isEmpty())
            <div class="bg-white rounded-2xl shadow-sm p-8 text-center text-gray-500">Nada que repartir por ahora. 👍</div>
        @else
            <form method="POST" action="{{ route('sedes.reparto.enviar') }}" class="bg-white rounded-2xl shadow-sm overflow-x-auto"
                  onsubmit="return confirm('¿Crear los envíos marcados? Sale del almacén de origen ahora.')">
                @csrf
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-gray-500 text-xs uppercase">
                        <tr><th class="px-3 py-2"></th><th class="text-left px-3 py-2">Producto</th><th class="text-left px-3 py-2">Desde</th><th class="text-left px-3 py-2">Hacia</th><th class="text-right px-3 py-2">Enviar</th><th class="text-right px-3 py-2">Valor</th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($sugerencias as $i => $s)
                            <tr>
                                <td class="px-3 py-2 text-center"><input type="checkbox" name="lineas[{{ $i }}][ok]" value="1" checked class="rounded"></td>
                                <td class="px-3 py-2 font-semibold">{{ $s['producto'] }}</td>
                                <td class="px-3 py-2">
                                    <p>{{ $s['origen_nombre'] }}</p>
                                    <p class="text-xs text-gray-500">Tiene {{ rtrim(rtrim(number_format($s['origen_stock'], 2), '0'), '.') }} {{ $s['umecod'] }} · {{ $s['origen_parado'] ? 'no se vende' : 'para '.number_format($s['origen_dias']).' días' }}</p>
                                </td>
                                <td class="px-3 py-2">
                                    <p>{{ $s['destino_nombre'] }}</p>
                                    <p class="text-xs text-red-600">Tiene {{ rtrim(rtrim(number_format($s['destino_stock'], 2), '0'), '.') }} · vende {{ $s['destino_por_dia'] }} al día</p>
                                </td>
                                <td class="px-3 py-2 text-right">
                                    <input type="hidden" name="lineas[{{ $i }}][IdProducto]" value="{{ $s['IdProducto'] }}">
                                    <input type="hidden" name="lineas[{{ $i }}][destino]" value="{{ $s['destino'] }}">
                                    <input type="number" step="any" min="0" name="lineas[{{ $i }}][cantidad]" value="{{ $s['cantidad'] }}" class="w-24 rounded-lg border-gray-300 text-right text-sm">
                                </td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">S/ {{ number_format($s['valor'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="p-4 flex justify-end">
                    <button class="px-5 py-2.5 rounded-xl bg-indigo-600 text-white font-bold hover:bg-indigo-700"><i class="fas fa-truck"></i> Crear envíos</button>
                </div>
            </form>
        @endif
    </div>
@endsection
