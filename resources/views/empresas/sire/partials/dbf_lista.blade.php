{{--
    Lista de comprobantes (dbf_fila) por páginas de SireDbf::FILAS_POR_PAGINA. Con varias páginas, elegir un filtro
    recarga la página con ese filtro aplicado a todo el mes. Variables: $lista y las que usa dbf_fila.
--}}
@php
    $vista = \App\Support\Contabilidad\SireDbf::pagina($lista, (string) request('filtro', 'todos'), (int) request('pagina', 1));
@endphp
@if ($vista['paginado'])
    {{-- El filtro viene en la dirección: al cambiarlo se vuelve a pedir la página 1 con ese filtro --}}
    <div x-init="filtro = @js($vista['filtro']); $watch('filtro', (v) => { if (v !== @js($vista['filtro'])) { const u = new URL(location.href); u.searchParams.set('filtro', v); u.searchParams.delete('pagina'); location.href = u; } })"></div>
@endif
<div id="lista-dbf" class="space-y-1 scroll-mt-4">
    @forelse ($vista['filas'] as $c)
        @include('empresas.sire.partials.dbf_fila')
    @empty
        <div class="bg-white rounded-2xl shadow-sm p-8 text-center text-slate-500">{{ $vista['paginado'] ? 'Ningún comprobante con ese filtro.' : 'La propuesta de '.$nombrePeriodo.' no tiene comprobantes.' }}</div>
    @endforelse
</div>
@if ($vista['paginas'] > 1)
    <nav class="flex flex-wrap items-center justify-center gap-1 py-3 text-sm">
        <span class="mr-2 text-slate-500">Página {{ $vista['pagina'] }} de {{ $vista['paginas'] }} · {{ \App\Support\Contabilidad\SireDbf::FILAS_POR_PAGINA }} por página</span>
        @for ($n = 1; $n <= $vista['paginas']; $n++)
            <a href="{{ request()->fullUrlWithQuery(['pagina' => $n]) }}#lista-dbf"
               class="min-w-[2rem] h-8 px-2 inline-flex items-center justify-center rounded-lg font-semibold {{ $n === $vista['pagina'] ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 hover:bg-indigo-50' }}">{{ $n }}</a>
        @endfor
    </nav>
@endif
