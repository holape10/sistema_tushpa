@extends('layouts.app')
@section('title', 'Asistente IA')
@section('content')
@php
    $ejemplos = ['¿Cómo van mis ventas este mes comparado con el mes pasado?', 'Muéstrame un gráfico de mis ventas por día de este mes',
        '¿Qué se está por acabar y cuánto debo comprar?', '¿Quiénes me deben y cuánto está vencido?',
        '¿Qué productos no se vendieron en 30 días y cuánta plata tengo parada?', '¿Qué productos me dejan más ganancia este mes?',
        '¿Hay algo raro en mi caja, descuentos o anulaciones de esta semana?', '¿Cómo envío productos del almacén a otra sede?'];
@endphp
<div class="max-w-3xl mx-auto flex flex-col" style="min-height: calc(100vh - 9rem)" x-data="asistente(@js($historial), @js($cupo))">
    <div class="bg-white rounded-2xl shadow-sm p-4 sm:p-5 flex flex-wrap items-center gap-3">
        {{-- Tushi: saluda al entrar, lee mientras escribes, piensa mientras la IA responde y se pone triste si algo falla --}}
        @if ($bloqueo)
            <x-tushi-vivo estado="triste" :tam="64" />
        @else
            <x-tushi-vivo estado="caminar" :tam="64" ::data-estado="pensando ? 'pensando' : (error ? 'triste' : (texto.trim() ? 'leyendo' : 'reposo'))" />
        @endif
        <div class="flex-1 min-w-56">
            <h1 class="text-xl font-extrabold text-gray-800">Tushi · Asistente IA</h1>
            <p class="text-sm text-gray-500">Pregúntale por tus ventas, utilidad, stock, cuentas y contabilidad, escribiendo o hablando 🎤. Si le pides un gráfico, te lo muestra. Solo consulta: no cambia nada.</p>
        </div>
        <div class="text-right">
            <p class="text-xs text-gray-500" x-show="cupo" x-cloak>Preguntas este mes: <b x-text="cupo ? cupo.usadas + ' de ' + cupo.limite : ''"></b></p>
            <button type="button" @click="nueva()" x-show="mensajes.length" x-cloak class="mt-1 text-sm font-semibold text-indigo-700 hover:underline">+ Nueva conversación</button>
        </div>
    </div>

    @if ($bloqueo)
        <div class="mt-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 px-4 py-3 text-sm">{{ $bloqueo }}</div>
    @endif

    <div class="flex-1 mt-4 space-y-3" x-ref="lista">
        <template x-if="!mensajes.length">
            <div>
            <div class="flex items-end gap-2 mb-3">
                <x-tushi-vivo estado="senalar" :tam="76" />
                <div class="mb-6 rounded-2xl rounded-bl-md bg-white shadow-sm ring-1 ring-gray-100 px-4 py-3 text-sm text-gray-800">
                    ¡Hola! Soy <b>Tushi</b> 🔥 Pregúntame lo que quieras de tu negocio. Por ejemplo:
                </div>
            </div>
            <div class="grid sm:grid-cols-2 gap-2">
                @foreach ($ejemplos as $ejemplo)
                    <button type="button" @click="texto = @js($ejemplo); enviar()" @disabled($bloqueo)
                            class="text-left rounded-xl bg-white p-3 text-sm text-gray-700 shadow-sm ring-1 ring-gray-100 hover:ring-indigo-300 disabled:opacity-50">{{ $ejemplo }}</button>
                @endforeach
            </div>
            </div>
        </template>
        <template x-for="(m, i) in mensajes" :key="i">
            <div :class="m.role === 'user' ? 'flex justify-end' : ''">
                <div x-show="m.role === 'user'" class="max-w-[85%] rounded-2xl rounded-br-md bg-indigo-600 text-white px-4 py-2.5 text-sm whitespace-pre-line" x-html="m.html"></div>
                <div x-show="m.role !== 'user'" class="flex items-start gap-2">
                {{-- Tushi al lado de cada respuesta: la que acaba de llegar, feliz y con un saltito --}}
                <div class="w-11 h-11 shrink-0 mt-1">
                    <template x-if="m.nueva"><x-tushi-vivo estado="feliz" :tam="34" /></template>
                    <template x-if="!m.nueva"><x-tushi pose="normal" class="w-11 h-11" /></template>
                </div>
                <div class="flex-1 min-w-0 rounded-2xl rounded-bl-md bg-white shadow-sm ring-1 ring-gray-100 px-4 py-3 text-sm text-gray-800">
                    <div class="asistente-respuesta" x-html="m.html"></div>
                    {{-- Los gráficos que pidió el usuario, debajo de la respuesta --}}
                    <template x-for="(g, j) in (m.graficos || [])" :key="j">
                        <div class="mt-3 rounded-xl ring-1 ring-gray-100 p-3">
                            <p class="text-xs font-bold text-gray-600 mb-2" x-text="g.titulo"></p>
                            <div class="relative h-64"><canvas x-init="$nextTick(() => dibujar($el, g))"></canvas></div>
                        </div>
                    </template>
                </div>
                </div>
            </div>
        </template>
        <div x-show="pensando" x-cloak class="flex items-center gap-3 rounded-2xl bg-white shadow-sm ring-1 ring-gray-100 px-4 py-3 text-sm text-gray-500">
            <x-tushi-vivo estado="pensando" :tam="44" />
            <span>Tushi está revisando tus datos<span class="tushi-puntos"><span>.</span><span>.</span><span>.</span></span> <span class="text-xs text-gray-400">(puede tomar hasta un minuto)</span></span>
        </div>
        <div x-show="error" x-cloak class="flex items-center gap-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 text-sm">
            <x-tushi-vivo estado="triste" :tam="44" />
            <p x-text="error"></p>
        </div>
    </div>

    {{-- Capturas para Tushi: 📎, pegar (Ctrl+V) o arrastrar; hasta 3 por pregunta --}}
    <form @submit.prevent="enviar()" @dragover.prevent @drop.prevent="agregar($event.dataTransfer.files)"
          class="sticky bottom-3 mt-4 rounded-2xl bg-white p-2 shadow-lg ring-1 ring-gray-200">
        <div x-show="imagenes.length" x-cloak class="flex flex-wrap gap-2 px-1 pb-2">
            <template x-for="(img, i) in imagenes" :key="img.url">
                <div class="relative h-16 w-16 overflow-hidden rounded-lg ring-1 ring-gray-200">
                    <img :src="img.url" alt="" class="h-full w-full object-cover">
                    <button type="button" @click="quitar(i)" title="Quitar" class="absolute right-0.5 top-0.5 h-5 w-5 rounded-full bg-black/60 text-xs leading-5 text-white">×</button>
                </div>
            </template>
        </div>
        <div class="flex items-end gap-2">
        <input type="file" x-ref="archivo" accept="image/png,image/jpeg,image/webp" multiple class="hidden" @change="agregar($event.target.files); $event.target.value = ''">
        <button type="button" @click="$refs.archivo.click()" @disabled($bloqueo) title="Adjuntar captura o foto (también puedes pegarla con Ctrl+V)"
                class="h-11 w-11 shrink-0 rounded-xl bg-indigo-50 text-lg text-indigo-700 hover:bg-indigo-100 disabled:opacity-40">📎</button>
        {{-- Hablarle: el navegador escribe lo que dices (gratis); luego revisas y envías --}}
        <button type="button" x-show="vozDisponible" x-cloak @click="escuchar()" @disabled($bloqueo)
                :title="escuchando ? 'Detener' : 'Hablar'" :class="escuchando ? 'bg-rose-600 text-white animate-pulse' : 'bg-indigo-50 text-indigo-700 hover:bg-indigo-100'"
                class="h-11 w-11 shrink-0 rounded-xl text-lg disabled:opacity-40">🎤</button>
        <textarea x-ref="caja" x-model="texto" @paste="pegar($event)" @keydown.enter.prevent="if (!$event.shiftKey) enviar(); else texto += '\n'" rows="1" maxlength="1500" @disabled($bloqueo)
                  :placeholder="escuchando ? 'Te escucho… habla y luego toca Preguntar' : 'Escribe, toca 🎤 para hablar o pega una captura…'" class="flex-1 resize-none border-0 focus:ring-0 text-sm"></textarea>
        <button :disabled="pensando || (!texto.trim() && !imagenes.length)" @disabled($bloqueo) class="h-11 px-5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-bold disabled:opacity-40">Preguntar</button>
        </div>
    </form>
    <p class="mt-2 text-center text-xs text-gray-400">El asistente puede equivocarse al interpretar: revisa los números importantes en los reportes antes de decidir.</p>
