{{-- Cargar la carta con foto (IA): una foto por hoja; la IA lee categorías, platos y precios; se revisa y se crean de una vez --}}
<div x-data="cargarCarta()" @cargar-carta.window="abierto = true" x-show="abierto" x-cloak
     class="fixed inset-0 z-50 flex items-start justify-center bg-black/50 p-4 overflow-y-auto" @click.self="cerrar()" @keydown.escape.window="cerrar()">
    <div class="w-full max-w-4xl my-6 bg-white rounded-2xl shadow-xl overflow-hidden">
        <div class="flex items-center gap-3 px-5 py-4 bg-gradient-to-r from-orange-500 to-rose-600 text-white">
            <x-tushi-vivo estado="saludo" :tam="40" ::data-estado="leyendo > 0 ? 'foto' : (platos.length ? 'feliz' : 'reposo')" />
            <p class="flex-1 font-bold">📖 Cargar carta con foto (IA)</p>
            <button type="button" @click="cerrar()" class="text-2xl leading-none text-white/80 hover:text-white" aria-label="Cerrar">×</button>
        </div>

        <div class="p-5 space-y-4">
            <div class="rounded-2xl border-2 border-dashed border-orange-300 bg-orange-50 p-4 flex flex-wrap items-center gap-4">
                <input type="file" accept="image/*" capture="environment" class="hidden" x-ref="camara" @change="leer($event)">
                <input type="file" accept="image/*" multiple class="hidden" x-ref="galeria" @change="leer($event)">
                <button type="button" @click="$refs.camara.click()" :disabled="leyendo > 0"
                        class="w-16 h-16 shrink-0 rounded-2xl bg-orange-500 hover:bg-orange-600 text-white flex items-center justify-center disabled:opacity-50" title="Tomar foto">
                    <svg class="w-8 h-8" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 9a2 2 0 012-2h.93a2 2 0 001.66-.9l.82-1.2A2 2 0 0110.07 4h3.86a2 2 0 011.66.9l.82 1.2a2 2 0 001.66.9H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 13a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                </button>
                <div class="flex-1 min-w-[14rem] text-sm text-orange-900">
                    <p class="font-bold">Una foto por cada hoja de la carta</p>
                    <p class="text-orange-800/80">De frente, con buena luz y que se lean los precios.
                        <button type="button" @click="$refs.galeria.click()" class="underline font-semibold">o elige las fotos</button></p>
                    <p x-show="leyendo > 0" class="mt-1 font-bold text-rose-700 animate-pulse" x-text="'Leyendo ' + leyendo + ' hoja(s)… puede tardar un minuto'"></p>
                    <p x-show="respuesta && !leyendo" class="mt-1 text-rose-700" x-text="respuesta"></p>
                </div>
            </div>

            <template x-if="platos.length">
                <div class="rounded-2xl border border-gray-200 overflow-hidden">
                    <table class="w-full text-sm">
                        <thead class="bg-gray-50 text-gray-500 text-xs uppercase">
                            <tr><th class="text-left px-3 py-2">Categoría</th><th class="text-left px-3 py-2">Plato</th><th class="text-right px-3 py-2">Precio S/</th><th></th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <template x-for="(p, i) in platos" :key="p.id">
                                <tr :class="p.resultado ? (p.resultado.ok ? 'bg-emerald-50' : 'bg-rose-50') : (p.existe ? 'bg-amber-50' : '')">
                                    <td class="px-3 py-1.5 w-48"><input x-model="p.categoria" maxlength="50" class="w-full h-8 rounded-lg border-gray-300 text-sm uppercase"></td>
                                    <td class="px-3 py-1.5">
                                        <input x-model="p.nombre" maxlength="150" class="w-full h-8 rounded-lg border-gray-300 text-sm uppercase">
                                        <p class="text-xs mt-0.5" :class="p.resultado ? (p.resultado.ok ? 'text-emerald-700' : 'text-rose-700') : 'text-amber-700'"
                                           x-text="p.resultado ? (p.resultado.ok ? '✓ Creado' : '✕ ' + p.resultado.mensaje) : (p.existe ? 'Ya existe: no se creará' : (p.descripcion || ''))"></p>
                                    </td>
                                    <td class="px-3 py-1.5 w-28"><input type="number" step="0.01" min="0" x-model="p.precio" class="w-full h-8 rounded-lg text-sm text-right font-bold"
                                                                        :class="Number(p.precio) > 0 ? 'border-gray-300' : 'border-rose-400 bg-rose-50'"></td>
                                    <td class="px-2"><button type="button" @click="platos.splice(i, 1)" class="text-gray-300 hover:text-rose-600" title="Quitar">✕</button></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </template>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2 px-5 py-4 border-t border-gray-100 bg-gray-50">
            <p class="flex-1 text-xs text-gray-500" x-text="platos.length ? pendientes().length + ' plato(s) en ' + new Set(pendientes().map(p => p.categoria.trim().toUpperCase())).size + ' categoría(s). Revisa los precios antes de crear.' : 'Las recetas se arman después en cada plato.'"></p>
            <button type="button" @click="cerrar()" class="h-10 px-4 rounded-xl bg-gray-200 text-gray-700 text-sm font-semibold">Cerrar</button>
            <button type="button" @click="crear()" :disabled="creando || leyendo > 0 || !pendientes().length"
                    class="h-10 px-5 rounded-xl bg-emerald-600 text-white text-sm font-bold disabled:opacity-40"
                    x-text="creando ? 'Creando…' : '✓ Crear ' + pendientes().length + ' plato(s)'"></button>
        </div>
    </div>
