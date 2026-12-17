{{-- Números de serie para marcar (los que van o los que llegaron) --}}
@if ($lista->isNotEmpty())
    <div class="w-full rounded-xl bg-gray-50 p-3">
        <p class="text-xs font-bold text-gray-500 mb-1.5">{{ $titulo }}</p>
        <div class="flex flex-wrap gap-1.5 max-h-40 overflow-y-auto">
            @foreach ($lista as $serie)
                <label class="inline-flex items-center gap-1.5 rounded-lg bg-white ring-1 ring-gray-200 px-2 py-1 text-xs font-mono cursor-pointer has-[:checked]:ring-indigo-400 has-[:checked]:bg-indigo-50">
                    <input type="checkbox" name="{{ $nombre }}" value="{{ $serie }}" @checked(in_array($serie, (array) $marcadas, true)) class="rounded text-indigo-600"> {{ $serie }}</label>
            @endforeach
        </div>
    </div>
@endif