</div>

<style>
    .asistente-respuesta p { margin: 0 0 .6rem; } .asistente-respuesta p:last-child { margin-bottom: 0; }
    .asistente-respuesta ul, .asistente-respuesta ol { margin: 0 0 .6rem 1.2rem; list-style: disc; } .asistente-respuesta ol { list-style: decimal; }
    .asistente-respuesta table { width: 100%; border-collapse: collapse; margin: .4rem 0 .8rem; font-size: .8rem; }
    .asistente-respuesta th, .asistente-respuesta td { border-bottom: 1px solid #e5e7eb; padding: .3rem .4rem; text-align: left; }
    .asistente-respuesta h1, .asistente-respuesta h2, .asistente-respuesta h3 { font-weight: 800; margin: .4rem 0; }
    .asistente-respuesta code { background: #f3f4f6; padding: 0 .2rem; border-radius: .25rem; }
    .tushi-puntos span { animation: tushi-punto 1.2s infinite; opacity: 0; font-weight: 800; }
    .tushi-puntos span:nth-child(2) { animation-delay: .2s; } .tushi-puntos span:nth-child(3) { animation-delay: .4s; }
    @keyframes tushi-punto { 0%, 20% { opacity: 0; } 40%, 80% { opacity: 1; } 100% { opacity: 0; } }
</style>
@endsection

@push('scripts')
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
    document.addEventListener('alpine:init', () => {
        const COLORES = ['#6366f1', '#10b981', '#f59e0b', '#ef4444', '#06b6d4', '#8b5cf6', '#ec4899', '#84cc16'];
        const Reconocedor = window.SpeechRecognition || window.webkitSpeechRecognition;

        Alpine.data('asistente', (historial, cupo) => ({
            mensajes: historial, cupo, texto: '', pensando: false, error: '', imagenes: [],
            vozDisponible: !!Reconocedor, escuchando: false, _voz: null,
            escapar(t) { const d = document.createElement('div'); d.textContent = t; return d.innerHTML; },
            bajar() { this.$nextTick(() => window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' })); },

            // ---------- Voz: lo que dices se escribe en la caja (no se envía solo: lo revisas y tocas Preguntar) ----------
            escuchar() {
                if (this.escuchando) { this._voz?.stop(); return; }
                const voz = new Reconocedor();
                voz.lang = 'es-PE'; voz.interimResults = true; voz.continuous = false;
                const antes = this.texto ? this.texto.trim() + ' ' : '';
                voz.onresult = (e) => { this.texto = antes + Array.from(e.results).map(r => r[0].transcript).join(''); };
                voz.onerror = (e) => {
                    this.error = e.error === 'not-allowed' || e.error === 'service-not-allowed'
                        ? 'Permite el uso del micrófono en tu navegador para poder hablarle al asistente.'
                        : (e.error === 'no-speech' ? 'No te escuché. Toca 🎤 e intenta de nuevo.' : 'No se pudo usar el micrófono. Puedes escribir tu pregunta.');
                };
                voz.onend = () => { this.escuchando = false; this.$refs.caja.focus(); };
                this.error = ''; this.escuchando = true; this._voz = voz;
                voz.start();
            },

            // ---------- Capturas ----------
            agregar(lista) {
                for (const f of Array.from(lista || [])) {
                    if (!/^image\/(png|jpe?g|webp)$/.test(f.type)) { this.error = 'Solo imágenes JPG, PNG o WEBP.'; continue; }
                    if (this.imagenes.length >= 3) { this.error = 'Hasta 3 imágenes por pregunta.'; break; }
                    this.imagenes.push({ archivo: f, url: URL.createObjectURL(f) });
                }
            },
            quitar(i) { URL.revokeObjectURL(this.imagenes[i].url); this.imagenes.splice(i, 1); },
            pegar(e) {
                const fotos = Array.from(e.clipboardData?.items || []).filter(it => it.kind === 'file').map(it => it.getAsFile()).filter(Boolean);
                if (fotos.length) { e.preventDefault(); this.agregar(fotos); }
            },

            // ---------- Gráficos (Chart.js, como el dashboard) ----------
            valor(v, formato) {
                if (formato === 'soles') return 'S/ ' + Number(v).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                if (formato === 'porcentaje') return Number(v).toLocaleString('es-PE', { maximumFractionDigits: 1 }) + '%';
                return Number(v).toLocaleString('es-PE', { maximumFractionDigits: 2 });
            },
            dibujar(canvas, g) {
                if (!window.Chart) { setTimeout(() => this.dibujar(canvas, g), 300); return; }
                const torta = g.tipo === 'torta';
                const datasets = g.series.map((s, k) => ({
                    label: s.nombre, data: s.valores, borderRadius: g.tipo === 'barras' ? 6 : 0, tension: .3, fill: false,
                    backgroundColor: torta ? s.valores.map((_, n) => COLORES[n % COLORES.length]) : COLORES[k % COLORES.length],
                    borderColor: torta ? '#fff' : COLORES[k % COLORES.length], pointRadius: g.etiquetas.length > 20 ? 0 : 3,
                }));
                new Chart(canvas, {
                    type: { barras: 'bar', lineas: 'line', torta: 'doughnut' }[g.tipo] || 'bar',
                    data: { labels: g.etiquetas, datasets },
                    options: {
                        responsive: true, maintainAspectRatio: false,
                        plugins: {
                            legend: { display: torta || g.series.length > 1, position: 'bottom' },
                            tooltip: { callbacks: { label: (c) => (c.dataset.label && !torta ? c.dataset.label + ': ' : (torta ? c.label + ': ' : '')) + this.valor(c.parsed?.y ?? c.parsed, g.formato) } },
                        },
                        scales: torta ? {} : { y: { beginAtZero: true, ticks: { callback: (v) => this.valor(v, g.formato) } } },
                    },
                });
            },

            async enviar() {
                const pregunta = this.texto.trim();
                const imagenes = this.imagenes;
                if ((!pregunta && !imagenes.length) || this.pensando) return;
                this._voz?.stop();
                this.error = ''; this.texto = ''; this.imagenes = []; this.pensando = true;
                const fotos = imagenes.map(i => '<img src="' + i.url + '" alt="" class="mb-1 mr-1 inline-block h-20 rounded-lg">').join('');
                this.mensajes.push({ role: 'user', html: (fotos ? '<div>' + fotos + '</div>' : '') + this.escapar(pregunta), graficos: [] });
                this.bajar();
                const datos = new FormData();
                datos.append('pregunta', pregunta);
                imagenes.forEach(i => datos.append('imagenes[]', i.archivo));
                const devolver = () => { this.mensajes.pop(); this.texto = pregunta; this.imagenes = imagenes; };
                try {
                    const r = await fetch(@json(route('asistente.preguntar')), { method: 'POST',
                        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()) }, body: datos });
                    const d = await r.json().catch(() => ({ ok: false, mensaje: 'Error del servidor (' + r.status + ').' }));
                    if (d.ok) {
                        // La respuesta nueva llega con Tushi feliz; a los segundos vuelve a su cara normal
                        this.mensajes.forEach(m => { m.nueva = false; });
                        const m = { role: 'assistant', html: d.html, graficos: d.graficos || [], nueva: true };
                        this.mensajes.push(m);
                        setTimeout(() => { this.mensajes[this.mensajes.length - 1] === m && (this.mensajes[this.mensajes.length - 1].nueva = false); }, 3000);
                        this.cupo = d.cupo;
                    }
                    else { this.error = d.mensaje || (d.errors ? Object.values(d.errors).flat()[0] : d.message) || 'No se pudo responder.'; devolver(); }
                } catch (e) { this.error = 'Sin conexión. Intenta de nuevo.'; devolver(); }
                this.pensando = false; this.bajar();
            },
            async nueva() {
                await fetch(@json(route('asistente.nueva')), { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()) } });
                this.mensajes = []; this.error = '';
            },
        }));
    });
</script>
@endpush
