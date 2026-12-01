<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $negocio }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        body { background: radial-gradient(circle at 20% 0%, #4c1d95 0%, #0f0a1e 45%, #05030c 100%); }
        [x-cloak] { display: none !important; }
        .neon { text-shadow: 0 0 12px rgba(217, 70, 239, .8), 0 0 28px rgba(217, 70, 239, .45); }
        .sube { color: #4ade80; } .baja { color: #f87171; }
        @keyframes latido { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.04); } }
        .crash { animation: latido .8s ease-in-out infinite; background: linear-gradient(90deg, #dc2626, #f59e0b); }
        @keyframes entra { 0% { opacity: 0; transform: scale(.6) rotate(-4deg); } 15% { opacity: 1; transform: scale(1.08) rotate(1deg); } 25% { transform: scale(1) rotate(0); } 85% { opacity: 1; } 100% { opacity: 0; transform: scale(1.1); } }
        .celebra { animation: entra 8s ease-out forwards; }
        @keyframes cae { to { transform: translateY(110vh) rotate(540deg); } }
        .confeti { position: fixed; top: -5vh; width: 12px; height: 18px; animation: cae 4s linear forwards; }
    </style>
</head>
<body class="min-h-screen text-white overflow-hidden" x-data="pantallaDiscoteca()" x-init="iniciar()">
    <header class="flex items-center justify-between px-[3vw] pt-[2vh]">
        <h1 class="text-[3.2vw] font-black tracking-wide neon">{{ $negocio }}</h1>
        <p class="text-[2.6vw] font-black tabular-nums text-fuchsia-200" x-text="hora"></p>
    </header>

    <main class="grid gap-[2vw] px-[3vw] py-[2vh]" :class="bolsa.length && ranking.length ? 'grid-cols-[3fr_2fr]' : 'grid-cols-1'">
        {{-- Bolsa de tragos --}}
        <section x-show="bolsa.length" class="rounded-3xl bg-white/5 ring-1 ring-white/10 p-[1.5vw]">
            <h2 class="text-[2vw] font-black text-fuchsia-300 mb-[1vh]">📈 BOLSA DE TRAGOS</h2>
            <template x-for="t in bolsa" :key="t.id">
                <div class="flex items-center gap-[1vw] rounded-2xl px-[1vw] py-[1vh] mb-[0.8vh]" :class="t.crash ? 'crash' : 'bg-white/5'">
                    <span class="flex-1 text-[2vw] font-bold truncate" x-text="t.nombre"></span>
                    <span x-show="t.crash" class="text-[1.4vw] font-black">💥 ¡CRASH!</span>
                    <span x-show="!t.crash && t.cambio !== 0" class="text-[1.5vw] font-black" :class="t.cambio > 0 ? 'sube' : 'baja'"
                          x-text="(t.cambio > 0 ? '▲ +' : '▼ ') + t.cambio.toFixed(2)"></span>
                    <span class="text-[2.6vw] font-black tabular-nums w-[11vw] text-right" x-text="'S/ ' + t.precio.toFixed(2)"></span>
                </div>
            </template>
        </section>

        {{-- Ranking de mesas --}}
        <section x-show="ranking.length" class="rounded-3xl bg-white/5 ring-1 ring-white/10 p-[1.5vw]">
            <h2 class="text-[2vw] font-black text-amber-300 mb-[1vh]">🏆 TOP MESAS DE LA NOCHE</h2>
            <template x-for="(m, i) in ranking" :key="i">
                <div class="flex items-center gap-[1vw] rounded-2xl px-[1vw] py-[1.2vh] mb-[0.8vh]" :class="i === 0 ? 'bg-gradient-to-r from-amber-400/30 to-transparent ring-1 ring-amber-300/50' : 'bg-white/5'">
                    <span class="text-[2.6vw] w-[4vw] text-center" x-text="['🥇', '🥈', '🥉', '4', '5'][i]"></span>
                    <span class="flex-1">
                        <span class="block text-[2.2vw] font-black leading-tight" x-text="m.mesa"></span>
                        <span class="block text-[1.2vw] text-white/60" x-text="m.zona"></span>
                    </span>
                    <span x-show="m.total !== undefined" class="text-[2vw] font-black tabular-nums text-amber-200" x-text="'S/ ' + Math.round(m.total).toLocaleString('es-PE')"></span>
                </div>
            </template>
        </section>

        <section x-show="!bolsa.length && !ranking.length" class="flex items-center justify-center h-[75vh]">
            <p class="text-[6vw] font-black neon">🪩 {{ $negocio }}</p>
        </section>
    </main>

    {{-- El Rey de la noche anterior, coronado abajo --}}
    <div x-show="rey" x-cloak class="fixed bottom-[2vh] left-1/2 -translate-x-1/2 rounded-full bg-gradient-to-r from-amber-500 to-yellow-300 text-amber-950 px-[2.5vw] py-[1vh] text-[1.8vw] font-black shadow-xl">
        👑 Rey de la noche anterior: <span x-text="rey ? rey.mesa : ''"></span>
    </div>

    {{-- Dedicatoria pagada --}}
    <template x-if="dedicando">
        <div class="fixed inset-0 flex items-center justify-center bg-black/70 z-50">
            <div class="celebra text-center rounded-[3vw] bg-gradient-to-br from-pink-500 via-rose-600 to-purple-800 px-[6vw] py-[6vh] shadow-2xl ring-4 ring-pink-200/70 max-w-[85vw]">
                <p class="text-[6vw]">💌</p>
                <p class="text-[4.2vw] font-black leading-tight neon" x-text="dedicando.mensaje"></p>
                <p class="mt-[2vh] text-[2vw] font-bold text-white/85" x-show="dedicando.mesa" x-text="'— ' + dedicando.mesa"></p>
            </div>
        </div>
    </template>

    {{-- Celebración: una mesa pidió algo grande --}}
    <template x-if="celebrando">
        <div class="fixed inset-0 flex items-center justify-center bg-black/60 z-50">
            <div class="celebra text-center rounded-[3vw] bg-gradient-to-br from-fuchsia-600 via-purple-700 to-amber-500 px-[6vw] py-[5vh] shadow-2xl ring-4 ring-amber-300/70">
                <p class="text-[7vw]">🍾</p>
                <p class="text-[5vw] font-black leading-none neon" x-text="'¡SALUD ' + celebrando.mesa.toUpperCase() + '!'"></p>
                <p class="mt-[2vh] text-[2.4vw] font-bold text-white/90" x-text="(celebrando.cantidad > 1 ? celebrando.cantidad + ' × ' : '') + celebrando.producto"></p>
            </div>
        </div>
    </template>

    <script>
        function pantallaDiscoteca() {
            const URL_DATOS = @js(route('pantalla.datos', $token));
            const colores = ['#f0abfc', '#fde047', '#67e8f9', '#86efac', '#fca5a5', '#c4b5fd'];
            return {
                hora: '', bolsa: [], ranking: [], cola: [], celebrando: null, ultimo: 0, rey: null, dedicando: null, vistas: new Set(), dedicatorias: [],
                async iniciar() {
                    await this.cargar();
                    setInterval(() => this.cargar(), 5000);
                    setInterval(() => this.siguiente(), 1000);
                },
                async cargar() {
                    try {
                        const r = await fetch(URL_DATOS + '?despues=' + this.ultimo, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                        if (!r.ok) return;
                        const d = await r.json();
                        this.hora = d.hora; this.bolsa = d.bolsa; this.ranking = d.ranking; this.rey = d.rey;
                        // Cada dedicatoria aprobada sale una vez en este televisor
                        for (const x of d.dedicatorias || []) { if (!this.vistas.has(x.id)) { this.vistas.add(x.id); this.dedicatorias.push(x); } }
                        // La primera vez solo se toma la marca (no se celebra lo de antes de abrir la pantalla)
                        if (this.ultimo === 0) { this.ultimo = Math.max(1, ...d.celebraciones.map(c => c.id)); return; }
                        for (const c of d.celebraciones) { this.cola.push(c); this.ultimo = Math.max(this.ultimo, c.id); }
                    } catch (e) { /* sin conexión: sigue con lo último */ }
                },
                siguiente() {
                    if (this.celebrando || this.dedicando) return;
                    if (this.dedicatorias.length) {
                        this.dedicando = this.dedicatorias.shift();
                        this.confeti();
                        setTimeout(() => { this.dedicando = null; }, 12000);
                        return;
                    }
                    if (!this.cola.length) return;
                    this.celebrando = this.cola.shift();
                    this.confeti();
                    setTimeout(() => { this.celebrando = null; }, 8000);
                },
                confeti() {
                    for (let i = 0; i < 80; i++) {
                        const c = document.createElement('div');
                        c.className = 'confeti';
                        c.style.left = Math.random() * 100 + 'vw';
                        c.style.background = colores[i % colores.length];
                        c.style.animationDelay = (Math.random() * 1.5) + 's';
                        document.body.appendChild(c);
                        setTimeout(() => c.remove(), 6000);
                    }
                },
            };
        }
    </script>
</body>
</html>
