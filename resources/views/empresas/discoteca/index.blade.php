@extends('layouts.app')
@section('title', 'Modo discoteca')

@section('content')
{{-- Mantenimiento › Modo discoteca: bolsa de tragos, pantalla de los televisores y vigilancia de la noche (todo apagado hasta activarlo) --}}
<div x-data="modoDiscoteca(@js($config), @js($tragos), @js($pantalla))" class="max-w-5xl mx-auto space-y-4">
    <section class="rounded-3xl bg-gradient-to-br from-fuchsia-600 via-purple-700 to-indigo-900 text-white p-5 sm:p-6 shadow-lg">
        <h1 class="text-2xl sm:text-3xl font-black">🪩 Modo discoteca</h1>
        <p class="mt-1 text-white/90">La bolsa de tragos y el ranking de mesas en los televisores, y la vigilancia de la noche por Telegram.</p>
    </section>

    <p x-show="aviso" x-text="aviso" x-cloak class="rounded-xl bg-indigo-50 text-indigo-800 px-4 py-2 text-sm font-semibold"></p>

    {{-- Pantalla --}}
    <section class="bg-white rounded-2xl shadow-sm p-5 space-y-3">
        <h2 class="font-black text-gray-800">📺 Pantalla para los televisores</h2>
        <p class="text-sm text-gray-500">Abre este enlace en el navegador del televisor (o de una PC conectada) y ponlo en pantalla completa (F11).</p>
        <div class="flex flex-wrap items-center gap-2">
            <input :value="pantalla" readonly class="flex-1 min-w-[16rem] h-10 rounded-xl border-gray-300 bg-gray-50 text-sm font-mono">
            <button type="button" @click="navigator.clipboard?.writeText(pantalla); aviso = 'Enlace copiado.'" class="h-10 px-4 rounded-xl bg-gray-100 text-sm font-bold">Copiar</button>
            <a :href="pantalla" target="_blank" class="h-10 px-4 inline-flex items-center rounded-xl bg-purple-600 text-white text-sm font-bold">Abrir ↗</a>
            <button type="button" @click="nuevoEnlace()" class="h-10 px-3 rounded-xl text-rose-600 text-sm font-bold hover:bg-rose-50" title="El enlace anterior deja de funcionar">Cambiar enlace</button>
        </div>
        <div class="grid sm:grid-cols-3 gap-3 pt-1">
            <label class="flex items-start gap-2 rounded-xl ring-1 ring-gray-200 p-3 cursor-pointer">
                <input type="checkbox" x-model="config.ranking" @change="guardar()" class="mt-1 rounded text-purple-600">
                <span><b class="text-gray-800">🏆 Ranking de mesas</b><span class="block text-xs text-gray-500">Las 5 mesas que más consumen esta noche, y la celebración cuando piden algo grande.</span></span>
            </label>
            <label class="flex items-start gap-2 rounded-xl ring-1 ring-gray-200 p-3 cursor-pointer">
                <input type="checkbox" x-model="config.montos" @change="guardar()" class="mt-1 rounded text-purple-600">
                <span><b class="text-gray-800">💰 Mostrar montos</b><span class="block text-xs text-gray-500">Si está apagado, solo se ve el puesto de cada mesa.</span></span>
            </label>
            <label class="rounded-xl ring-1 ring-gray-200 p-3">
                <b class="text-gray-800">🍾 Celebrar desde (S/)</b>
                <input type="number" min="0" step="10" x-model="config.celebrar_desde" @change="guardar()" class="mt-1 w-full h-9 rounded-lg border-gray-300 text-right text-sm font-semibold">
                <span class="block text-xs text-gray-500 mt-1">Un pedido de este monto o más sale celebrado en la pantalla.</span>
            </label>
        </div>
    </section>

    {{-- Bolsa de tragos --}}
    <section class="bg-white rounded-2xl shadow-sm p-5 space-y-3">
        <div class="flex flex-wrap items-center gap-3">
            <h2 class="font-black text-gray-800 flex-1">📈 Bolsa de tragos</h2>
            <label class="inline-flex items-center gap-2 text-sm font-bold cursor-pointer" :class="config.bolsa ? 'text-emerald-700' : 'text-gray-500'">
                <input type="checkbox" x-model="config.bolsa" @change="guardar()" class="rounded text-emerald-600"> <span x-text="config.bolsa ? 'Encendida' : 'Apagada'"></span></label>
        </div>
        <p class="text-sm text-gray-500">El precio sube cuando piden mucho un trago y baja cuando no. Cada media hora uno cae a su precio más bajo por 5 minutos. Se cobra el precio del momento en comandas y caja, nunca fuera de tu piso y tu techo.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-xs uppercase text-gray-500"><tr><th class="text-left py-2">Trago</th><th class="text-right">Normal</th><th class="text-right">Más bajo</th><th class="text-right">Más alto</th><th class="text-center">Activo</th><th></th></tr></thead>
                <tbody>
                    <template x-for="t in tragos" :key="t.IdProducto">
                        <tr class="border-t border-gray-100">
                            <td class="py-2 font-semibold text-gray-800" x-text="t.pronom"></td>
                            <td class="text-right text-gray-500" x-text="'S/ ' + Number(t.propun).toFixed(2)"></td>
                            <td class="text-right"><input type="number" step="0.5" min="0.5" x-model="t.precio_min" @change="guardarTrago(t)" class="w-24 h-8 rounded-lg border-gray-300 text-right text-sm"></td>
                            <td class="text-right"><input type="number" step="0.5" min="0.5" x-model="t.precio_max" @change="guardarTrago(t)" class="w-24 h-8 rounded-lg border-gray-300 text-right text-sm"></td>
                            <td class="text-center"><input type="checkbox" :checked="Number(t.activo) === 1" @change="t.activo = $event.target.checked ? 1 : 0; guardarTrago(t)" class="rounded text-emerald-600"></td>
                            <td class="text-right"><button type="button" @click="quitar(t)" class="text-rose-600 text-xs font-bold hover:underline">Quitar</button></td>
                        </tr>
                    </template>
                    <tr x-show="!tragos.length"><td colspan="6" class="py-4 text-center text-gray-400">Agrega los tragos que van a la bolsa.</td></tr>
                </tbody>
            </table>
        </div>
        <div class="flex flex-wrap items-end gap-2 pt-2 border-t border-gray-100">
            <label class="flex-1 min-w-[14rem] text-xs font-semibold text-gray-500">Agregar trago
                <select x-model="nuevo.IdProducto" @change="sugerir()" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                    <option value="">Elige…</option>
                    @foreach ($productos as $p)<option value="{{ $p->IdProducto }}" data-precio="{{ $p->propun }}">{{ $p->pronom }} · S/ {{ number_format($p->propun, 2) }}</option>@endforeach
                </select></label>
            <label class="text-xs font-semibold text-gray-500">Más bajo<input type="number" step="0.5" min="0.5" x-model="nuevo.precio_min" class="block mt-1 w-24 h-10 rounded-xl border-gray-300 text-right text-sm"></label>
            <label class="text-xs font-semibold text-gray-500">Más alto<input type="number" step="0.5" min="0.5" x-model="nuevo.precio_max" class="block mt-1 w-24 h-10 rounded-xl border-gray-300 text-right text-sm"></label>
            <button type="button" @click="agregar()" class="h-10 px-4 rounded-xl bg-emerald-600 text-white text-sm font-bold">Agregar</button>
        </div>
    </section>

    {{-- Dedicatorias --}}
    <section class="bg-white rounded-2xl shadow-sm p-5 space-y-3">
        <div class="flex flex-wrap items-center gap-3">
            <h2 class="font-black text-gray-800 flex-1">💌 Dedicatorias en la pantalla</h2>
            <a href="{{ route('dedicatorias.index') }}" class="h-9 px-3 inline-flex items-center rounded-xl bg-pink-50 text-pink-700 text-sm font-bold">Ver dedicatorias de la noche →</a>
        </div>
        <ol class="text-sm text-gray-600 list-decimal pl-5 space-y-0.5">
            <li>Crea un producto <b>DEDICATORIA</b> tipo <b>Servicio</b> con su precio (ej. S/ 20) y elígelo abajo.</li>
            <li>El cliente toca <b>💌 Dedicatoria</b> en el QR de su mesa y escribe su mensaje. O el mozo la agrega en la comanda con el mensaje en la nota.</li>
            <li>Acepta el pedido de la mesa y apruébala en <b>Dedicatorias de la noche</b>: sale en grande en los televisores.</li>
        </ol>
        <label class="block text-xs font-semibold text-gray-500 max-w-md">Producto de la dedicatoria
            <select x-model.number="config.dedicatoria" @change="guardar()" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                <option value="0">— Sin dedicatorias —</option>
                @foreach ($todos as $p)<option value="{{ $p->IdProducto }}">{{ $p->pronom }} · S/ {{ number_format($p->propun, 2) }}</option>@endforeach
            </select></label>
        {{-- Un producto con stock pide existencias: sin stock, la carta QR no deja pedir la dedicatoria --}}
        <p x-show="@js($todos->whereIn('promocion', [0, 4, 6])->pluck('IdProducto')->map(fn ($id) => (int) $id)->values()).includes(Number(config.dedicatoria))" x-cloak
           class="rounded-xl bg-amber-50 border border-amber-200 text-amber-900 px-3 py-2 text-sm max-w-md">Ese producto controla stock. Cámbialo a tipo <b>Servicio</b> para que no se trabe por falta de stock.</p>
    </section>

    {{-- Rey de la noche --}}
    <section class="bg-white rounded-2xl shadow-sm p-5 space-y-3">
        <div class="flex flex-wrap items-center gap-3">
            <h2 class="font-black text-gray-800 flex-1">👑 Rey de la noche</h2>
            <label class="inline-flex items-center gap-2 text-sm font-bold cursor-pointer" :class="config.rey ? 'text-amber-600' : 'text-gray-500'">
                <input type="checkbox" x-model="config.rey" @change="guardar()" class="rounded text-amber-500"> <span x-text="config.rey ? 'Encendido' : 'Apagado'"></span></label>
        </div>
        <p class="text-sm text-gray-500">La mesa que más consumió en la noche es el Rey: sale coronada en los televisores la noche siguiente y gana un cupón
            de consumo para su próxima visita (un solo uso, 30 días). Se lo mandas por WhatsApp desde aquí.</p>
        <label class="block text-xs font-semibold text-gray-500 max-w-xs">Premio del Rey (S/ de consumo, 0 = sin cupón)
            <input type="number" min="0" step="10" x-model="config.rey_premio" @change="guardar()" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-right text-sm font-semibold"></label>
        @if ($reyes->isNotEmpty())
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-xs uppercase text-gray-500"><tr><th class="text-left py-2">Noche</th><th class="text-left">Mesa</th><th class="text-right">Consumo</th><th class="text-left px-2">Cupón</th><th class="text-left">Avisarle</th></tr></thead>
                    <tbody>
                        @foreach ($reyes as $r)
                            <tr class="border-t border-gray-100" x-data="{ tel: @js($r['telefono'] ?? ''), enlace: '' }">
                                <td class="py-2 whitespace-nowrap">{{ \Carbon\Carbon::parse($r['noche'])->format('d/m') }}</td>
                                <td class="font-bold text-gray-800">👑 {{ $r['mesa'] }}</td>
                                <td class="text-right">S/ {{ number_format($r['total'], 2) }}</td>
                                <td class="px-2 font-mono text-xs">{{ $r['cupon_codigo'] ?? '—' }}@if ($r['cupon_codigo'] && ($r['usado'] ?? 0)) <span class="text-emerald-600 font-sans font-bold">usado</span>@endif</td>
                                <td class="whitespace-nowrap">
                                    <input x-model="tel" placeholder="Celular" inputmode="tel" class="w-28 h-8 rounded-lg border-gray-300 text-sm">
                                    <button type="button" @click="enviarRey({{ $r['id'] }}, tel, @js($r['whatsapp']))" class="h-8 px-2.5 rounded-lg bg-green-600 text-white text-xs font-bold">📲 WhatsApp</button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- Vigilancia --}}
    <section class="bg-white rounded-2xl shadow-sm p-5">
        <label class="flex items-start gap-3 cursor-pointer">
            <input type="checkbox" x-model="config.vigilancia" @change="guardar()" class="mt-1 rounded text-purple-600">
            <span><b class="text-gray-800">🛡 Vigilancia de la noche</b>
                <span class="block text-sm text-gray-500">Cada 15 minutos te avisa por Telegram lo que se va a acabar en cada barra, las cortesías fuera de lo normal,
                    las anulaciones seguidas y las mesas cerradas en cero. Le llega a quien tiene «Alertas al momento» en
                    <a href="{{ route('avisos_telegram.index') }}" class="text-purple-700 font-semibold underline">Avisos por Telegram</a>.</span></span>
        </label>
    </section>
