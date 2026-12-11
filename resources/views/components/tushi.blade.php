{{--
    Tushi, la mascota de TUSHPA, en SVG y animado: la flama titila, parpadea, saluda con la mano.
    Poses: normal, saludando, feliz, senalando, triste. Uso: <x-tushi pose="saludando" class="w-24" />
    Los ids de los degradados llevan un sufijo propio: puede haber varios Tushi en la misma pantalla.
--}}
@props(['pose' => 'normal'])
@php
    $id = 'tushi'.substr(md5(uniqid('', true)), 0, 6);
    $cierraOjos = in_array($pose, ['saludando', 'feliz'], true);
    $flama = match ($pose) { 'feliz' => 1.35, 'triste' => 0.22, default => 1 };
    $tablet = match ($pose) { 'saludando', 'senalando' => -14, 'feliz' => 0, 'triste' => 6, default => -5 };
    $piel = '#fdf5ea'; $borde = '#e8d5bc'; $azul = '#1766ff'; $azulOscuro = '#0d3fb5'; $tinta = '#1f2a3a';
@endphp
<svg viewBox="160 80 700 960" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Tushi" {{ $attributes->merge(['class' => 'tushi tushi-'.$pose]) }}>
    <defs>
        <linearGradient id="{{ $id }}f1" x1="0" y1="1" x2="0" y2="0"><stop offset="0" stop-color="#ff9a00"/><stop offset="1" stop-color="#ff4400"/></linearGradient>
        <linearGradient id="{{ $id }}f2" x1="0" y1="1" x2="0" y2="0"><stop offset="0" stop-color="#ffe14d"/><stop offset="1" stop-color="#ffc400"/></linearGradient>
    </defs>

    {{-- Sombra --}}
    <ellipse class="tushi-sombra" cx="500" cy="1005" rx="247" ry="30" fill="#e0e3ea"/>

    <g class="tushi-cuerpo">
        {{-- Patas --}}
        <rect x="365" y="900" width="65" height="85" fill="{{ $piel }}" stroke="{{ $borde }}" stroke-width="10"/>
        <rect x="570" y="900" width="65" height="85" fill="{{ $piel }}" stroke="{{ $borde }}" stroke-width="10"/>
        <rect x="363" y="972" width="68" height="32" rx="16" fill="{{ $azulOscuro }}"/>
        <rect x="569" y="972" width="68" height="32" rx="16" fill="{{ $azulOscuro }}"/>

        {{-- Cuerpo y polo azul --}}
        <ellipse cx="500" cy="810" rx="195" ry="122" fill="{{ $piel }}" stroke="{{ $borde }}" stroke-width="10"/>
        <rect x="330" y="688" width="340" height="232" rx="72" fill="{{ $azul }}"/>
        <polyline points="458,690 500,740 542,690" fill="none" stroke="#fff" stroke-width="11" stroke-linejoin="round"/>

        {{-- Cuello --}}
        <rect x="423" y="600" width="154" height="92" fill="{{ $piel }}" stroke="{{ $borde }}" stroke-width="10"/>

        {{-- Brazos levantados (van detrás de la tableta) --}}
        @if ($pose === 'feliz')
            <g class="tushi-brazo-izq">
                <line x1="360" y1="750" x2="262" y2="570" stroke="{{ $borde }}" stroke-width="72" stroke-linecap="round"/>
                <line x1="360" y1="750" x2="262" y2="570" stroke="{{ $piel }}" stroke-width="54" stroke-linecap="round"/>
                <circle cx="262" cy="570" r="34" fill="{{ $azulOscuro }}" stroke="{{ $borde }}" stroke-width="6"/>
            </g>
            <g class="tushi-brazo-der">
                <line x1="640" y1="750" x2="738" y2="570" stroke="{{ $borde }}" stroke-width="72" stroke-linecap="round"/>
                <line x1="640" y1="750" x2="738" y2="570" stroke="{{ $piel }}" stroke-width="54" stroke-linecap="round"/>
                <circle cx="738" cy="570" r="34" fill="{{ $azulOscuro }}" stroke="{{ $borde }}" stroke-width="6"/>
            </g>
        @endif

        {{-- Tableta con el panel de ventas --}}
        <g transform="rotate({{ $tablet }} 500 830)">
            <rect x="375" y="748" width="250" height="165" rx="24" fill="#141a2b" stroke="#29c0ff" stroke-width="7"/>
            <rect x="390" y="762" width="220" height="137" rx="14" fill="#0d1f55"/>
            <rect x="405" y="782" width="112" height="15" rx="7" fill="#29b6ec"/>
            <circle cx="586" cy="788" r="8" fill="#1fa463"/>
            <rect x="412" y="866" width="28" height="18" rx="5" fill="{{ $azul }}"/>
            <rect x="455" y="858" width="30" height="26" rx="5" fill="{{ $azul }}"/>
            <rect x="500" y="866" width="28" height="18" rx="5" fill="{{ $azul }}"/>
            <rect class="tushi-barra" x="546" y="830" width="28" height="54" rx="5" fill="#ffd400"/>
        </g>

        {{-- Manos y brazo que saluda o señala --}}
        @if ($pose === 'saludando')
            <circle cx="363" cy="828" r="30" fill="{{ $azulOscuro }}"/>
            <g class="tushi-saludo">
                <line x1="650" y1="750" x2="718" y2="540" stroke="{{ $borde }}" stroke-width="72" stroke-linecap="round"/>
                <line x1="650" y1="750" x2="718" y2="540" stroke="{{ $piel }}" stroke-width="54" stroke-linecap="round"/>
                <circle cx="718" cy="538" r="34" fill="{{ $azulOscuro }}" stroke="{{ $borde }}" stroke-width="6"/>
            </g>
        @elseif ($pose === 'senalando')
            <circle cx="363" cy="828" r="30" fill="{{ $azulOscuro }}"/>
            <g class="tushi-senal">
                <line x1="645" y1="755" x2="808" y2="680" stroke="{{ $borde }}" stroke-width="72" stroke-linecap="round"/>
                <line x1="645" y1="755" x2="808" y2="680" stroke="{{ $piel }}" stroke-width="54" stroke-linecap="round"/>
                <circle cx="808" cy="680" r="34" fill="{{ $azulOscuro }}" stroke="{{ $borde }}" stroke-width="6"/>
            </g>
        @elseif ($pose !== 'feliz')
            <ellipse cx="382" cy="840" rx="29" ry="22" fill="{{ $azulOscuro }}"/>
            <ellipse cx="618" cy="840" rx="29" ry="22" fill="{{ $azulOscuro }}"/>
        @endif

        <g class="tushi-cabeza">
            {{-- Orejas (caídas si está triste) --}}
            <g transform="rotate({{ $pose === 'triste' ? -48 : -25 }} 365 300)">
                <ellipse cx="365" cy="290" rx="48" ry="82" fill="{{ $piel }}" stroke="{{ $borde }}" stroke-width="10"/>
                <ellipse cx="365" cy="295" rx="20" ry="55" fill="#ffaab5"/>
            </g>
            <g transform="rotate({{ $pose === 'triste' ? 48 : 25 }} 635 300)">
                <ellipse cx="635" cy="290" rx="48" ry="82" fill="{{ $piel }}" stroke="{{ $borde }}" stroke-width="10"/>
                <ellipse cx="635" cy="295" rx="20" ry="55" fill="#ffaab5"/>
            </g>

            {{-- La flama: titila; feliz es más grande; triste, casi apagada y con humito --}}
            <g transform="translate(500 312) scale({{ $flama }}) translate(-500 -312)">
                <g class="tushi-flama">
                    <path d="M500 172 C 520 215 572 250 570 300 C 568 318 432 318 430 300 C 428 262 462 240 468 208 C 478 232 492 230 500 172 Z" fill="url(#{{ $id }}f1)"/>
                    <path d="M500 232 C 512 258 540 272 538 302 C 536 314 464 314 462 302 C 462 282 482 268 486 256 C 492 266 498 262 500 232 Z" fill="url(#{{ $id }}f2)"/>
                    <path d="M500 280 C 506 292 516 298 514 308 L 486 308 C 486 298 496 292 500 280 Z" fill="#fff6c8"/>
                </g>
            </g>
            @if ($pose === 'triste')
                <circle class="tushi-humo" cx="494" cy="243" r="18" fill="#dde0e7"/>
                <circle class="tushi-humo tushi-humo-2" cx="511" cy="217" r="12" fill="#dde0e7"/>
            @endif

            {{-- Cabeza --}}
            <ellipse cx="500" cy="470" rx="185" ry="165" fill="{{ $piel }}" stroke="{{ $borde }}" stroke-width="10"/>
            <path d="M 322 470 A 180 165 0 0 1 678 470" fill="none" stroke="{{ $tinta }}" stroke-width="19" stroke-linecap="round"/>

            {{-- Ojos --}}
            @if ($cierraOjos)
                <path d="M395 470 Q430 430 465 470" fill="none" stroke="#1e1a2e" stroke-width="15" stroke-linecap="round"/>
                <path d="M535 470 Q570 430 605 470" fill="none" stroke="#1e1a2e" stroke-width="15" stroke-linecap="round"/>
            @elseif ($pose === 'triste')
                <path d="M398 462 h64 a32 34 0 0 1 -64 0 Z" fill="#1e1a2e"/>
                <path d="M538 462 h64 a32 34 0 0 1 -64 0 Z" fill="#1e1a2e"/>
                <line x1="395" y1="458" x2="463" y2="440" stroke="#1e1a2e" stroke-width="12" stroke-linecap="round"/>
                <line x1="537" y1="440" x2="605" y2="458" stroke="#1e1a2e" stroke-width="12" stroke-linecap="round"/>
                <path class="tushi-lagrima" d="M406 510 q8 18 0 30 q-8 -12 0 -30 Z" fill="#2ab8f0"/>
            @else
                <g class="tushi-ojos">
                    <ellipse cx="430" cy="465" rx="32" ry="36" fill="#1e1a2e"/>
                    <ellipse cx="570" cy="465" rx="32" ry="36" fill="#1e1a2e"/>
                    <circle cx="419" cy="451" r="10" fill="#fff"/><circle cx="440" cy="476" r="4.5" fill="#fff"/>
                    <circle cx="559" cy="451" r="10" fill="#fff"/><circle cx="580" cy="476" r="4.5" fill="#fff"/>
                </g>
            @endif

            {{-- Cachetes, hocico y boca --}}
            <ellipse cx="376" cy="528" rx="32" ry="18" fill="{{ $pose === 'triste' ? '#ffdcdc' : '#ffb8c0' }}"/>
            <ellipse cx="624" cy="528" rx="32" ry="18" fill="{{ $pose === 'triste' ? '#ffdcdc' : '#ffb8c0' }}"/>
            <ellipse cx="500" cy="545" rx="83" ry="57" fill="#fff"/>
            <path d="M482 523 Q500 533 518 523" fill="none" stroke="#3d2a1e" stroke-width="8" stroke-linecap="round"/>
            <line x1="500" y1="529" x2="500" y2="549" stroke="#3d2a1e" stroke-width="8" stroke-linecap="round"/>
            @if ($pose === 'feliz')
                <path d="M468 558 L532 558 Q500 594 468 558 Z" fill="#7a2230" stroke="#3d2a1e" stroke-width="7" stroke-linejoin="round"/>
            @elseif ($pose === 'triste')
                <path d="M474 576 Q500 556 526 576" fill="none" stroke="#3d2a1e" stroke-width="8" stroke-linecap="round"/>
            @else
                <path d="M473 558 Q500 584 527 558" fill="none" stroke="#3d2a1e" stroke-width="8" stroke-linecap="round"/>
            @endif

            {{-- Audífonos con micrófono --}}
            <rect x="292" y="440" width="48" height="92" rx="24" fill="{{ $azul }}"/>
            <rect x="303" y="462" width="26" height="48" rx="13" fill="#2a8bff"/>
            <rect x="660" y="440" width="48" height="92" rx="24" fill="{{ $azul }}"/>
            <rect x="671" y="462" width="26" height="48" rx="13" fill="#2a8bff"/>
            <path d="M685 518 C 690 572 652 600 590 600" fill="none" stroke="{{ $tinta }}" stroke-width="10" stroke-linecap="round"/>
            <circle class="tushi-mic" cx="584" cy="600" r="15" fill="#2ec4ff"/>
        </g>

        @if ($pose === 'feliz')
            <g fill="#ffd400" class="tushi-chispas">
                <path d="M272 262 l9 24 24 9 -24 9 -9 24 -9 -24 -24 -9 24 -9 Z"/>
                <path d="M234 386 l6 16 16 6 -16 6 -6 16 -6 -16 -16 -6 16 -6 Z"/>
                <path d="M770 368 l6 15 15 6 -15 6 -6 15 -6 -15 -15 -6 15 -6 Z"/>
            </g>
        @endif
    </g>
