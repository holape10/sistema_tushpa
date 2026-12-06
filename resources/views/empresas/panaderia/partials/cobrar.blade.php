{{-- Cobro a una bodega: necesita en el x-data padre «cobrar: { id, nombre, saldo } | null» --}}
<div x-show="cobrar" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @keydown.escape.window="cobrar = null">
    <form method="POST" :action="cobrar ? @js(url('/panaderia/reparto/bodegas')) + '/' + cobrar.id + '/cobrar' : '#'"
          class="w-full max-w-sm bg-white rounded-2xl shadow-xl p-5 space-y-3" @click.outside="cobrar = null">
        @csrf
        <template x-if="cobrar">
            <div class="space-y-3">
                <h3 class="text-lg font-bold" x-text="'Cobrar a ' + cobrar.nombre"></h3>
                <p class="text-sm text-gray-500">Debe <b x-text="'S/ ' + Number(cobrar.saldo).toFixed(2)"></b></p>
                <input type="number" name="monto" :value="Number(cobrar.saldo).toFixed(2)" step="0.01" min="0.01" required class="w-full h-11 rounded-xl border-gray-300 text-lg font-bold">
                <select name="id_med_pag" class="w-full h-10 rounded-xl border-gray-300 text-sm">
                    @foreach ($medios as $m)<option value="{{ $m->id_med_pag }}">{{ $m->nom_med_pag }}</option>@endforeach
                </select>
                <input name="nota" maxlength="150" placeholder="Nota (opcional)" class="w-full h-10 rounded-xl border-gray-300 text-sm">
                <p class="text-xs text-gray-400">En efectivo entra a tu caja.</p>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="cobrar = null" class="px-4 h-10 rounded-xl bg-gray-100 text-sm font-semibold">Cancelar</button>
                    <button class="px-5 h-10 rounded-xl bg-green-600 text-white text-sm font-bold">Cobrar</button>
                </div>
            </div>
        </template>
    </form>
</div>