</div>

<script>
    function modoDiscoteca(config, tragos, pantalla) {
        const csrf = document.querySelector('meta[name=csrf-token]').content;
        const post = (url, datos = {}) => fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(datos) });
        return {
            config, tragos, pantalla, aviso: '', nuevo: { IdProducto: '', precio_min: '', precio_max: '' },
            async guardar() {
                const r = await post(@js(route('discoteca.guardar')), { ...this.config, celebrar_desde: Number(this.config.celebrar_desde) || 0,
                    dedicatoria: Number(this.config.dedicatoria) || 0, rey_premio: Number(this.config.rey_premio) || 0 });
                this.aviso = r.ok ? '✓ Guardado.' : 'No se pudo guardar.';
            },
            sugerir() {
                const op = [...this.$root.querySelectorAll('select option')].find(o => o.value === this.nuevo.IdProducto);
                const precio = Number(op?.dataset.precio || 0);
                if (precio) { this.nuevo.precio_min = (Math.round(precio * 0.7 * 2) / 2).toFixed(2); this.nuevo.precio_max = (Math.round(precio * 1.4 * 2) / 2).toFixed(2); }
            },
            async agregar() {
                if (!this.nuevo.IdProducto) { this.aviso = 'Elige el trago.'; return; }
                const r = await post(@js(route('discoteca.trago')), this.nuevo);
                const d = await r.json().catch(() => ({}));
                if (!r.ok) { this.aviso = Object.values(d.errors || {}).flat()[0] || 'No se pudo agregar.'; return; }
                location.reload();
            },
            async guardarTrago(t) {
                const r = await post(@js(route('discoteca.trago')), { IdProducto: t.IdProducto, precio_min: t.precio_min, precio_max: t.precio_max, activo: Number(t.activo) === 1 });
                const d = await r.json().catch(() => ({}));
                this.aviso = r.ok ? '✓ ' + t.pronom + ' guardado.' : (Object.values(d.errors || {}).flat()[0] || 'Revisa los precios.');
            },
            async quitar(t) {
                if (!confirm('¿Quitar ' + t.pronom + ' de la bolsa? Vuelve a su precio normal.')) return;
                await post(@js(url('discoteca/bolsa')) + '/' + t.IdProducto + '/quitar');
                this.tragos = this.tragos.filter(x => x.IdProducto !== t.IdProducto);
            },
            async enviarRey(id, tel, mensaje) {
                const r = await post(@js(url('discoteca/rey')) + '/' + id + '/telefono', { telefono: tel });
                const d = await r.json().catch(() => ({}));
                if (!r.ok) { this.aviso = 'Escribe el celular del cliente (9 dígitos).'; return; }
                window.open('https://wa.me/' + d.numero + '?text=' + encodeURIComponent(mensaje), '_blank', 'noopener');
            },
            async nuevoEnlace() {
                if (!confirm('¿Cambiar el enlace? El de ahora deja de funcionar en los televisores.')) return;
                const d = await (await post(@js(route('discoteca.nuevo_enlace')))).json();
                this.pantalla = d.enlace;
                this.aviso = 'Enlace nuevo: ábrelo otra vez en los televisores.';
            },
        };
    }
</script>
@endsection