</svg>

{{-- Los estilos van al final de la página: así funcionan aunque el primer Tushi esté dentro de un <template> de Alpine --}}
@once
@push('scripts')
    <style>
        .tushi { overflow: visible; }
        .tushi .tushi-flama { transform-box: fill-box; transform-origin: 50% 100%; animation: tushi-flama 0.9s ease-in-out infinite alternate; }
        .tushi .tushi-ojos { transform-box: fill-box; transform-origin: 50% 50%; animation: tushi-parpadeo 4.5s infinite; }
        .tushi .tushi-saludo { transform-box: view-box; transform-origin: 650px 750px; animation: tushi-saludo 1.1s ease-in-out infinite; }
        .tushi .tushi-senal { transform-box: view-box; transform-origin: 645px 755px; animation: tushi-senal 1.4s ease-in-out infinite; }
        .tushi .tushi-chispas { animation: tushi-brillo 1.2s ease-in-out infinite alternate; }
        .tushi .tushi-humo { animation: tushi-humo 2.4s ease-in infinite; }
        .tushi .tushi-humo-2 { animation-delay: 1.2s; }
        .tushi .tushi-lagrima { animation: tushi-lagrima 2.6s ease-in infinite; }
        .tushi .tushi-barra { transform-box: fill-box; transform-origin: 50% 100%; animation: tushi-barra 2s ease-in-out infinite alternate; }
        /* Cómo se mueve todo el cuerpo: flota (normal), salta (feliz), se balancea pensando, se encoge triste */
        .tushi-flota .tushi-cuerpo { animation: tushi-flota 3s ease-in-out infinite; }
        .tushi-salta .tushi-cuerpo { transform-origin: 500px 1000px; animation: tushi-salta 0.7s ease-out 2; }
        .tushi-piensa .tushi-cuerpo { transform-origin: 500px 1000px; animation: tushi-piensa 1.6s ease-in-out infinite; }

        @keyframes tushi-flama { 0% { transform: scale(1, 1) skewX(0); } 50% { transform: scale(0.94, 1.08) skewX(3deg); } 100% { transform: scale(1.05, 0.95) skewX(-3deg); } }
        @keyframes tushi-parpadeo { 0%, 92%, 100% { transform: scaleY(1); } 95% { transform: scaleY(0.1); } }
        @keyframes tushi-saludo { 0%, 100% { transform: rotate(0); } 50% { transform: rotate(14deg); } }
        @keyframes tushi-senal { 0%, 100% { transform: rotate(0); } 50% { transform: rotate(-6deg) translateX(8px); } }
        @keyframes tushi-brillo { from { opacity: .35; } to { opacity: 1; } }
        @keyframes tushi-humo { 0% { opacity: 0; transform: translateY(10px); } 30% { opacity: .9; } 100% { opacity: 0; transform: translateY(-40px); } }
        @keyframes tushi-lagrima { 0%, 40% { opacity: 0; transform: translateY(0); } 55% { opacity: 1; } 100% { opacity: 0; transform: translateY(28px); } }
        @keyframes tushi-barra { from { transform: scaleY(.55); } to { transform: scaleY(1); } }
        @keyframes tushi-flota { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-14px); } }
        @keyframes tushi-salta { 0% { transform: translateY(0) scale(1, 1); } 25% { transform: translateY(0) scale(1.05, .93); } 55% { transform: translateY(-60px) scale(.97, 1.04); } 100% { transform: translateY(0) scale(1, 1); } }
        @keyframes tushi-piensa { 0%, 100% { transform: rotate(-4deg); } 50% { transform: rotate(4deg); } }
        @media (prefers-reduced-motion: reduce) { .tushi *, .tushi { animation: none !important; } }
    </style>
@endpush
@endonce
