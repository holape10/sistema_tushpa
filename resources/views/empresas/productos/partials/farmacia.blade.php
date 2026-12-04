{{--
    Datos de botica del producto. Las listas se escriben o se eligen (un nombre nuevo se agrega solo a la lista).
    Con el catálogo DIGEMID cargado se busca el medicamento y se llenan solos sus datos.
--}}
@php
    $empresaFarmacia = (string) auth()->user()->IdEmpresa;
    $nombresFarmacia = \App\Support\Farmacia::nombres([$p->principio_activo_id ?? null, $p->laboratorio_id ?? null, $p->tipo_medicamento_id ?? null]);
    $valorFarmacia = fn (string $campo, ?string $columna) => old($campo, $columna ? ($nombresFarmacia[$p->$columna ?? 0] ?? '') : ($p->$campo ?? ''));
    $hayDigemid = \App\Support\Digemid::hayCatalogo();
@endphp
<section class="bg-white rounded-2xl shadow-sm" x-data="botica()">
    <header class="px-4 py-2.5 border-b border-gray-100">
        <h3 class="font-bold text-gray-800">💊 Botica</h3>
    </header>
    <div class="p-4 space-y-3">
        @if ($hayDigemid)
            <div class="relative">
                <input type="text" x-model="q" @input.debounce.300ms="buscar()" @keydown.escape="lista = []; buscado = ''"
                       placeholder="Catálogo DIGEMID: escribe lo que dice la caja (nombre, mg, laboratorio o R.S.)" class="{{ $campo }} bg-emerald-50 border-emerald-300">
                <div x-show="lista.length" x-cloak @click.outside="lista = []"
                     class="absolute z-30 left-0 right-0 mt-1 bg-white rounded-xl shadow-xl ring-1 ring-emerald-300 max-h-72 overflow-y-auto">
                    <template x-for="d in lista" :key="d.codigo">
                        <button type="button" @click="elegir(d)" class="w-full text-left px-3 py-2 border-b border-gray-100 last:border-0 hover:bg-emerald-50"
                                :class="d.ya ? 'bg-amber-50' : ''">
                            <span x-show="d.ya" class="float-right ml-2 text-[11px] font-bold px-2 py-0.5 rounded-full bg-amber-200 text-amber-900">Ya lo tienes · Abrir</span>
                            <span class="block text-sm font-semibold text-gray-800" x-text="[d.nombre, d.concentracion].filter(Boolean).join(' ')"></span>
                            <span class="block text-xs text-emerald-700" x-text="d.principio"></span>
                            <span class="block text-xs text-gray-500" x-text="[d.forma, d.presentacion, d.titular || d.laboratorio, d.registro].filter(Boolean).join(' · ')"></span>
                        </button>
                    </template>
                </div>
                <p x-show="buscado && !lista.length" x-cloak class="mt-1 text-xs text-gray-500">No está en el catálogo: llena los datos a mano.</p>
            </div>
        @endif

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
            <label class="block text-sm font-medium text-gray-700">Principio activo
                <input name="principio_activo" x-ref="principio" list="lista-principios" value="{{ $valorFarmacia('principio_activo', 'principio_activo_id') }}" maxlength="255"
                       placeholder="Ej. PARACETAMOL" class="{{ $campo }} mt-0.5 uppercase"></label>
            <label class="block text-sm font-medium text-gray-700">Concentración
                <input name="concentracion" x-ref="concentracion" value="{{ $valorFarmacia('concentracion', null) }}" maxlength="80"
                       placeholder="Ej. 500 mg" class="{{ $campo }} mt-0.5"></label>
            <label class="block text-sm font-medium text-gray-700">Laboratorio
                <input name="laboratorio" x-ref="laboratorio" list="lista-laboratorios" value="{{ $valorFarmacia('laboratorio', 'laboratorio_id') }}" maxlength="150"
                       class="{{ $campo }} mt-0.5 uppercase"></label>
            <label class="block text-sm font-medium text-gray-700">Tipo
                <input name="tipo_medicamento" x-ref="tipo" list="lista-tipos" value="{{ $valorFarmacia('tipo_medicamento', 'tipo_medicamento_id') }}" maxlength="150"
                       placeholder="Ej. GENÉRICO" class="{{ $campo }} mt-0.5 uppercase"></label>
            <label class="block text-sm font-medium text-gray-700">Registro sanitario
                <input name="registro_sanitario" x-ref="registro" value="{{ $valorFarmacia('registro_sanitario', null) }}" maxlength="30" class="{{ $campo }} mt-0.5 uppercase"></label>
            <label class="block text-sm font-medium text-gray-700">Código DIGEMID
                <input name="codigo_digemid" x-ref="codigo" value="{{ $valorFarmacia('codigo_digemid', null) }}" maxlength="20" class="{{ $campo }} mt-0.5 @error('codigo_digemid') border-rose-400 bg-rose-50 @enderror"></label>
            @error('codigo_digemid')<p class="sm:col-span-2 lg:col-span-3 text-sm text-rose-600 font-semibold">{{ $message }}</p>@enderror
        </div>
    </div>
    @foreach (['principios' => 'PRINCIPIO', 'laboratorios' => 'LABORATORIO', 'tipos' => 'TIPO'] as $id => $tipoLista)
        <datalist id="lista-{{ $id }}">
            @foreach (\App\Support\Farmacia::lista($tipoLista, $empresaFarmacia) as $nombre)<option value="{{ $nombre }}">@endforeach
        </datalist>
    @endforeach
</section>

<script>
    function botica() {
        return {
            q: '',
            lista: [],
            buscado: '',
            async buscar() {
                const q = this.q.trim();
                if (q.length < 3) { this.lista = []; this.buscado = ''; return; }
                try {
                    const r = await fetch(@js(route('farmacia.digemid.buscar')) + '?q=' + encodeURIComponent(q) + '&producto=' + @js($p->IdProducto ?? ''), { headers: { Accept: 'application/json' } });
                    const lista = await r.json();
                    if (this.q.trim() !== q) return;
                    this.lista = lista;
                    this.buscado = q;
                } catch (e) { this.lista = []; }
            },
            // Llena el producto con lo del catálogo; el nombre solo si aún está vacío
            elegir(d) {
                // Ya existe en la sucursal: se abre ese producto (crear otro partiría el stock en dos)
                if (d.ya) { window.location = d.ya.url; return; }
                const nombre = this.$root.closest('form').querySelector('[name=pronom]');
                if (nombre && !nombre.value.trim()) nombre.value = [d.nombre, d.concentracion, d.forma].filter(Boolean).join(' ').toUpperCase().slice(0, 150);
                if (d.principio) this.$refs.principio.value = d.principio;
                if (d.concentracion) this.$refs.concentracion.value = d.concentracion;
                // El laboratorio es el titular del registro (el fabricante suele ser la planta de otro país)
                if (d.titular || d.laboratorio) this.$refs.laboratorio.value = (d.titular || d.laboratorio).toUpperCase();
                // Con el mismo nombre que su principio activo es genérico (DCI); si no, de marca
                if (d.principio) this.$refs.tipo.value = d.nombre.trim().toUpperCase() === d.principio.trim().toUpperCase() ? 'GENÉRICO' : 'MARCA';
                if (d.registro) this.$refs.registro.value = d.registro;
                this.$refs.codigo.value = d.codigo;
                this.lista = [];
                this.q = '';
                this.buscado = '';
            },
        };
    }
</script>
