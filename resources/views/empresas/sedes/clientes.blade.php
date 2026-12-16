@extends('layouts.app')
@section('title', 'Cliente único')
@section('content')
    @include('empresas.sedes._nav')
    @php $soles = fn ($n) => 'S/ '.number_format((float) $n, 2); @endphp

    <div class="max-w-6xl space-y-5">
        <form method="GET" class="bg-white rounded-2xl shadow-sm p-4 flex flex-wrap items-end gap-3">
            <label class="text-sm font-semibold text-gray-600 flex-1 min-w-60">Cliente
                <input name="buscar" value="{{ $buscar }}" placeholder="Nombre, DNI o RUC" autofocus class="block w-full mt-1 rounded-xl border-gray-300"></label>
            <button class="px-4 py-2 rounded-xl bg-gray-800 text-white font-semibold">Buscar</button>
            <p class="w-full text-xs text-gray-400">Sus puntos y su crédito valen en todas las sedes.</p>
        </form>

        @if ($resultados->isNotEmpty() && ! $ficha)
            <div class="bg-white rounded-2xl shadow-sm divide-y divide-gray-100">
                @foreach ($resultados as $c)
                    <a href="{{ route('sedes.clientes', ['buscar' => $buscar, 'id' => $c->clicod]) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-indigo-50">
                        <span class="font-semibold flex-1">{{ $c->clinom }}</span><span class="text-sm text-gray-500">{{ $c->clinum }}</span>
                    </a>
                @endforeach
            </div>
        @elseif (mb_strlen(trim($buscar)) >= 2 && ! $ficha)
            <div class="bg-white rounded-2xl shadow-sm p-6 text-center text-gray-500">No encontré a ese cliente.</div>
        @endif

        @if ($ficha)
            @php $cr = $ficha['credito']; @endphp
            <div class="bg-white rounded-2xl shadow-sm p-5">
                <h2 class="text-xl font-black">{{ $ficha['cliente']->clinom }}</h2>
                <p class="text-sm text-gray-500">{{ $ficha['cliente']->clinum }}{{ $ficha['cliente']->telefono ? ' · '.$ficha['cliente']->telefono : '' }}</p>
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 mt-4">
                    <div class="bg-gray-50 rounded-xl p-3"><p class="text-xs text-gray-500">Compró en total</p><p class="text-lg font-black">{{ $soles($ficha['total']) }}</p><p class="text-xs text-gray-400">{{ $ficha['compras'] }} compra(s)</p></div>
                    <div class="bg-gray-50 rounded-xl p-3"><p class="text-xs text-gray-500">Puntos</p><p class="text-lg font-black">{{ number_format($ficha['puntos']) }}</p></div>
                    <div class="bg-gray-50 rounded-xl p-3"><p class="text-xs text-gray-500">Debe</p><p class="text-lg font-black {{ $cr['vencido'] > 0 ? 'text-red-600' : '' }}">{{ $soles($cr['deuda']) }}</p>
                        @if ($cr['vencido'] > 0)<p class="text-xs text-red-600">Vencido {{ $soles($cr['vencido']) }}</p>@endif</div>
                    <div class="bg-gray-50 rounded-xl p-3"><p class="text-xs text-gray-500">Crédito disponible</p><p class="text-lg font-black">{{ $cr['sin_credito'] ? 'Sin crédito' : ($cr['disponible'] === null ? 'Sin límite' : $soles($cr['disponible'])) }}</p></div>
                </div>
            </div>

            <div class="grid lg:grid-cols-2 gap-5 items-start">
                <div class="bg-white rounded-2xl shadow-sm p-5">
                    <h2 class="font-bold text-gray-800 mb-3">Por sede</h2>
                    <table class="w-full text-sm">
                        <thead class="text-gray-500 text-xs uppercase"><tr><th class="text-left py-1">Sede</th><th class="text-right">Compras</th><th class="text-right">Puntos +/−</th><th class="text-right">Debe</th></tr></thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse ($ficha['sedes'] as $s)
                                <tr>
                                    <td class="py-2"><p class="font-semibold">{{ $s->nombre }}</p><p class="text-xs text-gray-400">{{ $s->ultima ? 'Última vez '.\Carbon\Carbon::parse($s->ultima)->format('d/m/Y') : '' }}</p></td>
                                    <td class="text-right">{{ $soles($s->total) }}<p class="text-xs text-gray-400">{{ $s->compras }}</p></td>
                                    <td class="text-right">+{{ $s->ganados }} / −{{ $s->canjeados }}</td>
                                    <td class="text-right {{ $s->deuda > 0 ? 'text-red-600 font-semibold' : 'text-gray-400' }}">{{ $soles($s->deuda) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="py-4 text-center text-gray-500">Todavía no compra.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                    @if ($ficha['favoritos']->isNotEmpty())
                        <h3 class="font-bold text-gray-800 mt-5 mb-2">Lo que más lleva</h3>
                        <ul class="text-sm space-y-1">@foreach ($ficha['favoritos'] as $f)<li>{{ $f->nombre }} <span class="text-gray-400">× {{ rtrim(rtrim(number_format($f->cantidad, 2), '0'), '.') }}</span></li>@endforeach</ul>
                    @endif
                </div>

                <div class="bg-white rounded-2xl shadow-sm p-5">
                    <h2 class="font-bold text-gray-800 mb-3">Últimas compras</h2>
                    <table class="w-full text-sm">
                        <tbody class="divide-y divide-gray-100">
                            @forelse ($ficha['ultimas'] as $c)
                                <tr>
                                    <td class="py-2">{{ \Carbon\Carbon::parse($c->fecha_hora)->format('d/m/Y H:i') }}<p class="text-xs text-gray-400">{{ $c->sede }}</p></td>
                                    <td>{{ $c->serdoc }}-{{ $c->numdoc }}</td>
                                    <td class="text-right {{ $c->tdocod === '07' ? 'text-red-600' : '' }}">{{ $c->tdocod === '07' ? '−' : '' }}{{ $soles($c->ccaitv) }}</td>
                                </tr>
                            @empty
                                <tr><td class="py-4 text-center text-gray-500">Sin compras.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
@endsection
