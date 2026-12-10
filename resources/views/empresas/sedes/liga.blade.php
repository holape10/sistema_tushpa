@extends('layouts.app')
@section('title', 'Liga de sedes')
@section('content')
    @include('empresas.sedes._nav')
    @php
        $rubros = \App\Support\Sedes\LigaSucursales::RUBROS;
        $ver = function ($v, string $tipo) {
            if ($v === null) {
                return '—';
            }

            return match ($tipo) {
                'soles' => 'S/ '.number_format($v, 2), 'pct' => number_format($v, 1).' %', 'min' => number_format($v, 1).' min', default => number_format($v, 1).' / 5',
            };
        };
    @endphp

    <div class="max-w-7xl space-y-5">
        <form method="GET" class="bg-white rounded-2xl shadow-sm p-4 flex flex-wrap items-end gap-3">
            <label class="text-sm font-semibold text-gray-600">Mes
                <input type="month" value="{{ substr($periodo, 0, 4).'-'.substr($periodo, 4, 2) }}" onchange="this.form.periodo.value = this.value.replace('-', ''); this.form.submit()" class="block mt-1 rounded-xl border-gray-300 font-bold"></label>
            <input type="hidden" name="periodo" value="{{ $periodo }}">
            <p class="text-xs text-gray-500 mb-2">🏆 mejor del rubro · 🔻 peor del rubro</p>
        </form>

        @if ($avisos)
            <div class="bg-red-50 text-red-800 rounded-2xl px-4 py-3 text-sm space-y-1">
                @foreach ($avisos as $a)<p>⚠️ {{ $a }}</p>@endforeach
            </div>
        @endif

        <div class="bg-white rounded-2xl shadow-sm overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-gray-500 text-xs uppercase">
                    <tr>
                        <th class="text-left px-3 py-2">#</th><th class="text-left px-3 py-2">Sede</th>
                        @foreach ($rubros as [$nombre])<th class="text-right px-3 py-2 whitespace-nowrap">{{ $nombre }}</th>@endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($sedes as $i => $s)
                        <tr>
                            <td class="px-3 py-2 font-bold text-gray-400">{{ $i + 1 }}</td>
                            <td class="px-3 py-2 font-semibold whitespace-nowrap">{{ $s['nombre'] }}</td>
                            @foreach ($rubros as $clave => [$nombre, $altoGana, $tipo])
                                @php $esMejor = $mejor[$clave] === $s['id']; $esPeor = $peor[$clave] === $s['id']; @endphp
                                <td class="px-3 py-2 text-right whitespace-nowrap {{ $esMejor ? 'bg-emerald-50 font-bold text-emerald-700' : ($esPeor ? 'bg-red-50 font-bold text-red-700' : '') }}">
                                    {{ $esMejor ? '🏆 ' : ($esPeor ? '🔻 ' : '') }}{{ $ver($s[$clave], $tipo) }}
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-gray-50 text-gray-500 text-xs">
                    <tr>
                        <td></td><td class="px-3 py-2 font-semibold">Promedio</td>
                        @foreach ($rubros as $clave => [$nombre, $altoGana, $tipo])<td class="px-3 py-2 text-right">{{ $ver($promedio[$clave], $tipo) }}</td>@endforeach
                    </tr>
                </tfoot>
            </table>
        </div>
        <p class="text-xs text-gray-400">Sin dato (—): esa sede no registra ese rubro (costos, mermas, planilla, cocina o encuestas).</p>
    </div>
@endsection
