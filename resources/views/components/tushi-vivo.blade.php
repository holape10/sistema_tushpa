{{-- Tushi con movimientos (public/js/tushi-asistente.js). El estado cambia con data-estado; con Alpine: ::data-estado="..." --}}
@props(['estado' => 'reposo', 'tam' => 80])
<div data-tushi data-tam="{{ $tam }}" data-estado="{{ $estado }}" title="Tushi"
     {{ $attributes->merge(['class' => 'shrink-0 cursor-pointer select-none']) }}
     style="width: {{ $tam }}px; height: {{ round($tam * 1.3) }}px"></div>
@once
    @push('scripts')
        <script src="{{ asset('js/tushi-asistente.js') }}?v={{ filemtime(public_path('js/tushi-asistente.js')) }}" defer></script>
    @endpush
@endonce