</div>

<script>
    function cargarCarta() {
        const csrf = @js(csrf_token());
        let siguiente = 0;
        return {
            abierto: false, leyendo: 0, creando: false, creados: false, respuesta: '', platos: [],
            cerrar() {
                this.abierto = false;
                if (this.creados) location.reload();
            },
            // Cada hoja se lee aparte y en orden; sus platos se suman a la lista
            async leer(e) {
                const fotos = [...e.target.files];
                e.target.value = '';
                this.leyendo += fotos.length;
                for (const foto of fotos) {
                    const datos = new FormData();
                    datos.append('foto', foto);
                    try {
                        const r = await fetch(@js(route('productos.carta.leer')), { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: datos });
                        const d = await r.json();
                        if (!d.ok) { tushpaAviso(d.mensaje || (d.errors ? Object.values(d.errors)[0][0] : 'No se pudo leer la foto.'), 'error'); continue; }
                        this.respuesta = d.respuesta;
                        const nombres = new Set(this.platos.map(p => p.nombre.trim().toUpperCase()));
                        d.platos.filter(p => !nombres.has(p.nombre)).forEach(p => this.platos.push({ ...p, precio: p.precio ?? '', descripcion: p.descripcion ?? '', id: ++siguiente, resultado: null }));
                    } catch (err) {
                        tushpaAviso('Sin conexión con el servidor.', 'error');
                    } finally {
                        this.leyendo--;
                    }
                }
            },
            pendientes() { return this.platos.filter(p => !p.existe && !p.resultado?.ok); },
            async crear() {
                const lista = this.pendientes();
                if (lista.some(p => !(Number(p.precio) > 0))) { tushpaAviso('Falta el precio de algún plato (en rojo).', 'error'); return; }
                this.creando = true;
                try {
                    const r = await fetch(@js(route('productos.carta.crear')), {
                        method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify({ platos: lista.map(p => ({ nombre: p.nombre, precio: p.precio, categoria: p.categoria || null, descripcion: p.descripcion || null })) }),
                    });
                    const d = await r.json();
                    if (r.status === 422) { tushpaAviso(Object.values(d.errors)[0][0], 'error'); return; }
                    (d.resultados || []).forEach((res, k) => { lista[k].resultado = res; });
                    if (d.ok) { this.creados = true; tushpaAviso(d.creados + ' plato(s) creados.', 'ok'); }
                } catch (e) {
                    tushpaAviso('Sin conexión con el servidor.', 'error');
                } finally {
                    this.creando = false;
                }
            },
        };
    }
</script>
