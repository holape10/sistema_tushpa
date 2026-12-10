<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<nav class="flex gap-1 overflow-x-auto bg-white rounded-2xl shadow-sm p-1 mb-4 print:hidden">
    @foreach ([['sedes.torre', 'Torre de control', 'fa-tower-observation'], ['sedes.liga', 'Liga de sedes', 'fa-trophy'], ['sedes.catalogo', 'Catálogo central', 'fa-layer-group'], ['sedes.reparto', 'Reparto de mercadería', 'fa-truck-ramp-box'], ['sedes.clientes', 'Cliente único', 'fa-id-card']] as [$r, $n, $i])
        <a href="{{ route($r) }}" class="flex items-center gap-2 px-3 py-2 rounded-xl text-sm font-semibold whitespace-nowrap {{ request()->routeIs($r) ? 'bg-indigo-600 text-white' : 'text-gray-600 hover:bg-indigo-50' }}"><i class="fas {{ $i }}"></i>{{ $n }}</a>
    @endforeach
</nav>
@include('empresas.partials.alert')
@if ($totalSedes < 2)
    <div class="mb-4 bg-amber-50 text-amber-800 rounded-2xl px-4 py-3 text-sm">Tu empresa tiene una sola sede. Esto sirve cuando tienes dos o más.</div>
@endif
