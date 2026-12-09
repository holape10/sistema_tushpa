{{--
    Navidad (1 al 25 de diciembre) y Año Nuevo (26 de diciembre al 1 de enero): se prenden y apagan solos (App\Support\Temporada).
    Solo adornos: nada tapa botones ni recibe toques, y sin animaciones si el equipo pide menos movimiento.
    $parte: estilos (en <head> del sistema) · menu (dentro del menú lateral) · franja (bajo la barra de arriba) · saludo (en la barra)
            · login (panel del ingreso de escritorio) · movil (fondo del ingreso móvil)
--}}
@php $fiesta = \App\Support\Temporada::fiesta(); @endphp
@if ($fiesta)
    @php $navidad = $fiesta === \App\Support\Temporada::NAVIDAD; @endphp

    @if ($parte === 'estilos')
        <style>
            /* Menú lateral con los colores de la fiesta */
            body.fiesta aside.bg-indigo-900 { background: {{ $navidad ? 'linear-gradient(180deg, #14532d 0%, #0b3b24 55%, #052e16 100%)' : 'linear-gradient(180deg, #0b1026 0%, #1e1b4b 60%, #0f172a 100%)' }}; }
            body.fiesta aside .bg-indigo-800, body.fiesta aside .hover\:bg-indigo-800:hover { background-color: {{ $navidad ? '#166534' : '#1e293b' }}; }
            body.fiesta aside .bg-indigo-800\/70, body.fiesta aside .hover\:bg-indigo-800\/60:hover { background-color: {{ $navidad ? 'rgba(22, 101, 52, .7)' : 'rgba(30, 41, 59, .75)' }}; }
            body.fiesta aside .bg-indigo-700 { background-color: {{ $navidad ? '#b91c1c' : '#b45309' }}; }
            body.fiesta aside .bg-indigo-500 { background-color: {{ $navidad ? '#dc2626' : '#f59e0b' }}; }
            body.fiesta aside .text-indigo-300, body.fiesta aside .placeholder\:text-indigo-300::placeholder { color: {{ $navidad ? '#bbf7d0' : '#fde68a' }}; }
            body.fiesta aside .text-indigo-200, body.fiesta aside .text-indigo-100 { color: {{ $navidad ? '#dcfce7' : '#fef3c7' }}; }
            body.fiesta aside .border-indigo-700\/70 { border-color: {{ $navidad ? 'rgba(21, 128, 61, .7)' : 'rgba(180, 83, 9, .6)' }}; }

            .fiesta-cae { position: absolute; inset: 0; z-index: -10; overflow: hidden; pointer-events: none; }
            .fiesta-cae span { position: absolute; top: -12px; color: #fff; opacity: .7; animation: fiesta-cae linear infinite; }
            @keyframes fiesta-cae { to { transform: translate(18px, 105vh) rotate(200deg); } }

            /* Luces de Navidad / franja dorada de Año Nuevo */
            .fiesta-luces { position: relative; height: 16px; flex-shrink: 0; overflow: hidden; display: flex; justify-content: space-around; align-items: flex-start;
                            background: linear-gradient(#475569, #475569) 0 3px / 100% 1px no-repeat; }
            .fiesta-luces i { width: 7px; height: 11px; margin-top: 3px; border-radius: 50% 50% 45% 45%; animation: fiesta-brilla 1.6s ease-in-out infinite; }
            .fiesta-luces i:nth-child(4n+1) { background: #ef4444; box-shadow: 0 2px 8px #ef4444; }
            .fiesta-luces i:nth-child(4n+2) { background: #22c55e; box-shadow: 0 2px 8px #22c55e; animation-delay: -.4s; }
            .fiesta-luces i:nth-child(4n+3) { background: #facc15; box-shadow: 0 2px 8px #facc15; animation-delay: -.8s; }
            .fiesta-luces i:nth-child(4n) { background: #3b82f6; box-shadow: 0 2px 8px #3b82f6; animation-delay: -1.2s; }
            @keyframes fiesta-brilla { 50% { opacity: .35; box-shadow: none; } }
            .fiesta-dorada { height: 6px; flex-shrink: 0; background: linear-gradient(90deg, #b45309, #fde68a, #f59e0b, #fef3c7, #d97706, #fde68a, #b45309);
                             background-size: 200% 100%; animation: fiesta-oro 6s linear infinite; }
            @keyframes fiesta-oro { to { background-position: -200% 0; } }

            @media (prefers-reduced-motion: reduce) { .fiesta-cae span, .fiesta-luces i, .fiesta-dorada { animation: none; } .fiesta-cae { display: none; } }
            @media print { .fiesta-luces, .fiesta-dorada, .fiesta-saludo { display: none !important; } }
        </style>
        <script>document.addEventListener('DOMContentLoaded', () => document.body.classList.add('fiesta'));</script>

    @elseif ($parte === 'menu' || $parte === 'login')
        {{-- Nieve (Navidad) o brillitos dorados (Año Nuevo) cayendo despacio detrás del contenido --}}
        @if ($parte === 'login')
            <style>
                .fiesta-cae { position: absolute; inset: 0; z-index: -10; overflow: hidden; pointer-events: none; }
                .fiesta-cae span { position: absolute; top: -12px; color: #fff; opacity: .7; animation: fiesta-cae linear infinite; }
                @keyframes fiesta-cae { to { transform: translate(18px, 105vh) rotate(200deg); } }
                @media (prefers-reduced-motion: reduce) { .fiesta-cae { display: none; } }
            </style>
        @endif
        <div class="fiesta-cae" aria-hidden="true">
            @foreach ([[6, 9, 0], [18, 13, -3], [30, 8, -7], [42, 11, -1], [55, 15, -5], [66, 9, -9], [78, 12, -2], [88, 10, -6], [12, 14, -11], [50, 8, -13], [72, 11, -4], [94, 9, -8]] as [$x, $seg, $retraso])
                <span style="left: {{ $x }}%; animation-duration: {{ $seg }}s; animation-delay: {{ $retraso }}s; font-size: {{ 8 + ($x % 3) * 3 }}px; {{ $navidad ? '' : 'color: #fcd34d;' }}">{{ $navidad ? '❄' : '✦' }}</span>
            @endforeach
        </div>
        @if ($parte === 'login')
            <span class="absolute bottom-5 left-1/2 -translate-x-1/2 z-10 rounded-full bg-white/15 backdrop-blur px-4 py-1.5 text-sm font-bold text-white ring-1 ring-white/20">
                {{ $navidad ? '🎄 ¡Feliz Navidad!' : '🥂 ¡Feliz '.\App\Support\Temporada::anioQueViene().'!' }}</span>
        @endif

    @elseif ($parte === 'franja')
        @if ($navidad)
            <div class="fiesta-luces" aria-hidden="true">@for ($i = 0; $i < 48; $i++)<i @class(['hidden sm:block' => $i >= 20])></i>@endfor</div>
        @else
            <div class="fiesta-dorada" aria-hidden="true"></div>
        @endif

    @elseif ($parte === 'saludo')
        <span @class(['fiesta-saludo hidden md:inline-flex items-center gap-1 px-3 py-1.5 rounded-full text-xs font-bold',
            'bg-red-50 text-red-700' => $navidad, 'bg-amber-50 text-amber-700' => ! $navidad])>
            {{ $navidad ? '🎄 Feliz Navidad' : '🥂 Feliz '.\App\Support\Temporada::anioQueViene() }}</span>

    @elseif ($parte === 'movil')
        <style>
            .fiesta-fondo { position: fixed; inset: 0; pointer-events: none; z-index: 0; overflow: hidden; }
            .cab, .panel { position: relative; z-index: 1; }
            .fiesta-fondo span { position: absolute; top: -14px; color: #fff; opacity: .6; animation: fiesta-cae linear infinite; }
            @keyframes fiesta-cae { to { transform: translate(18px, 105vh) rotate(200deg); } }
            @media (prefers-reduced-motion: reduce) { .fiesta-fondo { display: none; } }
        </style>
        <div class="fiesta-fondo" aria-hidden="true">
            @foreach ([[8, 10, 0], [22, 14, -4], [38, 9, -7], [54, 12, -2], [70, 15, -9], [86, 11, -5]] as [$x, $seg, $retraso])
                <span style="left: {{ $x }}%; animation-duration: {{ $seg }}s; animation-delay: {{ $retraso }}s; font-size: {{ 10 + ($x % 3) * 3 }}px; {{ $navidad ? '' : 'color: #fcd34d;' }}">{{ $navidad ? '❄' : '✦' }}</span>
            @endforeach
        </div>
    @endif
@endif
