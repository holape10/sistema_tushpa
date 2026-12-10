@extends('layouts.app')
@section('title', 'Costo laboral')
@section('content')
    @include('empresas.planilla._nav')
    @php
        $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
        $pct = fn ($p) => $p === null ? '—' : $p.' %';
        $fuente = ['planilla' => 'Planilla del mes', 'estimado' => 'Estimado con los sueldos', 'sin_datos' => 'Sin trabajadores en planilla'];
        $horas = collect($porHora['horas']);
        $conGente = $horas->whereNotNull('por_persona')->where('ventas', '>', 0);
        $sobra = $conGente->sortBy('por_persona')->take(3)->pluck('hora')->all();
        $falta = $conGente->sortByDesc('por_persona')->take(3)->pluck('hora')->all();
        $maxVenta = max(1, (float) $horas->max('ventas'));
        $maxMes = max(1, (float) collect($meses)->max('ventas'));
    @endphp

    <div class="max-w-6xl space-y-5">
        <form method="GET" class="bg-white rounded-2xl shadow-sm p-4 flex flex-wrap items-end gap-3">
            <label class="text-sm font-semibold text-gray-600">Mes
                <input type="month" value="{{ substr($periodo, 0, 4).'-'.substr($periodo, 4, 2) }}" onchange="this.form.periodo.value = this.value.replace('-', ''); this.form.submit()" class="block mt-1 rounded-xl border-gray-300 font-bold"></label>
            <input type="hidden" name="periodo" value="{{ $periodo }}">
            <p class="text-xs text-gray-500 mb-2">Lo sano: el personal cuesta hasta el {{ \App\Support\CostoLaboral::SANO }} % de lo vendido.</p>
        </form>

        {{-- El mes elegido --}}
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div class="bg-white rounded-2xl shadow-sm p-4">
                <p class="text-xs text-gray-500">Ventas de {{ \App\Support\Contabilidad\Contabilidad::nombrePeriodo($periodo) }}</p>
                <p class="text-2xl font-black">{{ $soles($actual['ventas']) }}</p>
            </div>
            <div class="bg-white rounded-2xl shadow-sm p-4">
                <p class="text-xs text-gray-500">Costo del personal</p>
                <p class="text-2xl font-black">{{ $soles($actual['costo']) }}</p>
                <p class="text-xs text-gray-400">{{ $fuente[$actual['fuente']] }}</p>
            </div>
            <div class="bg-white rounded-2xl shadow-sm p-4">
                <p class="text-xs text-gray-500">Se va en personal</p>
                <p class="text-3xl font-black {{ \App\Support\CostoLaboral::color($actual['porcentaje']) }}">{{ $pct($actual['porcentaje']) }}</p>
                @if ($actual['porcentaje'] !== null)
                    <p class="text-xs text-gray-500">De cada S/ 100 vendidos, S/ {{ number_format($actual['porcentaje'], 0) }} son sueldos.</p>
                @endif
            </div>
        </div>

        @if ($actual['fuente'] === 'sin_datos')
            <div class="bg-amber-50 text-amber-800 rounded-2xl px-4 py-3 text-sm">
                Registra a tus trabajadores con su sueldo en <a href="{{ route('planilla.trabajadores') }}" class="font-bold underline">Trabajadores</a> para ver el costo.
            </div>
        @endif

        <div class="grid lg:grid-cols-2 gap-5 items-start">
            {{-- Mes a mes --}}
            <div class="bg-white rounded-2xl shadow-sm p-5">
                <h2 class="font-bold text-gray-800 mb-3">Últimos meses</h2>
                <table class="w-full text-sm">
                    <thead class="text-gray-500 text-xs uppercase"><tr><th class="text-left py-1">Mes</th><th class="text-right">Ventas</th><th class="text-right">Personal</th><th class="text-right">%</th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($meses as $m)
                            <tr>
                                <td class="py-2">
                                    <p class="font-medium text-gray-700">{{ \App\Support\Contabilidad\Contabilidad::nombrePeriodo($m['periodo']) }}</p>
                                    <div class="h-1.5 mt-1 rounded bg-indigo-100"><div class="h-full rounded bg-indigo-500" style="width: {{ round($m['ventas'] / $maxMes * 100) }}%"></div></div>
                                </td>
                                <td class="text-right">{{ $soles($m['ventas']) }}</td>
                                <td class="text-right">{{ $soles($m['costo']) }}@if ($m['fuente'] === 'estimado')<span class="text-gray-400" title="Estimado con los sueldos">*</span>@endif</td>
                                <td class="text-right font-bold {{ \App\Support\CostoLaboral::color($m['porcentaje']) }}">{{ $pct($m['porcentaje']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="text-xs text-gray-400 mt-2">* Estimado con los sueldos: aún no se generó la planilla de ese mes.</p>
            </div>

            {{-- Por hora: dónde sobra o falta gente --}}
            <div class="bg-white rounded-2xl shadow-sm p-5">
                <h2 class="font-bold text-gray-800">Por hora</h2>
                <p class="text-xs text-gray-500 mb-3">Según la asistencia del mes ({{ $porHora['dias'] }} días). Cada persona vende poco: sobra gente; vende mucho: falta.</p>
                @if (! $porHora['dias'])
                    <p class="text-sm text-gray-500 py-6 text-center">Aún no hay marcaciones de asistencia este mes.</p>
                @else
                    <table class="w-full text-sm">
                        <thead class="text-gray-500 text-xs uppercase"><tr><th class="text-left py-1">Hora</th><th class="text-right">Personas</th><th class="text-left pl-3">Venta</th><th class="text-right">Por persona</th></tr></thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($horas as $h)
                                <tr>
                                    <td class="py-1.5 text-gray-600 whitespace-nowrap">{{ \App\Support\PanelDueno::hora($h['hora']) }}</td>
                                    <td class="text-right">{{ $h['personas'] }}</td>
                                    <td class="pl-3 w-1/3">
                                        <div class="h-4 rounded bg-gray-100"><div class="h-full rounded bg-indigo-400" style="width: {{ round($h['ventas'] / $maxVenta * 100) }}%"></div></div>
                                        <span class="text-xs text-gray-500">{{ $soles($h['ventas']) }}</span>
                                    </td>
                                    <td class="text-right whitespace-nowrap">
                                        {{ $h['por_persona'] === null ? '—' : $soles($h['por_persona']) }}
                                        @if (in_array($h['hora'], $sobra, true))
                                            <span class="ml-1 px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-bold">SOBRA</span>
                                        @elseif (in_array($h['hora'], $falta, true))
                                            <span class="ml-1 px-1.5 py-0.5 rounded bg-red-100 text-red-700 text-[10px] font-bold">FALTA</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        </div>
    </div>
@endsection
